<?php
/**
 * List, tag, and contact membership MCP tools.
 *
 * @package NowCRM
 */

namespace NowCRM\MCP\Tools;

use NowCRM\Contacts\ContactRepository;
use NowCRM\MCP\Helpers\McpHelper;
use NowCRM\Terms\TermRepository;

defined( 'ABSPATH' ) || exit;

final class TermTools {

	/**
	 * List tags.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function listTags( array $params ) {
		return self::list( $params, TermRepository::TYPE_TAG );
	}

	/**
	 * List contact lists.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function listLists( array $params ) {
		return self::list( $params, TermRepository::TYPE_LIST );
	}

	/**
	 * Manage a tag.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function manageTag( array $params ) {
		return self::manage( $params, TermRepository::TYPE_TAG );
	}

	/**
	 * Manage a list.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function manageList( array $params ) {
		return self::manage( $params, TermRepository::TYPE_LIST );
	}

	/**
	 * Add or remove lists/tags for explicit contacts.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function applyToContacts( array $params ) {
		if ( empty( $params['contact_ids'] ) || ! is_array( $params['contact_ids'] ) ) {
			return McpHelper::error( 'invalid_param', '"contact_ids" must be a non-empty array.', array( 'field' => 'contact_ids' ) );
		}

		if ( count( $params['contact_ids'] ) > McpHelper::MAX_BULK ) {
			return McpHelper::error( 'invalid_param', sprintf( 'At most %d contacts are allowed.', McpHelper::MAX_BULK ), array( 'field' => 'contact_ids' ) );
		}

		$contact_ids = array();
		foreach ( $params['contact_ids'] as $id ) {
			if ( ! is_scalar( $id ) || ! is_numeric( $id ) || (int) $id < 1 ) {
				return McpHelper::error( 'invalid_param', 'Every contact_id must be a positive integer.', array( 'field' => 'contact_ids' ) );
			}
			$contact_ids[] = (int) $id;
		}
		$contact_ids = array_values( array_unique( $contact_ids ) );

		$add_lists = self::resolve( $params, 'add_lists', TermRepository::TYPE_LIST );
		$remove_lists = self::resolve( $params, 'remove_lists', TermRepository::TYPE_LIST );
		$add_tags = self::resolve( $params, 'add_tags', TermRepository::TYPE_TAG );
		$remove_tags = self::resolve( $params, 'remove_tags', TermRepository::TYPE_TAG );

		foreach ( array( $add_lists, $remove_lists, $add_tags, $remove_tags ) as $result ) {
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$contacts = new ContactRepository();
		$missing  = array();
		foreach ( $contact_ids as $contact_id ) {
			if ( ! $contacts->get( $contact_id ) ) {
				$missing[] = $contact_id;
			}
		}

		if ( $missing ) {
			return McpHelper::error( 'not_found', 'Some contacts do not exist.', array( 'contact_ids' => $missing ), false, 404 );
		}

		$changes = array(
			'contacts'     => count( $contact_ids ),
			'add_lists'    => count( $add_lists ),
			'remove_lists' => count( $remove_lists ),
			'add_tags'     => count( $add_tags ),
			'remove_tags'  => count( $remove_tags ),
		);

		if ( ! empty( $params['dry_run'] ) ) {
			return array(
				'dry_run'  => true,
				'would_change' => $changes,
			);
		}

		if ( empty( $params['confirm'] ) || true !== $params['confirm'] ) {
			return McpHelper::error( 'confirm_required', 'Set confirm=true to change contact memberships.', array( 'field' => 'confirm' ) );
		}

		$repo = new TermRepository();

		foreach ( $contact_ids as $contact_id ) {
			foreach ( $add_lists as $term_id ) {
				$repo->attach( $contact_id, $term_id );
			}
			foreach ( $add_tags as $term_id ) {
				$repo->attach( $contact_id, $term_id );
			}
			foreach ( $remove_lists as $term_id ) {
				$repo->detach( $contact_id, $term_id );
			}
			foreach ( $remove_tags as $term_id ) {
				$repo->detach( $contact_id, $term_id );
			}
		}

		return array(
			'dry_run' => false,
			'changed' => $changes,
		);
	}

	/**
	 * Shared list implementation.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @param string               $type   list or tag.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function list( array $params, string $type ) {
		$page     = McpHelper::integer( $params, 'page', 1, 1 );
		$per_page = McpHelper::per_page( $params, 20 );
		$search   = McpHelper::string( $params, 'search', '' );

		foreach ( array( $page, $per_page, $search ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		$result = ( new TermRepository() )->paginate(
			array(
				'type'     => $type,
				'search'   => $search,
				'page'     => $page,
				'per_page' => $per_page,
				'orderby'  => 'name',
				'order'    => 'ASC',
			)
		);

		$items = array();
		foreach ( (array) $result['items'] as $row ) {
			$items[] = array(
				'id'               => (int) $row['id'],
				'type'             => (string) $row['type'],
				'name'             => (string) $row['name'],
				'slug'             => (string) $row['slug'],
				'description'      => (string) ( $row['description'] ?? '' ),
				'contact_count'    => (int) ( $row['contact_count'] ?? 0 ),
				'subscribed_count' => (int) ( $row['subscribed_count'] ?? 0 ),
				'created_at'       => (string) ( $row['created_at'] ?? '' ),
				'updated_at'       => (string) ( $row['updated_at'] ?? '' ),
			);
		}

		return array(
			'items'    => $items,
			'total'    => (int) $result['total'],
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) ceil( (int) $result['total'] / $per_page ),
		);
	}

	/**
	 * Shared create/update/delete implementation.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @param string               $type   list or tag.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function manage( array $params, string $type ) {
		$action = McpHelper::string( $params, 'action', '' );
		if ( is_wp_error( $action ) ) {
			return $action;
		}

		if ( ! in_array( $action, array( 'create', 'update', 'delete' ), true ) ) {
			return McpHelper::error( 'invalid_param', 'action must be create, update, or delete.', array( 'field' => 'action', 'allowed' => array( 'create', 'update', 'delete' ) ) );
		}

		$repo = new TermRepository();

		if ( 'create' === $action ) {
			$name = McpHelper::string( $params, 'name', '', 191 );
			if ( is_wp_error( $name ) ) {
				return $name;
			}
			if ( '' === $name ) {
				return McpHelper::error( 'invalid_param', 'name is required.', array( 'field' => 'name' ) );
			}

			$args = array();
			foreach ( array( 'slug', 'description' ) as $field ) {
				if ( array_key_exists( $field, $params ) ) {
					$value = McpHelper::string( $params, $field, $field === 'slug' ? '' : '', 191 );
					if ( is_wp_error( $value ) ) {
						return $value;
					}
					$args[ $field ] = $value;
				}
			}

			$created = $repo->create( $type, $name, $args );
			if ( is_wp_error( $created ) ) {
				return McpHelper::from_wp_error( $created, 422 );
			}

			return array( 'created' => true, 'term' => self::shape( $repo->get( (int) $created ) ) );
		}

		$id = McpHelper::required_id( $params, 'id' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$term = $repo->get( $id );
		if ( ! $term || (string) $term['type'] !== $type ) {
			return McpHelper::error( 'not_found', ucfirst( $type ) . ' not found.', array( 'id' => $id ), false, 404 );
		}

		if ( 'delete' === $action ) {
			if ( empty( $params['confirm'] ) || true !== $params['confirm'] ) {
				return McpHelper::error( 'confirm_required', 'Set confirm=true to delete this ' . $type . '.', array( 'field' => 'confirm' ) );
			}

			$deleted = $repo->delete( $id, $type );
			if ( is_wp_error( $deleted ) ) {
				return McpHelper::from_wp_error( $deleted, 422 );
			}

			return array( 'deleted' => true, 'term' => self::shape( $term ) );
		}

		$data = array();
		foreach ( array( 'name', 'slug', 'description' ) as $field ) {
			if ( array_key_exists( $field, $params ) ) {
				$value = McpHelper::string( $params, $field, '' );
				if ( is_wp_error( $value ) ) {
					return $value;
				}
				$data[ $field ] = $value;
			}
		}

		if ( array() === $data ) {
			return McpHelper::error( 'invalid_param', 'Provide name, slug, or description to update.', array( 'fields' => array( 'name', 'slug', 'description' ) ) );
		}

		$updated = $repo->update( $id, $data );
		if ( is_wp_error( $updated ) ) {
			return McpHelper::from_wp_error( $updated, 422 );
		}

		return array( 'updated' => true, 'term' => self::shape( $repo->get( $id ) ) );
	}

	/**
	 * Resolve an optional refs array.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @param string               $key    Key.
	 * @param string               $type   list or tag.
	 * @return int[]|\WP_Error
	 */
	private static function resolve( array $params, string $key, string $type ) {
		if ( ! array_key_exists( $key, $params ) ) {
			return array();
		}

		$refs = McpHelper::refs( $params[ $key ] );
		if ( is_wp_error( $refs ) ) {
			return $refs;
		}

		$resolved = McpHelper::resolve_terms( $refs, $type );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		return $resolved['ids'];
	}

	/**
	 * Shape one term.
	 *
	 * @param array<string, mixed>|null $term Term row.
	 * @return array<string, mixed>
	 */
	private static function shape( ?array $term ): array {
		if ( ! $term ) {
			return array();
		}

		return array(
			'id'          => (int) $term['id'],
			'type'        => (string) $term['type'],
			'name'        => (string) $term['name'],
			'slug'        => (string) $term['slug'],
			'description' => (string) ( $term['description'] ?? '' ),
		);
	}
}
