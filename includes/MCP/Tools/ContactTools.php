<?php
/**
 * Contact MCP tools.
 *
 * @package NowCRM
 */

namespace NowCRM\MCP\Tools;

use NowCRM\Contacts\AdvancedFilters;
use NowCRM\Contacts\ContactRepository;
use NowCRM\Contacts\CustomFieldValues;
use NowCRM\Contacts\NoteRepository;
use NowCRM\Contacts\ProfileFields;
use NowCRM\Contacts\Status;
use NowCRM\MCP\Helpers\McpHelper;
use NowCRM\Terms\TermRepository;

defined( 'ABSPATH' ) || exit;

final class ContactTools {

	/**
	 * List contacts.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function listContacts( array $params ) {
		$status = McpHelper::string( $params, 'status', '' );
		if ( is_wp_error( $status ) ) {
			return $status;
		}
		if ( '' !== $status && ! Status::is_valid( $status ) ) {
			return McpHelper::error( 'invalid_param', 'Unknown contact status.', array( 'field' => 'status', 'allowed' => Status::all() ) );
		}

		$page     = McpHelper::integer( $params, 'page', 1, 1 );
		$per_page = McpHelper::per_page( $params, 20 );
		$orderby  = McpHelper::string( $params, 'orderby', 'id' );
		$order    = strtoupper( McpHelper::string( $params, 'order', 'DESC' ) );
		$search   = McpHelper::string( $params, 'search', '' );

		foreach ( array( $page, $per_page, $orderby, $order, $search ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		$allowed_orderby = array( 'id', 'email', 'first_name', 'last_name', 'status', 'created_at', 'updated_at' );
		if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
			return McpHelper::error( 'invalid_param', 'Unknown orderby.', array( 'field' => 'orderby', 'allowed' => $allowed_orderby ) );
		}

		$order = 'ASC' === $order ? 'ASC' : 'DESC';

		$filters = null;

		if ( array_key_exists( 'filters', $params ) ) {
			$filters = AdvancedFilters::normalize( $params['filters'] );

			if ( is_wp_error( $filters ) ) {
				return McpHelper::error( 'invalid_param', $filters->get_error_message(), array( 'field' => 'filters' ) );
			}
		}

		$term_id = 0;
		$list_id = McpHelper::integer( $params, 'list_id', 0, 0 );
		$tag_id  = McpHelper::integer( $params, 'tag_id', 0, 0 );

		foreach ( array( $list_id, $tag_id ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		if ( $list_id > 0 && $tag_id > 0 ) {
			return McpHelper::error( 'invalid_param', 'Use list_id or tag_id, not both.', array( 'fields' => array( 'list_id', 'tag_id' ) ) );
		}

		$terms = new TermRepository();

		if ( $list_id > 0 ) {
			$term = $terms->get( $list_id );
			if ( ! $term || TermRepository::TYPE_LIST !== ( $term['type'] ?? '' ) ) {
				return McpHelper::error( 'not_found', 'List not found.', array( 'list_id' => $list_id ), false, 404 );
			}
			$term_id = $list_id;
		}

		if ( $tag_id > 0 ) {
			$term = $terms->get( $tag_id );
			if ( ! $term || TermRepository::TYPE_TAG !== ( $term['type'] ?? '' ) ) {
				return McpHelper::error( 'not_found', 'Tag not found.', array( 'tag_id' => $tag_id ), false, 404 );
			}
			$term_id = $tag_id;
		}

		$result = ( new ContactRepository() )->search(
			array(
				'search'   => $search,
				'status'   => $status,
				'term_id'  => $term_id,
				'page'     => $page,
				'per_page' => $per_page,
				'orderby'  => $orderby,
				'order'    => $order,
				'filters'  => $filters,
			)
		);

		$items = array();
		$custom = ! empty( $params['include_custom_fields'] ) ? ( new CustomFieldValues() )->for_contacts( array_map( static fn( array $row ): int => (int) $row['id'], (array) $result['items'] ) ) : array();

		foreach ( (array) $result['items'] as $contact ) {
			$item = self::shape( $contact );

			if ( $custom ) {
				$item['custom_fields'] = $custom[ (int) $contact['id'] ] ?? array();
			}

			$items[] = $item;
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
	 * Get one contact.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function getContact( array $params ) {
		$contact = McpHelper::contact( $params );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$include = array( 'terms', 'custom_fields' );

		if ( array_key_exists( 'include', $params ) ) {
			if ( ! is_array( $params['include'] ) ) {
				return McpHelper::error( 'invalid_param', '"include" must be an array.', array( 'field' => 'include' ) );
			}

			$include = array_values( array_intersect( array( 'terms', 'custom_fields', 'notes' ), array_map( 'strval', $params['include'] ) ) );
		}

		$out = array(
			'contact' => self::shape( $contact ),
			'include' => $include,
		);

		if ( in_array( 'terms', $include, true ) ) {
			$out['terms'] = ( new TermRepository() )->for_contact( (int) $contact['id'] );
		}

		if ( in_array( 'custom_fields', $include, true ) ) {
			$out['custom_fields'] = ( new CustomFieldValues() )->for_contact( (int) $contact['id'] );
		}

		if ( in_array( 'notes', $include, true ) ) {
			$notes = ( new NoteRepository() )->search( (int) $contact['id'], array( 'per_page' => 20 ) );
			$out['notes'] = $notes['items'];
			$out['notes_total'] = (int) $notes['total'];
		}

		return $out;
	}

	/**
	 * Create or update one contact.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function upsertContact( array $params ) {
		$email = McpHelper::string( $params, 'email', '', 191 );
		if ( is_wp_error( $email ) ) {
			return $email;
		}

		$email = strtolower( trim( $email ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return McpHelper::error( 'invalid_param', 'A valid email is required.', array( 'field' => 'email' ) );
		}

		$profile = McpHelper::profile_patch( $params );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}

		$status = null;
		if ( array_key_exists( 'status', $params ) ) {
			$status = McpHelper::string( $params, 'status', '' );
			if ( is_wp_error( $status ) ) {
				return $status;
			}
			$status = McpHelper::writable_status( $status );
			if ( is_wp_error( $status ) ) {
				return $status;
			}
		}

		$custom = array();
		if ( array_key_exists( 'custom_fields', $params ) ) {
			if ( ! is_array( $params['custom_fields'] ) ) {
				return McpHelper::error( 'invalid_param', '"custom_fields" must be an object.', array( 'field' => 'custom_fields' ) );
			}

			$custom = CustomFieldValues::validate( $params['custom_fields'] );
			if ( is_wp_error( $custom ) ) {
				return McpHelper::from_wp_error( $custom, 422 );
			}
		}

		$lists = array();
		$tags  = array();

		if ( array_key_exists( 'lists', $params ) ) {
			$refs = McpHelper::refs( $params['lists'] );
			if ( is_wp_error( $refs ) ) {
				return $refs;
			}
			$lists = McpHelper::resolve_terms( $refs, TermRepository::TYPE_LIST );
			if ( is_wp_error( $lists ) ) {
				return $lists;
			}
			$lists = $lists['ids'];
		}

		if ( array_key_exists( 'tags', $params ) ) {
			$refs = McpHelper::refs( $params['tags'] );
			if ( is_wp_error( $refs ) ) {
				return $refs;
			}
			$tags = McpHelper::resolve_terms( $refs, TermRepository::TYPE_TAG );
			if ( is_wp_error( $tags ) ) {
				return $tags;
			}
			$tags = $tags['ids'];
		}

		$repo     = new ContactRepository();
		$existing = $repo->find_by_email( $email );
		$dry_run  = ! empty( $params['dry_run'] );

		$native = array(
			'first_name' => McpHelper::string( $params, 'first_name', '' ),
			'last_name'  => McpHelper::string( $params, 'last_name', '' ),
			'phone'      => McpHelper::string( $params, 'phone', '' ),
		);

		foreach ( $native as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		$native = array_filter(
			$native,
			static fn( string $value, string $key ): bool => array_key_exists( $key, $params ),
			ARRAY_FILTER_USE_BOTH
		);

		if ( $dry_run ) {
			return array(
				'dry_run' => true,
				'action'  => $existing ? 'update' : 'create',
				'contact' => $existing ? self::shape( $existing ) : array( 'email' => $email, 'status' => $status ?? Status::PENDING ),
				'would_add' => array( 'lists' => $lists, 'tags' => $tags ),
			);
		}

		if ( true !== ( $params['confirm'] ?? false ) ) {
			return McpHelper::error( 'confirm_required', 'Set confirm=true to save contact changes that can start automations.', array( 'field' => 'confirm' ) );
		}

		if ( $existing ) {
			$id = (int) $existing['id'];

			$patch = array_merge( $profile, $native );
			if ( array() !== $patch ) {
				$updated = $repo->update( $id, $patch );
				if ( is_wp_error( $updated ) ) {
					return McpHelper::from_wp_error( $updated, 422 );
				}
			}

			if ( null !== $status ) {
				$changed = $repo->set_status( $id, $status, 'mcp', '', get_current_user_id() );
				if ( is_wp_error( $changed ) ) {
					return McpHelper::from_wp_error( $changed );
				}
			}

			$created = false;
		} else {
			$data = array_merge(
				$profile,
				$native,
				array(
					'email'      => $email,
					'status'     => $status ?? Status::PENDING,
					'source'     => 'mcp',
					'actor_id'   => get_current_user_id(),
					'defer_event' => true,
				)
			);

			$id = $repo->create( $data );
			if ( is_wp_error( $id ) ) {
				return McpHelper::from_wp_error( $id, 422 );
			}

			$created = true;
		}

		if ( $custom ) {
			$saved = ( new CustomFieldValues() )->commit( $id, $custom );
			if ( is_wp_error( $saved ) ) {
				return McpHelper::from_wp_error( $saved, 422 );
			}
		}

		$term_repo = new TermRepository();
		foreach ( array_merge( $lists, $tags ) as $term_id ) {
			$term_repo->attach( $id, (int) $term_id );
		}

		if ( $created ) {
			do_action(
				'nowcrm_contact_created',
				$id,
				array(
					'source' => 'mcp',
					'status' => $status ?? Status::PENDING,
				)
			);
		}

		$contact = $repo->get( $id );

		return array(
			'created' => $created,
			'updated' => ! $created,
			'contact' => $contact ? self::shape( $contact ) : array( 'id' => $id, 'email' => $email ),
			'terms'   => $term_repo->for_contact( $id ),
			'custom_fields' => ( new CustomFieldValues() )->for_contact( $id ),
		);
	}

	/**
	 * Bulk upsert. Each row is independent; one invalid row does not roll back
	 * earlier successful rows.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function bulkUpsertContacts( array $params ) {
		if ( empty( $params['contacts'] ) || ! is_array( $params['contacts'] ) ) {
			return McpHelper::error( 'invalid_param', '"contacts" must be a non-empty array.', array( 'field' => 'contacts' ) );
		}

		if ( count( $params['contacts'] ) > McpHelper::MAX_BULK ) {
			return McpHelper::error( 'invalid_param', sprintf( 'At most %d contacts are allowed.', McpHelper::MAX_BULK ), array( 'field' => 'contacts' ) );
		}

		$dry_run   = ! empty( $params['dry_run'] );
		$confirmed = true === ( $params['confirm'] ?? false );
		if ( ! $dry_run && ! $confirmed ) {
			return McpHelper::error( 'confirm_required', 'Set confirm=true to save contact changes that can start automations.', array( 'field' => 'confirm' ) );
		}

		$results = array();
		$ok      = 0;
		$failed  = 0;

		foreach ( array_values( $params['contacts'] ) as $index => $row ) {
			if ( ! is_array( $row ) ) {
				$results[] = array( 'index' => $index, 'ok' => false, 'error' => 'Row must be an object.' );
				++$failed;
				continue;
			}

			$row['dry_run'] = $dry_run;
			$row['confirm'] = $confirmed;
			$result         = self::upsertContact( $row );

			if ( is_wp_error( $result ) ) {
				$data = $result->get_error_data();
				$results[] = array(
					'index' => $index,
					'email' => (string) ( $row['email'] ?? '' ),
					'ok'    => false,
					'error' => array(
						'code'    => $result->get_error_code(),
						'message' => $result->get_error_message(),
						'details' => is_array( $data ) ? ( $data['details'] ?? $data ) : array(),
					),
				);
				++$failed;
				continue;
			}

			$results[] = array(
				'index' => $index,
				'email' => (string) ( $row['email'] ?? '' ),
				'ok'    => true,
			) + ( $dry_run
				? array_intersect_key( $result, array_flip( array( 'action', 'would_add', 'contact' ) ) )
				: array_intersect_key( $result, array_flip( array( 'created', 'updated', 'contact' ) ) )
			);
			++$ok;
		}

		return array(
			'dry_run' => $dry_run,
			'total'   => count( $results ),
			'ok'      => $ok,
			'failed'  => $failed,
			'items'   => $results,
		);
	}

	/**
	 * Delete one contact.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function deleteContact( array $params ) {
		$contact = McpHelper::contact( $params );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		if ( ! empty( $params['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'contact' => self::shape( $contact ),
				'would_delete' => true,
			);
		}

		if ( empty( $params['confirm'] ) || true !== $params['confirm'] ) {
			return McpHelper::error( 'confirm_required', 'Set confirm=true to delete this contact.', array( 'field' => 'confirm' ) );
		}

		$deleted = ( new ContactRepository() )->delete( (int) $contact['id'] );
		if ( is_wp_error( $deleted ) ) {
			return McpHelper::from_wp_error( $deleted, 409 );
		}

		return array(
			'deleted' => true,
			'contact' => array( 'id' => (int) $contact['id'], 'email' => (string) $contact['email'] ),
		);
	}

	/**
	 * Add a note.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function addNote( array $params ) {
		$contact_id = McpHelper::required_id( $params, 'contact_id' );
		if ( is_wp_error( $contact_id ) ) {
			return $contact_id;
		}

		$contact = ( new ContactRepository() )->get( $contact_id );
		if ( ! $contact ) {
			return McpHelper::error( 'not_found', 'Contact not found.', array(), false, 404 );
		}

		$title = McpHelper::string( $params, 'title', '', 255 );
		$body  = McpHelper::string( $params, 'body', '' );
		$kind  = McpHelper::string( $params, 'kind', 'note' );

		foreach ( array( $title, $body, $kind ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		if ( '' === $title || '' === $body ) {
			return McpHelper::error( 'invalid_param', 'title and body are required.', array( 'fields' => array( 'title', 'body' ) ) );
		}

		if ( ! NoteRepository::is_valid_kind( $kind ) ) {
			return McpHelper::error( 'invalid_param', 'Unknown note kind.', array( 'field' => 'kind', 'allowed' => array_keys( NoteRepository::kinds() ) ) );
		}

		$note_id = ( new NoteRepository() )->create(
			$contact_id,
			array(
				'kind'      => $kind,
				'title'     => $title,
				'body'      => $body,
				'author_id' => get_current_user_id(),
			)
		);

		if ( is_wp_error( $note_id ) ) {
			return McpHelper::from_wp_error( $note_id, 422 );
		}

		return array( 'note_id' => (int) $note_id, 'contact_id' => $contact_id );
	}

	/**
	 * Delete a note.
	 *
	 * @param array<string, mixed> $params Tool parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function deleteNote( array $params ) {
		$contact_id = McpHelper::required_id( $params, 'contact_id' );
		$note_id    = McpHelper::required_id( $params, 'note_id' );

		foreach ( array( $contact_id, $note_id ) as $value ) {
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}

		if ( empty( $params['confirm'] ) || true !== $params['confirm'] ) {
			return McpHelper::error( 'confirm_required', 'Set confirm=true to delete this note.', array( 'field' => 'confirm' ) );
		}

		$deleted = ( new NoteRepository() )->delete( $contact_id, $note_id );
		if ( is_wp_error( $deleted ) ) {
			return McpHelper::from_wp_error( $deleted, 404 );
		}

		return array( 'deleted' => true, 'contact_id' => $contact_id, 'note_id' => $note_id );
	}

	/**
	 * Shape a contact for MCP output.
	 *
	 * @param array<string, mixed> $contact Contact row.
	 * @return array<string, mixed>
	 */
	public static function shape( array $contact ): array {
		$fields = array(
			'id',
			'email',
			'first_name',
			'last_name',
			'phone',
			'status',
			'source',
			'created_at',
			'updated_at',
		);

		$out = array();
		foreach ( $fields as $field ) {
			if ( array_key_exists( $field, $contact ) ) {
				$out[ $field ] = $contact[ $field ];
			}
		}

		$out['status_label'] = isset( $contact['status'] ) ? Status::label( (string) $contact['status'] ) : '';

		foreach ( ProfileFields::keys() as $field ) {
			if ( array_key_exists( $field, $contact ) ) {
				$out[ $field ] = $contact[ $field ];
			}
		}

		if ( isset( $contact['terms'] ) ) {
			$out['terms'] = $contact['terms'];
		}

		if ( isset( $contact['aggregate'] ) ) {
			$out['aggregate'] = $contact['aggregate'];
		}

		return $out;
	}
}
