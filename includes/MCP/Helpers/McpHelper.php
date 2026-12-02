<?php
/**
 * Shared MCP validation, error, permission, and formatting helpers.
 *
 * Tools return arrays for success and WP_Error for failure. The MCP Adapter
 * turns the latter into a protocol error; no tool leaks SQL, stack traces, or
 * credentials in a message.
 *
 * @package NowCRM
 */

namespace NowCRM\MCP\Helpers;

use NowCRM\Campaign\Campaigns;
use NowCRM\Contacts\ContactRepository;
use NowCRM\Contacts\ProfileFields;
use NowCRM\MCP\McpSettings;
use NowCRM\Support\Capabilities;
use NowCRM\Terms\TermRepository;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class McpHelper {

	public const SCHEMA_VERSION = '1';

	public const MAX_PER_PAGE = 100;

	public const MAX_BULK = 100;

	/**
	 * Structured tool error.
	 *
	 * @param string               $code    Stable machine code.
	 * @param string               $message Human-readable message.
	 * @param array<string, mixed> $details Field, allowed values, and next step.
	 * @param bool                 $retryable Whether retrying may succeed.
	 * @param int                  $status   Suggested HTTP status.
	 */
	public static function error( string $code, string $message, array $details = array(), bool $retryable = false, int $status = 400 ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status'    => $status,
				'retryable' => $retryable,
				'details'   => $details,
			)
		);
	}

	/** Keep the error fields when an MCP adapter forwards only the message. */
	public static function format_error( WP_Error $error ): WP_Error {
		$data    = (array) $error->get_error_data();
		$message = wp_json_encode(
			array(
				'error' => array(
					'code'      => $error->get_error_code(),
					'message'   => $error->get_error_message(),
					'retryable' => ! empty( $data['retryable'] ),
					'details'   => (object) ( $data['details'] ?? array_diff_key( $data, array( 'status' => true, 'retryable' => true ) ) ),
				),
			)
		);

		return false === $message ? $error : new WP_Error( $error->get_error_code(), $message, $error->get_error_data() );
	}

	/**
	 * Add the MCP schema version to a successful result.
	 *
	 * @param array<string, mixed> $result Result payload.
	 * @return array<string, mixed>
	 */
	public static function result( array $result ): array {
		$meta = isset( $result['meta'] ) && is_array( $result['meta'] ) ? $result['meta'] : array();
		$result['meta'] = array_merge( $meta, array( 'schema_version' => self::SCHEMA_VERSION ) );

		return $result;
	}

	/**
	 * Current user may manage contacts and campaigns.
	 */
	public static function can_manage_contacts(): bool {
		return Capabilities::can_manage_contacts();
	}

	/**
	 * Current user may read CRM data through MCP.
	 */
	public static function can_read(): bool {
		return Capabilities::can_manage_contacts() || Capabilities::can_manage_settings();
	}

	/**
	 * Current user may use write tools.
	 */
	public static function can_write(): bool {
		return McpSettings::writes_allowed() && self::can_manage_contacts();
	}

	/**
	 * Permission callback for read-only tools.
	 */
	public static function permission_read(): bool {
		return McpSettings::enabled() && self::can_read();
	}

	/**
	 * Permission callback for contact/term/campaign/automation/sequence writes.
	 */
	public static function permission_write(): bool {
		return self::can_write();
	}

	/**
	 * Read an integer parameter.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @param string               $key    Key.
	 * @param int                  $default Default.
	 * @param int                  $minimum Minimum.
	 * @return int|WP_Error
	 */
	public static function integer( array $params, string $key, int $default = 0, int $minimum = 0 ) {
		if ( ! array_key_exists( $key, $params ) || '' === $params[ $key ] || null === $params[ $key ] ) {
			return $default;
		}

		if ( ! is_scalar( $params[ $key ] ) || ! is_numeric( $params[ $key ] ) ) {
			return self::error( 'invalid_param', sprintf( '"%s" must be an integer.', $key ), array( 'field' => $key ) );
		}

		return max( $minimum, (int) $params[ $key ] );
	}

	/**
	 * Read a positive required integer.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @param string               $key    Key.
	 * @return int|WP_Error
	 */
	public static function required_id( array $params, string $key = 'id' ) {
		$id = self::integer( $params, $key, 0, 0 );

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		if ( $id < 1 ) {
			return self::error( 'invalid_param', sprintf( '"%s" is required.', $key ), array( 'field' => $key ) );
		}

		return $id;
	}

	/**
	 * Read a bounded page size.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @param int                  $default Default.
	 * @return int|WP_Error
	 */
	public static function per_page( array $params, int $default = 20 ) {
		$value = self::integer( $params, 'per_page', $default, 1 );

		if ( is_wp_error( $value ) ) {
			return $value;
		}

		return min( self::MAX_PER_PAGE, $value );
	}

	/**
	 * Read a string parameter.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @param string               $key    Key.
	 * @param string               $default Default.
	 * @param int                  $max_length Maximum length; 0 disables the cap.
	 * @return string|WP_Error
	 */
	public static function string( array $params, string $key, string $default = '', int $max_length = 0 ) {
		if ( ! array_key_exists( $key, $params ) || null === $params[ $key ] ) {
			return $default;
		}

		if ( ! is_scalar( $params[ $key ] ) ) {
			return self::error( 'invalid_param', sprintf( '"%s" must be a string.', $key ), array( 'field' => $key ) );
		}

		$value = trim( (string) $params[ $key ] );

		if ( $max_length > 0 && mb_strlen( $value, 'UTF-8' ) > $max_length ) {
			return self::error( 'invalid_param', sprintf( '"%s" is too long.', $key ), array( 'field' => $key, 'max_length' => $max_length ) );
		}

		return $value;
	}

	/**
	 * Normalize an array of scalar IDs or references.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $max   Maximum number of entries.
	 * @return array<int, int|string>|WP_Error
	 */
	public static function refs( $value, int $max = self::MAX_BULK ) {
		if ( ! is_array( $value ) ) {
			return self::error( 'invalid_param', 'Expected an array of references.' );
		}

		$refs = array();

		foreach ( $value as $ref ) {
			if ( ! is_scalar( $ref ) ) {
				return self::error( 'invalid_param', 'Every reference must be an integer, slug, or name.' );
			}

			$ref = trim( (string) $ref );

			if ( '' !== $ref ) {
				$refs[ strtolower( $ref ) ] = ctype_digit( $ref ) ? (int) $ref : $ref;
			}
		}

		if ( count( $refs ) > $max ) {
			return self::error( 'invalid_param', sprintf( 'At most %d references are allowed.', $max ) );
		}

		return array_values( $refs );
	}

	/**
	 * Resolve list/tag references to existing IDs. Never creates a term.
	 *
	 * @param array<int, int|string> $refs References.
	 * @param string                 $type list or tag.
	 * @return array{ids: int[], unknown: array<int, int|string>}|WP_Error
	 */
	public static function resolve_terms( array $refs, string $type ) {
		$repo = new TermRepository();
		$ids  = array();
		$miss = array();

		foreach ( $refs as $ref ) {
			$row = is_int( $ref )
				? $repo->get( $ref )
				: ( $repo->find_by_slug( $type, (string) $ref ) ?: null );

			if ( ! $row ) {
				foreach ( $repo->all( $type ) as $candidate ) {
					if ( strtolower( (string) $candidate['name'] ) === strtolower( (string) $ref ) || (string) $candidate['slug'] === (string) $ref ) {
						$row = $candidate;
						break;
					}
				}
			}

			if ( ! $row || (string) ( $row['type'] ?? '' ) !== $type ) {
				$miss[] = $ref;
				continue;
			}

			$ids[] = (int) $row['id'];
		}

		if ( array() !== $miss ) {
			return self::error(
				'not_found',
				sprintf( 'Unknown %s reference.', $type ),
				array( 'references' => $miss, 'type' => $type ),
				false,
				404
			);
		}

		return array(
			'ids'     => array_values( array_unique( $ids ) ),
			'unknown' => array(),
		);
	}

	/**
	 * Find a contact by ID or email.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function contact( array $params ) {
		$repo = new ContactRepository();
		$id   = self::integer( $params, 'id', 0, 0 );

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		if ( $id > 0 ) {
			$contact = $repo->get( $id );
		} else {
			$email = self::string( $params, 'email', '' );

			if ( is_wp_error( $email ) ) {
				return $email;
			}

			$contact = '' !== $email ? $repo->find_by_email( $email ) : null;
		}

		if ( ! $contact ) {
			return self::error( 'not_found', 'Contact not found.', array(), false, 404 );
		}

		return $contact;
	}

	/**
	 * Whitelisted profile fields from a params patch.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function profile_patch( array $params ) {
		$input = array();

		foreach ( ProfileFields::keys() as $key ) {
			if ( array_key_exists( $key, $params ) ) {
				$input[ $key ] = $params[ $key ];
			}
		}

		return ProfileFields::normalize( $input );
	}

	/**
	 * Contact statuses an MCP client may set.
	 *
	 * `subscribed` is deliberately excluded: consent must come from the
	 * existing double opt-in or form flow, not from an AI tool.
	 *
	 * @return string[]
	 */
	public static function writable_statuses(): array {
		return array( 'pending', 'unsubscribed' );
	}

	/**
	 * Validate a status supplied to an MCP write tool.
	 *
	 * @param string $status Raw status.
	 * @return string|WP_Error
	 */
	public static function writable_status( string $status ) {
		if ( ! in_array( $status, self::writable_statuses(), true ) ) {
			return self::error(
				'invalid_param',
				'MCP cannot set this contact status.',
				array(
					'allowed' => self::writable_statuses(),
					'next_step' => 'Use the WordPress admin or the consent flow to subscribe a contact.',
				)
			);
		}

		return $status;
	}

	/**
	 * Parse an ISO 8601 date or a site-local date without losing its offset.
	 *
	 * @return \DateTimeImmutable|WP_Error
	 */
	public static function schedule_datetime( string $value, string $field ) {
		$zone = wp_timezone();
		foreach ( array( '!Y-m-d\TH:i:sP', '!Y-m-d\TH:iP', '!Y-m-d\TH:i', '!Y-m-d\TH:i:s', '!Y-m-d H:i:s', '!Y-m-d H:i' ) as $format ) {
			try {
				$date = \DateTimeImmutable::createFromFormat( $format, $value, $zone );
			} catch ( \ValueError ) {
				break;
			}
			$errors = \DateTimeImmutable::getLastErrors();
			if ( $date && false === $errors ) {
				// PHP normalizes local times that do not exist during a DST change.
				if ( ! str_ends_with( $format, 'P' ) && $value !== $date->format( substr( $format, 1 ) ) ) {
					continue;
				}
				return $date;
			}
		}

		return self::error( 'invalid_param', 'Date must be ISO 8601 or YYYY-MM-DD HH:MM.', array( 'field' => $field ) );
	}

	/**
	 * ISO 8601 timestamp with the site offset.
	 */
	public static function now(): string {
		return wp_date( 'c' );
	}

	/**
	 * Ensure a campaign exists and the current user can edit it.
	 *
	 * @param int $id Campaign ID.
	 * @return \WP_Post|WP_Error
	 */
	public static function campaign( int $id ) {
		$post = Campaigns::get( $id );

		if ( ! $post ) {
			return self::error( 'not_found', 'Campaign not found.', array(), false, 404 );
		}

		if ( ! Campaigns::can_edit( $id ) ) {
			return self::error( 'forbidden', 'You cannot edit this campaign.', array(), false, 403 );
		}

		return $post;
	}

	/**
	 * Convert a WP_Error from an existing service into a tool error.
	 *
	 * @param WP_Error $error Service error.
	 * @param int      $status Fallback status.
	 * @return WP_Error
	 */
	public static function from_wp_error( WP_Error $error, int $status = 400 ): WP_Error {
		$data = $error->get_error_data();

		if ( is_array( $data ) && isset( $data['status'] ) ) {
			$status = (int) $data['status'];
		}

		return self::error(
			$error->get_error_code(),
			$error->get_error_message(),
			is_array( $data ) ? $data : array(),
			false,
			$status
		);
	}
}
