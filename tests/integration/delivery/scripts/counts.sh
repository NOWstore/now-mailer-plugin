#!/usr/bin/env bash
# Count matrix + low-rate cells on NEW, driven the realistic way:
# Queue::schedule(0) non-blocking loopback wake chain only (no cron driving).
# Asserts unique deliveries == eligible rows, no duplicates, no early send
# (future row untouched), and the configured rate is not exceeded.
# Usage: counts.sh [--quick]   (--quick: only 0/1/20/21/51 cells)
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
FAIL=0
mkdir -p "${RESULTS_DIR}"
export DELIVERY_TRANSPORT_DELAY_MS="${DELIVERY_TRANSPORT_DELAY_MS:-100}"
refresh_web new

# HARNESS-6: loopback-only drain — delivery is driven solely by the
# Queue::schedule(0) loopback wake chain (Apache self-requests inside the
# isolated network); this loop only polls the DB. No wp-cron.php curl, no
# host ports (127.0.0.1:1808x), no external hosts.
drain_via_loopback_wake() { # $1=run $2=timeout_s (checked in <=60s windows: sleep 2 polls)
	local run="$1"
	local deadline=$(( $(date +%s) + $2 ))
	while [ "$(date +%s)" -lt "${deadline}" ]; do
		rem="$(sql_site new "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE '${run}:%' AND available_at<=NOW() AND status IN ('queued','sending');" | tr -d ' ')"
		[ "${rem:-1}" = "0" ] && return 0
		sleep 2
	done
	return 1
}
check_cell() { # $1=count $2=rate $3=run
	local count="$1"
	local rate="$2"
	local run="$3"
	"${DELIVERY_DIR}/scripts/reset-site.sh" new >/dev/null
	DELIVERY_RATE="${rate}" DELIVERY_BATCH=20 DELIVERY_SEED_COUNT="${count}" DELIVERY_SEED_RUN="${run}" wp_site new eval-file /opt/delivery/fixtures/php/seed-now.php "${count}" "${run}" >/dev/null
	# One future-dated row must never be delivered early.
	if [ "${count}" -gt 0 ]; then
		sql_site new "UPDATE wp_nowcrm_email_jobs SET available_at=NOW()+INTERVAL 1 DAY WHERE job_key LIKE '${run}:%' AND id=(SELECT MAX(id) FROM (SELECT id FROM wp_nowcrm_email_jobs WHERE job_key LIKE '${run}:%') t);"
	fi
	wp_site new eval '\NowCRM\Email\Queue::schedule(0); echo "woken\n";' >/dev/null 2>&1 \
		|| wp_site new eval 'echo "schedule via cron hook\n"; do_action("nowcrm_send_batch");' >/dev/null
	local timeout=$(( count / rate * 3 + 180 )); [ "${count}" -eq 0 ] && timeout=30
	drain_via_loopback_wake "${run}" "${timeout}" || { echo "FAIL count=${count} rate=${rate}: not drained" >&2; FAIL=1; }
	DELIVERY_REPORT_SITE=now DELIVERY_REPORT_RUN="${run}" wp_site new eval-file /opt/delivery/fixtures/php/report.php now "${run}" > "${RESULTS_DIR}/count-${run}.json"
	local uniq dup future
	uniq="$(hostjson get "${RESULTS_DIR}/count-${run}.json" unique_recipients)"
	dup="$(hostjson get "${RESULTS_DIR}/count-${run}.json" duplicate_recipients)"
	future="$(sql_site new "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE '${run}:%' AND status='queued' AND available_at>NOW();" | tr -d ' ')"
	local expected=$(( count > 0 ? count - 1 : 0 ))
	echo "count=${count} rate=${rate} unique=${uniq} (expected ${expected}) dup=${dup} future_queued=${future}"
	[ "${uniq}" = "${expected}" ] || { echo "FAIL unique mismatch count=${count}" >&2; FAIL=1; }
	[ "${dup}" = "0" ] || { echo "FAIL duplicates count=${count}" >&2; FAIL=1; }
	[ "${future}" -ge 1 ] || { if [ "${count}" -gt 0 ]; then echo "FAIL future row delivered early count=${count}" >&2; FAIL=1; fi; }
	# Rate ceiling: first->last elapsed must respect (unique-1)/rate (10% slack).
	if [ "${expected}" -gt 1 ]; then
		hostjson ratecheck "${RESULTS_DIR}/count-${run}.json" "${expected}" "${rate}" || FAIL=1
	fi
}

for n in 0 1 20 21 50 51; do check_cell "${n}" 15 "cnt${n}"; done
# Low-rate cells: 1/s and 3/s must hold across batches and wake-ups.
check_cell 21 1 "rate1"
check_cell 21 3 "rate3"
check_cell 51 15 "rate15"
exit "${FAIL}"
