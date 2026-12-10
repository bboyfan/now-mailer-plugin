<?php
/**
 * Authenticated advanced-filter option lookup.
 *
 * The admin builders need bounded search for products, categories,
 * campaigns, automations, and sequences. The response is read-only and uses
 * the same catalog that validates the saved plan.
 *
 * @package NowCRM
 */

namespace NowCRM\Contacts;

use NowCRM\Support\Capabilities;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

final class Routes {

	private const REST_NAMESPACE = 'nowcrm/v1';

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/filter-options',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'options' ),
				'permission_callback' => static fn(): bool => Capabilities::can_manage_contacts(),
				'args'                => array(
					'field'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'search'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'selected' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * Bounded option rows for one full `provider.field` key.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function options( WP_REST_Request $request ) {
		$field    = mb_substr( sanitize_text_field( (string) $request->get_param( 'field' ) ), 0, 120 );
		$search   = mb_substr( sanitize_text_field( (string) $request->get_param( 'search' ) ), 0, 80 );
		$selected = array();

		foreach ( explode( ',', (string) $request->get_param( 'selected' ) ) as $piece ) {
			$piece = trim( (string) $piece );

			if ( '' !== $piece ) {
				$selected[] = mb_substr( $piece, 0, 120 );
			}
		}

		$selected = array_slice( array_values( array_unique( $selected ) ), 0, 100 );
		$result   = AdvancedFilters::options( $field, $search, $selected );

		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				$result->get_error_code(),
				$result->get_error_message(),
				array( 'status' => 422 )
			);
		}

		$rows = array();

		foreach ( array_slice( (array) ( $result['options'] ?? array() ), 0, 100 ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$rows[] = array(
				'value' => (string) ( $row['value'] ?? '' ),
				'label' => (string) ( $row['label'] ?? '' ),
			);
		}

		return array( 'options' => $rows );
	}
}
