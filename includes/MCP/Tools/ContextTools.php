<?php
/**
 * MCP context tool.
 *
 * @package NowCRM
 */

namespace NowCRM\MCP\Tools;

use NowCRM\Admin\ContentEditorPage;
use NowCRM\Automation\AutomationRepository;
use NowCRM\Automation\TriggerRegistry;
use NowCRM\Campaign\Campaigns;
use NowCRM\Campaign\RecipientFilters;
use NowCRM\Contacts\CustomFieldDefinitions;
use NowCRM\Contacts\Status;
use NowCRM\Email\EmailDispatcher;
use NowCRM\MCP\AbilitiesRegistrar;
use NowCRM\MCP\Helpers\McpHelper;
use NowCRM\MCP\McpSettings;
use NowCRM\Segments\SegmentRepository;
use NowCRM\Segments\SegmentResolver;
use NowCRM\Sequences\SequenceRepository;
use NowCRM\Support\Capabilities;
use NowCRM\Terms\TermRepository;

defined( 'ABSPATH' ) || exit;

final class ContextTools {

	/**
	 * Build the orientation payload.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function getContext( array $params = array() ) {
		$requested = self::sections( $params );
		if ( is_wp_error( $requested ) ) {
			return $requested;
		}

		$user = wp_get_current_user();
		$out  = array(
			'identity' => array(
				'user_id'      => (int) $user->ID,
				'user_login'   => (string) $user->user_login,
				'display_name' => (string) $user->display_name,
				'roles'        => array_values( (array) $user->roles ),
				'capabilities' => array(
					Capabilities::MANAGE_CONTACTS => Capabilities::can_manage_contacts(),
					Capabilities::MANAGE_SETTINGS => Capabilities::can_manage_settings(),
					'manage_options'              => current_user_can( 'manage_options' ),
				),
			),
			'site' => array(
				'timezone_name' => (string) wp_timezone_string(),
				'current_time'  => McpHelper::now(),
				'home_url'      => home_url( '/' ),
			),
			'meta' => array( 'schema_version' => McpHelper::SCHEMA_VERSION ),
		);

		if ( in_array( 'overview', $requested, true ) || in_array( 'stats', $requested, true ) ) {
			$out['overview'] = self::overview();
		}

		if ( in_array( 'enums', $requested, true ) ) {
			$out['enums'] = self::enums();
		}

		if ( in_array( 'segments', $requested, true ) ) {
			$out['segments'] = self::segments( ! empty( $params['include_segment_counts'] ) );
		}

		if ( in_array( 'sender', $requested, true ) ) {
			$out['sender'] = EmailDispatcher::sender( array() );
		}

		if ( in_array( 'custom_fields', $requested, true ) ) {
			$out['custom_fields'] = self::customFields();
		}

		if ( in_array( 'smart_codes', $requested, true ) ) {
			$out['smart_codes'] = ContentEditorPage::smartcodes();
		}

		if ( in_array( 'advanced_filters', $requested, true ) ) {
			$out['advanced_filters'] = RecipientFilters::catalog();
		}

		if ( in_array( 'safety', $requested, true ) ) {
			$out['safety'] = self::safety();
		}

		if ( in_array( 'capabilities', $requested, true ) ) {
			$out['capabilities'] = array(
				'schema_version'    => McpHelper::SCHEMA_VERSION,
				'mcp_enabled'       => McpSettings::enabled(),
				'mode'              => McpSettings::mode(),
				'adapter_available' => McpSettings::adapter_available(),
				'adapter_version'   => McpSettings::adapter_version(),
				'tools'             => array_map(
					static fn( string $name ): string => str_replace( '/', '-', $name ),
					AbilitiesRegistrar::registered_names()
				),
			);
		}

		return $out;
	}

	/**
	 * Resolve requested sections.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return string[]|\WP_Error
	 */
	private static function sections( array $params ) {
		$default = array( 'overview', 'enums', 'sender', 'safety', 'capabilities' );

		if ( ! array_key_exists( 'include', $params ) ) {
			return $default;
		}

		if ( ! is_array( $params['include'] ) ) {
			return McpHelper::error( 'invalid_param', '"include" must be an array.', array( 'field' => 'include' ) );
		}

		$allowed = array( 'overview', 'stats', 'segments', 'enums', 'sender', 'custom_fields', 'smart_codes', 'safety', 'capabilities', 'advanced_filters' );
		$include = array();

		foreach ( $params['include'] as $section ) {
			if ( ! is_scalar( $section ) ) {
				continue;
			}

			$section = (string) $section;

			if ( 'all' === $section ) {
				return $allowed;
			}

			if ( in_array( $section, $allowed, true ) ) {
				$include[ $section ] = $section;
			}
		}

		if ( array() === $include ) {
			return array();
		}

		return array_values( $include );
	}

	/**
	 * Compact counts.
	 *
	 * @return array<string, mixed>
	 */
	private static function overview(): array {
		$contacts = ( new \NowCRM\Contacts\ContactRepository() )->count_by_status();
		$terms    = new TermRepository();
		$lists    = $terms->all( TermRepository::TYPE_LIST );
		$tags     = $terms->all( TermRepository::TYPE_TAG );
		$automations = ( new AutomationRepository() )->catalog( '', '', 1, 1 );
		$sequences = ( new SequenceRepository() )->catalog( '', '', 1, 1 );

		$campaigns = array( 'total' => 0 );
		$posts     = get_posts(
			array(
				'post_type'   => Campaigns::POST_TYPE,
				'post_status' => array( 'publish', 'draft', 'private' ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);

		foreach ( (array) $posts as $post_id ) {
			$state = Campaigns::state( (int) $post_id );
			$campaigns['total']           = (int) ( $campaigns['total'] ?? 0 ) + 1;
			$campaigns[ $state ]          = (int) ( $campaigns[ $state ] ?? 0 ) + 1;
		}

		return array(
			'contacts' => $contacts,
			'lists'    => count( $lists ),
			'tags'     => count( $tags ),
			'campaigns' => $campaigns,
			'automations' => array(
				'total' => (int) $automations['total'],
				'counts' => $automations['counts'],
			),
			'sequences' => array(
				'total' => (int) $sequences['total'],
				'counts' => $sequences['counts'],
			),
		);
	}

	/**
	 * Stable enum values for tool inputs.
	 *
	 * @return array<string, mixed>
	 */
	private static function enums(): array {
		$statuses = array();
		foreach ( Status::all() as $status ) {
			$statuses[] = array( 'value' => $status, 'label' => Status::label( $status ) );
		}

		return array(
			'contact_statuses' => $statuses,
			'writable_contact_statuses' => McpHelper::writable_statuses(),
			'campaign_statuses' => array( 'draft', 'scheduled', 'sending', 'paused', 'sent', 'cancelled' ),
			'automation_statuses' => array( 'draft', 'active', 'paused' ),
			'automation_run_statuses' => array( 'active', 'waiting', 'completed', 'cancelled', 'failed' ),
			'sequence_statuses' => array( 'draft', 'active', 'paused' ),
			'audience_scopes' => array( 'all', 'rules', 'segments', 'advanced' ),
			'campaign_modes' => array( Campaigns::MODE_BLOCKS, Campaigns::MODE_HTML ),
			'campaign_actions' => array( 'send', 'schedule', 'pause', 'resume', 'unschedule', 'cancel' ),
			'triggers' => TriggerRegistry::triggers(),
		);
	}

	/**
	 * Lists, tags, and segments, capped for the context payload.
	 *
	 * @param bool $with_counts Whether to run a count per segment.
	 * @return array<string, mixed>
	 */
	private static function segments( bool $with_counts ): array {
		$repo     = new SegmentRepository();
		$resolver = new SegmentResolver();
		$all      = $repo->all( array( 'status' => 'active', 'include_system' => true ) );
		$items    = array_slice( $all, 0, 50 );
		$rows     = array();

		foreach ( $items as $item ) {
			$row = $item;
			unset( $row['filters'] );

			if ( $with_counts ) {
				$ref = (string) ( $item['ref'] ?? '' );
				$row['contact_count'] = '' !== $ref ? (int) $resolver->count( $ref ) : 0;
			}

			$rows[] = $row;
		}

		return array(
			'items' => $rows,
			'capped' => count( $items ) < count( $all ),
			'note' => 'Use the admin Segments screen for the full catalog. Diagnostics are capped at 50.',
		);
	}

	/**
	 * Custom field definitions without any stored contact values.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function customFields(): array {
		$fields = array();

		foreach ( CustomFieldDefinitions::all() as $field ) {
			$fields[] = array(
				'slug'    => (string) $field['slug'],
				'label'   => (string) $field['label'],
				'type'    => (string) $field['type'],
				'options' => array_values( (array) ( $field['options'] ?? array() ) ),
				'group'   => (string) ( $field['group'] ?? '' ),
			);
		}

		return $fields;
	}

	/**
	 * Safety groups derived from the registered tool annotations.
	 *
	 * @return array<string, string[]>
	 */
	private static function safety(): array {
		$groups = array(
			'read_only'       => array(),
			'write'           => array(),
			'destructive'     => array(),
			'reaches_people'  => array(),
			'confirm_first'   => array(),
		);

		foreach ( AbilitiesRegistrar::definitions() as $name => $definition ) {
			if ( empty( $definition['readonly'] ) && ! McpSettings::writes_allowed() ) {
				continue;
			}

			$tool        = str_replace( '/', '-', $name );
			$annotations = (array) ( $definition['annotations'] ?? array() );

			if ( ! empty( $annotations['readonly'] ) ) {
				$groups['read_only'][] = $tool;
			} elseif ( ! empty( $annotations['destructive'] ) ) {
				$groups['destructive'][] = $tool;
			} else {
				$groups['write'][] = $tool;
			}

			if ( ! empty( $annotations['openWorldHint'] ) ) {
				$groups['reaches_people'][] = $tool;
			}

			if ( empty( $annotations['readonly'] ) && ( ! empty( $annotations['destructive'] ) || ! empty( $annotations['openWorldHint'] ) ) ) {
				$groups['confirm_first'][] = $tool;
			}
		}

		return $groups;
	}
}
