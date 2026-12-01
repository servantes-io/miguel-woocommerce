<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Resolve Miguel product codes to WooCommerce product IDs.
 *
 * @package Miguel
 */
class Miguel_Product_Code_Resolver {

	/**
	 * Option (not autoloaded) holding the code => product IDs map between requests, with the print suffix it was
	 * built for and when.
	 */
	const CACHE_OPTION = 'miguel_product_code_map';

	/**
	 * How long the map stands before it is rebuilt, for catalogue writes that bypass WordPress (direct SQL).
	 */
	const CACHE_TTL = DAY_IN_SECONDS;

	/**
	 * Lock of the one request that rebuilds the map (see Miguel_Option_Lock).
	 */
	const REBUILD_LOCK = 'miguel_product_code_map_rebuild';

	/**
	 * Age in seconds from which a rebuild lock was left by a request that died.
	 */
	const REBUILD_LOCK_STALE = 600;

	/**
	 * Lock held around each write of the stored map, so two writers never overwrite each other's change.
	 */
	const WRITE_LOCK = 'miguel_product_code_map_write';

	/**
	 * Seconds a writer waits for the write lock.
	 */
	const WRITE_LOCK_WAIT = 5;

	/**
	 * Age in seconds from which a write lock was left by a request that died.
	 */
	const WRITE_LOCK_STALE = 60;

	/**
	 * Option listing the products changed while a rebuild collected the catalogue: the rebuild applies them again
	 * before it stores its map, which may have read them before they changed.
	 */
	const CHANGED_DURING_REBUILD = 'miguel_product_code_map_changed';

	/**
	 * Post statuses whose products the map holds.
	 */
	const MAPPED_STATUSES = array( 'publish', 'private', 'draft', 'pending', 'future' );

	/**
	 * Product meta whose change can change a product's codes.
	 */
	const CODE_META_KEYS = array( '_sku', '_downloadable', '_downloadable_files', '_miguel_code' );

	/**
	 * Products changed in this request whose entries are not yet updated in the stored map: ID => true.
	 *
	 * @var array
	 */
	private static $changed_products = array();

	/**
	 * Cached map of product code details.
	 *
	 * @var array|null
	 */
	private ?array $product_code_details_map = null;

	/**
	 * Product code source.
	 *
	 * @var Miguel_Product_Code_Source
	 */
	private Miguel_Product_Code_Source $code_source;

	/**
	 * Constructor.
	 *
	 * @param Miguel_Product_Code_Source|null $code_source Product code source.
	 */
	public function __construct( $code_source = null ) {
		$this->code_source = $code_source instanceof Miguel_Product_Code_Source ? $code_source : new Miguel_Product_Code_Source();
	}

	/**
	 * Get simple code to product ID map.
	 *
	 * @return array
	 */
	public function get_product_code_map() {
		$product_code_map = array();

		foreach ( $this->get_product_code_details_map() as $product_code => $details ) {
			$product_code_map[ $product_code ] = $details['product_id'];
		}

		return $product_code_map;
	}

	/**
	 * Get detailed map with uniqueness metadata.
	 *
	 * @return array
	 */
	public function get_product_code_details_map() {
		if ( null === $this->product_code_details_map ) {
			$this->product_code_details_map = $this->build_product_code_details_map( $this->get_product_code_entries() );

			Miguel::debug_log(
				'Collected product code details map',
				array(
					'product_code_count' => count( $this->product_code_details_map ),
					'sample_product_codes' => array_slice( array_keys( $this->product_code_details_map ), 0, 20 ),
				)
			);
		}

		return $this->product_code_details_map;
	}

	/**
	 * Resolve one product code to a unique WooCommerce product.
	 *
	 * @param string $product_code Miguel product code.
	 * @return array|WP_Error
	 */
	public function resolve_product_code( $product_code ) {
		$product_code = sanitize_text_field( trim( (string) $product_code ) );

		if ( '' === $product_code ) {
			return new WP_Error(
				'product_code.required',
				esc_html__( 'Product code is required.', 'miguel' ),
				array( 'status' => 409 )
			);
		}

		$product_code_details_map = $this->get_product_code_details_map();
		if ( ! isset( $product_code_details_map[ $product_code ] ) ) {
			return new WP_Error(
				'product_code.not_found',
				// translators: %s: product code string.
				sprintf( esc_html__( 'Product code "%s" was not found.', 'miguel' ), $product_code ),
				array(
					'status' => 409,
					'product_code' => $product_code,
					'product_ids' => array(),
				)
			);
		}

		$details = $product_code_details_map[ $product_code ];
		if ( ! $details['is_unique'] ) {
			Miguel::debug_log(
				'Product code matched multiple products',
				array(
					'product_code' => $product_code,
					'match_details' => $details,
				)
			);

			return new WP_Error(
				'product_code.ambiguous',
				// translators: %s: product code string.
				sprintf( esc_html__( 'Product code "%s" matches multiple products.', 'miguel' ), $product_code ),
				array(
					'status' => 409,
					'product_code' => $product_code,
					'product_ids' => $details['product_ids'],
					'match_count' => $details['match_count'],
				)
			);
		}

		Miguel::debug_log(
			'Resolved product code to unique product',
			array(
				'product_code' => $product_code,
				'match_details' => $details,
			)
		);

		return $details;
	}

	/**
	 * Register the hooks that update the stored map when a product's codes may have changed.
	 *
	 * @param Miguel_Hook_Manager_Interface $hook_manager Hook manager.
	 */
	public static function register_cache_hooks( Miguel_Hook_Manager_Interface $hook_manager ) {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			$hook_manager->add_action( $hook, array( self::class, 'refresh_for_meta' ), 10, 3 );
		}
		$hook_manager->add_action( 'transition_post_status', array( self::class, 'refresh_for_status' ), 10, 3 );
		$hook_manager->add_action( 'deleted_post', array( self::class, 'refresh_for_deleted_post' ), 10, 2 );
		$hook_manager->add_action( 'shutdown', array( self::class, 'apply_changed_products' ) );
	}

	/**
	 * Drop the stored map; the next read rebuilds it.
	 */
	public static function flush_cache() {
		self::$changed_products = array();
		delete_option( self::CACHE_OPTION );
		delete_option( self::CHANGED_DURING_REBUILD );
	}

	/**
	 * A product's code meta changed: its entries are updated.
	 *
	 * WooCommerce before 9 drops a product's cached meta only on `updated_post_meta`, so meta added
	 * or deleted directly would still be read stale: drop it here too.
	 *
	 * @param int|int[] $meta_id   Meta ID(s).
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Meta key.
	 */
	public static function refresh_for_meta( $meta_id, $object_id, $meta_key ) {
		if ( in_array( $meta_key, self::CODE_META_KEYS, true ) && self::is_product( get_post_type( $object_id ) ) ) {
			if ( class_exists( 'WC_Cache_Helper' ) ) {
				WC_Cache_Helper::invalidate_cache_group( 'object_' . $object_id );
			}
			self::$changed_products[ (int) $object_id ] = true;
		}
	}

	/**
	 * A product was published, unpublished, trashed or restored: its entries are updated.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function refresh_for_status( $new_status, $old_status, $post ) {
		if ( $new_status !== $old_status && $post instanceof WP_Post && self::is_product( $post->post_type ) ) {
			self::$changed_products[ (int) $post->ID ] = true;
		}
	}

	/**
	 * A product was deleted: its entries leave the map.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    The deleted post.
	 */
	public static function refresh_for_deleted_post( $post_id, $post = null ) {
		if ( $post instanceof WP_Post && self::is_product( $post->post_type ) ) {
			self::$changed_products[ (int) $post_id ] = true;
		}
	}

	/**
	 * Write the changed products' entries to the stored map, once per request (on shutdown, or before the map is
	 * next read). A map that is missing, or built for another print suffix, is left to the next rebuild. While a
	 * rebuild runs, the products are also listed for it in CHANGED_DURING_REBUILD.
	 */
	public static function apply_changed_products() {
		if ( empty( self::$changed_products ) ) {
			return;
		}
		$changed                = array_keys( self::$changed_products );
		self::$changed_products = array();

		$written = self::write_map(
			function () use ( $changed ) {
				$stored = get_option( self::CACHE_OPTION, false );
				if ( ! is_array( $stored ) || ! isset( $stored['entries'] ) || ( $stored['suffix'] ?? null ) !== Miguel_Product_Code_Source::get_print_suffix() ) {
					return;
				}

				if ( Miguel_Option_Lock::is_held( self::REBUILD_LOCK ) ) {
					wp_cache_delete( self::CHANGED_DURING_REBUILD, 'options' );
					$listed = get_option( self::CHANGED_DURING_REBUILD, array() );
					update_option( self::CHANGED_DURING_REBUILD, array_values( array_unique( array_merge( (array) $listed, $changed ) ) ), false );
				}

				$stored['entries'] = self::with_products( $stored['entries'], $changed );
				update_option( self::CACHE_OPTION, $stored, false );
			}
		);
		if ( ! $written ) {
			Miguel::log( 'Product code map: products ' . implode( ', ', $changed ) . ' were not updated, another request held the map; the next rebuild includes them.', 'warning' );
		}
	}

	/**
	 * Run one write of the stored map under the write lock, with the map read fresh from the table.
	 *
	 * @param callable $write The write.
	 * @return bool False when the lock could not be had in WRITE_LOCK_WAIT seconds; nothing was written then.
	 */
	private static function write_map( callable $write ) {
		$deadline = microtime( true ) + self::WRITE_LOCK_WAIT;
		while ( ! Miguel_Option_Lock::acquire( self::WRITE_LOCK ) ) {
			$stale_lock = Miguel_Option_Lock::stale_value( self::WRITE_LOCK, self::WRITE_LOCK_STALE );
			if ( null !== $stale_lock && Miguel_Option_Lock::release_if( self::WRITE_LOCK, $stale_lock ) ) {
				continue;
			}
			if ( microtime( true ) > $deadline ) {
				return false;
			}
			usleep( 50000 );
		}

		try {
			wp_cache_delete( self::CACHE_OPTION, 'options' );
			$write();

			return true;
		} finally {
			delete_option( self::WRITE_LOCK );
		}
	}

	/**
	 * The entries with the products' entries made current: each product's ID leaves every code, then goes under
	 * its codes now, its variations' with it (a variation without its own SKU takes its parent's).
	 *
	 * @param array $entries     Product code => product IDs.
	 * @param int[] $changed_ids Changed product IDs.
	 * @return array
	 */
	private static function with_products( array $entries, array $changed_ids ) {
		$product_ids = array_map( 'intval', $changed_ids );
		foreach ( $changed_ids as $product_id ) {
			$children    = get_posts(
				array(
					'post_type'      => 'product_variation',
					'post_parent'    => (int) $product_id,
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			foreach ( $children as $child_id ) {
				// WooCommerce 10.5's product instance cache keeps a variation read before its parent changed, with
				// the parent's old SKU.
				clean_post_cache( (int) $child_id );
			}
			$product_ids = array_merge( $product_ids, array_map( 'intval', $children ) );
		}
		$product_ids = array_unique( $product_ids );

		foreach ( $entries as $product_code => $ids ) {
			$ids = array_values( array_diff( $ids, $product_ids ) );
			if ( empty( $ids ) ) {
				unset( $entries[ $product_code ] );
			} else {
				$entries[ $product_code ] = $ids;
			}
		}

		$resolver = new self();
		foreach ( $product_ids as $product_id ) {
			if ( ! self::is_product( get_post_type( $product_id ) ) || ! in_array( get_post_status( $product_id ), self::MAPPED_STATUSES, true ) ) {
				continue;
			}
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$resolver->add_product_entries( $entries, $product );
			}
		}
		self::sort_entries( $entries );

		return $entries;
	}

	/**
	 * Whether a post type is a product's.
	 *
	 * @param string|false $post_type Post type.
	 * @return bool
	 */
	private static function is_product( $post_type ) {
		return in_array( $post_type, array( 'product', 'product_variation' ), true );
	}

	/**
	 * Miguel product code => all matched WooCommerce product IDs, from the stored map or the catalogue.
	 *
	 * Collecting it loads every product of the shop, which takes seconds on a large catalogue, so it
	 * is kept between requests and updated product by product. It is rebuilt when missing, built for another
	 * print suffix (a change of the option or of the filter), or older than CACHE_TTL; one request at a time does
	 * that, and meanwhile the others use the stored map when it has the current suffix.
	 *
	 * @return array
	 */
	private function get_product_code_entries() {
		self::apply_changed_products();

		$suffix = Miguel_Product_Code_Source::get_print_suffix();
		$stored = get_option( self::CACHE_OPTION, false );
		$usable = is_array( $stored ) && isset( $stored['entries'] ) && ( $stored['suffix'] ?? null ) === $suffix;
		if ( $usable && time() - (int) ( $stored['built_at'] ?? 0 ) < self::CACHE_TTL ) {
			return $stored['entries'];
		}

		$rebuilding = Miguel_Option_Lock::acquire( self::REBUILD_LOCK );
		if ( ! $rebuilding ) {
			$stale_lock = Miguel_Option_Lock::stale_value( self::REBUILD_LOCK, self::REBUILD_LOCK_STALE );
			$rebuilding = null !== $stale_lock
				&& Miguel_Option_Lock::release_if( self::REBUILD_LOCK, $stale_lock )
				&& Miguel_Option_Lock::acquire( self::REBUILD_LOCK );
		}
		if ( ! $rebuilding ) {
			// Another request is rebuilding: the previous map, or, with none to use, a map of this request's own.
			return $usable ? $stored['entries'] : $this->collect_product_code_entries();
		}

		try {
			$entries = $this->collect_product_code_entries();
			self::write_map(
				function () use ( &$entries, $suffix ) {
					// Products saved while the catalogue was collected may have been read before they changed.
					wp_cache_delete( self::CHANGED_DURING_REBUILD, 'options' );
					$changed = get_option( self::CHANGED_DURING_REBUILD, array() );
					if ( ! empty( $changed ) ) {
						$entries = self::with_products( $entries, (array) $changed );
					}
					update_option(
						self::CACHE_OPTION,
						array(
							'suffix'   => $suffix,
							'built_at' => time(),
							'entries'  => $entries,
						),
						false
					);
					delete_option( self::CHANGED_DURING_REBUILD );
				}
			);

			return $entries;
		} finally {
			delete_option( self::REBUILD_LOCK );
		}
	}

	/**
	 * Collect Miguel product codes with all matched WooCommerce product IDs.
	 *
	 * @return array Product code => sorted product IDs.
	 */
	private function collect_product_code_entries() {
		$query = new WP_Query(
			array(
				'post_type' => array( 'product', 'product_variation' ),
				'post_status' => self::MAPPED_STATUSES,
				'posts_per_page' => -1,
				'fields' => 'ids',
				'no_found_rows' => true,
				'orderby' => 'ID',
				'order' => 'ASC',
			)
		);

		$product_code_entries = array();

		foreach ( $query->posts as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}

			$this->add_product_entries( $product_code_entries, $product );
		}

		self::sort_entries( $product_code_entries );

		Miguel::debug_log(
			'Collected products for product code resolution',
			array(
				'product_post_count' => count( $query->posts ),
				'resolved_code_count' => count( $product_code_entries ),
			)
		);

		return $product_code_entries;
	}

	/**
	 * Put a product's ID under each of its codes.
	 *
	 * @param array      $product_code_entries Product code => product IDs, added to.
	 * @param WC_Product $product              Product.
	 */
	private function add_product_entries( array &$product_code_entries, $product ) {
		$product_id = (int) $product->get_id();
		foreach ( $this->get_product_codes_from_product( $product ) as $product_code ) {
			if ( ! isset( $product_code_entries[ $product_code ] ) ) {
				$product_code_entries[ $product_code ] = array();
			}

			if ( in_array( $product_id, $product_code_entries[ $product_code ], true ) ) {
				continue;
			}

			$product_code_entries[ $product_code ][] = $product_id;
		}
	}

	/**
	 * Codes in order, each code's product IDs ascending.
	 *
	 * @param array $product_code_entries Product code => product IDs.
	 */
	private static function sort_entries( array &$product_code_entries ) {
		ksort( $product_code_entries );
		foreach ( $product_code_entries as &$product_ids ) {
			sort( $product_ids, SORT_NUMERIC );
		}
		unset( $product_ids );
	}

	/**
	 * The detailed map with uniqueness metadata.
	 *
	 * @param array $product_code_entries Result of get_product_code_entries().
	 * @return array
	 */
	private function build_product_code_details_map( array $product_code_entries ) {
		$product_code_details_map = array();
		foreach ( $product_code_entries as $product_code => $product_ids ) {
			$product_code_details_map[ $product_code ] = array(
				'product_code' => $product_code,
				'product_id' => (int) reset( $product_ids ),
				'product_ids' => array_values( array_map( 'intval', $product_ids ) ),
				'is_unique' => 1 === count( $product_ids ),
				'match_count' => count( $product_ids ),
			);
		}

		return $product_code_details_map;
	}

	/**
	 * Extract the Miguel codes a product exposes, via the shared product code source.
	 *
	 * The resolver enables the bare-SKU fallback (second argument true): a
	 * shortcode-less product falls back to its bare SKU — a downloadable product
	 * (digital) or, when no suffix is configured, a non-downloadable one (print).
	 * Shortcode codes, printed-book codes (SKU + configured suffix), and the
	 * `_miguel_code` override are handled uniformly by the source.
	 *
	 * @param WC_Product $product WooCommerce product.
	 * @return array
	 */
	private function get_product_codes_from_product( $product ) {
		return $this->code_source->get_codes( $product, true );
	}
}
