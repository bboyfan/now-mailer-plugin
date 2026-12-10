<?php
/**
 * Full native block editor for campaign and template content.
 *
 * @package NowCRM
 */

namespace NowCRM\Admin;

use NowCRM\Automation\AutomationRepository;
use NowCRM\Campaign\Campaigns;
use NowCRM\Editor\DummyPost;
use NowCRM\Email\DesignTokens;
use NowCRM\Email\EmailDesign;
use NowCRM\Email\Smartcodes;
use NowCRM\Sequences\SequenceRepository;
use NowCRM\Support\Capabilities;
use NowCRM\Templates\TemplateRepository;

defined( 'ABSPATH' ) || exit;

final class ContentEditorPage {

	public const SLUG = 'nowcrm-content-editor';

	public static function url( string $type, int $id, bool $embed = false, bool $draft = false ): string {
		$args = array(
			'target' => $type,
			'id'     => $id,
		);

		if ( $embed ) {
			$args['embed'] = 1;
		}

		if ( $draft ) {
			$args['draft'] = 1;
		}

		return Menu::page_url( self::SLUG, $args );
	}

	/**
	 * Add the full-screen body class only on this screen.
	 *
	 * @param string $classes Existing body classes.
	 */
	public static function body_class( string $classes ): string {
		if ( self::SLUG !== Menu::query( 'page' ) ) {
			return $classes;
		}

		$classes .= ' nowcrm-content-editor';

		if ( '1' === Menu::query( 'embed' ) ) {
			$classes .= ' nowcrm-content-editor--embed';
		}

		return $classes;
	}

	public static function render(): void {
		if ( ! Capabilities::can_manage_contacts() ) {
			wp_die( esc_html__( '沒有權限。', 'now-mailer' ), '', array( 'response' => 403 ) );
		}

		$type  = Menu::query( 'target' );
		$id    = absint( Menu::query( 'id' ) );
		$embed = '1' === Menu::query( 'embed' );

		$target = 'template' === $type
			? self::template( $id )
			: ( 'sequence' === $type
				? self::sequence( $id )
				: ( 'automation' === $type ? self::automation( $id ) : self::campaign( $id ) ) );
		if ( is_wp_error( $target ) ) {
			wp_die( esc_html( $target->get_error_message() ), '', array( 'response' => 403 ) );
		}

		// Campaign content is edited inside the campaign workspace. Only the
		// embedded frame keeps this hidden screen; a direct URL returns to the
		// workspace. Templates keep their standalone editor. Sequences and
		// automations always use the embedded frame inside their own editor.
		if ( ! $embed && 'campaign' === $type ) {
			wp_safe_redirect( CampaignPage::url( $id ) );
			exit;
		}

		if ( ! $embed && in_array( $type, array( 'sequence', 'automation' ), true ) ) {
			wp_safe_redirect( $target['return_url'] );
			exit;
		}

		// The native editor is only used for block content. Raw HTML keeps the
		// textarea surface in the workspace, so no working post is created. A
		// sequence canvas is always the block editor; the page selects the mode.
		if ( 'sequence' !== $type && Campaigns::MODE_HTML === $target['mode'] ) {
			wp_safe_redirect( $target['return_url'] );
			exit;
		}

		$draft_blocks = null;
		if ( 'template' === $type && '1' === Menu::query( 'draft' ) ) {
			$draft = TemplatePage::draft_for_editor( $id );
			if ( is_array( $draft ) && isset( $draft['blocks'] ) && is_string( $draft['blocks'] ) ) {
				$draft_blocks = $draft['blocks'];
			}
		}

		$dummy_id = DummyPost::ensure( $type, $id, $draft_blocks );
		if ( is_wp_error( $dummy_id ) ) {
			wp_die( esc_html( $dummy_id->get_error_message() ), '', array( 'response' => 500 ) );
		}

		$post     = get_post( $dummy_id );
		$context  = new \WP_Block_Editor_Context( array( 'post' => $post ) );
		$settings = get_block_editor_settings(
			array(
				'allowedBlockTypes' => Campaigns::BLOCKS,
				'autosaveInterval'  => AUTOSAVE_INTERVAL,
			),
			$context
		);

		$settings['styles'][] = array(
			'css'            => DesignTokens::editor_css(),
			'__unstableType' => 'theme',
			'isGlobalStyles' => false,
		);

		$design = EmailDesign::normalize( $target['design'] ?? array() );
		if ( 'campaign' === $type ) {
			// The email canvas keeps the theme content width so both sides stay
			// gray and the page scrolls from those margins. The rendered email
			// card itself stays 600px wide.
			$settings['styles'][] = array(
				'css'            => EmailDesign::canvas_css( $design ),
				'__unstableType' => 'theme',
				'isGlobalStyles' => false,
			);
		}

		wp_localize_script(
			'nowcrm-content-editor',
			'nowcrmContentEditor',
			array(
				'postType'   => DummyPost::POST_TYPE,
				'postId'     => (int) $dummy_id,
				'settings'   => $settings,
				'tokens'     => array(
					'fontSizes'    => DesignTokens::font_sizes(),
					'fontFamilies' => DesignTokens::font_families(),
					'spacingSizes' => DesignTokens::spacing_sizes(),
				),
				'initialEdits' => array(),
				'saveUrl'    => $target['save_url'],
				'returnUrl'  => $target['return_url'],
				'nonce'      => wp_create_nonce( 'wp_rest' ),
				'revision'   => $target['revision'],
				'title'      => $target['title'],
				'embed'      => $embed,
				'targetType' => $type,
				'campaignId' => 'campaign' === $type ? $id : 0,
				'design'     => $design,
				'smartcodes' => self::smartcodes( ! empty( $target['order_context'] ), ! empty( $target['coupon_context'] ) ),
				'labels'     => array(
					'save'    => __( '儲存並返回', 'now-mailer' ),
					'back'    => __( '返回', 'now-mailer' ),
					'saving'  => __( '儲存中…', 'now-mailer' ),
					'failed'  => __( '無法儲存內容，請再試一次。', 'now-mailer' ),
					'changed' => __( '內容已在其他分頁變更。請重新整理後再編輯。', 'now-mailer' ),
				),
			)
		);
		?>
		<?php if ( ! $embed ) : ?>
			<div class="nowcrm-content-editor__bar">
				<a class="button" href="<?php echo esc_url( $target['return_url'] ); ?>"><?php esc_html_e( '返回', 'now-mailer' ); ?></a>
				<strong><?php echo esc_html( $target['title'] ); ?></strong>
				<span class="nowcrm-content-editor__status" role="status" data-nowcrm-editor-status></span>
				<button type="button" class="button button-primary" data-nowcrm-editor-save><?php esc_html_e( '儲存並返回', 'now-mailer' ); ?></button>
			</div>
		<?php endif; ?>
		<div id="editor" class="block-editor__container"></div>
		<?php
	}

	/**
	 * Enqueue the core editor and the small bridge script.
	 */
	public static function enqueue(): void {
		$type = Menu::query( 'target' );
		$id   = absint( Menu::query( 'id' ) );
		$target = 'template' === $type
			? self::template( $id )
			: ( 'sequence' === $type
				? self::sequence( $id )
				: ( 'automation' === $type ? self::automation( $id ) : self::campaign( $id ) ) );

		if ( is_wp_error( $target ) || ( 'sequence' !== $type && Campaigns::MODE_HTML === $target['mode'] ) ) {
			return;
		}

		wp_enqueue_media();
		wp_enqueue_editor();
		wp_enqueue_script( 'wp-edit-post' );
		wp_enqueue_style( 'wp-edit-post' );
		wp_enqueue_style( 'wp-block-library' );
		wp_enqueue_style( 'wp-edit-blocks' );
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'nowcrm-content-editor',
			plugins_url( 'assets/css/content-editor.css', NOWCRM_FILE ),
			array( 'wp-edit-post', 'wp-components' ),
			(string) filemtime( NOWCRM_DIR . '/assets/css/content-editor.css' )
		);

		$asset_file = NOWCRM_DIR . '/assets/build/content-editor.asset.php';
		$asset      = is_readable( $asset_file ) ? include $asset_file : array(
			'dependencies' => array( 'wp-api-fetch', 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-data', 'wp-edit-post', 'wp-element', 'wp-i18n', 'wp-plugins' ),
			'version'      => NOWCRM_VERSION,
		);

		wp_enqueue_script(
			'nowcrm-content-editor',
			plugins_url( 'assets/build/content-editor.js', NOWCRM_FILE ),
			array_unique( array_merge( $asset['dependencies'], array( 'wp-edit-post', 'wp-editor', 'wp-data' ) ) ),
			$asset['version'],
			true
		);
	}

	/**
	 * Smartcodes the renderer substitutes for this editor context.
	 *
	 * Current-order and coupon groups are only offered where the owner has an
	 * order trigger or a create-coupon action. Templates and campaigns omit
	 * them, so an author never sees a token that can only be empty.
	 *
	 * @param bool $order_context  Include current-order tokens.
	 * @param bool $coupon_context Include coupon tokens.
	 * @return array<int, array{label: string, items: array<int, array{token: string, label: string}>}>
	 */
	public static function smartcodes( bool $order_context = false, bool $coupon_context = false ): array {
		return Smartcodes::groups( $order_context, $coupon_context );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function campaign( int $id ) {
		if ( ! Campaigns::can_edit( $id ) ) {
			return Campaigns::error( 'forbidden', __( '無法編輯這封電子報。', 'now-mailer' ), 403 );
		}
		if ( Campaigns::STATUS_DRAFT !== Campaigns::state( $id ) ) {
			return Campaigns::error( 'campaign_state', __( '只有草稿可以編輯內容。', 'now-mailer' ), 409 );
		}

		$post  = Campaigns::get( $id );
		$draft = Campaigns::draft( $post );

		return array(
			'title'      => $post->post_title,
			'mode'       => $draft['mode'],
			'design'     => $draft['design'],
			'revision'   => Campaigns::revision( $draft ),
			'save_url'   => rest_url( 'nowcrm/v1/campaigns/' . $id . '/content' ),
			'return_url' => CampaignPage::url( $id ),
		);
	}

	/**
	 * Sequence canvas: the page owns every step, this frame only edits one.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function sequence( int $id ) {
		if ( ! Capabilities::can_manage_contacts() ) {
			return Campaigns::error( 'forbidden', __( '沒有權限。', 'now-mailer' ), 403 );
		}

		$sequence = ( new SequenceRepository() )->get( $id );
		if ( ! $sequence ) {
			return Campaigns::error( 'not_found', __( '找不到序列。', 'now-mailer' ), 404 );
		}

		return array(
			'title'      => (string) $sequence['name'],
			// The frame is always the block canvas; the sequence page decides
			// which step (and which mode) it shows.
			'mode'       => Campaigns::MODE_BLOCKS,
			'design'     => array(),
			'revision'   => '',
			'save_url'   => '',
			'return_url' => Menu::page_url( Menu::SEQUENCE_SLUG, array( 'id' => $id ) ),
		);
	}

	/**
	 * Automation canvas: the editor owns many email steps, this frame only
	 * edits one. The automation page seeds the canvas from the open step.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function automation( int $id ) {
		if ( ! Capabilities::can_manage_contacts() ) {
			return Campaigns::error( 'forbidden', __( '沒有權限。', 'now-mailer' ), 403 );
		}

		$automation = ( new AutomationRepository() )->get( $id );
		if ( ! $automation ) {
			return Campaigns::error( 'not_found', __( '找不到自動化。', 'now-mailer' ), 404 );
		}

		$order_triggers = array(
			\NowCRM\Automation\TriggerRegistry::ORDER_COMPLETED,
			\NowCRM\Automation\TriggerRegistry::ORDER_REFUNDED,
			\NowCRM\Automation\TriggerRegistry::ORDER_CANCELLED,
			\NowCRM\Automation\TriggerRegistry::ORDER_STATUS_CHANGED,
		);
		$order_context  = in_array( (string) $automation['trigger_key'], $order_triggers, true );
		$coupon_context = false;

		foreach ( ( new AutomationRepository() )->steps( $id ) as $step ) {
			if ( 'action' === ( $step['kind'] ?? '' ) && \NowCRM\Automation\ActionRegistry::CREATE_COUPON === ( $step['action_key'] ?? '' ) ) {
				$coupon_context = true;
				break;
			}
		}

		return array(
			'title'          => (string) $automation['name'],
			'mode'           => Campaigns::MODE_BLOCKS,
			'design'         => array(),
			'revision'       => '',
			'save_url'       => '',
			'return_url'     => Menu::page_url( Menu::AUTOMATIONS_SLUG, array( 'id' => $id ) ),
			'order_context'  => $order_context,
			'coupon_context' => $coupon_context,
		);
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function template( int $id ) {
		$repo = new TemplateRepository();
		$template = $repo->get( $id );

		if ( ! $template || ! $repo->can_edit( $id ) ) {
			return Campaigns::error( 'forbidden', __( '無法編輯這個電子報範本。', 'now-mailer' ), 403 );
		}

		return array(
			'title'      => (string) $template['name'],
			// The embedded frame is always the block canvas, even while the
			// parent form shows HTML. That keeps unsaved blocks alive across a
			// mode switch and a failed save.
			'mode'       => '1' === Menu::query( 'embed' ) ? Campaigns::MODE_BLOCKS : (string) $template['mode'],
			'revision'   => $repo->revision( $template ),
			'save_url'   => rest_url( 'nowcrm/v1/templates/' . $id . '/content' ),
			'return_url' => TemplatePage::url( $id ),
		);
	}
}
