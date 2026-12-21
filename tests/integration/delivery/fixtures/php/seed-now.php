<?php
/**
 * Seed N fictitious subscribed contacts + one sending campaign + N queued
 * campaign jobs in NOW. Run: wp eval-file seed-now.php <count> <run-prefix>
 * Chunked multi-row inserts; job_key carries the run prefix for isolation.
 * Campaign snapshot meta mirrors EmailQueueTest::activate_campaign().
 */
global $wpdb;
// Args arrive via env (wp eval-file does not reliably populate $args here).
$seed_started_at = microtime( true );
$count = getenv( 'DELIVERY_SEED_COUNT' ) !== false && getenv( 'DELIVERY_SEED_COUNT' ) !== '' ? (int) getenv( 'DELIVERY_SEED_COUNT' ) : 0;
$run   = getenv( 'DELIVERY_SEED_RUN' ) !== false && getenv( 'DELIVERY_SEED_RUN' ) !== '' ? (string) getenv( 'DELIVERY_SEED_RUN' ) : 'run' . wp_generate_password( 6, false, false );
if ( $count < 0 ) { fwrite( STDERR, "count must be >= 0\n" ); exit( 2 ); }

\NowCRM\Support\Settings::update( array(
	'email_sending_enabled'    => true,
	'email_transport'          => 'wp_mail', // intercepted by delivery-capture mu-plugin
	'email_throttle_per_second' => (int) ( getenv( 'DELIVERY_RATE' ) ?: 5 ),
	'email_batch_size'         => (int) ( getenv( 'DELIVERY_BATCH' ) ?: 20 ),
) );

$now  = gmdate( 'Y-m-d H:i:s' );
$ct   = \NowCRM\Support\Schema::table( 'contacts' );
$jt   = \NowCRM\Support\Schema::table( 'email_jobs' );
$chunk = 500;
$inserted = 0;
for ( $off = 0; $off < $count; $off += $chunk ) {
	$n = min( $chunk, $count - $off );
	$vals = array(); $ph = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$id    = $off + $i + 1;
		$email = sprintf( '%s-%06d@example.test', $run, $id );
		$vals[] = array( $email, $email, 'Fixture', (string) $id, 'subscribed', $now, 'manual', $now, $now );
		$ph[]   = '(%s,%s,%s,%s,%s,%s,%s,%s,%s)';
	}
	foreach ( array_chunk( $vals, $chunk ) as $rows ) {
		$place = implode( ',', array_fill( 0, count( $rows ), $ph[0] ) );
		$flat  = array();
		foreach ( $rows as $r ) { $flat = array_merge( $flat, $r ); }
		// phpcs:disable WordPress.DB.PreparedSQL
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$ct} (email,email_normalized,first_name,last_name,status,status_changed_at,source,created_at,updated_at) VALUES {$place}", $flat ) );
		// phpcs:enable
	}
}
$inserted = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ct} WHERE email LIKE %s", $run . '-%@example.test' ) ); // phpcs:ignore

$campaign_id = 0; $contact_ids = array();
if ( $count > 0 ) {
	$campaign_id = (int) wp_insert_post( array(
		'post_type' => \NowCRM\Campaign\Campaigns::POST_TYPE, 'post_status' => 'draft',
		'post_title' => 'Delivery harness ' . $run, 'post_content' => '<p>Fixture</p>',
	), true );
	if ( is_wp_error( $campaign_id ) ) { fwrite( STDERR, $campaign_id->get_error_message() . "\n" ); exit( 1 ); }
	update_post_meta( $campaign_id, \NowCRM\Campaign\Campaigns::META_MODE, 'html' );
	update_post_meta( $campaign_id, \NowCRM\Campaign\Campaigns::META_HTML, wp_slash( '<p>Hello {{first_name}}</p>' ) );
	update_post_meta( $campaign_id, \NowCRM\Campaign\Campaigns::META_SUBJECT, 'Delivery harness subject' );
	update_post_meta( $campaign_id, \NowCRM\Campaign\Campaigns::META_AUDIENCE, wp_slash( (string) wp_json_encode( array( 'scope' => 'all', 'include' => array(), 'exclude' => array() ) ) ) );
	update_post_meta( $campaign_id, \NowCRM\Campaign\Campaigns::META_STATUS, \NowCRM\Campaign\Campaigns::STATUS_SENDING );
	update_post_meta( $campaign_id, \NowCRM\Campaign\Campaigns::META_SNAPSHOT, wp_slash( (string) wp_json_encode( \NowCRM\Campaign\Campaigns::snapshot( $campaign_id, \NowCRM\Campaign\Campaigns::draft( get_post( $campaign_id ) ) ) ) ) );

	$contact_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$ct} WHERE email LIKE %s ORDER BY id ASC", $run . '-%@example.test' ) ) ); // phpcs:ignore
	$has_phase_col = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND COLUMN_NAME='dispatch_phase'", $jt ) );
	foreach ( array_chunk( $contact_ids, $chunk ) as $ids ) {
		$rows = $wpdb->get_results( "SELECT id,email,first_name FROM {$ct} WHERE id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ")", ARRAY_A ); // phpcs:ignore
		$vals = array(); $ph = array();
		foreach ( $rows as $r ) {
			$key = "{$run}:campaign:{$campaign_id}:contact:{$r['id']}";
			$vals[] = array( $key, 'campaign', $campaign_id, (int) $r['id'], $r['email'], $r['first_name'], 'Delivery harness subject', 'queued', 10, $now, $now, $now );
			$ph[] = $has_phase_col
				? '(%s,%s,%d,%d,%s,%s,%s,%s,%d,%s,%s,%s,NULL)'
				: '(%s,%s,%d,%d,%s,%s,%s,%s,%d,%s,%s,%s)';
		}
		if ( ! $vals ) { continue; }
		$place = implode( ',', $ph );
		$flat  = array();
		foreach ( $vals as $v ) { $flat = array_merge( $flat, $v ); }
		$cols = $has_phase_col
			? '(job_key,kind,campaign_id,contact_id,recipient,recipient_name,subject,status,priority,available_at,created_at,updated_at,dispatch_phase)'
			: '(job_key,kind,campaign_id,contact_id,recipient,recipient_name,subject,status,priority,available_at,created_at,updated_at)';
		// phpcs:disable WordPress.DB.PreparedSQL
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$jt} {$cols} VALUES {$place}", $flat ) );
		// phpcs:enable
	}
}
$jobs = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$jt} WHERE job_key LIKE %s", $run . ':%' ) ); // phpcs:ignore
if ( $count > 0 && ( $jobs !== $count || $inserted !== $count ) ) {
	fwrite( STDERR, "seed-now FAIL: requested {$count} contacts/jobs, got contacts={$inserted} jobs={$jobs} run={$run}\n" );
	exit( 3 );
}
echo wp_json_encode( array( 'site' => 'now', 'run' => $run, 'campaign_id' => $campaign_id, 'contacts' => $inserted, 'jobs' => $jobs, 'dispatch_phase_column' => $has_phase_col ?? false, 'seed_started_at' => $seed_started_at, 'seed_finished_at' => microtime( true ) ) ) . "\n";
