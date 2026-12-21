<?php
/**
 * Worker health: last successful queue tick and the current schedule snapshot.
 *
 * record() is called by the queue after one successful tick. status() only
 * reads; an admin render must never run or schedule the worker.
 *
 * @package NowCRM
 */

namespace NowCRM\Email;

defined( 'ABSPATH' ) || exit;

final class WorkerHealth {

	/**
	 * Last successful tick, as a UTC Unix timestamp. This is an option, not a
	 * transient, so it survives cache flushes and can be read without a write.
	 */
	public const OPTION = 'nowcrm_worker_last_success';

	/**
	 * Aggregate-only tick metrics. Never stores recipients, bodies or tokens.
	 */
	public const METRICS_OPTION = 'nowcrm_worker_metrics';

	/** Tick sources the queue may report; anything else is stored as empty. */
	private const SOURCES = array( 'manual', 'background', 'cron' );

	/**
	 * The recurring worker runs every minute. Allow five minutes of scheduler
	 * latency before a stored next run counts as overdue.
	 */
	private const OVERDUE_GRACE = 300;

	/**
	 * Store the current UTC time after a successful queue tick.
	 */
	public static function record( array $metrics = array() ): void {
		$now       = time();
		$stored    = self::metrics();
		$progress  = self::non_negative_int( $metrics['progress'] ?? 0 );
		// Jobs reaching a terminal outcome (accepted/failed/unknown/
		// suppressed/cancelled) shrink the due set even when no transport
		// attempt happened, e.g. a suppressed or cancelled row resolved
		// before dispatch. They count as progress for stall detection but
		// never as deliveries, so rates below stay transport-based.
		$terminal  = self::non_negative_int( $metrics['terminal_outcomes'] ?? 0 );
		$transport = self::non_negative_int( $metrics['transport_ms'] ?? 0 );
		$wait      = self::non_negative_int( $metrics['batch_wait_ms'] ?? 0 );
		$batches   = self::non_negative_int( $metrics['batches'] ?? 0 );
		$source    = self::source( $metrics['source'] ?? '' );
		$reason    = self::reason( $metrics['reason'] ?? '' );

		$stored['last_tick_at']            = $now;
		$stored['last_progress']           = $progress;
		$stored['last_terminal_outcomes']  = $terminal;
		$stored['last_elapsed_ms']         = self::non_negative_int( $metrics['elapsed_ms'] ?? 0 );
		$stored['last_transport_ms']       = $transport;
		$stored['last_batch_wait_ms']      = $wait;
		$stored['last_batches']            = $batches;
		$stored['last_source']             = $source;
		$stored['last_reason']             = $reason;
		$stored['ticks']                   = self::non_negative_int( $stored['ticks'] ?? 0 ) + 1;
		$stored['total_progress']          = self::non_negative_int( $stored['total_progress'] ?? 0 ) + $progress;
		$stored['total_terminal_outcomes'] = self::non_negative_int( $stored['total_terminal_outcomes'] ?? 0 ) + $terminal;
		$stored['total_transport_ms']      = self::non_negative_int( $stored['total_transport_ms'] ?? 0 ) + $transport;
		$stored['total_batch_wait_ms']     = self::non_negative_int( $stored['total_batch_wait_ms'] ?? 0 ) + $wait;
		$stored['total_batches']           = self::non_negative_int( $stored['total_batches'] ?? 0 ) + $batches;

		if ( $progress > 0 || $terminal > 0 ) {
			$stored['last_progress_at'] = $now;
		}

		update_option( self::OPTION, $now, false );
		update_option( self::METRICS_OPTION, $stored, false );
	}

	/**
	 * Record a failed tick without touching the success heartbeat or the
	 * last-progress timestamp, so errors never look like progress.
	 */
	public static function failure( string $reason ): void {
		$stored = self::metrics();

		$stored['last_failure_at'] = time();
		$stored['last_reason']     = self::reason( $reason );

		update_option( self::METRICS_OPTION, $stored, false );
	}

	private static function metrics(): array {
		$stored = get_option( self::METRICS_OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	private static function non_negative_int( mixed $value ): int {
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	private static function source( mixed $value ): string {
		$value = is_string( $value ) ? $value : '';

		return in_array( $value, self::SOURCES, true ) ? $value : '';
	}

	private static function reason( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$reason = sanitize_key( $value );

		return strlen( $reason ) <= 64 ? $reason : substr( $reason, 0, 64 );
	}

	/**
	 * Read-only snapshot for the diagnostics screen.
	 *
	 * `last_success_at` and `next_scheduled_at` are Unix timestamps or null.
	 * `scheduler` names where the next run was found, so "not scheduled" is
	 * distinct from a boolean false.
	 *
	 * `needs_review` counts failed, unknown, and suppressed rows for a human to
	 * inspect. It is a snapshot, not permission to retry; the per-row retry rule
	 * still applies (a recorded receipt or a cart-linked non-failure blocks it).
	 *
	 * Extra keys are aggregate diagnostics only: the last tick's counts and
	 * timings, cumulative transport totals, and derived rates. `stalled` means
	 * work is due but no progress was recorded within the grace window, where
	 * progress is a transport attempt OR a terminal outcome that shrank the
	 * due set; `idle` means nothing is due, which is not a stall.
	 *
	 * @return array{
	 *     last_success_at: int|null,
	 *     last_progress_at: int|null,
	 *     last_failure_at: int|null,
	 *     next_scheduled_at: int|null,
	 *     scheduler: string,
	 *     overdue: bool,
	 *     wp_cron_disabled: bool,
	 *     due: int,
	 *     needs_review: int,
	 *     total: int,
	 *     progress: int,
	 *     terminal_outcomes: int,
	 *     elapsed_ms: int,
	 *     transport_ms: int,
	 *     batch_wait_ms: int,
	 *     batches: int,
	 *     source: string,
	 *     reason: string,
	 *     delivery_per_minute: float|null,
	 *     per_delivery_ms: float|null,
	 *     stalled: bool,
	 *     idle: bool
	 * }
	 */
	public static function status(): array {
		$last_success = (int) get_option( self::OPTION, 0 );
		$schedule     = self::schedule();
		$next         = $schedule['next_at'];
		$repo         = new EmailJobRepository();
		$stats        = $repo->global_stats();

		$needs_review = (int) ( $stats[ EmailJobRepository::STATUS_FAILED ] ?? 0 )
			+ (int) ( $stats[ EmailJobRepository::STATUS_UNKNOWN ] ?? 0 )
			+ (int) ( $stats[ EmailJobRepository::STATUS_SUPPRESSED ] ?? 0 );

		$metrics        = self::metrics();
		$due            = $repo->due_count();
		$last_progress  = self::non_negative_int( $metrics['last_progress_at'] ?? 0 );
		$progress       = self::non_negative_int( $metrics['last_progress'] ?? 0 );
		$elapsed_ms     = self::non_negative_int( $metrics['last_elapsed_ms'] ?? 0 );
		$total_progress = self::non_negative_int( $metrics['total_progress'] ?? 0 );
		$total_transport = self::non_negative_int( $metrics['total_transport_ms'] ?? 0 );

		return array(
			'last_success_at'   => $last_success > 0 ? $last_success : null,
			'last_progress_at'  => $last_progress > 0 ? $last_progress : null,
			'last_failure_at'   => self::non_negative_int( $metrics['last_failure_at'] ?? 0 ) > 0 ? self::non_negative_int( $metrics['last_failure_at'] ?? 0 ) : null,
			'next_scheduled_at' => $next,
			'scheduler'         => $schedule['scheduler'],
			'overdue'           => null !== $next && time() - $next > self::OVERDUE_GRACE,
			'wp_cron_disabled'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'due'               => $due,
			'needs_review'      => $needs_review,
			'total'             => (int) ( $stats['total'] ?? 0 ),
			'progress'          => $progress,
			'terminal_outcomes' => self::non_negative_int( $metrics['last_terminal_outcomes'] ?? 0 ),
			'elapsed_ms'        => $elapsed_ms,
			'transport_ms'      => self::non_negative_int( $metrics['last_transport_ms'] ?? 0 ),
			'batch_wait_ms'     => self::non_negative_int( $metrics['last_batch_wait_ms'] ?? 0 ),
			'batches'           => self::non_negative_int( $metrics['last_batches'] ?? 0 ),
			'source'            => self::source( $metrics['last_source'] ?? '' ),
			'reason'            => self::reason( $metrics['last_reason'] ?? '' ),
			'delivery_per_minute' => $progress > 0 && $elapsed_ms > 0 ? round( $progress * 60000 / $elapsed_ms, 2 ) : null,
			'per_delivery_ms'   => $total_progress > 0 ? round( $total_transport / $total_progress, 2 ) : null,
			'stalled'           => $due > 0 && ( 0 === $last_progress || time() - $last_progress > self::OVERDUE_GRACE ),
			'idle'              => 0 === $due,
		);
	}

	/**
	 * Next heartbeat, preferring Action Scheduler when it is loaded.
	 *
	 * @return array{scheduler: string, next_at: int|null}
	 */
	private static function schedule(): array {
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$next = as_next_scheduled_action( Queue::CRON, array(), Queue::GROUP );

			if ( is_numeric( $next ) ) {
				return array(
					'scheduler' => 'action-scheduler',
					'next_at'   => (int) $next,
				);
			}
		}

		if ( function_exists( 'wp_next_scheduled' ) ) {
			$next = wp_next_scheduled( Queue::CRON );

			if ( is_numeric( $next ) ) {
				return array(
					'scheduler' => 'wp-cron',
					'next_at'   => (int) $next,
				);
			}
		}

		return array(
			'scheduler' => 'none',
			'next_at'   => null,
		);
	}
}
