<?php
/**
 * Sequence MCP tools.
 *
 * @package NowCRM
 */

namespace NowCRM\MCP\Tools;

use NowCRM\Contacts\ContactRepository;
use NowCRM\MCP\Helpers\McpHelper;
use NowCRM\Sequences\Engine;
use NowCRM\Sequences\SequenceRepository;

defined( 'ABSPATH' ) || exit;

final class SequenceTools {

	/**
	 * List sequences.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function listSequences( array $params ) {
		$page     = McpHelper::integer( $params, 'page', 1, 1 );
		$per_page = McpHelper::per_page( $params, 20 );
		$search   = McpHelper::string( $params, 'search', '' );
		$status   = McpHelper::string( $params, 'status', 'all' );

		foreach ( array( $page, $per_page, $search, $status ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		$statuses = array( 'all', SequenceRepository::STATUS_DRAFT, SequenceRepository::STATUS_ACTIVE, SequenceRepository::STATUS_PAUSED );
		if ( ! in_array( $status, $statuses, true ) ) {
			return McpHelper::error( 'invalid_param', 'Unknown sequence status.', array( 'field' => 'status', 'allowed' => $statuses ) );
		}

		$result = ( new SequenceRepository() )->catalog( $search, $status, $page, $per_page );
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
	 * Get one sequence.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function getSequence( array $params ) {
		$id = McpHelper::required_id( $params, 'id' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$repo     = new SequenceRepository();
		$sequence = $repo->get( $id );

		if ( ! $sequence ) {
			return McpHelper::error( 'not_found', 'Sequence not found.', array(), false, 404 );
		}

		$stats = ( new Engine() )->stats( $id );

		return array(
			'sequence' => $sequence,
			'stats'    => is_wp_error( $stats ) ? array() : $stats,
		);
	}

	/**
	 * Enroll or cancel explicit contacts.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function manageSubscribers( array $params ) {
		$id     = McpHelper::required_id( $params, 'id' );
		$action = McpHelper::string( $params, 'action', '' );

		foreach ( array( $id, $action ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		if ( ! in_array( $action, array( 'enroll', 'cancel' ), true ) ) {
			return McpHelper::error( 'invalid_param', 'action must be enroll or cancel.', array( 'field' => 'action' ) );
		}

		if ( empty( $params['contact_ids'] ) || ! is_array( $params['contact_ids'] ) ) {
			return McpHelper::error( 'invalid_param', 'contact_ids must be a non-empty array.', array( 'field' => 'contact_ids' ) );
		}

		if ( count( $params['contact_ids'] ) > McpHelper::MAX_BULK ) {
			return McpHelper::error( 'invalid_param', sprintf( 'At most %d contacts are allowed.', McpHelper::MAX_BULK ), array( 'field' => 'contact_ids' ) );
		}

		$ids = array();
		foreach ( $params['contact_ids'] as $contact_id ) {
			if ( ! is_scalar( $contact_id ) || ! is_numeric( $contact_id ) || (int) $contact_id < 1 ) {
				return McpHelper::error( 'invalid_param', 'Every contact_id must be a positive integer.', array( 'field' => 'contact_ids' ) );
			}
			$ids[] = (int) $contact_id;
		}
		$ids = array_values( array_unique( $ids ) );

		$repo     = new SequenceRepository();
		$sequence = $repo->get( $id );

		if ( ! $sequence ) {
			return McpHelper::error( 'not_found', 'Sequence not found.', array(), false, 404 );
		}

		$contacts = new ContactRepository();
		$missing  = array();
		foreach ( $ids as $contact_id ) {
			if ( ! $contacts->get( $contact_id ) ) {
				$missing[] = $contact_id;
			}
		}

		if ( $missing ) {
			return McpHelper::error( 'not_found', 'Some contacts do not exist.', array( 'contact_ids' => $missing ), false, 404 );
		}

		if ( 'enroll' === $action && SequenceRepository::STATUS_ACTIVE !== $sequence['status'] ) {
			return McpHelper::error( 'sequence_inactive', 'Only an active sequence can enroll contacts.', array( 'status' => $sequence['status'] ), false, 409 );
		}

		if ( ! empty( $params['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'action'  => $action,
				'count'   => count( $ids ),
				'contact_ids' => $ids,
			);
		}

		if ( empty( $params['confirm'] ) || true !== $params['confirm'] ) {
			return McpHelper::error( 'confirm_required', 'Set confirm=true to change sequence subscribers.', array( 'field' => 'confirm' ) );
		}

		$engine = new Engine();

		if ( 'enroll' === $action ) {
			$result = $engine->enroll( $id, $ids );
			if ( is_wp_error( $result ) ) {
				return McpHelper::from_wp_error( $result, 422 );
			}

			return array(
				'action'  => 'enroll',
				'count'   => count( $ids ),
				'result'  => $result,
			);
		}

		$cancelled = 0;
		foreach ( $ids as $contact_id ) {
			$cancelled += (int) $engine->cancel( $id, $contact_id );
		}

		return array(
			'action'    => 'cancel',
			'count'     => count( $ids ),
			'cancelled' => $cancelled,
		);
	}

	/**
	 * Compact sequence shape.
	 *
	 * @param array<string, mixed> $sequence Sequence.
	 * @return array<string, mixed>
	 */
	private static function shape( array $sequence ): array {
		return array(
			'id'            => (int) $sequence['id'],
			'name'          => (string) $sequence['name'],
			'status'        => (string) $sequence['status'],
			'allow_reentry' => ! empty( $sequence['allow_reentry'] ),
			'steps'         => count( (array) ( $sequence['steps'] ?? array() ) ),
			'audience'      => $sequence['audience'] ?? array(),
			'created_at'    => (string) ( $sequence['created_at'] ?? '' ),
			'updated_at'    => (string) ( $sequence['updated_at'] ?? '' ),
		);
	}
}
