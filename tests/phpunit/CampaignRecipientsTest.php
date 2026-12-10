<?php
/**
 * Delivered campaign recipient queries, bulk tags and safe failed retries.
 *
 * @package NowCRM
 */

use NowCRM\Campaign\Campaigns;
use NowCRM\Campaign\RecipientReport;
use NowCRM\Campaign\Routes;
use NowCRM\Email\EmailDispatcher;
use NowCRM\Email\EmailJobRepository;
use NowCRM\Email\Queue;
use NowCRM\Email\SuppressionRepository;
use NowCRM\Email\Tracking;
use NowCRM\Terms\TermRepository;

/**
 * @covers \NowCRM\Campaign\RecipientReport
 * @covers \NowCRM\Campaign\Routes
 */
final class CampaignRecipientsTest extends NowCrmTestCase {

	private EmailJobRepository $jobs;
	private int $campaign;

	public function set_up(): void {
		parent::set_up();

		$this->jobs = new EmailJobRepository();
		$this->set_settings(
			array(
				'email_sending_enabled'      => true,
				'email_transport'            => 'capture',
				'email_from_name'            => 'Fixture Store',
				'email_from_address'         => 'sender@example.test',
				'campaign_tracking_enabled'  => true,
			)
		);

		$this->campaign = $this->make_campaign( array( 'title' => 'Recipient report fixture' ) );
		update_post_meta( $this->campaign, Campaigns::META_TRACKING, wp_slash( (string) wp_json_encode( array( 'open' => true, 'click' => true ) ) ) );
		update_post_meta(
			$this->campaign,
			Campaigns::META_SNAPSHOT,
			wp_slash( (string) wp_json_encode( Campaigns::snapshot( $this->campaign, Campaigns::draft( get_post( $this->campaign ) ) ) ) )
		);
		update_post_meta( $this->campaign, Campaigns::META_STATUS, Campaigns::STATUS_SENT );
	}

	/**
	 * Queue, claim and mark one job.
	 *
	 * @param string               $status accepted|failed|unknown.
	 * @param string               $email  Recipient.
	 * @param array<string, mixed> $contact Contact overrides.
	 * @param array{open?: bool, click?: bool}|null $tracking Applied flags; null keeps a legacy job unmarked.
	 * @return array{job:int,contact:int}
	 */
	private function make_job( string $status, string $email, array $contact = array(), ?array $tracking = array( 'open' => true, 'click' => true ) ): array {
		$contact = $this->make_contact( array_merge( array( 'email' => $email, 'status' => 'subscribed' ), $contact ) );

		$job = $this->jobs->enqueue(
			array(
				'job_key'     => 'recipient-report-' . wp_generate_password( 8, false ),
				'kind'        => 'campaign',
				'campaign_id' => $this->campaign,
				'contact_id'  => $contact,
				'recipient'   => $email,
				'subject'     => 'Fixture',
			)
		);

		$this->assertIsInt( $job );

		// Claim only admits campaign rows while the campaign is sending. The
		// fixture marks the job immediately, then restores the report state.
		update_post_meta( $this->campaign, Campaigns::META_STATUS, Campaigns::STATUS_SENDING );

		$claim = 'claim-' . $job;
		$rows  = $this->jobs->claim( 1, $claim );

		$this->assertNotEmpty( $rows );
		$this->assertSame( (int) $job, (int) $rows[0]['id'] );

		if ( 'accepted' === $status ) {
			$this->assertTrue( $this->jobs->mark_accepted( (int) $job, $claim, 'message-' . $job, 'capture', $tracking ) );
		} elseif ( 'unknown' === $status ) {
			$this->assertTrue( $this->jobs->mark_unknown( (int) $job, $claim, 'timeout' ) );
		} else {
			$this->assertTrue( $this->jobs->mark_failed( (int) $job, $claim, 'connect failed', false ) );
		}

		update_post_meta( $this->campaign, Campaigns::META_STATUS, Campaigns::STATUS_SENT );

		return array( 'job' => (int) $job, 'contact' => $contact );
	}

	public function test_filters_and_counts_use_the_original_jobs_and_events(): void {
		$accepted = $this->make_job( 'accepted', 'accepted@example.test' );
		$opened   = $this->make_job( 'accepted', 'opened@example.test' );
		$clicked  = $this->make_job( 'accepted', 'clicked@example.test' );
		$failed   = $this->make_job( 'failed', 'failed@example.test' );
		$unknown  = $this->make_job( 'unknown', 'unknown@example.test' );

		$tracking = new Tracking();

		$this->assertTrue( $tracking->record( 'open:' . $this->campaign . ':' . $opened['contact'], 'open', $this->campaign, $opened['job'], $opened['contact'] ) );
		$this->assertTrue( $tracking->record( 'click:' . $this->campaign . ':' . $clicked['contact'] . ':offer', 'click', $this->campaign, $clicked['job'], $clicked['contact'], 'https://example.test/offer' ) );

		$report = new RecipientReport();
		$counts = $report->counts( $this->campaign );

		$this->assertSame( 5, $counts[ RecipientReport::FILTER_ALL ] );
		$this->assertSame( 3, $counts[ RecipientReport::FILTER_SENT ] );
		$this->assertSame( 1, $counts[ RecipientReport::FILTER_OPENED ] );
		$this->assertSame( 2, $counts[ RecipientReport::FILTER_UNOPENED ] );
		$this->assertSame( 1, $counts[ RecipientReport::FILTER_CLICKED ] );
		$this->assertSame( 2, $counts[ RecipientReport::FILTER_UNCLICKED ] );
		$this->assertSame( 1, $counts[ RecipientReport::FILTER_FAILED ] );
		$this->assertSame( 1, $counts[ RecipientReport::FILTER_UNKNOWN ] );
		$this->assertSame( 1, $counts[ RecipientReport::FILTER_RETRYABLE ] );

		$opened_page = $report->query( $this->campaign, array( 'filter' => 'opened' ) );
		$this->assertNotWPError( $opened_page );
		$this->assertCount( 1, $opened_page['items'] );
		$this->assertSame( $opened['contact'], $opened_page['items'][0]['contact_id'] );
		$this->assertTrue( $opened_page['items'][0]['opened'] );

		$link_page = $report->query( $this->campaign, array( 'filter' => 'link', 'link' => 'https://example.test/offer' ) );
		$this->assertNotWPError( $link_page );
		$this->assertCount( 1, $link_page['items'] );
		$this->assertSame( $clicked['contact'], $link_page['items'][0]['contact_id'] );

		$retryable = $report->retry_batch( $this->campaign );
		$this->assertSame( array( $failed['job'] ), $retryable['job_ids'] );
		$this->assertTrue( $retryable['done'] );
	}

	public function test_retry_rejects_unknown_accepted_and_provider_marked_jobs(): void {
		$accepted = $this->make_job( 'accepted', 'retry-accepted@example.test' );
		$unknown  = $this->make_job( 'unknown', 'retry-unknown@example.test' );
		$failed   = $this->make_job( 'failed', 'retry-failed@example.test' );

		$this->assertFalse( $this->jobs->retry_campaign( $accepted['job'], $this->campaign ) );
		$this->assertFalse( $this->jobs->retry_campaign( $unknown['job'], $this->campaign ) );

		global $wpdb;
		$wpdb->update(
			\NowCRM\Support\Schema::table( 'email_jobs' ),
			array( 'delivery_status' => 'bounced', 'delivery_error' => 'hard bounce' ),
			array( 'id' => $failed['job'] ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		$this->assertFalse( $this->jobs->retry_campaign( $failed['job'], $this->campaign ) );
	}

	public function test_retry_requeues_a_failed_campaign_job_and_the_queue_allows_it_after_send_finished(): void {
		$failed = $this->make_job( 'failed', 'retry-send@example.test' );

		$this->assertTrue( $this->jobs->retry_campaign( $failed['job'], $this->campaign ) );

		$job = $this->jobs->get( $failed['job'] );

		$this->assertSame( EmailJobRepository::STATUS_QUEUED, $job['status'] );
		$this->assertTrue( ! empty( $job['payload']['retry'] ) );
		$this->assertSame( Campaigns::STATUS_SENT, Campaigns::state( $this->campaign ) );
		$this->assertSame( 1, $this->jobs->due_count(), 'A sent campaign retry job must be counted as due.' );

		( new Queue() )->run();

		$job = $this->jobs->get( $failed['job'] );

		$this->assertSame( EmailJobRepository::STATUS_ACCEPTED, $job['status'], (string) $job['last_error'] );

		$log = get_option( EmailDispatcher::CAPTURE_OPTION, array() );
		$this->assertCount( 1, $log );
		$this->assertSame( 'retry-send@example.test', $log[0]['to'] );
	}

	public function test_tracking_filters_use_applied_send_flags_and_keep_existing_events(): void {
		$opened = $this->make_job( 'accepted', 'historical-open@example.test' );

		$tracking = new Tracking();
		$this->assertTrue( $tracking->record( 'open:' . $this->campaign . ':' . $opened['contact'], 'open', $this->campaign, $opened['job'], $opened['contact'] ) );
		$this->assertTrue( $tracking->record( 'click:' . $this->campaign . ':' . $opened['contact'] . ':offer', 'click', $this->campaign, $opened['job'], $opened['contact'], 'https://example.test/offer' ) );

		$this->set_settings( array( 'campaign_tracking_enabled' => false ) );

		$report = new RecipientReport();
		$state  = $report->tracking_state( $this->campaign );

		$this->assertTrue( $state['open'], 'The applied send-time flag, not the current global gate, owns classification.' );
		$this->assertTrue( $state['click'] );
		$this->assertTrue( $state['has_open'], 'Historical open events must remain visible.' );
		$this->assertTrue( $state['has_click'], 'Historical click events must remain visible.' );

		$filters = RecipientReport::filters( $state );

		$this->assertArrayHasKey( RecipientReport::FILTER_OPENED, $filters );
		$this->assertArrayHasKey( RecipientReport::FILTER_CLICKED, $filters );
		$this->assertArrayHasKey( RecipientReport::FILTER_UNOPENED, $filters );
		$this->assertArrayHasKey( RecipientReport::FILTER_UNCLICKED, $filters );

		$opened_page = $report->query( $this->campaign, array( 'filter' => RecipientReport::FILTER_OPENED ) );
		$this->assertNotWPError( $opened_page );
		$this->assertSame( 1, $opened_page['total'] );

		$unopened = $report->query( $this->campaign, array( 'filter' => RecipientReport::FILTER_UNOPENED ) );
		$this->assertNotWPError( $unopened );
		$this->assertSame( 0, $unopened['total'] );

		$counts = $report->counts( $this->campaign, $state );
		$this->assertSame( 1, $counts[ RecipientReport::FILTER_OPENED ] );
		$this->assertSame( 0, $counts[ RecipientReport::FILTER_UNOPENED ] );
	}

	public function test_send_time_disabled_or_legacy_tracking_stays_unknown(): void {
		$disabled = $this->make_job( 'accepted', 'send-time-disabled@example.test', array(), array( 'open' => false, 'click' => false ) );
		$legacy   = $this->make_job( 'accepted', 'legacy-no-marker@example.test', array(), null );

		$this->set_settings( array( 'campaign_tracking_enabled' => true ) );

		$report = new RecipientReport();
		$state  = $report->tracking_state( $this->campaign );

		$this->assertFalse( $state['open'], 'A send with tracking off must not become classified after opt-in.' );
		$this->assertFalse( $state['click'] );
		$this->assertArrayNotHasKey( RecipientReport::FILTER_UNOPENED, RecipientReport::filters( $state ) );
		$this->assertArrayNotHasKey( RecipientReport::FILTER_UNCLICKED, RecipientReport::filters( $state ) );

		$blocked = $report->query( $this->campaign, array( 'filter' => RecipientReport::FILTER_UNOPENED ) );
		$this->assertWPError( $blocked, 'Unmarked or disabled sends must stay unclassifiable.' );

		// A mixed campaign is also unclassifiable for the missing flag.
		$this->make_job( 'accepted', 'mixed-open@example.test', array(), array( 'open' => true, 'click' => true ) );

		$mixed_report = new RecipientReport();
		$mixed        = $mixed_report->tracking_state( $this->campaign );

		$this->assertFalse( $mixed['open'], 'One untracked accepted job makes unopened unsafe.' );
		$this->assertFalse( $mixed['click'] );
		$this->assertNotWPError( $mixed_report->query( $this->campaign, array( 'filter' => RecipientReport::FILTER_ALL ) ) );
	}

	public function test_search_applies_to_counts_bulk_and_retry_batches(): void {
		$named  = $this->make_job( 'accepted', 'name-search@example.test', array( 'first_name' => 'Zelda' ) );
		$failed = $this->make_job( 'failed', 'retry-search@example.test' );
		$other  = $this->make_job( 'failed', 'other-search@example.test' );

		$report = new RecipientReport();
		$page   = $report->query( $this->campaign, array( 'search' => 'Zelda' ) );

		$this->assertNotWPError( $page );
		$this->assertSame( 1, $page['total'] );
		$this->assertSame( $named['job'], $page['items'][0]['id'] );
		$this->assertSame( 1, $report->counts( $this->campaign, null, 'Zelda' )[ RecipientReport::FILTER_ALL ] );

		$batch = $report->contact_batch( $this->campaign, RecipientReport::FILTER_ALL, '', 0, 200, 'Zelda' );
		$this->assertNotWPError( $batch );
		$this->assertSame( array( $named['contact'] ), $batch['contact_ids'] );

		$retry = $report->retry_batch( $this->campaign, 0, 200, 'retry-search' );
		$this->assertNotWPError( $retry );
		$this->assertSame( array( $failed['job'] ), $retry['job_ids'] );
		$this->assertNotContains( $other['job'], $retry['job_ids'] );

		$old = $this->make_job( 'accepted', 'old-address@example.test' );
		$this->assertTrue( $this->contacts->update( $old['contact'], array( 'email' => 'new-address@example.test' ) ) );

		$historical = $report->query( $this->campaign, array( 'search' => 'old-address@example.test' ) );

		$this->assertNotWPError( $historical );
		$this->assertSame( 1, $historical['total'] );
		$this->assertSame( 'old-address@example.test', $historical['items'][0]['recipient'], 'Search must keep the frozen send address.' );
	}

	public function test_retry_eligibility_requires_a_subscribed_unsuppressed_recipient(): void {
		$unsubscribed = $this->make_job( 'failed', 'unsubscribed-retry@example.test' );
		$suppressed   = $this->make_job( 'failed', 'suppressed-retry@example.test' );

		$this->assertTrue( $this->contacts->set_status( $unsubscribed['contact'], 'unsubscribed', 'test' ) );
		$this->assertTrue( ( new SuppressionRepository() )->add( 'suppressed-retry@example.test', SuppressionRepository::REASON_MANUAL, 'test' ) );

		$this->assertFalse( $this->jobs->retry_campaign( $unsubscribed['job'], $this->campaign ) );
		$this->assertFalse( $this->jobs->retry_campaign( $suppressed['job'], $this->campaign ) );

		$report = new RecipientReport();

		$this->assertSame( 0, $report->counts( $this->campaign )[ RecipientReport::FILTER_RETRYABLE ] );
		$batch = $report->retry_batch( $this->campaign );
		$this->assertNotWPError( $batch );
		$this->assertSame( array(), $batch['job_ids'] );
	}

	public function test_explicit_recipient_actions_target_selected_jobs(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$first  = $this->make_job( 'accepted', 'explicit-first@example.test' );
		$second = $this->make_job( 'accepted', 'explicit-second@example.test' );
		$failed = $this->make_job( 'failed', 'explicit-retry@example.test' );
		$tag    = ( new TermRepository() )->create( TermRepository::TYPE_TAG, 'Explicit recipients ' . wp_generate_password( 4, false ) );

		$this->assertIsInt( $tag );

		$call = function ( string $action, array $job_ids ) use ( $tag ): array {
			$request = new \WP_REST_Request( 'POST', '/nowcrm/v1/campaigns/' . $this->campaign . '/report-recipients/actions' );
			$request->set_url_params( array( 'id' => $this->campaign ) );
			$request->set_param( 'action', $action );
			$request->set_param( 'tag_id', $tag );
			$request->set_param( 'filter', 'all' );
			$request->set_param( 'job_ids', $job_ids );
			$request->set_param( 'all_matching', false );

			$response = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status() );

			return (array) $response->get_data();
		};

		$added = $call( 'add_tag', array( $first['job'] ) );

		$this->assertSame( 'add_tag', $added['action'] );
		$this->assertSame( 1, $added['contacts'] );
		$this->assertSame( 1, $added['changed'] );
		$this->assertTrue( $added['done'] );

		$terms = new TermRepository();
		$first_terms = array_map( static fn( array $term ): int => (int) $term['id'], $terms->for_contact( $first['contact'] ) );
		$second_terms = array_map( static fn( array $term ): int => (int) $term['id'], $terms->for_contact( $second['contact'] ) );

		$this->assertContains( (int) $tag, $first_terms );
		$this->assertNotContains( (int) $tag, $second_terms );

		$removed = $call( 'remove_tag', array( $first['job'] ) );

		$this->assertSame( 'remove_tag', $removed['action'] );
		$this->assertSame( 1, $removed['changed'] );
		$this->assertTrue( $removed['done'] );
		$this->assertNotContains(
			(int) $tag,
			array_map( static fn( array $term ): int => (int) $term['id'], $terms->for_contact( $first['contact'] ) )
		);

		$retried = $call( 'retry', array( $failed['job'] ) );

		$this->assertSame( 'retry', $retried['action'] );
		$this->assertSame( 1, $retried['retried'] );
		$this->assertTrue( $retried['done'] );
		$this->assertSame( EmailJobRepository::STATUS_QUEUED, $this->jobs->get( $failed['job'] )['status'] );
	}

	public function test_all_matching_tag_action_returns_one_batch_cursor(): void {
		$tag = ( new TermRepository() )->create( TermRepository::TYPE_TAG, 'Cursor recipients ' . wp_generate_password( 4, false ) );
		$this->assertIsInt( $tag );

		for ( $i = 0; $i < 201; $i++ ) {
			$this->make_job( 'accepted', 'cursor-' . $i . '@example.test' );
		}

		$request = new \WP_REST_Request( 'POST', '/nowcrm/v1/campaigns/' . $this->campaign . '/report-recipients/actions' );
		$request->set_url_params( array( 'id' => $this->campaign ) );
		$request->set_param( 'action', 'add_tag' );
		$request->set_param( 'tag_id', $tag );
		$request->set_param( 'filter', 'all' );
		$request->set_param( 'all_matching', true );

		$first = ( new Routes() )->report_recipient_action( $request );

		$this->assertIsArray( $first );
		$this->assertSame( RecipientReport::BATCH, $first['contacts'] );
		$this->assertFalse( $first['done'] );
		$this->assertGreaterThan( 0, $first['next_after'] );
		$this->assertGreaterThan( 0, $first['upper'] );

		$request->set_param( 'after', $first['next_after'] );
		$request->set_param( 'upper', $first['upper'] );

		$second = ( new Routes() )->report_recipient_action( $request );

		$this->assertIsArray( $second );
		$this->assertSame( 1, $second['contacts'] );
		$this->assertTrue( $second['done'] );
	}

	public function test_bulk_tag_uses_all_matching_contacts_not_only_the_page(): void {
		$opened = array();

		for ( $i = 0; $i < 25; $i++ ) {
			$opened[] = $this->make_job( 'accepted', 'bulk-open-' . $i . '@example.test' );
		}

		$tracking = new Tracking();

		foreach ( $opened as $row ) {
			$tracking->record( 'open:' . $this->campaign . ':' . $row['contact'], 'open', $this->campaign, $row['job'], $row['contact'] );
		}

		$tag = ( new TermRepository() )->create( TermRepository::TYPE_TAG, 'Bulk recipients ' . wp_generate_password( 4, false ) );
		$this->assertIsInt( $tag );

		$request = new \WP_REST_Request( 'POST', '/nowcrm/v1/campaigns/' . $this->campaign . '/report-recipients/actions' );
		$request->set_url_params( array( 'id' => $this->campaign ) );
		$request->set_param( 'action', 'add_tag' );
		$request->set_param( 'tag_id', $tag );
		$request->set_param( 'filter', 'opened' );
		$request->set_param( 'all_matching', true );

		$result = ( new Routes() )->report_recipient_action( $request );

		$this->assertIsArray( $result );
		$this->assertSame( 'add_tag', $result['action'] );
		$this->assertSame( 25, $result['contacts'] );
		$this->assertTrue( $result['done'] );

		$terms = new TermRepository();

		foreach ( $opened as $row ) {
			$ids = array_map( static fn( array $term ): int => (int) $term['id'], $terms->for_contact( $row['contact'] ) );
			$this->assertContains( (int) $tag, $ids );
		}
	}
}
