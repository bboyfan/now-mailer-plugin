<?php
/**
 * Automation MCP tools.
 *
 * @package NowCRM
 */

namespace NowCRM\MCP\Tools;

use NowCRM\Automation\AutomationRepository;
use NowCRM\Automation\RunRepository;
use NowCRM\MCP\Helpers\McpHelper;

defined( 'ABSPATH' ) || exit;

final class AutomationTools {

	/**
	 * List automations.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function listAutomations( array $params ) {
		$page     = McpHelper::integer( $params, 'page', 1, 1 );
		$per_page = McpHelper::per_page( $params, 20 );
		$search   = McpHelper::string( $params, 'search', '' );
		$status   = McpHelper::string( $params, 'status', 'all' );

		foreach ( array( $page, $per_page, $search, $status ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		$statuses = array( 'all', AutomationRepository::STATUS_DRAFT, AutomationRepository::STATUS_ACTIVE, AutomationRepository::STATUS_PAUSED );
		if ( ! in_array( $status, $statuses, true ) ) {
			return McpHelper::error( 'invalid_param', 'Unknown automation status.', array( 'field' => 'status', 'allowed' => $statuses ) );
		}

		$result = ( new AutomationRepository() )->catalog( $search, 'all' === $status ? '' : $status, $page, $per_page );
		$items  = array();

		foreach ( $result['items'] as $row ) {
			$items[] = self::shape( $row );
		}

		return array(
			'items'    => $items,
			'counts'   => $result['counts'],
			'total'    => (int) $result['total'],
			'page'     => (int) $result['page'],
			'per_page' => $per_page,
			'pages'    => (int) $result['pages'],
		);
	}

	/**
	 * Get one automation.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function getAutomation( array $params ) {
		$id = McpHelper::required_id( $params, 'id' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$repo = new AutomationRepository();
		$row  = $repo->get( $id );

		if ( ! $row ) {
			return McpHelper::error( 'not_found', 'Automation not found.', array(), false, 404 );
		}

		$out = array(
			'automation' => self::shape( $row ),
			'trigger'    => (string) ( $row['trigger_key'] ?? '' ),
		);

		if ( ! isset( $params['include_steps'] ) || ! empty( $params['include_steps'] ) ) {
			$out['steps'] = $repo->steps( $id );
		}

		if ( ! isset( $params['include_counts'] ) || ! empty( $params['include_counts'] ) ) {
			$out['counts'] = $repo->run_counts( $id );
		}

		return $out;
	}

	/**
	 * List runs for one automation.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function listRuns( array $params ) {
		$automation_id = McpHelper::required_id( $params, 'automation_id' );
		$page          = McpHelper::integer( $params, 'page', 1, 1 );
		$per_page      = McpHelper::per_page( $params, 20 );

		foreach ( array( $automation_id, $page, $per_page ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		$automation = ( new AutomationRepository() )->get( $automation_id );
		if ( ! $automation ) {
			return McpHelper::error( 'not_found', 'Automation not found.', array(), false, 404 );
		}

		$status = McpHelper::string( $params, 'status', 'all' );
		$search = McpHelper::string( $params, 'search', '' );

		foreach ( array( $status, $search ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		$statuses = array( 'all', RunRepository::STATUS_ACTIVE, RunRepository::STATUS_WAITING, RunRepository::STATUS_COMPLETED, RunRepository::STATUS_CANCELLED, RunRepository::STATUS_FAILED );
		if ( ! in_array( $status, $statuses, true ) ) {
			return McpHelper::error( 'invalid_param', 'Unknown run status.', array( 'field' => 'status', 'allowed' => $statuses ) );
		}

		$result = ( new RunRepository() )->paginate_filtered(
			$automation_id,
			array(
				'status'   => 'all' === $status ? '' : $status,
				'search'   => $search,
				'page'     => $page,
				'per_page' => $per_page,
			)
		);

		$items = array();
		foreach ( $result['items'] as $row ) {
			$items[] = array(
				'id'                    => (int) $row['id'],
				'automation_id'         => (int) $row['automation_id'],
				'contact_id'            => (int) $row['contact_id'],
				'status'                => (string) $row['status'],
				'trigger'               => (string) ( $row['source_trigger'] ?? '' ),
				'source_ref'            => (string) ( $row['source_ref'] ?? '' ),
				'last_completed_step_id' => $row['last_completed_step_id'] ?? null,
				'next_step_id'          => $row['next_step_id'] ?? null,
				'due_at'                => (string) ( $row['due_at'] ?? '' ),
				'created_at'            => (string) ( $row['created_at'] ?? '' ),
				'updated_at'            => (string) ( $row['updated_at'] ?? '' ),
			);
		}

		return array(
			'items'    => $items,
			'total'    => (int) $result['total'],
			'page'     => (int) $result['page'],
			'pages'    => (int) $result['pages'],
			'per_page' => $per_page,
		);
	}

	/**
	 * Change an automation status.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function setStatus( array $params ) {
		$id = McpHelper::required_id( $params, 'id' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$status = McpHelper::string( $params, 'status', '' );
		if ( is_wp_error( $status ) ) {
			return $status;
		}

		if ( ! in_array( $status, array( AutomationRepository::STATUS_DRAFT, AutomationRepository::STATUS_ACTIVE, AutomationRepository::STATUS_PAUSED ), true ) ) {
			return McpHelper::error( 'invalid_param', 'status must be draft, active, or paused.', array( 'field' => 'status' ) );
		}

		if ( empty( $params['confirm'] ) || true !== $params['confirm'] ) {
			return McpHelper::error( 'confirm_required', 'Set confirm=true to change an automation status.', array( 'field' => 'confirm' ) );
		}

		$repo = new AutomationRepository();
		if ( ! $repo->get( $id ) ) {
			return McpHelper::error( 'not_found', 'Automation not found.', array(), false, 404 );
		}

		$result = $repo->set_status( $id, $status );
		if ( is_wp_error( $result ) ) {
			return McpHelper::from_wp_error( $result, 422 );
		}

		return array( 'id' => $id, 'status' => $status );
	}

	/**
	 * Compact automation shape.
	 *
	 * @param array<string, mixed> $row Automation row.
	 * @return array<string, mixed>
	 */
	private static function shape( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'name'         => (string) $row['name'],
			'status'       => (string) $row['status'],
			'trigger_key'  => (string) ( $row['trigger_key'] ?? '' ),
			'created_at'   => (string) ( $row['created_at'] ?? '' ),
			'updated_at'   => (string) ( $row['updated_at'] ?? '' ),
		);
	}
}
