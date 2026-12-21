<?php
/**
 * Background wake-up for the email worker: one non-blocking loopback POST
 * with a short-lived, site-bound, single-use token, backed by a timed
 * single-event fallback so a lost loopback request is recovered by the
 * scheduler instead of stalling delivery.
 *
 * Token rules (plan §3):
 *  - random, stored only as SHA-256 hash + expiry + blog id in site options;
 *  - never placed in the URL (header + POST body only) and never logged;
 *  - consumed atomically (a single DELETE matching the stored hash), so a
 *    replayed or raced token runs the worker at most once;
 *  - the endpoint accepts no recipient list, message content, sending
 *    toggle or force flag — it only wakes already-due work via
 *    Queue::run_background().
 *
 * Dedup: at most one pending wake per site. schedule(0) claims the pending
 * slot by rotating its timestamp via INSERT/CAS; further calls while the
 * slot is live are no-ops and never touch the active token. Stale token
 * cleanup is compare-delete by the pre-claim snapshot hash only.
 * Every wake also ensures a timed fallback event, and a failed loopback
 * clears the slot and relies on that fallback (plus the recurring
 * nowcrm_email_worker cron kept by Queue::ensure_scheduled()).
 *
 * @package NowCRM
 */

namespace NowCRM\Email;

defined( 'ABSPATH' ) || exit;

final class WorkerWake {

	public const ACTION = 'nowcrm_worker_wake';

	/** Stored token hash (SHA-256 of the issued token). */
	public const TOKEN_HASH_OPTION = 'nowcrm_worker_wake_token_hash';
	/** Token expiry, Unix timestamp. */
	public const TOKEN_EXP_OPTION = 'nowcrm_worker_wake_token_exp';
	/** Blog the token was issued for. */
	public const TOKEN_SITE_OPTION = 'nowcrm_worker_wake_token_site';
	/** Pending-wake slot: expiry timestamp of the claimed slot. */
	public const PENDING_OPTION = 'nowcrm_worker_wake_pending';

	/** Token and pending-slot lifetime in seconds. */
	private const TTL = 180;
	/** Timed fallback delay when a loopback wake cannot be delivered. */
	private const FALLBACK_DELAY = 60;
	/** HTTP header carrying the wake token. */
	private const TOKEN_HEADER = 'X-NowCRM-Wake';

	/** Queue instance registered by Queue::register(). */
	private static ?object $queue = null;

	/** Slot expiry claimed by schedule() in this request, if any. */
	private static ?int $claimed_slot = null;

	/** Slot expiry consumed by handle_wake() in this request, if any. */
	private static ?int $consumed_slot = null;

	/**
	 * Register the background endpoint. Delegated to from Queue::register(),
	 * which keeps its existing cron hooks.
	 */
	public static function register( object $queue ): void {
		self::$queue = $queue;

		add_action( 'admin_post_' . self::ACTION, array( self::class, 'endpoint' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'endpoint' ) );
	}

	/**
	 * Wake the worker.
	 *
	 * Delay 0: claim the single pending slot and fire one non-blocking
	 * loopback POST (with a timed fallback event as backstop).
	 * Delay > 0: timed fallback only, at the requested time — never early.
	 */
	public static function schedule( int $delay = 0 ): void {
		if ( $delay > 0 ) {
			self::schedule_timed( time() + $delay );
			return;
		}

		// Snapshot the stale token before claiming: after a successful
		// claim only that snapshot (matched by value) may be removed, so a
		// duplicate claim can never invalidate an active token.
		$stale_hash = (string) get_option( self::TOKEN_HASH_OPTION, '' );
		$stale_exp  = (int) get_option( self::TOKEN_EXP_OPTION, 0 );
		$stale_site = (int) get_option( self::TOKEN_SITE_OPTION, 0 );

		$slot_exp = self::claim_pending();
		if ( null === $slot_exp ) {
			return;
		}
		self::$consumed_slot = null;

		if ( '' !== $stale_hash ) {
			self::remove_token_if_matches( $stale_hash, $stale_exp, $stale_site );
		}

		// Timed backstop first: if this request dies (or the loopback is
		// silently dropped) after the token is consumed, the scheduler —
		// not a later page view — resumes delivery.
		self::schedule_timed( time() + self::FALLBACK_DELAY );

		$token    = self::issue_token( $slot_exp );
		$response = wp_remote_post(
			self::endpoint_url(),
			array(
				'blocking'    => false,
				'timeout'     => max( 0.5, (float) apply_filters( 'nowcrm_worker_wake_timeout', 1 ) ),
				'sslverify'   => true,
				'redirection' => 0,
				'headers'     => array( self::TOKEN_HEADER => $token ),
				'body'        => array(
					'action'      => self::ACTION,
					'wake_token'  => $token,
				),
			)
		);

		$sent = is_array( $response ) && isset( $response['response'] );
		if ( ! $sent ) {
			// WP_Error, or an array with no response (a non-blocking result
			// that never reached the endpoint): release only our own slot
			// and token (compare-delete) so a later schedule() may retry;
			// the timed event above (and the recurring cron) take over.
			self::release_slot_if( $slot_exp );
			self::remove_token_if_matches( hash( 'sha256', $token ), $slot_exp, get_current_blog_id() );
		}
	}

	/**
	 * Backoff after lock loss, memory pressure, no progress or repeated
	 * errors: timed fallback only, never an immediate loopback.
	 */
	public static function backoff( int $seconds ): void {
		$seconds = max( 20, min( 3600, $seconds ) );

		// Only a slot this request claimed or consumed may be released.
		// Never fall back to the stored pending option: that could delete
		// another request's live wake. A slot rotated to a NEW
		// continuation is likewise preserved, with its timed fallback and
		// token untouched, and backoff does not proceed.
		$expected = self::$consumed_slot ?? self::$claimed_slot;
		if ( null !== $expected ) {
			$current = (int) get_option( self::PENDING_OPTION, 0 );
			if ( 0 !== $current && $current !== $expected ) {
				return;
			}
			if ( $current === $expected && ! self::release_slot_if( $expected ) ) {
				$current = (int) get_option( self::PENDING_OPTION, 0 );
				if ( 0 !== $current && $current !== $expected ) {
					return;
				}
			}
		}

		self::$claimed_slot  = null;
		self::$consumed_slot = null;

		// Never clear timed events: an earlier one may belong to another
		// request's pending wake. Only ensure the backoff fallback when
		// no earlier timed event exists; schedule_timed() re-checks the
		// same guard before adding anything.
		$when     = time() + $seconds;
		$earliest = self::earliest_timed();
		if ( null === $earliest || $earliest > $when ) {
			self::schedule_timed( $when );
		}
	}

	/**
	 * admin-post endpoint. Fixed destination, no caller-supplied work:
	 * a valid token simply starts the background worker.
	 */
	public static function endpoint(): void {
		$ok = self::handle_wake();
		status_header( $ok ? 200 : 403 );
		exit;
	}

	/**
	 * Validate and atomically consume a wake token, then run the worker.
	 *
	 * @param string|null $provided Token from header/body; null reads the
	 *                              current request (used by endpoint() and
	 *                              tests that set $_POST/$_SERVER).
	 */
	public static function handle_wake( ?string $provided = null ): bool {
		if ( null === $provided ) {
			$provided = self::provided_token();
		}
		$provided = trim( (string) $provided );
		if ( '' === $provided ) {
			return false;
		}

		$stored_hash = (string) get_option( self::TOKEN_HASH_OPTION, '' );
		$expiry      = (int) get_option( self::TOKEN_EXP_OPTION, 0 );
		$site        = (int) get_option( self::TOKEN_SITE_OPTION, 0 );

		if ( '' === $stored_hash || $expiry < time() || $site !== get_current_blog_id() ) {
			if ( '' !== $stored_hash ) {
				self::remove_token_if_matches( $stored_hash, $expiry, $site );
			}
			return false;
		}

		if ( ! self::consume_token( hash( 'sha256', $provided ), $expiry, $site ) ) {
			return false;
		}

		// Bounded compare-delete of the consumed slot: the token expiry is
		// the slot value it was issued under, so a continuation that raced
		// in and rotated the slot is preserved, never deleted here.
		self::$consumed_slot = $expiry;
		self::$claimed_slot  = null;
		self::release_slot_if( $expiry );

		$queue = null;
		if ( null !== self::$queue && method_exists( self::$queue, 'run_background' ) ) {
			$queue = self::$queue;
		} elseif ( null !== self::$queue && method_exists( self::$queue, 'run' ) ) {
			// Registered queue without run_background() yet: its tick.
			$queue = self::$queue;
		} else {
			$queue = new Queue();
		}
		if ( method_exists( $queue, 'run_background' ) ) {
			$queue->run_background();
		} else {
			$queue->run();
		}

		return true;
	}

	/**
	 * Fixed site-internal endpoint URL. The token is never part of it.
	 */
	private static function endpoint_url(): string {
		return site_url( '/wp-admin/admin-post.php' );
	}

	/**
	 * Token carried by the current request: header first, POST body second.
	 */
	private static function provided_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Loopback wake is authenticated by the hashed single-use token, not a session nonce.
		if ( ! empty( $_SERVER['HTTP_X_NOWCRM_WAKE'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_NOWCRM_WAKE'] ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Loopback wake is authenticated by the hashed single-use token, not a session nonce.
		if ( ! empty( $_POST['wake_token'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Loopback wake is authenticated by the hashed single-use token, not a session nonce.
			return sanitize_text_field( wp_unslash( $_POST['wake_token'] ) );
		}
		return '';
	}

	/**
	 * Atomically claim the single pending-wake slot by rotating its
	 * timestamp value.
	 *
	 * The slot value is the claim expiry. Absent slot: add_option() INSERT
	 * decides the single winner. Expired slot: a DB UPDATE … WHERE
	 * option_value = <old> compare-and-swap rotates it to the new expiry,
	 * so exactly one reclaimer wins and a live (unexpired) slot — and its
	 * token — is never touched. Bounded retries on lost races.
	 *
	 * @return int|null Claimed slot expiry, or null when a live slot is
	 *                  already pending (duplicate wake: do nothing).
	 */
	private static function claim_pending(): ?int {
		$now        = time();
		$new_expiry = $now + self::TTL;

		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$current = get_option( self::PENDING_OPTION, null );

			if ( null === $current ) {
				// Autoload is add_option()'s 4th argument (the 3rd is
				// deprecated): passing false there left the slot autoloaded
				// into the alloptions cache, so compare-deletes via DB left a
				// stale cached value visible to get_option().
				if ( add_option( self::PENDING_OPTION, $new_expiry, '', 'no' ) ) {
					self::$claimed_slot = $new_expiry;
					return $new_expiry;
				}
				continue;
			}

			if ( (int) $current > $now ) {
				return null;
			}

			if ( self::cas_rotate_option( self::PENDING_OPTION, (string) $current, (string) $new_expiry ) ) {
				self::$claimed_slot = $new_expiry;
				return $new_expiry;
			}
		}

		return null;
	}

	/**
	 * Bounded compare-delete of the pending slot: deletes only while the
	 * stored value still equals $expected; a rotated (NEW) value is
	 * preserved and reported as not released.
	 */
	private static function release_slot_if( int $expected ): bool {
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$current = (int) get_option( self::PENDING_OPTION, 0 );
			if ( 0 === $current || $current !== $expected ) {
				return false;
			}
			if ( self::delete_option_if_matches( self::PENDING_OPTION, (string) $expected ) ) {
				if ( null !== self::$claimed_slot && self::$claimed_slot === $expected ) {
					self::$claimed_slot = null;
				}
				return true;
			}
		}
		return false;
	}

	/**
	 * Issue a fresh token under the claimed slot expiry: storing only its
	 * hash, expiry (= the slot value, linking token to slot) and blog id.
	 */
	private static function issue_token( int $slot_exp ): string {
		$token = bin2hex( random_bytes( 32 ) );

		update_option( self::TOKEN_HASH_OPTION, hash( 'sha256', $token ), false );
		update_option( self::TOKEN_EXP_OPTION, $slot_exp, false );
		update_option( self::TOKEN_SITE_OPTION, get_current_blog_id(), false );

		return $token;
	}

	/**
	 * Remove a token only while its stored hash still matches $hash
	 * (compare-delete); expiry and site binding follow only when they
	 * still match the snapshots taken by the caller. A rotated, newly
	 * issued token — including its site binding — is never invalidated
	 * by stale cleanup.
	 */
	private static function remove_token_if_matches( string $hash, int $expected_exp = 0, int $expected_site = 0 ): void {
		if ( '' === $hash ) {
			return;
		}
		if ( ! self::delete_option_if_matches( self::TOKEN_HASH_OPTION, $hash ) ) {
			return;
		}
		if ( $expected_exp > 0 ) {
			self::delete_option_if_matches( self::TOKEN_EXP_OPTION, (string) $expected_exp );
		} else {
			delete_option( self::TOKEN_EXP_OPTION );
		}
		if ( $expected_site > 0 ) {
			self::delete_option_if_matches( self::TOKEN_SITE_OPTION, (string) $expected_site );
		}
	}

	/**
	 * Atomically consume the stored token: a single DELETE matching the
	 * stored hash succeeds for exactly one caller, so a replayed or raced
	 * token can start the worker at most once. Expiry and site binding
	 * are compare-deleted against the caller's snapshots, so a binding
	 * issued for a newer token in the meantime is preserved.
	 */
	private static function consume_token( string $hash, int $expected_exp, int $expected_site ): bool {
		if ( ! self::delete_option_if_matches( self::TOKEN_HASH_OPTION, $hash ) ) {
			return false;
		}
		self::delete_option_if_matches( self::TOKEN_EXP_OPTION, (string) $expected_exp );
		if ( $expected_site > 0 ) {
			self::delete_option_if_matches( self::TOKEN_SITE_OPTION, (string) $expected_site );
		}
		return true;
	}

	/**
	 * Compare-and-swap an existing option value via a single UPDATE … WHERE
	 * option_value = <expected>. Falls back to re-read + delete/add when no
	 * $wpdb handle is available (used only for the expired-slot path).
	 */
	private static function cas_rotate_option( string $option, string $expected, string $new ): bool {
		global $wpdb;

		if ( isset( $wpdb ) && $wpdb instanceof \wpdb ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic compare-and-swap cannot go through the options cache.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					$new,
					$option,
					$expected
				)
			);
			if ( 1 === (int) $updated ) {
				wp_cache_delete( $option, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				return true;
			}
			return false;
		}

		if ( (int) get_option( $option, 0 ) !== (int) $expected ) {
			return false;
		}
		delete_option( $option );
		return (bool) add_option( $option, (int) $new, '', 'no' );
	}

	/**
	 * Atomically delete an option only while its stored value matches.
	 * Falls back to compare + delete + re-check without $wpdb.
	 */
	private static function delete_option_if_matches( string $option, string $expected ): bool {
		global $wpdb;

		if ( isset( $wpdb ) && $wpdb instanceof \wpdb ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic compare-and-delete cannot go through the options cache.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
					$option,
					$expected
				)
			);
			if ( 1 === (int) $deleted ) {
				wp_cache_delete( $option, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				return true;
			}
			return false;
		}

		if ( (string) get_option( $option, '' ) !== $expected ) {
			return false;
		}
		delete_option( $option );
		return '' === (string) get_option( $option, '' );
	}

	/**
	 * Schedule the single-event worker hook at $when via Action Scheduler
	 * when available, else WP-Cron — unless an event at or before $when is
	 * already pending, so timed wakes never stack and a later wake never
	 * pushes an earlier one out. An earlier new time is always added.
	 */
	private static function schedule_timed( int $when ): void {
		$next = self::earliest_timed();
		if ( null !== $next && $next <= $when ) {
			return;
		}

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $when, Queue::HOOK, array(), Queue::GROUP );
			return;
		}
		wp_schedule_single_event( $when, Queue::HOOK );
	}

	/**
	 * Earliest pending single worker event/action timestamp, if any.
	 * Action Scheduler is authoritative when available; otherwise WP-Cron.
	 * The recurring cron is not a single timed wake and is never returned.
	 */
	private static function earliest_timed(): ?int {
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$next = as_next_scheduled_action( Queue::HOOK, array(), Queue::GROUP );
			return is_numeric( $next ) ? (int) $next : null;
		}

		if ( function_exists( 'wp_next_scheduled' ) ) {
			$next = wp_next_scheduled( Queue::HOOK );
			return $next ? (int) $next : null;
		}

		return null;
	}
}
