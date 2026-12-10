<?php
/**
 * Single source of truth for NOW Mailer MCP abilities.
 *
 * Tool names are agent-facing English. UI labels remain translated in the
 * admin. Every tool declares a JSON Schema, a permission callback, and MCP
 * annotations so the server instructions and safety grouping cannot drift.
 *
 * @package NowCRM
 */

namespace NowCRM\MCP;

use NowCRM\MCP\Helpers\McpHelper;
use NowCRM\MCP\Tools\AutomationTools;
use NowCRM\MCP\Tools\CampaignTools;
use NowCRM\MCP\Tools\ContactTools;
use NowCRM\MCP\Tools\ContextTools;
use NowCRM\MCP\Tools\SequenceTools;
use NowCRM\MCP\Tools\TermTools;

defined( 'ABSPATH' ) || exit;

final class AbilitiesRegistrar {

	private static bool $registered = false;

	/**
	 * All tool definitions, including write tools.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$readonly = array(
			'readonly'     => true,
			'destructive'  => false,
			'idempotent'   => true,
			'openWorldHint' => false,
		);

		return array(
			'nowmailer/get-context' => array(
				'label'             => 'Get NOW Mailer Context',
				'description'       => 'START HERE: call this first. Returns the current user, capabilities, site timezone, CRM counts, statuses, lists/tags/segments, sender, custom fields, Smartcodes, and safety guidance. Request sections with include.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'include'                 => array(
							'type'        => 'array',
							'items'       => array(
								'type' => 'string',
								'enum' => array( 'overview', 'stats', 'segments', 'enums', 'sender', 'custom_fields', 'smart_codes', 'safety', 'capabilities', 'advanced_filters', 'all' ),
							),
							'description' => 'Omitted = default overview; [] = identity/site only; ["all"] = every section.',
						),
						'include_segment_counts'  => array( 'type' => 'boolean', 'default' => false ),
					),
				),
				'execute_callback'  => array( ContextTools::class, 'getContext' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/list-contacts' => array(
				'label'             => 'List Contacts',
				'description'       => 'List or filter contacts. `status` is one of the NOW contact statuses; `list_id` and `tag_id` are exact IDs. Advanced filter plans are not part of the V1 write surface; use the admin for complex filters.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'search'               => array( 'type' => 'string', 'description' => 'Name, email, phone, or #id fragment.' ),
						'status'               => array( 'type' => 'string', 'enum' => array( 'subscribed', 'pending', 'unsubscribed', 'transactional', 'bounced', 'complained', 'spammed' ) ),
						'list_id'              => array( 'type' => 'integer', 'minimum' => 0 ),
						'tag_id'               => array( 'type' => 'integer', 'minimum' => 0 ),
						'page'                 => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
						'per_page'             => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
						'orderby'              => array( 'type' => 'string', 'enum' => array( 'id', 'email', 'first_name', 'last_name', 'status', 'created_at', 'updated_at' ), 'default' => 'id' ),
						'order'                => array( 'type' => 'string', 'enum' => array( 'ASC', 'DESC' ), 'default' => 'DESC' ),
						'include_custom_fields' => array( 'type' => 'boolean', 'default' => false ),
						'filters'              => array(
							'type'        => 'object',
							'description' => 'Advanced filter plan with the same fields and operators as the advanced_filters context section.',
						),
					),
				),
				'execute_callback'  => array( ContactTools::class, 'listContacts' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/get-contact' => array(
				'label'             => 'Get Contact',
				'description'       => 'Read one contact by ID or email, with optional lists/tags, custom fields, and recent notes.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'      => array( 'type' => 'integer', 'minimum' => 1 ),
						'email'   => array( 'type' => 'string', 'format' => 'email' ),
						'include' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string', 'enum' => array( 'terms', 'custom_fields', 'notes' ) ),
						),
					),
				),
				'execute_callback'  => array( ContactTools::class, 'getContact' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/upsert-contact' => array(
				'label'             => 'Upsert Contact',
				'description'       => 'Create or update one contact by email. New contacts default to pending; MCP cannot set subscribed because consent must come from the existing opt-in flow. Changes can start automations. Use dry_run to preview. Saving requires confirm=true.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'email'         => array( 'type' => 'string', 'format' => 'email' ),
						'first_name'    => array( 'type' => 'string' ),
						'last_name'     => array( 'type' => 'string' ),
						'phone'         => array( 'type' => 'string' ),
						'status'        => array( 'type' => 'string', 'enum' => array( 'pending', 'unsubscribed' ) ),
						'lists'         => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'description' => 'Numeric ID as text, slug, or name.' ) ),
						'tags'          => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'description' => 'Numeric ID as text, slug, or name.' ) ),
						'custom_fields' => array( 'type' => 'object', 'description' => 'Custom field slug => value.' ),
						'dry_run'       => array( 'type' => 'boolean', 'default' => false ),
						'confirm'       => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'email' ),
				),
				'execute_callback'  => array( ContactTools::class, 'upsertContact' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => false, 'idempotent' => true, 'openWorldHint' => true ),
				'readonly'          => false,
			),

			'nowmailer/bulk-upsert-contacts' => array(
				'label'             => 'Bulk Upsert Contacts',
				'description'       => 'Create or update up to 100 contacts. Returns one result per row. Changes can start automations. Use dry_run to preview. Saving requires confirm=true.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'contacts' => array(
							'type'     => 'array',
							'minItems' => 1,
							'maxItems' => 100,
							'items'    => array(
								'type'       => 'object',
								'properties' => array(
									'email'         => array( 'type' => 'string', 'format' => 'email' ),
									'first_name'    => array( 'type' => 'string' ),
									'last_name'     => array( 'type' => 'string' ),
									'phone'         => array( 'type' => 'string' ),
									'status'        => array( 'type' => 'string', 'enum' => array( 'pending', 'unsubscribed' ) ),
									'lists'         => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'description' => 'Numeric ID as text, slug, or name.' ) ),
									'tags'          => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'description' => 'Numeric ID as text, slug, or name.' ) ),
									'custom_fields' => array( 'type' => 'object' ),
								),
								'required'   => array( 'email' ),
							),
						),
						'dry_run'  => array( 'type' => 'boolean', 'default' => false ),
						'confirm'  => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'contacts' ),
				),
				'execute_callback'  => array( ContactTools::class, 'bulkUpsertContacts' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => false, 'idempotent' => true, 'openWorldHint' => true ),
				'readonly'          => false,
			),

			'nowmailer/delete-contact' => array(
				'label'             => 'Delete Contact',
				'description'       => 'Permanently delete a contact. Refused when WooCommerce orders are still linked. Requires confirm=true and supports dry_run.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'      => array( 'type' => 'integer', 'minimum' => 1 ),
						'email'   => array( 'type' => 'string', 'format' => 'email' ),
						'dry_run' => array( 'type' => 'boolean', 'default' => false ),
						'confirm' => array( 'type' => 'boolean', 'default' => false ),
					),
				),
				'execute_callback'  => array( ContactTools::class, 'deleteContact' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => true, 'idempotent' => true, 'openWorldHint' => false ),
				'readonly'          => false,
			),

			'nowmailer/add-contact-note' => array(
				'label'             => 'Add Contact Note',
				'description'       => 'Add a timeline note to one contact. Does not send email.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'contact_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'kind'       => array( 'type' => 'string', 'default' => 'note' ),
						'title'      => array( 'type' => 'string' ),
						'body'       => array( 'type' => 'string' ),
					),
					'required'   => array( 'contact_id', 'title', 'body' ),
				),
				'execute_callback'  => array( ContactTools::class, 'addNote' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false, 'openWorldHint' => false ),
				'readonly'          => false,
			),

			'nowmailer/delete-contact-note' => array(
				'label'             => 'Delete Contact Note',
				'description'       => 'Delete one note from one contact. Requires confirm=true.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'contact_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'note_id'    => array( 'type' => 'integer', 'minimum' => 1 ),
						'confirm'    => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'contact_id', 'note_id' ),
				),
				'execute_callback'  => array( ContactTools::class, 'deleteNote' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => true, 'idempotent' => true, 'openWorldHint' => false ),
				'readonly'          => false,
			),

			'nowmailer/list-tags' => array(
				'label'             => 'List Tags',
				'description'       => 'List tags with contact counts, searchable and paginated.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'search'   => array( 'type' => 'string' ),
						'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
						'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
					),
				),
				'execute_callback'  => array( TermTools::class, 'listTags' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/list-lists' => array(
				'label'             => 'List Lists',
				'description'       => 'List contact lists with contact counts, searchable and paginated.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'search'   => array( 'type' => 'string' ),
						'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
						'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
					),
				),
				'execute_callback'  => array( TermTools::class, 'listLists' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/manage-tag' => array(
				'label'             => 'Manage Tag',
				'description'       => 'Create, rename, or delete one tag. Deletion requires confirm=true and is irreversible.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'action'      => array( 'type' => 'string', 'enum' => array( 'create', 'update', 'delete' ) ),
						'id'          => array( 'type' => 'integer', 'minimum' => 1 ),
						'name'        => array( 'type' => 'string' ),
						'slug'        => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
						'confirm'     => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'action' ),
				),
				'execute_callback'  => array( TermTools::class, 'manageTag' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => true, 'idempotent' => false, 'openWorldHint' => false ),
				'readonly'          => false,
			),

			'nowmailer/manage-list' => array(
				'label'             => 'Manage List',
				'description'       => 'Create, rename, or delete one contact list. Deletion requires confirm=true and is irreversible.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'action'      => array( 'type' => 'string', 'enum' => array( 'create', 'update', 'delete' ) ),
						'id'          => array( 'type' => 'integer', 'minimum' => 1 ),
						'name'        => array( 'type' => 'string' ),
						'slug'        => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
						'confirm'     => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'action' ),
				),
				'execute_callback'  => array( TermTools::class, 'manageList' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => true, 'idempotent' => false, 'openWorldHint' => false ),
				'readonly'          => false,
			),

			'nowmailer/apply-tags-lists-to-contacts' => array(
				'label'             => 'Apply Tags and Lists',
				'description'       => 'Add or remove lists/tags for up to 100 contacts. Dry-run first. These changes can start automations that email contacts.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'contact_ids' => array( 'type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => array( 'type' => 'integer', 'minimum' => 1 ) ),
						'add_lists'    => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'description' => 'Numeric ID as text, slug, or name.' ) ),
						'remove_lists' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'description' => 'Numeric ID as text, slug, or name.' ) ),
						'add_tags'     => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'description' => 'Numeric ID as text, slug, or name.' ) ),
						'remove_tags'  => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'description' => 'Numeric ID as text, slug, or name.' ) ),
						'dry_run'      => array( 'type' => 'boolean', 'default' => false ),
						'confirm'      => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'contact_ids' ),
				),
				'execute_callback'  => array( TermTools::class, 'applyToContacts' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => true, 'idempotent' => true, 'openWorldHint' => true ),
				'readonly'          => false,
			),

			'nowmailer/list-campaigns' => array(
				'label'             => 'List Campaigns',
				'description'       => 'List campaigns with status, schedule, and sent date. Paginated.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => array( 'type' => 'string', 'enum' => array( 'all', 'draft', 'scheduled', 'sending', 'paused', 'sent', 'cancelled' ), 'default' => 'all' ),
						'search'   => array( 'type' => 'string' ),
						'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
						'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
					),
				),
				'execute_callback'  => array( CampaignTools::class, 'listCampaigns' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/get-campaign' => array(
				'label'             => 'Get Campaign',
				'description'       => 'Read one campaign draft with its revision, audience, content settings, and status. Use the revision for updates and preview.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array( 'id' => array( 'type' => 'integer', 'minimum' => 1 ) ),
					'required'   => array( 'id' ),
				),
				'execute_callback'  => array( CampaignTools::class, 'getCampaign' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/upsert-campaign' => array(
				'label'             => 'Upsert Campaign Draft',
				'description'       => 'Create or update a campaign draft. Never sends. Updating requires the current revision. Omitted fields and settings stay unchanged. To replace an audience list, pass its full include or exclude array. Use [] to clear it.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'            => array( 'type' => 'integer', 'minimum' => 1 ),
						'revision'      => array( 'type' => 'string' ),
						'title'         => array( 'type' => 'string' ),
						'mode'          => array( 'type' => 'string', 'enum' => array( 'blocks', 'html' ) ),
						'template_id'   => array( 'type' => 'integer', 'minimum' => 1 ),
						'subject'       => array( 'type' => 'string' ),
						'preheader'     => array( 'type' => 'string' ),
						'blocks'        => array( 'type' => 'string' ),
						'html'          => array( 'type' => 'string' ),
						'from_name'     => array( 'type' => 'string' ),
						'from_address'  => array( 'type' => 'string', 'format' => 'email' ),
						'reply_to'      => array( 'type' => 'string', 'format' => 'email' ),
						'footer_text'   => array( 'type' => 'string' ),
						'audience'      => array( 'type' => 'object', 'description' => 'Optional scope, include, exclude, segment, and filters. When supplied, include and exclude each replace the whole list. Each rule uses list, tag, or segment.' ),
						'ab'            => array( 'type' => 'object' ),
						'tracking'      => array( 'type' => 'object' ),
						'utm'           => array( 'type' => 'object' ),
						'design'        => array( 'type' => 'object' ),
					),
				),
				'execute_callback'  => array( CampaignTools::class, 'upsertCampaign' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false, 'openWorldHint' => false ),
				'readonly'          => false,
			),

			'nowmailer/preview-campaign' => array(
				'label'             => 'Preview Campaign',
				'description'       => 'Render a saved draft and return the exact recipient count and a review token. This sends nothing. Pass the token to change-campaign-status for send/schedule.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'       => array( 'type' => 'integer', 'minimum' => 1 ),
						'revision' => array( 'type' => 'string' ),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback'  => array( CampaignTools::class, 'previewCampaign' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/change-campaign-status' => array(
				'label'             => 'Change Campaign Status',
				'description'       => 'Send, schedule, pause, resume, unschedule, or cancel a campaign. send/schedule require the review_token from preview-campaign and confirm=true. Sending also requires email_sending_enabled.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'           => array( 'type' => 'integer', 'minimum' => 1 ),
						'action'       => array( 'type' => 'string', 'enum' => array( 'send', 'schedule', 'pause', 'resume', 'unschedule', 'cancel' ) ),
						'schedule_at'  => array( 'type' => 'string', 'description' => 'ISO 8601 with offset, or site-local YYYY-MM-DD HH:MM.' ),
						'schedule_end' => array( 'type' => 'string' ),
						'review_token' => array( 'type' => 'string' ),
						'confirm'      => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'id', 'action' ),
				),
				'execute_callback'  => array( CampaignTools::class, 'changeStatus' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => true, 'idempotent' => false, 'openWorldHint' => true ),
				'readonly'          => false,
			),

			'nowmailer/send-test-email' => array(
				'label'             => 'Send Test Email',
				'description'       => 'Queue one test version of a campaign to a single address. It does not change the campaign or send to the audience. Requires confirm=true.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'      => array( 'type' => 'integer', 'minimum' => 1 ),
						'email'   => array( 'type' => 'string', 'format' => 'email' ),
						'confirm' => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'id', 'email' ),
				),
				'execute_callback'  => array( CampaignTools::class, 'sendTestEmail' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false, 'openWorldHint' => true ),
				'readonly'          => false,
			),

			'nowmailer/list-automations' => array(
				'label'             => 'List Automations',
				'description'       => 'List automations with status and trigger. Paginated.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => array( 'type' => 'string', 'enum' => array( 'all', 'draft', 'active', 'paused' ), 'default' => 'all' ),
						'search'   => array( 'type' => 'string' ),
						'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
						'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
					),
				),
				'execute_callback'  => array( AutomationTools::class, 'listAutomations' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/get-automation' => array(
				'label'             => 'Get Automation',
				'description'       => 'Read one automation with its trigger, steps, and run counts.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'             => array( 'type' => 'integer', 'minimum' => 1 ),
						'include_steps'  => array( 'type' => 'boolean', 'default' => true ),
						'include_counts' => array( 'type' => 'boolean', 'default' => true ),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback'  => array( AutomationTools::class, 'getAutomation' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/list-automation-runs' => array(
				'label'             => 'List Automation Runs',
				'description'       => 'Read the run history of one automation, filtered by status and contact search.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'automation_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'status'        => array( 'type' => 'string', 'enum' => array( 'all', 'active', 'waiting', 'completed', 'cancelled', 'failed' ), 'default' => 'all' ),
						'search'        => array( 'type' => 'string' ),
						'page'          => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
						'per_page'      => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
					),
					'required'   => array( 'automation_id' ),
				),
				'execute_callback'  => array( AutomationTools::class, 'listRuns' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/set-automation-status' => array(
				'label'             => 'Set Automation Status',
				'description'       => 'Change an automation to draft, active, or paused. Activating can start future sends. Requires confirm=true.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'      => array( 'type' => 'integer', 'minimum' => 1 ),
						'status'  => array( 'type' => 'string', 'enum' => array( 'draft', 'active', 'paused' ) ),
						'confirm' => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'id', 'status' ),
				),
				'execute_callback'  => array( AutomationTools::class, 'setStatus' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => true, 'idempotent' => false, 'openWorldHint' => true ),
				'readonly'          => false,
			),

			'nowmailer/list-sequences' => array(
				'label'             => 'List Sequences',
				'description'       => 'List drip sequences with status and step count. Paginated.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => array( 'type' => 'string', 'enum' => array( 'all', 'draft', 'active', 'paused' ), 'default' => 'all' ),
						'search'   => array( 'type' => 'string' ),
						'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
						'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
					),
				),
				'execute_callback'  => array( SequenceTools::class, 'listSequences' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/get-sequence' => array(
				'label'             => 'Get Sequence',
				'description'       => 'Read one sequence with its steps, audience, and enrollment stats.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array( 'id' => array( 'type' => 'integer', 'minimum' => 1 ) ),
					'required'   => array( 'id' ),
				),
				'execute_callback'  => array( SequenceTools::class, 'getSequence' ),
				'permission_callback' => array( McpHelper::class, 'permission_read' ),
				'annotations'       => $readonly,
				'readonly'          => true,
			),

			'nowmailer/manage-sequence-subscribers' => array(
				'label'             => 'Manage Sequence Subscribers',
				'description'       => 'Enroll or cancel up to 100 explicit contacts in one sequence. Does not accept an entire audience. Dry-run first; requires confirm=true.',
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'          => array( 'type' => 'integer', 'minimum' => 1 ),
						'action'      => array( 'type' => 'string', 'enum' => array( 'enroll', 'cancel' ) ),
						'contact_ids' => array( 'type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => array( 'type' => 'integer', 'minimum' => 1 ) ),
						'dry_run'     => array( 'type' => 'boolean', 'default' => false ),
						'confirm'     => array( 'type' => 'boolean', 'default' => false ),
					),
					'required'   => array( 'id', 'action', 'contact_ids' ),
				),
				'execute_callback'  => array( SequenceTools::class, 'manageSubscribers' ),
				'permission_callback' => array( McpHelper::class, 'permission_write' ),
				'annotations'       => array( 'readonly' => false, 'destructive' => true, 'idempotent' => false, 'openWorldHint' => true ),
				'readonly'          => false,
			),
		);
	}

	/**
	 * Names that should be registered in the current mode.
	 *
	 * @return string[]
	 */
	public static function registered_names(): array {
		$names = array();

		foreach ( self::definitions() as $name => $definition ) {
			if ( empty( $definition['readonly'] ) && ! McpSettings::writes_allowed() ) {
				continue;
			}

			$names[] = $name;
		}

		return $names;
	}

	/**
	 * Register every ability that the current mode exposes.
	 */
	public static function register(): void {
		if ( self::$registered || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		self::$registered = true;

		foreach ( self::definitions() as $name => $definition ) {
			if ( empty( $definition['readonly'] ) && ! McpSettings::writes_allowed() ) {
				continue;
			}

			$args = array(
				'label'               => (string) $definition['label'],
				'description'         => (string) $definition['description'],
				'category'            => 'nowmailer',
				'execute_callback'    => self::wrap( $name, $definition['execute_callback'], (bool) $definition['readonly'] ),
				'permission_callback' => $definition['permission_callback'],
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
				),
			);

			if ( ! empty( $definition['input_schema'] ) ) {
				$args['input_schema'] = $definition['input_schema'];
			}

			if ( ! empty( $definition['annotations'] ) ) {
				$args['meta']['annotations'] = $definition['annotations'];
			}

			wp_register_ability( $name, $args );
		}
	}

	/**
	 * Wrap execution so every success carries a schema version and every
	 * unhandled exception becomes a safe, correlatable error.
	 *
	 * @param string   $name     Ability name.
	 * @param callable $callback Tool callback.
	 * @param bool     $readonly Whether the tool changes data.
	 * @return callable
	 */
	private static function wrap( string $name, callable $callback, bool $readonly ): callable {
		return static function ( $params ) use ( $name, $callback, $readonly ) {
			$params = is_array( $params ) ? $params : array();

			try {
				$result = call_user_func( $callback, $params );
			} catch ( \Throwable $error ) {
				$error_id = substr( md5( uniqid( 'nowcrm_mcp_', true ) ), 0, 12 );

				do_action( 'nowcrm_mcp_tool_exception', $error, $name, $params, $error_id );

				$result = McpHelper::error(
					'internal_error',
					'The tool failed unexpectedly.',
					array( 'error_id' => $error_id, 'next_step' => $readonly ? 'Retry once or inspect the site error log.' : 'Check current state before retrying.' ),
					$readonly,
					500
				);
			}

			if ( is_wp_error( $result ) ) {
				return McpHelper::format_error( $result );
			}

			if ( ! is_array( $result ) ) {
				$result = array( 'result' => $result );
			}

			return McpHelper::result( $result );
		};
	}
}
