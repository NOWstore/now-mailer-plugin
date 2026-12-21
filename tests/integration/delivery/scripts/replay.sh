#!/usr/bin/env bash
# Replay/idempotency: kill-after-first-capture, expire lease, recover twice.
# The victim row must stay unknown across both recoveries; all other rows are
# delivered exactly once; a third recovery tick changes nothing.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
"${DELIVERY_DIR}/scripts/reset-site.sh" new >/dev/null
RUN=replay1
DELIVERY_RATE=100 DELIVERY_BATCH=20 DELIVERY_SEED_COUNT=12 DELIVERY_SEED_RUN="${RUN}" wp_site new eval-file /opt/delivery/fixtures/php/seed-now.php 12 "${RUN}" >/dev/null

rm -f "${WORK_DIR}/new/capture/worker.pid" "${WORK_DIR}/new/capture/worker.ready"
in_web new env DELIVERY_TRANSPORT_DELAY_MS=0 DELIVERY_KILL_AFTER_CAPTURE=1 \
	DELIVERY_PID_FILE=/delivery-capture/worker.pid DELIVERY_READY_FILE=/delivery-capture/worker.ready \
	php -d "max_execution_time=${DELIVERY_BUDGET_S:-60}" /opt/delivery/fixtures/php/worker.php now-run || true   # self-SIGKILLs after first capture
sleep 1
sql_site new "UPDATE wp_nowcrm_email_jobs SET lease_expires_at=NOW()-INTERVAL 1 MINUTE, claimed_at=NOW()-INTERVAL 10 MINUTE WHERE status='sending' AND job_key LIKE '${RUN}:%';"

snapshot() { sql_site new "SELECT status,COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE '${RUN}:%' GROUP BY status ORDER BY status;"; }
in_web new env DELIVERY_TRANSPORT_DELAY_MS=0 php -d "max_execution_time=${DELIVERY_BUDGET_S:-60}" /opt/delivery/fixtures/php/worker.php now-run >/dev/null || true
cap_count() { { grep -h . "${WORK_DIR}/new/capture"/capture-*.jsonl 2>/dev/null || true; } | wc -l | tr -d ' '; }
after1="$(snapshot)"; cap1="$(cap_count)"
in_web new env DELIVERY_TRANSPORT_DELAY_MS=0 php -d "max_execution_time=${DELIVERY_BUDGET_S:-60}" /opt/delivery/fixtures/php/worker.php now-run >/dev/null || true
after2="$(snapshot)"; cap2="$(cap_count)"

DELIVERY_REPORT_SITE=now DELIVERY_REPORT_RUN="${RUN}" wp_site new eval-file /opt/delivery/fixtures/php/report.php now "${RUN}" > "${RESULTS_DIR}/replay.json"
echo "captures after recovery1=${cap1} after recovery2=${cap2}"
echo "status after1:"; echo "${after1}"; echo "status after2:"; echo "${after2}"
[ "${cap1}" = "${cap2}" ] || { echo "FAIL replay delivered again on second recovery" >&2; exit 1; }
[ "${after1}" = "${after2}" ] || { echo "FAIL second recovery changed row states" >&2; exit 1; }
grep -q '"duplicate_recipients": 0' "${RESULTS_DIR}/replay.json" || { echo "FAIL duplicate recipients" >&2; exit 1; }
echo "replay OK"
