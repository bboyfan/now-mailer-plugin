<?php
/**
 * The six Phase 2 automation actions and their retry behavior.
 *
 * @package NowCRM
 */

use NowCRM\Automation\ActionExecutor;
use NowCRM\Automation\ActionRegistry;
use NowCRM\Automation\AutomationRepository;
use NowCRM\Automation\Engine;
use NowCRM\Automation\RunRepository;
use NowCRM\Automation\TriggerRegistry;
use NowCRM\Email\EmailJobRepository;
use NowCRM\Contacts\CustomFieldDefinitions;
use NowCRM\Contacts\CustomFieldValues;
use NowCRM\Contacts\NoteRepository;
use NowCRM\Sequences\Engine as SequenceEngine;
use NowCRM\Sequences\SequenceRepository;

/**
 * @covers \NowCRM\Automation\ActionExecutor
 * @covers \NowCRM\Automation\ActionRegistry
 */
final class AutomationActionsTest extends NowCrmTestCase {

	private ActionExecutor $executor;

	public function set_up(): void {
		parent::set_up();

		$this->set_settings( array( 'woo_sync_enabled' => true ) );
		$this->executor = new ActionExecutor();
		delete_option( CustomFieldDefinitions::OPTION );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	/**
	 * Normalize one action and execute it with a stable run context.
	 *
	 * @param string               $key     Action key.
	 * @param array<string, mixed> $raw     Raw config.
	 * @param array<string, mixed> $contact Contact row.
	 * @param array<string, mixed> $overrides Automation/run overrides.
	 * @return array<string, mixed>|WP_Error
	 */
	private function run_action( string $key, array $raw, array $contact, array $overrides = array() ) {
		$config = ActionRegistry::normalize_config( $key, $raw );

		$this->assertNotWPError( $config );

		$automation = array_merge(
			array(
				'id'          => 11,
				'trigger_key' => TriggerRegistry::ORDER_COMPLETED,
			),
			(array) ( $overrides['automation'] ?? array() )
		);
		$run = array_merge(
			array(
				'id'           => 22,
				'automation_id' => 11,
				'source_ref'   => '',
			),
			(array) ( $overrides['run'] ?? array() )
		);
		$step = array_merge(
			array(
				'id'            => 33,
				'automation_id' => 11,
				'kind'          => 'action',
				'action_key'    => $key,
				'config'        => $config,
			),
			(array) ( $overrides['step'] ?? array() )
		);

		return $this->executor->execute( $automation, $step, $contact, $run );
	}

	public function test_update_contact_updates_profile_and_custom_fields(): void {
		$this->assertNotWPError(
			CustomFieldDefinitions::save(
				array(
					array( 'label' => 'Tier', 'slug' => 'tier', 'type' => 'text' ),
				)
			)
		);

		$contact = $this->make_contact( array( 'first_name' => 'Old' ) );
		$result  = $this->run_action(
			ActionRegistry::UPDATE_CONTACT,
			array(
				'fields' => array(
					'first_name' => 'Mei',
					'city'       => 'Taipei',
					'tier'       => 'Gold',
				),
			),
			$this->contacts->get( $contact )
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'completed', $result['status'] );

		$fresh = $this->contacts->get( $contact );

		$this->assertSame( 'Mei', $fresh['first_name'] );
		$this->assertSame( 'Taipei', $fresh['city'] );
		$this->assertSame( 'Gold', ( new CustomFieldValues() )->for_contact( $contact )['tier'] );
	}

	public function test_add_note_personalizes_and_deduplicates_on_retry(): void {
		$contact = $this->make_contact( array( 'first_name' => 'Mei' ) );
		$result  = $this->run_action(
			ActionRegistry::ADD_NOTE,
			array(
				'kind'  => 'note',
				'title' => 'Called',
				'body'  => 'Hello {{first_name}}',
			),
			$this->contacts->get( $contact )
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'completed', $result['status'] );

		$notes = ( new NoteRepository() )->search( $contact, array( 'search' => 'nowcrm automation' ) );

		$this->assertSame( 1, $notes['total'] );
		$this->assertStringContainsString( 'Hello Mei', (string) $notes['items'][0]['body'] );

		$again = $this->run_action(
			ActionRegistry::ADD_NOTE,
			array(
				'kind'  => 'note',
				'title' => 'Called',
				'body'  => 'Hello {{first_name}}',
			),
			$this->contacts->get( $contact )
		);

		$this->assertIsArray( $again );
		$this->assertTrue( ! empty( $again['payload']['deduplicated'] ) );
		$this->assertSame( 1, ( new NoteRepository() )->search( $contact, array( 'search' => 'nowcrm automation' ) )['total'] );
	}

	public function test_cancel_sequence_removes_the_active_tracker(): void {
		$contact  = $this->make_contact( array( 'status' => 'subscribed' ) );
		$sequence = ( new SequenceRepository() )->create(
			array(
				'name'     => 'Cancel fixture ' . wp_generate_password( 4, false ),
				'status'   => SequenceRepository::STATUS_ACTIVE,
				'audience' => array( 'type' => 'all' ),
				'steps'    => array(
					array(
						'name'          => 'One',
						'subject'       => 'One',
						'mode'          => 'html',
						'content'       => '<p>One</p>',
						'delay_seconds' => 3600,
					),
				),
			)
		);

		$this->assertIsInt( $sequence );

		$enrolled = ( new SequenceEngine() )->enroll( (int) $sequence, array( $contact ) );
		$this->assertIsArray( $enrolled );
		$this->assertSame( 1, (int) $enrolled['enrolled'] );

		$result = $this->run_action(
			ActionRegistry::CANCEL_SEQUENCE,
			array( 'sequence_id' => $sequence ),
			$this->contacts->get( $contact )
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'completed', $result['status'] );
		$this->assertSame( 1, (int) $result['payload']['cancelled'] );
	}

	public function test_webhook_uses_the_mapped_fields_and_idempotency_header(): void {
		$contact = $this->make_contact( array( 'first_name' => 'Mei' ) );
		$captured = array();

		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( &$captured ) {
				$captured = array( 'args' => $args, 'url' => $url );

				return array(
					'headers'  => array(),
					'body'     => 'ok',
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
				);
			},
			10,
			3
		);

		$result = $this->run_action(
			ActionRegistry::OUTGOING_WEBHOOK,
			array(
				'url'     => 'https://example.test/hook',
				'method'  => 'POST',
				'format'  => 'json',
				'headers' => array( 'X-Name' => '{{first_name}}' ),
				'payload' => array( 'email' => '{{email}}', 'name' => '{{first_name}}' ),
			),
			$this->contacts->get( $contact )
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'completed', $result['status'] );
		$this->assertSame( 'https://example.test/hook', $captured['url'] );
		$this->assertSame( 'POST', $captured['args']['method'] );
		$this->assertStringContainsString( '"email":"', (string) $captured['args']['body'] );
		$this->assertStringContainsString( 'Mei', (string) $captured['args']['body'] );
		$this->assertSame( 'Mei', $captured['args']['headers']['X-Name'] );
		$this->assertArrayHasKey( 'X-NOWCRM-Idempotency-Key', $captured['args']['headers'] );
		$this->assertSame( 'https://example.test/hook', $result['payload']['url'] );
		$this->assertArrayNotHasKey( 'response', $result['payload'], 'A remote response body must not be stored in the run payload.' );
	}

	public function test_webhook_transport_error_is_not_recorded_as_success(): void {
		$contact = $this->make_contact();

		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'http_request_failed', 'timeout' ),
			10,
			1
		);

		$result = $this->run_action(
			ActionRegistry::OUTGOING_WEBHOOK,
			array(
				'url'     => 'https://example.test/hook',
				'method'  => 'POST',
				'format'  => 'json',
				'payload' => array( 'email' => '{{email}}' ),
			),
			$this->contacts->get( $contact )
		);

		$this->assertWPError( $result );
		$this->assertSame( 'nowcrm_automation_webhook_unknown', $result->get_error_code() );
		$this->assertSame( 'unknown', $result->get_error_data()['outcome'] ?? '' );
	}

	public function test_webhook_unknown_outcome_marks_interrupted_and_blocks_retry(): void {
		$contact = $this->make_contact();

		$automation = ( new AutomationRepository() )->save(
			array(
				'name'         => 'Webhook unknown ' . wp_generate_password( 4, false ),
				'status'       => AutomationRepository::STATUS_ACTIVE,
				'trigger_key'  => TriggerRegistry::CONTACT_CREATED,
				'entry_config' => array( 'run_once' => false ),
				'steps'        => array(
					array(
						'kind'       => 'action',
						'action_key' => ActionRegistry::OUTGOING_WEBHOOK,
						'config'     => array(
							'url'     => 'https://example.test/hook',
							'method'  => 'POST',
							'format'  => 'json',
							'payload' => array( 'email' => '{{email}}' ),
						),
					),
					array( 'kind' => 'end' ),
				),
			)
		);

		$this->assertIsInt( $automation );

		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'http_request_failed', 'timeout' ),
			10,
			1
		);

		$started = ( new Engine() )->start(
			( new AutomationRepository() )->get( (int) $automation ),
			$this->contacts->get( $contact ),
			TriggerRegistry::CONTACT_CREATED,
			'webhook-unknown'
		);

		$this->assertIsArray( $started );
		$this->assertTrue( ! empty( $started['started'] ) );

		( new Engine() )->run_due();

		$run = ( new RunRepository() )->find( (int) $automation, $contact );

		$this->assertIsArray( $run );
		$this->assertSame( RunRepository::STATUS_FAILED, $run['status'] );

		$steps = ( new AutomationRepository() )->steps( (int) $automation );
		$event = ( new RunRepository() )->event_for_step( (int) $run['id'], (int) $steps[0]['id'] );

		$this->assertSame( RunRepository::EVENT_INTERRUPTED, $event['status'] );
		$this->assertSame( 'unknown', $event['payload']['outcome'] ?? '' );

		$retry = ( new RunRepository() )->retry_failed( (int) $run['id'] );

		$this->assertWPError( $retry );
		$this->assertSame( 'nowcrm_run_outcome_unknown', $retry->get_error_code() );
	}

	public function test_create_coupon_is_stable_per_run_and_step(): void {
		$category = wp_insert_term( 'Coupon category ' . wp_generate_password( 4, false ), 'product_cat' );
		$this->assertNotWPError( $category );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Coupon product' );
		$product->set_regular_price( '10' );
		$product->set_status( 'publish' );
		$product->save();

		$contact = $this->make_contact();
		$raw     = array(
			'prefix'        => 'TEST',
			'discount_type' => 'percent',
			'amount'        => 10,
			'expiry_days'   => 30,
			'usage_limit'   => 1,
			'restrict_email' => true,
			'product_ids'   => array( $product->get_id() ),
			'category_ids'  => array( (int) $category['term_id'] ),
		);

		$first  = $this->run_action( ActionRegistry::CREATE_COUPON, $raw, $this->contacts->get( $contact ) );
		$second = $this->run_action( ActionRegistry::CREATE_COUPON, $raw, $this->contacts->get( $contact ) );

		$this->assertIsArray( $first );
		$this->assertIsArray( $second );
		$this->assertSame( $first['payload']['coupon_id'], $second['payload']['coupon_id'] );
		$this->assertSame( $first['payload']['coupon_code'], $second['payload']['coupon_code'] );
		$this->assertTrue( ! empty( $second['payload']['deduplicated'] ) );

		$coupon = new \WC_Coupon( (int) $first['payload']['coupon_id'] );

		$this->assertSame( 10.0, (float) $coupon->get_amount() );
		$this->assertSame( array( (string) $this->contacts->get( $contact )['email'] ), $coupon->get_email_restrictions() );
		$this->assertSame( array( $product->get_id() ), $coupon->get_product_ids() );
		$this->assertSame( array( (int) $category['term_id'] ), $coupon->get_product_categories() );
		$this->assertSame( 22, (int) $coupon->get_meta( '_nowcrm_automation_run' ) );
		$this->assertSame( 33, (int) $coupon->get_meta( '_nowcrm_automation_step' ) );
	}

	public function test_add_order_note_uses_the_run_order_and_deduplicates(): void {
		$contact = $this->make_contact( array( 'first_name' => 'Mei' ) );
		$email   = (string) $this->contacts->get( $contact )['email'];

		$order = wc_create_order();
		$order->set_billing_email( $email );
		$order->save();

		$result = $this->run_action(
			ActionRegistry::ADD_ORDER_NOTE,
			array( 'note' => 'Order for {{first_name}}' ),
			$this->contacts->get( $contact ),
			array( 'run' => array( 'source_ref' => 'order:' . $order->get_id() ) )
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'completed', $result['status'] );

		$again = $this->run_action(
			ActionRegistry::ADD_ORDER_NOTE,
			array( 'note' => 'Order for {{first_name}}' ),
			$this->contacts->get( $contact ),
			array( 'run' => array( 'source_ref' => 'order:' . $order->get_id() ) )
		);

		$this->assertIsArray( $again );
		$this->assertTrue( ! empty( $again['payload']['deduplicated'] ) );

		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );

		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'nowcrm automation', (string) $notes[0]->content );
		$this->assertStringContainsString( 'Order for Mei', (string) $notes[0]->content );
	}

	public function test_add_order_note_without_context_is_skipped(): void {
		$contact = $this->make_contact();
		$result  = $this->run_action(
			ActionRegistry::ADD_ORDER_NOTE,
			array( 'note' => 'No order' ),
			$this->contacts->get( $contact ),
			array( 'run' => array( 'source_ref' => '' ) )
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'skipped', $result['status'] );
		$this->assertSame( 'order_context_missing', $result['payload']['reason'] );
	}

	public function test_later_email_step_receives_the_frozen_order_and_coupon_context(): void {
		$contact = $this->make_contact( array( 'status' => 'subscribed', 'first_name' => 'Mei' ) );
		$email   = (string) $this->contacts->get( $contact )['email'];

		$order = wc_create_order();
		$order->set_billing_email( $email );
		$order->set_total( 50 );
		$order->save();

		$automation = ( new AutomationRepository() )->save(
			array(
				'name'          => 'Context fixture ' . wp_generate_password( 4, false ),
				'status'        => AutomationRepository::STATUS_ACTIVE,
				'trigger_key'   => TriggerRegistry::ORDER_COMPLETED,
				'entry_config'  => array( 'run_once' => false ),
				'steps'         => array(
					array(
						'kind'       => 'action',
						'action_key' => ActionRegistry::CREATE_COUPON,
						'config'     => array(
							'prefix'        => 'CTX',
							'discount_type' => 'fixed_cart',
							'amount'        => 5,
							'expiry_days'   => 7,
						),
					),
					array(
						'kind'   => 'email',
						'config' => array(
							'subject' => 'Order {{order.number}} {{coupon.code}}',
							'mode'    => 'html',
							'content' => '<p>{{first_name}} {{order.number}} {{coupon.code}}</p>',
						),
					),
					array( 'kind' => 'end' ),
				),
			)
		);

		$this->assertIsInt( $automation );

		$started = ( new Engine() )->start(
			( new AutomationRepository() )->get( (int) $automation ),
			$this->contacts->get( $contact ),
			TriggerRegistry::ORDER_COMPLETED,
			'order:' . $order->get_id()
		);

		$this->assertIsArray( $started );
		$this->assertTrue( ! empty( $started['started'] ) );

		for ( $i = 0; $i < 5; $i++ ) {
			( new Engine() )->run_due();
		}

		$jobs = ( new EmailJobRepository() )->search( array( 'kind' => 'automation', 'limit' => 10 ) );
		$this->assertNotEmpty( $jobs['items'] );

		$job = $jobs['items'][0];

		$this->assertSame( (string) $order->get_id(), (string) ( $job['payload']['order']['id'] ?? '' ) );
		$this->assertSame( (string) $order->get_order_number(), (string) ( $job['payload']['order']['number'] ?? '' ) );
		$this->assertNotEmpty( $job['payload']['coupon']['code'] ?? '' );
		$this->assertStringContainsString( 'CTX-', (string) $job['payload']['coupon']['code'] );
	}


	public function test_automation_driven_contact_update_does_not_reenter_the_update_trigger(): void {
		$contact = $this->make_contact( array( 'first_name' => 'Before' ) );

		$automation = ( new AutomationRepository() )->save(
			array(
				'name'         => 'Update loop guard ' . wp_generate_password( 4, false ),
				'status'       => AutomationRepository::STATUS_ACTIVE,
				'trigger_key'  => TriggerRegistry::CONTACT_UPDATED,
				'entry_config' => array( 'run_once' => false ),
				'steps'        => array( array( 'kind' => 'end' ) ),
			)
		);

		$this->assertIsInt( $automation );

		$this->assertTrue( $this->contacts->update( $contact, array( 'first_name' => 'After' ), 'automation:' . (int) $automation ) );
		$this->assertNull( ( new RunRepository() )->find( (int) $automation, $contact ) );
	}

}
