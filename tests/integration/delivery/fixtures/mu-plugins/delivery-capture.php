<?php
/**
 * Delivery harness capture transport + egress block. Drop-in mu-plugin.
 *
 * - Intercepts every wp_mail() via pre_wp_mail, appends one JSONL record to
 *   $DELIVERY_CAPTURE_DIR/capture-<pid>.jsonl, optionally sleeps a fixed
 *   per-message delay, and returns true. Real mail is NEVER sent.
 * - Blocks every outbound HTTP request whose host is not the site's own host
 *   (the loopback background wake must keep working; everything else dies).
 * - DELIVERY_TRANSPORT_DELAY_MS: fixed sleep applied AFTER the capture record
 *   is flushed, i.e. the message is "accepted by the provider" but the caller
 *   has not yet written its local result.
 * - DELIVERY_DELAY_BEFORE_CAPTURE_MS: fixed sleep applied BEFORE the capture
 *   record is flushed (message still in transport, provider has not accepted).
 *   Killing during this sleep models the dispatching-before-accept phase,
 *   distinct from DELIVERY_KILL_AFTER_CAPTURE=1 (accepted-but-not-recorded).
 * - DELIVERY_KILL_AFTER_CAPTURE=1: posix_kill(SIGKILL) self right after the
 *   record flush (used by interruption phases; worker must be disposable).
 *
 * @package NowCRM\DeliveryHarness
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'pre_wp_mail',
	static function ( $short, $atts ) {
		$before_ms = (int) ( getenv( 'DELIVERY_DELAY_BEFORE_CAPTURE_MS' ) ?: 0 );
		if ( $before_ms > 0 ) {
			usleep( $before_ms * 1000 ); // in-flight, provider has not accepted yet
		}
		$dir = getenv( 'DELIVERY_CAPTURE_DIR' ) ?: '/delivery-capture';
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0777, true );
		}
		$record = array(
			'ts'         => microtime( true ),
			'pid'        => getmypid(),
			'to'         => array_values( (array) ( $atts['to'] ?? array() ) ),
			'subject'    => (string) ( $atts['subject'] ?? '' ),
			'message_id' => '',
		);
		foreach ( (array) ( $atts['headers'] ?? array() ) as $h ) {
			if ( stripos( $h, 'Message-ID:' ) === 0 ) {
				$record['message_id'] = trim( substr( $h, strlen( 'Message-ID:' ) ) );
			}
		}
		$file = rtrim( $dir, '/' ) . '/capture-' . getmypid() . '.jsonl';
		$fp   = @fopen( $file, 'a' );
		if ( $fp ) {
			fwrite( $fp, wp_json_encode( $record ) . "\n" );
			fflush( $fp );
			fclose( $fp );
		}
		if ( getenv( 'DELIVERY_KILL_AFTER_CAPTURE' ) === '1' && function_exists( 'posix_kill' ) ) {
			posix_kill( getmypid(), 9 );
		}
		$delay_ms = (int) ( getenv( 'DELIVERY_TRANSPORT_DELAY_MS' ) ?: 0 );
		if ( $delay_ms > 0 ) {
			usleep( $delay_ms * 1000 );
		}
		return true;
	},
	10,
	2
);

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		$own    = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$ok     = array( $own, 'localhost', '127.0.0.1', 'wp-new', 'wp-old', 'wp-fluent' );
		if ( $host && ! in_array( $host, $ok, true ) ) {
			return new WP_Error( 'delivery_harness_blocked_external', 'External egress blocked by delivery harness: ' . $host );
		}
		return $pre;
	},
	10,
	3
);
