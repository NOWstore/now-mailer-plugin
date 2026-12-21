#!/usr/bin/env bash
# Shared paths/helpers for the delivery harness. Source, do not execute.
DELIVERY_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
NOW_MAILER_DIR="$(cd "${DELIVERY_DIR}/../../.." && pwd)"
REPO_ROOT="$(cd "${NOW_MAILER_DIR}/../.." && pwd)"
WP_CORE_SRC="${DELIVERY_WP_CORE_SRC:-${REPO_ROOT}/site}"
FLUENT_SRC="${DELIVERY_FLUENT_SRC:-${REPO_ROOT}/plugins/fluent-crm}"
WORK_DIR="${DELIVERY_DIR}/.work"
RESULTS_DIR="${DELIVERY_DIR}/results"
export DELIVERY_DIR NOW_MAILER_DIR REPO_ROOT WP_CORE_SRC FLUENT_SRC WORK_DIR RESULTS_DIR
# HARNESS-4: every drain/poll loop is checked in <=60s budget windows.
DELIVERY_BUDGET_S="${DELIVERY_BUDGET_S:-60}"
# HARNESS-5: Fluent effective rate (emails_per_second = effective + 3).
DELIVERY_FLUENT_EFFECTIVE_RATE="${DELIVERY_FLUENT_EFFECTIVE_RATE:-5}"
# HARNESS-1: explicit old NOW snapshot source (dir or zip). No git archive:
# plugins/ is gitignored here, so HEAD trees are unreliable/absent.
DELIVERY_OLD_NOW_SRC="${DELIVERY_OLD_NOW_SRC:-${NOW_MAILER_DIR}/dist/now-mailer-1.3.1.zip}"
export DELIVERY_BUDGET_S DELIVERY_FLUENT_EFFECTIVE_RATE DELIVERY_OLD_NOW_SRC

dc() { (cd "${DELIVERY_DIR}" && docker compose "$@"); }
svc_web() { case "$1" in new) echo wp-new;; old) echo wp-old;; fluent) echo wp-fluent;; *) echo "unknown site: $1" >&2; return 1;; esac; }
svc_cli() { case "$1" in new) echo cli-new;; old) echo cli-old;; fluent) echo cli-fluent;; *) echo "unknown site: $1" >&2; return 1;; esac; }
db_name() { case "$1" in new) echo delivery_new;; old) echo delivery_old;; fluent) echo delivery_fluent;; *) echo "unknown site: $1" >&2; return 1;; esac; }

# Run wp-cli for a site in a one-off cli container on the isolated network.
# HARNESS-6: forward harness env explicitly (compose run does not inherit host env).
wp_site() {
	local site="$1"; shift
	dc run --rm -T \
		-e "DELIVERY_RATE=${DELIVERY_RATE:-}" -e "DELIVERY_BATCH=${DELIVERY_BATCH:-}" \
		-e "DELIVERY_TRANSPORT_DELAY_MS=${DELIVERY_TRANSPORT_DELAY_MS:-}" \
		-e "DELIVERY_DELAY_BEFORE_CAPTURE_MS=${DELIVERY_DELAY_BEFORE_CAPTURE_MS:-}" \
		-e "DELIVERY_KILL_AFTER_CAPTURE=${DELIVERY_KILL_AFTER_CAPTURE:-}" \
		-e "DELIVERY_FLUENT_EFFECTIVE_RATE=${DELIVERY_FLUENT_EFFECTIVE_RATE}" \
		-e "DELIVERY_SEED_COUNT=${DELIVERY_SEED_COUNT:-}" -e "DELIVERY_SEED_RUN=${DELIVERY_SEED_RUN:-}" \
		-e "DELIVERY_REPORT_SITE=${DELIVERY_REPORT_SITE:-}" -e "DELIVERY_REPORT_RUN=${DELIVERY_REPORT_RUN:-}" \
		"$(svc_cli "${site}")" wp --path=/var/www/html "$@"
}
# HARNESS-1: materialize .work/old-now from DELIVERY_OLD_NOW_SRC (dir or zip).
prepare_old_snapshot() {
	[ -e "${DELIVERY_OLD_NOW_SRC}" ] || { echo "old NOW snapshot source not found: ${DELIVERY_OLD_NOW_SRC}" >&2; echo "Set DELIVERY_OLD_NOW_SRC to an explicit snapshot dir or zip (e.g. dist/now-mailer-1.3.1.zip)." >&2; return 1; }
	rm -rf "${WORK_DIR}/old-now"; mkdir -p "${WORK_DIR}/old-now"
	if [ -d "${DELIVERY_OLD_NOW_SRC}" ]; then
		rsync -a --exclude 'node_modules/' --exclude '.git/' --exclude 'tests/integration/delivery/.work/' "${DELIVERY_OLD_NOW_SRC}/" "${WORK_DIR}/old-now/"
	else
		unzip -q -o "${DELIVERY_OLD_NOW_SRC}" -d "${WORK_DIR}/old-now-tmp"
		if [ -f "${WORK_DIR}/old-now-tmp/now-mailer.php" ]; then mv "${WORK_DIR}/old-now-tmp/"* "${WORK_DIR}/old-now/" 2>/dev/null || true;
		else mv "${WORK_DIR}/old-now-tmp"/*/* "${WORK_DIR}/old-now/" 2>/dev/null || true; fi
		rm -rf "${WORK_DIR}/old-now-tmp"
	fi
	test -f "${WORK_DIR}/old-now/now-mailer.php" || { echo "old snapshot missing now-mailer.php: ${DELIVERY_OLD_NOW_SRC}" >&2; return 1; }
}
# HARNESS-4/5: recreate a web service so exported DELIVERY_TRANSPORT_DELAY_MS /
# DELIVERY_FLUENT_EFFECTIVE_RATE are what Apache loopback/cron actually sees.
refresh_web() { local site="$1"; dc up -d --force-recreate "$(svc_web "${site}")" >/dev/null; }
# Run an arbitrary command in a site's Apache container.
in_web() {
	local site="$1"; shift
	dc exec -T "$(svc_web "${site}")" "$@"
}
# SQL against a site DB via the db container (admin socket user).
sql_site() {
	local site="$1"
	local sql="$2"
	dc exec -T db mariadb -uroot -p"${DELIVERY_DB_ROOT_PASSWORD:-rootpass123}" "$(db_name "${site}")" -N -e "${sql}"
}
now_epoch_ms() { python3 -c 'import time; print(int(time.time()*1000))'; }
# Host JSON parsing (no host PHP assumed): python3 hostjson.py {get,annotate,dupcheck,ratecheck,summarize}
hostjson() { python3 "${DELIVERY_DIR}/scripts/hostjson.py" "$@"; }
