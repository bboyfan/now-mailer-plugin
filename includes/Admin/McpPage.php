<?php
/**
 * MCP for AI Agents settings screen.
 *
 * The screen exposes the master switch, read/write mode, adapter status,
 * endpoint, tool count, Application Password link, and client snippets. It
 * never stores or displays an Application Password.
 *
 * @package NowCRM
 */

namespace NowCRM\Admin;

use NowCRM\MCP\McpSettings;
use NowCRM\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

final class McpPage {

	public const SLUG = 'nowcrm-mcp';

	private const ACTION = 'nowcrm_mcp_save';

	private const NOTICE = 'nowcrm_mcp_notice';

	/**
	 * Register the admin-post handler.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		if ( ! Capabilities::can_manage_settings() ) {
			wp_die(
				esc_html__( '您沒有權限檢視 MCP 設定。', 'now-mailer' ),
				'',
				array( 'response' => 403 )
			);
		}

		$abilities = McpSettings::abilities_available();
		$adapter   = McpSettings::adapter_available();
		$enabled   = McpSettings::enabled();
		$mode      = McpSettings::mode();
		$endpoint  = McpSettings::endpoint();
		$tools     = McpSettings::tool_count();
		$form_url  = admin_url( 'admin-post.php' );

		?>
		<div class="wrap nowcrm-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'MCP for AI Agents', 'now-mailer' ); ?></h1>
			<hr class="wp-header-end" />

			<nav class="nowcrm-settings-crumbs" aria-label="<?php esc_attr_e( '設定位置', 'now-mailer' ); ?>">
				<p class="description">
					<a href="<?php echo esc_url( Menu::page_url( Menu::SETTINGS_SLUG ) ); ?>"><?php esc_html_e( '設定', 'now-mailer' ); ?></a>
					<span aria-hidden="true">/</span>
					<span aria-current="page"><?php esc_html_e( 'MCP for AI Agents', 'now-mailer' ); ?></span>
				</p>
			</nav>

			<?php self::notice(); ?>

			<div class="nowcrm-panel">
				<h2><?php esc_html_e( '狀態', 'now-mailer' ); ?></h2>
				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'WordPress Abilities API', 'now-mailer' ); ?></th>
						<td>
							<?php if ( $abilities ) : ?>
								<span class="nowcrm-badge nowcrm-badge--success"><?php esc_html_e( '可用', 'now-mailer' ); ?></span>
							<?php else : ?>
								<span class="nowcrm-badge nowcrm-badge--danger"><?php esc_html_e( '不可用', 'now-mailer' ); ?></span>
								<p class="description"><?php esc_html_e( '這個 WordPress 版本沒有 wp_register_ability()。MCP 需要支援 Abilities API 的版本。', 'now-mailer' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'MCP Adapter', 'now-mailer' ); ?></th>
						<td>
							<?php if ( $adapter ) : ?>
								<span class="nowcrm-badge nowcrm-badge--success"><?php esc_html_e( '已載入', 'now-mailer' ); ?></span>
								<code><?php echo esc_html( McpSettings::adapter_version() ); ?></code>
							<?php else : ?>
								<span class="nowcrm-badge nowcrm-badge--warning"><?php esc_html_e( '需要安裝', 'now-mailer' ); ?></span>
								<p class="description">
									<?php esc_html_e( '請安裝或更新官方 WordPress MCP Adapter 至 0.5.0 以上。', 'now-mailer' ); ?>
									<a href="<?php echo esc_url( admin_url( 'plugin-install.php?s=mcp-adapter&tab=search&type=term' ) ); ?>"><?php esc_html_e( '前往外掛安裝', 'now-mailer' ); ?></a>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Endpoint', 'now-mailer' ); ?></th>
						<td>
							<input type="text" class="large-text code" readonly value="<?php echo esc_attr( $endpoint ); ?>" onclick="this.select();" />
							<p class="description"><?php esc_html_e( '如果已連線至 WordPress MCP，啟用後可沿用原本的連線探索 nowmailer/* 能力。專用入口的工具名稱使用 nowmailer-*。', 'now-mailer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( '目前工具數', 'now-mailer' ); ?></th>
						<td><code><?php echo esc_html( (string) $tools ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Application Passwords', 'now-mailer' ); ?></th>
						<td>
							<a href="<?php echo esc_url( McpSettings::app_passwords_url() ); ?>"><?php esc_html_e( '前往使用者個人資料建立 Application Password', 'now-mailer' ); ?></a>
							<p class="description"><?php esc_html_e( '每個 AI client 建議使用獨立密碼；撤銷單一密碼即可斷開該 client。', 'now-mailer' ); ?></p>
						</td>
					</tr>
				</tbody></table>
			</div>

			<div class="nowcrm-panel">
				<h2><?php esc_html_e( '存取控制', 'now-mailer' ); ?></h2>
				<form method="post" action="<?php echo esc_url( $form_url ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<?php wp_nonce_field( self::ACTION ); ?>

					<div class="nowcrm-toggle">
						<label for="nowcrm-mcp-enabled">
							<input type="checkbox" id="nowcrm-mcp-enabled" name="mcp_enabled" value="1" <?php checked( $enabled ); ?> />
							<span class="nowcrm-toggle__label"><?php esc_html_e( '啟用 NOW Mailer MCP', 'now-mailer' ); ?></span>
						</label>
						<p class="description"><?php esc_html_e( '預設關閉。此開關同時控制通用 WordPress MCP 和 NOW Mailer 專用入口。', 'now-mailer' ); ?></p>
					</div>

					<fieldset>
						<legend><?php esc_html_e( '模式', 'now-mailer' ); ?></legend>
						<p>
							<label>
								<input type="radio" name="mcp_mode" value="read" <?php checked( $mode, McpSettings::MODE_READ ); ?> />
								<?php esc_html_e( '唯讀：只註冊列表、讀取、context、preview', 'now-mailer' ); ?>
							</label>
							<br />
							<label>
								<input type="radio" name="mcp_mode" value="write" <?php checked( $mode, McpSettings::MODE_WRITE ); ?> />
								<?php esc_html_e( '可寫：另外註冊建立、更新、刪除、寄送與 enroll', 'now-mailer' ); ?>
							</label>
						</p>
					</fieldset>

					<p class="submit">
						<button type="submit" class="button button-primary"><?php esc_html_e( '儲存 MCP 設定', 'now-mailer' ); ?></button>
					</p>
				</form>
			</div>

			<div class="nowcrm-panel nowcrm-panel--danger">
				<h2><?php esc_html_e( '資料邊界', 'now-mailer' ); ?></h2>
				<p><?php esc_html_e( '啟用 MCP 後，已授權的 AI client 可以讀取聯絡人、郵件內容與 CRM 統計；可寫模式還能修改資料、排程或寄送郵件。請只連線你信任的 client，並使用專用 Application Password。', 'now-mailer' ); ?></p>
				<p><?php esc_html_e( 'NOW Mailer 不會主動把資料送到 AI 服務；是外部 client 透過 endpoint 讀取。站台管理者可隨時關閉 MCP 或撤銷密碼。', 'now-mailer' ); ?></p>
			</div>

			<div class="nowcrm-panel">
				<h2><?php esc_html_e( '連線範例', 'now-mailer' ); ?></h2>
				<p class="description"><?php esc_html_e( '以下範例只含 placeholder，不會保存或顯示 Application Password。', 'now-mailer' ); ?></p>

				<?php foreach ( array( 'claude-code', 'codex', 'cursor', 'claude-desktop', 'generic' ) as $client ) : ?>
					<?php $snippet = McpSettings::client_snippet( $client ); ?>
					<details>
						<summary><strong><?php echo esc_html( $snippet['label'] ); ?></strong></summary>
						<p class="description"><?php echo esc_html( $snippet['instructions'] ); ?></p>
						<pre class="nowcrm-code"><?php echo esc_html( $snippet['snippet'] ); ?></pre>
					</details>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Save the switches.
	 */
	public static function save(): void {
		if ( ! Capabilities::can_manage_settings() ) {
			wp_die( esc_html__( '您沒有權限變更 MCP 設定。', 'now-mailer' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION );

		$enabled = ! empty( $_POST['mcp_enabled'] );
		$mode    = isset( $_POST['mcp_mode'] ) && is_string( $_POST['mcp_mode'] )
			? sanitize_key( wp_unslash( $_POST['mcp_mode'] ) )
			: McpSettings::MODE_READ;

		McpSettings::set_enabled( $enabled );
		McpSettings::set_mode( $mode );

		wp_safe_redirect(
			add_query_arg(
				self::NOTICE,
				'saved',
				Menu::page_url( self::SLUG )
			)
		);
		exit;
	}

	/**
	 * Render the saved notice.
	 */
	private static function notice(): void {
		$notice = Menu::query( self::NOTICE );

		if ( 'saved' !== $notice ) {
			return;
		}

		?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'MCP 設定已儲存。', 'now-mailer' ); ?></p></div>
		<?php
	}
}
