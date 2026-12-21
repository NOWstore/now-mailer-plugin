#!/usr/bin/env bash
# Throughput benchmark. Defaults encode the acceptance cell exactly:
# 7,500 rows, fixed 100 ms capture delay, 5/s effective rate, NEW vs Fluent,
# 3 runs each, median reported. Sites run sequentially (never concurrently).
#
# Usage:
#   bench.sh [--count N] [--runs R] [--delay-ms MS] [--rate R]
#            [--only new|old|fluent] [--timeout-s S]
# Smoke:  bench.sh --count 51 --runs 1 --delay-ms 100 --only new
# Full:   bench.sh            # ~25 min/run at 5/s; budget ~2.5 h total
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
COUNT=7500; RUNS=3; DELAY_MS=100; RATE=5; ONLY=""; TIMEOUT_S=""
while [ $# -gt 0 ]; do case "$1" in
	--count) COUNT="$2"; shift 2;; --runs) RUNS="$2"; shift 2;;
	--delay-ms) DELAY_MS="$2"; shift 2;; --rate) RATE="$2"; shift 2;;
	--only) ONLY="$2"; shift 2;; --timeout-s) TIMEOUT_S="$2"; shift 2;;
	*) echo "unknown arg: $1" >&2; exit 2;; esac; done
[ -n "${TIMEOUT_S}" ] || TIMEOUT_S=$(( COUNT / RATE * 3 + 600 ))
# HARNESS-5: effective rate is env for Fluent (and web refresh below).
export DELIVERY_FLUENT_EFFECTIVE_RATE="${RATE}"
export DELIVERY_TRANSPORT_DELAY_MS="${DELAY_MS}"
FAIL=0
mkdir -p "${RESULTS_DIR}"

remaining() { # $1=site $2=run-prefix -> rows not yet terminal
	case "$1" in
		fluent) sql_site fluent "SELECT COUNT(*) FROM wp_fc_campaign_emails WHERE email_address LIKE '${2}-%@example.test' AND status NOT IN ('sent','failed');" ;;
		*) sql_site "$1" "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE '${2}:%' AND status IN ('queued','sending');" ;;
	esac
}
drive_worker() { # $1=site ; one continuous worker invocation (separate PHP proc)
	rm -f "${WORK_DIR}/$1/capture/worker.pid" "${WORK_DIR}/$1/capture/worker.ready"
	if [ "$1" = fluent ]; then mode=fluent-handle; else mode=now-run; fi
	# HARNESS-4: -d max_execution_time=<budget> (default 60s) on BOTH sites (now + fluent).
	in_web "$1" env DELIVERY_TRANSPORT_DELAY_MS="${DELAY_MS}" DELIVERY_FLUENT_EFFECTIVE_RATE="${RATE}" DELIVERY_PID_FILE=/delivery-capture/worker.pid \
		DELIVERY_READY_FILE=/delivery-capture/worker.ready \
		php -d "max_execution_time=${DELIVERY_BUDGET_S:-60}" "/opt/delivery/fixtures/php/worker.php" "${mode}" >/dev/null 2>&1 || true
}
run_cell() { # $1=site $2=index
	local site="$1"
	local idx="$2"
	local run="bench${site}r${idx}"
	echo "== ${site} run ${idx}: count=${COUNT} delay=${DELAY_MS}ms rate=${RATE} =="
	"${DELIVERY_DIR}/scripts/reset-site.sh" "${site}" >/dev/null
	# HARNESS-8: seed output carries seed_started_at/seed_finished_at (HARNESS-4/5 below use them).
	local seed_out; seed_out="$(mktemp)"
	if [ "${site}" = fluent ]; then
		DELIVERY_SEED_COUNT="${COUNT}" DELIVERY_SEED_RUN="${run}" wp_site fluent eval-file /opt/delivery/fixtures/php/seed-fluent.php "${COUNT}" "${run}" > "${seed_out}"
	else
		DELIVERY_RATE="${RATE}" DELIVERY_BATCH=20 DELIVERY_SEED_COUNT="${COUNT}" DELIVERY_SEED_RUN="${run}" wp_site "${site}" eval-file /opt/delivery/fixtures/php/seed-now.php "${COUNT}" "${run}" > "${seed_out}"
	fi
	local seed_finished_at; seed_finished_at="$(hostjson get "${seed_out}" seed_finished_at)"
	# HARNESS-4/5: per-cell web env (delay + fluent effective rate) via recreate.
	refresh_web "${site}"
	local t0; t0="$(now_epoch_ms)"
	# HARNESS-4: drive in <=60s budget windows (one worker invocation each);
	# a window with zero progress is logged, overall TIMEOUT still bounds the cell.
	local deadline=$(( $(date +%s) + TIMEOUT_S ))
	local window_start
	local last_rem=-1
	local stall_windows=0
	while :; do
		window_start="$(date +%s)"
		drive_worker "${site}"
		rem="$(remaining "${site}" "${run}" | tr -d ' ')"
		[ "${rem:-1}" = "0" ] && break
		if [ "${rem}" = "${last_rem}" ]; then stall_windows=$(( stall_windows + 1 )); echo "  window ${stall_windows}: no progress (remaining=${rem}, window_s=$(( $(date +%s) - window_start ))s budget=${DELIVERY_BUDGET_S}s)" >&2; else stall_windows=0; fi
		last_rem="${rem}"
		[ "$(date +%s)" -lt "${deadline}" ] || { echo "TIMEOUT site=${site} remaining=${rem}" >&2; break; }
	done
	local t1; t1="$(now_epoch_ms)"
	local out="${RESULTS_DIR}/bench-${site}-r${idx}.json"
	if [ "${site}" = fluent ]; then
		DELIVERY_REPORT_SITE=fluent DELIVERY_REPORT_RUN="${run}" wp_site fluent eval-file /opt/delivery/fixtures/php/report.php fluent "${run}" > "${out}"
	else
		DELIVERY_REPORT_SITE=now DELIVERY_REPORT_RUN="${run}" wp_site "${site}" eval-file /opt/delivery/fixtures/php/report.php now "${run}" > "${out}"
	fi
	hostjson annotate "${out}" "${seed_out}" "${t0}" "${t1}" "${COUNT}" "${DELAY_MS}" "${RATE}" "${site}"
	# HARNESS-5 completeness gate: drain must be total and duplicate-free.
	local uniq dup rem2
	uniq="$(hostjson get "${out}" unique_recipients)"
	dup="$(hostjson get "${out}" duplicate_recipients)"
	rem2="$(remaining "${site}" "${run}" | tr -d ' ')"
	if [ "${uniq}" != "${COUNT}" ] || [ "${dup}" != "0" ] || [ "${rem2:-1}" != "0" ]; then
		echo "FAIL completeness site=${site} run=${idx}: unique=${uniq}/${COUNT} dup=${dup} remaining=${rem2}" >&2; FAIL=1
	fi
	rm -f "${seed_out}"
}

SITES="${ONLY:-new fluent}"
for site in ${SITES}; do
	for i in $(seq 1 "${RUNS}"); do run_cell "${site}" "${i}"; done
done
hostjson summarize "${RESULTS_DIR}" | tee "${RESULTS_DIR}/bench-summary.txt"
exit "${FAIL}"
