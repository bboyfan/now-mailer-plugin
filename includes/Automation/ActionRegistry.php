<?php
/**
 * Automation action catalog and config validation.
 *
 * Stable action keys are the persistence contract. The admin editor is a later
 * phase and must use these keys.
 *
 * @package NowCRM
 */

namespace NowCRM\Automation;

use NowCRM\Companies\CompanyRepository;
use NowCRM\Contacts\CustomFieldDefinitions;
use NowCRM\Contacts\NoteRepository;
use NowCRM\Contacts\ProfileFields;
use NowCRM\Contacts\Status;
use NowCRM\Sequences\SequenceRepository;
use NowCRM\Terms\TermRepository;
use NowCRM\Webhooks\UrlGuard;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class ActionRegistry {

	public const APPLY_LIST     = 'apply_list';
	public const REMOVE_LIST    = 'remove_list';
	public const APPLY_TAG      = 'apply_tag';
	public const REMOVE_TAG     = 'remove_tag';
	public const SET_STATUS     = 'set_status';
	public const APPLY_COMPANY  = 'apply_company';
	public const DETACH_COMPANY = 'detach_company';
	public const ADD_TO_SEQUENCE = 'add_to_sequence';
	public const UPDATE_CONTACT = 'update_contact';
	public const ADD_NOTE = 'add_note';
	public const CANCEL_SEQUENCE = 'cancel_sequence';
	public const OUTGOING_WEBHOOK = 'outgoing_webhook';
	public const CREATE_COUPON = 'create_coupon';
	public const ADD_ORDER_NOTE = 'add_order_note';

	/**
	 * Every implemented action key.
	 *
	 * @return array<string, string>
	 */
	public static function actions(): array {
		return array(
			self::APPLY_LIST     => __( '加入名單', 'now-mailer' ),
			self::REMOVE_LIST    => __( '移除名單', 'now-mailer' ),
			self::APPLY_TAG      => __( '加入標籤', 'now-mailer' ),
			self::REMOVE_TAG     => __( '移除標籤', 'now-mailer' ),
			self::SET_STATUS     => __( '變更聯絡人狀態', 'now-mailer' ),
			self::APPLY_COMPANY  => __( '加入公司', 'now-mailer' ),
			self::DETACH_COMPANY => __( '移除公司', 'now-mailer' ),
			self::ADD_TO_SEQUENCE => __( '加入序列', 'now-mailer' ),
			self::UPDATE_CONTACT => __( '更新聯絡人欄位', 'now-mailer' ),
			self::ADD_NOTE       => __( '新增筆記／活動', 'now-mailer' ),
			self::CANCEL_SEQUENCE => __( '取消序列郵件', 'now-mailer' ),
			self::OUTGOING_WEBHOOK => __( '傳送 HTTP 請求', 'now-mailer' ),
			self::CREATE_COUPON  => __( '建立優惠券', 'now-mailer' ),
			self::ADD_ORDER_NOTE => __( '新增訂單備註', 'now-mailer' ),
		);
	}

	/**
	 * Whether an action key is implemented.
	 */
	public static function is_valid( string $key ): bool {
		return isset( self::actions()[ $key ] );
	}

	/**
	 * Term type touched by a term action, or an empty string.
	 */
	public static function term_type( string $key ): string {
		return match ( $key ) {
			self::APPLY_LIST, self::REMOVE_LIST => TermRepository::TYPE_LIST,
			self::APPLY_TAG, self::REMOVE_TAG   => TermRepository::TYPE_TAG,
			default                             => '',
		};
	}

	/**
	 * Validate and normalize one action config.
	 *
	 * A sequence that is not active is valid only when it is in the trusted
	 * set. That set holds references the saved automation already has, so an
	 * edit or a copy does not lose a paused target. A new choice must be
	 * active.
	 *
	 * @param string               $key    Action key.
	 * @param array<string, mixed> $config Raw config.
	 * @param array<int, int>      $trusted_sequence_ids Sequence IDs to keep without the active check.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function normalize_config( string $key, array $config, array $trusted_sequence_ids = array() ) {
		if ( ! self::is_valid( $key ) ) {
			return new WP_Error( 'nowcrm_automation_invalid_action', __( '不支援的自動化動作。', 'now-mailer' ) );
		}

		$type = self::term_type( $key );

		if ( '' !== $type ) {
			$ids = $config['term_ids'] ?? ( $config['term_id'] ?? array() );

			if ( ! is_array( $ids ) ) {
				$ids = array( $ids );
			}

			$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );

			if ( array() === $ids || count( $ids ) > 100 ) {
				return new WP_Error( 'nowcrm_automation_invalid_term', __( '請選擇一個有效的名單或標籤。', 'now-mailer' ) );
			}

			$terms = new TermRepository();

			foreach ( $ids as $term_id ) {
				$term = $terms->get( $term_id );

				if ( ! $term || $type !== $term['type'] ) {
					return new WP_Error( 'nowcrm_automation_invalid_term', __( '名單或標籤不存在或類型不符。', 'now-mailer' ) );
				}
			}

			return array( 'term_ids' => $ids );
		}

		if ( self::SET_STATUS === $key ) {
			$status = sanitize_key( (string) ( $config['status'] ?? '' ) );

			if ( ! Status::is_valid( $status ) ) {
				return new WP_Error( 'nowcrm_automation_invalid_status', __( '聯絡人狀態不正確。', 'now-mailer' ) );
			}

			return array( 'status' => $status );
		}

		if ( self::ADD_TO_SEQUENCE === $key ) {
			$sequence_id = absint( $config['sequence_id'] ?? 0 );
			$sequence    = $sequence_id > 0 ? ( new SequenceRepository() )->get( $sequence_id ) : null;

			if ( ! $sequence ) {
				return new WP_Error( 'nowcrm_automation_invalid_sequence', __( '找不到指定的序列。', 'now-mailer' ) );
			}

			if ( SequenceRepository::STATUS_ACTIVE !== $sequence['status'] && ! in_array( $sequence_id, array_map( 'absint', $trusted_sequence_ids ), true ) ) {
				return new WP_Error( 'nowcrm_automation_invalid_sequence', __( '只有啟用中的序列可以加入聯絡人。', 'now-mailer' ) );
			}

			return array( 'sequence_id' => $sequence_id );
		}

		if ( self::UPDATE_CONTACT === $key ) {
			$fields = $config['fields'] ?? array();

			if ( ! is_array( $fields ) || array() === $fields || count( $fields ) > 50 ) {
				return new WP_Error( 'nowcrm_automation_invalid_fields', __( '請設定至少一個聯絡人欄位。', 'now-mailer' ) );
			}

			$allowed = array_flip( array_merge( array( 'first_name', 'last_name', 'phone' ), ProfileFields::keys() ) );
			$base    = array();
			$custom  = array();

			foreach ( $fields as $field => $value ) {
				$field = sanitize_key( (string) $field );

				if ( '' === $field || ! is_scalar( $value ) ) {
					return new WP_Error( 'nowcrm_automation_invalid_fields', __( '聯絡人欄位格式不正確。', 'now-mailer' ) );
				}

				$value = mb_substr( sanitize_text_field( (string) $value ), 0, 500 );

				if ( isset( $allowed[ $field ] ) ) {
					$base[ $field ] = $value;
					continue;
				}

				if ( CustomFieldDefinitions::get( $field ) ) {
					$custom[ $field ] = $value;
					continue;
				}

				return new WP_Error( 'nowcrm_automation_invalid_fields', __( '包含不存在或不可更新的聯絡人欄位。', 'now-mailer' ) );
			}

			if ( array() === $base && array() === $custom ) {
				return new WP_Error( 'nowcrm_automation_invalid_fields', __( '請設定至少一個聯絡人欄位。', 'now-mailer' ) );
			}

			return array(
				'fields' => $base,
				'custom' => $custom,
			);
		}

		if ( self::ADD_NOTE === $key ) {
			$kind = sanitize_key( (string) ( $config['kind'] ?? NoteRepository::KIND_NOTE ) );

			if ( ! NoteRepository::is_valid_kind( $kind ) ) {
				return new WP_Error( 'nowcrm_automation_invalid_note_kind', __( '筆記類型不正確。', 'now-mailer' ) );
			}

			$title = mb_substr( sanitize_text_field( (string) ( $config['title'] ?? '' ) ), 0, 255 );
			$body  = mb_substr( sanitize_textarea_field( (string) ( $config['body'] ?? '' ) ), 0, 10000 );

			if ( '' === trim( $body ) ) {
				return new WP_Error( 'nowcrm_automation_invalid_note', __( '請輸入筆記內容。', 'now-mailer' ) );
			}

			return array(
				'kind'  => $kind,
				'title' => $title,
				'body'  => $body,
			);
		}

		if ( self::CANCEL_SEQUENCE === $key ) {
			$sequence_id = absint( $config['sequence_id'] ?? 0 );

			if ( $sequence_id <= 0 || ! ( new SequenceRepository() )->get( $sequence_id ) ) {
				return new WP_Error( 'nowcrm_automation_invalid_sequence', __( '找不到指定的序列。', 'now-mailer' ) );
			}

			return array( 'sequence_id' => $sequence_id );
		}

		if ( self::OUTGOING_WEBHOOK === $key ) {
			$url = UrlGuard::validate( (string) ( $config['url'] ?? '' ) );

			if ( is_wp_error( $url ) ) {
				return $url;
			}

			$method = strtoupper( sanitize_key( (string) ( $config['method'] ?? 'POST' ) ) );
			$method = in_array( $method, array( 'GET', 'POST' ), true ) ? $method : 'POST';
			$format = sanitize_key( (string) ( $config['format'] ?? 'json' ) );
			$format = in_array( $format, array( 'json', 'form' ), true ) ? $format : 'json';

			$headers = array();

			foreach ( (array) ( $config['headers'] ?? array() ) as $name => $value ) {
				$name = trim( (string) $name );

				if ( '' === $name || ! is_scalar( $value ) || count( $headers ) >= 20 ) {
					continue;
				}

				if ( ! preg_match( '/^[A-Za-z0-9-]+$/', $name ) || in_array( strtolower( $name ), array( 'host', 'content-length', 'connection', 'transfer-encoding' ), true ) ) {
					return new WP_Error( 'nowcrm_automation_invalid_headers', __( 'HTTP 標頭名稱不正確或不可覆寫。', 'now-mailer' ) );
				}

				$value = str_replace( array( "\r", "\n" ), '', (string) $value );
				$headers[ $name ] = mb_substr( $value, 0, 500 );
			}

			$payload = array();

			foreach ( (array) ( $config['payload'] ?? array() ) as $name => $value ) {
				if ( ! is_scalar( $value ) || count( $payload ) >= 50 ) {
					continue;
				}

				$name = trim( (string) $name );

				if ( '' === $name || ! preg_match( '/^[A-Za-z0-9_.-]+$/', $name ) ) {
					return new WP_Error( 'nowcrm_automation_invalid_payload', __( 'HTTP 資料欄位名稱不正確。', 'now-mailer' ) );
				}

				$payload[ $name ] = mb_substr( (string) $value, 0, 2000 );
			}

			return array(
				'url'     => $url,
				'method'  => $method,
				'format'  => $format,
				'headers' => $headers,
				'payload' => $payload,
			);
		}

		if ( self::CREATE_COUPON === $key ) {
			if ( ! class_exists( '\WC_Coupon' ) || ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
				return new WP_Error( 'nowcrm_automation_woocommerce', __( 'WooCommerce 未啟用，無法建立優惠券。', 'now-mailer' ) );
			}

			$type = sanitize_key( (string) ( $config['discount_type'] ?? 'percent' ) );
			$type = in_array( $type, array( 'percent', 'fixed_cart' ), true ) ? $type : 'percent';
			$amount = (float) ( $config['amount'] ?? 0 );

			if ( $amount <= 0 || ( 'percent' === $type && $amount > 100 ) ) {
				return new WP_Error( 'nowcrm_automation_invalid_coupon', __( '優惠券折扣金額不正確。', 'now-mailer' ) );
			}

			$prefix = preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( (string) ( $config['prefix'] ?? 'NOW' ) ) );
			$prefix = mb_substr( (string) $prefix, 0, 20 );

			if ( '' === $prefix ) {
				$prefix = 'NOW';
			}

			$expiry_days = max( 0, min( 3650, (int) ( $config['expiry_days'] ?? 0 ) ) );
			$usage_limit = max( 0, min( 100000, (int) ( $config['usage_limit'] ?? 0 ) ) );
			$products    = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $config['product_ids'] ?? array() ) ) ) ) );
			$categories  = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $config['category_ids'] ?? array() ) ) ) ) );

			if ( count( $products ) > 100 || count( $categories ) > 100 ) {
				return new WP_Error( 'nowcrm_automation_invalid_coupon', __( '優惠券適用範圍超過上限。', 'now-mailer' ) );
			}

			return array(
				'discount_type' => $type,
				'amount'        => $amount,
				'prefix'        => $prefix,
				'expiry_days'   => $expiry_days,
				'usage_limit'   => $usage_limit,
				'restrict_email' => ! empty( $config['restrict_email'] ),
				'product_ids'   => $products,
				'category_ids'  => $categories,
			);
		}

		if ( self::ADD_ORDER_NOTE === $key ) {
			$note = mb_substr( sanitize_textarea_field( (string) ( $config['note'] ?? '' ) ), 0, 5000 );

			if ( '' === trim( $note ) ) {
				return new WP_Error( 'nowcrm_automation_invalid_order_note', __( '請輸入訂單備註內容。', 'now-mailer' ) );
			}

			return array( 'note' => $note );
		}

		if ( ! in_array( $key, array( self::APPLY_COMPANY, self::DETACH_COMPANY ), true ) ) {
			return new WP_Error( 'nowcrm_automation_invalid_action', __( '不支援的自動化動作。', 'now-mailer' ) );
		}

		$company_id = absint( $config['company_id'] ?? 0 );

		if ( $company_id <= 0 || ! ( new CompanyRepository() )->get( $company_id ) ) {
			return new WP_Error( 'nowcrm_automation_invalid_company', __( '找不到指定的公司。', 'now-mailer' ) );
		}

		return array( 'company_id' => $company_id );
	}
}
