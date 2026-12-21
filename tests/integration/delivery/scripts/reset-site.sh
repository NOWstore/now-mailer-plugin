#!/usr/bin/env bash
# Empty one site's delivery state (jobs/contacts/subscribers + capture logs)
# without reinstalling WordPress. Usage: reset-site.sh <new|old|fluent>
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
site="${1:?usage: reset-site.sh <new|old|fluent>}"
case "${site}" in
	new|old)
		sql_site "${site}" "DELETE FROM wp_nowcrm_email_jobs; DELETE FROM wp_nowcrm_contacts; DELETE FROM wp_nowcrm_legacy_campaigns;" || true
		# HARNESS-6: DELIVERY_RATE/DELIVERY_BATCH are forwarded by wp_site();
		# reset also clears pending wakes so a stale loopback/cron tick cannot
		# fire into the next cell (wake options/transients + scheduled hooks).
		wp_site "${site}" eval '
			global $wpdb;
			\NowCRM\Support\Settings::update(array("email_sending_enabled"=>true,"email_transport"=>"wp_mail","email_throttle_per_second"=>(int)(getenv("DELIVERY_RATE")?:5),"email_batch_size"=>(int)(getenv("DELIVERY_BATCH")?:20)));
			delete_option(\NowCRM\Email\WorkerHealth::OPTION); delete_option(\NowCRM\Email\EmailDispatcher::CAPTURE_OPTION);
			// Rate-limiter slot + tick metrics (guarded: absent on the old snapshot).
			delete_option("nowcrm_worker_next_send_at");
			if (defined("\NowCRM\Email\WorkerHealth::METRICS_OPTION")) { delete_option(\NowCRM\Email\WorkerHealth::METRICS_OPTION); }
			delete_option("nowcrm_worker_metrics");
			wp_unschedule_hook("nowcrm_send_batch"); wp_unschedule_hook("nowcrm_email_worker");
			$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE \"%wake%\" OR option_name LIKE \"_transient_nowcrm%\" OR option_name LIKE \"_transient_timeout_nowcrm%\"");'
		;;
	fluent)
		sql_site fluent "DELETE FROM wp_fc_campaign_emails; DELETE FROM wp_fc_subscribers;" || true
		wp_site fluent eval 'delete_option("_fc_email_rate_tat");'
		;;
esac
rm -f "${WORK_DIR}/${site}/capture/"*.jsonl
echo "reset ${site}"
