<?php
/**
 * Worker health: successful tick recording, schedule states, and queue counts.
 *
 * @package NowCRM
 */

use NowCRM\Email\EmailJobRepository;
use NowCRM\Email\Queue;
use NowCRM\Email\WorkerHealth;
use NowCRM\Support\Schema;

/**
 * @covers \NowCRM\Email\WorkerHealth
 */
final class WorkerHealthTest extends NowCrmTestCase {

	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->clear_schedule();
		delete_option( WorkerHealth::OPTION );
		delete_option( WorkerHealth::METRICS_OPTION );
	}

	public function tear_down(): void {
		$this->clear_schedule();
		delete_option( WorkerHealth::OPTION );
		delete_option( WorkerHealth::METRICS_OPTION );

		parent::tear_down();
	}

	public function test_record_stores_the_current_utc_time_without_autoload(): void {
		$status = WorkerHealth::status();
		$this->assertNull( $status['last_success_at'] );

		$before = time();
		WorkerHealth::record();
		$after = time();

		$stored = (int) get_option( WorkerHealth::OPTION, 0 );

		$this->assertGreaterThanOrEqual( $before, $stored );
		$this->assertLessThanOrEqual( $after, $stored );

		$status = WorkerHealth::status();
		$this->assertSame( $stored, $status['last_success_at'] );

		global $wpdb;

		$autoload = $wpdb->get_var(
			$wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", WorkerHealth::OPTION )
		);

		$this->assertContains( $autoload, array( 'off', 'no' ) );
	}

	public function test_status_separates_absent_schedule_from_a_false_value(): void {
		$status = WorkerHealth::status();

		$this->assertSame( 'none', $status['scheduler'] );
		$this->assertNull( $status['next_scheduled_at'] );
		$this->assertFalse( $status['overdue'] );
	}

	public function test_status_marks_a_past_next_run_as_overdue(): void {
		wp_schedule_single_event( time() - 600, Queue::CRON );

		$status = WorkerHealth::status();

		$this->assertSame( 'wp-cron', $status['scheduler'] );
		$this->assertIsInt( $status['next_scheduled_at'] );
		$this->assertTrue( $status['overdue'] );
	}

	public function test_status_does_not_mark_a_future_next_run_as_overdue(): void {
		wp_schedule_single_event( time() + 60, Queue::CRON );

		$status = WorkerHealth::status();

		$this->assertSame( 'wp-cron', $status['scheduler'] );
		$this->assertFalse( $status['overdue'] );
	}

	public function test_status_counts_due_needs_review_and_total_from_the_queue(): void {
		$repo = new EmailJobRepository();

		$queued = $repo->enqueue(
			array(
				'job_key'   => 'health-queued',
				'kind'      => 'custom',
				'recipient' => 'queued@example.test',
				'subject'   => 'Queued',
			)
		);
		$failed = $repo->enqueue(
			array(
				'job_key'   => 'health-failed',
				'kind'      => 'custom',
				'recipient' => 'failed@example.test',
				'subject'   => 'Failed',
			)
		);

		$this->assertIsInt( $queued );
		$this->assertIsInt( $failed );

		global $wpdb;

		$wpdb->update(
			Schema::table( 'email_jobs' ),
			array( 'status' => EmailJobRepository::STATUS_FAILED ),
			array( 'id' => (int) $failed )
		);

		$status = WorkerHealth::status();

		$this->assertSame( 1, $status['due'] );
		$this->assertSame( 1, $status['needs_review'] );
		$this->assertSame( 2, $status['total'] );
	}

	public function test_record_stores_aggregate_metrics_and_derived_rates(): void {
		WorkerHealth::record(
			array(
				'progress'      => 30,
				'elapsed_ms'    => 6000,
				'transport_ms'  => 3000,
				'batch_wait_ms' => 120,
				'batches'       => 2,
				'source'        => 'background',
				'reason'        => 'time_limit',
			)
		);

		$status = WorkerHealth::status();

		$this->assertSame( 30, $status['progress'] );
		$this->assertSame( 6000, $status['elapsed_ms'] );
		$this->assertSame( 3000, $status['transport_ms'] );
		$this->assertSame( 120, $status['batch_wait_ms'] );
		$this->assertSame( 2, $status['batches'] );
		$this->assertSame( 'background', $status['source'] );
		$this->assertSame( 'time_limit', $status['reason'] );
		$this->assertSame( 300.0, $status['delivery_per_minute'] );
		$this->assertSame( 100.0, $status['per_delivery_ms'] );
		$this->assertIsInt( $status['last_progress_at'] );
		$this->assertTrue( $status['idle'] );
		$this->assertFalse( $status['stalled'] );
	}

	public function test_record_without_progress_keeps_last_progress_and_sanitizes_input(): void {
		WorkerHealth::record( array( 'progress' => 5, 'transport_ms' => 500, 'source' => 'cron' ) );
		$progress_at = WorkerHealth::status()['last_progress_at'];

		WorkerHealth::record(
			array(
				'progress'          => -3,
				'terminal_outcomes' => -2,
				'elapsed_ms'        => 'nope',
				'transport_ms'      => -1,
				'batch_wait_ms'     => 10,
				'source'            => 'evil-source',
				'reason'            => 'Bad Reason!',
			)
		);

		$status = WorkerHealth::status();

		$this->assertSame( $progress_at, $status['last_progress_at'] );
		$this->assertSame( 0, $status['progress'] );
		$this->assertSame( 0, $status['terminal_outcomes'] );
		$this->assertSame( 0, $status['elapsed_ms'] );
		$this->assertSame( '', $status['source'] );
		$this->assertSame( 'badreason', $status['reason'] );
		$this->assertNull( $status['delivery_per_minute'] );
		// Cumulative totals still reflect the first successful tick only.
		$this->assertSame( 100.0, $status['per_delivery_ms'] );
	}

	public function test_terminal_outcomes_count_as_progress_without_inflating_delivery_rates(): void {
		$repo = new EmailJobRepository();
		$repo->enqueue(
			array(
				'job_key'   => 'health-terminal-progress',
				'kind'      => 'custom',
				'recipient' => 'terminal@example.test',
				'subject'   => 'Terminal',
			)
		);

		// A tick that resolves due work to a terminal outcome (e.g. suppressed
		// before dispatch) made progress even with zero transport attempts.
		WorkerHealth::record( array( 'progress' => 0, 'terminal_outcomes' => 2, 'elapsed_ms' => 1000 ) );

		$status = WorkerHealth::status();

		$this->assertSame( 2, $status['terminal_outcomes'] );
		$this->assertIsInt( $status['last_progress_at'] );
		$this->assertFalse( $status['stalled'] );
		// Delivery rates stay transport-based: no attempts, no rate.
		$this->assertNull( $status['delivery_per_minute'] );
		$this->assertNull( $status['per_delivery_ms'] );
	}

	public function test_failure_records_reason_without_a_success_heartbeat(): void {
		WorkerHealth::failure( 'DB Error!' );

		$status = WorkerHealth::status();

		$this->assertNull( $status['last_success_at'] );
		$this->assertNull( $status['last_progress_at'] );
		$this->assertIsInt( $status['last_failure_at'] );
		$this->assertSame( 'dberror', $status['reason'] );
	}

	public function test_status_distinguishes_stalled_due_work_from_idle(): void {
		$repo = new EmailJobRepository();
		$repo->enqueue(
			array(
				'job_key'   => 'health-stalled',
				'kind'      => 'custom',
				'recipient' => 'stalled@example.test',
				'subject'   => 'Stalled',
			)
		);

		$status = WorkerHealth::status();
		$this->assertTrue( $status['stalled'] );
		$this->assertFalse( $status['idle'] );

		// A successful tick that made no progress against due work stays stalled.
		WorkerHealth::record( array( 'progress' => 0, 'terminal_outcomes' => 0, 'elapsed_ms' => 1000 ) );
		$status = WorkerHealth::status();
		$this->assertTrue( $status['stalled'] );

		WorkerHealth::record( array( 'progress' => 1, 'elapsed_ms' => 1000, 'transport_ms' => 100 ) );

		$status = WorkerHealth::status();
		$this->assertFalse( $status['stalled'] );
	}

	public function test_status_reads_without_scheduling_or_recording_a_tick(): void {
		wp_schedule_single_event( time() + 60, Queue::CRON );

		$scheduled = wp_next_scheduled( Queue::CRON );

		WorkerHealth::status();

		$this->assertSame( $scheduled, wp_next_scheduled( Queue::CRON ) );
		$this->assertFalse( get_option( WorkerHealth::OPTION, false ) );
	}

	private function clear_schedule(): void {
		wp_clear_scheduled_hook( Queue::CRON );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Queue::CRON, array(), Queue::GROUP );
		}
	}
}
