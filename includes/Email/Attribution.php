<?php
/**
 * Last-click order attribution from tracked email links.
 *
 * A click on a first-party link stores a signed, PII-free cookie. Checkout
 * copies the verified source onto the order meta once; order sync projects it
 * onto the order link so reports can group revenue without a second engine.
 *
 * @package NowCRM
 */

namespace NowCRM\Email;

use NowCRM\Contacts\ContactRepository;
use NowCRM\Support\Settings;
use NowCRM\Woo\OrderSync;
use WC_Order;

defined( 'ABSPATH' ) || exit;

final class Attribution {

	public const COOKIE = 'nowcrm_attribution';

	public const META = '_nowcrm_attribution';

	public const DEFAULT_WINDOW_DAYS = 14;

	public const MODEL = 'last_click';

	/**
	 * Job kinds that may attribute an order.
	 *
	 * @var string[]
	 */
	private const KINDS = array( 'campaign', 'sequence', 'automation' );

	/**
	 * Attribution cookie name scoped to the current site.
	 *
	 * Single-site installs keep the historical name. On a network, a suffix
	 * prevents one site's cookie from being overwritten or replayed on another
	 * even when the network shares a cookie path and WordPress salts.
	 */
	public static function cookie_name(): string {
		return is_multisite()
			? self::COOKIE . '_' . (int) get_current_blog_id()
			: self::COOKIE;
	}

	/**
	 * Register checkout hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_checkout_create_order', array( $this, 'on_checkout_create_order' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_store_api_order_processed' ), 10, 1 );
	}

	/**
	 * Attribution window in days, clamped to the supported range.
	 */
	public function window_days(): int {
		$days = (int) Settings::get( 'attribution_window_days', self::DEFAULT_WINDOW_DAYS );

		return max( 1, min( 90, $days ) );
	}

	/**
	 * Build an attribution source from a stored job, or null when ineligible.
	 *
	 * @param array<string, mixed> $job Job row.
	 * @return array<string, mixed>|null
	 */
	public function source_from_job( array $job ): ?array {
		$kind = (string) ( $job['kind'] ?? '' );

		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return null;
		}

		if ( 'accepted' !== (string) ( $job['status'] ?? '' ) ) {
			return null;
		}

		if ( 'automation' === $kind && (int) ( $job['cart_id'] ?? 0 ) > 0 ) {
			return null;
		}

		$payload     = isset( $job['payload'] ) && is_array( $job['payload'] ) ? $job['payload'] : array();
		$source_id   = 0;
		$step        = '';
		$run_id      = 0;

		if ( 'campaign' === $kind ) {
			$source_id = (int) ( $job['campaign_id'] ?? 0 );
		} elseif ( 'sequence' === $kind ) {
			$source_id = (int) ( $payload['sequence_id'] ?? 0 );
			$step      = (string) ( $payload['step_uuid'] ?? '' );
		} else {
			$source_id = (int) ( $payload['automation_id'] ?? 0 );
			$step      = (string) ( $payload['step_id'] ?? '' );
			$run_id    = (int) ( $payload['run_id'] ?? 0 );
		}

		if ( $source_id <= 0 ) {
			return null;
		}

		$job_id = (int) ( $job['id'] ?? 0 );

		if ( $job_id <= 0 ) {
			return null;
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		return array(
			'source_type'   => $kind,
			'source_id'     => $source_id,
			'step'          => substr( $step, 0, 64 ),
			'job_id'        => $job_id,
			'run_id'        => $run_id,
			'model'         => self::MODEL,
			'clicked_at'    => $now,
			'attributed_at' => $now,
			'window_days'   => $this->window_days(),
		);
	}

	/**
	 * Remember a verified click. Safe to call for duplicate clicks: the
	 * event row is already deduplicated elsewhere and the cookie's last click
	 * time still moves forward.
	 *
	 * @param array<string, mixed> $payload Verified tracking token payload.
	 * @param string               $url     Signed destination URL.
	 * @param array<string, mixed>|null $job Already-read job row.
	 */
	public function remember_click( array $payload, string $url, ?array $job = null ): bool {
		$job_id = (int) ( $payload['j'] ?? 0 );
		$tracking = new Tracking();

		if ( $job_id <= 0 || ! $tracking->site_matches( $payload ) || Tracking::is_system_url( $url ) ) {
			return false;
		}

		$job = $job ?? ( new EmailJobRepository() )->get( $job_id );

		if ( ! $job || ! $this->claims_match( $job, $payload ) ) {
			return false;
		}

		$source = $this->source_from_job( $job );

		if ( null === $source || ! $this->attribution_allowed( $job ) ) {
			return false;
		}

		if ( ! $this->is_first_party( $url ) ) {
			return false;
		}

		$clicked = time();
		$days    = $this->window_days();
		$expires = $clicked + $days * DAY_IN_SECONDS;

		$source['clicked_at']  = gmdate( 'Y-m-d H:i:s', $clicked );
		$source['window_days'] = $days;

		$this->set_cookie( $this->issue_token( $source, $clicked ), $expires );

		return true;
	}

	/**
	 * Signed cookie token for one source. Kept public so the click and
	 * checkout paths share the exact same payload.
	 *
	 * @param array<string, mixed> $source     Attribution source.
	 * @param int                  $clicked_at Click timestamp; now when zero.
	 */
	public function issue_token( array $source, int $clicked_at = 0 ): string {
		$clicked = $clicked_at > 0 ? $clicked_at : time();
		$days    = max( 1, min( 90, (int) ( $source['window_days'] ?? $this->window_days() ) ) );

		return ( new Tracking() )->sign(
			array(
				'v'   => 1,
				'b'   => (int) get_current_blog_id(),
				'j'   => (int) ( $source['job_id'] ?? 0 ),
				's'   => (string) ( $source['source_type'] ?? '' ),
				'i'   => (int) ( $source['source_id'] ?? 0 ),
				'st'  => (string) ( $source['step'] ?? '' ),
				'r'   => (int) ( $source['run_id'] ?? 0 ),
				'ts'  => $clicked,
				'exp' => $clicked + $days * DAY_IN_SECONDS,
			)
		);
	}

	/**
	 * Attribution stored on one order, empty when none.
	 *
	 * @return array<string, mixed>
	 */
	public function order_meta( WC_Order $order ): array {
		$meta = $order->get_meta( self::META, true );

		if ( ! is_array( $meta ) || array() === $meta ) {
			return array();
		}

		return $this->normalize_source( $meta );
	}

	/**
	 * Copy the verified cookie source onto the order exactly once.
	 *
	 * @param WC_Order $order Order being created.
	 */
	public function lock_order( WC_Order $order ): bool {
		if ( array() !== $this->order_meta( $order ) ) {
			return false;
		}

		$cookie = $this->source_from_cookie();

		if ( array() === $cookie ) {
			return false;
		}

		$source = $cookie['source'];
		$job    = $cookie['job'];

		if ( ! $this->attribution_allowed( $job ) ) {
			return false;
		}

		$contacts = new ContactRepository();
		$billing  = $contacts->normalize_email( (string) $order->get_billing_email() );
		$recipient = $contacts->normalize_email( (string) $job['recipient'] );

		// Never reroute: the order email and the exact job recipient must be the
		// same address. Neither side is modified here.
		if ( '' === $billing || '' === $recipient || $billing !== $recipient ) {
			return false;
		}

		$source['attributed_at'] = gmdate( 'Y-m-d H:i:s' );

		$order->update_meta_data( self::META, $source );

		if ( $order->get_id() > 0 ) {
			$order->save_meta_data();
		}

		return true;
	}

	/**
	 * Hook: classic checkout order creation.
	 *
	 * @param mixed $order Order object.
	 * @param mixed $data  Posted checkout data (unused).
	 */
	public function on_checkout_create_order( $order, $data = array() ): void {
		if ( $order instanceof WC_Order ) {
			$this->lock_order( $order );
		}
	}

	/**
	 * Hook: Store API checkout finished. The order row exists here, so the
	 * projected link can be refreshed immediately when Woo sync is enabled.
	 *
	 * @param mixed $order Order object.
	 */
	public function on_store_api_order_processed( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( $this->lock_order( $order ) && Settings::bool( 'woo_sync_enabled' ) ) {
			( new OrderSync() )->sync_order( $order );
		}
	}

	/**
	 * Read and verify the attribution cookie.
	 *
	 * @return array{source: array<string, mixed>, job: array<string, mixed>}|array{}
	 */
	private function source_from_cookie(): array {
		$raw = isset( $_COOKIE[ self::cookie_name() ] ) && is_string( $_COOKIE[ self::cookie_name() ] )
			? trim( $_COOKIE[ self::cookie_name() ] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- signed token, verified below.
			: '';

		if ( '' === $raw ) {
			return array();
		}

		$tracking = new Tracking();
		$data     = $tracking->verify( $raw );

		if ( ! is_array( $data ) || 1 !== (int) ( $data['v'] ?? 0 ) || ! $tracking->site_matches( $data ) ) {
			return array();
		}

		$expires = (int) ( $data['exp'] ?? 0 );

		if ( $expires <= time() ) {
			return array();
		}

		$job = ( new EmailJobRepository() )->get( (int) ( $data['j'] ?? 0 ) );

		if ( ! $job ) {
			return array();
		}

		$source = $this->source_from_job( $job );

		if ( null === $source ) {
			return array();
		}

		if ( $source['source_type'] !== (string) ( $data['s'] ?? '' )
			|| $source['source_id'] !== (int) ( $data['i'] ?? 0 )
			|| $source['step'] !== (string) ( $data['st'] ?? '' )
			|| $source['run_id'] !== (int) ( $data['r'] ?? 0 ) ) {
			return array();
		}

		$clicked = (int) ( $data['ts'] ?? 0 );
		$days    = $clicked > 0 ? (int) round( ( $expires - $clicked ) / DAY_IN_SECONDS ) : $this->window_days();

		$source['clicked_at'] = $clicked > 0 ? gmdate( 'Y-m-d H:i:s', $clicked ) : '';
		$source['window_days'] = max( 1, min( 90, $days ) );

		return array(
			'source' => $source,
			'job'    => $job,
		);
	}

	/**
	 * Whether a verified tracking payload names this exact job, recipient and
	 * campaign. Sequence clicks carry no campaign id.
	 *
	 * @param array<string, mixed> $job     Job row.
	 * @param array<string, mixed> $payload Verified tracking token payload.
	 */
	private function claims_match( array $job, array $payload ): bool {
		if ( ! ( new Tracking() )->site_matches( $payload ) ) {
			return false;
		}

		if ( (int) ( $payload['j'] ?? 0 ) !== (int) ( $job['id'] ?? 0 ) ) {
			return false;
		}

		if ( (int) ( $payload['t'] ?? 0 ) !== (int) ( $job['contact_id'] ?? 0 ) ) {
			return false;
		}

		if ( 'campaign' === (string) ( $job['kind'] ?? '' ) && array_key_exists( 'c', $payload )
			&& (int) $payload['c'] !== (int) ( $job['campaign_id'] ?? 0 ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Keep only known source keys with the expected types.
	 *
	 * @param array<string, mixed> $meta Stored source.
	 * @return array<string, mixed>
	 */
	private function normalize_source( array $meta ): array {
		$source_type = (string) ( $meta['source_type'] ?? '' );
		$source_id   = (int) ( $meta['source_id'] ?? 0 );
		$job_id      = (int) ( $meta['job_id'] ?? 0 );

		if ( ! in_array( $source_type, self::KINDS, true ) || $source_id <= 0 || $job_id <= 0 ) {
			return array();
		}

		return array(
			'source_type'   => $source_type,
			'source_id'     => $source_id,
			'step'          => substr( (string) ( $meta['step'] ?? '' ), 0, 64 ),
			'job_id'        => $job_id,
			'run_id'        => (int) ( $meta['run_id'] ?? 0 ),
			'model'         => '' !== (string) ( $meta['model'] ?? '' ) ? (string) $meta['model'] : self::MODEL,
			'clicked_at'    => (string) ( $meta['clicked_at'] ?? '' ),
			'attributed_at' => (string) ( $meta['attributed_at'] ?? '' ),
			'window_days'   => max( 1, min( 90, (int) ( $meta['window_days'] ?? $this->window_days() ) ) ),
		);
	}

	/**
	 * Whether the enabled tracking that produced this click still permits a
	 * new attribution. Campaign/automation use the campaign gate; sequences
	 * use their own gate. Automation jobs also need the enqueue marker so old
	 * jobs cannot gain attribution after tracking is enabled.
	 *
	 * @param array<string, mixed> $job Job row.
	 */
	private function attribution_allowed( array $job ): bool {
		$kind    = (string) ( $job['kind'] ?? '' );
		$payload = isset( $job['payload'] ) && is_array( $job['payload'] ) ? $job['payload'] : array();
		$tracking = isset( $payload['tracking'] ) && is_array( $payload['tracking'] )
			? $payload['tracking']
			: ( isset( $payload['template']['tracking'] ) && is_array( $payload['template']['tracking'] ) ? $payload['template']['tracking'] : array() );

		if ( 'sequence' === $kind ) {
			return Settings::bool( 'sequence_tracking_enabled' ) && ! empty( $tracking['sequence'] );
		}

		if ( 'automation' === $kind ) {
			return Settings::bool( 'campaign_tracking_enabled' ) && ! empty( $tracking['automation'] );
		}

		if ( 'campaign' === $kind ) {
			return Settings::bool( 'campaign_tracking_enabled' ) && ( ! array_key_exists( 'click', $tracking ) || ! empty( $tracking['click'] ) );
		}

		return false;
	}

	/**
	 * Only links that stay on this site may carry the cookie.
	 */
	private function is_first_party( string $url ): bool {
		$target = wp_parse_url( $url );

		if ( ! is_array( $target ) || empty( $target['host'] ) ) {
			return false;
		}

		$scheme = strtolower( (string) ( $target['scheme'] ?? '' ) );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}

		$home = wp_parse_url( home_url( '/' ) );

		if ( ! is_array( $home ) || empty( $home['host'] ) ) {
			return false;
		}

		$home_host   = strtolower( (string) $home['host'] );
		$target_host = strtolower( (string) $target['host'] );

		$home_host   = (string) preg_replace( '/^www\./', '', $home_host );
		$target_host = (string) preg_replace( '/^www\./', '', $target_host );

		return $target_host === $home_host || str_ends_with( $target_host, '.' . $home_host );
	}

	/**
	 * Write the attribution cookie. A failed header write must never break the
	 * redirect, so errors are intentionally swallowed.
	 */
	private function set_cookie( string $token, int $expires ): void {
		if ( headers_sent() || is_admin() ) {
			return;
		}

		$path = defined( 'COOKIEPATH' ) && COOKIEPATH ? (string) COOKIEPATH : '/';

		setcookie(
			self::cookie_name(),
			$token,
			array(
				'expires'  => $expires,
				'path'     => $path,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}
}
