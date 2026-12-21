<?php
/**
 * Separate-process worker entrypoint (NOT wp-cli): bootstraps WP directly so
 * the parent harness can SIGKILL this exact PID mid-flight.
 *
 * Usage (inside cli-<new|old|fluent> container):
 *   php worker.php <now-run|now-run-once|now-background|fluent-handle|now-claim-only> [--force] [count]
 * now-claim-only: claim N due jobs via EmailJobRepository (no dispatch),
 * signal ready AFTER the claim landed, then sleep until killed. Deterministic
 * claimed-phase setup for interruption.sh (host polling races a live worker).
 * Env: DELIVERY_PID_FILE (written with this pid after bootstrap),
 *      DELIVERY_READY_FILE (touched after bootstrap).
 * This file is a fixture, not plugin code; it tolerates old/new Queue APIs.
 */
$mode     = $argv[1] ?? '';
$force    = in_array( '--force', $argv, true );
$wp_load  = '/var/www/html/wp-load.php';
if ( ! file_exists( $wp_load ) ) { fwrite( STDERR, "wp-load.php not found\n" ); exit( 2 ); }
define( 'WP_USE_THEMES', false );
require $wp_load;

foreach ( array( 'DELIVERY_PID_FILE', 'DELIVERY_READY_FILE' ) as $env ) {
	if ( $f = getenv( $env ) ) {
		@file_put_contents( $f, (string) getmypid() );
	}
}
$result = array( 'mode' => $mode, 'pid' => getmypid() );
try {
	switch ( $mode ) {
		case 'now-run':
			( new \NowCRM\Email\Queue() )->run();
			break;
		case 'now-run-once':
			$q = new \NowCRM\Email\Queue();
			method_exists( $q, 'run_once' ) ? $q->run_once( $force ) : $q->run();
			break;
		case 'now-background':
			$q = new \NowCRM\Email\Queue();
			if ( method_exists( $q, 'run_background' ) ) { $q->run_background(); }
			else { $q->run(); } // old snapshot has no background endpoint
			break;
		case 'fluent-handle':
			( new \FluentCrm\App\Services\Libs\Mailer\Handler() )->handle();
			break;
		case 'now-claim-only':
			$count = 0;
			foreach ( $argv as $a ) {
				if ( is_numeric( $a ) ) { $count = (int) $a; }
			}
			if ( $count <= 0 && getenv( 'DELIVERY_CLAIM_COUNT' ) ) { $count = (int) getenv( 'DELIVERY_CLAIM_COUNT' ); }
			if ( $count <= 0 ) { fwrite( STDERR, "now-claim-only needs a positive count (argv or DELIVERY_CLAIM_COUNT)\n" ); exit( 2 ); }
			$token = bin2hex( random_bytes( 16 ) );
			$rows  = ( new \NowCRM\Email\EmailJobRepository() )->claim( $count, $token );
			$result['claim_count_requested'] = $count;
			$result['claimed']               = count( $rows );
			$result['claimed_ids']           = array_map( static function ( $r ) { return (int) $r['id']; }, $rows );
			$result['claim_token']           = $token;
			// Ready is (re)signalled only AFTER the claim is durable.
			if ( $f = getenv( 'DELIVERY_READY_FILE' ) ) { @file_put_contents( $f, (string) getmypid() ); }
			if ( $f = getenv( 'DELIVERY_CLAIM_FILE' ) ) { @file_put_contents( $f, wp_json_encode( $result ) ); }
			$result['ok'] = true;
			echo wp_json_encode( $result ) . "\n";
			fflush( STDOUT );
			while ( true ) { sleep( 1 ); } // park in claimed state until SIGKILL
			break;
		default:
			fwrite( STDERR, "unknown mode: {$mode}\n" ); exit( 2 );
	}
	$result['ok'] = true;
} catch ( \Throwable $e ) {
	$result['ok'] = false; $result['error'] = $e->getMessage();
}
echo wp_json_encode( $result ) . "\n";
