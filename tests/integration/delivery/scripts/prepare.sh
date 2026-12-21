#!/usr/bin/env bash
# Build disposable inputs: pristine per-site WP core copies + explicit old NOW snapshot.
# Idempotent; refuses to clobber a live stack unless --force.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"

[ -d "${WP_CORE_SRC}" ] || { echo "WP core not found: ${WP_CORE_SRC} (set DELIVERY_WP_CORE_SRC)" >&2; exit 1; }
[ -d "${FLUENT_SRC}" ] || { echo "FluentCRM not found: ${FLUENT_SRC} (set DELIVERY_FLUENT_SRC)" >&2; exit 1; }
grep -Eq '^[[:space:]]*\*[[:space:]]*Version:[[:space:]]+3\.3\.1([[:space:]]|$)' "${FLUENT_SRC}/fluent-crm.php" || { echo "FluentCRM is not 3.3.1: ${FLUENT_SRC}" >&2; exit 1; }

if [ "${1:-}" != "--force" ] && dc ps --status running -q 2>/dev/null | grep -q .; then
	echo "Stack is running. Stop it first (scripts/down.sh) or re-run with --force." >&2; exit 1
fi

mkdir -p "${WORK_DIR}/sites" "${WORK_DIR}/old-now" "${RESULTS_DIR}"
for slug in new old fluent; do
	mkdir -p "${WORK_DIR}/${slug}/capture"
	if [ ! -f "${WORK_DIR}/sites/${slug}/wp-includes/version.php" ]; then
		echo "copying WP core -> .work/sites/${slug}"
		# Pristine core only: no dev plugins/mu-plugins/uploads/staging from the source site.
		rsync -a --delete \
			--exclude 'wp-config.php' \
			--exclude 'wp-content/cache/' --exclude 'wp-content/upgrade/' \
			--exclude 'wp-content/uploads/' --exclude 'wp-content/debug.log' \
			--exclude 'wp-content/mu-plugins/' --exclude 'wp-content/plugins/' \
			--exclude 'wp-content/wp-staging/' --exclude 'wp-content/fluent-snippet-storage/' \
			--exclude 'wp-content/jetpack-waf/' --exclude 'wp-content/wphb-logs/' \
			"${WP_CORE_SRC}/" "${WORK_DIR}/sites/${slug}/"
	fi
	rm -f "${WORK_DIR}/sites/${slug}/wp-config.php"   # regenerated per-site by up.sh
	mkdir -p "${WORK_DIR}/sites/${slug}/wp-content/mu-plugins" \
		"${WORK_DIR}/sites/${slug}/wp-content/plugins/fluent-crm" \
		"${WORK_DIR}/sites/${slug}/wp-content/plugins/now-mailer" \
		"${WORK_DIR}/sites/${slug}/wp-content/uploads"
done

echo "materializing explicit old NOW snapshot (${DELIVERY_OLD_NOW_SRC}) -> .work/old-now"
prepare_old_snapshot
echo "prepared. Next: scripts/up.sh"
