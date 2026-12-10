<?php
/**
 * MCP ability catalog, permissions, and core tool contracts.
 *
 * @package NowCRM
 */

use NowCRM\Admin\McpPage;
use NowCRM\Campaign\Campaigns;
use NowCRM\Campaign\Recurring;
use NowCRM\MCP\AbilitiesRegistrar;
use NowCRM\MCP\Helpers\McpHelper;
use NowCRM\MCP\MCPInit;
use NowCRM\MCP\McpSettings;
use NowCRM\MCP\Tools\CampaignTools;
use NowCRM\MCP\Tools\ContactTools;
use NowCRM\Support\Capabilities;
use NowCRM\Support\Settings;
use NowCRM\Terms\TermRepository;

/**
 * @covers \NowCRM\MCP\AbilitiesRegistrar
 * @covers \NowCRM\MCP\McpSettings
 * @covers \NowCRM\MCP\Helpers\McpHelper
 * @covers \NowCRM\MCP\Tools\ContactTools
 * @covers \NowCRM\MCP\Tools\CampaignTools
 * @covers \NowCRM\Admin\McpPage
 */
final class McpTest extends NowCrmTestCase {

	private int $admin_id = 0;

	public function set_up(): void {
		parent::set_up();

		Capabilities::grant();
		$this->admin_id = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );

		McpSettings::set_enabled( true );
		McpSettings::set_mode( McpSettings::MODE_WRITE );
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );
		rest_application_password_collect_status( null );

		parent::tear_down();
	}

	public function test_tool_catalog_keeps_read_and_write_contracts_separate(): void {
		$definitions = AbilitiesRegistrar::definitions();

		$this->assertCount( 26, $definitions );
		$this->assertArrayHasKey( 'nowmailer/get-context', $definitions );
		$this->assertArrayNotHasKey( 'nowcrm/get-context', $definitions );
		$this->assertTrue( $definitions['nowmailer/get-context']['readonly'] );
		$this->assertFalse( $definitions['nowmailer/upsert-contact']['readonly'] );
		$this->assertTrue( $definitions['nowmailer/delete-contact']['annotations']['destructive'] );
		$this->assertTrue( $definitions['nowmailer/change-campaign-status']['annotations']['openWorldHint'] );
	}

	public function test_read_mode_excludes_every_write_tool(): void {
		McpSettings::set_mode( McpSettings::MODE_READ );
		$names = AbilitiesRegistrar::registered_names();

		$this->assertContains( 'nowmailer/get-context', $names );
		$this->assertContains( 'nowmailer/list-contacts', $names );
		$this->assertNotContains( 'nowmailer/upsert-contact', $names );
		$this->assertNotContains( 'nowmailer/change-campaign-status', $names );
		$this->assertSame( 13, count( $names ) );
	}

	public function test_write_mode_requires_master_switch(): void {
		McpSettings::set_enabled( false );
		$names = AbilitiesRegistrar::registered_names();

		$this->assertNotContains( 'nowmailer/upsert-contact', $names );
		$this->assertFalse( McpSettings::writes_allowed() );
	}

	public function test_contact_upsert_defaults_to_pending_and_cleans_up(): void {
		$email = 'mcp-' . wp_generate_password( 8, false ) . '@example.test';
		$result = ContactTools::upsertContact(
			array(
				'email'      => $email,
				'first_name' => 'MCP',
				'confirm'    => true,
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['created'] );
		$this->assertSame( 'pending', $result['contact']['status'] );

		$found = ContactTools::getContact( array( 'email' => $email ) );
		$this->assertIsArray( $found );
		$this->assertSame( strtolower( $email ), $found['contact']['email'] );

		$deleted = ContactTools::deleteContact(
			array(
				'email'   => $email,
				'confirm' => true,
			)
		);
		$this->assertIsArray( $deleted );
		$this->assertTrue( $deleted['deleted'] );
	}

	public function test_contact_upsert_refuses_subscribed_status(): void {
		$error = ContactTools::upsertContact(
			array(
				'email'  => 'mcp-subscribe-' . wp_generate_password( 8, false ) . '@example.test',
				'status' => 'subscribed',
			)
		);

		$this->assertWPError( $error );
		$this->assertSame( 'invalid_param', $error->get_error_code() );
		$this->assertSame( array( 'pending', 'unsubscribed' ), $error->get_error_data()['details']['allowed'] );
	}

	public function test_campaign_update_requires_revision_and_preview_token_is_required_to_send(): void {
		$id = $this->make_campaign();
		$revision = Campaigns::revision( Campaigns::draft( Campaigns::get( $id ) ) );

		$missing = CampaignTools::upsertCampaign(
			array(
				'id'       => $id,
				'subject'  => 'Changed without revision',
			)
		);
		$this->assertWPError( $missing );
		$this->assertSame( 'revision_mismatch', $missing->get_error_code() );

		$preview = CampaignTools::previewCampaign( array( 'id' => $id, 'revision' => $revision ) );
		$this->assertIsArray( $preview );
		$this->assertNotSame( '', $preview['review_token'] );
		$this->assertArrayHasKey( 'count', $preview );

		$no_token = CampaignTools::changeStatus(
			array(
				'id'      => $id,
				'action'  => 'send',
				'confirm' => true,
			)
		);
		$this->assertWPError( $no_token );
		$this->assertSame( 'review_required', $no_token->get_error_code() );

		Settings::update( array( 'email_sending_enabled' => false ) );
		$disabled = CampaignTools::changeStatus(
			array(
				'id'           => $id,
				'action'       => 'send',
				'confirm'      => true,
				'review_token' => $preview['review_token'],
			)
		);
		$this->assertWPError( $disabled );
		$this->assertSame( 'nowcrm_sending_disabled', $disabled->get_error_code() );
	}

	public function test_apply_terms_dry_run_does_not_write_membership(): void {
		$contact = $this->make_contact();
		$list    = $this->terms->create( TermRepository::TYPE_LIST, 'MCP list ' . wp_generate_password( 6, false ) );
		$this->assertIsInt( $list );

		$result = \NowCRM\MCP\Tools\TermTools::applyToContacts(
			array(
				'contact_ids' => array( $contact ),
				'add_lists'  => array( $list ),
				'dry_run'    => true,
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['dry_run'] );
		$this->assertSame( array(), $this->terms->for_contact( $contact ) );
	}

	public function test_mcp_settings_hooks_register_statically(): void {
		McpPage::register();

		$this->assertSame( 10, has_action( 'admin_post_nowcrm_mcp_save', array( McpPage::class, 'save' ) ) );
	}

	public function test_settings_page_explains_adapter_requirement_and_never_displays_a_password(): void {
		McpSettings::set_mode( McpSettings::MODE_READ );
		$_GET = array( 'page' => McpPage::SLUG );

		ob_start();
		McpPage::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'AI 工具連線（MCP）', $html );
		$this->assertStringContainsString( 'nowmailer/mcp', $html );
		$this->assertStringContainsString( '沿用原本的連線', $html );
		$this->assertStringNotContainsString( 'nowcrm/mcp', $html );
		$this->assertStringContainsString( 'MCP Adapter', $html );
		$this->assertStringContainsString( '需要安裝', $html );
		$this->assertStringNotContainsString( 'application-password=', $html );
		$this->assertStringContainsString( 'name="mcp_enabled"', $html );
		$this->assertStringContainsString( 'name="mcp_mode"', $html );
	}

	public function test_schedule_preserves_utc_in_a_non_utc_site(): void {
		update_option( 'timezone_string', 'Asia/Taipei' );
		$this->make_contact( array( 'status' => 'subscribed' ) );
		$this->set_settings( array( 'email_sending_enabled' => true, 'email_transport' => 'capture' ) );

		$when = gmdate( 'Y-m-d\TH:i:s\Z', time() + HOUR_IN_SECONDS );
		$id = $this->make_campaign();
		$preview = CampaignTools::previewCampaign( array( 'id' => $id ) );
		$this->assertIsArray( $preview );

		$result = CampaignTools::changeStatus(
			array(
				'id'           => $id,
				'action'       => 'schedule',
				'schedule_at'  => $when,
				'confirm'      => true,
				'review_token' => $preview['review_token'],
			)
		);
		$this->assertNotWPError( $result );
		$this->assertSame( Campaigns::STATUS_SCHEDULED, $result['state'] );
		$this->assertSame( ( new DateTimeImmutable( $when ) )->format( 'Y-m-d H:i:s' ), get_post_meta( $id, Campaigns::META_SCHEDULE, true ) );
		$this->assertSame( 1, $this->table_count( 'email_jobs', 'campaign_id = ' . $id ) );
	}

	public function test_schedule_date_accepts_site_time_and_rejects_invalid_values(): void {
		update_option( 'timezone_string', 'Asia/Taipei' );
		$local = McpHelper::schedule_datetime( '2027-01-03 09:00', 'schedule_at' );
		$utc   = McpHelper::schedule_datetime( '2027-01-03T01:00Z', 'schedule_at' );
		$this->assertInstanceOf( DateTimeImmutable::class, $local );
		$this->assertInstanceOf( DateTimeImmutable::class, $utc );
		$this->assertSame( $local->getTimestamp(), $utc->getTimestamp() );

		$error = McpHelper::schedule_datetime( 'next tuesday', 'schedule_end' );
		$this->assertWPError( $error );
		$this->assertSame( 'schedule_end', $error->get_error_data()['details']['field'] );
	}

	public function test_mcp_cannot_send_a_recurring_parent(): void {
		$this->set_settings( array( 'email_sending_enabled' => true, 'email_transport' => 'capture' ) );
		$this->make_contact( array( 'status' => 'subscribed' ) );
		$id = $this->make_campaign();
		update_post_meta( $id, Recurring::META_STATUS, Recurring::STATUS_PAUSED );
		$preview = CampaignTools::previewCampaign( array( 'id' => $id ) );
		$this->assertIsArray( $preview );
		$this->assertSame( 1, $preview['count'] );

		$result = CampaignTools::changeStatus(
			array(
				'id'           => $id,
				'action'       => 'send',
				'confirm'      => true,
				'review_token' => $preview['review_token'],
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'nowcrm_recurring_parent', $result->get_error_code() );
		$this->assertSame( Campaigns::STATUS_DRAFT, Campaigns::state( $id ) );
		$this->assertSame( 0, $this->table_count( 'email_jobs', 'campaign_id = ' . $id ) );
	}

	public function test_campaign_list_only_counts_accessible_normal_drafts(): void {
		$other = $this->make_campaign();
		$user_id = (int) self::factory()->user->create( array( 'role' => 'author' ) );
		( new WP_User( $user_id ) )->add_cap( Capabilities::MANAGE_CONTACTS );
		wp_set_current_user( $user_id );

		$draft  = $this->make_campaign();
		$legacy = $this->make_campaign();
		delete_post_meta( $legacy, Campaigns::META_STATUS );
		$parent = $this->make_campaign();
		update_post_meta( $parent, Recurring::META_STATUS, Recurring::STATUS_PAUSED );
		$child = $this->make_campaign();
		update_post_meta( $child, Recurring::META_PARENT, (string) $parent );
		$this->make_campaign( array( 'status' => Campaigns::STATUS_SCHEDULED ) );

		$first = CampaignTools::listCampaigns( array( 'status' => 'draft', 'per_page' => 1 ) );
		$second = CampaignTools::listCampaigns( array( 'status' => 'draft', 'per_page' => 1, 'page' => 2 ) );
		$this->assertSame( 2, $first['total'] );
		$this->assertSame( 2, $first['pages'] );
		$ids = array_merge( wp_list_pluck( $first['items'], 'id' ), wp_list_pluck( $second['items'], 'id' ) );
		$this->assertEqualsCanonicalizing( array( $draft, $legacy ), $ids );
		$this->assertNotContains( $other, $ids );
	}

	public function test_campaign_upsert_preserves_omitted_exclusions_and_tracking(): void {
		$list = $this->terms->create( TermRepository::TYPE_LIST, 'Excluded' );
		$this->assertIsInt( $list );
		$id = $this->make_campaign(
			array( 'audience' => array( 'scope' => 'all', 'exclude' => array( array( 'list' => $list ) ) ) )
		);
		update_post_meta( $id, Campaigns::META_TRACKING, '{"open":true,"click":true}' );
		$before = Campaigns::draft( Campaigns::get( $id ) );
		$result = CampaignTools::upsertCampaign(
			array(
				'id'       => $id,
				'revision' => Campaigns::revision( $before ),
				'audience' => array( 'include' => array() ),
				'tracking' => array( 'click' => false ),
			)
		);
		$this->assertNotWPError( $result );
		$this->assertSame( $before['audience']['exclude'], $result['draft']['audience']['exclude'] );
		$this->assertSame( array( 'open' => true, 'click' => false ), $result['draft']['tracking'] );
	}

	public function test_rejected_campaign_create_leaves_no_draft(): void {
		$before = CampaignTools::listCampaigns( array() );
		$input = array( 'title' => 'Atomic campaign', 'ab' => array( 'enabled' => true ) );
		$error = CampaignTools::upsertCampaign( $input );
		$this->assertWPError( $error );
		$this->assertSame( 'nowcrm_invalid_ab', $error->get_error_code() );
		$this->assertSame( $before['total'], CampaignTools::listCampaigns( array() )['total'] );

		$input['ab']['subject_b'] = 'Variant B';
		$created = CampaignTools::upsertCampaign( $input );
		$this->assertNotWPError( $created );
		$this->assertTrue( $created['created'] );
		$this->assertSame( 'Variant B', $created['draft']['ab']['subject_b'] );
		$this->assertSame( $before['total'] + 1, CampaignTools::listCampaigns( array() )['total'] );
	}

	public function test_contact_upserts_require_confirmation_before_changing_membership(): void {
		$email = 'mcp-membership@example.test';
		$id = $this->make_contact( array( 'email' => $email, 'status' => 'subscribed' ) );
		$list = $this->terms->create( TermRepository::TYPE_LIST, 'MCP confirmed' );
		$this->assertIsInt( $list );
		$input = array( 'email' => $email, 'lists' => array( (string) $list ) );

		$single = ContactTools::upsertContact( $input );
		$this->assertWPError( $single );
		$this->assertSame( 'confirm_required', $single->get_error_code() );
		$bulk = array( 'contacts' => array( $input ) );
		$error = ContactTools::bulkUpsertContacts( $bulk );
		$this->assertWPError( $error );
		$this->assertSame( 'confirm_required', $error->get_error_code() );

		$preview = ContactTools::bulkUpsertContacts( $bulk + array( 'dry_run' => true ) );
		$this->assertSame( array( $list ), $preview['items'][0]['would_add']['lists'] );
		$this->assertSame( array(), $this->terms->for_contact( $id ) );

		$saved = ContactTools::bulkUpsertContacts( $bulk + array( 'confirm' => true ) );
		$this->assertSame( 1, $saved['ok'] );
		$this->assertSame( array( $list ), array_map( 'intval', wp_list_pluck( $this->terms->for_contact( $id ), 'id' ) ) );
	}

	public function test_transport_rejects_cookie_only_and_revoked_application_password(): void {
		$this->assertFalse( MCPInit::can_connect() );
		$created = WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'MCP fixture' ) );
		$this->assertNotWPError( $created );
		rest_application_password_collect_status( wp_get_current_user(), $created[1] );
		$this->assertTrue( MCPInit::can_connect() );

		WP_Application_Passwords::delete_application_password( $this->admin_id, $created[1]['uuid'] );
		$this->assertFalse( MCPInit::can_connect() );
	}

	public function test_permission_callbacks_require_a_now_capability_and_write_mode(): void {
		$this->assertTrue( McpHelper::permission_read() );

		McpSettings::set_mode( McpSettings::MODE_READ );
		$this->assertFalse( McpHelper::permission_write() );

		McpSettings::set_mode( McpSettings::MODE_WRITE );
		$this->assertTrue( McpHelper::permission_write() );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( McpHelper::permission_read() );
		$this->assertFalse( McpHelper::permission_write() );
	}

	public function test_client_snippets_use_the_nowmailer_server_name(): void {
		$snippet = McpSettings::client_snippet( 'claude-code' );

		$this->assertStringContainsString( 'nowmailer ', $snippet['snippet'] );
		$this->assertStringContainsString( McpSettings::endpoint(), $snippet['snippet'] );
		$this->assertStringNotContainsString( 'nowcrm ', $snippet['snippet'] );
	}

	public function test_server_instructions_use_the_nowmailer_tool_name(): void {
		$instructions = MCPInit::serverInstructions();

		$this->assertStringContainsString( 'nowmailer-get-context', $instructions );
		$this->assertStringNotContainsString( 'nowcrm-get-context', $instructions );
	}

	public function test_enabled_abilities_are_discoverable_and_keep_execution_permissions(): void {
		wp_set_current_user( $this->admin_id );
		McpSettings::set_mode( McpSettings::MODE_WRITE );

		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			$this->markTestSkipped( 'Abilities API is unavailable.' );
		}

		$init = new \NowCRM\MCP\MCPInit();
		$init->init();
		do_action( 'wp_abilities_api_categories_init' );
		do_action( 'wp_abilities_api_init' );

		$ability = wp_get_ability( 'nowmailer/get-context' );
		$this->assertNotNull( $ability );
		$registered = array_map(
			static fn( $item ) => $item->get_name(),
			wp_get_abilities()
		);
		$this->assertNotContains( 'nowcrm/get-context', $registered );
		$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
		$this->assertTrue( $ability->get_meta_item( 'mcp' )['public'] );
		$this->assertTrue( $ability->check_permissions( array() ) );

		$write = wp_get_ability( 'nowmailer/upsert-contact' );
		$params = array( 'email' => 'mcp-approval@example.test' );
		$this->assertTrue( $write->get_meta_item( 'mcp' )['public'] );
		$result = $write->execute( $params );
		$this->assertWPError( $result );
		$this->assertSame( 'confirm_required', $result->get_error_code() );
		$this->assertSame(
			array(
				'error' => array(
					'code'      => 'confirm_required',
					'message'   => 'Set confirm=true to save contact changes that can start automations.',
					'retryable' => false,
					'details'   => array( 'field' => 'confirm' ),
				),
			),
			json_decode( $result->get_error_message(), true )
		);

		McpSettings::set_mode( McpSettings::MODE_READ );
		$this->assertFalse( $write->check_permissions( $params ) );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $ability->check_permissions( array() ) );
	}



	public function test_list_contacts_accepts_the_shared_advanced_filter_plan(): void {
		$subscribed = $this->make_contact( array( 'status' => 'subscribed' ) );
		$pending    = $this->make_contact( array( 'status' => 'pending' ) );

		$result = ContactTools::listContacts(
			array(
				'filters' => array(
					'version' => 1,
					'groups'  => array(
						array(
							array(
								'provider' => 'segment',
								'field'    => 'status',
								'operator' => 'in',
								'value'    => array( 'subscribed' ),
							),
						),
					),
				),
			)
		);

		$this->assertIsArray( $result );
		$ids = array_map( static fn( array $row ): int => (int) $row['id'], (array) $result['items'] );

		$this->assertContains( $subscribed, $ids );
		$this->assertNotContains( $pending, $ids );
	}

}
