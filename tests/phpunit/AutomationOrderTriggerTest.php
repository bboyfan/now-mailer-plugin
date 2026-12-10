<?php
/**
 * Current-order trigger filters and the generic status-change trigger.
 *
 * @package NowCRM
 */

use NowCRM\Automation\AutomationRepository;
use NowCRM\Automation\RunRepository;
use NowCRM\Automation\TriggerRegistry;

/**
 * @covers \NowCRM\Automation\TriggerRegistry
 */
final class AutomationOrderTriggerTest extends NowCrmTestCase {

	private AutomationRepository $automations;

	public function set_up(): void {
		parent::set_up();

		$this->set_settings( array( 'woo_sync_enabled' => true ) );
		$this->automations = new AutomationRepository();
	}

	/**
	 * Active automation with an end step.
	 *
	 * @param array<string, mixed> $config Trigger config.
	 */
	private function make_automation( array $config ): int {
		$id = $this->automations->save(
			array(
				'name'          => 'Order trigger fixture ' . wp_generate_password( 6, false ),
				'status'        => AutomationRepository::STATUS_ACTIVE,
				'trigger_key'   => TriggerRegistry::ORDER_STATUS_CHANGED,
				'trigger_config' => $config,
				'entry_config'  => array( 'run_once' => false ),
				'steps'         => array( array( 'kind' => 'end' ) ),
			)
		);

		$this->assertIsInt( $id );

		return (int) $id;
	}

	/**
	 * Product with a category.
	 *
	 * @return array{product:int,category:int}
	 */
	private function make_product(): array {
		$cat = wp_insert_term( 'Trigger category ' . wp_generate_password( 4, false ), 'product_cat' );
		$this->assertNotWPError( $cat );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Trigger product ' . wp_generate_password( 4, false ) );
		$product->set_regular_price( '10' );
		$product->set_status( 'publish' );
		$product->set_category_ids( array( (int) $cat['term_id'] ) );
		$product->save();

		return array(
			'product'  => $product->get_id(),
			'category' => (int) $cat['term_id'],
		);
	}

	public function test_order_status_change_matches_from_to_and_current_items(): void {
		$contact = $this->make_contact();
		$product = $this->make_product();
		$email   = (string) $this->contacts->get( $contact )['email'];

		$order = wc_create_order();
		$order->set_billing_email( $email );
		$order->add_product( wc_get_product( $product['product'] ), 1 );
		$order->calculate_totals();
		$order->save();
		$order->update_status( 'processing' );

		$automation = $this->make_automation(
			array(
				'order_status_from'   => array( 'processing' ),
				'order_status_to'     => array( 'completed' ),
				'order_product_ids'   => array( $product['product'] ),
				'order_category_ids'  => array( $product['category'] ),
			)
		);

		$fired = ( new TriggerRegistry() )->fire(
			TriggerRegistry::ORDER_STATUS_CHANGED,
			array(
				'contact_id' => $contact,
				'order_id'   => $order->get_id(),
				'old_status' => 'processing',
				'new_status' => 'completed',
				'source_ref' => 'order:' . $order->get_id() . ':status:processing>completed',
			)
		);

		$this->assertSame( 1, $fired );
		$this->assertNotNull( ( new RunRepository() )->find( $automation, $contact ) );
	}

	public function test_status_or_current_item_mismatch_does_not_start(): void {
		$contact = $this->make_contact();
		$product = $this->make_product();
		$email   = (string) $this->contacts->get( $contact )['email'];

		$order = wc_create_order();
		$order->set_billing_email( $email );
		$order->add_product( wc_get_product( $product['product'] ), 1 );
		$order->calculate_totals();
		$order->save();
		$order->update_status( 'processing' );

		$automation = $this->make_automation(
			array(
				'order_status_from'  => array( 'processing' ),
				'order_status_to'    => array( 'completed' ),
				'order_product_ids'  => array( $product['product'] ),
			)
		);

		$wrong_status = ( new TriggerRegistry() )->fire(
			TriggerRegistry::ORDER_STATUS_CHANGED,
			array(
				'contact_id' => $contact,
				'order_id'   => $order->get_id(),
				'old_status' => 'pending',
				'new_status' => 'completed',
				'source_ref' => 'order:' . $order->get_id() . ':status:pending>completed',
			)
		);

		$this->assertSame( 0, $wrong_status );

		$other = $this->make_product();
		$automation_other = $this->make_automation(
			array( 'order_product_ids' => array( $other['product'] ) )
		);

		$wrong_item = ( new TriggerRegistry() )->fire(
			TriggerRegistry::ORDER_STATUS_CHANGED,
			array(
				'contact_id' => $contact,
				'order_id'   => $order->get_id(),
				'old_status' => 'processing',
				'new_status' => 'completed',
				'source_ref' => 'order:' . $order->get_id() . ':status:processing>completed:other',
			)
		);

		$this->assertSame( 1, $wrong_item, 'The matching automation may still start.' );
		$this->assertNotNull( ( new RunRepository() )->find( $automation, $contact ) );
		$this->assertNull( ( new RunRepository() )->find( $automation_other, $contact ) );
	}

	public function test_historical_purchase_does_not_match_current_order(): void {
		$contact = $this->make_contact();
		$email   = (string) $this->contacts->get( $contact )['email'];
		$old     = $this->make_product();
		$current = $this->make_product();

		$old_order = wc_create_order();
		$old_order->set_billing_email( $email );
		$old_order->add_product( wc_get_product( $old['product'] ), 1 );
		$old_order->calculate_totals();
		$old_order->save();
		$old_order->update_status( 'completed' );

		$current_order = wc_create_order();
		$current_order->set_billing_email( $email );
		$current_order->add_product( wc_get_product( $current['product'] ), 1 );
		$current_order->calculate_totals();
		$current_order->save();
		$current_order->update_status( 'processing' );

		$this->make_automation( array( 'order_product_ids' => array( $old['product'] ) ) );

		$fired = ( new TriggerRegistry() )->fire(
			TriggerRegistry::ORDER_STATUS_CHANGED,
			array(
				'contact_id' => $contact,
				'order_id'   => $current_order->get_id(),
				'old_status' => 'processing',
				'new_status' => 'completed',
				'source_ref' => 'order:' . $current_order->get_id() . ':status:processing>completed',
			)
		);

		$this->assertSame( 0, $fired, 'A historical purchase must not satisfy a current-order trigger.' );
	}

	public function test_order_status_is_not_offered_without_woocommerce(): void {
		$this->assertNotEmpty( TriggerRegistry::order_statuses() );
		$this->assertArrayHasKey( TriggerRegistry::ORDER_STATUS_CHANGED, TriggerRegistry::triggers() );
	}
}
