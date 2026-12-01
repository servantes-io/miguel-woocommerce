<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * The time a request of Miguel's spends in each step, written as one line to the WooCommerce log (source `miguel`).
 *
 * Always on: it is how a shop's log shows where a slow create or preview went.
 *
 * @package Miguel
 */
class Miguel_Request_Timing {

	/**
	 * What is timed, the line's start ("Order create").
	 *
	 * @var string
	 */
	private string $what;

	/**
	 * Step => seconds, null for a step the request did not reach.
	 *
	 * @var array
	 */
	private array $steps = array();

	/**
	 * Step => microtime it began.
	 *
	 * @var array
	 */
	private array $begun = array();

	/**
	 * Appended to the status, e.g. " (key ABC)".
	 *
	 * @var string
	 */
	private string $detail = '';

	/**
	 * Microtime the handler started.
	 *
	 * @var float
	 */
	private float $handler_start;

	/**
	 * Start timing; call first thing in the handler.
	 *
	 * @param string   $what  What is timed.
	 * @param string[] $steps The steps, in the order the line lists them.
	 */
	public function __construct( $what, array $steps ) {
		$this->handler_start = microtime( true );
		$this->what          = $what;
		foreach ( $steps as $step ) {
			$this->steps[ $step ] = null;
		}
	}

	/**
	 * A step begins.
	 *
	 * @param string $step Step.
	 */
	public function begin( $step ) {
		$this->begun[ $step ] = microtime( true );
	}

	/**
	 * A step ends.
	 *
	 * @param string $step Step.
	 */
	public function end( $step ) {
		if ( isset( $this->begun[ $step ] ) ) {
			$this->steps[ $step ] = microtime( true ) - $this->begun[ $step ];
		}
	}

	/**
	 * Name the request in the line, e.g. by its idempotency key.
	 *
	 * @param string $detail Appended to the status, e.g. " (key ABC)".
	 */
	public function describe( $detail ) {
		$this->detail = (string) $detail;
	}

	/**
	 * Write the line: "<what> <status><detail>: to_handler 0.012 s, <step> 1.234 s, ..., total 2.345 s", a step
	 * the request did not reach shown as "-". Never throws.
	 *
	 * @param WP_REST_Response|WP_Error|mixed $result The handler's result.
	 */
	public function log( $result ) {
		try {
			$now           = microtime( true );
			$request_start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : $this->handler_start;
			$request_start = min( $request_start, $this->handler_start );

			$parts = array( 'to_handler ' . self::seconds( $this->handler_start - $request_start ) );
			foreach ( $this->steps as $step => $seconds ) {
				$parts[] = $step . ' ' . ( null === $seconds ? '-' : self::seconds( $seconds ) );
			}
			$parts[] = 'total ' . self::seconds( $now - $request_start );

			Miguel::log( sprintf( '%1$s %2$d%3$s: %4$s', $this->what, self::status_of( $result ), $this->detail, implode( ', ', $parts ) ) );
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * Seconds with milliseconds, "1.234 s".
	 *
	 * @param float $seconds Seconds.
	 * @return string
	 */
	private static function seconds( $seconds ) {
		return sprintf( '%.3f s', max( 0, $seconds ) );
	}

	/**
	 * The HTTP status of a handler's result.
	 *
	 * @param mixed $result Result.
	 * @return int
	 */
	private static function status_of( $result ) {
		if ( $result instanceof WP_REST_Response ) {
			return $result->get_status();
		}
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();

			return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
		}

		return 500;
	}
}
