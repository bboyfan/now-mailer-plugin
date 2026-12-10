<?php
/**
 * Last-click attribution: source mapping, cookie lock and order projection.
 *
 * @package NowCRM
 */

use NowCRM\Email\Attribution;
use NowCRM\Email\EmailJobRepository;
use NowCRM\Email\Tracking;
use NowCRM\Support\Schema;
use NowCRM\Woo\OrderSync;

/**
 * @covers \NowCRM\Email\Attribution
 */
final class AttributionTest extends NowCrmTestCase {

	private Attribution $attribution;

	private EmailJobRepository $jobs;

	public function set_up(): void {
		parent::set_up();

		$this->attribution = new Attribution();
		$this->jobs        = new EmailJobRepository();
		$this->set_settings(
			array(
				'campaign_tracking_enabled' => true,
				'sequence_tracking_enabled' => true,
			)
		);

		unset( $_COOKIE[ Attribution::cookie_name() ] );
	}

	public function tear_down(): void {
		unset( $_COOKIE[ Attribution::cookie_name() ] );

		parent::tear_down();
	}

	public function test_source_from_job_maps_campaign_sequence_and_automation(): void {
		$campaign = $this->accepted_job( 'campaign', array( 'campaign_id' => 42 ), 'campaign@example.test' );

		$source = $this->attribution->source_from_job( $campaign );

		$this->assertSame( 'campaign', $source['source_type'] );
		$this->assertSame( 42, $source['source_id'] );
		$this->assertSame( (int) $campaign['id'], $source['job_id'] );
		$this->assertSame( '', $source['step'] );
		$this->assertSame( 0, $source['run_id'] );
		$this->assertSame( Attribution::MODEL, $source['model'] );
		$this->assertSame( Attribution::DEFAULT_WINDOW_DAYS, $source['window_days'] );

		$sequence = $this->accepted_job(
			'sequence',
			array(
				'payload' => array(
					'sequence_id' => 7,
					'step_uuid'   => 'uuid-step-1',
				),
			),
			'sequence@example.test'
		);

		$source = $this->attribution->source_from_job( $sequence );

		$this->assertSame( 'sequence', $source['source_type'] );
		$this->assertSame( 7, $source['source_id'] );
		$this->assertSame( 'uuid-step-1', $source['step'] );
		$this->assertSame( 0, $source['run_id'] );

		$automation = $this->accepted_job(
			'automation',
			array(
				'payload' => array(
					'automation_id' => 9,
					'step_id'       => 12,
					'run_id'        => 33,
				),
			),
			'automation@example.test'
		);

		$source = $this->attribution->source_from_job( $automation );

		$this->assertSame( 'automation', $source['source_type'] );
		$this->assertSame( 9, $source['source_id'] );
		$this->assertSame( '12', $source['step'] );
		$this->assertSame( 33, $source['run_id'] );
	}

	public function test_source_from_job_excludes_cart_test_consent_custom_and_unaccepted(): void {
		$cart = $this->job( 'cart', array( 'cart_id' => 5 ), 'cart@example.test' );
		$this->mark_accepted( (int) $cart['id'] );

		$this->assertNull( $this->attribution->source_from_job( $this->job_row( (int) $cart['id'] ) ) );

		$cart_automation = $this->job(
			'automation',
			array(
				'cart_id' => 6,
				'payload' => array(
					'automation_id' => 4,
					'step_id'       => 2,
					'run_id'        => 8,
				),
			),
			'cart-automation@example.test'
		);
		$this->mark_accepted( (int) $cart_automation['id'] );

		$this->assertNull( $this->attribution->source_from_job( $this->job_row( (int) $cart_automation['id'] ) ) );

		foreach ( array( 'test', 'consent', 'custom' ) as $kind ) {
			$job = $this->job( $kind, array(), $kind . '@example.test' );
			$this->mark_accepted( (int) $job['id'] );

			$this->assertNull( $this->attribution->source_from_job( $this->job_row( (int) $job['id'] ) ), $kind . ' must not attribute.' );
		}

		$queued = $this->job( 'campaign', array( 'campaign_id' => 43 ), 'queued@example.test' );

		$this->assertNull( $this->attribution->source_from_job( $this->job_row( (int) $queued['id'] ) ), 'A queued job must not attribute.' );
	}

	public function test_duplicate_click_keeps_one_event_but_refreshes_the_token(): void {
		$this->set_settings( array( 'campaign_tracking_enabled' => true ) );

		$contact = $this->make_contact( array( 'email' => 'duplicate@example.test' ) );
		$job     = $this->accepted_job(
			'campaign',
			array(
				'campaign_id' => 77,
				'contact_id'  => $contact,
			),
			'duplicate@example.test'
		);

		$payload = array(
			'j' => (int) $job['id'],
			'c' => 77,
			't' => $contact,
			'u' => home_url( '/offer' ),
		);

		$tracking = new Tracking();
		$payload  = $tracking->verify( $tracking->sign( $payload ) );

		$this->assertIsArray( $payload );
		$this->assertTrue( $tracking->record_click( $payload, home_url( '/offer' ) ) );
		$this->assertFalse( $tracking->record_click( $payload, home_url( '/offer' ) ) );

		global $wpdb;
		$events = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE job_id = %d AND type = %s',
				Schema::table( 'email_events' ),
				(int) $job['id'],
				'click'
			)
		);

		$this->assertSame( 1, $events );

		$source = $this->attribution->source_from_job( $job );
		$early  = $this->attribution->issue_token( $source, time() - 60 );
		$late   = $this->attribution->issue_token( $source, time() );

		$this->assertNotSame( $early, $late, 'A later click must move the cookie token forward.' );

		$data = $tracking->verify( $late );
		$this->assertSame( 'campaign', $data['s'] );
		$this->assertSame( 77, $data['i'] );
		$this->assertSame( (int) $job['id'], $data['j'] );

		$this->assertTrue( $this->attribution->remember_click( $payload, home_url( '/offer' ) ) );
		$this->assertFalse( $this->attribution->remember_click( $payload, 'https://outside.example/offer' ) );
	}

	public function test_remember_click_rejects_operational_links_and_foreign_site_tokens(): void {
		$contact = $this->make_contact( array( 'email' => 'system-link@example.test' ) );
		$job     = $this->accepted_job(
			'campaign',
			array(
				'campaign_id' => 90,
				'contact_id'  => $contact,
			),
			'system-link@example.test'
		);

		$tracking = new Tracking();
		$payload  = $tracking->verify(
			$tracking->sign(
				array(
					'j' => (int) $job['id'],
					'c' => 90,
					't' => $contact,
					'u' => home_url( '/?nowcrm_preferences=1' ),
				)
			)
		);

		$this->assertIsArray( $payload );
		$this->assertFalse( $this->attribution->remember_click( $payload, home_url( '/?nowcrm_preferences=1' ) ) );
		$this->assertFalse( $this->attribution->remember_click( $payload, home_url( '/?nowcrm_recover=1' ) ) );

		$foreign = $tracking->verify(
			$tracking->sign(
				array(
					'j' => (int) $job['id'],
					'c' => 90,
					't' => $contact,
					'b' => 0,
					'u' => home_url( '/offer' ),
				)
			)
		);

		$this->assertIsArray( $foreign );
		$this->assertFalse( $tracking->site_matches( $foreign ) );
		$this->assertFalse( $this->attribution->remember_click( $foreign, home_url( '/offer' ) ) );
	}

	public function test_lock_order_rejects_a_cookie_from_another_blog(): void {
		$contact = $this->make_contact( array( 'email' => 'foreign-cookie@example.test' ) );
		$job     = $this->accepted_job(
			'campaign',
			array(
				'campaign_id' => 91,
				'contact_id'  => $contact,
			),
			'foreign-cookie@example.test'
		);

		$token = ( new Tracking() )->sign(
			array(
				'v'   => 1,
				'b'   => 0,
				'j'   => (int) $job['id'],
				's'   => 'campaign',
				'i'   => 91,
				'st'  => '',
				'r'   => 0,
				'ts'  => time(),
				'exp' => time() + HOUR_IN_SECONDS,
			)
		);

		$_COOKIE[ Attribution::cookie_name() ] = $token;

		$order = $this->make_order(
			array(
				'billing_email' => 'foreign-cookie@example.test',
				'total'         => 100,
			)
		);

		$this->assertFalse( $this->attribution->lock_order( $order ) );
		$this->assertSame( array(), $this->attribution->order_meta( $order ) );
	}

	public function test_lock_order_rejects_a_billing_email_mismatch(): void {
		$contact = $this->make_contact( array( 'email' => 'buyer@example.test' ) );
		$job     = $this->accepted_job(
			'campaign',
			array(
				'campaign_id' => 88,
				'contact_id'  => $contact,
			),
			'other-recipient@example.test'
		);

		$this->store_cookie( $job );

		$order = $this->make_order(
			array(
				'billing_email' => 'buyer@example.test',
				'total'         => 100,
			)
		);

		$this->assertFalse( $this->attribution->lock_order( $order ) );
		$this->assertSame( array(), $this->attribution->order_meta( $order ) );
	}

	public function test_lock_order_rejects_an_expired_token(): void {
		$contact = $this->make_contact( array( 'email' => 'expired@example.test' ) );
		$job     = $this->accepted_job(
			'campaign',
			array(
				'campaign_id' => 89,
				'contact_id'  => $contact,
			),
			'expired@example.test'
		);

		$token = ( new Tracking() )->sign(
			array(
				'v'   => 1,
				'j'   => (int) $job['id'],
				's'   => 'campaign',
				'i'   => 89,
				'st'  => '',
				'r'   => 0,
				'ts'  => time() - 3600,
				'exp' => time() - 60,
			)
		);

		$_COOKIE[ Attribution::cookie_name() ] = $token;

		$order = $this->make_order(
			array(
				'billing_email' => 'expired@example.test',
				'total'         => 100,
			)
		);

		$this->assertFalse( $this->attribution->lock_order( $order ) );
		$this->assertSame( array(), $this->attribution->order_meta( $order ) );
	}

	public function test_lock_order_rejects_when_tracking_is_disabled_after_click(): void {
		$contact = $this->make_contact( array( 'email' => 'tracking-off@example.test' ) );
		$job     = $this->accepted_job(
			'campaign',
			array(
				'campaign_id' => 92,
				'contact_id'  => $contact,
			),
			'tracking-off@example.test'
		);

		$this->store_cookie( $job );
		$this->set_settings( array( 'campaign_tracking_enabled' => false ) );

		$order = $this->make_order(
			array(
				'billing_email' => 'tracking-off@example.test',
				'total'         => 100,
			)
		);

		$this->assertFalse( $this->attribution->lock_order( $order ) );
		$this->assertSame( array(), $this->attribution->order_meta( $order ) );
	}

	public function test_checkout_hook_writes_order_meta_once(): void {
		$contact = $this->make_contact( array( 'email' => 'checkout@example.test' ) );
		$job     = $this->accepted_job(
			'campaign',
			array(
				'campaign_id' => 90,
				'contact_id'  => $contact,
			),
			'checkout@example.test'
		);

		$this->store_cookie( $job );

		$order = $this->make_order(
			array(
				'billing_email' => 'checkout@example.test',
				'total'         => 250,
			)
		);

		$this->attribution->register();

		do_action( 'woocommerce_checkout_create_order', $order, array() );

		$first = $this->attribution->order_meta( $order );

		$this->assertSame( 'campaign', $first['source_type'] );
		$this->assertSame( 90, $first['source_id'] );
		$this->assertNotSame( '', $first['attributed_at'] );

		do_action( 'woocommerce_checkout_create_order', $order, array() );

		$this->assertSame( $first, $this->attribution->order_meta( $order ), 'The first checkout write must win.' );
	}

	public function test_store_api_hook_writes_meta_and_syncs_only_when_woo_sync_is_enabled(): void {
		$email   = 'store-api@example.test';
		$contact = $this->make_contact( array( 'email' => $email ) );
		$job     = $this->accepted_job(
			'campaign',
			array(
				'campaign_id' => 91,
				'contact_id'  => $contact,
			),
			$email
		);

		$this->store_cookie( $job );
		$this->attribution->register();

		$order = $this->make_order(
			array(
				'billing_email' => $email,
				'total'         => 150,
			)
		);

		do_action( 'woocommerce_store_api_checkout_order_processed', $order );

		$this->assertSame( 'campaign', $this->attribution->order_meta( $order )['source_type'] );
		$this->assertNull( $this->links->find_by_order( $order->get_id() ), 'Woo sync is off: the link must not be written.' );

		$this->set_settings( array( 'woo_sync_enabled' => true ) );

		$this->store_cookie( $job );

		$synced = $this->make_order(
			array(
				'billing_email' => $email,
				'total'         => 160,
			)
		);

		do_action( 'woocommerce_store_api_checkout_order_processed', $synced );

		$row = $this->links->find_by_order( $synced->get_id() );

		$this->assertIsArray( $row );
		$this->assertSame( 'campaign', $row['attribution_source'] );
		$this->assertSame( 91, $row['attribution_source_id'] );
	}

	public function test_order_link_projection_keeps_a_locked_attribution_on_a_later_sync(): void {
		$email   = 'projection@example.test';
		$contact = $this->make_contact( array( 'email' => $email ) );
		$job     = $this->accepted_job(
			'sequence',
			array(
				'contact_id' => $contact,
				'payload'    => array(
					'sequence_id' => 55,
					'step_uuid'   => 'uuid-projection',
					'tracking'    => array( 'sequence' => true ),
				),
			),
			$email
		);

		$this->store_cookie( $job );

		$order = $this->make_order(
			array(
				'billing_email' => $email,
				'total'         => 320,
				'status'        => 'completed',
			)
		);

		$this->assertTrue( $this->attribution->lock_order( $order ) );

		$result = ( new OrderSync() )->sync_order( $order );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		$row = $this->links->find_by_order( $order->get_id() );

		$this->assertSame( 'sequence', $row['attribution_source'] );
		$this->assertSame( 55, $row['attribution_source_id'] );
		$this->assertSame( 'uuid-projection', $row['attribution_step'] );
		$this->assertSame( (int) $job['id'], $row['attribution_job_id'] );
		$this->assertSame( Attribution::MODEL, $row['attribution_model'] );
		$this->assertSame( Attribution::DEFAULT_WINDOW_DAYS, $row['attribution_window_days'] );

		// A later sync without order meta must not erase the locked projection.
		$order->delete_meta_data( Attribution::META );
		$order->save_meta_data();

		$order = wc_get_order( $order->get_id() );

		$this->assertSame( array(), $this->attribution->order_meta( $order ) );
		$this->assertIsArray( ( new OrderSync() )->sync_order( $order ) );

		$row = $this->links->find_by_order( $order->get_id() );

		$this->assertSame( 'sequence', $row['attribution_source'] );
		$this->assertSame( 55, $row['attribution_source_id'] );
		$this->assertSame( (int) $job['id'], $row['attribution_job_id'] );
	}

	/**
	 * Create a queued job.
	 *
	 * @param string               $kind One of the job kinds.
	 * @param array<string, mixed> $args Overrides.
	 * @param string               $email Recipient.
	 * @return array<string, mixed>
	 */
	private function job( string $kind, array $args, string $email ): array {
		$id = $this->jobs->enqueue(
			array_merge(
				array(
					'job_key'   => $kind . ':' . wp_generate_uuid4(),
					'kind'      => $kind,
					'recipient' => $email,
					'subject'   => 'Fixture',
				),
				$args
			)
		);

		$this->assertIsInt( $id );

		$job = $this->jobs->get( (int) $id );

		$this->assertIsArray( $job );

		return $job;
	}

	/**
	 * Create an accepted job.
	 *
	 * @param string               $kind One of the job kinds.
	 * @param array<string, mixed> $args Overrides.
	 * @param string               $email Recipient.
	 * @return array<string, mixed>
	 */
	private function accepted_job( string $kind, array $args, string $email ): array {
		$job = $this->job( $kind, $args, $email );

		$this->mark_accepted( (int) $job['id'] );

		return $this->job_row( (int) $job['id'] );
	}

	private function mark_accepted( int $id ): void {
		global $wpdb;

		$wpdb->update( Schema::table( 'email_jobs' ), array( 'status' => 'accepted' ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
	}

	private function job_row( int $id ): array {
		$job = $this->jobs->get( $id );

		$this->assertIsArray( $job );

		return $job;
	}

	/**
	 * Prime the attribution cookie from a stored job.
	 *
	 * @param array<string, mixed> $job Job row.
	 */
	private function store_cookie( array $job ): void {
		$source = $this->attribution->source_from_job( $job );

		$this->assertIsArray( $source );

		$_COOKIE[ Attribution::cookie_name() ] = $this->attribution->issue_token( $source, time() );
	}
}
