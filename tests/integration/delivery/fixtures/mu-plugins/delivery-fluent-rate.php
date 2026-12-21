<?php
/**
 * Pins FluentCRM's effective global limit for the benchmark.
 * FluentCRM computes limit = emails_per_second - 3 (floor 4); the harness
 * sets emails_per_second = effective+3 AND this filter, so the effective rate
 * is exactly DELIVERY_FLUENT_EFFECTIVE_RATE (default 5) in both the single-
 * and multi-thread code paths. No-op on non-Fluent sites.
 *
 * @package NowCRM\DeliveryHarness
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'fluent_crm/global_email_limit_per_second',
	static function () {
		return max( 1, (int) ( getenv( 'DELIVERY_FLUENT_EFFECTIVE_RATE' ) ?: 5 ) );
	},
	10,
	0
);
