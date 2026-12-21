#!/usr/bin/env bash
# Separate-process interruption phases on the NEW site. Each phase seeds 30
# jobs, starts worker.php as its own PID inside wp-new, SIGKILLs it at the
# polled DB phase, expires the lease, then runs one recovery tick and asserts:
#   claimed    -> deterministic claim-only worker (worker.php now-claim-only)
#                 parks with all rows claimed, 0 dispatching, 0 captures;
#                 SIGKILL, expire leases, recovery re-queues and delivers all
#   dispatching-> DELAY_BEFORE_CAPTURE holds transport in-flight (provider has
#                 NOT accepted, 0 captures): victim becomes unknown, never resent
#   accepted   -> KILL_AFTER_CAPTURE self-kills right after the provider-side
#                 capture flush (>=1 capture), local result never written:
#                 victim becomes unknown, no second delivery. Distinct from
#                 dispatching: capture exists, worker died by itself.
# Usage: interruption.sh [claimed|dispatching|accepted]   (default: all)
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
PHASES="${1:-all}"
[ "${PHASES}" = all ] && PHASES="claimed dispatching accepted"
FAIL=0

start_worker() { # $1=delay_after_capture_ms $2=kill_after_capture $3=delay_before_capture_ms
	rm -f "${WORK_DIR}/new/capture/worker.pid" "${WORK_DIR}/new/capture/worker.ready"
	# NOTE: sh -c runs INSIDE the container, so >log and & are container-shell
	# operators. Without it the host shell would redirect to a host path.
	in_web new env DELIVERY_TRANSPORT_DELAY_MS="$1" DELIVERY_KILL_AFTER_CAPTURE="$2" DELIVERY_DELAY_BEFORE_CAPTURE_MS="${3:-0}" \
		DELIVERY_PID_FILE=/delivery-capture/worker.pid DELIVERY_READY_FILE=/delivery-capture/worker.ready \
		sh -c 'setsid php -d "max_execution_time=${DELIVERY_BUDGET_S:-60}" /opt/delivery/fixtures/php/worker.php now-run >/delivery-capture/worker.log 2>&1 </dev/null &'
	for i in $(seq 1 100); do [ -f "${WORK_DIR}/new/capture/worker.ready" ] && return 0; sleep 0.1; done
	echo "worker did not signal ready" >&2; return 1
}
start_claim_worker() { # $1=claim_count ; parks in claimed state, no dispatch, no time cap
	rm -f "${WORK_DIR}/new/capture/worker.pid" "${WORK_DIR}/new/capture/worker.ready" "${WORK_DIR}/new/capture/claim.json"
	in_web new env DELIVERY_CLAIM_COUNT="$1" DELIVERY_PID_FILE=/delivery-capture/worker.pid DELIVERY_READY_FILE=/delivery-capture/worker.ready \
		DELIVERY_CLAIM_FILE=/delivery-capture/claim.json \
		sh -c 'setsid php -d "max_execution_time=0" /opt/delivery/fixtures/php/worker.php now-claim-only "$1" >/delivery-capture/worker.log 2>&1 </dev/null &' sh "$1"
	for i in $(seq 1 300); do [ -f "${WORK_DIR}/new/capture/worker.ready" ] && [ -f "${WORK_DIR}/new/capture/claim.json" ] && return 0; sleep 0.1; done
	echo "claim worker did not signal ready" >&2; return 1
}
capture_count() { { grep -h . "${WORK_DIR}/new/capture"/capture-*.jsonl 2>/dev/null || true; } | wc -l | tr -d ' '; }
worker_pid() { cat "${WORK_DIR}/new/capture/worker.pid" 2>/dev/null || true; }
kill_worker() { local p; p="$(worker_pid)"; [ -n "$p" ] && in_web new kill -9 "$p" 2>/dev/null || true; }
phase_count() { sql_site new "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE status='sending' AND COALESCE(dispatch_phase,'')='$1' AND job_key LIKE '${RUN}:%';" 2>/dev/null || echo 0; }
poll_phase() { # $1=phase $2=timeout_s
	local deadline=$(( $(date +%s) + $2 ))
	while [ "$(date +%s)" -lt "$deadline" ]; do
		[ "$(phase_count "$1")" -gt 0 ] && return 0
		sleep 0.1
	done
	return 1
}
expire_leases() { sql_site new "UPDATE wp_nowcrm_email_jobs SET lease_expires_at=NOW()-INTERVAL 1 MINUTE, claimed_at=NOW()-INTERVAL 10 MINUTE WHERE status='sending' AND job_key LIKE '${RUN}:%';"; }
run_recovery() {
	in_web new env DELIVERY_TRANSPORT_DELAY_MS=0 php -d "max_execution_time=${DELIVERY_BUDGET_S:-60}" /opt/delivery/fixtures/php/worker.php now-run || true
	# A second tick covers the engine releasing claimed rows on its next pass.
	in_web new env DELIVERY_TRANSPORT_DELAY_MS=0 php -d "max_execution_time=${DELIVERY_BUDGET_S:-60}" /opt/delivery/fixtures/php/worker.php now-run || true
}
report_now() { DELIVERY_REPORT_SITE=now DELIVERY_REPORT_RUN="${RUN}" wp_site new eval-file /opt/delivery/fixtures/php/report.php now "${RUN}" > "${RESULTS_DIR}/interruption-${PHASE}.json" 2>/dev/null || cat "${RESULTS_DIR}/interruption-${PHASE}.json"; }

for PHASE in ${PHASES}; do
	echo "== phase: ${PHASE} =="
	"${DELIVERY_DIR}/scripts/reset-site.sh" new >/dev/null
	RUN="int${PHASE}"
	SEED_COUNT=30
	DELIVERY_RATE=100 DELIVERY_BATCH=20 DELIVERY_SEED_COUNT="${SEED_COUNT}" DELIVERY_SEED_RUN="${RUN}" wp_site new eval-file /opt/delivery/fixtures/php/seed-now.php "${SEED_COUNT}" "${RUN}" >/dev/null
	case "${PHASE}" in
		claimed)
			# Deterministic: claim-only worker parks AFTER its claim is durable
			# (ready+claim.json), so no host polling race against a live worker.
			start_claim_worker "${SEED_COUNT}"
			seen=0
			for i in $(seq 1 300); do
				n_claimed="$(phase_count claimed)"; n_disp="$(phase_count dispatching)"
				if [ "${n_claimed:-0}" -eq "${SEED_COUNT}" ] && [ "${n_disp:-0}" -eq 0 ] && [ "$(capture_count)" = "0" ]; then seen=1; break; fi
				sleep 0.1
			done
			[ "${seen}" = "1" ] || { echo "FAIL claimed phase not observed: claimed=${n_claimed:-?} dispatching=${n_disp:-?} captures=$(capture_count) (want ${SEED_COUNT}/0/0)" >&2; FAIL=1; }
			kill_worker; captured_before="$(capture_count)"
			;;
		dispatching)
			# HARNESS-7: delay-before-capture keeps provider accept unreached.
			start_worker 0 0 30000
			poll_phase dispatching 30 || { echo "FAIL never reached dispatching" >&2; FAIL=1; continue; }
			[ "$(capture_count)" = "0" ] || { echo "FAIL dispatching poll: capture already exists (mode leak)" >&2; FAIL=1; }
			kill_worker; captured_before="$(capture_count)"
			;;
		accepted)
			# HARNESS-7: worker self-kills after capture flush; no external kill.
			start_worker 0 1 0
			deadline=$(( $(date +%s) + 30 ))
			while [ "$(date +%s)" -lt "${deadline}" ]; do
				[ "$(capture_count)" -ge 1 ] && { wpid="$(worker_pid)"; in_web new kill -0 "${wpid}" 2>/dev/null || break; }
				sleep 0.1
			done
			captured_before="$(capture_count)"
			[ "${captured_before}" -ge 1 ] || { echo "FAIL accepted phase: no capture observed" >&2; FAIL=1; }
			wp_pid_now="$(worker_pid)"; if in_web new kill -0 "${wp_pid_now}" 2>/dev/null; then echo "FAIL accepted worker still alive (kill-after-capture did not fire)" >&2; FAIL=1; kill_worker; fi
			;;
		*) echo "unknown phase ${PHASE}" >&2; FAIL=1; continue ;;
	esac
	expire_leases
	run_recovery
	report_now
	# Assertions (rows for this run only): no duplicates ever; dispatching/
	# accepted victim is unknown and captured at most once; every other row
	# terminates accepted exactly once.
	unknown="$(sql_site new "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE '${RUN}:%' AND status='unknown';" || true)"
	accepted="$(sql_site new "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE '${RUN}:%' AND status='accepted';" || true)"
	dups="$(hostjson dupcheck "${WORK_DIR}/new/capture")"
	echo "phase=${PHASE} captured_before_kill=${captured_before} accepted=${accepted} unknown=${unknown} duplicates=${dups}"
	[ "${dups}" = "0" ] || { echo "FAIL duplicates for ${PHASE}" >&2; FAIL=1; }
	case "${PHASE}" in
		claimed)    [ "${captured_before}" = "0" ] && [ "${accepted}" -eq "${SEED_COUNT}" ] && [ "${unknown}" -eq 0 ] || { echo "FAIL claimed: pre=${captured_before} accepted=${accepted} unknown=${unknown} (want 0/${SEED_COUNT}/0)" >&2; FAIL=1; } ;;
		dispatching) [ "${captured_before}" = "0" ] && [ "${unknown}" -ge 1 ] && [ "${accepted}" -le $(( SEED_COUNT - 1 )) ] || { echo "FAIL dispatching: pre=${captured_before} unknown=${unknown} accepted=${accepted} (want 0/>=1/<=$((${SEED_COUNT}-1)))" >&2; FAIL=1; } ;;
		accepted)    [ "${captured_before}" -ge 1 ] && [ "${unknown}" -ge 1 ] && [ "${accepted}" -le $(( SEED_COUNT - 1 )) ] || { echo "FAIL accepted: pre=${captured_before} unknown=${unknown} accepted=${accepted} (want >=1/>=1/<=$((${SEED_COUNT}-1)))" >&2; FAIL=1; } ;;
	esac
done
exit "${FAIL}"
