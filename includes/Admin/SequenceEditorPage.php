<?php
/**
 * Server-rendered sequence editor.
 *
 * Inline JavaScript adds, removes, swaps, and reindexes step cards, keeps the
 * lossless delay fields in sync, and refreshes the from-enrollment timeline.
 * The browser posts a normal `steps[]` array; the repository validates it again.
 *
 * @package NowCRM
 */

namespace NowCRM\Admin;

use NowCRM\Segments\SegmentRepository;
use NowCRM\Sequences\AudienceResolver;
use NowCRM\Sequences\SequenceRepository;
use NowCRM\Support\Capabilities;
use NowCRM\Support\Settings;
use NowCRM\Terms\TermRepository;

defined( 'ABSPATH' ) || exit;

final class SequenceEditorPage {

	/**
	 * Enqueue the sequence editor script and localized configuration.
	 */
	public static function enqueue(): void {
		$id = absint( Menu::query( 'id' ) );

		wp_enqueue_script(
			'nowcrm-sequence-editor',
			plugins_url( 'assets/js/sequence-editor.js', NOWCRM_FILE ),
			array(),
			(string) filemtime( NOWCRM_DIR . '/assets/js/sequence-editor.js' ),
			true
		);
		wp_localize_script(
			'nowcrm-sequence-editor',
			'nowcrmSequenceEditorConfig',
			array(
				'blockEditorUrl'  => ContentEditorPage::url( 'sequence', $id, true ),
				'loading'         => __( '正在載入區塊編輯器…', 'now-mailer' ),
				'failed'          => __( '無法載入區塊編輯器，請切換為 HTML 或重新載入頁面。', 'now-mailer' ),
				'empty'           => __( '請先輸入內容再儲存。', 'now-mailer' ),
				'maxDelaySeconds' => (int) SequenceRepository::MAX_DELAY_SECONDS,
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

		$id       = absint( Menu::query( 'id' ) );
		$repo     = new SequenceRepository();
		$sequence = $repo->get( $id );

		if ( ! $sequence ) {
			printf(
				'<div class="wrap nowcrm-wrap"><div class="notice notice-error"><p>%s</p> <a href="%s">%s</a></div></div>',
				esc_html__( '找不到序列。', 'now-mailer' ),
				esc_url( Menu::page_url( Menu::SEQUENCES_SLUG ) ),
				esc_html__( '返回列表', 'now-mailer' )
			);

			return;
		}

		$steps        = (array) $sequence['steps'];
		$audience     = (array) $sequence['audience'];
		$audience_type = (string) ( $audience['type'] ?? AudienceResolver::TYPE_ALL );
		$lists        = ( new TermRepository() )->all( TermRepository::TYPE_LIST );
		$tags         = ( new TermRepository() )->all( TermRepository::TYPE_TAG );
		$segments     = ( new SegmentRepository() )->all(
			array(
				'status'         => 'active',
				'include_system' => false,
			)
		);
		$system       = \NowCRM\Segments\SystemSegments::all();
		$filters      = AudienceResolver::TYPE_FILTERS === $audience_type ? ( $audience['filters'] ?? null ) : null;
		$form_url     = admin_url( 'admin-post.php' );
		$list_url     = Menu::page_url( Menu::SEQUENCES_SLUG );
		$runs_url     = Menu::page_url( Menu::SEQUENCE_RUNS_SLUG, array( 'id' => $id ) );
		?>
		<div class="wrap nowcrm-wrap nowcrm-form-workspace nowcrm-sequence-editor">
			<div class="nowcrm-form-workspace__header">
				<div class="nowcrm-form-workspace__heading">
					<h1><?php esc_html_e( '序列編輯器', 'now-mailer' ); ?></h1>
					<p class="nowcrm-form-workspace__meta">
						<?php
						printf(
							/* translators: %d: number of steps. */
							esc_html__( '%d 個步驟', 'now-mailer' ),
							count( $steps )
						);
						?>
						· <?php echo esc_html( SequenceListPage::audience_label( $audience ) ); ?>
						· <?php echo esc_html( SequenceListPage::status_label( (string) $sequence['status'] ) ); ?>
					</p>
				</div>
				<div class="nowcrm-form-workspace__actions">
					<button type="button" class="button button-primary" id="nowcrm-add-step"><?php esc_html_e( '新增郵件', 'now-mailer' ); ?></button>
					<a class="button" href="<?php echo esc_url( $runs_url ); ?>"><?php esc_html_e( '追蹤紀錄', 'now-mailer' ); ?></a>
					<a class="button" href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( '返回列表', 'now-mailer' ); ?></a>
				</div>
			</div>

			<?php Actions::render_notice(); ?>

			<?php if ( ! Settings::bool( 'email_sending_enabled' ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( '實際寄送未開啟：序列會建立佇列，但佇列不會寄出任何信件。', 'now-mailer' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( $form_url ); ?>" id="nowcrm-sequence-form" data-testid="sequence-form">
				<input type="hidden" name="action" value="nowcrm_save_sequence" />
				<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>" />
				<?php wp_nonce_field( 'nowcrm_save_sequence' ); ?>

				<details class="nowcrm-panel nowcrm-sequence-settings" id="nowcrm-sequence-settings">
					<summary><?php esc_html_e( '序列設定', 'now-mailer' ); ?></summary>
					<div class="nowcrm-sequence-settings__body">
					<h2><?php esc_html_e( '基本設定', 'now-mailer' ); ?></h2>
					<div class="nowcrm-inline-form">
						<label>
							<span><?php esc_html_e( '名稱', 'now-mailer' ); ?></span>
							<input type="text" name="name" class="regular-text" required="required"
								value="<?php echo esc_attr( (string) $sequence['name'] ); ?>" data-testid="sequence-name" />
						</label>

						<label>
							<span><?php esc_html_e( '狀態', 'now-mailer' ); ?></span>
							<select name="status" data-testid="sequence-status">
								<?php foreach ( SequenceListPage::status_labels() as $status => $label ) : ?>
									<option value="<?php echo esc_attr( $status ); ?>" <?php selected( (string) $sequence['status'], $status ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>

						<label>
							<input type="checkbox" name="allow_reentry" value="1" <?php checked( ! empty( $sequence['allow_reentry'] ) ); ?> />
							<?php esc_html_e( '完成後允許再次加入', 'now-mailer' ); ?>
						</label>
					</div>
					<p class="description"><?php esc_html_e( '預設不允許重複加入。勾選後，只有在上一輪完成時才會建立新的追蹤；已取消的追蹤可直接重新加入。暫停中的序列不會處理下一步。', 'now-mailer' ); ?></p>

				<div class="nowcrm-panel nowcrm-sequence-settings__group">
					<h2><?php esc_html_e( '受眾', 'now-mailer' ); ?></h2>
					<div class="nowcrm-audience-options">
						<?php
						$types = array(
							AudienceResolver::TYPE_ALL     => __( '所有已訂閱聯絡人', 'now-mailer' ),
							AudienceResolver::TYPE_LIST    => __( '名單', 'now-mailer' ),
							AudienceResolver::TYPE_TAG     => __( '標籤', 'now-mailer' ),
							AudienceResolver::TYPE_SEGMENT => __( '儲存的分眾', 'now-mailer' ),
							AudienceResolver::TYPE_FILTERS => __( '進階篩選條件', 'now-mailer' ),
						);
						?>
						<?php foreach ( $types as $type => $label ) : ?>
							<label>
								<input type="radio" name="audience_type" value="<?php echo esc_attr( $type ); ?>"
									<?php checked( $audience_type, $type ); ?> data-audience-type="<?php echo esc_attr( $type ); ?>" />
								<?php echo esc_html( $label ); ?>
							</label>
						<?php endforeach; ?>
					</div>

					<div class="nowcrm-audience-panel" data-audience-panel="all">
						<p class="description"><?php esc_html_e( '寄送前會再次檢查訂閱狀態與抑制名單。', 'now-mailer' ); ?></p>
					</div>

					<div class="nowcrm-audience-panel" data-audience-panel="list">
						<label>
							<span><?php esc_html_e( '名單', 'now-mailer' ); ?></span>
							<select name="list_term_id">
								<option value="0"><?php esc_html_e( '選擇名單', 'now-mailer' ); ?></option>
								<?php foreach ( $lists as $term ) : ?>
									<option value="<?php echo esc_attr( (string) $term['id'] ); ?>"
										<?php selected( (int) ( $audience['term_id'] ?? 0 ), (int) $term['id'] ); ?>>
										<?php echo esc_html( (string) $term['name'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
						<?php if ( array() === $lists ) : ?>
							<p class="description"><?php esc_html_e( '目前沒有名單，請先到「名單」建立。', 'now-mailer' ); ?></p>
						<?php endif; ?>
					</div>

					<div class="nowcrm-audience-panel" data-audience-panel="tag">
						<label>
							<span><?php esc_html_e( '標籤', 'now-mailer' ); ?></span>
							<select name="tag_term_id">
								<option value="0"><?php esc_html_e( '選擇標籤', 'now-mailer' ); ?></option>
								<?php foreach ( $tags as $term ) : ?>
									<option value="<?php echo esc_attr( (string) $term['id'] ); ?>"
										<?php selected( (int) ( $audience['term_id'] ?? 0 ), (int) $term['id'] ); ?>>
										<?php echo esc_html( (string) $term['name'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
						<?php if ( array() === $tags ) : ?>
							<p class="description"><?php esc_html_e( '目前沒有標籤，請先到「標籤」建立。', 'now-mailer' ); ?></p>
						<?php endif; ?>
					</div>

					<div class="nowcrm-audience-panel" data-audience-panel="segment">
						<label>
							<span><?php esc_html_e( '分眾', 'now-mailer' ); ?></span>
							<select name="segment_id">
								<option value=""><?php esc_html_e( '選擇分眾', 'now-mailer' ); ?></option>
								<?php foreach ( $system as $segment ) : ?>
									<option value="<?php echo esc_attr( (string) $segment['ref'] ); ?>"
										<?php selected( (string) ( $audience['segment_id'] ?? '' ), (string) $segment['ref'] ); ?>>
										<?php echo esc_html( (string) $segment['name'] ); ?>
									</option>
								<?php endforeach; ?>
								<?php foreach ( $segments as $segment ) : ?>
									<option value="<?php echo esc_attr( (string) $segment['id'] ); ?>"
										<?php selected( (string) ( $audience['segment_id'] ?? '' ), (string) $segment['id'] ); ?>>
										<?php echo esc_html( (string) $segment['name'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
					</div>

					<div class="nowcrm-audience-panel" data-audience-panel="filters">
						<?php ContactAdvancedFilters::render( $filters ); ?>
					</div>
					</div>
					</div>
				</details>

				<div class="nowcrm-sequence-editor__bar" data-sequence-editor-bar hidden>
					<button type="button" class="button" data-sequence-back><?php esc_html_e( '← 返回序列', 'now-mailer' ); ?></button>
					<strong data-sequence-editor-title></strong>
					<div class="nowcrm-step-card__actions">
						<button type="button" class="button button-small" data-step-action="up"><?php esc_html_e( '上移', 'now-mailer' ); ?></button>
						<button type="button" class="button button-small" data-step-action="down"><?php esc_html_e( '下移', 'now-mailer' ); ?></button>
						<button type="button" class="button button-small button-link-delete" data-step-action="remove"><?php esc_html_e( '刪除', 'now-mailer' ); ?></button>
					</div>
				</div>

				<div class="nowcrm-panel nowcrm-sequence-steps-panel">
					<h2><?php esc_html_e( '郵件步驟', 'now-mailer' ); ?></h2>
					<p class="description"><?php esc_html_e( '點選步驟即可編輯；變更步驟會影響進行中的追蹤，建議先暫停序列。', 'now-mailer' ); ?></p>

					<div id="nowcrm-sequence-steps" data-testid="sequence-steps">
						<?php foreach ( $steps as $index => $step ) : ?>
							<?php
							self::render_step(
								(int) $index,
								$step,
								false,
								$id,
								(int) ( $steps[ $index - 1 ]['delay_seconds'] ?? 0 )
							);
							?>
						<?php endforeach; ?>
					</div>
				</div>

				<div class="nowcrm-form-workspace__submit">
					<button type="submit" class="button button-primary" data-testid="sequence-save"><?php esc_html_e( '儲存序列', 'now-mailer' ); ?></button>
					<a class="button" href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( '返回列表', 'now-mailer' ); ?></a>
				</div>
			</form>

			<?php if ( SequenceRepository::STATUS_ACTIVE === $sequence['status'] && array() !== $steps ) : ?>
				<div class="nowcrm-panel">
					<h2><?php esc_html_e( '加入受眾', 'now-mailer' ); ?></h2>
					<p class="description"><?php esc_html_e( '每次最多 100 位。已在序列中、未訂閱或已抑制的聯絡人會跳過，並在列表頁顯示結果。', 'now-mailer' ); ?></p>
					<form method="post" action="<?php echo esc_url( $form_url ); ?>" class="nowcrm-inline-form">
						<input type="hidden" name="action" value="nowcrm_enroll_sequence" />
						<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>" />
						<?php wp_nonce_field( 'nowcrm_enroll_sequence' ); ?>
						<button type="submit" class="button button-primary"><?php esc_html_e( '加入下一批受眾', 'now-mailer' ); ?></button>
					</form>
				</div>
			<?php endif; ?>

			<template id="nowcrm-sequence-step-template">
				<?php self::render_step( 0, array(), true, $id ); ?>
			</template>

		</div>
		<?php
	}

	/**
	 * Units offered by the step delay control.
	 *
	 * @return array<string, string>
	 */
	public static function delay_units(): array {
		return array(
			'minutes' => __( '分鐘', 'now-mailer' ),
			'hours'   => __( '小時', 'now-mailer' ),
			'days'    => __( '天', 'now-mailer' ),
		);
	}

	/**
	 * Split exact seconds into a lossless editor value, unit, and second remainder.
	 *
	 * Legacy values that do not divide evenly use minutes plus the remaining
	 * seconds, so the stored second count never changes.
	 *
	 * @return array{value: int, unit: string, seconds: int}
	 */
	public static function delay_parts( int $seconds ): array {
		$seconds = max( 0, $seconds );

		if ( 0 === $seconds ) {
			return array( 'value' => 0, 'unit' => 'minutes', 'seconds' => 0 );
		}

		if ( 0 === $seconds % DAY_IN_SECONDS ) {
			return array( 'value' => intdiv( $seconds, DAY_IN_SECONDS ), 'unit' => 'days', 'seconds' => 0 );
		}

		if ( 0 === $seconds % HOUR_IN_SECONDS ) {
			return array( 'value' => intdiv( $seconds, HOUR_IN_SECONDS ), 'unit' => 'hours', 'seconds' => 0 );
		}

		return array(
			'value'   => intdiv( $seconds, MINUTE_IN_SECONDS ),
			'unit'    => 'minutes',
			'seconds' => $seconds % MINUTE_IN_SECONDS,
		);
	}

	/**
	 * Human-readable duration.
	 */
	public static function format_delay( int $seconds ): string {
		$seconds = max( 0, $seconds );

		if ( 0 === $seconds ) {
			return __( '立即', 'now-mailer' );
		}

		$days    = intdiv( $seconds, DAY_IN_SECONDS );
		$hours   = intdiv( $seconds % DAY_IN_SECONDS, HOUR_IN_SECONDS );
		$minutes = intdiv( $seconds % HOUR_IN_SECONDS, MINUTE_IN_SECONDS );
		$rest    = $seconds % MINUTE_IN_SECONDS;
		$parts   = array();

		if ( $days > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of days. */
				__( '%d 天', 'now-mailer' ),
				$days
			);
		}

		if ( $hours > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of hours. */
				__( '%d 小時', 'now-mailer' ),
				$hours
			);
		}

		if ( $minutes > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of minutes. */
				__( '%d 分鐘', 'now-mailer' ),
				$minutes
			);
		}

		if ( $rest > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of seconds. */
				__( '%d 秒', 'now-mailer' ),
				$rest
			);
		}

		return implode( ' ', $parts );
	}

	/**
	 * One step card.
	 *
	 * @param int                  $index         Step position.
	 * @param array<string, mixed> $step          Step values.
	 * @param bool                 $is_template   Render the blank template.
	 * @param int                  $sequence_id   Persisted owning sequence ID.
	 * @param int                  $previous_delay Previous step delay in seconds.
	 */
	private static function render_step( int $index, array $step = array(), bool $is_template = false, int $sequence_id = 0, int $previous_delay = 0 ): void {
		$name      = (string) ( $step['name'] ?? ( $is_template ? '' : '步驟 ' . ( $index + 1 ) ) );
		$subject   = (string) ( $step['subject'] ?? '' );
		$preheader = (string) ( $step['preheader'] ?? '' );
		$mode      = (string) ( $step['mode'] ?? ( $is_template ? 'blocks' : 'html' ) );
		$content   = (string) ( $step['content'] ?? '' );
		$delay     = (int) ( $step['delay_seconds'] ?? 0 );
		$uuid      = (string) ( $step['uuid'] ?? '' );
		$parts     = self::delay_parts( $delay );
		$interval  = max( 0, $delay - $previous_delay );
		$prefix    = 'steps[' . $index . ']';
		$summary   = self::format_delay( $delay ) . ' · ' . ( '' !== $subject ? $subject : __( '未設定主旨', 'now-mailer' ) );
		?>
		<div class="nowcrm-sequence-step" data-nowcrm-step
			data-workflow-email data-workflow-source-id="<?php echo esc_attr( (string) $sequence_id ); ?>">
			<div class="nowcrm-step-card__head">
				<input type="hidden" name="<?php echo esc_attr( $prefix ); ?>[uuid]" value="<?php echo esc_attr( $uuid ); ?>" data-step-uuid />
				<span class="nowcrm-step-card__badge" data-step-badge aria-hidden="true"><?php echo esc_html( (string) ( $index + 1 ) ); ?></span>
				<div class="nowcrm-step-card__identity">
					<span class="nowcrm-step-card__label"><?php esc_html_e( '步驟', 'now-mailer' ); ?> <span data-step-number><?php echo esc_html( (string) ( $index + 1 ) ); ?></span></span>
					<p class="nowcrm-step-card__summary" data-step-summary><?php echo esc_html( $summary ); ?></p>
				</div>
				<div class="nowcrm-step-card__actions">
					<button type="button" class="button button-small" data-step-action="edit"><?php esc_html_e( '編輯', 'now-mailer' ); ?></button>
					<button type="button" class="button button-small" data-step-action="up"><?php esc_html_e( '上移', 'now-mailer' ); ?></button>
					<button type="button" class="button button-small" data-step-action="down"><?php esc_html_e( '下移', 'now-mailer' ); ?></button>
					<button type="button" class="button button-small button-link-delete" data-step-action="remove"><?php esc_html_e( '刪除', 'now-mailer' ); ?></button>
				</div>
			</div>
			<div class="nowcrm-step-card__body" data-step-body>
				<div class="nowcrm-step-grid">
					<label>
						<span><?php esc_html_e( '步驟名稱', 'now-mailer' ); ?></span>
						<input type="text" name="<?php echo esc_attr( $prefix ); ?>[name]" value="<?php echo esc_attr( $name ); ?>" data-step-name />
					</label>
					<div class="nowcrm-step-delay" data-nowcrm-delay>
						<span><?php esc_html_e( '延遲（從加入起算）', 'now-mailer' ); ?></span>
						<div class="nowcrm-step-delay__fields">
							<input type="number" min="0" step="1" data-delay-value
								name="<?php echo esc_attr( $prefix ); ?>[delay_value]"
								value="<?php echo esc_attr( (string) $parts['value'] ); ?>"
								aria-label="<?php esc_attr_e( '延遲數量', 'now-mailer' ); ?>" />
							<select name="<?php echo esc_attr( $prefix ); ?>[delay_unit]" data-delay-unit
								aria-label="<?php esc_attr_e( '延遲單位', 'now-mailer' ); ?>">
								<?php foreach ( self::delay_units() as $unit => $label ) : ?>
									<option value="<?php echo esc_attr( $unit ); ?>" <?php selected( $parts['unit'], $unit ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<label class="nowcrm-step-delay__seconds">
								<span><?php esc_html_e( '秒', 'now-mailer' ); ?></span>
								<input type="number" min="0" max="59" step="1" data-delay-remainder
									name="<?php echo esc_attr( $prefix ); ?>[delay_seconds_part]"
									value="<?php echo esc_attr( (string) $parts['seconds'] ); ?>"
									aria-label="<?php esc_attr_e( '延遲餘秒', 'now-mailer' ); ?>" />
							</label>
						</div>
						<input type="hidden" name="<?php echo esc_attr( $prefix ); ?>[delay_seconds]"
							value="<?php echo esc_attr( (string) $delay ); ?>" data-delay-seconds />
						<p class="description" data-delay-summary>
							<?php
							printf(
								/* translators: 1: readable duration, 2: seconds. */
								esc_html__( '加入後 %1$s（%2$d 秒）', 'now-mailer' ),
								esc_html( self::format_delay( $delay ) ),
								(int) $delay
							);
							?>
							<?php if ( $index > 0 ) : ?>
								<span>· <?php echo esc_html( sprintf( /* translators: %s: readable duration. */ __( '距上一步 %s', 'now-mailer' ), self::format_delay( $interval ) ) ); ?></span>
							<?php endif; ?>
						</p>
					</div>
					<label>
						<span><?php esc_html_e( '內容格式', 'now-mailer' ); ?></span>
						<select name="<?php echo esc_attr( $prefix ); ?>[mode]" data-workflow-field="mode">
							<option value="html" <?php selected( $mode, 'html' ); ?>><?php esc_html_e( 'HTML', 'now-mailer' ); ?></option>
							<option value="blocks" <?php selected( $mode, 'blocks' ); ?>><?php esc_html_e( 'Gutenberg Blocks', 'now-mailer' ); ?></option>
						</select>
					</label>
				</div>

				<div class="nowcrm-step-meta">
					<label>
						<span><?php esc_html_e( '主旨', 'now-mailer' ); ?></span>
						<input type="text" name="<?php echo esc_attr( $prefix ); ?>[subject]" value="<?php echo esc_attr( $subject ); ?>"
							required="required" data-workflow-field="subject" />
					</label>

					<label>
						<span><?php esc_html_e( 'Preheader', 'now-mailer' ); ?></span>
						<input type="text" name="<?php echo esc_attr( $prefix ); ?>[preheader]" value="<?php echo esc_attr( $preheader ); ?>"
							data-workflow-field="preheader" />
					</label>
				</div>

				<div class="nowcrm-step-content">
					<div class="nowcrm-step-content__pane" data-content-html>
						<label>
							<span><?php esc_html_e( '內容（Raw HTML）', 'now-mailer' ); ?></span>
							<textarea name="<?php echo esc_attr( $prefix ); ?>[content]" rows="12" class="large-text code"
								required="required" data-workflow-field="content"><?php echo esc_textarea( $content ); ?></textarea>
						</label>
					</div>

					<div class="nowcrm-step-content__pane" data-content-blocks hidden>
						<span class="nowcrm-step-content__label"><?php esc_html_e( '內容（Gutenberg Blocks）', 'now-mailer' ); ?></span>
						<div class="nowcrm-step-content__frame" data-sequence-frame-host></div>
						<p class="description nowcrm-step-content__status" data-sequence-frame-status role="status" aria-live="polite"></p>
					</div>

					<p class="nowcrm-step-content__error" data-content-error role="alert" hidden></p>
				</div>

				<div class="nowcrm-workflow-email__tools">
					<?php WorkflowEmail::render_tools( 'sequence' ); ?>
				</div>
			</div>
		</div>
		<?php
	}
}
