<?php
/**
 * Test Miguel product code resolver.
 *
 * @package Miguel\Tests
 */
class Test_Miguel_Product_Code_Resolver extends Miguel_Test_Case {

	/**
	 * Shortcode products map by their shortcode id; a downloadable product with
	 * no shortcode falls back to its bare SKU (resolver-only fallback).
	 */
	public function test_maps_shortcode_and_digital_sku_fallback() {
		$shortcode_product = Miguel_Helper_Product::create_downloadable_product();
		$shortcode_product->set_sku( 'shortcode-product-sku' ); // unique SKU, irrelevant (shortcode wins)
		$shortcode_product->save();

		$sku_product = WC_Helper_Product::create_simple_product();
		$sku_product->set_virtual( true );
		$sku_product->set_downloadable( true );
		$sku_product->set_sku( 'sku-fallback-1' );
		$sku_product->save();

		$details_map = ( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();

		$this->assertArrayHasKey( 'dummy-name', $details_map );
		$this->assertEquals( $shortcode_product->get_id(), $details_map['dummy-name']['product_id'] );
		$this->assertArrayHasKey( 'sku-fallback-1', $details_map );
		$this->assertEquals( $sku_product->get_id(), $details_map['sku-fallback-1']['product_id'] );
	}

	/**
	 * An e-book and a printed book that share a slug resolve to distinct products.
	 */
	public function test_ebook_and_print_sharing_slug_resolve_to_distinct_products() {
		add_filter( 'miguel_print_code_suffix', function () {
			return ':print';
		} );

		// E-book: downloadable, shortcode id "harry-potter". Give it a unique SKU first.
		$ebook = Miguel_Helper_Product::create_downloadable_product();
		$ebook->set_sku( 'harry-potter-ebook-sku' );
		$ebook->save();
		Miguel_Helper_Product::set_product_downloads_bypass_validation(
			$ebook,
			array(
				'hp_epub_' . wp_generate_uuid4() => array(
					'name' => 'HP epub',
					'file' => '[miguel id="harry-potter" format="epub"]',
				),
			)
		);

		// Printed book: non-downloadable, SKU "harry-potter".
		$print = WC_Helper_Product::create_simple_product();
		$print->set_downloadable( false );
		$print->set_virtual( false );
		$print->set_sku( 'harry-potter' );
		$print->save();

		$resolver  = new Miguel_Product_Code_Resolver();
		$ebook_res = $resolver->resolve_product_code( 'harry-potter' );
		$print_res = $resolver->resolve_product_code( 'harry-potter:print' );

		$this->assertSame( $ebook->get_id(), $ebook_res['product_id'] );
		$this->assertTrue( $ebook_res['is_unique'] );
		$this->assertSame( $print->get_id(), $print_res['product_id'] );
		$this->assertTrue( $print_res['is_unique'] );
	}

	/**
	 * With no suffix configured, a printed (non-downloadable) product resolves
	 * by its bare SKU — so an order referencing the SKU maps to the product.
	 */
	public function test_printed_book_resolves_by_bare_sku_when_no_suffix() {
		$print = WC_Helper_Product::create_simple_product();
		$print->set_downloadable( false );
		$print->set_virtual( false );
		$print->set_sku( 'musk' );
		$print->save();

		$res = ( new Miguel_Product_Code_Resolver() )->resolve_product_code( 'musk' );

		$this->assertIsArray( $res );
		$this->assertSame( $print->get_id(), $res['product_id'] );
		$this->assertTrue( $res['is_unique'] );
	}

	/**
	 * Trade-off of the bare-SKU print fallback: when an e-book and a printed
	 * book share a slug and NO suffix is configured, the code is ambiguous.
	 * Setting the suffix namespaces the print code and resolves the clash.
	 */
	public function test_ebook_and_print_sharing_slug_without_suffix_are_ambiguous() {
		$ebook = Miguel_Helper_Product::create_downloadable_product();
		$ebook->set_sku( 'harry-potter-ebook-sku' );
		$ebook->save();
		Miguel_Helper_Product::set_product_downloads_bypass_validation(
			$ebook,
			array(
				'hp_epub_' . wp_generate_uuid4() => array(
					'name' => 'HP epub',
					'file' => '[miguel id="harry-potter" format="epub"]',
				),
			)
		);

		$print = WC_Helper_Product::create_simple_product();
		$print->set_downloadable( false );
		$print->set_virtual( false );
		$print->set_sku( 'harry-potter' );
		$print->save();

		$res = ( new Miguel_Product_Code_Resolver() )->resolve_product_code( 'harry-potter' );

		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'product_code.ambiguous', $res->get_error_code() );
	}

	/**
	 * A second resolver, as in the next request, reads the map without loading the catalogue again.
	 */
	public function test_map_is_kept_between_resolvers() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'cached-sku' );
		$product->save();

		$this->assertSame( $product->get_id(), ( new Miguel_Product_Code_Resolver() )->resolve_product_code( 'cached-sku' )['product_id'] );

		$catalogue_queries = $this->count_catalogue_queries();
		$resolved          = ( new Miguel_Product_Code_Resolver() )->resolve_product_code( 'cached-sku' );

		$this->assertSame( $product->get_id(), $resolved['product_id'] );
		$this->assertSame( 0, $catalogue_queries() );
	}

	/**
	 * A product saved with another SKU drops the cached map.
	 */
	public function test_saved_sku_drops_cached_map() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'old-sku' );
		$product->save();
		( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();

		$product->set_sku( 'new-sku' );
		$product->save();

		$map = ( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();
		$this->assertArrayHasKey( 'new-sku', $map );
		$this->assertArrayNotHasKey( 'old-sku', $map );
	}

	/**
	 * Code meta written directly, bypassing the product object, drops the cached map.
	 */
	public function test_meta_written_directly_drops_cached_map() {
		$product = WC_Helper_Product::create_simple_product();
		( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();

		update_post_meta( $product->get_id(), '_miguel_code', 'override-code' );

		$resolved = ( new Miguel_Product_Code_Resolver() )->resolve_product_code( 'override-code' );
		$this->assertSame( $product->get_id(), $resolved['product_id'] );
	}

	/**
	 * A trashed product leaves the map.
	 */
	public function test_trashed_product_drops_cached_map() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'trashed-sku' );
		$product->save();
		( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();

		wp_trash_post( $product->get_id() );

		$this->assertArrayNotHasKey( 'trashed-sku', ( new Miguel_Product_Code_Resolver() )->get_product_code_details_map() );
	}

	/**
	 * Another print suffix rebuilds the map: the codes of printed books depend on it.
	 */
	public function test_other_print_suffix_rebuilds_cached_map() {
		$print = WC_Helper_Product::create_simple_product();
		$print->set_downloadable( false );
		$print->set_virtual( false );
		$print->set_sku( 'suffixed' );
		$print->save();
		$this->assertArrayHasKey( 'suffixed', ( new Miguel_Product_Code_Resolver() )->get_product_code_details_map() );

		add_filter( 'miguel_print_code_suffix', function () {
			return ':print';
		} );

		$map = ( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();
		$this->assertArrayHasKey( 'suffixed:print', $map );
		$this->assertArrayNotHasKey( 'suffixed', $map );
	}

	/**
	 * Saving one product updates its own codes in the kept map; the others still resolve and the catalogue is not
	 * loaded again (GitHub issue 67).
	 */
	public function test_saving_a_product_keeps_the_other_codes_without_a_rebuild() {
		$other = WC_Helper_Product::create_simple_product();
		$other->set_sku( 'other-sku' );
		$other->save();
		$saved = WC_Helper_Product::create_simple_product();
		$saved->set_sku( 'before-sku' );
		$saved->save();
		( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();

		$catalogue_queries = $this->count_catalogue_queries();
		$saved->set_sku( 'after-sku' );
		$saved->save();
		$map = ( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();

		$this->assertSame( 0, $catalogue_queries() );
		$this->assertSame( $other->get_id(), $map['other-sku']['product_id'] );
		$this->assertSame( $saved->get_id(), $map['after-sku']['product_id'] );
		$this->assertArrayNotHasKey( 'before-sku', $map );
	}

	/**
	 * While one request rebuilds an expired map, the others keep using it rather than loading the catalogue too.
	 */
	public function test_a_rebuild_in_progress_leaves_the_others_on_the_previous_map() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'previous-sku' );
		$product->save();
		( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();
		$stored             = get_option( Miguel_Product_Code_Resolver::CACHE_OPTION );
		$stored['built_at'] = time() - 2 * Miguel_Product_Code_Resolver::CACHE_TTL;
		update_option( Miguel_Product_Code_Resolver::CACHE_OPTION, $stored, false );
		add_option( Miguel_Product_Code_Resolver::REBUILD_LOCK, (string) time(), '', 'no' );

		$catalogue_queries = $this->count_catalogue_queries();
		$resolved          = ( new Miguel_Product_Code_Resolver() )->resolve_product_code( 'previous-sku' );

		$this->assertSame( 0, $catalogue_queries() );
		$this->assertSame( $product->get_id(), $resolved['product_id'] );
		delete_option( Miguel_Product_Code_Resolver::REBUILD_LOCK );
	}

	/**
	 * An expired map is rebuilt by the request that takes the rebuild lock, which it then releases.
	 */
	public function test_an_expired_map_is_rebuilt() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'expired-sku' );
		$product->save();
		( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();
		$stored             = get_option( Miguel_Product_Code_Resolver::CACHE_OPTION );
		$stored['built_at'] = time() - 2 * Miguel_Product_Code_Resolver::CACHE_TTL;
		update_option( Miguel_Product_Code_Resolver::CACHE_OPTION, $stored, false );

		$catalogue_queries = $this->count_catalogue_queries();
		( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();

		$this->assertSame( 1, $catalogue_queries() );
		$this->assertGreaterThan( time() - 60, get_option( Miguel_Product_Code_Resolver::CACHE_OPTION )['built_at'] );
		$this->assertFalse( get_option( Miguel_Product_Code_Resolver::REBUILD_LOCK, false ) );
	}

	/**
	 * A product saved while a rebuild collects the catalogue is listed for that rebuild, which applies it again
	 * before storing its map and then clears the list: the rebuild may have read the product before it changed.
	 */
	public function test_a_product_saved_during_a_rebuild_is_applied_by_it() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'during-old' );
		$product->save();
		( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();

		add_option( Miguel_Product_Code_Resolver::REBUILD_LOCK, (string) time(), '', 'no' );
		$product->set_sku( 'during-new' );
		$product->save();
		Miguel_Product_Code_Resolver::apply_changed_products();
		$this->assertSame( array( $product->get_id() ), get_option( Miguel_Product_Code_Resolver::CHANGED_DURING_REBUILD ) );
		delete_option( Miguel_Product_Code_Resolver::REBUILD_LOCK );

		$stored             = get_option( Miguel_Product_Code_Resolver::CACHE_OPTION );
		$stored['built_at'] = time() - 2 * Miguel_Product_Code_Resolver::CACHE_TTL;
		update_option( Miguel_Product_Code_Resolver::CACHE_OPTION, $stored, false );
		$map = ( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();

		$this->assertSame( $product->get_id(), $map['during-new']['product_id'] );
		$this->assertArrayNotHasKey( 'during-old', $map );
		$this->assertFalse( get_option( Miguel_Product_Code_Resolver::CHANGED_DURING_REBUILD, false ), 'the list is cleared' );
		$this->assertFalse( get_option( Miguel_Product_Code_Resolver::WRITE_LOCK, false ), 'the write lock is released' );
	}

	/**
	 * A write lock left by a request that died does not stop the next product update.
	 */
	public function test_a_dead_writers_lock_is_taken_over() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'writer-old' );
		$product->save();
		( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();
		add_option( Miguel_Product_Code_Resolver::WRITE_LOCK, (string) ( time() - HOUR_IN_SECONDS ), '', 'no' );

		$product->set_sku( 'writer-new' );
		$product->save();
		Miguel_Product_Code_Resolver::apply_changed_products();

		$this->assertArrayHasKey( 'writer-new', get_option( Miguel_Product_Code_Resolver::CACHE_OPTION )['entries'] );
		$this->assertFalse( get_option( Miguel_Product_Code_Resolver::WRITE_LOCK, false ) );
	}

	/**
	 * A variation without its own SKU takes its parent's, so saving the parent with another SKU refreshes the
	 * variation's code too.
	 */
	public function test_saving_a_parent_refreshes_its_variations() {
		$parent   = WC_Helper_Product::create_variation_product();
		$child_id = $parent->get_children()[0];
		$child    = wc_get_product( $child_id );
		$child->set_sku( '' );
		$child->save();
		$parent->set_sku( 'parent-old' );
		$parent->save();
		$this->assertContains( $child_id, ( new Miguel_Product_Code_Resolver() )->get_product_code_details_map()['parent-old']['product_ids'] );

		$parent = wc_get_product( $parent->get_id() );
		$parent->set_sku( 'parent-new' );
		$parent->save();

		$map = ( new Miguel_Product_Code_Resolver() )->get_product_code_details_map();
		$this->assertContains( $child_id, $map['parent-new']['product_ids'] );
		$this->assertArrayNotHasKey( 'parent-old', $map );
	}

	/**
	 * Counts the resolver's catalogue queries from now on.
	 *
	 * @return callable Returns the count so far.
	 */
	private function count_catalogue_queries() {
		$count = 0;
		add_action( 'pre_get_posts', function ( $query ) use ( &$count ) {
			if ( array( 'product', 'product_variation' ) === $query->get( 'post_type' ) ) {
				++$count;
			}
		} );

		return function () use ( &$count ) {
			return $count;
		};
	}

	/**
	 * Test that debug logging is disabled by default.
	 */
	public function test_debug_log_is_disabled_by_default() {
		$upload_dir = wp_upload_dir();
		$log_file = trailingslashit( (string) $upload_dir['basedir'] ) . 'miguel-logs/miguel-debug-' . gmdate( 'd-m-Y' ) . '.log';
		$marker = 'unit-test-debug-marker-' . wp_generate_uuid4();

		$size_before = file_exists( $log_file ) ? filesize( $log_file ) : 0;
		$content_before = file_exists( $log_file ) ? file_get_contents( $log_file ) : '';

		Miguel::debug_log( $marker, array( 'source' => 'unit-test' ) );

		clearstatcache();
		$size_after = file_exists( $log_file ) ? filesize( $log_file ) : 0;
		$content_after = file_exists( $log_file ) ? file_get_contents( $log_file ) : '';

		$this->assertSame( $size_before, $size_after );
		$this->assertSame( $content_before, $content_after );
		$this->assertStringNotContainsString( $marker, (string) $content_after );
	}
}
