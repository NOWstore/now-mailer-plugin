<?php
/**
 * WorkerWake: non-blocking loopback wake with single-use site-bound token,
 * pending-wake dedup, timed fallback (incl. lost loopback) and backoff.
 *
 * @package NowCRM
 */

use NowCRM\Email\Queue;
use NowCRM\Email\WorkerWake;

/**
 * @covers \NowCRM\Email\WorkerWake
 */
final class WorkerWakeTest extends NowCrmTestCase {

	private object $queue;
	private array $http_calls = array();
	private ?Closure $http_filter = null;

	public function set_up(): void {
		parent::set_up();

		$this->queue = new class() {
			public int $background_runs = 0;
			public int $run_calls       = 0;

			public function run_background(): void {
				++$this->background_runs;
			}

			public function run(): void {
				++$this->run_calls;
			}
		};
		WorkerWake::register( $this->queue );
		$this->clear_state();
	}

	public function tear_down(): void {
		if ( null !== $this->http_filter ) {
			remove_filter( 'pre_http_request', $this->http_filter, 10 );
			$this->http_filter = null;
		}
		$this->clear_state();

		parent::tear_down();
	}

	private function clear_state(): void {
		$this->http_calls = array();
		$this->reset_wake_request_state();
		$this->unschedule_timed_events();
		foreach ( array( WorkerWake::TOKEN_HASH_OPTION, WorkerWake::TOKEN_EXP_OPTION, WorkerWake::TOKEN_SITE_OPTION, WorkerWake::PENDING_OPTION ) as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Forget which slot this (simulated) request owns, as a fresh PHP
	 * request would start with no claimed or consumed slot.
	 */
	private function reset_wake_request_state(): void {
		foreach ( array( 'claimed_slot', 'consumed_slot' ) as $property ) {
			$reflection = new ReflectionProperty( WorkerWake::class, $property );
			$reflection->setAccessible( true );
			$reflection->setValue( null, null );
		}
	}

	private function unschedule_timed_events(): void {
		wp_clear_scheduled_hook( Queue::HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Queue::HOOK, array(), Queue::GROUP );
		}
	}

	/**
	 * Intercept loopback HTTP. $result is the pre_http_request return value.
	 */
	private function intercept_http( $result ): void {
		$this->http_filter = function ( $pre, $args, $url ) use ( $result ) {
			$this->http_calls[] = array(
				'url'  => $url,
				'args' => $args,
			);
			return $result;
		};
		add_filter( 'pre_http_request', $this->http_filter, 10, 3 );
	}

	private function ok_response(): array {
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	private function next_timed_at(): ?int {
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$next = as_next_scheduled_action( Queue::HOOK, array(), Queue::GROUP );
			if ( is_numeric( $next ) ) {
				return (int) $next;
			}
		}
		$next = wp_next_scheduled( Queue::HOOK );
		return $next ? (int) $next : null;
	}

	private function captured_token(): string {
		$this->assertNotEmpty( $this->http_calls, 'Expected a loopback wake request.' );
		$args = $this->http_calls[0]['args'];
		$token = $args['headers']['X-NowCRM-Wake'] ?? ( $args['body']['wake_token'] ?? '' );
		$this->assertIsString( $token );
		$this->assertNotSame( '', $token );
		return $token;
	}

	public function test_immediate_schedule_is_nonblocking_deduped_and_never_puts_token_in_url(): void {
		$this->intercept_http( $this->ok_response() );

		WorkerWake::schedule( 0 );
		WorkerWake::schedule( 0 );

		$this->assertCount( 1, $this->http_calls, 'Second immediate wake must be deduped while the first is pending.' );

		$call = $this->http_calls[0];
		$this->assertFalse( $call['args']['blocking'] );
		$this->assertTrue( $call['args']['sslverify'] );
		$this->assertStringContainsString( '/wp-admin/admin-post.php', $call['url'] );
		$this->assertStringStartsWith( site_url(), $call['url'] );

		$token = $this->captured_token();
		$this->assertStringNotContainsString( $token, $call['url'], 'Token must not appear in the URL.' );
		$this->assertSame( 64, strlen( $token ) );

		// Only the hash is stored; the timed fallback is in place.
		$this->assertSame( hash( 'sha256', $token ), get_option( WorkerWake::TOKEN_HASH_OPTION ) );
		$this->assertNotSame( $token, get_option( WorkerWake::TOKEN_HASH_OPTION ) );
		$this->assertGreaterThanOrEqual( time() + 55, $this->next_timed_at() );
		$this->assertLessThanOrEqual( time() + 60, $this->next_timed_at() );
	}

	public function test_delayed_schedule_uses_timed_fallback_only_and_never_early(): void {
		$this->intercept_http( $this->ok_response() );

		WorkerWake::schedule( 300 );
		$this->assertCount( 0, $this->http_calls );

		$next = $this->next_timed_at();
		$this->assertNotNull( $next );
		$this->assertGreaterThanOrEqual( time() + 295, $next );

		// An earlier due time must not be blocked by the later schedule.
		WorkerWake::schedule( 5 );
		$this->assertCount( 0, $this->http_calls );
		$next = $this->next_timed_at();
		$this->assertGreaterThanOrEqual( time(), $next );
		$this->assertLessThanOrEqual( time() + 5, $next );
	}

	public function test_backoff_is_timed_only_and_releases_pending_slot(): void {
		$this->intercept_http( $this->ok_response() );

		WorkerWake::schedule( 0 );
		$this->assertCount( 1, $this->http_calls );

		WorkerWake::backoff( 600 );
		$this->assertCount( 1, $this->http_calls, 'Backoff must not fire a loopback request.' );
		$this->assertFalse( (bool) get_option( WorkerWake::PENDING_OPTION, false ) );

		// The earlier timed fallback from schedule() must be left untouched:
		// backoff never clears timed events that may belong to a pending wake.
		$next = $this->next_timed_at();
		$this->assertNotNull( $next );
		$this->assertGreaterThanOrEqual( time() + 55, $next );
		$this->assertLessThanOrEqual( time() + 60, $next );
	}

	public function test_lost_loopback_falls_back_to_timed_schedule_and_can_retry(): void {
		$this->intercept_http( new WP_Error( 'http_request_failed', 'blocked' ) );

		WorkerWake::schedule( 0 );
		$this->assertCount( 1, $this->http_calls );

		// Slot and token released, timed fallback present.
		$this->assertFalse( (bool) get_option( WorkerWake::PENDING_OPTION, false ) );
		$this->assertFalse( (bool) get_option( WorkerWake::TOKEN_HASH_OPTION, false ) );
		$next = $this->next_timed_at();
		$this->assertNotNull( $next, 'Lost loopback must leave a timed fallback.' );
		$this->assertLessThanOrEqual( time() + 60, $next );

		// A later schedule may wake again immediately.
		remove_filter( 'pre_http_request', $this->http_filter, 10 );
		$this->intercept_http( $this->ok_response() );
		WorkerWake::schedule( 0 );
		$this->assertCount( 2, $this->http_calls );
	}

	public function test_endpoint_registration_and_single_use_token_runs_background_once(): void {
		$this->assertNotFalse( has_action( 'admin_post_nopriv_' . WorkerWake::ACTION ) );

		$this->intercept_http( $this->ok_response() );
		WorkerWake::schedule( 0 );
		$token = $this->captured_token();

		$this->assertTrue( WorkerWake::handle_wake( $token ) );
		$this->assertSame( 1, $this->queue->background_runs );
		$this->assertSame( 0, $this->queue->run_calls );
		$this->assertFalse( (bool) get_option( WorkerWake::TOKEN_HASH_OPTION, false ), 'Token must be consumed.' );
		$this->assertFalse( (bool) get_option( WorkerWake::PENDING_OPTION, false ), 'Pending slot must be released.' );

		// Replay of the same token is rejected and does not re-run.
		$this->assertFalse( WorkerWake::handle_wake( $token ) );
		$this->assertSame( 1, $this->queue->background_runs );
	}

	public function test_endpoint_rejects_wrong_expired_and_foreign_site_tokens(): void {
		$this->intercept_http( $this->ok_response() );

		WorkerWake::schedule( 0 );
		$token = $this->captured_token();

		$this->assertFalse( WorkerWake::handle_wake( str_repeat( '0', 64 ) ) );
		$this->assertSame( 0, $this->queue->background_runs );

		// Expired: even the correct token no longer runs the worker.
		update_option( WorkerWake::TOKEN_EXP_OPTION, time() - 1, false );
		$this->assertFalse( WorkerWake::handle_wake( $token ) );
		$this->assertSame( 0, $this->queue->background_runs );

		// Foreign site: fresh token bound to another blog is rejected.
		$this->clear_state();
		WorkerWake::schedule( 0 );
		$token = $this->captured_token();
		update_option( WorkerWake::TOKEN_SITE_OPTION, get_current_blog_id() + 999, false );
		$this->assertFalse( WorkerWake::handle_wake( $token ) );
		$this->assertSame( 0, $this->queue->background_runs );
	}

	public function test_empty_http_result_releases_slot_and_token(): void {
		$this->intercept_http( array() );

		WorkerWake::schedule( 0 );
		$this->assertCount( 1, $this->http_calls );
		$this->assertFalse( (bool) get_option( WorkerWake::PENDING_OPTION, false ), 'Array without response must release the slot.' );
		$this->assertFalse( (bool) get_option( WorkerWake::TOKEN_HASH_OPTION, false ), 'Array without response must release the token.' );
		$this->assertNotNull( $this->next_timed_at(), 'Timed fallback must remain.' );
	}

	public function test_failed_loopback_preserves_rotated_site_binding(): void {
		// During the (failing) loopback, a newer token binding rotates the
		// stored site value: cleanup of our token must compare-delete the
		// site against our snapshot, preserving the newer binding.
		$rotated_site = get_current_blog_id() + 999;
		$this->http_filter = function ( $pre, $args, $url ) use ( $rotated_site ) {
			$this->http_calls[] = array(
				'url'  => $url,
				'args' => $args,
			);
			update_option( WorkerWake::TOKEN_SITE_OPTION, $rotated_site, false );
			return new WP_Error( 'http_request_failed', 'blocked' );
		};
		add_filter( 'pre_http_request', $this->http_filter, 10, 3 );

		WorkerWake::schedule( 0 );

		$this->assertCount( 1, $this->http_calls );
		$this->assertFalse( (bool) get_option( WorkerWake::TOKEN_HASH_OPTION, false ), 'Our token hash must be released.' );
		$this->assertSame( $rotated_site, (int) get_option( WorkerWake::TOKEN_SITE_OPTION, 0 ), 'A rotated site binding must be preserved by compare-delete.' );
	}

	public function test_duplicate_claim_does_not_invalidate_active_token(): void {
		$this->intercept_http( $this->ok_response() );

		WorkerWake::schedule( 0 );
		$token = $this->captured_token();
		WorkerWake::schedule( 0 );

		$this->assertCount( 1, $this->http_calls );
		$this->assertTrue( WorkerWake::handle_wake( $token ), 'Duplicate claim must not invalidate the active token.' );
		$this->assertSame( 1, $this->queue->background_runs );
	}

	public function test_expired_slot_is_rotated_and_stale_token_replaced(): void {
		$this->intercept_http( $this->ok_response() );

		WorkerWake::schedule( 0 );
		$stale = $this->captured_token();

		// Expire the slot; the next claim CAS-rotates it and replaces the
		// stale token under the new slot expiry.
		update_option( WorkerWake::PENDING_OPTION, time() - 1, false );
		WorkerWake::schedule( 0 );
		$this->assertCount( 2, $this->http_calls );
		$fresh = $this->http_calls[1]['args']['headers']['X-NowCRM-Wake'] ?? '';
		$this->assertNotSame( '', $fresh );
		$this->assertNotSame( $stale, $fresh );

		$this->assertFalse( WorkerWake::handle_wake( $stale ) );
		$this->assertSame( 0, $this->queue->background_runs );
		$this->assertTrue( WorkerWake::handle_wake( $fresh ) );
		$this->assertSame( 1, $this->queue->background_runs );
	}

	public function test_continuation_slot_rotated_before_consume_is_preserved(): void {
		$this->intercept_http( $this->ok_response() );

		WorkerWake::schedule( 0 );
		$token = $this->captured_token();

		// A continuation raced in and rotated the slot to a NEW value.
		$rotated = time() + 999;
		update_option( WorkerWake::PENDING_OPTION, $rotated, false );

		$this->assertTrue( WorkerWake::handle_wake( $token ) );
		$this->assertSame( 1, $this->queue->background_runs );
		$this->assertSame( $rotated, (int) get_option( WorkerWake::PENDING_OPTION, 0 ), 'Consumed-slot cleanup must not delete a rotated continuation slot.' );
	}

	public function test_backoff_preserves_raced_continuation_slot(): void {
		$this->intercept_http( $this->ok_response() );

		WorkerWake::schedule( 0 );
		$this->captured_token();

		// Continuation rotated the slot after our claim.
		$rotated = time() + 999;
		update_option( WorkerWake::PENDING_OPTION, $rotated, false );

		WorkerWake::backoff( 600 );

		$this->assertSame( $rotated, (int) get_option( WorkerWake::PENDING_OPTION, 0 ), 'Backoff must preserve a raced continuation pending wake.' );
		$next = $this->next_timed_at();
		$this->assertNotNull( $next );
		$this->assertLessThanOrEqual( time() + 60, $next, 'Backoff must not clear the continuation timed fallback.' );
	}

	public function test_backoff_without_owned_slot_preserves_foreign_slot_and_earlier_timed_event(): void {
		$this->intercept_http( $this->ok_response() );

		// Another request's live pending wake plus its timed fallback; this
		// request owns no slot (fresh-request statics from set_up()).
		$foreign = time() + 999;
		update_option( WorkerWake::PENDING_OPTION, $foreign, false );
		WorkerWake::schedule( 60 );
		$earliest_before = $this->next_timed_at();
		$this->assertNotNull( $earliest_before );

		WorkerWake::backoff( 600 );

		$this->assertCount( 0, $this->http_calls, 'Backoff must not fire a loopback request.' );
		$this->assertSame( $foreign, (int) get_option( WorkerWake::PENDING_OPTION, 0 ), 'Backoff without an owned slot must not delete a foreign pending slot.' );
		$this->assertSame( $earliest_before, $this->next_timed_at(), 'Backoff must not clear an earlier timed event.' );
	}

	public function test_backoff_by_owner_schedules_timed_fallback_when_none_earlier(): void {
		$this->intercept_http( $this->ok_response() );

		WorkerWake::schedule( 0 );
		$this->assertCount( 1, $this->http_calls );

		// Remove schedule()'s own fallback so no earlier timed event exists.
		$this->unschedule_timed_events();
		$this->assertNull( $this->next_timed_at() );

		WorkerWake::backoff( 600 );

		$this->assertCount( 1, $this->http_calls, 'Backoff must not fire a loopback request.' );
		$this->assertFalse( (bool) get_option( WorkerWake::PENDING_OPTION, false ), 'Owner backoff must release only its own slot.' );
		$next = $this->next_timed_at();
		$this->assertNotNull( $next );
		$this->assertGreaterThanOrEqual( time() + 595, $next );
		$this->assertLessThanOrEqual( time() + 600, $next );
	}

	public function test_loopback_timeout_defaults_to_one_second_and_is_filter_clamped(): void {
		$this->intercept_http( $this->ok_response() );

		WorkerWake::schedule( 0 );
		$this->assertCount( 1, $this->http_calls );

		$args = $this->http_calls[0]['args'];
		$this->assertGreaterThanOrEqual( 0.5, (float) $args['timeout'] );
		$this->assertEqualsWithDelta( 1.0, (float) $args['timeout'], 0.001 );
		$this->assertFalse( $args['blocking'] );
		$this->assertTrue( $args['sslverify'] );
		$this->assertStringNotContainsString( $this->captured_token(), $this->http_calls[0]['url'], 'Token must not appear in the URL.' );

		// The filter is respected...
		$this->clear_state();
		$filter = static function () {
			return 2.5;
		};
		add_filter( 'nowcrm_worker_wake_timeout', $filter );
		try {
			WorkerWake::schedule( 0 );
		} finally {
			remove_filter( 'nowcrm_worker_wake_timeout', $filter );
		}
		$this->assertCount( 1, $this->http_calls );
		$this->assertEqualsWithDelta( 2.5, (float) $this->http_calls[0]['args']['timeout'], 0.001 );

		// ...and clamped to at least half a second.
		$this->clear_state();
		$filter = static function () {
			return 0;
		};
		add_filter( 'nowcrm_worker_wake_timeout', $filter );
		try {
			WorkerWake::schedule( 0 );
		} finally {
			remove_filter( 'nowcrm_worker_wake_timeout', $filter );
		}
		$this->assertCount( 1, $this->http_calls );
		$this->assertEqualsWithDelta( 0.5, (float) $this->http_calls[0]['args']['timeout'], 0.001 );
	}

	public function test_handle_wake_reads_token_from_request_body(): void {
		$this->intercept_http( $this->ok_response() );
		WorkerWake::schedule( 0 );
		$token = $this->captured_token();

		$_POST['wake_token'] = $token; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- test input for the endpoint reader.
		try {
			$this->assertTrue( WorkerWake::handle_wake() );
		} finally {
			unset( $_POST['wake_token'] );
		}
		$this->assertSame( 1, $this->queue->background_runs );
	}
}
