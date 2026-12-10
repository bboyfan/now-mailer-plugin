<?php
/**
 * Server-rendered automation editor.
 *
 * The canvas is a compact sequence of summary cards. Each card body is rendered
 * inside the form (no-JS fallback) and moved into the right-side drawer by the
 * inline script; values and listeners stay on the original nodes. The browser
 * posts one JSON step array; the repository validates it again.
 *
 * @package NowCRM
 */

namespace NowCRM\Admin;

use NowCRM\Automation\ActionRegistry;
use NowCRM\Automation\AutomationRepository;
use NowCRM\Automation\RunRepository;
use NowCRM\Automation\TriggerRegistry;
use NowCRM\Cart\Automation as CartAutomation;
use NowCRM\Companies\CompanyRepository;
use NowCRM\Contacts\AdvancedFilters;
use NowCRM\Contacts\NoteRepository;
use NowCRM\Contacts\Status;
use NowCRM\Sequences\SequenceRepository;
use NowCRM\Support\Capabilities;
use NowCRM\Terms\TermRepository;

defined( 'ABSPATH' ) || exit;

final class AutomationEditorPage {

	/**
	 * Terms for the editor selects.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private static ?array $terms_cache = null;

	/**
	 * Companies for the editor selects.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private static ?array $companies_cache = null;

	/**
	 * Automation ID of the editor page, for the shared email tools scope.
	 */
	private static int $source_id = 0;

	/**
	 * Active sequences for the action select.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private static ?array $sequences_cache = null;

	/**
	 * Enqueue the automation editor script and localized configuration.
	 */
	public static function enqueue(): void {
		$kind_labels = array(
			'action'    => __( '動作', 'now-mailer' ),
			'wait'      => __( '等待', 'now-mailer' ),
			'email'     => 'Email',
			'condition' => __( '條件分支', 'now-mailer' ),
			'split'     => __( '分流（A／B）', 'now-mailer' ),
			'goal'      => __( '目標', 'now-mailer' ),
			'end'       => __( '結束', 'now-mailer' ),
		);

		$trigger_descriptions = array();

		foreach ( array_keys( TriggerRegistry::triggers() ) as $trigger_key ) {
			$trigger_descriptions[ $trigger_key ] = TriggerRegistry::description( $trigger_key );
		}

		$lookup = FilterLookupAssets::enqueue();

		wp_enqueue_script(
			'nowcrm-automation-editor',
			plugins_url( 'assets/js/automation-editor.js', NOWCRM_FILE ),
			array( $lookup ),
			(string) filemtime( NOWCRM_DIR . '/assets/js/automation-editor.js' ),
			true
		);
		wp_localize_script(
			'nowcrm-automation-editor',
			'nowcrmAutomationEditorConfig',
			array(
				'labels'              => $kind_labels,
				'actionLabels'        => ActionRegistry::actions(),
				'goalEventLabels'     => AutomationRepository::goal_events(),
				'triggerDescriptions' => $trigger_descriptions,
				'strings'             => array(
					'saveFailed'    => __( '儲存失敗，請檢查欄位後再試。', 'now-mailer' ),
					'dirty'         => __( '未儲存變更', 'now-mailer' ),
					'clean'         => __( '已儲存', 'now-mailer' ),
					'saving'        => __( '儲存中…', 'now-mailer' ),
					'lateEdit'      => __( '已儲存，但儲存期間還有新變更尚未寫入。', 'now-mailer' ),
					'frameLoading'  => __( '正在載入 Gutenberg 編輯器…', 'now-mailer' ),
					'frameFailed'   => __( 'Gutenberg 編輯器載入失敗，請重新載入頁面。', 'now-mailer' ),
					'deleteConfirm' => __( '移除這個步驟？', 'now-mailer' ),
					'invalidAlert'  => __( '請修正標示的欄位：條件需要完整的欄位、運算子與值；目標需要名單／標籤或狀態；等待、逾時與分流權重必須是範圍內的整數。', 'now-mailer' ),
					'missingName'   => __( '請輸入自動化名稱。', 'now-mailer' ),
					'integer'       => __( '請輸入整數。', 'now-mailer' ),
					'integerRange'  => __( '請輸入範圍內的整數。', 'now-mailer' ),
					'splitTotal'    => __( 'A＋B 權重必須是 0–100 的整數且合計 100。', 'now-mailer' ),
					'goalTarget'    => __( '請選擇目標的名單／標籤或狀態。', 'now-mailer' ),
					'jsonSwitch'    => __( '進階 JSON 目前是唯一來源。要改用視覺化編輯並覆蓋 JSON 嗎？', 'now-mailer' ),
					'visualMode'    => __( '視覺化條件', 'now-mailer' ),
					'jsonMode'      => __( '進階 JSON 模式', 'now-mailer' ),
					'unreachable'   => __( '上方已有結束步驟，不會執行。', 'now-mailer' ),
					'terminal'      => __( '流程在此結束，之後的步驟不會執行。', 'now-mailer' ),
					'reload'        => __( '重新載入', 'now-mailer' ),
					'frameTitle'    => __( 'Gutenberg 內容編輯器', 'now-mailer' ),
				),
				'text'                => array(
					'chooseField'    => __( '選擇欄位', 'now-mailer' ),
					'lookupSearch'   => __( '輸入關鍵字搜尋…', 'now-mailer' ),
					'chooseOperator' => __( '選擇運算子', 'now-mailer' ),
					'remove'         => __( '移除', 'now-mailer' ),
					'addRow'         => __( '＋ 新增條件', 'now-mailer' ),
					'addGroup'       => __( '＋ 新增群組（OR）', 'now-mailer' ),
					'or'             => __( '或 (OR)', 'now-mailer' ),
					/* translators: %d: group number. */
					'group'          => __( '群組 %d（條件之間：AND）', 'now-mailer' ),
					'field'          => __( '欄位', 'now-mailer' ),
					'operator'       => __( '運算子', 'now-mailer' ),
					'value'          => __( '值', 'now-mailer' ),
					'fields'         => __( '個欄位', 'now-mailer' ),
					'empty'          => __( '至少要有一個完整條件：欄位、運算子與值。', 'now-mailer' ),
					'incomplete'     => __( '有條件尚未填完，請補上欄位、運算子與值。', 'now-mailer' ),
					'dirtyLost'      => __( '有未儲存的變更，這個操作不會儲存它們。要繼續嗎？', 'now-mailer' ),
					'badJson'        => __( '進階 JSON 格式不正確。', 'now-mailer' ),
					'dateHint'       => __( 'YYYY-MM-DD，或天數', 'now-mailer' ),
					'noWait'         => __( '不等待', 'now-mailer' ),
					'waitPrefix'     => __( '等待 ', 'now-mailer' ),
					'noSubject'      => __( '尚未設定主旨', 'now-mailer' ),
					'flowEnd'        => __( '流程結束', 'now-mailer' ),
					'groups'         => __( '組條件', 'now-mailer' ),
					'conditions'     => __( '個條件', 'now-mailer' ),
					'required'       => __( '必經', 'now-mailer' ),
					'optional'       => __( '選用', 'now-mailer' ),
					'timeout'        => __( '逾時 ', 'now-mailer' ),
					'unsupported'    => __( '這份 JSON 含有視覺化無法表示的條件，已保留 JSON 模式，未覆寫內容。', 'now-mailer' ),
				),
				'durationUnits'       => array(
					'day'    => __( '天', 'now-mailer' ),
					'hour'   => __( '小時', 'now-mailer' ),
					'minute' => __( '分', 'now-mailer' ),
					'second' => __( '秒', 'now-mailer' ),
				),
			)
		);
	}

	/**
	 * Render the editor.
	 */
	public static function render(): void {
		if ( ! Capabilities::can_manage_contacts() ) {
			wp_die( esc_html__( '沒有權限。', 'now-mailer' ), '', array( 'response' => 403 ) );
		}

		$id         = absint( Menu::query( 'id' ) );
		$repository = new AutomationRepository();
		$automation = $repository->get( $id );

		if ( ! $automation ) {
			printf(
				'<div class="wrap nowcrm-wrap"><div class="notice notice-error"><p>%s</p> <a href="%s">%s</a></div></div>',
				esc_html__( '找不到自動化。', 'now-mailer' ),
				esc_url( Menu::page_url( Menu::AUTOMATIONS_SLUG ) ),
				esc_html__( '返回列表', 'now-mailer' )
			);

			return;
		}

		$steps    = $repository->nested_steps( $id );
		$config   = (array) $automation['trigger_config'];
		$entry    = (array) $automation['entry_config'];
		$counts   = $repository->run_counts( $id );
		$terms    = self::terms();
		self::$source_id = $id;
		$trigger_key = (string) $automation['trigger_key'];
		$status      = (string) $automation['status'];
		$live          = (int) ( $counts[ RunRepository::STATUS_ACTIVE ] ?? 0 ) + (int) ( $counts[ RunRepository::STATUS_WAITING ] ?? 0 );
		$filter_groups = self::trigger_filter_groups( $trigger_key );

		$form_url = admin_url( 'admin-post.php' );
		$list_url = Menu::page_url( Menu::AUTOMATIONS_SLUG );
		$runs_url = Menu::page_url( Menu::AUTOMATION_RUNS_SLUG, array( 'id' => $id ) );
		$chips    = self::trigger_chips( $config, $entry );
		$cart_owner = TriggerRegistry::CART_ABANDONED === $trigger_key
			? CartAutomation::resolve_owner()
			: array();
		$trigger_groups_data = array();

		foreach ( array_keys( TriggerRegistry::triggers() ) as $key ) {
			$trigger_groups_data[ $key ] = self::trigger_filter_groups( $key );
		}

		$status_labels = array();

		foreach ( Status::all() as $status_option ) {
			$status_labels[ $status_option ] = Status::label( $status_option );
		}

		$order_statuses    = TriggerRegistry::order_statuses();
		$order_from        = array_map( 'sanitize_key', (array) ( $config['order_status_from'] ?? array() ) );
		$order_to          = array_map( 'sanitize_key', (array) ( $config['order_status_to'] ?? array() ) );
		$order_products    = array_map( 'absint', (array) ( $config['order_product_ids'] ?? array() ) );
		$order_categories  = array_map( 'absint', (array) ( $config['order_category_ids'] ?? array() ) );

		$chip_data = array(
			'statuses'  => $status_labels,
			'terms'     => self::term_name_map(),
			'termTypes' => array(
				TermRepository::TYPE_LIST => __( '名單', 'now-mailer' ),
				TermRepository::TYPE_TAG  => __( '標籤', 'now-mailer' ),
			),
			'runOnce'   => __( '每位聯絡人只執行一次', 'now-mailer' ),
			'reentry'   => __( '完成後可重新進入', 'now-mailer' ),
			'forceRun'  => __( '未訂閱也執行動作', 'now-mailer' ),
		);

		$metrics = array(
			RunRepository::STATUS_ACTIVE    => __( '執行中', 'now-mailer' ),
			RunRepository::STATUS_WAITING   => __( '等待中', 'now-mailer' ),
			RunRepository::STATUS_COMPLETED => __( '已完成', 'now-mailer' ),
			RunRepository::STATUS_FAILED    => __( '失敗', 'now-mailer' ),
		);
		?>
		<div class="wrap nowcrm-wrap nowcrm-automation">
			<div class="nowcrm-automation__topbar">
				<nav class="nowcrm-automation__crumbs" aria-label="<?php esc_attr_e( '麵包屑', 'now-mailer' ); ?>">
					<a href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( '自動化', 'now-mailer' ); ?></a>
					<span class="nowcrm-automation__crumb-sep" aria-hidden="true">/</span>
					<span><?php echo esc_html( (string) $automation['name'] ); ?></span>
				</nav>

				<div class="nowcrm-automation__topbar-actions">
					<span class="nowcrm-automation__status nowcrm-automation__status--<?php echo esc_attr( $status ); ?>">
						<span class="nowcrm-automation__status-dot" aria-hidden="true"></span>
						<?php echo esc_html( AutomationListPage::status_label( $status ) ); ?>
					</span>

					<span class="nowcrm-automation__live<?php echo $live > 0 ? ' is-live' : ''; ?>" data-role="live-indicator">
						<span class="nowcrm-automation__live-dot" aria-hidden="true"></span>
						<?php
						printf(
							/* translators: %d: active plus waiting automation runs. */
							esc_html__( '%d 執行中／等待中', 'now-mailer' ),
							(int) $live
						);
						?>
					</span>

					<a class="button" href="<?php echo esc_url( $runs_url ); ?>"><?php esc_html_e( '執行紀錄', 'now-mailer' ); ?></a>

					<?php if ( AutomationRepository::STATUS_ACTIVE === $status ) : ?>
						<form method="post" action="<?php echo esc_url( $form_url ); ?>" class="nowcrm-automation__inline-form">
							<input type="hidden" name="action" value="nowcrm_set_automation_status" />
							<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>" />
							<input type="hidden" name="return" value="editor" />
							<input type="hidden" name="status" value="paused" />
							<?php wp_nonce_field( 'nowcrm_set_automation_status' ); ?>
							<button type="submit" class="button"><?php esc_html_e( '暫停', 'now-mailer' ); ?></button>
						</form>
					<?php else : ?>
						<button type="submit" form="nowcrm-automation-form" class="button" name="save_status" value="active"
							data-automation-activate><?php esc_html_e( '啟用', 'now-mailer' ); ?></button>
					<?php endif; ?>

					<details class="nowcrm-automation__menu">
						<summary class="button"><?php esc_html_e( '更多', 'now-mailer' ); ?></summary>
						<div class="nowcrm-automation__menu-panel">
							<a href="<?php echo esc_url( $runs_url ); ?>"><?php esc_html_e( '執行紀錄', 'now-mailer' ); ?></a>
							<?php if ( AutomationRepository::STATUS_DRAFT !== $status ) : ?>
								<form method="post" action="<?php echo esc_url( $form_url ); ?>">
									<input type="hidden" name="action" value="nowcrm_set_automation_status" />
									<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>" />
									<input type="hidden" name="return" value="editor" />
									<input type="hidden" name="status" value="draft" />
									<?php wp_nonce_field( 'nowcrm_set_automation_status' ); ?>
									<button type="submit" class="button-link"><?php esc_html_e( '轉為草稿', 'now-mailer' ); ?></button>
								</form>
							<?php endif; ?>
							<form method="post" action="<?php echo esc_url( $form_url ); ?>">
								<input type="hidden" name="action" value="nowcrm_duplicate_automation" />
								<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>" />
								<?php wp_nonce_field( 'nowcrm_duplicate_automation' ); ?>
								<button type="submit" class="button-link"><?php esc_html_e( '複製自動化', 'now-mailer' ); ?></button>
							</form>
							<form method="post" action="<?php echo esc_url( $form_url ); ?>" onsubmit="return confirm('<?php echo esc_js( __( '刪除自動化也會刪除所有執行紀錄。確定要刪除嗎？', 'now-mailer' ) ); ?>');" data-confirm="<?php echo esc_attr( __( '刪除自動化也會刪除所有執行紀錄，任何未儲存的變更都不會保留。確定要刪除嗎？', 'now-mailer' ) ); ?>">
								<input type="hidden" name="action" value="nowcrm_delete_automation" />
								<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>" />
								<?php wp_nonce_field( 'nowcrm_delete_automation' ); ?>
								<button type="submit" class="button-link button-link-delete"><?php esc_html_e( '刪除自動化', 'now-mailer' ); ?></button>
							</form>
						</div>
					</details>

					<button type="submit" form="nowcrm-automation-form" class="button button-primary" data-role="save-button" data-testid="automation-save"><?php esc_html_e( '儲存', 'now-mailer' ); ?></button>
					<span class="nowcrm-automation__save-state" data-save-state role="status"><?php esc_html_e( '已儲存', 'now-mailer' ); ?></span>
				</div>
			</div>

			<header class="nowcrm-automation__hero">
				<h1 class="nowcrm-automation__title"><?php echo esc_html( (string) $automation['name'] ); ?></h1>
				<p class="nowcrm-automation__meta">
					<span><?php echo esc_html( AutomationListPage::trigger_label( $trigger_key ) ); ?></span>
					<span class="nowcrm-automation__meta-sep" aria-hidden="true">·</span>
					<span>
						<?php
						printf(
							/* translators: %s: last update time. */
							esc_html__( '更新 %s', 'now-mailer' ),
							esc_html( Menu::format_datetime( (string) $automation['updated_at'] ) )
						);
						?>
					</span>
				</p>
			</header>

			<?php Actions::render_notice(); ?>

			<?php if ( TriggerRegistry::CART_ABANDONED === $trigger_key ) : ?>
				<?php
				$owner_id     = (int) ( $cart_owner['automation_id'] ?? 0 );
				$owner_valid  = ! empty( $cart_owner['valid'] );
				$managed_flow = CartAutomation::is_managed( $id );
				$settings_url = Menu::page_url( Menu::CART_SLUG, array( 'tab' => CartPage::TAB_SETTINGS ) );
				?>
				<div class="nowcrm-panel" data-testid="cart-owner">
					<h2><?php esc_html_e( '購物車提醒擁有者', 'now-mailer' ); ?></h2>
					<p>
						<?php if ( $managed_flow ) : ?>
							<?php esc_html_e( '這是系統託管的預設購物車提醒流程；未指定自訂流程的購物車會使用它。', 'now-mailer' ); ?>
						<?php elseif ( $owner_id === $id ) : ?>
							<strong><?php esc_html_e( '這是目前選用的購物車提醒流程。', 'now-mailer' ); ?></strong>
						<?php elseif ( $owner_id > 0 && ! $owner_valid ) : ?>
							<?php esc_html_e( '目前設定的購物車流程無法使用（已暫停、找不到或缺少 Email 步驟）。在你更新設定前，系統不會自動改用其他流程。', 'now-mailer' ); ?>
						<?php elseif ( $owner_id > 0 ) : ?>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: automation ID. */
									__( '目前購物車提醒由自動化 #%d 處理；若要改用本流程，請到購物車設定選取。', 'now-mailer' ),
									$owner_id
								)
							);
							?>
						<?php else : ?>
							<?php esc_html_e( '目前使用受管理預設流程；若要改用本流程，請到購物車設定選取。', 'now-mailer' ); ?>
						<?php endif; ?>
						<?php if ( Capabilities::can_manage_settings() ) : ?>
							<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( '前往購物車設定', 'now-mailer' ); ?></a>
						<?php endif; ?>
					</p>
					<p class="description"><?php esc_html_e( '只有啟用中、觸發事件為「購物車放棄」且包含 Email 步驟的流程可以成為自訂擁有者。', 'now-mailer' ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( $form_url ); ?>" id="nowcrm-automation-form" data-testid="automation-form">
				<input type="hidden" name="action" value="nowcrm_save_automation" />
				<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>" />
				<input type="hidden" name="steps_json" id="nowcrm-steps-json" value="<?php echo esc_attr( (string) wp_json_encode( $steps ) ); ?>" />
				<input type="hidden" name="nowcrm_json" id="nowcrm-json-save" value="" />
				<?php wp_nonce_field( 'nowcrm_save_automation' ); ?>

				<div class="notice notice-error inline" id="nowcrm-automation-error" hidden><p></p></div>

				<div class="nowcrm-automation__layout">
					<section class="nowcrm-automation__canvas" aria-label="<?php esc_attr_e( '自動化流程', 'now-mailer' ); ?>">
						<article class="nowcrm-automation__trigger-card">
							<span class="dashicons dashicons-update nowcrm-automation__trigger-icon" aria-hidden="true"></span>
							<div class="nowcrm-automation__trigger-main">
								<span class="nowcrm-automation__eyebrow"><?php esc_html_e( '觸發', 'now-mailer' ); ?></span>
								<strong data-role="trigger-label"><?php echo esc_html( AutomationListPage::trigger_label( $trigger_key ) ); ?></strong>
								<p class="nowcrm-automation__trigger-desc" data-role="trigger-description"><?php echo esc_html( TriggerRegistry::description( $trigger_key ) ); ?></p>
								<div class="nowcrm-automation__chips" data-role="trigger-chips"<?php echo array() === $chips ? ' hidden' : ''; ?>>
									<?php foreach ( $chips as $chip ) : ?>
										<span class="nowcrm-automation__chip"><?php echo esc_html( $chip ); ?></span>
									<?php endforeach; ?>
								</div>
							</div>
							<a class="button" href="#nowcrm-automation-settings" data-role="edit-trigger"><?php esc_html_e( '編輯觸發', 'now-mailer' ); ?></a>
						</article>

						<div class="nowcrm-step-list nowcrm-automation__flow<?php echo array() === $steps ? ' nowcrm-automation__flow--empty' : ''; ?>" id="nowcrm-steps" data-testid="automation-steps"
							data-nowcrm-conditions="<?php echo esc_attr( (string) wp_json_encode( self::condition_schema() ) ); ?>"
							data-nowcrm-trigger-groups="<?php echo esc_attr( (string) wp_json_encode( $trigger_groups_data ) ); ?>"
							data-nowcrm-chips="<?php echo esc_attr( (string) wp_json_encode( $chip_data ) ); ?>">
							<?php self::render_steps( $steps ); ?>
						</div>

						<p class="nowcrm-automation__flow-empty" data-role="flow-empty"<?php echo array() === $steps ? '' : ' hidden'; ?>>
							<?php esc_html_e( '尚未加入步驟。新增的步驟會放在流程起點，第一個「結束」之前。', 'now-mailer' ); ?>
						</p>

						<button type="button" class="nowcrm-automation__add" id="nowcrm-add-step" data-testid="automation-add-step">
							＋ <?php esc_html_e( '新增步驟', 'now-mailer' ); ?>
						</button>
					</section>

					<aside class="nowcrm-automation__aside">
						<section class="nowcrm-automation__panel">
							<div class="nowcrm-automation__panel-head">
								<h2><?php esc_html_e( '執行概況', 'now-mailer' ); ?></h2>
								<a href="<?php echo esc_url( $runs_url ); ?>"><?php esc_html_e( '全部紀錄', 'now-mailer' ); ?></a>
							</div>
							<div class="nowcrm-automation__metrics">
								<?php foreach ( $metrics as $metric_status => $metric_label ) : ?>
									<a class="nowcrm-automation__metric" href="<?php echo esc_url( Menu::page_url( Menu::AUTOMATION_RUNS_SLUG, array( 'id' => $id, 'run_status' => $metric_status ) ) ); ?>">
										<span class="nowcrm-automation__metric-value"><?php echo esc_html( number_format_i18n( (int) ( $counts[ $metric_status ] ?? 0 ) ) ); ?></span>
										<span class="nowcrm-automation__metric-label"><?php echo esc_html( $metric_label ); ?></span>
									</a>
								<?php endforeach; ?>
							</div>
						</section>

						<section class="nowcrm-automation__panel" id="nowcrm-automation-settings">
							<h2><?php esc_html_e( '自動化設定', 'now-mailer' ); ?></h2>

							<label class="nowcrm-automation__field">
								<span><?php esc_html_e( '名稱', 'now-mailer' ); ?></span>
								<input type="text" name="name" class="regular-text" required="required"
									value="<?php echo esc_attr( (string) $automation['name'] ); ?>" data-testid="automation-name"
									aria-describedby="nowcrm-automation-name-error" />
								<span class="nowcrm-automation__field-error" id="nowcrm-automation-name-error" data-role="name-error" hidden></span>
							</label>

							<label class="nowcrm-automation__field">
								<span><?php esc_html_e( '觸發事件', 'now-mailer' ); ?></span>
								<select name="trigger_key" data-testid="automation-trigger">
									<?php foreach ( TriggerRegistry::triggers() as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $trigger_key, $key ); ?>>
											<?php echo esc_html( $label ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</label>

							<fieldset class="nowcrm-automation__entry">
								<legend><?php esc_html_e( '進入條件', 'now-mailer' ); ?></legend>
								<label>
									<input type="checkbox" name="run_once" value="1" <?php checked( ! empty( $entry['run_once'] ) ); ?> />
									<?php esc_html_e( '每位聯絡人只執行一次（完成後不再進入）', 'now-mailer' ); ?>
								</label>
								<label>
									<input type="checkbox" name="force_run" value="1" <?php checked( ! empty( $entry['force_run'] ) ); ?> />
									<?php esc_html_e( '即使聯絡人未訂閱，也執行動作（Email 仍受寄送門檻限制）', 'now-mailer' ); ?>
								</label>
							</fieldset>

							<div class="nowcrm-automation__filters" data-role="trigger-filters">
								<h3><?php esc_html_e( '觸發篩選（選填）', 'now-mailer' ); ?></h3>
								<p class="description"><?php esc_html_e( '留空表示全部符合。多選以 Ctrl／Command 選取；切換觸發事件時只顯示該事件支援的篩選。', 'now-mailer' ); ?></p>
								<p class="description" data-role="trigger-filters-empty"<?php echo array() === $filter_groups ? '' : ' hidden'; ?>>
									<?php esc_html_e( '此觸發事件沒有額外篩選。', 'now-mailer' ); ?>
								</p>

								<div class="nowcrm-automation__filter-group" data-trigger-group="statuses"<?php echo in_array( 'statuses', $filter_groups, true ) ? '' : ' hidden'; ?>>
									<label class="nowcrm-automation__field">
										<span><?php esc_html_e( '只接受這些狀態', 'now-mailer' ); ?></span>
										<select name="trigger_statuses[]" multiple size="5">
											<?php foreach ( Status::all() as $status_option ) : ?>
												<option value="<?php echo esc_attr( $status_option ); ?>" <?php echo in_array( $status_option, (array) ( $config['statuses'] ?? array() ), true ) ? 'selected' : ''; ?>>
													<?php echo esc_html( Status::label( $status_option ) ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</label>
								</div>

								<div class="nowcrm-automation__filter-group" data-trigger-group="terms"<?php echo in_array( 'terms', $filter_groups, true ) ? '' : ' hidden'; ?>>
									<label class="nowcrm-automation__field">
										<span><?php esc_html_e( '只接受這些名單／標籤', 'now-mailer' ); ?></span>
										<select name="trigger_term_ids[]" multiple size="5">
											<?php foreach ( $terms as $term ) : ?>
												<option value="<?php echo esc_attr( (string) $term['id'] ); ?>" <?php echo in_array( (int) $term['id'], array_map( 'intval', (array) ( $config['term_ids'] ?? array() ) ), true ) ? 'selected' : ''; ?>>
													<?php echo esc_html( ( TermRepository::TYPE_LIST === $term['type'] ? __( '名單', 'now-mailer' ) : __( '標籤', 'now-mailer' ) ) . '：' . $term['name'] ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</label>

									<label class="nowcrm-automation__field">
										<span><?php esc_html_e( '名單／標籤類型', 'now-mailer' ); ?></span>
										<select name="trigger_term_types[]" multiple size="2">
											<?php foreach ( array( TermRepository::TYPE_LIST => __( '名單', 'now-mailer' ), TermRepository::TYPE_TAG => __( '標籤', 'now-mailer' ) ) as $type => $type_label ) : ?>
												<option value="<?php echo esc_attr( $type ); ?>" <?php echo in_array( $type, (array) ( $config['term_types'] ?? array() ), true ) ? 'selected' : ''; ?>>
													<?php echo esc_html( $type_label ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</label>
								</div>

								<div class="nowcrm-automation__filter-group" data-trigger-group="sources"<?php echo in_array( 'sources', $filter_groups, true ) ? '' : ' hidden'; ?>>
									<label class="nowcrm-automation__field">
										<span><?php esc_html_e( '來源（逗號分隔）', 'now-mailer' ); ?></span>
										<input type="text" name="trigger_sources" class="regular-text"
											value="<?php echo esc_attr( implode( ', ', (array) ( $config['sources'] ?? array() ) ) ); ?>"
											placeholder="woocommerce, csv" />
									</label>
								</div>

								<div class="nowcrm-automation__filter-group" data-trigger-group="order_status"<?php echo in_array( 'order_status', $filter_groups, true ) ? '' : ' hidden'; ?>>
									<p class="description"><?php esc_html_e( '只比對本次狀態變更的原狀態與新狀態；留空表示全部。', 'now-mailer' ); ?></p>
									<label class="nowcrm-automation__field">
										<span><?php esc_html_e( '原狀態', 'now-mailer' ); ?></span>
										<select name="trigger_order_status_from[]" multiple size="5">
											<?php foreach ( $order_statuses as $status_key => $status_label ) : ?>
												<option value="<?php echo esc_attr( $status_key ); ?>" <?php echo in_array( $status_key, $order_from, true ) ? 'selected' : ''; ?>>
													<?php echo esc_html( $status_label ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</label>
									<label class="nowcrm-automation__field">
										<span><?php esc_html_e( '新狀態', 'now-mailer' ); ?></span>
										<select name="trigger_order_status_to[]" multiple size="5">
											<?php foreach ( $order_statuses as $status_key => $status_label ) : ?>
												<option value="<?php echo esc_attr( $status_key ); ?>" <?php echo in_array( $status_key, $order_to, true ) ? 'selected' : ''; ?>>
													<?php echo esc_html( $status_label ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</label>
								</div>

								<div class="nowcrm-automation__filter-group" data-trigger-group="order_items"<?php echo in_array( 'order_items', $filter_groups, true ) ? '' : ' hidden'; ?>>
									<p class="description"><?php esc_html_e( '只比對觸發事件的當次訂單。若要判斷聯絡人過去是否買過，請在流程中的「條件分支」使用共用進階篩選。', 'now-mailer' ); ?></p>
									<label class="nowcrm-automation__field">
										<span><?php esc_html_e( '當次訂單包含商品', 'now-mailer' ); ?></span>
										<?php FilterLookupAssets::render( 'woo.products', 'trigger_order_products[]', array_map( 'strval', $order_products ), __( '當次訂單包含商品', 'now-mailer' ) ); ?>
									</label>
									<label class="nowcrm-automation__field">
										<span><?php esc_html_e( '當次訂單包含商品分類', 'now-mailer' ); ?></span>
										<?php FilterLookupAssets::render( 'woo.categories', 'trigger_order_categories[]', array_map( 'strval', $order_categories ), __( '當次訂單包含商品分類', 'now-mailer' ) ); ?>
									</label>
								</div>

								<div class="nowcrm-automation__filter-group" data-trigger-group="conditions">
									<div class="nowcrm-automation__field">
										<span><?php esc_html_e( '觸發前聯絡人條件', 'now-mailer' ); ?></span>
										<p class="description"><?php esc_html_e( '只有符合這些條件的聯絡人才會建立執行；留空表示不限制。條件使用與流程中「條件分支」相同的篩選目錄。', 'now-mailer' ); ?></p>
										<div class="nowcrm-condition-builder" data-role="trigger-condition-builder" data-testid="automation-trigger-condition-builder"></div>
										<p class="description" data-role="trigger-condition-error" role="alert" hidden></p>
										<input type="hidden" name="trigger_conditions_json" data-role="trigger-conditions-json" value="<?php echo esc_attr( array() === (array) ( $config['conditions'] ?? array() ) ? '' : (string) wp_json_encode( $config['conditions'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); ?>" />
									</div>
								</div>
							</div>
						</section>
					</aside>
				</div>
			</form>

			<dialog class="nowcrm-automation-picker" id="nowcrm-step-picker" aria-labelledby="nowcrm-step-picker-title">
				<div class="nowcrm-automation-picker__head">
					<h2 id="nowcrm-step-picker-title"><?php esc_html_e( '新增步驟', 'now-mailer' ); ?></h2>
					<button type="button" class="nowcrm-drawer__close" data-picker-close aria-label="<?php esc_attr_e( '關閉', 'now-mailer' ); ?>">✕</button>
				</div>
				<div class="nowcrm-automation-picker__search">
					<label for="nowcrm-step-picker-search" class="screen-reader-text"><?php esc_html_e( '搜尋步驟', 'now-mailer' ); ?></label>
					<input type="search" id="nowcrm-step-picker-search" data-picker-search
						placeholder="<?php esc_attr_e( '搜尋步驟名稱或說明', 'now-mailer' ); ?>" autocomplete="off" />
				</div>
				<p class="nowcrm-automation-picker__empty" data-picker-empty hidden><?php esc_html_e( '沒有符合的步驟。', 'now-mailer' ); ?></p>
				<?php foreach ( self::picker_groups() as $group_label => $kinds ) : ?>
					<div class="nowcrm-automation-picker__group" data-picker-group>
						<h3><?php echo esc_html( $group_label ); ?></h3>
						<div class="nowcrm-automation-picker__grid">
							<?php foreach ( $kinds as $kind => $description ) : ?>
								<button type="button" class="nowcrm-automation-picker__card" data-picker-kind="<?php echo esc_attr( $kind ); ?>" data-picker-text="<?php echo esc_attr( self::kind_label( $kind ) . ' ' . $description . ' ' . $group_label ); ?>">
									<span class="dashicons <?php echo esc_attr( self::step_icon( $kind ) ); ?>" aria-hidden="true"></span>
									<strong><?php echo esc_html( self::kind_label( $kind ) ); ?></strong>
									<span><?php echo esc_html( $description ); ?></span>
								</button>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</dialog>

			<dialog class="nowcrm-drawer nowcrm-automation-drawer" id="nowcrm-step-drawer" aria-labelledby="nowcrm-step-drawer-title">
				<div class="nowcrm-automation-drawer__panel">
					<header class="nowcrm-drawer__header nowcrm-automation-drawer__head">
						<div class="nowcrm-automation-drawer__heading">
							<span class="nowcrm-automation__eyebrow" data-role="drawer-eyebrow"></span>
							<h2 id="nowcrm-step-drawer-title" data-role="drawer-title"></h2>
						</div>
						<div class="nowcrm-automation-drawer__nav">
							<button type="button" class="button button-small" data-drawer-back hidden><?php esc_html_e( '← 返回', 'now-mailer' ); ?></button>
							<button type="button" class="nowcrm-drawer__close" data-drawer-close aria-label="<?php esc_attr_e( '關閉', 'now-mailer' ); ?>">✕</button>
						</div>
					</header>
					<div class="nowcrm-drawer__body" data-role="drawer-body"></div>
					<p class="nowcrm-automation-drawer__hint"><?php esc_html_e( '設定會保留在這次編輯中；仍要按頁首「儲存」才會寫入自動化。', 'now-mailer' ); ?></p>
					<footer class="nowcrm-drawer__footer nowcrm-automation-drawer__foot">
						<button type="button" class="button button-link-delete" data-drawer-delete><?php esc_html_e( '刪除步驟', 'now-mailer' ); ?></button>
						<button type="button" class="button" data-drawer-done><?php esc_html_e( '完成', 'now-mailer' ); ?></button>
					</footer>
				</div>
			</dialog>

			<template id="nowcrm-step-template">
				<?php self::render_card( array() ); ?>
			</template>
		</div>
		<?php
	}

	/**
	 * Terms for the action selects.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function terms(): array {
		if ( null === self::$terms_cache ) {
			self::$terms_cache = ( new TermRepository() )->all();
		}

		return self::$terms_cache;
	}

	/**
	 * Term names keyed by ID.
	 *
	 * @return array<int, string>
	 */
	private static function term_name_map(): array {
		$map = array();

		foreach ( self::terms() as $term ) {
			$map[ (int) $term['id'] ] = (string) $term['name'];
		}

		return $map;
	}

	/**
	 * Companies for the action selects.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function companies(): array {
		if ( null === self::$companies_cache ) {
			self::$companies_cache = ( new CompanyRepository() )->search( array( 'per_page' => 100 ) )['items'];
		}

		return self::$companies_cache;
	}

	/**
	 * Company names keyed by ID.
	 *
	 * @return array<int, string>
	 */
	private static function company_name_map(): array {
		$map = array();

		foreach ( self::companies() as $company ) {
			$map[ (int) $company['id'] ] = (string) $company['name'];
		}

		return $map;
	}

	/**
	 * Active sequences for the action select.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function sequences(): array {
		if ( null === self::$sequences_cache ) {
			self::$sequences_cache = ( new SequenceRepository() )->all( array( 'status' => SequenceRepository::STATUS_ACTIVE ) );
		}

		return self::$sequences_cache;
	}

	/**
	 * Active sequence names keyed by ID.
	 *
	 * @return array<int, string>
	 */
	private static function sequence_name_map(): array {
		$map = array();

		foreach ( self::sequences() as $sequence ) {
			$map[ (int) $sequence['id'] ] = (string) $sequence['name'];
		}

		return $map;
	}

	/**
	 * Trigger filter groups accepted by the save handler.
	 *
	 * Keep this in sync with Actions::automation_trigger_config(); the editor
	 * only hides/disables groups, the server remains the persistence boundary.
	 *
	 * @return array<int, string>
	 */
	private static function trigger_filter_groups( string $trigger ): array {
		$groups = array( 'conditions' );

		if ( in_array( $trigger, array( TriggerRegistry::CONTACT_STATUS, TriggerRegistry::CONTACT_CREATED ), true ) ) {
			$groups[] = 'statuses';
		}

		if ( in_array( $trigger, array( TriggerRegistry::TERM_ATTACHED, TriggerRegistry::TERM_DETACHED ), true ) ) {
			$groups[] = 'terms';
		}

		if ( in_array( $trigger, array( TriggerRegistry::CONTACT_CREATED, TriggerRegistry::CONTACT_UPDATED, TriggerRegistry::CSV_IMPORTED, TriggerRegistry::CONTACT_STATUS ), true ) ) {
			$groups[] = 'sources';
		}

		$order_triggers = array(
			TriggerRegistry::ORDER_COMPLETED,
			TriggerRegistry::ORDER_REFUNDED,
			TriggerRegistry::ORDER_CANCELLED,
			TriggerRegistry::ORDER_STATUS_CHANGED,
		);

		if ( in_array( $trigger, $order_triggers, true ) ) {
			if ( AdvancedFilters::woo_available() ) {
				$groups[] = 'order_items';
			}

			if ( TriggerRegistry::ORDER_STATUS_CHANGED === $trigger && array() !== TriggerRegistry::order_statuses() ) {
				$groups[] = 'order_status';
			}
		}

		return $groups;
	}

	/**
	 * Chips shown on the trigger card.
	 *
	 * @param array<string, mixed> $config Trigger config.
	 * @param array<string, mixed> $entry  Entry config.
	 * @return array<int, string>
	 */
	private static function trigger_chips( array $config, array $entry ): array {
		$chips = array();
		$terms = self::term_name_map();

		foreach ( (array) ( $config['statuses'] ?? array() ) as $status_key ) {
			if ( Status::is_valid( (string) $status_key ) ) {
				$chips[] = Status::label( (string) $status_key );
			}
		}

		foreach ( (array) ( $config['term_ids'] ?? array() ) as $term_id ) {
			if ( isset( $terms[ (int) $term_id ] ) ) {
				$chips[] = $terms[ (int) $term_id ];
			}
		}

		foreach ( (array) ( $config['term_types'] ?? array() ) as $type ) {
			if ( TermRepository::TYPE_LIST === $type ) {
				$chips[] = __( '名單', 'now-mailer' );
			} elseif ( TermRepository::TYPE_TAG === $type ) {
				$chips[] = __( '標籤', 'now-mailer' );
			}
		}

		foreach ( (array) ( $config['sources'] ?? array() ) as $source ) {
			$chips[] = (string) $source;
		}

		$statuses = TriggerRegistry::order_statuses();
		$order_labels = array(
			'order_status_from' => __( '原狀態', 'now-mailer' ),
			'order_status_to'   => __( '新狀態', 'now-mailer' ),
		);

		foreach ( $order_labels as $key => $prefix ) {
			foreach ( (array) ( $config[ $key ] ?? array() ) as $status ) {
				if ( isset( $statuses[ $status ] ) ) {
					$chips[] = $prefix . '：' . $statuses[ $status ];
				}
			}
		}

		foreach ( (array) ( $config['order_product_ids'] ?? array() ) as $product_id ) {
			if ( function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( (int) $product_id );

				if ( $product ) {
					$chips[] = __( '商品', 'now-mailer' ) . '：' . $product->get_formatted_name();
				}
			}
		}

		foreach ( (array) ( $config['order_category_ids'] ?? array() ) as $term_id ) {
			$term = get_term( (int) $term_id, 'product_cat' );

			if ( $term && ! is_wp_error( $term ) ) {
				$chips[] = __( '商品分類', 'now-mailer' ) . '：' . $term->name;
			}
		}

		$chips[] = ! empty( $entry['run_once'] )
			? __( '每位聯絡人只執行一次', 'now-mailer' )
			: __( '完成後可重新進入', 'now-mailer' );

		if ( ! empty( $entry['force_run'] ) ) {
			$chips[] = __( '未訂閱也執行動作', 'now-mailer' );
		}

		return array_values( array_unique( array_filter( $chips ) ) );
	}

	/**
	 * Field catalog for the condition builder.
	 *
	 * The browser builds the same plan shape that `AdvancedFilters::normalize()`
	 * validates. Field options come from the shared catalog, so the editor
	 * never invents a provider, field, or operator.
	 *
	 * @return array<string, mixed>
	 */
	private static function condition_schema(): array {
		$schema = array(
			'fields'    => array(),
			'operators' => AdvancedFilters::operator_labels(),
			'providers' => AdvancedFilters::provider_labels(),
			'valueless' => array( 'is_null', 'not_null' ),
			'maxGroups' => AdvancedFilters::MAX_GROUPS,
			'maxRows'   => AdvancedFilters::MAX_CONDITIONS,
			'terms'     => array(
				TermRepository::TYPE_LIST => array(),
				TermRepository::TYPE_TAG  => array(),
			),
		);

		foreach ( self::terms() as $term ) {
			$type = (string) $term['type'];

			if ( isset( $schema['terms'][ $type ] ) ) {
				$schema['terms'][ $type ][ (string) $term['id'] ] = (string) $term['name'];
			}
		}

		foreach ( AdvancedFilters::fields() as $key => $definition ) {
			$type = (string) ( $definition['type'] ?? '' );

			$schema['fields'][ $key ] = array(
				'provider'  => (string) ( $definition['provider'] ?? '' ),
				'field'     => (string) ( $definition['field'] ?? '' ),
				'label'     => (string) ( $definition['label'] ?? '' ),
				'type'      => $type,
				'ops'       => array_values( (array) ( $definition['ops'] ?? array() ) ),
				'options'   => 'terms' === $type ? array() : (array) ( $definition['options'] ?? array() ),
				'term_type' => (string) ( $definition['term_type'] ?? '' ),
				'lookup'    => ! empty( $definition['lookup'] ),
			);
		}

		return $schema;
	}

	/**
	 * Categorized picker entries.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function picker_groups(): array {
		return array(
			__( '執行動作', 'now-mailer' ) => array(
				AutomationRepository::KIND_ACTION => __( '更新聯絡人、加入或移除名單／標籤、變更狀態、序列、HTTP、優惠券或訂單備註。', 'now-mailer' ),
				AutomationRepository::KIND_WAIT   => __( '暫停流程指定時間後再繼續。', 'now-mailer' ),
				AutomationRepository::KIND_EMAIL  => __( '寄送一封電子郵件。', 'now-mailer' ),
			),
			__( '流程控制', 'now-mailer' ) => array(
				AutomationRepository::KIND_CONDITION => __( '依聯絡人資料走「符合」或「不符合」分支。', 'now-mailer' ),
				AutomationRepository::KIND_SPLIT     => __( '依固定權重把聯絡人分到 A 或 B 分支。', 'now-mailer' ),
				AutomationRepository::KIND_GOAL      => __( '等待指定事件，可設定逾時分支。', 'now-mailer' ),
				AutomationRepository::KIND_END       => __( '在此結束流程。', 'now-mailer' ),
			),
		);
	}

	/**
	 * Render a nested list of cards.
	 *
	 * Cards after the first explicit `end` stay untouched in storage but are
	 * marked unreachable, matching the engine's short circuit.
	 *
	 * @param array<int, array<string, mixed>> $steps Steps.
	 */
	private static function render_steps( array $steps ): void {
		$steps    = array_values( $steps );
		$last     = count( $steps ) - 1;
		$ended    = false;

		foreach ( $steps as $index => $step ) {
			$kind = (string) ( $step['kind'] ?? AutomationRepository::KIND_ACTION );
			self::render_card( $step, $ended, AutomationRepository::KIND_END === $kind && $index < $last );

			if ( AutomationRepository::KIND_END === $kind ) {
				$ended = true;
			}
		}
	}

	/**
	 * Render one step card.
	 *
	 * @param array<string, mixed> $step        Step data; empty for the template.
	 * @param bool                 $unreachable Whether an earlier end short circuits this card.
	 * @param bool                 $terminal    Whether this end card is followed by cards.
	 */
	private static function render_card( array $step, bool $unreachable = false, bool $terminal = false ): void {
		$kind      = (string) ( $step['kind'] ?? AutomationRepository::KIND_ACTION );
		$action    = (string) ( $step['action_key'] ?? '' );
		$config    = (array) ( $step['config'] ?? array() );
		$email_mode = (string) ( $config['mode'] ?? ( array() === $step ? 'blocks' : 'html' ) );
		$delay     = (int) ( $step['delay_seconds'] ?? 0 );
		$term_ids  = array_map( 'intval', (array) ( $config['term_ids'] ?? array() ) );
		$condition = (array) ( $config['conditions'] ?? array() );
		$goal_event    = (string) ( $config['event'] ?? AutomationRepository::GOAL_TERM_ATTACHED );
		$goal_term_ids = array_map( 'intval', (array) ( $config['term_ids'] ?? array() ) );
		$goal_statuses = array_map( 'strval', (array) ( $config['statuses'] ?? array() ) );
		$goal_mode     = (string) ( $config['mode'] ?? AutomationRepository::GOAL_MODE_REQUIRED );
		$goal_timeout  = (int) ( $config['timeout_seconds'] ?? 0 );
		$weight_a      = (int) ( $config['weight_a'] ?? AutomationRepository::SPLIT_DEFAULT_WEIGHT );
		$weight_b      = (int) ( $config['weight_b'] ?? AutomationRepository::SPLIT_DEFAULT_WEIGHT );
		$condition_json = array() === $condition ? '' : (string) wp_json_encode( $condition, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$condition_value = array() === $condition ? '' : (string) wp_json_encode( $condition );
		$delay_parts      = self::duration_parts( $delay );
		$goal_timeout_parts = self::duration_parts( $goal_timeout );
		$terms          = self::terms();
		$term_actions   = array( ActionRegistry::APPLY_LIST, ActionRegistry::REMOVE_LIST, ActionRegistry::APPLY_TAG, ActionRegistry::REMOVE_TAG );
		$company_card   = in_array( $action, array( ActionRegistry::APPLY_COMPANY, ActionRegistry::DETACH_COMPANY ), true );
		$companies      = $company_card ? self::companies() : array();
		$sequence_card  = ActionRegistry::ADD_TO_SEQUENCE === $action;
		$update_card    = ActionRegistry::UPDATE_CONTACT === $action;
		$note_card      = ActionRegistry::ADD_NOTE === $action;
		$cancel_card    = ActionRegistry::CANCEL_SEQUENCE === $action;
		$webhook_card   = ActionRegistry::OUTGOING_WEBHOOK === $action;
		$coupon_card    = ActionRegistry::CREATE_COUPON === $action;
		$order_note_card = ActionRegistry::ADD_ORDER_NOTE === $action;
		$sequences      = ( $sequence_card || $cancel_card ) ? self::sequences() : array();
		$sequence_id    = (int) ( $config['sequence_id'] ?? 0 );
		$sequence_ids   = array_map( static fn( $sequence ) => (int) $sequence['id'], $sequences );
		$saved_sequence = null;

		if ( ( $sequence_card || $cancel_card ) && $sequence_id > 0 && ! in_array( $sequence_id, $sequence_ids, true ) ) {
			$saved_sequence = ( new SequenceRepository() )->get( $sequence_id );
		}
		$action_group   = in_array( $action, $term_actions, true )
			? 'term'
			: ( ActionRegistry::SET_STATUS === $action
				? 'status'
				: ( $company_card
					? 'company'
					: ( $sequence_card
						? 'sequence'
						: ( $update_card
							? 'update_contact'
							: ( $note_card
								? 'note'
								: ( $cancel_card
									? 'cancel_sequence'
									: ( $webhook_card
										? 'webhook'
										: ( $coupon_card ? 'coupon' : ( $order_note_card ? 'order_note' : '' ) ) ) ) ) ) ) ) );
		$action_options = ActionRegistry::actions();
		$field_lines    = self::map_lines( array_merge( (array) ( $config['fields'] ?? array() ), (array) ( $config['custom'] ?? array() ) ) );
		$note_kinds     = NoteRepository::kinds();
		$note_kind      = (string) ( $config['kind'] ?? NoteRepository::KIND_NOTE );
		$webhook_headers = self::map_lines( (array) ( $config['headers'] ?? array() ) );
		$webhook_payload = self::map_lines( (array) ( $config['payload'] ?? array() ) );
		$coupon_products = array_map( 'absint', (array) ( $config['product_ids'] ?? array() ) );
		$coupon_categories = array_map( 'absint', (array) ( $config['category_ids'] ?? array() ) );

		if ( ! $company_card ) {
			unset( $action_options[ ActionRegistry::APPLY_COMPANY ], $action_options[ ActionRegistry::DETACH_COMPANY ] );
		}
		?>
		<div class="nowcrm-step-card<?php echo $unreachable ? ' is-unreachable' : ''; ?>" data-kind="<?php echo esc_attr( $kind ); ?>">
			<div class="nowcrm-step-card__head">
				<button type="button" class="nowcrm-step-card__summary" data-action="edit" aria-expanded="false">
					<span class="dashicons <?php echo esc_attr( self::step_icon( $kind ) ); ?> nowcrm-step-card__icon" data-role="step-icon" aria-hidden="true"></span>
					<span class="nowcrm-step-card__text">
						<span class="nowcrm-step-card__eyebrow"><?php echo esc_html( self::kind_label( $kind ) ); ?></span>
						<strong data-role="step-title"><?php echo esc_html( self::step_summary( $step ) ); ?></strong>
						<span class="nowcrm-step-card__meta" data-role="step-summary"></span>
						<span class="nowcrm-step-card__flag" data-role="step-flag"<?php echo ( $unreachable || $terminal ) ? '' : ' hidden'; ?>><?php
						if ( $unreachable ) {
							esc_html_e( '上方已有結束步驟，不會執行。', 'now-mailer' );
						} elseif ( $terminal ) {
							esc_html_e( '流程在此結束，之後的步驟不會執行。', 'now-mailer' );
						}
						?></span>
					</span>
				</button>
				<span class="nowcrm-step-card__actions">
					<button type="button" class="button button-small" data-action="insert-after" title="<?php esc_attr_e( '在此之後新增步驟', 'now-mailer' ); ?>" aria-label="<?php esc_attr_e( '在此之後新增步驟', 'now-mailer' ); ?>">＋</button>
					<button type="button" class="button button-small" data-action="up" title="<?php esc_attr_e( '上移', 'now-mailer' ); ?>" aria-label="<?php esc_attr_e( '上移', 'now-mailer' ); ?>">↑</button>
					<button type="button" class="button button-small" data-action="down" title="<?php esc_attr_e( '下移', 'now-mailer' ); ?>" aria-label="<?php esc_attr_e( '下移', 'now-mailer' ); ?>">↓</button>
					<button type="button" class="button button-small button-link-delete" data-action="remove" title="<?php esc_attr_e( '移除步驟', 'now-mailer' ); ?>" aria-label="<?php esc_attr_e( '移除步驟', 'now-mailer' ); ?>"><?php esc_html_e( '移除', 'now-mailer' ); ?></button>
				</span>
			</div>

			<div class="nowcrm-step-card__body">
				<p class="nowcrm-step-card__error" data-role="step-error" role="alert" hidden></p>
				<label>
					<span><?php esc_html_e( '步驟類型', 'now-mailer' ); ?></span>
					<select data-field="kind">
						<?php foreach ( array( 'action' => __( '動作', 'now-mailer' ), 'wait' => __( '等待', 'now-mailer' ), 'email' => __( 'Email', 'now-mailer' ), 'condition' => __( '條件分支', 'now-mailer' ), 'split' => __( '分流（A／B）', 'now-mailer' ), 'goal' => __( '目標', 'now-mailer' ), 'end' => __( '結束', 'now-mailer' ) ) as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $kind, $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>

				<div data-group="action" <?php echo 'action' === $kind ? '' : 'hidden'; ?>>
					<label>
						<span><?php esc_html_e( '動作', 'now-mailer' ); ?></span>
						<select data-field="action_key">
							<?php foreach ( $action_options as $key => $label ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $action, $key ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>

					<div data-action-config="term" <?php echo 'term' === $action_group ? '' : 'hidden'; ?>>
						<label>
							<span><?php esc_html_e( '名單／標籤', 'now-mailer' ); ?></span>
							<select data-field="term_ids" multiple size="5">
								<?php foreach ( $terms as $term ) : ?>
									<option value="<?php echo esc_attr( (string) $term['id'] ); ?>" <?php echo in_array( (int) $term['id'], $term_ids, true ) ? 'selected' : ''; ?>>
										<?php echo esc_html( ( TermRepository::TYPE_LIST === $term['type'] ? __( '名單', 'now-mailer' ) : __( '標籤', 'now-mailer' ) ) . '：' . $term['name'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
					</div>

					<div data-action-config="status" <?php echo 'status' === $action_group ? '' : 'hidden'; ?>>
						<label>
							<span><?php esc_html_e( '新狀態', 'now-mailer' ); ?></span>
							<select data-field="status">
								<?php foreach ( Status::all() as $status_option ) : ?>
									<option value="<?php echo esc_attr( $status_option ); ?>" <?php selected( (string) ( $config['status'] ?? '' ), $status_option ); ?>>
										<?php echo esc_html( Status::label( $status_option ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
					</div>

					<?php if ( $company_card ) : ?>
						<div data-action-config="company">
							<label>
								<span><?php esc_html_e( '公司', 'now-mailer' ); ?></span>
								<select data-field="company_id">
									<option value="0"><?php esc_html_e( '選擇公司', 'now-mailer' ); ?></option>
									<?php foreach ( $companies as $company ) : ?>
										<option value="<?php echo esc_attr( (string) $company['id'] ); ?>" <?php selected( (int) ( $config['company_id'] ?? 0 ), (int) $company['id'] ); ?>>
											<?php echo esc_html( (string) $company['name'] ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</label>
						</div>
					<?php endif; ?>

					<div data-action-config="sequence" <?php echo 'sequence' === $action_group ? '' : 'hidden'; ?>>
						<label>
							<span><?php esc_html_e( '序列', 'now-mailer' ); ?></span>
							<select data-field="sequence_id">
								<option value="0"><?php esc_html_e( '選擇已啟用的序列', 'now-mailer' ); ?></option>
								<?php if ( $saved_sequence ) : ?>
									<?php $saved_status = SequenceListPage::status_label( (string) $saved_sequence['status'] ); ?>
									<option value="<?php echo esc_attr( (string) $saved_sequence['id'] ); ?>" selected="selected">
										<?php echo esc_html( (string) $saved_sequence['name'] . '（' . $saved_status . '）' ); ?>
									</option>
								<?php endif; ?>
								<?php foreach ( $sequences as $sequence ) : ?>
									<option value="<?php echo esc_attr( (string) $sequence['id'] ); ?>" <?php selected( $sequence_id, (int) $sequence['id'] ); ?>>
										<?php echo esc_html( (string) $sequence['name'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php if ( $saved_sequence ) : ?>
								<span class="description"><?php esc_html_e( '目前連結的序列已不在啟用清單；儲存時會保留這個既有連結，新選擇仍只列出啟用中的序列。', 'now-mailer' ); ?></span>
							<?php endif; ?>
						</label>
						<p class="description"><?php esc_html_e( '只會加入目前這一位聯絡人。未訂閱、已抑制或已有進行中追蹤紀錄時會略過。', 'now-mailer' ); ?></p>
					</div>

					<div data-action-config="update_contact" <?php echo 'update_contact' === $action_group ? '' : 'hidden'; ?>>
						<label>
							<span><?php esc_html_e( '要更新或覆寫的欄位', 'now-mailer' ); ?></span>
							<textarea data-field="contact_fields" rows="6" class="large-text" placeholder="first_name=Mei&#10;city=Taipei&#10;my_field=value"><?php echo esc_textarea( $field_lines ); ?></textarea>
						</label>
						<p class="description"><?php esc_html_e( '每行一個「欄位=值」。一般欄位、地址、生日與既有自訂欄位都可使用；不包含 Email 與訂閱狀態。', 'now-mailer' ); ?></p>
					</div>

					<div data-action-config="note" <?php echo 'note' === $action_group ? '' : 'hidden'; ?>>
						<label>
							<span><?php esc_html_e( '筆記類型', 'now-mailer' ); ?></span>
							<select data-field="note_kind">
								<?php foreach ( $note_kinds as $kind_key => $kind_label ) : ?>
									<option value="<?php echo esc_attr( $kind_key ); ?>" <?php selected( $note_kind, $kind_key ); ?>><?php echo esc_html( $kind_label ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label>
							<span><?php esc_html_e( '標題（選填）', 'now-mailer' ); ?></span>
							<input type="text" data-field="note_title" class="regular-text" value="<?php echo esc_attr( (string) ( $config['title'] ?? '' ) ); ?>" />
						</label>
						<label>
							<span><?php esc_html_e( '內容', 'now-mailer' ); ?></span>
							<textarea data-field="note_body" rows="4" class="large-text"><?php echo esc_textarea( (string) ( $config['body'] ?? '' ) ); ?></textarea>
						</label>
						<p class="description"><?php esc_html_e( '可使用聯絡人與自訂欄位 Smartcodes。重試會沿用同一個步驟標記，不重複新增。', 'now-mailer' ); ?></p>
					</div>

					<div data-action-config="cancel_sequence" <?php echo 'cancel_sequence' === $action_group ? '' : 'hidden'; ?>>
						<label>
							<span><?php esc_html_e( '要取消的序列', 'now-mailer' ); ?></span>
							<select data-field="cancel_sequence_id">
								<option value="0"><?php esc_html_e( '選擇序列', 'now-mailer' ); ?></option>
								<?php if ( $saved_sequence ) : ?>
									<option value="<?php echo esc_attr( (string) $saved_sequence['id'] ); ?>" selected="selected">
										<?php echo esc_html( (string) $saved_sequence['name'] . '（' . SequenceListPage::status_label( (string) $saved_sequence['status'] ) . '）' ); ?>
									</option>
								<?php endif; ?>
								<?php foreach ( $sequences as $sequence_option ) : ?>
									<option value="<?php echo esc_attr( (string) $sequence_option['id'] ); ?>" <?php selected( $sequence_id, (int) $sequence_option['id'] ); ?>>
										<?php echo esc_html( (string) $sequence_option['name'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
						<p class="description"><?php esc_html_e( '只取消這位聯絡人在指定序列中的後續郵件與等待；已寄出的紀錄與統計不會刪除。', 'now-mailer' ); ?></p>
					</div>

					<div data-action-config="webhook" <?php echo 'webhook' === $action_group ? '' : 'hidden'; ?>>
						<label>
							<span><?php esc_html_e( 'URL', 'now-mailer' ); ?></span>
							<input type="url" data-field="webhook_url" class="large-text" value="<?php echo esc_attr( (string) ( $config['url'] ?? '' ) ); ?>" placeholder="https://example.com/hook" />
						</label>
						<label>
							<span><?php esc_html_e( '方法', 'now-mailer' ); ?></span>
							<select data-field="webhook_method">
								<option value="POST" <?php selected( (string) ( $config['method'] ?? 'POST' ), 'POST' ); ?>>POST</option>
								<option value="GET" <?php selected( (string) ( $config['method'] ?? '' ), 'GET' ); ?>>GET</option>
							</select>
						</label>
						<label>
							<span><?php esc_html_e( '格式', 'now-mailer' ); ?></span>
							<select data-field="webhook_format">
								<option value="json" <?php selected( (string) ( $config['format'] ?? 'json' ), 'json' ); ?>>JSON</option>
								<option value="form" <?php selected( (string) ( $config['format'] ?? '' ), 'form' ); ?>>Form Data</option>
							</select>
						</label>
						<label>
							<span><?php esc_html_e( 'Headers（每行 key=value）', 'now-mailer' ); ?></span>
							<textarea data-field="webhook_headers" rows="3" class="large-text"><?php echo esc_textarea( $webhook_headers ); ?></textarea>
						</label>
						<label>
							<span><?php esc_html_e( '資料（每行 key=value，可使用 Smartcodes）', 'now-mailer' ); ?></span>
							<textarea data-field="webhook_payload" rows="5" class="large-text"><?php echo esc_textarea( $webhook_payload ); ?></textarea>
						</label>
						<p class="description"><?php esc_html_e( '只送出你列出的欄位。請求逾時或結果不明會標示失敗，不會自動重送；每次請求都帶固定的 Idempotency-Key。', 'now-mailer' ); ?></p>
					</div>

					<div data-action-config="coupon" <?php echo 'coupon' === $action_group ? '' : 'hidden'; ?>>
						<label>
							<span><?php esc_html_e( '優惠碼前綴', 'now-mailer' ); ?></span>
							<input type="text" data-field="coupon_prefix" class="regular-text" value="<?php echo esc_attr( (string) ( $config['prefix'] ?? 'NOW' ) ); ?>" maxlength="20" />
						</label>
						<label>
							<span><?php esc_html_e( '折扣類型', 'now-mailer' ); ?></span>
							<select data-field="coupon_type">
								<option value="percent" <?php selected( (string) ( $config['discount_type'] ?? 'percent' ), 'percent' ); ?>><?php esc_html_e( '百分比', 'now-mailer' ); ?></option>
								<option value="fixed_cart" <?php selected( (string) ( $config['discount_type'] ?? '' ), 'fixed_cart' ); ?>><?php esc_html_e( '固定金額', 'now-mailer' ); ?></option>
							</select>
						</label>
						<label>
							<span><?php esc_html_e( '折扣金額', 'now-mailer' ); ?></span>
							<input type="number" min="0" step="0.01" data-field="coupon_amount" value="<?php echo esc_attr( (string) ( $config['amount'] ?? '' ) ); ?>" />
						</label>
						<label>
							<span><?php esc_html_e( '有效天數（0 表示不過期）', 'now-mailer' ); ?></span>
							<input type="number" min="0" max="3650" step="1" data-field="coupon_expiry_days" value="<?php echo esc_attr( (string) ( $config['expiry_days'] ?? 0 ) ); ?>" />
						</label>
						<label>
							<span><?php esc_html_e( '使用次數上限（0 表示不限）', 'now-mailer' ); ?></span>
							<input type="number" min="0" step="1" data-field="coupon_usage_limit" value="<?php echo esc_attr( (string) ( $config['usage_limit'] ?? 0 ) ); ?>" />
						</label>
						<label>
							<input type="checkbox" data-field="coupon_restrict_email" value="1" <?php checked( ! empty( $config['restrict_email'] ) ); ?> />
							<?php esc_html_e( '只允許目前聯絡人的 Email 使用', 'now-mailer' ); ?>
						</label>
						<label>
							<span><?php esc_html_e( '適用商品', 'now-mailer' ); ?></span>
							<?php FilterLookupAssets::render( 'woo.products', 'coupon_products[]', array_map( 'strval', $coupon_products ), __( '適用商品', 'now-mailer' ), 'coupon_products' ); ?>
						</label>
						<label>
							<span><?php esc_html_e( '適用商品分類', 'now-mailer' ); ?></span>
							<?php FilterLookupAssets::render( 'woo.categories', 'coupon_categories[]', array_map( 'strval', $coupon_categories ), __( '適用商品分類', 'now-mailer' ), 'coupon_categories' ); ?>
						</label>
						<p class="description"><?php esc_html_e( '同一個 Run／Step 只會建立一張優惠券；重試會重用相同代碼。', 'now-mailer' ); ?></p>
					</div>

					<div data-action-config="order_note" <?php echo 'order_note' === $action_group ? '' : 'hidden'; ?>>
						<label>
							<span><?php esc_html_e( '私人訂單備註', 'now-mailer' ); ?></span>
							<textarea data-field="order_note" rows="4" class="large-text"><?php echo esc_textarea( (string) ( $config['note'] ?? '' ) ); ?></textarea>
						</label>
						<p class="description"><?php esc_html_e( '只寫入觸發本次流程的訂單；沒有訂單 context 時會略過。顧客備註會觸發 WooCommerce 通知，因此不提供。', 'now-mailer' ); ?></p>
					</div>
				</div>

				<div data-group="wait" <?php echo 'wait' === $kind ? '' : 'hidden'; ?>>
					<label>
						<span><?php esc_html_e( '等待時間', 'now-mailer' ); ?></span>
						<span class="nowcrm-duration">
							<input type="number" min="0" step="1" data-field="delay_value" value="<?php echo esc_attr( (string) $delay_parts['value'] ); ?>" />
							<select data-field="delay_unit">
								<?php foreach ( array( 'minutes' => __( '分', 'now-mailer' ), 'hours' => __( '小時', 'now-mailer' ), 'days' => __( '天', 'now-mailer' ), 'seconds' => __( '秒', 'now-mailer' ) ) as $unit => $unit_label ) : ?>
									<option value="<?php echo esc_attr( $unit ); ?>" <?php selected( $delay_parts['unit'], $unit ); ?>><?php echo esc_html( $unit_label ); ?></option>
								<?php endforeach; ?>
							</select>
						</span>
					</label>
					<input type="hidden" data-field="delay_seconds" value="<?php echo esc_attr( (string) $delay ); ?>" />
					<p class="description"><?php esc_html_e( '儲存時仍以秒為單位。0 表示不等待。', 'now-mailer' ); ?></p>
				</div>

				<div data-group="goal" <?php echo 'goal' === $kind ? '' : 'hidden'; ?>>
					<label>
						<span><?php esc_html_e( '目標事件', 'now-mailer' ); ?></span>
						<select data-field="goal_event">
							<?php foreach ( AutomationRepository::goal_events() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $goal_event, $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>

					<div class="nowcrm-inline-form">
						<label>
							<span><?php esc_html_e( '目標類型', 'now-mailer' ); ?></span>
							<select data-field="goal_mode">
								<option value="required" <?php selected( $goal_mode, AutomationRepository::GOAL_MODE_REQUIRED ); ?>><?php esc_html_e( '必經（等待達成）', 'now-mailer' ); ?></option>
								<option value="optional" <?php selected( $goal_mode, AutomationRepository::GOAL_MODE_OPTIONAL ); ?>><?php esc_html_e( '選用（未達成時繼續）', 'now-mailer' ); ?></option>
							</select>
						</label>
						<label>
							<span><?php esc_html_e( '逾時（0 表示永久等待）', 'now-mailer' ); ?></span>
							<span class="nowcrm-duration">
								<input type="number" min="0" step="1" data-field="goal_timeout_value" value="<?php echo esc_attr( (string) $goal_timeout_parts['value'] ); ?>" />
								<select data-field="goal_timeout_unit">
									<?php foreach ( array( 'minutes' => __( '分', 'now-mailer' ), 'hours' => __( '小時', 'now-mailer' ), 'days' => __( '天', 'now-mailer' ), 'seconds' => __( '秒', 'now-mailer' ) ) as $unit => $unit_label ) : ?>
										<option value="<?php echo esc_attr( $unit ); ?>" <?php selected( $goal_timeout_parts['unit'], $unit ); ?>><?php echo esc_html( $unit_label ); ?></option>
									<?php endforeach; ?>
								</select>
							</span>
						</label>
						<input type="hidden" data-field="goal_timeout" value="<?php echo esc_attr( (string) $goal_timeout ); ?>" />
					</div>
					<p class="description"><?php esc_html_e( '必經：等待目標事件；設定逾時後，時間到改走下方的逾時分支。選用：未達成時不等待，直接續行（不會讓聯絡人跳回先前的步驟）。舊的自動化維持永久等待。', 'now-mailer' ); ?></p>

					<div data-goal-config="term" <?php echo AutomationRepository::is_goal_term_event( $goal_event ) ? '' : 'hidden'; ?>>
						<label>
							<span><?php esc_html_e( '名單／標籤', 'now-mailer' ); ?></span>
							<select data-field="goal_term_ids" multiple size="5">
								<?php foreach ( $terms as $term ) : ?>
									<option value="<?php echo esc_attr( (string) $term['id'] ); ?>" <?php echo in_array( (int) $term['id'], $goal_term_ids, true ) ? 'selected' : ''; ?>>
										<?php echo esc_html( ( TermRepository::TYPE_LIST === $term['type'] ? __( '名單', 'now-mailer' ) : __( '標籤', 'now-mailer' ) ) . '：' . $term['name'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
					</div>

					<div data-goal-config="status" <?php echo AutomationRepository::is_goal_term_event( $goal_event ) ? 'hidden' : ''; ?>>
						<label>
							<span><?php esc_html_e( '目標狀態', 'now-mailer' ); ?></span>
							<select data-field="goal_statuses" multiple size="5">
								<?php foreach ( Status::all() as $status_option ) : ?>
									<option value="<?php echo esc_attr( $status_option ); ?>" <?php echo in_array( $status_option, $goal_statuses, true ) ? 'selected' : ''; ?>>
										<?php echo esc_html( Status::label( $status_option ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
					</div>

					<div class="nowcrm-branch" data-branch-block="timeout">
						<div class="nowcrm-branch__head">
							<strong><?php esc_html_e( '逾時／未達成分支', 'now-mailer' ); ?></strong>
							<button type="button" class="button button-small" data-action="add-branch" data-branch="timeout"><?php esc_html_e( '加入分支步驟', 'now-mailer' ); ?></button>
						</div>
						<div class="nowcrm-step-list" data-branch="timeout">
							<?php
							if ( AutomationRepository::KIND_GOAL === $kind ) {
								self::render_steps( (array) ( $step['timeout'] ?? array() ) );
							}
							?>
						</div>
					</div>
				</div>

				<div data-group="email"
					data-workflow-email="automation"
					data-workflow-source-id="<?php echo esc_attr( (string) self::$source_id ); ?>"
					<?php echo 'email' === $kind ? '' : 'hidden'; ?>>
					<label>
						<span><?php esc_html_e( '主旨', 'now-mailer' ); ?></span>
						<input type="text" data-field="subject" data-workflow-field="subject" value="<?php echo esc_attr( (string) ( $config['subject'] ?? '' ) ); ?>" />
					</label>
					<label>
						<span><?php esc_html_e( '模式', 'now-mailer' ); ?></span>
						<select data-field="mode" data-workflow-field="mode">
							<option value="html" <?php selected( $email_mode, 'html' ); ?>><?php esc_html_e( 'Raw HTML', 'now-mailer' ); ?></option>
							<option value="blocks" <?php selected( $email_mode, 'blocks' ); ?>><?php esc_html_e( 'Gutenberg 區塊', 'now-mailer' ); ?></option>
						</select>
					</label>
					<label>
						<span><?php esc_html_e( '預覽文字', 'now-mailer' ); ?></span>
						<input type="text" data-field="preheader" data-workflow-field="preheader" value="<?php echo esc_attr( (string) ( $config['preheader'] ?? '' ) ); ?>" />
					</label>
					<div data-workflow-mode-pane="blocks" hidden>
						<span class="nowcrm-step-content__label"><?php esc_html_e( '內容（Gutenberg Blocks）', 'now-mailer' ); ?></span>
						<div class="nowcrm-step-content__frame" data-workflow-frame-host
							data-workflow-frame-url="<?php echo esc_url( ContentEditorPage::url( 'automation', self::$source_id, true ) ); ?>"></div>
						<p class="description nowcrm-step-content__status" data-workflow-frame-status role="status" aria-live="polite"></p>
					</div>
					<div data-workflow-mode-pane="html" hidden>
						<label>
							<span><?php esc_html_e( '內容（Raw HTML）', 'now-mailer' ); ?></span>
							<textarea rows="10" data-field="content" data-workflow-field="content"><?php echo esc_textarea( (string) ( $config['content'] ?? '' ) ); ?></textarea>
						</label>
					</div>

					<?php WorkflowEmail::render_tools( 'automation' ); ?>
				</div>

				<div data-group="split" <?php echo 'split' === $kind ? '' : 'hidden'; ?>>
					<p class="description"><?php esc_html_e( '依自動化與聯絡人固定分派，同一聯絡人重跑會落在同一分支。A＋B 權重必須是 0–100 的整數且合計 100。', 'now-mailer' ); ?></p>

					<div class="nowcrm-split-weights">
						<label>
							<span><?php esc_html_e( 'A 分支權重（%）', 'now-mailer' ); ?></span>
							<input type="number" min="0" max="100" step="1" data-field="weight_a" data-testid="automation-split-weight-a" value="<?php echo esc_attr( (string) $weight_a ); ?>" />
						</label>
						<label>
							<span><?php esc_html_e( 'B 分支權重（%）', 'now-mailer' ); ?></span>
							<input type="number" min="0" max="100" step="1" data-field="weight_b" data-testid="automation-split-weight-b" value="<?php echo esc_attr( (string) $weight_b ); ?>" />
						</label>
					</div>

					<?php foreach ( array( AutomationRepository::BRANCH_A => __( 'A 分支', 'now-mailer' ), AutomationRepository::BRANCH_B => __( 'B 分支', 'now-mailer' ) ) as $branch => $label ) : ?>
						<div class="nowcrm-branch" data-branch-block="<?php echo esc_attr( $branch ); ?>" data-testid="automation-split-branch-<?php echo esc_attr( $branch ); ?>">
							<div class="nowcrm-branch__head">
								<strong><?php echo esc_html( $label ); ?></strong>
								<button type="button" class="button button-small" data-action="add-branch" data-branch="<?php echo esc_attr( $branch ); ?>"><?php esc_html_e( '加入分支步驟', 'now-mailer' ); ?></button>
							</div>
							<div class="nowcrm-step-list" data-branch="<?php echo esc_attr( $branch ); ?>">
								<?php
								if ( 'split' === $kind ) {
									self::render_steps( (array) ( $step[ $branch ] ?? array() ) );
								}
								?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>

				<div data-group="condition" <?php echo 'condition' === $kind ? '' : 'hidden'; ?>>
					<input type="hidden" data-field="conditions_plan" value="<?php echo esc_attr( $condition_value ); ?>" />
					<div class="nowcrm-condition-modes">
						<span class="nowcrm-condition-mode" data-role="condition-mode"><?php esc_html_e( '視覺化條件', 'now-mailer' ); ?></span>
						<button type="button" class="button button-small" data-action="apply-condition-json" hidden><?php esc_html_e( '以 JSON 重建視覺化', 'now-mailer' ); ?></button>
					</div>
					<div class="nowcrm-condition-builder" data-role="condition-builder" data-testid="automation-condition-builder"></div>
					<p class="description" data-role="condition-error" role="alert" hidden></p>
					<details class="nowcrm-condition-json">
						<summary><?php esc_html_e( '進階：直接編輯 JSON', 'now-mailer' ); ?></summary>
						<label>
							<span><?php esc_html_e( '條件計畫（進階篩選格式）', 'now-mailer' ); ?></span>
							<textarea rows="6" data-field="conditions_json" data-role="condition-json" placeholder='{"version":1,"groups":[[{"provider":"segment","field":"status","operator":"in","value":["subscribed"]}]]}'><?php echo esc_textarea( $condition_json ); ?></textarea>
						</label>
					</details>

					<?php foreach ( array( AutomationRepository::BRANCH_YES => __( '符合（yes）', 'now-mailer' ), AutomationRepository::BRANCH_NO => __( '不符合（no）', 'now-mailer' ) ) as $branch => $label ) : ?>
						<div class="nowcrm-branch" data-branch-block="<?php echo esc_attr( $branch ); ?>">
							<div class="nowcrm-branch__head">
								<strong><?php echo esc_html( $label ); ?></strong>
								<button type="button" class="button button-small" data-action="add-branch" data-branch="<?php echo esc_attr( $branch ); ?>"><?php esc_html_e( '加入分支步驟', 'now-mailer' ); ?></button>
							</div>
							<div class="nowcrm-step-list" data-branch="<?php echo esc_attr( $branch ); ?>">
								<?php
								if ( 'condition' === $kind ) {
									self::render_steps( (array) ( $step[ $branch ] ?? array() ) );
								}
								?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Human label for a kind.
	 */
	private static function kind_label( string $kind ): string {
		return match ( $kind ) {
			AutomationRepository::KIND_WAIT => __( '等待', 'now-mailer' ),
			AutomationRepository::KIND_EMAIL => 'Email',
			AutomationRepository::KIND_CONDITION => __( '條件分支', 'now-mailer' ),
			AutomationRepository::KIND_SPLIT => __( '分流（A／B）', 'now-mailer' ),
			AutomationRepository::KIND_GOAL => __( '目標', 'now-mailer' ),
			AutomationRepository::KIND_END => __( '結束', 'now-mailer' ),
			default => __( '動作', 'now-mailer' ),
		};
	}

	/**
	 * Dashicon class for one kind.
	 */
	private static function step_icon( string $kind ): string {
		return match ( $kind ) {
			AutomationRepository::KIND_WAIT => 'dashicons-clock',
			AutomationRepository::KIND_EMAIL => 'dashicons-email-alt',
			AutomationRepository::KIND_CONDITION => 'dashicons-randomize',
			AutomationRepository::KIND_SPLIT => 'dashicons-networking',
			AutomationRepository::KIND_GOAL => 'dashicons-flag',
			AutomationRepository::KIND_END => 'dashicons-marker',
			default => 'dashicons-admin-generic',
		};
	}

	/**
	 * Join a scalar map as `key=value` lines for textarea editing.
	 *
	 * @param array<string, mixed> $map Map.
	 */
	private static function map_lines( array $map ): string {
		$lines = array();

		foreach ( $map as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$lines[] = (string) $key . '=' . (string) $value;
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Plain-text one-line summary for a step card.
	 *
	 * @param array<string, mixed> $step Step data.
	 */
	private static function step_summary( array $step ): string {
		$kind   = (string) ( $step['kind'] ?? AutomationRepository::KIND_ACTION );
		$config = (array) ( $step['config'] ?? array() );

		if ( AutomationRepository::KIND_ACTION === $kind ) {
			$key     = (string) ( $step['action_key'] ?? '' );
			$label   = ActionRegistry::actions()[ $key ] ?? self::kind_label( $kind );
			$detail  = '';
			$term_id = array( ActionRegistry::APPLY_LIST, ActionRegistry::REMOVE_LIST, ActionRegistry::APPLY_TAG, ActionRegistry::REMOVE_TAG );

			if ( in_array( $key, $term_id, true ) ) {
				$names = self::term_name_map();
				$picked = array();

				foreach ( (array) ( $config['term_ids'] ?? array() ) as $id ) {
					if ( isset( $names[ (int) $id ] ) ) {
						$picked[] = $names[ (int) $id ];
					}
				}

				$detail = implode( '、', array_values( array_unique( $picked ) ) );
			} elseif ( ActionRegistry::SET_STATUS === $key ) {
				$status = (string) ( $config['status'] ?? '' );
				$detail = Status::is_valid( $status ) ? Status::label( $status ) : '';
			} elseif ( ActionRegistry::ADD_TO_SEQUENCE === $key ) {
				$sequences = self::sequence_name_map();
				$sequence_id = (int) ( $config['sequence_id'] ?? 0 );
				$detail    = $sequences[ $sequence_id ] ?? '';

				if ( '' === $detail && $sequence_id > 0 ) {
					$sequence = ( new SequenceRepository() )->get( $sequence_id );

					if ( $sequence ) {
						$detail = (string) $sequence['name'] . '（' . SequenceListPage::status_label( (string) $sequence['status'] ) . '）';
					}
				}
			} elseif ( in_array( $key, array( ActionRegistry::APPLY_COMPANY, ActionRegistry::DETACH_COMPANY ), true ) ) {
				$companies = self::company_name_map();
				$detail    = $companies[ (int) ( $config['company_id'] ?? 0 ) ] ?? '';
			} elseif ( ActionRegistry::UPDATE_CONTACT === $key ) {
				$count  = count( (array) ( $config['fields'] ?? array() ) ) + count( (array) ( $config['custom'] ?? array() ) );
				$detail = sprintf(
					/* translators: %d: number of fields. */
					__( '%d 個欄位', 'now-mailer' ),
					$count
				);
			} elseif ( ActionRegistry::ADD_NOTE === $key ) {
				$kind   = (string) ( $config['kind'] ?? NoteRepository::KIND_NOTE );
				$detail = NoteRepository::label( $kind );
			} elseif ( ActionRegistry::CANCEL_SEQUENCE === $key ) {
				$sequence_id = (int) ( $config['sequence_id'] ?? 0 );
				$sequences   = self::sequence_name_map();
				$detail      = $sequences[ $sequence_id ] ?? '';
			} elseif ( ActionRegistry::OUTGOING_WEBHOOK === $key ) {
				$detail = (string) ( $config['method'] ?? 'POST' ) . ' ' . (string) wp_parse_url( (string) ( $config['url'] ?? '' ), PHP_URL_HOST );
			} elseif ( ActionRegistry::CREATE_COUPON === $key ) {
				$detail = (string) ( $config['prefix'] ?? 'NOW' ) . ' · ' . (string) ( $config['amount'] ?? '' );
			} elseif ( ActionRegistry::ADD_ORDER_NOTE === $key ) {
				$detail = mb_substr( trim( (string) ( $config['note'] ?? '' ) ), 0, 40 );
			}

			return '' !== $detail ? $label . '：' . $detail : $label;
		}

		if ( AutomationRepository::KIND_WAIT === $kind ) {
			$seconds = (int) ( $step['delay_seconds'] ?? 0 );

			return $seconds > 0
				? sprintf(
					/* translators: %s: human duration such as "1 天 2 小時". */
					__( '等待 %s', 'now-mailer' ),
					self::duration_text( $seconds )
				)
				: __( '不等待', 'now-mailer' );
		}

		if ( AutomationRepository::KIND_EMAIL === $kind ) {
			$subject = trim( (string) ( $config['subject'] ?? '' ) );

			return '' !== $subject ? $subject : __( '尚未設定主旨', 'now-mailer' );
		}

		if ( AutomationRepository::KIND_CONDITION === $kind ) {
			$groups = (array) ( $config['conditions']['groups'] ?? array() );
			$group_count = 0;
			$row_count   = 0;

			foreach ( $groups as $group ) {
				if ( ! is_array( $group ) ) {
					continue;
				}

				$group_count++;
				$row_count += count( $group );
			}

			return sprintf(
				/* translators: 1: condition group count, 2: condition row count. */
				__( '%1$d 組條件 · %2$d 個條件', 'now-mailer' ),
				$group_count,
				$row_count
			);
		}

		if ( AutomationRepository::KIND_SPLIT === $kind ) {
			return sprintf(
				'A %d%% / B %d%%',
				(int) ( $config['weight_a'] ?? AutomationRepository::SPLIT_DEFAULT_WEIGHT ),
				(int) ( $config['weight_b'] ?? AutomationRepository::SPLIT_DEFAULT_WEIGHT )
			);
		}

		if ( AutomationRepository::KIND_GOAL === $kind ) {
			$event = (string) ( $config['event'] ?? AutomationRepository::GOAL_TERM_ATTACHED );
			$parts = array( AutomationRepository::goal_events()[ $event ] ?? $event );

			if ( AutomationRepository::is_goal_term_event( $event ) ) {
				$names  = self::term_name_map();
				$picked = array();

				foreach ( (array) ( $config['term_ids'] ?? array() ) as $term_id ) {
					if ( isset( $names[ (int) $term_id ] ) ) {
						$picked[] = $names[ (int) $term_id ];
					}
				}
			} else {
				$picked = array();

				foreach ( (array) ( $config['statuses'] ?? array() ) as $status_option ) {
					if ( Status::is_valid( (string) $status_option ) ) {
						$picked[] = Status::label( (string) $status_option );
					}
				}
			}

			if ( array() !== $picked ) {
				$parts[] = implode( '、', array_values( array_unique( $picked ) ) );
			}

			$parts[] = AutomationRepository::GOAL_MODE_OPTIONAL === (string) ( $config['mode'] ?? '' )
				? __( '選用', 'now-mailer' )
				: __( '必經', 'now-mailer' );

			$timeout = (int) ( $config['timeout_seconds'] ?? 0 );

			if ( $timeout > 0 ) {
				$parts[] = sprintf(
					/* translators: %s: human duration. */
					__( '逾時 %s', 'now-mailer' ),
					self::duration_text( $timeout )
				);
			}

			return implode( ' · ', $parts );
		}

		if ( AutomationRepository::KIND_END === $kind ) {
			return __( '流程結束', 'now-mailer' );
		}

		return self::kind_label( $kind );
	}

	/**
	 * Largest exact unit for a stored seconds value.
	 *
	 * @return array{value: int, unit: string}
	 */
	private static function duration_parts( int $seconds ): array {
		$seconds = max( 0, $seconds );

		if ( $seconds > 0 ) {
			foreach ( array( 'days' => 86400, 'hours' => 3600, 'minutes' => 60 ) as $unit => $size ) {
				if ( 0 === $seconds % $size ) {
					return array(
						'value' => intdiv( $seconds, $size ),
						'unit'  => $unit,
					);
				}
			}
		}

		return array(
			'value' => $seconds,
			'unit'  => 'seconds',
		);
	}

	/**
	 * Human duration without a leading verb.
	 */
	private static function duration_text( int $seconds ): string {
		$seconds = max( 0, $seconds );
		$parts   = array();

		foreach ( array( 86400 => __( '天', 'now-mailer' ), 3600 => __( '小時', 'now-mailer' ), 60 => __( '分', 'now-mailer' ), 1 => __( '秒', 'now-mailer' ) ) as $size => $label ) {
			$value = intdiv( $seconds, $size );

			if ( $value > 0 ) {
				$parts[] = $value . ' ' . $label;
				$seconds -= $value * $size;
			}
		}

		return implode( ' ', $parts );
	}

}
