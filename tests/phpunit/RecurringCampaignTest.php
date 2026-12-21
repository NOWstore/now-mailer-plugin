<?php
/**
 * Recurring campaign schedule, dedupe, and child creation.
 *
 * @package NowCRM
 */

use NowCRM\Admin\CampaignPage;
use NowCRM\Campaign\Campaigns;
use NowCRM\Campaign\Delivery;
use NowCRM\Campaign\Recurring;
use NowCRM\Email\EmailJobRepository;

final class RecurringCampaignTest extends NowCrmTestCase {

	private EmailJobRepository $jobs;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->jobs = new EmailJobRepository();
		$this->set_settings(
			array(
				'email_sending_enabled'    => true,
				'email_transport'          => 'capture',
				'email_throttle_per_second' => 50,
			)
		);
	}

	/**
	 * Settings array for next-run tests.
	 */
	private function schedule( string $frequency, string $time, string $day = '' ): array {
		return array(
			'status'    => Recurring::STATUS_ACTIVE,
			'enabled'   => true,
			'frequency' => $frequency,
			'time'      => $time,
			'day'       => $day,
			'auto_send' => false,
		);
	}

	/**
	 * Site-local timestamp for a wall clock time.
	 */
	private function local( string $datetime ): int {
		return ( new DateTimeImmutable( $datetime, wp_timezone() ) )->getTimestamp();
	}

	/**
	 * Site-local label for a UTC value returned by next_run_at().
	 */
	private function label( ?string $utc ): string {
		return null === $utc || '' === $utc ? '' : get_date_from_gmt( $utc, 'Y-m-d H:i' );
	}

	/**
	 * Call the recurring REST endpoint.
	 */
	private function api( string $method, int $id, array $data = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/nowcrm/v1/campaigns/' . $id . '/recurring' );
		if ( 'GET' === $method ) {
			$request->set_query_params( $data );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $data ) );
		}

		return rest_do_request( $request );
	}

	/**
	 * Call the campaign delivery endpoint.
	 */
	private function delivery( int $id, array $data ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/nowcrm/v1/campaigns/' . $id . '/delivery' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $data ) );

		return rest_do_request( $request );
	}

	/**
	 * Draft revision token for the review endpoint.
	 */
	private function revision( int $id ): string {
		return Campaigns::revision( Campaigns::draft( Campaigns::get( $id ) ) );
	}

	/**
	 * Recurring schedule revision token for optimistic locking.
	 */
	private function schedule_revision( int $id ): string {
		return Recurring::schedule_revision( Recurring::settings( $id ) );
	}

	/**
	 * Campaign review response.
	 */
	private function review( int $id ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/nowcrm/v1/campaigns/' . $id . '/review' );
		$request->set_query_params( array( 'revision' => $this->revision( $id ) ) );

		return rest_do_request( $request );
	}

	/**
	 * Create a campaign that can act as a recurring parent.
	 *
	 * @param array<string, mixed> $overrides Post overrides plus `recurring` and `due`.
	 */
	private function make_recurring_parent( array $overrides = array() ): int {
		$id = $this->make_campaign( $overrides );
		$this->make_contact( array( 'email' => 'recurring-' . wp_generate_password( 6, false ) . '@example.test' ) );

		$settings = array_merge(
			array(
				'frequency' => 'daily',
				'time'      => '09:00',
				'day'       => '',
				'status'    => Recurring::STATUS_ACTIVE,
				'auto_send' => false,
			),
			$overrides['recurring'] ?? array()
		);

		$saved = Recurring::save( $id, $settings );
		$this->assertIsArray( $saved, 'Recurring settings must save.' );

		if ( ! empty( $overrides['due'] ) ) {
			update_post_meta( $id, Recurring::META_NEXT_RUN, gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) );
		}

		return $id;
	}

	public function test_daily_next_run_keeps_a_slot_that_is_far_enough_ahead(): void {
		$settings = $this->schedule( 'daily', '09:00' );

		$this->assertSame(
			'2026-03-10 09:00',
			$this->label( Recurring::next_run_at( $settings, Recurring::CUT_SECONDS, $this->local( '2026-03-10 08:00:00' ) ) )
		);
		$this->assertSame(
			'2026-03-11 09:00',
			$this->label( Recurring::next_run_at( $settings, Recurring::CUT_SECONDS, $this->local( '2026-03-10 08:45:00' ) ) )
		);
		$this->assertSame(
			'2026-03-11 09:00',
			$this->label( Recurring::next_run_at( $settings, Recurring::CUT_SECONDS, $this->local( '2026-03-10 11:00:00' ) ) )
		);
	}

	public function test_weekly_next_run_uses_the_selected_weekday(): void {
		$settings = $this->schedule( 'weekly', '09:00', 'wed' );

		$this->assertSame(
			'2026-03-11 09:00',
			$this->label( Recurring::next_run_at( $settings, Recurring::CUT_SECONDS, $this->local( '2026-03-09 10:00:00' ) ) )
		);
		$this->assertSame(
			'2026-03-11 09:00',
			$this->label( Recurring::next_run_at( $settings, Recurring::CUT_SECONDS, $this->local( '2026-03-11 08:00:00' ) ) )
		);
		$this->assertSame(
			'2026-03-18 09:00',
			$this->label( Recurring::next_run_at( $settings, Recurring::CUT_SECONDS, $this->local( '2026-03-11 08:45:00' ) ) )
		);
	}

	public function test_monthly_next_run_clamps_the_day_to_the_month_length(): void {
		$settings = $this->schedule( 'monthly', '09:00', '31' );

		$this->assertSame(
			'2026-01-31 09:00',
			$this->label( Recurring::next_run_at( $settings, Recurring::CUT_SECONDS, $this->local( '2026-01-15 12:00:00' ) ) )
		);
		$this->assertSame(
			'2026-02-28 09:00',
			$this->label( Recurring::next_run_at( $settings, Recurring::CUT_SECONDS, $this->local( '2026-01-31 12:00:00' ) ) )
		);
		$this->assertSame(
			'2026-02-28 09:00',
			$this->label( Recurring::next_run_at( $settings, Recurring::CUT_SECONDS, $this->local( '2026-02-05 12:00:00' ) ) )
		);
	}

	public function test_settings_reject_incomplete_schedules(): void {
		$id = $this->make_campaign();

		$this->assertSame(
			'nowcrm_recurring_time',
			Recurring::save( $id, array( 'frequency' => 'daily', 'time' => '9am' ) )->get_error_code()
		);
		$this->assertSame(
			'nowcrm_recurring_frequency',
			Recurring::save( $id, array( 'frequency' => 'hourly', 'time' => '09:00' ) )->get_error_code()
		);
		$this->assertSame(
			'nowcrm_recurring_day',
			Recurring::save( $id, array( 'frequency' => 'weekly', 'time' => '09:00' ) )->get_error_code()
		);
		$this->assertSame(
			'nowcrm_recurring_day',
			Recurring::save( $id, array( 'frequency' => 'monthly', 'time' => '09:00', 'day' => '32' ) )->get_error_code()
		);

		$saved = Recurring::save( $id, array( 'frequency' => 'monthly', 'time' => '7:05', 'day' => '15' ) );
		$this->assertIsArray( $saved );
		$this->assertSame( 'monthly', $saved['frequency'] );
		$this->assertSame( '07:05', $saved['time'] );
		$this->assertSame( '15', $saved['day'] );
	}

	public function test_activation_requires_a_subject_and_body(): void {
		$id = $this->make_campaign( array( 'subject' => '', 'html' => '' ) );

		$result = Recurring::save( $id, array( 'frequency' => 'daily', 'time' => '09:00', 'status' => 'active' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'nowcrm_recurring_content', $result->get_error_code() );
	}

	public function test_runner_creates_one_draft_child_with_copied_content(): void {
		$parent = $this->make_recurring_parent(
			array(
				'due'       => true,
				'title'     => 'Template parent',
				'subject'   => 'Template subject',
				'html'      => '<p>Template body</p>',
				'audience'  => array(
					'scope'   => 'all',
					'include' => array(),
					'exclude' => array(),
				),
			)
		);

		update_post_meta( $parent, Campaigns::META_PREHEADER, 'Template preheader' );
		update_post_meta( $parent, Campaigns::META_FROM_NAME, 'NOW Shop' );
		update_post_meta( $parent, Campaigns::META_FROM_ADDR, 'shop@example.test' );
		update_post_meta( $parent, Campaigns::META_REPLY_TO, 'reply@example.test' );
		update_post_meta( $parent, Campaigns::META_FOOTER, 'Footer text' );
		update_post_meta( $parent, Campaigns::META_TRACKING, (string) wp_json_encode( array( 'open' => true, 'click' => false ) ) );
		update_post_meta( $parent, Campaigns::META_UTM, (string) wp_json_encode( array( 'enabled' => true, 'source' => 'newsletter', 'medium' => 'email', 'campaign' => 'q1', 'term' => '', 'content' => '' ) ) );

		$slot = (string) get_post_meta( $parent, Recurring::META_NEXT_RUN, true );
		$this->assertNotSame( '', $slot );

		$this->assertSame( 1, ( new Recurring() )->run() );

		$children = Recurring::children( $parent );
		$this->assertCount( 1, $children );

		$child = Campaigns::get( $children[0] );
		$this->assertNotNull( $child );
		$this->assertSame( 'draft', Campaigns::state( $child->ID ) );
		$this->assertSame( (string) $parent, (string) get_post_meta( $child->ID, Recurring::META_PARENT, true ) );
		$this->assertSame(
			Recurring::period_key( Recurring::settings( $parent ), $slot ),
			(string) get_post_meta( $child->ID, Recurring::META_SLOT, true )
		);
		$this->assertSame( '', (string) get_post_meta( $child->ID, Recurring::META_STATUS, true ) );

		$source = Campaigns::draft( get_post( $parent ) );
		$copy   = Campaigns::draft( $child );
		foreach ( array( 'mode', 'html', 'subject', 'preheader', 'from_name', 'from_address', 'reply_to', 'footer_text', 'audience', 'tracking', 'utm' ) as $field ) {
			$this->assertSame( $source[ $field ], $copy[ $field ], $field . ' must be copied.' );
		}
		$this->assertSame( '<p>Template body</p>', $copy['html'] );
		$this->assertNotSame( $source['title'], $copy['title'] );

		$summary = Recurring::summary( $parent );
		$this->assertSame( 1, $summary['child_count'] );
		$this->assertSame( $child->ID, $summary['last_child']['id'] );
		$this->assertNotSame( '', $summary['last_run_at'] );
		$this->assertNotSame( '', $summary['next_run_at'] );
		$this->assertSame( '', $summary['error'] );
	}

	public function test_one_child_per_period(): void {
		$parent = $this->make_recurring_parent( array( 'due' => true ) );
		$slot   = (string) get_post_meta( $parent, Recurring::META_NEXT_RUN, true );
		$settings = Recurring::settings( $parent );

		$this->assertIsInt( Recurring::generate_for( $parent, $settings, $slot ) );

		$second = Recurring::generate_for( $parent, $settings, $slot );
		$this->assertWPError( $second );
		$this->assertSame( 'nowcrm_recurring_duplicate', $second->get_error_code() );
		$this->assertCount( 1, Recurring::children( $parent ) );

		// A runner that sees the same slot again creates nothing.
		update_post_meta( $parent, Recurring::META_NEXT_RUN, $slot );
		$this->assertSame( 0, ( new Recurring() )->run() );
		$this->assertCount( 1, Recurring::children( $parent ) );
	}

	public function test_paused_and_disabled_parents_do_not_generate(): void {
		$parent = $this->make_recurring_parent( array( 'due' => true ) );

		$this->assertIsArray( Recurring::pause( $parent ) );
		$this->assertSame( 0, ( new Recurring() )->run() );
		$this->assertCount( 0, Recurring::children( $parent ) );

		$this->assertIsArray( Recurring::disable( $parent ) );
		$settings = Recurring::settings( $parent );
		$this->assertSame( 'inactive', $settings['status'] );
		$this->assertFalse( $settings['enabled'] );
		$this->assertSame( '', $settings['next_run_at'] );
		$this->assertSame( 0, ( new Recurring() )->run() );
		$this->assertCount( 0, Recurring::children( $parent ) );
	}

	public function test_invalid_source_creates_no_child_and_records_the_failure(): void {
		$parent = $this->make_campaign( array( 'subject' => '', 'html' => '' ) );
		$this->make_contact();

		update_post_meta( $parent, Recurring::META_STATUS, Recurring::STATUS_ACTIVE );
		update_post_meta( $parent, Recurring::META_FREQUENCY, 'daily' );
		update_post_meta( $parent, Recurring::META_TIME, '09:00' );
		update_post_meta( $parent, Recurring::META_NEXT_RUN, gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) );

		$this->assertSame( 0, ( new Recurring() )->run() );
		$this->assertCount( 0, Recurring::children( $parent ) );
		$this->assertStringContainsString( '主旨', Recurring::settings( $parent )['error'] );
	}

	public function test_manual_generate_now_uses_the_period_key(): void {
		$parent   = $this->make_recurring_parent();
		$slot     = (string) get_post_meta( $parent, Recurring::META_NEXT_RUN, true );
		$settings = Recurring::settings( $parent );

		$this->assertSame( 'active', $settings['status'] );

		$child = Recurring::generate_now( $parent );
		$this->assertIsInt( $child );
		$this->assertSame(
			Recurring::period_key( $settings, $slot ),
			(string) get_post_meta( $child, Recurring::META_SLOT, true )
		);

		update_post_meta( $parent, Recurring::META_NEXT_RUN, $slot );
		$again = Recurring::generate_now( $parent );
		$this->assertWPError( $again );
		$this->assertSame( 'nowcrm_recurring_duplicate', $again->get_error_code() );
		$this->assertCount( 1, Recurring::children( $parent ) );
	}

	public function test_auto_send_needs_the_parent_flag_and_delivery_acceptance(): void {
		$draft_parent = $this->make_recurring_parent( array( 'due' => true ) );
		$this->assertSame( 1, ( new Recurring() )->run() );
		$draft_child = Recurring::children( $draft_parent )[0];
		$this->assertSame( 'draft', Campaigns::state( $draft_child ) );
		$this->assertSame( 0, $this->jobs->campaign_stats( $draft_child )['total'] );

		$auto_parent = $this->make_recurring_parent(
			array(
				'due'       => true,
				'recurring' => array( 'auto_send' => true ),
			)
		);
		$this->assertSame( 1, ( new Recurring() )->run() );
		$auto_child = Recurring::children( $auto_parent )[0];
		$this->assertGreaterThan( 0, $this->jobs->campaign_stats( $auto_child )['total'] );
		$this->assertNotSame( 'draft', Campaigns::state( $auto_child ) );
	}

	public function test_auto_send_stays_draft_when_delivery_is_disabled(): void {
		$this->set_settings( array( 'email_sending_enabled' => false ) );
		$parent = $this->make_recurring_parent(
			array(
				'due'       => true,
				'recurring' => array( 'auto_send' => true ),
			)
		);

		$this->assertSame( 1, ( new Recurring() )->run() );
		$child = Recurring::children( $parent )[0];
		$this->assertSame( 'draft', Campaigns::state( $child ) );
		$this->assertSame( 0, $this->jobs->campaign_stats( $child )['total'] );
		$this->assertNotSame( '', (string) get_post_meta( $child, Recurring::META_ERROR, true ) );
	}

	public function test_child_content_is_independent_of_the_parent(): void {
		$parent = $this->make_recurring_parent( array( 'due' => true, 'subject' => 'Original subject', 'html' => '<p>Original body</p>' ) );

		$this->assertSame( 1, ( new Recurring() )->run() );
		$child = Recurring::children( $parent )[0];

		update_post_meta( $parent, Campaigns::META_SUBJECT, 'Changed subject' );
		update_post_meta( $parent, Campaigns::META_HTML, '<p>Changed body</p>' );

		$copy = Campaigns::draft( Campaigns::get( $child ) );
		$this->assertSame( 'Original subject', $copy['subject'] );
		$this->assertSame( '<p>Original body</p>', $copy['html'] );
	}

	public function test_rest_recurring_saves_and_generates_one_child(): void {
		$parent = $this->make_recurring_parent();

		$saved = $this->api(
			'PUT',
			$parent,
			array(
				'status'            => 'active',
				'revision'          => $this->revision( $parent ),
				'schedule_revision' => $this->schedule_revision( $parent ),
				'frequency'         => 'weekly',
				'time'              => '10:30',
				'day'               => 'thu',
				'auto_send'         => false,
			)
		);
		$this->assertSame( 200, $saved->get_status() );

		$data = $saved->get_data();
		$this->assertSame( 'weekly', $data['recurring']['frequency'] );
		$this->assertSame( '10:30', $data['recurring']['time'] );
		$this->assertSame( 'thu', $data['recurring']['day'] );
		$this->assertFalse( $data['recurring']['auto_send'] );
		$this->assertNotSame( '', $data['recurring']['next_run_at'] );
		$this->assertSame( $this->schedule_revision( $parent ), $data['schedule_revision'] );
		$this->assertSame( $this->schedule_revision( $parent ), $data['recurring']['schedule_revision'] );
		$this->assertTrue( $data['is_draft'] );
		$this->assertFalse( $data['is_child'] );

		$slot = (string) get_post_meta( $parent, Recurring::META_NEXT_RUN, true );

		$read = $this->api( 'GET', $parent );
		$this->assertSame( 200, $read->get_status() );
		$this->assertSame( 'weekly', $read->get_data()['recurring']['frequency'] );

		$generated = $this->api(
			'POST',
			$parent,
			array(
				'op'                => 'generate',
				'revision'          => $this->revision( $parent ),
				'schedule_revision' => $this->schedule_revision( $parent ),
			)
		);
		$this->assertSame( 201, $generated->get_status() );
		$this->assertIsInt( $generated->get_data()['child_id'] );
		$this->assertSame( 1, $generated->get_data()['recurring']['child_count'] );

		update_post_meta( $parent, Recurring::META_NEXT_RUN, $slot );
		$duplicate = $this->api(
			'POST',
			$parent,
			array(
				'op'                => 'generate',
				'revision'          => $this->revision( $parent ),
				'schedule_revision' => $this->schedule_revision( $parent ),
			)
		);
		$this->assertSame( 409, $duplicate->get_status() );
		$this->assertSame( 'nowcrm_recurring_duplicate', $duplicate->get_data()['code'] );

		$paused = $this->api( 'POST', $parent, array( 'op' => 'pause', 'schedule_revision' => $this->schedule_revision( $parent ) ) );
		$this->assertSame( 200, $paused->get_status() );
		$this->assertSame( 'paused', $paused->get_data()['recurring']['status'] );

		$disabled = $this->api( 'POST', $parent, array( 'op' => 'disable', 'schedule_revision' => $this->schedule_revision( $parent ) ) );
		$this->assertSame( 200, $disabled->get_status() );
		$this->assertSame( 'inactive', $disabled->get_data()['recurring']['status'] );
		$this->assertSame( '', $disabled->get_data()['recurring']['next_run_at'] );
	}

	public function test_rest_recurring_rejects_invalid_values(): void {
		$parent = $this->make_recurring_parent();

		$invalid = $this->api( 'PUT', $parent, array( 'status' => 'active', 'revision' => $this->revision( $parent ), 'frequency' => 'daily', 'time' => '9am' ) );
		$this->assertSame( 422, $invalid->get_status() );
		$this->assertSame( 'nowcrm_recurring_time', $invalid->get_data()['code'] );

		$bad_op = $this->api( 'POST', $parent, array( 'op' => 'destroy' ) );
		$this->assertSame( 400, $bad_op->get_status() );
	}

	public function test_rest_recurring_requires_campaign_edit_capability(): void {
		$parent = $this->make_recurring_parent();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->api( 'GET', $parent )->get_status() );
		$this->assertSame(
			403,
			$this->api( 'PUT', $parent, array( 'status' => 'active', 'revision' => $this->revision( $parent ), 'frequency' => 'daily', 'time' => '09:00' ) )->get_status()
		);
		$this->assertSame( 403, $this->api( 'POST', $parent, array( 'op' => 'generate', 'revision' => $this->revision( $parent ) ) )->get_status() );
		$this->assertSame( 0, Recurring::child_count( $parent ) );
	}

	public function test_rest_recurring_inactive_save_creates_nothing_and_generated_child_joins_history(): void {
		$parent = $this->make_recurring_parent( array( 'recurring' => array( 'status' => Recurring::STATUS_INACTIVE ) ) );

		$inactive = $this->api(
			'PUT',
			$parent,
			array(
				'revision'          => $this->revision( $parent ),
				'schedule_revision' => $this->schedule_revision( $parent ),
				'frequency'         => 'daily',
				'time'              => '08:15',
				'day'               => '',
				'auto_send'         => false,
			)
		);
		$this->assertSame( 200, $inactive->get_status() );
		$this->assertSame( 'inactive', $inactive->get_data()['recurring']['status'] );
		$this->assertSame( 0, $inactive->get_data()['child_count'] );
		$this->assertSame( array(), $inactive->get_data()['children'] );
		$this->assertSame( 0, Recurring::child_count( $parent ) );

		$before = Campaigns::draft( Campaigns::get( $parent ) );

		$this->assertSame(
			200,
			$this->api(
				'PUT',
				$parent,
				array(
					'status'            => 'active',
					'revision'          => $this->revision( $parent ),
					'schedule_revision' => $this->schedule_revision( $parent ),
					'frequency'         => 'daily',
					'time'              => '08:15',
					'day'               => '',
					'auto_send'         => false,
				)
			)->get_status()
		);

		$generated = $this->api(
			'POST',
			$parent,
			array(
				'op'                => 'generate',
				'revision'          => $this->revision( $parent ),
				'schedule_revision' => $this->schedule_revision( $parent ),
			)
		);
		$this->assertSame( 201, $generated->get_status() );

		$data    = $generated->get_data();
		$child   = (int) $data['child_id'];
		$history = $data['children'];

		$this->assertSame( 1, $data['child_count'] );
		$this->assertCount( 1, $history );
		$this->assertSame( $child, $history[0]['id'] );
		$this->assertSame( Recurring::STATUS_ACTIVE, $data['recurring']['status'] );
		$this->assertNotSame( '', $history[0]['created'] );
		$this->assertSame( Campaigns::status_label( Campaigns::state( $child ) ), $history[0]['status_label'] );
		$this->assertSame( CampaignPage::url( $child ), $history[0]['url'] );

		$after = Campaigns::draft( Campaigns::get( $parent ) );
		$this->assertSame( $before['subject'], $after['subject'] );
		$this->assertSame( $before['html'], $after['html'] );
		$this->assertSame( $before['audience'], $after['audience'] );
	}

	public function test_incomplete_audience_blocks_recurring_activation_resume_and_generation(): void {
		$parent = $this->make_recurring_parent();
		update_post_meta( $parent, Campaigns::META_AUDIENCE_INCOMPLETE, '1' );

		// Generation and activation are blocked, including a stale revision.
		$stale = $this->api( 'POST', $parent, array( 'op' => 'generate', 'revision' => 'stale', 'schedule_revision' => $this->schedule_revision( $parent ) ) );
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 'nowcrm_draft_changed', $stale->get_data()['code'] );

		$generate = $this->api( 'POST', $parent, array( 'op' => 'generate', 'revision' => $this->revision( $parent ), 'schedule_revision' => $this->schedule_revision( $parent ) ) );
		$this->assertSame( 422, $generate->get_status() );
		$this->assertSame( 'nowcrm_invalid_audience', $generate->get_data()['code'] );
		$this->assertSame( 0, Recurring::child_count( $parent ) );
		$this->assertWPError( Recurring::generate_now( $parent ) );
		$this->assertSame( 0, Recurring::child_count( $parent ) );

		// Pause and disable stay available; resume via REST requires the current revision.
		$this->assertSame( 200, $this->api( 'POST', $parent, array( 'op' => 'pause', 'schedule_revision' => $this->schedule_revision( $parent ) ) )->get_status() );

		$missing = $this->api( 'POST', $parent, array( 'op' => 'resume', 'schedule_revision' => $this->schedule_revision( $parent ) ) );
		$this->assertSame( 409, $missing->get_status() );
		$this->assertSame( 'paused', Recurring::settings( $parent )['status'] );

		$resumed = $this->api( 'POST', $parent, array( 'op' => 'resume', 'revision' => $this->revision( $parent ), 'schedule_revision' => $this->schedule_revision( $parent ) ) );
		$this->assertSame( 422, $resumed->get_status() );
		$this->assertSame( 'nowcrm_invalid_audience', $resumed->get_data()['code'] );
		$this->assertSame( 'paused', Recurring::settings( $parent )['status'] );
		$this->assertWPError( Recurring::resume( $parent ) );

		// A REST schedule edit that (re)activates is rejected inside the transaction.
		$put = $this->api(
			'PUT',
			$parent,
			array(
				'status'            => 'active',
				'revision'          => $this->revision( $parent ),
				'schedule_revision' => $this->schedule_revision( $parent ),
				'frequency'         => 'daily',
				'time'              => '09:00',
			)
		);
		$this->assertSame( 422, $put->get_status() );
		$this->assertSame( 'nowcrm_invalid_audience', $put->get_data()['code'] );
		$this->assertSame( 'paused', Recurring::settings( $parent )['status'] );

		// Any settings PUT is blocked while incomplete, even a paused one;
		// only the explicit pause/disable transitions above remain available.
		$paused_put = $this->api(
			'PUT',
			$parent,
			array(
				'status'            => 'paused',
				'revision'          => $this->revision( $parent ),
				'schedule_revision' => $this->schedule_revision( $parent ),
				'frequency'         => 'daily',
				'time'              => '10:00',
			)
		);
		$this->assertSame( 422, $paused_put->get_status() );
		$this->assertSame( 'nowcrm_invalid_audience', $paused_put->get_data()['code'] );
		$this->assertSame( '09:00', Recurring::settings( $parent )['time'] );
		$this->assertWPError( Recurring::save( $parent, array( 'frequency' => 'daily', 'time' => '11:00', 'status' => 'paused' ) ) );

		$stale_put = $this->api(
			'PUT',
			$parent,
			array(
				'status'            => 'paused',
				'revision'          => 'stale',
				'schedule_revision' => $this->schedule_revision( $parent ),
				'frequency'         => 'daily',
				'time'              => '10:00',
			)
		);
		$this->assertSame( 409, $stale_put->get_status() );
		$this->assertSame( 'nowcrm_draft_changed', $stale_put->get_data()['code'] );
		$this->assertSame( '09:00', Recurring::settings( $parent )['time'] );

		$this->assertSame( 200, $this->api( 'POST', $parent, array( 'op' => 'disable', 'schedule_revision' => $this->schedule_revision( $parent ) ) )->get_status() );
		$this->assertSame( 'inactive', Recurring::settings( $parent )['status'] );
	}

	public function test_recurring_parent_cannot_confirm_directly(): void {
		$parent = $this->make_recurring_parent();

		$review = $this->review( $parent );
		$this->assertSame( 200, $review->get_status() );

		$blocked = $this->delivery( $parent, array( 'op' => 'confirm', 'token' => $review->get_data()['token'] ) );
		$this->assertSame( 409, $blocked->get_status() );
		$this->assertSame( 'nowcrm_recurring_parent', $blocked->get_data()['code'] );
		$this->assertSame( 0, $this->jobs->campaign_stats( $parent )['total'] );

		$this->assertIsArray( Recurring::disable( $parent ) );
		$allowed = $this->delivery( $parent, array( 'op' => 'confirm', 'token' => $review->get_data()['token'] ) );
		$this->assertSame( 200, $allowed->get_status() );
	}

	public function test_campaign_page_renders_workspace_without_recurring_panel(): void {
		$parent = $this->make_recurring_parent();

		ob_start();
		CampaignPage::render( $parent );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="nowcrm-campaign-workspace"', $html );
		$this->assertStringContainsString( 'role="status"', $html );
		$this->assertStringContainsString( '正在載入電子報…', $html );
		$this->assertStringContainsString( '<noscript>', $html );
		$this->assertStringNotContainsString( 'nowcrm-recurring', $html );
		$this->assertStringNotContainsString( 'data-nowcrm-recurring', $html );

		$child = Recurring::generate_now( $parent );
		$this->assertIsInt( $child );

		ob_start();
		CampaignPage::render( $child );
		$child_html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="nowcrm-campaign-workspace"', $child_html );
		$this->assertStringNotContainsString( 'nowcrm-recurring', $child_html );
		$this->assertStringNotContainsString( 'data-nowcrm-recurring', $child_html );
		$this->assertStringNotContainsString( 'nowcrm-panel', $child_html );
	}

	public function test_rest_recurring_rejects_stale_schedule_revision_and_status_actions_preserve_fields(): void {
		$parent = $this->make_recurring_parent(
			array(
				'recurring' => array(
					'status'    => Recurring::STATUS_ACTIVE,
					'frequency' => 'weekly',
					'time'      => '09:00',
					'day'       => 'mon',
					'auto_send' => false,
				),
			)
		);

		$tab_a_srev = $this->api( 'GET', $parent )->get_data()['schedule_revision'];
		$tab_b_srev = $tab_a_srev;
		$draft_rev  = $this->revision( $parent );

		// Tab A changes the weekly send time (omitting status so status stays resolved under lock).
		$tab_a = $this->api(
			'PUT',
			$parent,
			array(
				'revision'          => $draft_rev,
				'schedule_revision' => $tab_a_srev,
				'frequency'         => 'weekly',
				'time'              => '11:30',
				'day'               => 'mon',
				'auto_send'         => false,
			)
		);
		$this->assertSame( 200, $tab_a->get_status() );
		$latest_srev = $tab_a->get_data()['schedule_revision'];
		$this->assertNotSame( $tab_a_srev, $latest_srev );

		// Tab B still has the same draft revision but stale schedule_revision.
		$tab_b = $this->api(
			'PUT',
			$parent,
			array(
				'revision'          => $draft_rev,
				'schedule_revision' => $tab_b_srev,
				'frequency'         => 'weekly',
				'time'              => '09:00',
				'day'               => 'fri',
				'auto_send'         => true,
			)
		);
		$this->assertSame( 409, $tab_b->get_status() );
		$this->assertSame( 'nowcrm_schedule_changed', $tab_b->get_data()['code'] );

		// Omitting schedule_revision is also rejected with 409.
		$missing_srev = $this->api(
			'PUT',
			$parent,
			array(
				'revision'  => $draft_rev,
				'frequency' => 'daily',
				'time'      => '15:00',
			)
		);
		$this->assertSame( 409, $missing_srev->get_status() );
		$this->assertSame( 'nowcrm_schedule_changed', $missing_srev->get_data()['code'] );

		// Stale status action is rejected; Tab A's settings stay intact.
		$stale_pause = $this->api( 'POST', $parent, array( 'op' => 'pause', 'schedule_revision' => $tab_b_srev ) );
		$this->assertSame( 409, $stale_pause->get_status() );
		$this->assertSame( 'nowcrm_schedule_changed', $stale_pause->get_data()['code'] );

		$stored = Recurring::settings( $parent );
		$this->assertSame( 'active', $stored['status'] );
		$this->assertSame( 'weekly', $stored['frequency'] );
		$this->assertSame( '11:30', $stored['time'] );
		$this->assertSame( 'mon', $stored['day'] );
		$this->assertFalse( $stored['auto_send'] );

		// Pause and resume with the latest schedule_revision only touch status/next_run/error.
		$paused = $this->api( 'POST', $parent, array( 'op' => 'pause', 'schedule_revision' => $latest_srev ) );
		$this->assertSame( 200, $paused->get_status() );
		$this->assertSame( 'paused', $paused->get_data()['recurring']['status'] );
		$this->assertSame( '11:30', $paused->get_data()['recurring']['time'] );
		$this->assertSame( 'mon', $paused->get_data()['recurring']['day'] );

		$resumed = $this->api(
			'POST',
			$parent,
			array(
				'op'                => 'resume',
				'revision'          => $draft_rev,
				'schedule_revision' => $paused->get_data()['schedule_revision'],
			)
		);
		$this->assertSame( 200, $resumed->get_status() );
		$this->assertSame( 'active', $resumed->get_data()['recurring']['status'] );
		$this->assertSame( 'weekly', $resumed->get_data()['recurring']['frequency'] );
		$this->assertSame( '11:30', $resumed->get_data()['recurring']['time'] );
		$this->assertSame( 'mon', $resumed->get_data()['recurring']['day'] );
	}

	public function test_pausing_or_rescheduling_mid_run_aborts_generation_and_auto_send_without_overwriting_next_run(): void {
		// 1) Paused after runner read settings, before generate_for acquires the lock.
		$parent = $this->make_recurring_parent(
			array(
				'due'       => true,
				'recurring' => array( 'auto_send' => true ),
			)
		);
		$stale_settings = Recurring::settings( $parent );
		$slot           = $stale_settings['next_run_at'];

		$this->assertIsArray( Recurring::pause( $parent ) );
		$paused_next_run = Recurring::settings( $parent )['next_run_at'];

		$aborted = Recurring::generate_for( $parent, $stale_settings, $slot, null, true );
		$this->assertWPError( $aborted );
		$this->assertSame( 'nowcrm_schedule_changed', $aborted->get_error_code() );
		$this->assertCount( 0, Recurring::children( $parent ) );
		$this->assertSame( $paused_next_run, Recurring::settings( $parent )['next_run_at'] );

		// 2) Rescheduled to a future time mid-run: old automatic worker cannot generate or clobber new next_run_at.
		$rescheduled_parent = $this->make_recurring_parent(
			array(
				'due'       => true,
				'recurring' => array( 'auto_send' => true ),
			)
		);
		$old_settings = Recurring::settings( $rescheduled_parent );
		$old_slot     = $old_settings['next_run_at'];

		$updated = Recurring::save(
			$rescheduled_parent,
			array(
				'status'    => Recurring::STATUS_ACTIVE,
				'frequency' => 'weekly',
				'time'      => '16:45',
				'day'       => 'fri',
				'auto_send' => true,
			)
		);
		$this->assertIsArray( $updated );
		$new_next_run = $updated['next_run_at'];

		$stale_auto = Recurring::generate_for( $rescheduled_parent, $old_settings, $old_slot, null, true );
		$this->assertWPError( $stale_auto );
		$this->assertSame( 'nowcrm_schedule_changed', $stale_auto->get_error_code() );
		$this->assertCount( 0, Recurring::children( $rescheduled_parent ) );
		$this->assertSame( $new_next_run, Recurring::settings( $rescheduled_parent )['next_run_at'] );

		// 3) Paused between child creation and Delivery::confirm auto-send: child stays draft, 0 jobs queued.
		$auto_parent = $this->make_recurring_parent(
			array(
				'due'       => true,
				'recurring' => array( 'auto_send' => true ),
			)
		);
		$before_pause_srev = $this->schedule_revision( $auto_parent );
		$child_id          = Campaigns::duplicate( Campaigns::get( $auto_parent ) );
		$this->assertIsInt( $child_id );
		update_post_meta( $child_id, Recurring::META_PARENT, (string) $auto_parent );

		$delivery = new Delivery();
		$review   = $delivery->review( Campaigns::get( $child_id ), $this->revision( $child_id ) );
		$this->assertIsArray( $review );

		$this->assertIsArray( Recurring::pause( $auto_parent ) );
		$confirm = $delivery->confirm( $child_id, $review['token'], '', '', $auto_parent, $before_pause_srev );
		$this->assertWPError( $confirm );
		$this->assertSame( 'nowcrm_schedule_changed', $confirm->get_error_code() );
		$this->assertSame( Campaigns::STATUS_DRAFT, Campaigns::state( $child_id ) );
		$this->assertSame( 0, $this->jobs->campaign_stats( $child_id )['total'] );

		// 4) Full cron run() inside the LEAD_SECONDS window still succeeds when schedule is unchanged.
		$lead_parent = $this->make_recurring_parent(
			array(
				'recurring' => array( 'auto_send' => true ),
			)
		);
		update_post_meta( $lead_parent, Recurring::META_NEXT_RUN, gmdate( 'Y-m-d H:i:s', time() + 600 ) );
		$this->assertSame( 1, ( new Recurring() )->run() );
		$lead_children = Recurring::children( $lead_parent );
		$this->assertCount( 1, $lead_children );
		$this->assertGreaterThan( 0, $this->jobs->campaign_stats( $lead_children[0] )['total'] );
	}
}
