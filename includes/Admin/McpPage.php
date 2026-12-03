<?php
/**
 * MCP settings screen for AI tools.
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
			<h1 class="wp-heading-inline"><?php esc_html_e( 'AI 工具連線（MCP）', 'now-mailer' ); ?></h1>
			<hr class="wp-header-end" />

			<nav class="nowcrm-settings-crumbs" aria-label="<?php esc_attr_e( '設定位置', 'now-mailer' ); ?>">
				<p class="description">
					<a href="<?php echo esc_url( Menu::page_url( Menu::SETTINGS_SLUG ) ); ?>"><?php esc_html_e( '設定', 'now-mailer' ); ?></a>
					<span aria-hidden="true">/</span>
					<span aria-current="page"><?php esc_html_e( 'AI 工具連線（MCP）', 'now-mailer' ); ?></span>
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
								<p class="description"><?php esc_html_e( '這個站台目前不支援 MCP。請更新至支援 WordPress Abilities API 的版本。', 'now-mailer' ); ?></p>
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
						<th scope="row"><?php esc_html_e( '連線網址', 'now-mailer' ); ?></th>
						<td>
							<input type="text" class="large-text code" readonly value="<?php echo esc_attr( $endpoint ); ?>" onclick="this.select();" />
							<p class="description"><?php esc_html_e( '已連接 WordPress MCP 的工具可以沿用原本的連線。首次連接 NOW Mailer 專用入口時，請複製上方網址。', 'now-mailer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( '目前工具數', 'now-mailer' ); ?></th>
						<td><code><?php echo esc_html( (string) $tools ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( '應用程式密碼', 'now-mailer' ); ?></th>
						<td>
							<a href="<?php echo esc_url( McpSettings::app_passwords_url() ); ?>"><?php esc_html_e( '建立應用程式密碼', 'now-mailer' ); ?></a>
							<p class="description"><?php esc_html_e( '使用 NOW Mailer 專用網址時，請為各個 AI 工具建立獨立密碼。撤銷密碼即可停止該工具的存取。', 'now-mailer' ); ?></p>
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
					</div>

					<fieldset>
						<legend><?php esc_html_e( '模式', 'now-mailer' ); ?></legend>
						<p>
							<label>
								<input type="radio" name="mcp_mode" value="read" <?php checked( $mode, McpSettings::MODE_READ ); ?> />
								<?php esc_html_e( '唯讀，可以查看資料和預覽電子報', 'now-mailer' ); ?>
							</label>
							<br />
							<label>
								<input type="radio" name="mcp_mode" value="write" <?php checked( $mode, McpSettings::MODE_WRITE ); ?> />
								<?php esc_html_e( '可寫，可以修改資料、排程和寄送郵件', 'now-mailer' ); ?>
							</label>
						</p>
					</fieldset>

					<p class="submit">
						<button type="submit" class="button button-primary"><?php esc_html_e( '儲存 MCP 設定', 'now-mailer' ); ?></button>
					</p>
				</form>
			</div>

			<div class="nowcrm-panel nowcrm-panel--danger">
				<h2><?php esc_html_e( '資料與隱私', 'now-mailer' ); ?></h2>
				<p><?php esc_html_e( '連線後，你授權的 AI 工具可讀取聯絡人、郵件內容和統計資料。', 'now-mailer' ); ?></p>
				<p><?php esc_html_e( '資料由已連線的工具提出請求。關閉 MCP 即可停止所有 AI 工具存取。', 'now-mailer' ); ?></p>
			</div>

			<div class="nowcrm-panel">
				<h2><?php esc_html_e( '連線範例', 'now-mailer' ); ?></h2>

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
