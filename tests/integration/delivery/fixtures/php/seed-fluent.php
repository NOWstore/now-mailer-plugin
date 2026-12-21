<?php
/**
 * Seed N fictitious FluentCRM subscribers + campaign_emails rows.
 * Run: wp eval-file seed-fluent.php <count> <run-prefix>
 * Rows are status='pending', scheduled_at in the past: exactly what
 * Handler/CampaignEmailIterator claims via lockClaimableIds.
 */
global $wpdb;
// Args arrive via env (wp eval-file does not reliably populate $args here).
$seed_started_at = microtime( true );
$count = getenv( 'DELIVERY_SEED_COUNT' ) !== false && getenv( 'DELIVERY_SEED_COUNT' ) !== '' ? (int) getenv( 'DELIVERY_SEED_COUNT' ) : 0;
$run   = getenv( 'DELIVERY_SEED_RUN' ) !== false && getenv( 'DELIVERY_SEED_RUN' ) !== '' ? (string) getenv( 'DELIVERY_SEED_RUN' ) : 'run' . wp_generate_password( 6, false, false );
if ( $count < 0 ) { fwrite( STDERR, "count must be >= 0\n" ); exit( 2 ); }

$sub_t  = $wpdb->prefix . 'fc_subscribers';
$camp_t = $wpdb->prefix . 'fc_campaign_emails';
$now    = gmdate( 'Y-m-d H:i:s' );
$chunk  = 500;
$cols   = implode( ',', array_map( 'esc_sql', $wpdb->get_col( "SHOW COLUMNS FROM {$sub_t}" ) ) ); // phpcs:ignore
// Only the widely-present columns are written; others take table defaults.
$sub_cols   = array_intersect( array( 'email', 'first_name', 'last_name', 'status', 'created_at', 'updated_at' ), explode( ',', $cols ) );
$sub_insert = implode( ',', $sub_cols );
$campaign_id = 0;

for ( $off = 0; $off < $count; $off += $chunk ) {
	$n = min( $chunk, $count - $off );
	$vals = array(); $ph = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$email = sprintf( '%s-%06d@example.test', $run, $off + $i + 1 );
		$row = array( 'email' => $email, 'first_name' => 'Fixture', 'last_name' => (string) ( $off + $i + 1 ), 'status' => 'subscribed', 'created_at' => $now, 'updated_at' => $now );
		$v = array(); foreach ( $sub_cols as $c ) { $v[] = $row[ $c ] ?? null; }
		$vals[] = $v; $ph[] = '(' . implode( ',', array_fill( 0, count( $v ), '%s' ) ) . ')';
	}
	$flat = array(); foreach ( $vals as $v ) { $flat = array_merge( $flat, $v ); }
	// phpcs:disable WordPress.DB.PreparedSQL
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$sub_t} ({$sub_insert}) VALUES " . implode( ',', $ph ), $flat ) );
	// phpcs:enable
}
$subscribers = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sub_t} WHERE email LIKE %s", $run . '-%@example.test' ) ); // phpcs:ignore
if ( $count > 0 ) {
	$campaign_id = (int) $wpdb->get_var( "SELECT COALESCE(MAX(campaign_id),0) FROM {$camp_t}" ); // phpcs:ignore
	$campaign_id = $campaign_id > 0 ? $campaign_id : 1;
	$ids = $wpdb->get_results( $wpdb->prepare( "SELECT id,email FROM {$sub_t} WHERE email LIKE %s ORDER BY id ASC", $run . '-%@example.test' ), ARRAY_A ); // phpcs:ignore
	foreach ( array_chunk( $ids, $chunk ) as $rows ) {
		$vals = array(); $ph = array();
		foreach ( $rows as $r ) {
			$vals[] = array( $campaign_id, 'campaign', (int) $r['id'], $r['email'], 'Delivery harness subject', '<p>Hello</p>', 'pending', $now, $now, $now );
			$ph[] = '(%d,%s,%d,%s,%s,%s,%s,%s,%s,%s)';
		}
		$flat = array(); foreach ( $vals as $v ) { $flat = array_merge( $flat, $v ); }
		// phpcs:disable WordPress.DB.PreparedSQL
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$camp_t} (campaign_id,email_type,subscriber_id,email_address,email_subject,email_body,status,scheduled_at,created_at,updated_at) VALUES " . implode( ',', $ph ), $flat ) );
		// phpcs:enable
	}
}
$emails = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$camp_t} WHERE email_address LIKE %s", $run . '-%@example.test' ) ); // phpcs:ignore
if ( $count > 0 && ( $emails !== $count || $subscribers !== $count ) ) {
	fwrite( STDERR, "seed-fluent FAIL: requested {$count}, got subscribers={$subscribers} campaign_emails={$emails} run={$run}\n" );
	exit( 3 );
}
echo wp_json_encode( array( 'site' => 'fluent', 'run' => $run, 'campaign_id' => $campaign_id, 'subscribers' => $subscribers, 'campaign_emails' => $emails, 'seed_started_at' => $seed_started_at, 'seed_finished_at' => microtime( true ) ) ) . "\n";
