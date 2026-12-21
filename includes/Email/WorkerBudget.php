<?php
/**
 * Per-run worker budget: one shared deadline, memory ceiling, throttle
 * clock and aggregate metrics for a continuous queue run. The throttle
 * clock is persisted so the next request cannot reset the rate.
 *
 * @package NowCRM
 */

namespace NowCRM\Email;

use NowCRM\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class WorkerBudget {

	/** Persistent next-send slot, Unix seconds with microseconds. */
	public const NEXT_SEND_OPTION = 'nowcrm_worker_next_send_at';

	private float $started_at;
	private float $deadline;
	private string $source;
	private float $next_send_at;
	private float $transport_ms = 0.0;
	private float $wait_ms = 0.0;
	private float $recent_transport_ms = 0.0;
	private int $progress = 0;
	private int $terminal_outcomes = 0;
	private int $batches = 0;
	private string $stop_reason = '';

	public function __construct( string $source = 'cron', ?float $seconds = null ) {
		$this->started_at = microtime( true );
		$seconds          = null === $seconds ? self::default_seconds() : max( 1.0, $seconds );
		$this->deadline   = $this->started_at + $seconds;
		$this->source     = in_array( $source, array( 'manual', 'background', 'cron' ), true ) ? $source : 'cron';

		$stored             = (float) get_option( self::NEXT_SEND_OPTION, 0 );
		$this->next_send_at = max( $this->started_at, $stored );
	}

	/**
	 * Background budget: at most 50s, bounded by the host execution limit
	 * when known (20s fallback), minus a cleanup reserve. A filter lets a
	 * host declare a safer ceiling.
	 */
	public static function default_seconds(): float {
		$limit = (int) ini_get( 'max_execution_time' );
		$base  = $limit > 0 ? min( 50, max( 5, $limit - 5 ) ) : 20;
		$base  = (float) apply_filters( 'nowcrm_worker_budget_seconds', $base );

		return max( 1.0, min( 50.0, $base ) );
	}

	public function source(): string {
		return $this->source;
	}

	public function started_at(): float {
		return $this->started_at;
	}

	public function deadline(): float {
		return $this->deadline;
	}

	public function elapsed(): float {
		return microtime( true ) - $this->started_at;
	}

	/** Seconds kept back for cleanup plus one estimated delivery. */
	public function reserve(): float {
		return 5.0 + ( $this->recent_transport_ms > 0 ? $this->recent_transport_ms / 1000 : 0.0 );
	}

	/** Whether a new delivery may start now without eating the reserve. */
	public function can_start(): bool {
		return microtime( true ) < $this->deadline - $this->reserve();
	}

	public function remaining(): float {
		return max( 0.0, $this->deadline - microtime( true ) );
	}

	/** Stop taking batches at 70% of the memory limit when one is set. */
	public function memory_exhausted(): bool {
		$limit = self::bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return false;
		}

		return memory_get_usage( true ) >= (int) ( $limit * 0.7 );
	}

	public function stop_reason(): string {
		return $this->stop_reason;
	}

	public function stop( string $reason ): void {
		if ( '' === $this->stop_reason ) {
			$this->stop_reason = $reason;
		}
	}

	public function progress(): int {
		return $this->progress;
	}

	public function record_progress(): void {
		++$this->progress;
	}

	/** Jobs reaching a terminal outcome this tick (due-count shrinkage). */
	public function record_terminal_outcomes( int $count ): void {
		$this->terminal_outcomes += max( 0, $count );
	}

	public function batches(): int {
		return $this->batches;
	}

	public function record_batch(): void {
		++$this->batches;
	}

	public function record_transport( float $ms ): void {
		$this->transport_ms += $ms;
		// Recent estimate: the rolling maximum is the safe one for reserves
		// and batch sizing; a single slow transport must not be forgotten.
		$this->recent_transport_ms = max( $this->recent_transport_ms, $ms );
	}

	public function recent_transport_ms(): float {
		return $this->recent_transport_ms;
	}

	public function record_wait( float $ms ): void {
		$this->wait_ms += max( 0.0, $ms );
	}

	/**
	 * Wait for the throttle slot. Returns false when the slot cannot be
	 * reached before the deadline reserve, so the caller releases the row.
	 */
	public function wait_for_slot(): bool {
		while ( true ) {
			$now   = microtime( true );
			$sleep = $this->next_send_at - $now;
			if ( $sleep <= 0 ) {
				return true;
			}
			if ( $now + $sleep >= $this->deadline - $this->reserve() ) {
				return false;
			}
			$chunk = min( $sleep, 0.05 );
			usleep( (int) ( $chunk * 1000000 ) );
			$this->wait_ms += $chunk * 1000;
		}
	}

	/** Reserve the next slot from now and persist it across requests. */
	public function reserve_slot(): void {
		$rate                  = max( 1, Settings::int( 'email_throttle_per_second' ) );
		$this->next_send_at    = max( microtime( true ), $this->next_send_at ) + 1.0 / $rate;
		update_option( self::NEXT_SEND_OPTION, $this->next_send_at, false );
	}

	public function next_send_at(): float {
		return $this->next_send_at;
	}

	/** @return array<string, int|string> WorkerHealth::record() metrics. */
	public function metrics( string $reason ): array {
		return array(
			'progress'      => $this->progress,
			'terminal_outcomes' => $this->terminal_outcomes,
			'elapsed_ms'    => (int) round( $this->elapsed() * 1000 ),
			'transport_ms'  => (int) round( $this->transport_ms ),
			'batch_wait_ms' => (int) round( $this->wait_ms ),
			'batches'       => $this->batches,
			'source'        => $this->source,
			'reason'        => $reason,
		);
	}

	private static function bytes( string $value ): int {
		$value = trim( $value );
		if ( '' === $value || '-1' === $value ) {
			return -1;
		}
		$unit  = strtolower( substr( $value, -1 ) );
		$num   = (float) $value;
		$mult  = array( 'g' => 1073741824, 'm' => 1048576, 'k' => 1024 );
		return (int) ( $num * ( $mult[ $unit ] ?? 1 ) );
	}
}
