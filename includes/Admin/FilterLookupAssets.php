<?php
/**
 * Shared remote-option picker for advanced filter controls.
 *
 * The campaign editor already has a React picker. Admin pages use the same
 * REST endpoint through this small script so the contact, segment, sequence,
 * automation, and trigger builders can search large option sets without
 * preloading every row.
 *
 * @package NowCRM
 */

namespace NowCRM\Admin;

use NowCRM\Contacts\AdvancedFilters;

defined( 'ABSPATH' ) || exit;

final class FilterLookupAssets {

	public const HANDLE = 'nowcrm-filter-lookup';

	/**
	 * Whether the localized configuration has been printed for this request.
	 */
	private static bool $configured = false;

	public static function render( string $field_key, string $name, array $selected, string $label = '', string $input = '' ): void {
		$resolved = AdvancedFilters::options( $field_key, '', $selected );
		$options  = array();

		if ( ! is_wp_error( $resolved ) ) {
			foreach ( (array) ( $resolved['options'] ?? array() ) as $row ) {
				if ( is_array( $row ) ) {
					$options[ (string) ( $row['value'] ?? '' ) ] = (string) ( $row['label'] ?? '' );
				}
			}
		}

		foreach ( $selected as $value ) {
			if ( ! isset( $options[ $value ] ) ) {
				$options[ $value ] = $value;
			}
		}
		?>
		<div class="nowcrm-lookup" data-nowcrm-lookup data-field="<?php echo esc_attr( $field_key ); ?>">
			<select multiple="multiple" size="6" name="<?php echo esc_attr( $name ); ?>" data-nowcrm-lookup-select<?php echo '' !== $input ? ' data-nowcrm-input="' . esc_attr( $input ) . '"' : ''; ?>>
				<?php foreach ( $options as $option_value => $option_label ) : ?>
					<option value="<?php echo esc_attr( (string) $option_value ); ?>"
						<?php echo in_array( (string) $option_value, $selected, true ) ? 'selected="selected"' : ''; ?>>
						<?php echo esc_html( (string) $option_label ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<input type="search" class="regular-text" data-nowcrm-lookup-search
				placeholder="<?php esc_attr_e( '輸入關鍵字搜尋…', 'now-mailer' ); ?>"
				aria-label="<?php echo esc_attr( '' !== $label ? sprintf( /* translators: %s: field label. */ __( '搜尋%s', 'now-mailer' ), $label ) : __( '搜尋選項', 'now-mailer' ) ); ?>" />
			<p class="description" data-nowcrm-lookup-status role="status"></p>
		</div>
		<?php
	}

	/**
	 * Enqueue the shared picker and its endpoint configuration.
	 *
	 * Safe to call more than once. Returns the script handle so callers can
	 * declare it as a dependency.
	 */
	public static function enqueue(): string {
		if ( ! wp_script_is( self::HANDLE, 'registered' ) ) {
			wp_register_script(
				self::HANDLE,
				plugins_url( 'assets/js/filter-lookup.js', NOWCRM_FILE ),
				array(),
				(string) filemtime( NOWCRM_DIR . '/assets/js/filter-lookup.js' ),
				true
			);
		}

		if ( ! wp_script_is( self::HANDLE, 'enqueued' ) ) {
			wp_enqueue_script( self::HANDLE );
		}

		if ( ! self::$configured ) {
			self::$configured = true;

			wp_localize_script(
				self::HANDLE,
				'nowcrmFilterLookupConfig',
				array(
					'restUrl' => rest_url( 'nowcrm/v1/filter-options' ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'strings' => array(
						'search'   => __( '輸入關鍵字搜尋…', 'now-mailer' ),
						'searching' => __( '正在搜尋…', 'now-mailer' ),
						'empty'    => __( '沒有符合的選項。換個關鍵字再試。', 'now-mailer' ),
						'failed'   => __( '選項載入失敗，請稍後再試。', 'now-mailer' ),
					),
				)
			);
		}

		return self::HANDLE;
	}
}
