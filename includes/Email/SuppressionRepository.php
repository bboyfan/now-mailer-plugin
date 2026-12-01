<?php
/**
 * Global email suppression list. Status alone is not enough: a hard bounce or
 * complaint must block an address even when no contact row exists yet.
 *
 * @package NowCRM
 */

namespace NowCRM\Email;

use NowCRM\Support\Schema;

defined( 'ABSPATH' ) || exit;

final class SuppressionRepository {

	public const REASON_UNSUBSCRIBED = 'unsubscribed';
	public const REASON_BOUNCED      = 'bounced';
	public const REASON_COMPLAINED   = 'complained';
	public const REASON_MANUAL       = 'manual';

	/**
	 * Normalize an address the same way contacts do.
	 */
	public function normalize( string $email ): string {
		return mb_strtolower( trim( $email ), 'UTF-8' );
	}

	/**
	 * Add or refresh a suppression entry.
	 *
	 * @param string $email      Address.
	 * @param string $reason     unsubscribed|bounced|complained|manual.
	 * @param string $source     Where the suppression came from.
	 * @param int|null $contact_id Optional contact.
	 */
	public function add( string $email, string $reason, string $source = '', ?int $contact_id = null ): bool {
		global $wpdb;

		$normalized = $this->normalize( $email );

		if ( '' === $normalized || ! is_email( $normalized ) ) {
			return false;
		}

		$now   = gmdate( 'Y-m-d H:i:s' );
		$table = Schema::table( 'suppressions' );

		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (email_normalized, reason, source, contact_id, created_at, updated_at)
				VALUES (%s, %s, %s, NULLIF(%d, 0), %s, %s)
				ON DUPLICATE KEY UPDATE
					reason = VALUES(reason),
					source = VALUES(source),
					contact_id = COALESCE(VALUES(contact_id), contact_id),
					updated_at = VALUES(updated_at)',
				$table,
				$normalized,
				substr( sanitize_key( $reason ), 0, 30 ),
				substr( sanitize_text_field( $source ), 0, 191 ),
				$contact_id ? absint( $contact_id ) : 0,
				$now,
				$now
			)
		);

		return false !== $inserted;
	}

	/**
	 * Remove a suppression. Only used for explicit operator corrections.
	 */
	public function remove( string $email ): bool {
		global $wpdb;

		return (bool) $wpdb->delete(
			Schema::table( 'suppressions' ),
			array( 'email_normalized' => $this->normalize( $email ) ),
			array( '%s' )
		);
	}

	/**
	 * Whether the address may not receive marketing mail.
	 */
	public function is_suppressed( string $email ): bool {
		global $wpdb;

		$table = Schema::table( 'suppressions' );
		$found = $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE email_normalized = %s', $table, $this->normalize( $email ) )
		);

		return null !== $found;
	}

	/**
	 * Fetch one entry.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( string $email ): ?array {
		global $wpdb;

		$table = Schema::table( 'suppressions' );

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE email_normalized = %s', $table, $this->normalize( $email ) ),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * Recent entries.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function recent( int $limit = 100 ): array {
		global $wpdb;

		$table = Schema::table( 'suppressions' );
		$limit = max( 1, min( 500, $limit ) );

		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY updated_at DESC LIMIT %d', $table, $limit ),
			ARRAY_A
		);
	}

	/**
	 * Count by reason.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		global $wpdb;

		$table = Schema::table( 'suppressions' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT reason, COUNT(*) AS total FROM %i GROUP BY reason', $table ), ARRAY_A );

		$counts = array();

		foreach ( $rows as $row ) {
			$counts[ (string) $row['reason'] ] = (int) $row['total'];
		}

		return $counts;
	}
}
