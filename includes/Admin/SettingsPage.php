<?php
/**
 * Settings screen: general/Woo, email/SES, custom fields, system.
 *
 * Each tab owns one save scope. The abandoned-cart toggle and reminder template
 * stay on the cart screen; this page links there instead of duplicating them.
 *
 * @package NowCRM
 */

namespace NowCRM\Admin;

use NowCRM\Contacts\ContactRepository;
use NowCRM\Email\Queue;
use NowCRM\Orders\OrderLinkRepository;
use NowCRM\Support\Capabilities;
use NowCRM\Support\Schema;
use NowCRM\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	private const TAB_GENERAL = 'general';
	private const TAB_EMAIL   = 'email';
	private const TAB_FIELDS  = 'fields';
	private const TAB_SYSTEM  = 'system';

	/**
	 * Render the settings form and system status.
	 */
	public static function render(): void {
		if ( ! Capabilities::can_manage_settings() ) {
			wp_die(
				esc_html__( '您沒有權限檢視設定。', 'now-mailer' ),
				'',
				array( 'response' => 403 )
			);
		}

		$tabs = array(
			self::TAB_GENERAL => __( '一般與 WooCommerce', 'now-mailer' ),
			self::TAB_EMAIL   => __( '寄送與 SES', 'now-mailer' ),
			self::TAB_FIELDS  => __( '自訂欄位', 'now-mailer' ),
			self::TAB_SYSTEM  => __( '系統', 'now-mailer' ),
		);

		$tab = Menu::query( 'tab' );

		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = self::TAB_GENERAL;
		}

		$settings = Settings::all();
		$form_url = admin_url( 'admin-post.php' );
		?>
		<div class="wrap nowcrm-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( '設定', 'now-mailer' ); ?></h1>
			<hr class="wp-header-end" />

			<?php Actions::render_notice(); ?>

			<nav class="nowcrm-contact-tabs" aria-label="<?php esc_attr_e( '設定分區', 'now-mailer' ); ?>">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a class="nowcrm-contact-tabs__item"
						href="<?php echo esc_url( Menu::page_url( Menu::SETTINGS_SLUG, self::TAB_GENERAL === $key ? array() : array( 'tab' => $key ) ) ); ?>"
						<?php echo $key === $tab ? 'aria-current="page"' : ''; ?>>
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php if ( self::TAB_GENERAL === $tab ) : ?>
				<form method="post" action="<?php echo esc_url( $form_url ); ?>" class="nowcrm-panel">
					<input type="hidden" name="action" value="nowcrm_save_settings" />
					<input type="hidden" name="redirect_page" value="<?php echo esc_attr( Menu::SETTINGS_SLUG ); ?>" />
					<input type="hidden" name="settings_scope" value="general" />
					<?php wp_nonce_field( 'nowcrm_save_settings' ); ?>

					<h2><?php esc_html_e( '一般與 WooCommerce', 'now-mailer' ); ?></h2>
					<div class="nowcrm-toggles">
						<div class="nowcrm-toggle">
							<label for="nowcrm-setting-woo-sync-enabled">
								<input type="checkbox" id="nowcrm-setting-woo-sync-enabled" name="woo_sync_enabled" value="1"
									<?php checked( (bool) $settings['woo_sync_enabled'] ); ?> />
								<span class="nowcrm-toggle__label"><?php esc_html_e( '啟用 WooCommerce 訂單同步', 'now-mailer' ); ?></span>
							</label>
							<p class="description"><?php esc_html_e( '建立或更新訂單時，同步顧客資料與訂單。舊訂單的同步方式請見「工具與遷移」。', 'now-mailer' ); ?></p>
						</div>
						<div class="nowcrm-toggle">
							<label for="nowcrm-setting-auto-subscribe">
								<input type="checkbox" id="nowcrm-setting-auto-subscribe" name="auto_subscribe_new_woo_contacts" value="1"
									<?php checked( (bool) $settings['auto_subscribe_new_woo_contacts'] ); ?> />
								<span class="nowcrm-toggle__label"><?php esc_html_e( '新 WooCommerce 顧客自動訂閱', 'now-mailer' ); ?></span>
							</label>
							<p class="description"><?php esc_html_e( '結帳頁未顯示訂閱選項，且站台未要求雙重確認時，才會自動訂閱新聯絡人。', 'now-mailer' ); ?></p>
						</div>
						<div class="nowcrm-toggle">
							<label for="nowcrm-setting-checkout-consent">
								<input type="checkbox" id="nowcrm-setting-checkout-consent" name="show_checkout_subscription_checkbox" value="1"
									<?php checked( (bool) $settings['show_checkout_subscription_checkbox'] ); ?> />
								<span class="nowcrm-toggle__label"><?php esc_html_e( '結帳頁顯示訂閱勾選框', 'now-mailer' ); ?></span>
							</label>
							<p class="description"><?php esc_html_e( '結帳頁的「訂閱電子報」預設不勾選。新顧客勾選即同意訂閱，未勾選就不訂閱。既有聯絡人的訂閱狀態維持原樣。', 'now-mailer' ); ?></p>
						</div>
					</div>

					<p class="description">
						<?php esc_html_e( '新顧客勾選訂閱後，若「同意與偏好」的站台或名單設定要求雙重確認，會先收到確認信。確認前只會收到交易相關郵件。', 'now-mailer' ); ?>
					</p>

					<p class="submit">
						<button type="submit" class="button button-primary"><?php esc_html_e( '儲存設定', 'now-mailer' ); ?></button>
					</p>
				</form>

				<div class="nowcrm-panel">
					<h2><?php esc_html_e( '相關設定', 'now-mailer' ); ?></h2>
					<ul class="nowcrm-meta">
						<li><span><?php esc_html_e( '同意與偏好', 'now-mailer' ); ?></span>
							<a href="<?php echo esc_url( Menu::page_url( ConsentSettings::SLUG ) ); ?>"><?php esc_html_e( '雙重確認、偏好中心、郵件頁尾', 'now-mailer' ); ?></a></li>
						<li><span><?php esc_html_e( '購物車放棄', 'now-mailer' ); ?></span>
							<a href="<?php echo esc_url( Menu::page_url( Menu::CART_SLUG, array( 'tab' => 'settings' ) ) ); ?>"><?php esc_html_e( '購物車擷取與提醒設定', 'now-mailer' ); ?></a></li>
						<li><span><?php esc_html_e( 'Webhook', 'now-mailer' ); ?></span>
							<a href="<?php echo esc_url( Menu::page_url( WebhooksPage::SLUG ) ); ?>"><?php esc_html_e( '對外通知與簽章', 'now-mailer' ); ?></a></li>
						<li><span><?php esc_html_e( 'API 金鑰', 'now-mailer' ); ?></span>
							<a href="<?php echo esc_url( Menu::page_url( ApiKeysPage::SLUG ) ); ?>"><?php esc_html_e( '管理應用程式密碼', 'now-mailer' ); ?></a></li>
						<li><span><?php esc_html_e( '工具與遷移', 'now-mailer' ); ?></span>
							<a href="<?php echo esc_url( Menu::page_url( Menu::TOOLS_SLUG ) . '#' . ToolsPage::FLUENTCRM_ANCHOR ); ?>"><?php esc_html_e( '匯入 FluentCRM 資料、檢查資料表與 WooCommerce 訂單', 'now-mailer' ); ?></a></li>
					</ul>
				</div>
				<div class="nowcrm-panel">
					<h2><?php esc_html_e( 'NOW Store', 'now-mailer' ); ?></h2>
					<p><?php esc_html_e( '想用自己的品牌開店？到 NOW Store 了解品牌官網開店方案，並預約開店通知。', 'now-mailer' ); ?></p>
					<p><a href="https://nowstore.app/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '認識 NOW Store', 'now-mailer' ); ?></a></p>
				</div>
			<?php elseif ( self::TAB_EMAIL === $tab ) : ?>
				<form method="post" action="<?php echo esc_url( $form_url ); ?>" class="nowcrm-panel">
					<input type="hidden" name="action" value="nowcrm_save_settings" />
					<input type="hidden" name="redirect_page" value="<?php echo esc_attr( Menu::SETTINGS_SLUG ); ?>" />
					<input type="hidden" name="settings_scope" value="email" />
					<?php wp_nonce_field( 'nowcrm_save_settings' ); ?>

					<h2><?php esc_html_e( '寄送', 'now-mailer' ); ?></h2>
					<div class="nowcrm-toggles">
						<div class="nowcrm-toggle">
							<label for="nowcrm-setting-sending">
								<input type="checkbox" id="nowcrm-setting-sending" name="email_sending_enabled" value="1"
									<?php checked( (bool) $settings['email_sending_enabled'] ); ?> />
								<span class="nowcrm-toggle__label"><?php esc_html_e( '啟用實際寄送', 'now-mailer' ); ?></span>
							</label>
							<p class="description"><?php esc_html_e( '關閉時，待寄送的郵件會留在佇列。開啟後，系統會依下方選擇的方式處理郵件。', 'now-mailer' ); ?></p>
						</div>
						<div class="nowcrm-toggle">
							<label for="nowcrm-setting-campaign-tracking">
								<input type="checkbox" id="nowcrm-setting-campaign-tracking" name="campaign_tracking_enabled" value="1"
									<?php checked( (bool) $settings['campaign_tracking_enabled'] ); ?> />
								<span class="nowcrm-toggle__label"><?php esc_html_e( '追蹤電子報開信與點擊', 'now-mailer' ); ?></span>
							</label>
							<p class="description"><?php esc_html_e( '適用於電子報、購物車提醒和自訂郵件。郵件程式可能預先載入圖片，開信數僅供參考。', 'now-mailer' ); ?></p>
						</div>
						<div class="nowcrm-toggle">
							<label for="nowcrm-setting-sequence-tracking">
								<input type="checkbox" id="nowcrm-setting-sequence-tracking" name="sequence_tracking_enabled" value="1"
									<?php checked( (bool) $settings['sequence_tracking_enabled'] ); ?> />
								<span class="nowcrm-toggle__label"><?php esc_html_e( '追蹤序列開信與點擊', 'now-mailer' ); ?></span>
							</label>
							<p class="description"><?php esc_html_e( '開啟後，只追蹤新排入佇列的序列郵件。', 'now-mailer' ); ?></p>
						</div>
					</div>

					<table class="form-table" role="presentation"><tbody>
						<tr>
							<th><label for="nowcrm-attribution-window"><?php esc_html_e( '歸因窗口（天）', 'now-mailer' ); ?></label></th>
							<td><input type="number" id="nowcrm-attribution-window" name="attribution_window_days" min="1" max="90" value="<?php echo esc_attr( (string) $settings['attribution_window_days'] ); ?>">
								<p class="description"><?php esc_html_e( '點擊站內連結後，在這段時間內完成的訂單會歸因給該封郵件。', 'now-mailer' ); ?></p></td>
						</tr>
					</tbody></table>

					<table class="form-table" role="presentation"><tbody>
						<tr>
							<th><label for="nowcrm-transport"><?php esc_html_e( '寄送方式', 'now-mailer' ); ?></label></th>
							<td>
								<select id="nowcrm-transport" name="email_transport">
									<option value="wp_mail" <?php selected( $settings['email_transport'], 'wp_mail' ); ?>><?php esc_html_e( '使用站台郵件服務', 'now-mailer' ); ?></option>
									<option value="capture" <?php selected( $settings['email_transport'], 'capture' ); ?>><?php esc_html_e( '本機測試（只留紀錄）', 'now-mailer' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( '本機測試只留下紀錄，不會寄出郵件。', 'now-mailer' ); ?></p>
							</td>
						</tr>
						<tr><th><label for="nowcrm-from-name"><?php esc_html_e( '寄件者名稱', 'now-mailer' ); ?></label></th>
							<td><input type="text" id="nowcrm-from-name" class="regular-text" name="email_from_name" value="<?php echo esc_attr( (string) $settings['email_from_name'] ); ?>"></td></tr>
						<tr><th><label for="nowcrm-from-address"><?php esc_html_e( '寄件者 Email', 'now-mailer' ); ?></label></th>
							<td><input type="email" id="nowcrm-from-address" class="regular-text" name="email_from_address" value="<?php echo esc_attr( (string) $settings['email_from_address'] ); ?>">
								<p class="description"><?php esc_html_e( '使用 Amazon SES 時，請填寫已驗證的寄件地址。留空會使用站台的預設地址。', 'now-mailer' ); ?></p></td></tr>
						<tr><th><label for="nowcrm-reply-to"><?php esc_html_e( '回覆地址', 'now-mailer' ); ?></label></th>
							<td><input type="email" id="nowcrm-reply-to" class="regular-text" name="email_reply_to" value="<?php echo esc_attr( (string) $settings['email_reply_to'] ); ?>"></td></tr>
						<tr><th><label for="nowcrm-batch"><?php esc_html_e( '每批寄送數', 'now-mailer' ); ?></label></th>
							<td><input type="number" id="nowcrm-batch" name="email_batch_size" min="1" max="500" value="<?php echo esc_attr( (string) $settings['email_batch_size'] ); ?>"></td></tr>
						<tr><th><label for="nowcrm-throttle"><?php esc_html_e( '每秒上限', 'now-mailer' ); ?></label></th>
							<td><input type="number" id="nowcrm-throttle" name="email_throttle_per_second" min="1" max="100" value="<?php echo esc_attr( (string) $settings['email_throttle_per_second'] ); ?>">
								<p class="description"><?php esc_html_e( '請依郵件服務的額度設定，並保留訂單通知等交易郵件的寄送量。', 'now-mailer' ); ?></p></td></tr>
						<tr><th><label for="nowcrm-attempts"><?php esc_html_e( '新郵件最大嘗試次數', 'now-mailer' ); ?></label></th>
							<td><input type="number" id="nowcrm-attempts" name="email_max_attempts" min="1" max="10" value="<?php echo esc_attr( (string) $settings['email_max_attempts'] ); ?>" aria-describedby="nowcrm-attempts-desc">
								<p class="description" id="nowcrm-attempts-desc"><?php esc_html_e( '新上限只適用於之後排入的郵件。「結果不明」的郵件需逐筆確認。手動重試可能讓收件人收到重複郵件。', 'now-mailer' ); ?></p></td></tr>
						<tr><th><label for="nowcrm-lease"><?php esc_html_e( '寄送工作保留時間（分鐘）', 'now-mailer' ); ?></label></th>
							<td><input type="number" id="nowcrm-lease" name="email_lease_minutes" min="1" max="60" value="<?php echo esc_attr( (string) $settings['email_lease_minutes'] ); ?>"></td></tr>
					</tbody></table>

					<h2><?php esc_html_e( 'Amazon SES 寄送通知', 'now-mailer' ); ?></h2>
					<table class="form-table" role="presentation"><tbody>
						<tr><th><label for="nowcrm-ses-configuration-set"><?php esc_html_e( 'Configuration Set（選填）', 'now-mailer' ); ?></label></th>
							<td><input type="text" id="nowcrm-ses-configuration-set" class="regular-text" name="ses_configuration_set" maxlength="64" pattern="[A-Za-z0-9_-]*" value="<?php echo esc_attr( (string) $settings['ses_configuration_set'] ); ?>" aria-describedby="nowcrm-ses-configuration-set-desc">
								<p class="description" id="nowcrm-ses-configuration-set-desc"><?php esc_html_e( '請填寫已在 Amazon SES 建立的 Configuration Set。填錯名稱可能導致 SES 拒絕寄送。留空會使用寄件身分或帳號的預設設定。', 'now-mailer' ); ?></p></td></tr>
						<tr><th><label for="nowcrm-ses-topic"><?php esc_html_e( '允許的 Topic ARN', 'now-mailer' ); ?></label></th>
							<td><input type="text" id="nowcrm-ses-topic" class="large-text" name="ses_topic_arn" value="<?php echo esc_attr( (string) $settings['ses_topic_arn'] ); ?>" aria-describedby="nowcrm-ses-topic-desc">
								<p class="description" id="nowcrm-ses-topic-desc"><?php esc_html_e( '填入允許的 SNS 主題 ARN，多個主題以逗號分隔。留空時不接收寄送通知。', 'now-mailer' ); ?></p></td></tr>
					</tbody></table>

					<p class="description">
						<?php esc_html_e( 'SES 通知會補充已送達、退信和投訴等結果。寄送紀錄中的「已送出」表示郵件服務已接收這封信。', 'now-mailer' ); ?>
					</p>
					<p class="description">
						<a href="<?php echo esc_url( Menu::page_url( Menu::EMAIL_SLUG, array( 'tab' => EmailLogPage::TAB_DIAGNOSTICS ) ) ); ?>"><?php esc_html_e( '查看寄送紀錄的診斷', 'now-mailer' ); ?></a>
					</p>

					<p class="submit">
						<button type="submit" class="button button-primary"><?php esc_html_e( '儲存設定', 'now-mailer' ); ?></button>
					</p>
				</form>
			<?php elseif ( self::TAB_FIELDS === $tab ) : ?>
				<?php CustomFields::render_settings_panel(); ?>
			<?php else : ?>
				<?php
				$contacts   = new ContactRepository();
				$orders     = new OrderLinkRepository();
				$counts     = $contacts->count_by_status();
				$total      = array_sum( $counts );
				$order_rows = $orders->count();
				$counted    = $orders->count( true );
				$installed  = (string) get_option( Schema::VERSION_OPTION, '' );
				$queue      = ( new Queue() )->status();
				?>
				<div class="nowcrm-panel">
					<h2><?php esc_html_e( '系統狀態', 'now-mailer' ); ?></h2>
					<ul class="nowcrm-meta">
						<li><span><?php esc_html_e( '資料表版本', 'now-mailer' ); ?></span>
							<strong><?php echo esc_html( ( '' !== $installed ? $installed : '—' ) . ' / ' . Schema::VERSION ); ?></strong></li>
						<li><span><?php esc_html_e( '聯絡人總數', 'now-mailer' ); ?></span><strong><?php echo esc_html( (string) (int) $total ); ?></strong></li>
						<li><span><?php esc_html_e( '訂單連結數', 'now-mailer' ); ?></span><strong><?php echo esc_html( (string) $order_rows ); ?></strong></li>
						<li><span><?php esc_html_e( '計入營收的訂單', 'now-mailer' ); ?></span><strong><?php echo esc_html( (string) $counted ); ?></strong></li>
						<li><span><?php esc_html_e( '郵件（等待寄送／已送出／失敗）', 'now-mailer' ); ?></span>
							<strong><?php echo esc_html( $queue['queued'] . ' / ' . $queue['accepted'] . ' / ' . $queue['failed'] ); ?></strong></li>
					</ul>
					<p class="description">
						<?php esc_html_e( '詳細寄送狀態與抑制名單請見「寄送紀錄」。', 'now-mailer' ); ?>
					</p>
				</div>

				<div class="nowcrm-panel">
					<h2><?php esc_html_e( '寄送診斷及佇列', 'now-mailer' ); ?></h2>
					<p class="description"><?php esc_html_e( '手動處理一批佇列仍需要「啟用實際寄送」。處理後會留在寄送紀錄。', 'now-mailer' ); ?></p>
					<p><a class="button" href="<?php echo esc_url( Menu::page_url( Menu::EMAIL_SLUG, array( 'tab' => EmailLogPage::TAB_DIAGNOSTICS ) ) ); ?>"><?php esc_html_e( '開啟寄送診斷', 'now-mailer' ); ?></a></p>
				</div>

				<div class="nowcrm-panel nowcrm-panel--hint">
					<h2><?php esc_html_e( 'CLI', 'now-mailer' ); ?></h2>
					<pre><code>wp nowcrm status
wp nowcrm email status
wp nowcrm email worker
wp nowcrm campaign list
wp nowcrm cart list</code></pre>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
