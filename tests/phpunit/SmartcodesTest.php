<?php
/**
 * Shared smartcode catalog and escaping.
 *
 * @package NowCRM
 */

use NowCRM\Admin\ContentEditorPage;
use NowCRM\Contacts\CustomFieldDefinitions;
use NowCRM\Contacts\CustomFieldValues;
use NowCRM\Email\EmailDispatcher;
use NowCRM\Email\EmailJobRepository;
use NowCRM\Email\EmailRenderer;
use NowCRM\Email\Queue;
use NowCRM\Email\Smartcodes;

/**
 * @covers \NowCRM\Email\Smartcodes
 * @covers \NowCRM\Email\EmailRenderer
 */
final class SmartcodesTest extends NowCrmTestCase {

	private function context(): array {
		return array(
			'first_name'     => 'Mei',
			'last_name'      => 'Chen',
			'email'          => 'mei@example.test',
			'phone'          => '0912-345-678',
			'address_line_1' => '1 Example Road',
			'city'           => 'Taipei',
			'country'        => 'TW',
			'date_of_birth'  => '1990-01-02',
			'site_name'      => 'Example Store',
			'site_url'       => 'https://example.test/',
			'unsubscribe_url' => 'https://example.test/unsubscribe?c=1&u=2',
			'manage_url'     => 'https://example.test/manage',
			'custom_fields'  => array(
				'tier' => 'Gold',
				'note' => '{{email}}',
			),
			'customer'       => array(
				'order_count'      => 2,
				'first_order_date' => '2024-01-01',
				'last_order_date'  => '2024-02-01',
				'totals'           => array( 'USD' => 123.45 ),
				'currency'         => 'USD',
			),
			'order'          => array(
				'id'             => 99,
				'number'         => '99',
				'date'           => '2024-02-01',
				'status'         => 'completed',
				'total'          => 88.5,
				'currency'       => 'USD',
				'payment_method' => 'Credit card',
				'item_count'     => 2,
				'url'            => 'https://example.test/order/99',
				'items'          => array(
					array( 'name' => 'T-shirt', 'quantity' => 1, 'total' => 50, 'url' => 'https://example.test/p/1' ),
					array( 'name' => 'Mug', 'quantity' => 1, 'total' => 38.5, 'url' => '' ),
				),
			),
			'coupon'         => array( 'code' => 'NOW-1-2', 'expires_at' => '2024-12-31' ),
		);
	}

	public function test_contact_woo_order_and_coupon_tokens(): void {
		$html = Smartcodes::replace(
			'Hi {{first_name}} {{last_name}} ({{email}}, {{phone}}). {{custom.tier}} {{order_count}} {{total_spent}} {{first_order_date}} {{last_order_date}} {{order.number}} {{order.status}} {{order.total}} {{coupon.code}} {{order.items}}',
			$this->context(),
			true
		);

		$this->assertStringContainsString( 'Mei', $html );
		$this->assertStringContainsString( 'Chen', $html );
		$this->assertStringContainsString( 'mei@example.test', $html );
		$this->assertStringContainsString( 'Gold', $html );
		$this->assertStringContainsString( '2', $html );
		$this->assertStringContainsString( '2024-01-01', $html );
		$this->assertStringContainsString( '2024-02-01', $html );
		$this->assertStringContainsString( '99', $html );
		$this->assertStringContainsString( 'completed', $html );
		$this->assertStringContainsString( 'NOW-1-2', $html );
		$this->assertStringContainsString( '<table', $html );
		$this->assertStringContainsString( 'T-shirt', $html );
		$this->assertStringContainsString( 'Mug', $html );
		$this->assertStringContainsString( Smartcodes::money( 123.45, 'USD' ), $html );
		$this->assertStringContainsString( Smartcodes::money( 88.5, 'USD' ), $html );
	}

	public function test_the_replacement_is_single_pass_and_values_are_escaped(): void {
		$context = $this->context();
		$html    = Smartcodes::replace( '{{custom.note}} {{first_name}} {{unsubscribe_url}}', $context, true );

		$this->assertStringContainsString( '{{email}}', $html, 'A contact value must not be parsed as another token.' );
		$this->assertStringContainsString( 'Mei', $html );
		$this->assertStringContainsString( '&#038;', $html, 'URLs in HTML must be URL-escaped.' );
		$this->assertStringNotContainsString( '&u=2', $html );
	}

	public function test_missing_known_tokens_do_not_leak_and_unknown_tokens_are_reported(): void {
		$this->assertNotWPError(
			CustomFieldDefinitions::save(
				array( array( 'label' => 'Tier', 'slug' => 'tier', 'type' => 'text' ) )
			)
		);

		$html = Smartcodes::replace(
			'A {{first_name}} B {{custom.tier}} C {{order.number}} D {{coupon.code}} E {{order_count}} F {{total_spent_usd}} G',
			array( 'first_name' => 'Mei' ),
			true
		);

		$this->assertSame( 'A Mei B  C  D  E  F  G', $html );
		$this->assertStringNotContainsString( '{{', $html );

		$mixed = Smartcodes::replace( 'Hi {{unknown_thing}} {{first_name}} {{custom.missing}}', array( 'first_name' => 'Mei' ), true );

		$this->assertStringContainsString( '{{unknown_thing}}', $mixed );
		$this->assertStringContainsString( '{{custom.missing}}', $mixed );
		$this->assertStringNotContainsString( '{{first_name}}', $mixed );
		$this->assertSame( array( 'unknown_thing', 'custom.missing' ), Smartcodes::unknown_tokens( 'Hi {{unknown_thing}} {{first_name}} {{custom.missing}}' ) );
	}

	public function test_missing_values_use_fallbacks_without_turning_zero_into_empty(): void {
		$this->assertNotWPError(
			CustomFieldDefinitions::save(
				array( array( 'label' => 'Tier', 'slug' => 'tier', 'type' => 'text' ) )
			)
		);

		$html = Smartcodes::replace(
			'{{first_name|there}} {{order_count|0}} {{custom.tier|n/a}} {{email}}',
			array(
				'first_name' => '',
				'customer'   => array( 'order_count' => 0 ),
			),
			true
		);

		$this->assertSame( 'there 0 n/a ', $html );
	}

	public function test_plain_text_order_items_have_no_table_markup(): void {
		$text = Smartcodes::replace( '{{order.items}}', $this->context(), false );

		$this->assertStringNotContainsString( '<table', $text );
		$this->assertStringContainsString( 'T-shirt x 1', $text );
		$this->assertStringContainsString( 'Mug x 1', $text );
	}

	public function test_needs_detects_optional_queries(): void {
		$this->assertSame(
			array( 'custom' => false, 'customer' => false, 'order' => false, 'coupon' => false ),
			Smartcodes::needs( 'Hello {{first_name}}' )
		);
		$this->assertTrue( Smartcodes::needs( '{{custom.tier}}' )['custom'] );
		$this->assertTrue( Smartcodes::needs( '{{total_spent_usd}}' )['customer'] );
		$this->assertTrue( Smartcodes::needs( '{{order.items}}' )['order'] );
		$this->assertTrue( Smartcodes::needs( '{{order.items_table}}' )['order'] );
		$this->assertTrue( Smartcodes::needs( '{{coupon.code}}' )['coupon'] );
		$this->assertTrue( Smartcodes::needs( '{{total_spent|0}}' )['customer'], 'A fallback must not hide the customer context.' );
		$this->assertTrue( Smartcodes::needs( '{{order.items|No items}}' )['order'], 'A fallback must not hide the order context.' );
		$this->assertTrue( Smartcodes::needs( '{{custom.tier|N/A}}' )['custom'] );
	}

	public function test_known_item_and_link_aliases_are_replaced_once(): void {
		$context = $this->context();
		$context['cart_url'] = 'https://example.test/cart';
		$context['recovery_url'] = 'https://example.test/recover?token=fixture';

		$html = Smartcodes::replace( '{{order.items_table}} {{cart_url}} {{recovery_url}}', $context, true );

		$this->assertStringContainsString( '<table', $html );
		$this->assertStringContainsString( 'T-shirt', $html );
		$this->assertStringContainsString( 'https://example.test/cart', $html );
		$this->assertStringContainsString( 'https://example.test/recover?token=fixture', $html );
		$this->assertStringNotContainsString( '{{', $html );
	}

	public function test_picker_groups_are_contextual(): void {
		$plain = ContentEditorPage::smartcodes( false, false );
		$full  = ContentEditorPage::smartcodes( true, true );

		$plain_tokens = array();
		$full_tokens  = array();

		foreach ( $plain as $group ) {
			foreach ( $group['items'] as $item ) {
				$plain_tokens[] = $item['token'];
			}
		}

		foreach ( $full as $group ) {
			foreach ( $group['items'] as $item ) {
				$full_tokens[] = $item['token'];
			}
		}

		$this->assertContains( '{{first_name}}', $plain_tokens );
		$this->assertNotContains( '{{order.number}}', $plain_tokens );
		$this->assertNotContains( '{{coupon.code}}', $plain_tokens );
		$this->assertContains( '{{order.number}}', $full_tokens );
		$this->assertContains( '{{coupon.code}}', $full_tokens );
	}

	public function test_renderer_uses_the_same_context_for_subject_and_html(): void {
		$renderer = new EmailRenderer();
		$result   = $renderer->render(
			array(
				'mode'      => 'html',
				'content'   => '<p>Hi {{first_name}}</p><p>{{order.items}}</p>',
				'subject'   => 'Order {{order.number}} for {{first_name}}',
				'preheader' => 'Preview {{order.number}} for {{first_name}}',
			),
			$this->context()
		);

		$this->assertSame( 'Order 99 for Mei', $result['subject'] );
		$this->assertStringContainsString( 'Hi Mei</p>', $result['html'] );
		$this->assertStringContainsString( 'T-shirt', $result['html'] );
		$this->assertStringContainsString( '<title>Order 99 for Mei</title>', $result['html'] );
		$this->assertStringContainsString( 'Preview 99 for Mei', $result['html'] );
		$this->assertStringNotContainsString( '{{order.number}}', $result['html'] );
	}

	public function test_queue_renders_custom_order_and_coupon_context(): void {
		$this->set_settings(
			array(
				'email_sending_enabled' => true,
				'email_transport'       => 'capture',
				'email_from_name'       => 'Fixture Store',
				'email_from_address'    => 'sender@example.test',
			)
		);

		$this->assertNotWPError(
			CustomFieldDefinitions::save(
				array( array( 'label' => 'Tier', 'slug' => 'tier', 'type' => 'text' ) )
			)
		);

		$contact = $this->make_contact( array( 'email' => 'smartqueue@example.test', 'first_name' => 'Mei' ) );
		$this->assertNotWPError( ( new CustomFieldValues() )->save( $contact, array( 'tier' => 'Gold' ) ) );

		$job = ( new EmailJobRepository() )->enqueue(
			array(
				'job_key'    => 'smartcode-queue-' . wp_generate_password( 8, false ),
				'kind'       => 'automation',
				'contact_id' => $contact,
				'recipient'  => 'smartqueue@example.test',
				'subject'    => 'Order {{order.number}}',
				'payload'    => array(
					'template' => array(
						'mode'    => 'html',
						'content' => '<p>{{first_name}} {{custom.tier}} {{order.number}} {{coupon.code}}</p>',
						'subject' => 'Order {{order.number}}',
					),
					'order'    => array(
						'id'             => 77,
						'number'         => '77',
						'date'           => '2024-02-01',
						'status'         => 'completed',
						'total'          => 50,
						'currency'       => 'USD',
						'payment_method' => 'Credit card',
						'item_count'     => 1,
						'url'            => 'https://example.test/order/77',
						'items'          => array( array( 'name' => 'T-shirt', 'quantity' => 1, 'total' => 50, 'url' => '' ) ),
					),
					'coupon'   => array( 'code' => 'QUEUE-1-2', 'expires_at' => '2024-12-31' ),
				),
			)
		);

		$this->assertIsInt( $job );

		( new Queue() )->run();

		$log = get_option( EmailDispatcher::CAPTURE_OPTION, array() );

		$this->assertCount( 1, $log );
		$this->assertSame( 'Order 77', $log[0]['subject'] );
		$this->assertStringContainsString( 'Mei', $log[0]['html'] );
		$this->assertStringContainsString( 'Gold', $log[0]['html'] );
		$this->assertStringContainsString( 'QUEUE-1-2', $log[0]['html'] );
	}

}
