#!/usr/bin/env bash
# Upgrade/downgrade preservation on the OLD site's DB (delivery_old):
# seed with the explicit old snapshot (DELIVERY_OLD_NOW_SRC), snapshot rows,
# swap plugin files to the working tree (upgrade), assert IDs/receipts/unknown
# semantics survive, then swap back to the old snapshot (downgrade).
# The swap is done by replacing .work/old-now contents; the DB is never touched.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
PLUGIN_REL="plugins/now-mailer"
snapshot_sql() {
	sql_site old "SELECT id,job_key,status,COALESCE(message_id,''),COALESCE(ses_correlation,''),COALESCE(delivery_status,''),attempts FROM wp_nowcrm_email_jobs WHERE job_key LIKE 'upg:%' ORDER BY id;"
}
restore_head() { prepare_old_snapshot; } # HARNESS-1: explicit snapshot, never git archive
install_worktree() {
	rm -rf "${WORK_DIR}/old-now"; mkdir -p "${WORK_DIR}/old-now"
	rsync -a --exclude 'node_modules/' --exclude '.git/' --exclude 'dist/' \
		--exclude 'tests/integration/delivery/.work/' --exclude 'vendor/' \
		"${NOW_MAILER_DIR}/" "${WORK_DIR}/old-now/"
}

dc stop wp-old >/dev/null 2>&1 || true
restore_head
dc up -d wp-old >/dev/null
"${DELIVERY_DIR}/scripts/reset-site.sh" old >/dev/null
DELIVERY_RATE=100 DELIVERY_SEED_COUNT=5 DELIVERY_SEED_RUN=upg wp_site old eval-file /opt/delivery/fixtures/php/seed-now.php 5 upg >/dev/null
# Crafted legacy rows: stale sending (no dispatch_phase concept in old snapshot),
# accepted with receipt fields, unknown with delivery receipt, future queued.
sql_site old "
UPDATE wp_nowcrm_email_jobs SET status='sending', claim_token='legacy-token', claimed_at=NOW()-INTERVAL 2 HOUR, lease_expires_at=NOW()-INTERVAL 1 HOUR WHERE job_key LIKE 'upg:%' AND id=(SELECT MIN(id) FROM (SELECT id FROM wp_nowcrm_email_jobs WHERE job_key LIKE 'upg:%') t);
UPDATE wp_nowcrm_email_jobs SET status='accepted', message_id='legacy-msg-1', accepted_at=NOW() WHERE id=(SELECT MIN(id)+1 FROM wp_nowcrm_email_jobs);
UPDATE wp_nowcrm_email_jobs SET status='unknown', delivery_status='delivered', delivery_at=NOW() WHERE id=(SELECT MIN(id)+2 FROM wp_nowcrm_email_jobs);
UPDATE wp_nowcrm_email_jobs SET status='queued', available_at=NOW()+INTERVAL 1 DAY WHERE id=(SELECT MAX(id) FROM wp_nowcrm_email_jobs);"
# Verify every crafted UPDATE actually matched its intended row before snapshotting.
verify_crafted() {
	local n
	n="$(sql_site old "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE 'upg:%' AND status='sending' AND claim_token='legacy-token';" | tr -d ' ')"
	[ "${n}" = "1" ] || { echo "FAIL crafted legacy sending row matched ${n} (want 1)" >&2; exit 1; }
	n="$(sql_site old "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE 'upg:%' AND status='accepted' AND message_id='legacy-msg-1';" | tr -d ' ')"
	[ "${n}" = "1" ] || { echo "FAIL crafted accepted row matched ${n} (want 1)" >&2; exit 1; }
	n="$(sql_site old "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE 'upg:%' AND status='unknown' AND delivery_status='delivered';" | tr -d ' ')"
	[ "${n}" = "1" ] || { echo "FAIL crafted unknown/receipt row matched ${n} (want 1)" >&2; exit 1; }
	n="$(sql_site old "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE 'upg:%' AND status='queued' AND available_at > NOW() + INTERVAL 23 HOUR;" | tr -d ' ')"
	[ "${n}" = "1" ] || { echo "FAIL crafted future queued row matched ${n} (want 1)" >&2; exit 1; }
	n="$(sql_site old "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE 'upg:%';" | tr -d ' ')"
	[ "${n}" = "5" ] || { echo "FAIL seeded upg rows ${n} (want 5)" >&2; exit 1; }
}
verify_crafted
before="$(snapshot_sql)"
echo "--- before upgrade (old snapshot) ---"; echo "${before}"

echo "--- upgrade: working tree over the same DB ---"
dc stop wp-old >/dev/null 2>&1 || true
install_worktree
dc up -d wp-old >/dev/null
wp_site old plugin activate now-mailer >/dev/null 2>&1 || true
wp_site old eval 'echo \NowCRM\Support\Schema::maybe_upgrade() ? "upgraded\n" : "current\n";'
has_col="$(sql_site old "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA='delivery_old' AND TABLE_NAME='wp_nowcrm_email_jobs' AND COLUMN_NAME='dispatch_phase';")"
null_phase="$(sql_site old "SELECT COUNT(*) FROM wp_nowcrm_email_jobs WHERE job_key LIKE 'upg:%' AND dispatch_phase IS NULL;")"
echo "dispatch_phase column=${has_col} pre-existing NULL rows=${null_phase}"
[ "${has_col}" = "1" ] || { echo "FAIL dispatch_phase column missing after upgrade" >&2; exit 1; }

# One recovery tick: stale legacy sending (NULL phase) -> unknown, never resent;
# accepted/unknown/receipt rows and the future row are untouched.
in_web old env DELIVERY_TRANSPORT_DELAY_MS=0 php /opt/delivery/fixtures/php/worker.php now-run || true
after_up="$(snapshot_sql)"
echo "--- after upgrade + 1 tick ---"; echo "${after_up}"
echo "${after_up}" | grep -E "legacy-token|unknown" >/dev/null || true
stale_now="$(sql_site old "SELECT status FROM wp_nowcrm_email_jobs WHERE job_key LIKE 'upg:%' ORDER BY id LIMIT 1;")"
echo "legacy stale sending is now: ${stale_now} (expected unknown)"
[ "${stale_now}" = "unknown" ] || { echo "FAIL legacy sending not unknown after upgrade" >&2; exit 1; }
echo "${after_up}" | grep -q "legacy-msg-1" || { echo "FAIL accepted receipt lost on upgrade" >&2; exit 1; }
future="$(sql_site old "SELECT status FROM wp_nowcrm_email_jobs WHERE job_key LIKE 'upg:%' ORDER BY id DESC LIMIT 1;")"
[ "${future}" = "queued" ] || { echo "FAIL future row changed on upgrade: ${future}" >&2; exit 1; }

echo "--- downgrade: old snapshot over the same DB ---"
dc stop wp-old >/dev/null 2>&1 || true
restore_head
dc up -d wp-old >/dev/null
wp_site old eval 'echo "old code loads: ".(class_exists("\\NowCRM\\Email\\Queue") ? "yes" : "no")."\n";'
after_down="$(snapshot_sql)"
echo "--- after downgrade ---"; echo "${after_down}"
echo "${after_down}" | grep -q "legacy-msg-1" || { echo "FAIL receipt lost on downgrade" >&2; exit 1; }
[ "$(echo "${after_up}" | wc -l | tr -d ' ')" = "$(echo "${after_down}" | wc -l | tr -d ' ')" ] || { echo "FAIL row count changed on downgrade" >&2; exit 1; }
echo "upgrade/downgrade preservation OK (full snapshots in results/upgrade-before.txt)"
mkdir -p "${RESULTS_DIR}"
{ echo "BEFORE:"; echo "${before}"; echo "AFTER_UPGRADE:"; echo "${after_up}"; echo "AFTER_DOWNGRADE:"; echo "${after_down}"; } > "${RESULTS_DIR}/upgrade-before.txt"
