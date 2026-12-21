<?php
/**
 * Measured-result report. Run inside a cli-* container:
 *   wp eval-file report.php <now|fluent> [run-prefix]
 * Emits one JSON object: capture totals (unique/dup recipients, first/last
 * timestamps, first->last elapsed, effective rate) + DB status counts
 * (including dispatch_phase histogram when the column exists).
 */
global $wpdb;
// Args arrive via env (wp eval-file does not reliably populate $args here).
// Branch fallback: NOW schema present -> now, otherwise fluent.
$site = getenv( 'DELIVERY_REPORT_SITE' ) !== false && getenv( 'DELIVERY_REPORT_SITE' ) !== '' ? (string) getenv( 'DELIVERY_REPORT_SITE' ) : '';
$run  = getenv( 'DELIVERY_REPORT_RUN' ) !== false && getenv( 'DELIVERY_REPORT_RUN' ) !== '' ? (string) getenv( 'DELIVERY_REPORT_RUN' ) : '';
if ( '' === $site ) {
	$now_table = $wpdb->prefix . 'nowcrm_email_jobs';
	$site      = ( $wpdb->get_var( "SHOW TABLES LIKE '{$now_table}'" ) === $now_table ) ? 'now' : 'fluent'; // phpcs:ignore
}
define( 'WP_USE_THEMES', false );

$dir    = getenv( 'DELIVERY_CAPTURE_DIR' ) ?: '/delivery-capture';
$events = array();
foreach ( glob( rtrim( $dir, '/' ) . '/capture-*.jsonl' ) ?: array() as $file ) {
	foreach ( (array) file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
		$r = json_decode( $line, true );
		if ( is_array( $r ) && isset( $r['ts'] ) ) { $events[] = $r; }
	}
}
usort( $events, static function ( $a, $b ) { return $a['ts'] <=> $b['ts']; } );
$recips = array();
foreach ( $events as $e ) { foreach ( (array) ( $e['to'] ?? array() ) as $to ) { $recips[] = (string) $to; } }
$unique   = array_values( array_unique( $recips ) );
$first    = $events ? (float) $events[0]['ts'] : null;
$last     = $events ? (float) end( $events )['ts'] : null;
$elapsed  = ( null !== $first && null !== $last ) ? max( 0.0, $last - $first ) : 0.0;

$report = array(
	'site'               => $site,
	'run'                => $run,
	'captured_messages'  => count( $events ),
	'captured_recipients' => count( $recips ),
	'unique_recipients'  => count( $unique ),
	'duplicate_recipients' => count( $recips ) - count( $unique ),
	'first_at'           => $first,
	'last_at'            => $last,
	'elapsed_first_to_last_s' => $elapsed,
	// (N-1)/elapsed is the first-to-last completion rate the plan specifies.
	'rate_first_to_last_per_s' => $elapsed > 0 && count( $unique ) > 1 ? ( count( $unique ) - 1 ) / $elapsed : null,
	'db'                 => array(),
);

if ( 'fluent' === $site ) {
	$t = $wpdb->prefix . 'fc_campaign_emails';
	if ( $wpdb->get_var( "SHOW TABLES LIKE '{$t}'" ) === $t ) { // phpcs:ignore
		$report['db']['by_status'] = (array) $wpdb->get_results( "SELECT status, COUNT(*) c FROM {$t} GROUP BY status", OBJECT_K ); // phpcs:ignore
	}
} else {
	$t = \NowCRM\Support\Schema::table( 'email_jobs' );
	if ( $wpdb->get_var( "SHOW TABLES LIKE '{$t}'" ) === $t ) { // phpcs:ignore
		$where = $run !== '' ? $wpdb->prepare( 'WHERE job_key LIKE %s', $run . ':%' ) : ''; // phpcs:ignore
		$report['db']['by_status'] = (array) $wpdb->get_results( "SELECT status, COUNT(*) c FROM {$t} {$where} GROUP BY status", OBJECT_K ); // phpcs:ignore
		$has_phase = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND COLUMN_NAME='dispatch_phase'", $t ) );
		if ( $has_phase ) {
			$report['db']['by_dispatch_phase'] = (array) $wpdb->get_results( "SELECT COALESCE(dispatch_phase,'NULL') p, status, COUNT(*) c FROM {$t} {$where} GROUP BY p,status", OBJECT_K ); // phpcs:ignore
		}
		$report['db']['health'] = array(
			'last_success_at' => (int) get_option( \NowCRM\Email\WorkerHealth::OPTION, 0 ),
		);
		if ( method_exists( '\NowCRM\Email\WorkerHealth', 'status' ) ) {
			$report['db']['health_snapshot'] = \NowCRM\Email\WorkerHealth::status();
		}
	}
}
echo wp_json_encode( $report, JSON_PRETTY_PRINT ) . "\n";
