<?php
/**
 * Order ↔ contact links. One row per WooCommerce order, ever.
 *
 * @package NowCRM
 */

namespace NowCRM\Orders;

use NowCRM\Support\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class OrderLinkRepository {

	/**
	 * Insert or update the link of an order. Idempotent by the order_id unique key.
	 *
	 * @param array<string, mixed> $data order_id, contact_id, billing_email, status, total, net_total, currency, is_counted, marketing_optin, date_created, date_paid, date_completed, attribution.
	 * @return bool|WP_Error
	 */
	public function upsert( array $data ) {
		global $wpdb;

		$order_id   = absint( $data['order_id'] ?? 0 );
		$contact_id = absint( $data['contact_id'] ?? 0 );

		if ( $order_id <= 0 || $contact_id <= 0 ) {
			return new WP_Error( 'nowcrm_invalid_link', __( '訂單與聯絡人關聯資料不完整。', 'now-mailer' ) );
		}

		$table = Schema::table( 'order_links' );

		$optin  = $data['marketing_optin'] ?? null;
		$dates  = array(
			'date_created'   => $data['date_created'] ?? null,
			'date_paid'      => $data['date_paid'] ?? null,
			'date_completed' => $data['date_completed'] ?? null,
		);

		$attribution     = isset( $data['attribution'] ) && is_array( $data['attribution'] ) ? $data['attribution'] : array();
		$attr_source     = substr( (string) ( $attribution['source_type'] ?? '' ), 0, 20 );
		$attr_source_id  = absint( $attribution['source_id'] ?? 0 );
		$attr_step       = substr( (string) ( $attribution['step'] ?? '' ), 0, 64 );
		$attr_job_id     = absint( $attribution['job_id'] ?? 0 );
		$attr_run_id     = absint( $attribution['run_id'] ?? 0 );
		$attr_model      = substr( (string) ( $attribution['model'] ?? '' ), 0, 20 );
		$attr_clicked    = (string) ( $attribution['clicked_at'] ?? '' );
		$attr_attributed = (string) ( $attribution['attributed_at'] ?? '' );
		$attr_window     = max( 0, min( 65535, (int) ( $attribution['window_days'] ?? 0 ) ) );

		// Missing dates and consent must be stored as SQL NULL: binding null or ''
		// through %s produces a zero date, which MySQL in strict mode rejects.
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i
				(order_id, contact_id, billing_email, status, total, net_total, currency, is_counted, marketing_optin, date_created, date_paid, date_completed, synced_at, sync_version,
				 attribution_source, attribution_source_id, attribution_step, attribution_job_id, attribution_run_id, attribution_model, attribution_clicked_at, attribution_attributed_at, attribution_window_days)
				VALUES (%d, %d, %s, %s, %f, %f, %s, %d, CASE WHEN %d = 1 THEN %d ELSE NULL END, NULLIF(%s, \'\'), NULLIF(%s, \'\'), NULLIF(%s, \'\'), %s, 1,
				 %s, NULLIF(%d, 0), %s, NULLIF(%d, 0), NULLIF(%d, 0), %s, NULLIF(%s, \'\'), NULLIF(%s, \'\'), %d)
				ON DUPLICATE KEY UPDATE
					contact_id = VALUES(contact_id),
					billing_email = VALUES(billing_email),
					status = VALUES(status),
					total = VALUES(total),
					net_total = VALUES(net_total),
					currency = VALUES(currency),
					is_counted = VALUES(is_counted),
					marketing_optin = VALUES(marketing_optin),
					date_created = VALUES(date_created),
					date_paid = VALUES(date_paid),
					date_completed = VALUES(date_completed),
					synced_at = VALUES(synced_at),
					sync_version = sync_version + 1,
					attribution_source = IF(VALUES(attribution_source) = \'\', attribution_source, VALUES(attribution_source)),
					attribution_source_id = IF(VALUES(attribution_source) = \'\', attribution_source_id, VALUES(attribution_source_id)),
					attribution_step = IF(VALUES(attribution_source) = \'\', attribution_step, VALUES(attribution_step)),
					attribution_job_id = IF(VALUES(attribution_source) = \'\', attribution_job_id, VALUES(attribution_job_id)),
					attribution_run_id = IF(VALUES(attribution_source) = \'\', attribution_run_id, VALUES(attribution_run_id)),
					attribution_model = IF(VALUES(attribution_source) = \'\', attribution_model, VALUES(attribution_model)),
					attribution_clicked_at = IF(VALUES(attribution_source) = \'\', attribution_clicked_at, VALUES(attribution_clicked_at)),
					attribution_attributed_at = IF(VALUES(attribution_source) = \'\', attribution_attributed_at, VALUES(attribution_attributed_at)),
					attribution_window_days = IF(VALUES(attribution_source) = \'\', attribution_window_days, VALUES(attribution_window_days))',
				$table,
				$order_id,
				$contact_id,
				substr( (string) ( $data['billing_email'] ?? '' ), 0, 191 ),
				substr( (string) ( $data['status'] ?? '' ), 0, 50 ),
				(float) ( $data['total'] ?? 0 ),
				(float) ( $data['net_total'] ?? 0 ),
				substr( (string) ( $data['currency'] ?? '' ), 0, 3 ),
				! empty( $data['is_counted'] ) ? 1 : 0,
				null !== $optin ? 1 : 0,
				null !== $optin ? (int) $optin : 0,
				$dates['date_created'] ? (string) $dates['date_created'] : '',
				$dates['date_paid'] ? (string) $dates['date_paid'] : '',
				$dates['date_completed'] ? (string) $dates['date_completed'] : '',
				gmdate( 'Y-m-d H:i:s' ),
				$attr_source,
				$attr_source_id,
				$attr_step,
				$attr_job_id,
				$attr_run_id,
				$attr_model,
				$attr_clicked,
				$attr_attributed,
				$attr_window
			)
		);

		if ( false === $result ) {
			return new WP_Error( 'nowcrm_db_error', $wpdb->last_error ?: __( '無法寫入訂單關聯。', 'now-mailer' ) );
		}

		return true;
	}

	/**
	 * Link of one order.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find_by_order( int $order_id ): ?array {
		global $wpdb;

		$table = Schema::table( 'order_links' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d', $table, $order_id ), ARRAY_A );

		return $row ? $this->cast( $row ) : null;
	}

	/**
	 * Orders of one contact, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function links_for_contact( int $contact_id, int $limit = 50 ): array {
		global $wpdb;

		$limit = max( 1, min( 200, $limit ) );
		$table = Schema::table( 'order_links' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE contact_id = %d ORDER BY date_created DESC, order_id DESC LIMIT %d',
				$table,
				$contact_id,
				$limit
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * Remove the link of an order (permanent deletion path).
	 */
	public function delete_by_order( int $order_id ): bool {
		global $wpdb;

		return (bool) $wpdb->delete( Schema::table( 'order_links' ), array( 'order_id' => $order_id ), array( '%d' ) );
	}

	/**
	 * Count all links, optionally only counted ones.
	 */
	public function count( bool $counted_only = false ): int {
		global $wpdb;

		$table = Schema::table( 'order_links' );

		if ( $counted_only ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_counted = 1', $table ) );
		}

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}

	/**
	 * Number of distinct contacts that have at least one counted order.
	 */
	public function count_customers(): int {
		global $wpdb;

		$table = Schema::table( 'order_links' );

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT contact_id) FROM %i WHERE is_counted = 1', $table ) );
	}

	/**
	 * Sum of counted net totals.
	 */
	public function total_spent(): float {
		global $wpdb;

		$table = Schema::table( 'order_links' );

		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(net_total), 0) FROM %i WHERE is_counted = 1', $table ) );
	}

	/**
	 * Cast numeric columns.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		$row['id']              = (int) $row['id'];
		$row['order_id']        = (int) $row['order_id'];
		$row['contact_id']      = (int) $row['contact_id'];
		$row['total']           = (float) $row['total'];
		$row['net_total']       = (float) $row['net_total'];
		$row['is_counted']      = (int) $row['is_counted'];
		$row['sync_version']    = (int) $row['sync_version'];
		$row['marketing_optin'] = null === $row['marketing_optin'] ? null : (int) $row['marketing_optin'];

		$row['attribution_source']       = (string) ( $row['attribution_source'] ?? '' );
		$row['attribution_source_id']    = empty( $row['attribution_source_id'] ) ? null : (int) $row['attribution_source_id'];
		$row['attribution_step']         = (string) ( $row['attribution_step'] ?? '' );
		$row['attribution_job_id']       = empty( $row['attribution_job_id'] ) ? null : (int) $row['attribution_job_id'];
		$row['attribution_run_id']       = empty( $row['attribution_run_id'] ) ? null : (int) $row['attribution_run_id'];
		$row['attribution_model']        = (string) ( $row['attribution_model'] ?? '' );
		$row['attribution_window_days']  = (int) ( $row['attribution_window_days'] ?? 0 );

		foreach ( array( 'date_created', 'date_paid', 'date_completed', 'attribution_clicked_at', 'attribution_attributed_at' ) as $column ) {
			if ( empty( $row[ $column ] ) || str_starts_with( (string) $row[ $column ], '0000-00-00' ) ) {
				$row[ $column ] = null;
			}
		}

		return $row;
	}
}
