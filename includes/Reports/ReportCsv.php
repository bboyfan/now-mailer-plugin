<?php
/**
 * CSV shape for the campaign report table.
 *
 * Cell output reuses the contact exporter's safe_cell(), so a campaign title
 * that starts with a formula character cannot execute inside a spreadsheet.
 * Rates print as percent numbers; an unavailable rate prints as an empty cell.
 *
 * @package NowCRM
 */

namespace NowCRM\Reports;

use NowCRM\Campaign\Campaigns;
use NowCRM\Contacts\CsvExport;

defined( 'ABSPATH' ) || exit;

final class ReportCsv {

	/**
	 * Column labels in export order.
	 *
	 * @return string[]
	 */
	public static function header(): array {
		return array(
			__( '電子報 ID', 'now-mailer' ),
			__( '名稱', 'now-mailer' ),
			__( '狀態', 'now-mailer' ),
			__( '已交付', 'now-mailer' ),
			__( '開信', 'now-mailer' ),
			__( '點擊', 'now-mailer' ),
			__( '退信', 'now-mailer' ),
			__( '投訴', 'now-mailer' ),
			__( '退訂', 'now-mailer' ),
			__( '開信率 (%)', 'now-mailer' ),
			__( '點擊率 (%)', 'now-mailer' ),
			__( '退信率 (%)', 'now-mailer' ),
			__( '投訴率 (%)', 'now-mailer' ),
			__( '退訂率 (%)', 'now-mailer' ),
			__( '歸因訂單', 'now-mailer' ),
			__( '歸因營收', 'now-mailer' ),
		);
	}

	/**
	 * One safe CSV row.
	 *
	 * @param array<string, mixed> $row Campaign row from ReportService.
	 * @return string[]
	 */
	public static function row( array $row ): array {
		$cells = array(
			(int) ( $row['campaign_id'] ?? 0 ),
			(string) ( $row['name'] ?? '' ),
			Campaigns::status_label( (string) ( $row['status'] ?? '' ) ),
			(int) ( $row['accepted'] ?? 0 ),
			(int) ( $row['opens'] ?? 0 ),
			(int) ( $row['clicks'] ?? 0 ),
			(int) ( $row['bounces'] ?? 0 ),
			(int) ( $row['complaints'] ?? 0 ),
			(int) ( $row['unsubscribes'] ?? 0 ),
			self::percent( $row['open_rate'] ?? null ),
			self::percent( $row['click_rate'] ?? null ),
			self::percent( $row['bounce_rate'] ?? null ),
			self::percent( $row['complaint_rate'] ?? null ),
			self::percent( $row['unsubscribe_rate'] ?? null ),
			(int) ( $row['attributed_orders'] ?? 0 ),
			self::revenue( $row['attributed_revenue'] ?? array() ),
		);

		return array_map( array( CsvExport::class, 'safe_cell' ), $cells );
	}

	/**
	 * Export filename for the range.
	 */
	public static function filename( DateRange $range ): string {
		return 'nowcrm-report-' . $range->from . '-' . $range->to . '.csv';
	}

	/**
	 * Percent cell. A null rate means the denominator was zero.
	 *
	 * @param mixed $rate Rate between 0 and 1, or null.
	 */
	private static function percent( $rate ): string {
		if ( null === $rate || ! is_numeric( $rate ) ) {
			return '';
		}

		return number_format( (float) $rate * 100, 2, '.', '' );
	}

	/**
	 * Stable one-cell revenue encoding: `EUR:25.00;TWD:150.00`.
	 *
	 * Sorted by currency so the same data always exports the same text.
	 * Amounts are never summed across currencies; an empty map is an empty
	 * cell.
	 *
	 * @param mixed $revenue Currency => amount map.
	 */
	private static function revenue( $revenue ): string {
		if ( ! is_array( $revenue ) || array() === $revenue ) {
			return '';
		}

		ksort( $revenue );

		$parts = array();

		foreach ( $revenue as $currency => $amount ) {
			if ( ! is_numeric( $amount ) ) {
				continue;
			}

			$parts[] = (string) $currency . ':' . number_format( (float) $amount, 2, '.', '' );
		}

		return implode( ';', $parts );
	}
}
