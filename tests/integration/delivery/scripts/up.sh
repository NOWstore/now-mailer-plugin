#!/usr/bin/env bash
# Create the three sites (if absent), activate plugins, disable real cron
# spawning ambiguity by leaving WP-Cron enabled but driven only by harness.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
# HARNESS-4: normalized web delay (default 100ms) baked into web containers at up.
export DELIVERY_TRANSPORT_DELAY_MS="${DELIVERY_TRANSPORT_DELAY_MS:-100}"
export DELIVERY_FLUENT_EFFECTIVE_RATE

[ -f "${WORK_DIR}/sites/new/wp-includes/version.php" ] || "${DELIVERY_DIR}/scripts/prepare.sh"

dc up -d db
for i in $(seq 1 30); do
	dc exec -T db healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break
	sleep 2; [ "$i" = 30 ] && { echo "mariadb did not become healthy" >&2; exit 1; }
done

install_site() {
	local slug="$1"
	local plugin="$2"
	if wp_site "${slug}" core is-installed >/dev/null 2>&1; then
		echo "site ${slug} already installed"; return 0
	fi
	echo "installing site ${slug} (db $(db_name "${slug}"), url http://wp-${slug})"
	wp_site "${slug}" config create --dbname="$(db_name "${slug}")" \
		--dbuser="${DELIVERY_DB_USER:-delivery}" --dbpass="${DELIVERY_DB_PASSWORD:-deliverypass}" \
		--dbhost=db --dbprefix=wp_ --force \
		--extra-php='define("WP_DEBUG", true); define("WP_DEBUG_LOG", true); define("DISABLE_WP_CRON", false); define("DELIVERY_HARNESS", true);'
	wp_site "${slug}" core install --url="http://wp-${slug}" --title="delivery-${slug}" \
		--admin_user=admin --admin_password=adminpass --admin_email="admin@example.test" --skip-email
	wp_site "${slug}" plugin activate "${plugin}"
	# Keep the harness mu-plugins (capture + rate) effective in cli containers too.
	wp_site "${slug}" eval 'echo "site=".getenv("DELIVERY_SITE")." url=".home_url("/")." mail=".(wp_mail("probe@example.test","probe","x")?"ok":"fail");' || true
}

install_site new now-mailer
install_site old now-mailer
install_site fluent fluent-crm

# Fluent effective rate: emails_per_second = effective+3 (minus-3 buffer), plus
# the mu-plugin filter pinning the effective limit (see fixtures).
wp_site fluent eval '
$eff = max(1, (int) (getenv("DELIVERY_FLUENT_EFFECTIVE_RATE") ?: 5));
$all = get_option("fluentcrm-global-settings", array());
if (!is_array($all)) { $all = array(); }
$email = (isset($all["email_settings"]) && is_array($all["email_settings"])) ? $all["email_settings"] : array();
$email["emails_per_second"] = $eff + 3;
$all["email_settings"] = $email;
update_option("fluentcrm-global-settings", $all, false);
echo "fluent emails_per_second=" . $email["emails_per_second"] . " effective=" . \FluentCrm\App\Services\Libs\Mailer\GlobalRateLimiter::getLimit() . PHP_EOL;'

# Recreate web so normalized delay/rate env above is what Apache actually sees.
dc up -d --force-recreate wp-new wp-old wp-fluent
echo "up: new=http://127.0.0.1:${DELIVERY_PORT_NEW:-18081} old=http://127.0.0.1:${DELIVERY_PORT_OLD:-18082} fluent=http://127.0.0.1:${DELIVERY_PORT_FLUENT:-18083} (loopback inspection only; siteurl inside containers is http://wp-<slug>)"
echo "capture dirs: ${WORK_DIR}/new/capture ${WORK_DIR}/old/capture ${WORK_DIR}/fluent/capture"
