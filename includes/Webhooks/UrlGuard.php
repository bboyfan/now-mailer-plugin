<?php
/**
 * Shared outbound URL validation.
 *
 * Webhook subscriptions and automation HTTP actions must reject credentials,
 * non-HTTP schemes, and plain HTTP to public hosts. The WordPress safe-request
 * layer still rejects private destinations at request time; this guard is the
 * save-time contract.
 *
 * @package NowCRM
 */

namespace NowCRM\Webhooks;

use WP_Error;

defined( 'ABSPATH' ) || exit;

final class UrlGuard {

	public const MAX_URL = 2048;

	/**
	 * Validate an endpoint URL.
	 *
	 * @param string $url Candidate URL.
	 * @return string|WP_Error Normalized URL.
	 */
	public static function validate( string $url ) {
		$url = trim( $url );

		if ( '' === $url || strlen( $url ) > self::MAX_URL ) {
			return new WP_Error( 'nowcrm_webhook_invalid_url', __( '請輸入有效的 Webhook 網址。', 'now-mailer' ) );
		}

		if ( preg_match( '/[\s<>"\']/', $url ) ) {
			return new WP_Error( 'nowcrm_webhook_invalid_url', __( 'Webhook 網址含有不允許的字元。', 'now-mailer' ) );
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return new WP_Error( 'nowcrm_webhook_invalid_url', __( '請輸入完整的 Webhook 網址。', 'now-mailer' ) );
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = strtolower( rtrim( (string) $parts['host'], '.' ) );
		$host   = trim( $host, '[]' );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error( 'nowcrm_webhook_invalid_url', __( 'Webhook 只支援 HTTP 或 HTTPS。', 'now-mailer' ) );
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new WP_Error( 'nowcrm_webhook_invalid_url', __( 'Webhook 網址不可包含帳號密碼。', 'now-mailer' ) );
		}

		if ( isset( $parts['port'] ) && ( (int) $parts['port'] < 1 || (int) $parts['port'] > 65535 ) ) {
			return new WP_Error( 'nowcrm_webhook_invalid_url', __( 'Webhook 連接埠不正確。', 'now-mailer' ) );
		}

		if ( 'http' === $scheme && ! self::is_local_host( $host ) ) {
			return new WP_Error( 'nowcrm_webhook_https_required', __( '外部 Webhook 必須使用 HTTPS；HTTP 只允許本機或私有網路。', 'now-mailer' ) );
		}

		return esc_url_raw( $url, array( 'http', 'https' ) );
	}

	/**
	 * Whether a host is loopback, a reserved local name, or a private address.
	 */
	public static function is_local_host( string $host ): bool {
		if ( in_array( $host, array( 'localhost', '::1' ), true ) ) {
			return true;
		}

		if ( str_ends_with( $host, '.localhost' ) || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.test' ) ) {
			return true;
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$octets = array_map( 'intval', explode( '.', $host ) );
			$first  = $octets[0] ?? -1;
			$second = $octets[1] ?? -1;

			return 10 === $first
				|| 127 === $first
				|| ( 192 === $first && 168 === $second )
				|| ( 172 === $first && $second >= 16 && $second <= 31 )
				|| ( 169 === $first && 254 === $second );
		}

		if ( str_contains( $host, ':' ) ) {
			return str_starts_with( $host, 'fc' )
				|| str_starts_with( $host, 'fd' )
				|| str_starts_with( $host, 'fe80' );
		}

		return false;
	}
}
