<?php
/**
 * Smartcode catalog and single-pass replacement.
 *
 * The picker and the renderer share these tokens. Values are resolved from an
 * explicit context; nothing here looks up a "most recent order" or re-parses
 * an inserted contact value as another token.
 *
 * @package NowCRM
 */

namespace NowCRM\Email;

use NowCRM\Contacts\ContactRepository;
use NowCRM\Contacts\CustomFieldDefinitions;
use NowCRM\Contacts\CustomFieldValues;

defined( 'ABSPATH' ) || exit;

final class Smartcodes {

	/**
	 * Single syntax shared by validation, inspection and replacement.
	 */
	private const TOKEN_PATTERN = '/(\{\{|\#\#)([A-Za-z0-9_.-]+)(?:\|([^}\#]*))?(\}\}|\#\#)/';

	/**
	 * Canonical token metadata.
	 *
	 * `group` and `label` drive the picker. `type` selects URL/HTML escaping.
	 * `needs` names the optional context that must be loaded before rendering.
	 * Entries with an empty group are compatibility aliases, not picker rows.
	 *
	 * @return array<string, array{label?: string, group?: string, type: string, needs?: string}>
	 */
	private static function definitions(): array {
		return array(
			'first_name'      => array( 'label' => __( '名字', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'last_name'       => array( 'label' => __( '姓氏', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'full_name'       => array( 'label' => __( '全名', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'email'           => array( 'label' => __( '電子郵件', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'phone'           => array( 'label' => __( '電話', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'address_line_1'  => array( 'label' => __( '地址第 1 行', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'address_line_2'  => array( 'label' => __( '地址第 2 行', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'city'            => array( 'label' => __( '城市', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'state'           => array( 'label' => __( '州／省／地區', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'postal_code'     => array( 'label' => __( '郵遞區號', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'country'         => array( 'label' => __( '國家', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'date_of_birth'   => array( 'label' => __( '出生日期', 'now-mailer' ), 'group' => 'recipient', 'type' => 'text' ),
			'order_count'     => array( 'label' => __( '已計入訂單數', 'now-mailer' ), 'group' => 'customer', 'type' => 'text', 'needs' => 'customer' ),
			'total_spent'     => array( 'label' => __( '累計消費淨額（單一幣別）', 'now-mailer' ), 'group' => 'customer', 'type' => 'text', 'needs' => 'customer' ),
			'first_order_date' => array( 'label' => __( '首次訂購日期', 'now-mailer' ), 'group' => 'customer', 'type' => 'text', 'needs' => 'customer' ),
			'last_order_date' => array( 'label' => __( '最近訂購日期', 'now-mailer' ), 'group' => 'customer', 'type' => 'text', 'needs' => 'customer' ),
			'currency'        => array( 'type' => 'text', 'needs' => 'customer' ),
			'order.id'        => array( 'label' => __( '訂單 ID', 'now-mailer' ), 'group' => 'order', 'type' => 'text', 'needs' => 'order' ),
			'order.number'    => array( 'label' => __( '訂單編號', 'now-mailer' ), 'group' => 'order', 'type' => 'text', 'needs' => 'order' ),
			'order.date'      => array( 'label' => __( '訂單日期', 'now-mailer' ), 'group' => 'order', 'type' => 'text', 'needs' => 'order' ),
			'order.status'    => array( 'label' => __( '訂單狀態', 'now-mailer' ), 'group' => 'order', 'type' => 'text', 'needs' => 'order' ),
			'order.total'     => array( 'label' => __( '訂單金額', 'now-mailer' ), 'group' => 'order', 'type' => 'text', 'needs' => 'order' ),
			'order.currency'  => array( 'label' => __( '訂單幣別', 'now-mailer' ), 'group' => 'order', 'type' => 'text', 'needs' => 'order' ),
			'order.payment_method' => array( 'label' => __( '付款方式', 'now-mailer' ), 'group' => 'order', 'type' => 'text', 'needs' => 'order' ),
			'order.item_count' => array( 'label' => __( '商品數量', 'now-mailer' ), 'group' => 'order', 'type' => 'text', 'needs' => 'order' ),
			'order.items'     => array( 'label' => __( '商品明細表（HTML）', 'now-mailer' ), 'group' => 'order', 'type' => 'html', 'needs' => 'order' ),
			'order.items_table' => array( 'type' => 'html', 'needs' => 'order' ),
			'order.url'       => array( 'label' => __( '訂單檢視網址', 'now-mailer' ), 'group' => 'order', 'type' => 'url', 'needs' => 'order' ),
			'coupon.code'     => array( 'label' => __( '優惠券代碼', 'now-mailer' ), 'group' => 'coupon', 'type' => 'text', 'needs' => 'coupon' ),
			'coupon.expires'  => array( 'label' => __( '優惠券到期日', 'now-mailer' ), 'group' => 'coupon', 'type' => 'text', 'needs' => 'coupon' ),
			'site_name'       => array( 'label' => __( '網站名稱', 'now-mailer' ), 'group' => 'site', 'type' => 'text' ),
			'site_url'        => array( 'label' => __( '網站網址', 'now-mailer' ), 'group' => 'site', 'type' => 'url' ),
			'unsubscribe_url' => array( 'label' => __( '取消訂閱網址', 'now-mailer' ), 'group' => 'site', 'type' => 'url' ),
			'manage_url'      => array( 'label' => __( '管理訂閱偏好網址', 'now-mailer' ), 'group' => 'site', 'type' => 'url' ),
			'web_preview_url' => array( 'label' => __( '網頁預覽網址', 'now-mailer' ), 'group' => 'site', 'type' => 'url' ),
			'order_id'        => array( 'type' => 'text', 'needs' => 'order' ),
			'order_total'     => array( 'type' => 'text', 'needs' => 'order' ),
			'coupon_code'     => array( 'type' => 'text', 'needs' => 'coupon' ),
			'manage_subscription_url' => array( 'type' => 'url' ),
			'cart_url'        => array( 'type' => 'url' ),
			'recovery_url'    => array( 'type' => 'url' ),
			'crm.first_name'  => array( 'type' => 'text' ),
			'crm.last_name'   => array( 'type' => 'text' ),
			'crm.full_name'   => array( 'type' => 'text' ),
			'crm.email'       => array( 'type' => 'text' ),
			'crm.unsubscribe_url' => array( 'type' => 'url' ),
			'crm.manage_subscription_url' => array( 'type' => 'url' ),
		);
	}

	/**
	 * Categorized picker entries.
	 *
	 * @param bool $order_context  Include current-order tokens.
	 * @param bool $coupon_context Include coupon tokens.
	 * @return array<int, array{label: string, items: array<int, array{token: string, label: string}>}>
	 */
	public static function groups( bool $order_context = false, bool $coupon_context = false ): array {
		$labels = array(
			'recipient' => __( '收件人', 'now-mailer' ),
			'customer'  => __( 'WooCommerce 客戶', 'now-mailer' ),
			'order'     => __( '當次訂單', 'now-mailer' ),
			'coupon'    => __( '優惠券', 'now-mailer' ),
			'site'      => __( '網站與訂閱', 'now-mailer' ),
		);
		$groups = array();

		foreach ( self::definitions() as $token => $definition ) {
			$group = (string) ( $definition['group'] ?? '' );

			if ( '' === $group || '' === (string) ( $definition['label'] ?? '' ) ) {
				continue;
			}

			if ( 'customer' === $group && ! class_exists( 'WooCommerce' ) ) {
				continue;
			}

			if ( ( 'order' === $group && ! $order_context ) || ( 'coupon' === $group && ! $coupon_context ) ) {
				continue;
			}

			if ( ! isset( $groups[ $group ] ) ) {
				$groups[ $group ] = array(
					'label' => $labels[ $group ] ?? $group,
					'items' => array(),
				);
			}

			$groups[ $group ]['items'][] = array(
				'token' => '{{' . $token . '}}',
				'label' => (string) $definition['label'],
			);
		}

		$groups = array_values( $groups );
		$custom = array();

		foreach ( CustomFieldDefinitions::all() as $field ) {
			$slug = (string) ( $field['slug'] ?? '' );

			if ( '' === $slug ) {
				continue;
			}

			$custom[] = array(
				'token' => '{{custom.' . $slug . '}}',
				'label' => (string) ( $field['label'] ?? $slug ),
			);
		}

		if ( array() !== $custom ) {
			array_splice(
				$groups,
				1,
				0,
				array(
					array(
						'label' => __( '自訂欄位', 'now-mailer' ),
						'items' => $custom,
					),
				)
			);
		}

		return $groups;
	}

	/**
	 * Which optional context blocks a template needs.
	 *
	 * @param string ...$texts Subject, preheader and content.
	 * @return array{custom: bool, customer: bool, order: bool, coupon: bool}
	 */
	public static function needs( string ...$texts ): array {
		$needs = array(
			'custom'   => false,
			'customer' => false,
			'order'    => false,
			'coupon'   => false,
		);
		$definitions = self::definitions();

		foreach ( $texts as $text ) {
			if ( ! preg_match_all( self::TOKEN_PATTERN, $text, $matches, PREG_SET_ORDER ) ) {
				continue;
			}

			foreach ( $matches as $match ) {
				$token = (string) ( $match[2] ?? '' );
				$need  = (string) ( $definitions[ $token ]['needs'] ?? '' );

				if ( '' === $need ) {
					if ( str_starts_with( $token, 'custom.' ) || str_starts_with( $token, 'crm.custom.' ) ) {
						$need = 'custom';
					} elseif ( preg_match( '/^total_spent_[a-z]{3}$/i', $token ) ) {
						$need = 'customer';
					}
				}

				if ( isset( $needs[ $need ] ) ) {
					$needs[ $need ] = true;
				}
			}
		}

		return $needs;
	}

	/**
	 * Known token names mapped to their output kind.
	 *
	 * @return array<string, string> Token name => text, url, or html.
	 */
	private static function known_tokens(): array {
		$tokens = array();

		foreach ( self::definitions() as $token => $definition ) {
			$tokens[ $token ] = (string) $definition['type'];
		}

		foreach ( CustomFieldDefinitions::all() as $field ) {
			$slug = (string) ( $field['slug'] ?? '' );

			if ( '' === $slug ) {
				continue;
			}

			$tokens[ 'custom.' . $slug ]     = 'text';
			$tokens[ 'crm.custom.' . $slug ] = 'text';
		}

		return $tokens;
	}

	/**
	 * Unknown SMARTCODE names in subject, preheader, or content.
	 *
	 * Unknown tokens are intentionally left untouched by replace() so imported
	 * FluentCRM syntax and unrelated raw HTML are not silently deleted. Editors
	 * use this list to warn instead.
	 *
	 * @param string ...$texts Texts to scan.
	 * @return array<int, string>
	 */
	public static function unknown_tokens( string ...$texts ): array {
		$known   = self::known_tokens();
		$unknown = array();

		foreach ( $texts as $text ) {
			if ( ! preg_match_all( self::TOKEN_PATTERN, $text, $matches, PREG_SET_ORDER ) ) {
				continue;
			}

			foreach ( $matches as $match ) {
				$token = (string) ( $match[2] ?? '' );

				if ( isset( $known[ $token ] ) || preg_match( '/^total_spent_[a-z]{3}$/i', $token ) ) {
					continue;
				}

				$unknown[ $token ] = true;
			}
		}

		return array_keys( $unknown );
	}

	/**
	 * One-pass token replacement.
	 *
	 * `$escape=true` is the HTML body path. Text values use esc_html(), URL
	 * values use esc_url(), and the generated item table is trusted HTML that
	 * is never re-sanitized as user content. `$escape=false` is the subject and
	 * plain-text path.
	 *
	 * Known tokens without context become an empty string (or their fallback),
	 * so a saved template never leaks `{{first_name}}` to a recipient. Unknown
	 * tokens are left untouched; unknown_tokens() reports them for validation.
	 *
	 * @param string               $text    Source text.
	 * @param array<string, mixed> $context Flat recipient, customer, order and coupon context.
	 * @param bool                 $escape  Whether to escape for HTML.
	 */
	public static function replace( string $text, array $context, bool $escape ): string {
		$replacements = array();
		$first        = (string) ( $context['first_name'] ?? '' );
		$last         = (string) ( $context['last_name'] ?? '' );
		$name         = trim( $first . ' ' . $last );
		$site_url     = (string) ( $context['site_url'] ?? home_url( '/' ) );
		$known        = self::known_tokens();

		$text_values = array(
			'first_name'      => $first,
			'last_name'       => $last,
			'full_name'       => '' !== $name ? $name : __( '您好', 'now-mailer' ),
			'email'           => (string) ( $context['email'] ?? '' ),
			'phone'           => (string) ( $context['phone'] ?? '' ),
			'address_line_1'  => (string) ( $context['address_line_1'] ?? '' ),
			'address_line_2'  => (string) ( $context['address_line_2'] ?? '' ),
			'city'            => (string) ( $context['city'] ?? '' ),
			'state'           => (string) ( $context['state'] ?? '' ),
			'postal_code'     => (string) ( $context['postal_code'] ?? '' ),
			'country'         => (string) ( $context['country'] ?? '' ),
			'date_of_birth'   => (string) ( $context['date_of_birth'] ?? '' ),
			'site_name'       => (string) ( $context['site_name'] ?? get_bloginfo( 'name' ) ),
			'order_id'        => (string) ( $context['order_id'] ?? '' ),
			'order_total'     => (string) ( $context['order_total'] ?? '' ),
		);

		foreach ( $text_values as $key => $value ) {
			$replacements[ '{{' . $key . '}}' ] = $escape ? esc_html( $value ) : $value;
		}

		$url_values = array(
			'site_url'                 => $site_url,
			'unsubscribe_url'          => (string) ( $context['unsubscribe_url'] ?? '' ),
			'manage_url'               => (string) ( $context['manage_url'] ?? '' ),
			'manage_subscription_url'  => (string) ( $context['manage_url'] ?? '' ),
			'web_preview_url'          => (string) ( $context['web_preview_url'] ?? $site_url ),
			'cart_url'                 => (string) ( $context['cart_url'] ?? ( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ) ) ),
			'recovery_url'             => (string) ( $context['recovery_url'] ?? '' ),
		);

		foreach ( $url_values as $key => $value ) {
			$replacements[ '{{' . $key . '}}' ] = $escape ? esc_url( $value ) : $value;
		}

		$custom = isset( $context['custom_fields'] ) && is_array( $context['custom_fields'] ) ? $context['custom_fields'] : array();

		// A context can carry a stored custom value whose definition was later
		// removed. Resolve that explicit value instead of leaking the token.
		foreach ( array_keys( $custom ) as $slug ) {
			$slug = (string) $slug;

			if ( '' !== $slug ) {
				$known[ 'custom.' . $slug ]     = 'text';
				$known[ 'crm.custom.' . $slug ] = 'text';
			}
		}

		foreach ( $custom as $slug => $value ) {
			$slug = (string) $slug;

			if ( '' === $slug ) {
				continue;
			}

			$formatted = self::format_value( $value );
			$escaped   = $escape ? esc_html( $formatted ) : $formatted;

			$replacements[ '{{custom.' . $slug . '}}' ]        = $escaped;
			$replacements[ '{{crm.custom.' . $slug . '}}' ]    = $escaped;
			$replacements[ '##crm.custom.' . $slug . '##' ]    = $escaped;
		}

		$customer = isset( $context['customer'] ) && is_array( $context['customer'] ) ? $context['customer'] : array();

		if ( array() !== $customer ) {
			$replacements['{{order_count}}'] = $escape ? esc_html( (string) (int) ( $customer['order_count'] ?? 0 ) ) : (string) (int) ( $customer['order_count'] ?? 0 );
			$replacements['{{first_order_date}}'] = $escape ? esc_html( (string) ( $customer['first_order_date'] ?? '' ) ) : (string) ( $customer['first_order_date'] ?? '' );
			$replacements['{{last_order_date}}'] = $escape ? esc_html( (string) ( $customer['last_order_date'] ?? '' ) ) : (string) ( $customer['last_order_date'] ?? '' );

			$totals = isset( $customer['totals'] ) && is_array( $customer['totals'] ) ? $customer['totals'] : array();
			$single = 1 === count( $totals ) ? array_key_first( $totals ) : '';
			$currency = (string) ( $customer['currency'] ?? $single );

			$replacements['{{currency}}'] = $escape ? esc_html( $currency ) : $currency;

			if ( '' !== $single ) {
				$replacements['{{total_spent}}'] = $escape
					? esc_html( self::money( (float) $totals[ $single ], $single ) )
					: self::money( (float) $totals[ $single ], $single );
			} else {
				// Mixed currencies must not be summed into one misleading number.
				$replacements['{{total_spent}}'] = '';
			}

			foreach ( $totals as $code => $total ) {
				$token = '{{total_spent_' . strtolower( (string) $code ) . '}}';
				$value = self::money( (float) $total, (string) $code );
				$replacements[ $token ] = $escape ? esc_html( $value ) : $value;
			}
		}

		$order = isset( $context['order'] ) && is_array( $context['order'] ) ? $context['order'] : array();

		if ( array() !== $order ) {
			$order_values = array(
				'order.id'             => (string) ( $order['id'] ?? '' ),
				'order.number'         => (string) ( $order['number'] ?? '' ),
				'order.date'           => (string) ( $order['date'] ?? '' ),
				'order.status'         => (string) ( $order['status'] ?? '' ),
				'order.currency'       => (string) ( $order['currency'] ?? '' ),
				'order.payment_method' => (string) ( $order['payment_method'] ?? '' ),
				'order.item_count'     => (string) (int) ( $order['item_count'] ?? 0 ),
			);

			foreach ( $order_values as $key => $value ) {
				$replacements[ '{{' . $key . '}}' ] = $escape ? esc_html( $value ) : $value;
			}

			$replacements['{{order.total}}'] = $escape
				? esc_html( self::money( (float) ( $order['total'] ?? 0 ), (string) ( $order['currency'] ?? '' ) ) )
				: self::money( (float) ( $order['total'] ?? 0 ), (string) ( $order['currency'] ?? '' ) );
			$replacements['{{order.url}}'] = $escape ? esc_url( (string) ( $order['url'] ?? '' ) ) : (string) ( $order['url'] ?? '' );
			$replacements['{{order.items}}'] = $escape ? self::items_html( $order ) : self::items_text( $order );
			$replacements['{{order.items_table}}'] = $replacements['{{order.items}}'];
		}

		$coupon = isset( $context['coupon'] ) && is_array( $context['coupon'] ) ? $context['coupon'] : array();

		if ( array() !== $coupon ) {
			$code    = (string) ( $coupon['code'] ?? '' );
			$expires = (string) ( $coupon['expires_at'] ?? '' );
			$replacements['{{coupon.code}}']    = $escape ? esc_html( $code ) : $code;
			$replacements['{{coupon_code}}']    = $replacements['{{coupon.code}}'];
			$replacements['{{coupon.expires}}'] = $escape ? esc_html( $expires ) : $expires;
		}

		// FluentCRM imports use ##crm.*## and {{crm.*}}; keep the subset NOW
		// can resolve, including the new custom-field aliases added above.
		$crm = array(
			'crm.first_name'              => $text_values['first_name'],
			'crm.last_name'               => $text_values['last_name'],
			'crm.full_name'               => $text_values['full_name'],
			'crm.email'                   => $text_values['email'],
			'crm.unsubscribe_url'         => $url_values['unsubscribe_url'],
			'crm.manage_subscription_url' => $url_values['manage_subscription_url'],
			'web_preview_url'             => $url_values['web_preview_url'],
		);

		foreach ( $crm as $key => $value ) {
			$escaped = $escape ? esc_html( (string) $value ) : (string) $value;
			$replacements[ '{{' . $key . '}}' ] = $escaped;
			$replacements[ '##' . $key . '##' ] = $escaped;
		}

		foreach ( $known as $token => $type ) {
			if ( ! isset( $replacements[ '{{' . $token . '}}' ] ) ) {
				$replacements[ '{{' . $token . '}}' ] = '';
			}

			if ( str_starts_with( $token, 'crm.' ) && ! isset( $replacements[ '##' . $token . '##' ] ) ) {
				$replacements[ '##' . $token . '##' ] = '';
			}
		}

		// One regex pass replaces known tokens and leaves unknown syntax alone.
		// Values inserted here are not scanned again, so a contact value that
		// contains "{{email}}" cannot become a second replacement.
		$text = (string) preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( array $matches ) use ( $known, $replacements, $escape ): string {
				$token = (string) $matches[2];
				$type  = $known[ $token ] ?? '';

				if ( '' === $type && ! preg_match( '/^total_spent_[a-z]{3}$/i', $token ) ) {
					return (string) $matches[0];
				}

				$base = $replacements[ $matches[1] . $token . $matches[4] ] ?? ( $replacements[ '{{' . $token . '}}' ] ?? '' );

				if ( '' !== $base ) {
					return (string) $base;
				}

				if ( ! isset( $matches[3] ) || '' === $matches[3] ) {
					return '';
				}

				$fallback = (string) $matches[3];

				if ( 'url' === $type ) {
					return $escape ? esc_url( $fallback ) : $fallback;
				}

				if ( 'html' === $type ) {
					return '';
				}

				return $escape ? esc_html( $fallback ) : $fallback;
			},
			$text
		);

		return $text;
	}

	/**
	 * Contact fields used by the flat renderer context.
	 *
	 * @param array<string, mixed> $contact Contact row.
	 * @return array<string, string>
	 */
	public static function contact_values( array $contact ): array {
		return array(
			'first_name'     => (string) ( $contact['first_name'] ?? '' ),
			'last_name'      => (string) ( $contact['last_name'] ?? '' ),
			'email'          => (string) ( $contact['email'] ?? '' ),
			'phone'          => (string) ( $contact['phone'] ?? '' ),
			'address_line_1' => (string) ( $contact['address_line_1'] ?? '' ),
			'address_line_2' => (string) ( $contact['address_line_2'] ?? '' ),
			'city'           => (string) ( $contact['city'] ?? '' ),
			'state'          => (string) ( $contact['state'] ?? '' ),
			'postal_code'    => (string) ( $contact['postal_code'] ?? '' ),
			'country'        => (string) ( $contact['country'] ?? '' ),
			'date_of_birth'  => (string) ( $contact['date_of_birth'] ?? '' ),
		);
	}

	/**
	 * Full flat context for one contact.
	 *
	 * Used by previews and tests. Production sends build the same keys in the
	 * queue, but only load custom fields and purchase totals when the template
	 * actually references them.
	 *
	 * @param int                  $contact_id Contact ID.
	 * @param array<string, mixed> $order      Frozen order snapshot.
	 * @param array<string, mixed> $coupon     Coupon snapshot.
	 * @return array<string, mixed>
	 */
	public static function context_for_contact( int $contact_id, array $order = array(), array $coupon = array() ): array {
		$contact = $contact_id > 0 ? ( new ContactRepository() )->get( $contact_id ) : null;

		if ( ! $contact ) {
			return array();
		}

		$context = array_merge(
			self::contact_values( $contact ),
			array(
				'site_name'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'site_url'      => home_url( '/' ),
				'custom_fields' => ( new CustomFieldValues() )->for_contact( $contact_id ),
				'customer'      => ( new ContactRepository() )->purchase_summary( $contact_id ),
			)
		);

		if ( array() !== $order ) {
			$context['order'] = $order;
		}

		if ( array() !== $coupon ) {
			$context['coupon'] = $coupon;
		}

		return $context;
	}

	/**
	 * Freeze the current order for an email or order-note action.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	public static function order_snapshot( \WC_Order $order ): array {
		$items = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_name' ) ) {
				continue;
			}

			$product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
			$items[] = array(
				'name'     => (string) $item->get_name(),
				'quantity' => (int) $item->get_quantity(),
				'total'    => (float) $item->get_total(),
				'url'      => $product ? (string) get_permalink( $product->get_id() ) : '',
				'image'    => $product ? (string) wp_get_attachment_image_url( (int) $product->get_image_id(), 'thumbnail' ) : '',
			);
		}

		$date = $order->get_date_created();
		$date_text = '';

		if ( $date instanceof \DateTimeInterface ) {
			$date_text = method_exists( $date, 'date_i18n' ) ? (string) $date->date_i18n( 'Y-m-d' ) : $date->format( 'Y-m-d' );
		}

		return array(
			'id'             => (int) $order->get_id(),
			'number'         => (string) $order->get_order_number(),
			'date'           => $date_text,
			'status'         => (string) $order->get_status(),
			'status_label'   => function_exists( 'wc_get_order_status_name' ) ? (string) wc_get_order_status_name( $order->get_status() ) : (string) $order->get_status(),
			'total'          => (float) $order->get_total(),
			'currency'       => (string) $order->get_currency(),
			'payment_method' => (string) $order->get_payment_method_title(),
			'item_count'     => array_sum( array_column( $items, 'quantity' ) ),
			'url'            => (string) $order->get_view_order_url(),
			'items'          => $items,
		);
	}

	/**
	 * Format a scalar or multi-value custom field for email.
	 *
	 * @param mixed $value Stored value.
	 */
	public static function format_value( $value ): string {
		if ( is_array( $value ) ) {
			$parts = array();

			foreach ( $value as $item ) {
				if ( is_scalar( $item ) && '' !== trim( (string) $item ) ) {
					$parts[] = (string) $item;
				}
			}

			return implode( ', ', $parts );
		}

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Money with the order or store currency, without HTML.
	 */
	public static function money( float $amount, string $currency ): string {
		$currency = strtoupper( trim( $currency ) );
		$symbol   = $currency;

		if ( function_exists( 'get_woocommerce_currency_symbol' ) && '' !== $currency ) {
			$symbol = html_entity_decode( (string) get_woocommerce_currency_symbol( $currency ), ENT_QUOTES, 'UTF-8' );
		}

		return $symbol . number_format_i18n( $amount, 2 );
	}

	/**
	 * Item table for the HTML body.
	 *
	 * @param array<string, mixed> $order Order snapshot.
	 */
	private static function items_html( array $order ): string {
		$currency = (string) ( $order['currency'] ?? '' );
		$rows     = '';

		foreach ( (array) ( $order['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$name = esc_html( (string) ( $item['name'] ?? '' ) );
			$url  = (string) ( $item['url'] ?? '' );

			if ( '' !== $url ) {
				$name = '<a href="' . esc_url( $url ) . '" style="color:#1f2937;text-decoration:underline;">' . $name . '</a>';
			}

			$rows .= '<tr>'
				. '<td style="padding:8px 0;border-bottom:1px solid #e5e7eb;">' . $name . '</td>'
				. '<td style="padding:8px 0;border-bottom:1px solid #e5e7eb;text-align:right;">' . esc_html( (string) (int) ( $item['quantity'] ?? 0 ) ) . '</td>'
				. '<td style="padding:8px 0;border-bottom:1px solid #e5e7eb;text-align:right;">' . esc_html( self::money( (float) ( $item['total'] ?? 0 ), $currency ) ) . '</td>'
				. '</tr>';
		}

		if ( '' === $rows ) {
			return '';
		}

		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:14px;color:#1f2937;">'
			. '<thead><tr>'
			. '<th style="text-align:left;padding:0 0 6px;border-bottom:1px solid #d1d5db;">' . esc_html__( '商品', 'now-mailer' ) . '</th>'
			. '<th style="text-align:right;padding:0 0 6px;border-bottom:1px solid #d1d5db;">' . esc_html__( '數量', 'now-mailer' ) . '</th>'
			. '<th style="text-align:right;padding:0 0 6px;border-bottom:1px solid #d1d5db;">' . esc_html__( '金額', 'now-mailer' ) . '</th>'
			. '</tr></thead><tbody>' . $rows . '</tbody></table>';
	}

	/**
	 * Item list for subjects and plain-text mail.
	 *
	 * @param array<string, mixed> $order Order snapshot.
	 */
	private static function items_text( array $order ): string {
		$currency = (string) ( $order['currency'] ?? '' );
		$lines    = array();

		foreach ( (array) ( $order['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$lines[] = (string) ( $item['name'] ?? '' ) . ' x ' . (int) ( $item['quantity'] ?? 0 ) . ' — ' . self::money( (float) ( $item['total'] ?? 0 ), $currency );
		}

		return implode( "\n", $lines );
	}
}
