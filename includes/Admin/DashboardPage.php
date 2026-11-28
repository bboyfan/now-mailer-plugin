<?php
/**
 * NOW Mailer overview. Executive two-column workspace with primary KPIs,
 * switchable trend chart, recent activity, email performance funnel, order
 * summary, and status snapshots. Every count links to its owning screen.
 *
 * Nothing here mutates data, and actions that need a different capability
 * (settings, manual queue runs) live on their own screens.
 *
 * @package NowCRM
 */

namespace NowCRM\Admin;

use NowCRM\Automation\AutomationRepository;
use NowCRM\Automation\RunRepository;
use NowCRM\Campaign\Campaigns;
use NowCRM\Campaign\Recurring;
use NowCRM\Cart\CartRepository;
use NowCRM\Contacts\ContactRepository;
use NowCRM\Contacts\Status;
use NowCRM\Email\Queue;
use NowCRM\Email\Tracking;
use NowCRM\Reports\DateRange;
use NowCRM\Reports\ReportService;
use NowCRM\Support\Capabilities;
use NowCRM\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class DashboardPage {

	/**
	 * Growth spans offered by the overview. The first match wins; any other
	 * value in the query string falls back to the default span.
	 */
	private const GROWTH_DAYS = array( 7, 30, 90 );

	/**
	 * Default growth span, in local days.
	 */
	private const GROWTH_DEFAULT = 30;

	/**
	 * Trend metrics switchable on the dashboard.
	 */
	private const METRICS = array( 'contacts', 'sent', 'opens', 'clicks' );

	/**
	 * Default trend metric.
	 */
	private const METRIC_DEFAULT = 'contacts';

	/**
	 * Rows shown by each bounded list.
	 */
	private const RECENT_LIMIT = 5;

	/**
	 * Render the overview.
	 */
	public static function render(): void {
		if ( ! Capabilities::can_manage_contacts() ) {
			wp_die( esc_html__( '沒有權限。', 'now-mailer' ), '', array( 'response' => 403 ) );
		}

		$contacts  = new ContactRepository();
		$counts    = $contacts->count_by_status();
		$queue     = ( new Queue() )->status();
		$carts     = ( new CartRepository() )->stats();

		$recent_contacts = $contacts->search(
			array(
				'per_page' => self::RECENT_LIMIT,
				'orderby'  => 'created_at',
				'order'    => 'DESC',
			)
		);
		$recent_contacts = (array) ( $recent_contacts['items'] ?? array() );

		$repository         = new AutomationRepository();
		$automation_catalog = $repository->catalog( '', AutomationRepository::STATUS_ACTIVE, 1, self::RECENT_LIMIT );
		$automations        = (array) ( $automation_catalog['items'] ?? array() );
		$automation_counts  = (array) ( $automation_catalog['counts'] ?? array() );

		$campaigns = get_posts(
			array(
				'post_type'           => Campaigns::POST_TYPE,
				'post_status'         => 'any',
				'posts_per_page'      => 8,
				'orderby'             => 'ID',
				'order'               => 'DESC',
				'no_found_rows'       => true,
				'ignore_sticky_posts' => true,
				'meta_query'          => Recurring::exclude_meta_query(),
			)
		);

		$campaigns = array_values(
			array_filter(
				$campaigns,
				static function ( \WP_Post $post ): bool {
					return current_user_can( 'edit_post', $post->ID );
				}
			)
		);

		$post_type       = get_post_type_object( Campaigns::POST_TYPE );
		$can_create      = $post_type && current_user_can( $post_type->cap->create_posts );
		$engagement      = ( new Tracking() )->campaign_engagement_stats( wp_list_pluck( $campaigns, 'ID' ) );
		$total_campaigns = self::campaign_total_count();

		$reports = new ReportService();
		$days    = self::growth_days();
		$metric  = self::selected_metric();
		$range   = self::growth_range( $days );

		if ( 'contacts' === $metric ) {
			$trend_series = $reports->contact_growth( $range );
			$new_contacts = array_sum( $trend_series );
		} else {
			$email_trends = $reports->email_trends( $range );
			$trend_series = match ( $metric ) {
				'opens'  => $email_trends['opens'],
				'clicks' => $email_trends['clicks'],
				default  => $email_trends['accepted'],
			};
			$new_contacts = $reports->contact_new_count( $range );
		}

		$metric_meta  = self::metric_meta( $metric, $range );
		$email_totals = $reports->totals( $reports->campaign_rows( $range ) );
		$period_total = match ( $metric ) {
			'contacts' => $new_contacts,
			'opens'    => (int) ( $email_totals['opens'] ?? 0 ),
			'clicks'   => (int) ( $email_totals['clicks'] ?? 0 ),
			default    => (int) ( $email_totals['accepted'] ?? 0 ),
		};
		$today_orders = $reports->order_summary( self::today_range() );
		$month_orders = $reports->order_summary( self::month_range() );

		$total_contacts      = array_sum( $counts );
		$subscribed_contacts = (int) ( $counts[ Status::SUBSCRIBED ] ?? 0 );
		$accepted_emails     = (int) ( $queue['accepted'] ?? 0 );
		$queued_emails       = (int) ( $queue['queued'] ?? 0 ) + (int) ( $queue['sending'] ?? 0 );
		$failed_emails       = (int) ( $queue['failed'] ?? 0 );
		$active_automations  = (int) ( $automation_counts[ AutomationRepository::STATUS_ACTIVE ] ?? 0 );

		$active_automation_runs = $repository->run_counts_by_automation_status( AutomationRepository::STATUS_ACTIVE );
		$active_runs            = (int) ( $active_automation_runs[ RunRepository::STATUS_ACTIVE ] ?? 0 );
		$waiting_runs           = (int) ( $active_automation_runs[ RunRepository::STATUS_WAITING ] ?? 0 );
		$run_map                = array();
		foreach ( $automations as $automation ) {
			$automation_id             = (int) $automation['id'];
			$run_map[ $automation_id ] = $repository->run_counts( $automation_id );
		}

		$sent_recent = 0;
		foreach ( $campaigns as $campaign_item ) {
			if ( Campaigns::STATUS_SENT === Campaigns::state( (int) $campaign_item->ID ) ) {
				++$sent_recent;
			}
		}
		?>
		<div class="wrap nowcrm-wrap nowcrm-analytics">
			<div class="nowcrm-contacts__head">
				<h1 class="wp-heading-inline"><?php esc_html_e( 'NOW Mailer 總覽', 'now-mailer' ); ?></h1>
				<div class="nowcrm-contacts__toolbar">
					<a class="button" href="<?php echo esc_url( Menu::page_url( ReportsPage::SLUG ) ); ?>"><?php esc_html_e( '報表', 'now-mailer' ); ?></a>
					<?php if ( $can_create ) : ?>
						<a class="button button-primary" href="<?php echo esc_url( CampaignCreatePage::url() ); ?>"><?php esc_html_e( '新增電子報', 'now-mailer' ); ?></a>
					<?php endif; ?>
				</div>
			</div>
			<hr class="wp-header-end" />
			<?php Actions::render_notice(); ?>

			<?php if ( Capabilities::can_manage_settings() && ! Settings::bool( 'email_sending_enabled' ) ) : ?>
				<div class="notice notice-warning"><p>
					<?php
					printf(
						/* translators: %s: settings URL. */
						esc_html__( '實際寄送目前關閉，佇列只會累積。只有具備設定權限的人可以前往 %s 開啟寄送。', 'now-mailer' ),
						'<a href="' . esc_url( Menu::page_url( Menu::SETTINGS_SLUG ) ) . '">' . esc_html__( '設定', 'now-mailer' ) . '</a>'
					);
					?>
				</p></div>
			<?php endif; ?>

			<div class="nowcrm-dash">
				<div class="nowcrm-dash__main">
					<div class="nowcrm-dash__kpis" aria-label="<?php esc_attr_e( '關鍵指標', 'now-mailer' ); ?>">
						<a class="nowcrm-dash__kpi" href="<?php echo esc_url( Menu::page_url( Menu::SLUG, array( 'status' => Status::SUBSCRIBED ) ) ); ?>">
							<span class="nowcrm-dash__kpi-label"><?php esc_html_e( '已訂閱聯絡人', 'now-mailer' ); ?></span>
							<strong class="nowcrm-dash__kpi-value"><?php echo esc_html( number_format_i18n( $subscribed_contacts ) ); ?></strong>
							<span class="nowcrm-dash__kpi-meta">
								<?php
								printf(
									/* translators: 1: total contacts, 2: days, 3: new contacts. */
									esc_html__( '總計 %1$s · 近 %2$d 天 +%3$s', 'now-mailer' ),
									esc_html( number_format_i18n( $total_contacts ) ),
									(int) $days,
									esc_html( number_format_i18n( $new_contacts ) )
								);
								?>
							</span>
						</a>

						<a class="nowcrm-dash__kpi" href="<?php echo esc_url( Menu::page_url( Menu::EMAIL_SLUG, array( 'status' => 'accepted' ) ) ); ?>">
							<span class="nowcrm-dash__kpi-label"><?php esc_html_e( '已交付郵件', 'now-mailer' ); ?></span>
							<strong class="nowcrm-dash__kpi-value"><?php echo esc_html( number_format_i18n( $accepted_emails ) ); ?></strong>
							<span class="nowcrm-dash__kpi-meta">
								<?php
								if ( $failed_emails > 0 ) {
									printf(
										/* translators: 1: queued emails, 2: failed emails. */
										esc_html__( '待寄 %1$s · 失敗 %2$s', 'now-mailer' ),
										esc_html( number_format_i18n( $queued_emails ) ),
										esc_html( number_format_i18n( $failed_emails ) )
									);
								} else {
									printf(
										/* translators: %s: queued emails. */
										esc_html__( '佇列待寄 %s', 'now-mailer' ),
										esc_html( number_format_i18n( $queued_emails ) )
									);
								}
								?>
							</span>
						</a>

						<a class="nowcrm-dash__kpi" href="<?php echo esc_url( Menu::page_url( Menu::CAMPAIGNS_SLUG ) ); ?>">
							<span class="nowcrm-dash__kpi-label"><?php esc_html_e( '電子報', 'now-mailer' ); ?></span>
							<strong class="nowcrm-dash__kpi-value"><?php echo esc_html( number_format_i18n( $total_campaigns ) ); ?></strong>
							<span class="nowcrm-dash__kpi-meta">
								<?php
								if ( $campaigns ) {
									printf(
										/* translators: 1: recent count, 2: sent count. */
										esc_html__( '最近 %1$d 封中已寄 %2$d', 'now-mailer' ),
										count( $campaigns ),
										(int) $sent_recent
									);
								} else {
									esc_html_e( '尚無電子報', 'now-mailer' );
								}
								?>
							</span>
						</a>

						<a class="nowcrm-dash__kpi" href="<?php echo esc_url( Menu::page_url( Menu::AUTOMATIONS_SLUG ) ); ?>">
							<span class="nowcrm-dash__kpi-label"><?php esc_html_e( '啟用中自動化', 'now-mailer' ); ?></span>
							<strong class="nowcrm-dash__kpi-value"><?php echo esc_html( number_format_i18n( $active_automations ) ); ?></strong>
							<span class="nowcrm-dash__kpi-meta">
								<?php
								printf(
									/* translators: 1: active runs, 2: waiting runs. */
									esc_html__( '進行中 %1$s · 等待 %2$s', 'now-mailer' ),
									esc_html( number_format_i18n( $active_runs ) ),
									esc_html( number_format_i18n( $waiting_runs ) )
								);
								?>
							</span>
						</a>
					</div>

					<section class="nowcrm-analytics__card">
						<div class="nowcrm-analytics__card-head">
							<h2>
								<?php echo esc_html( $metric_meta['heading'] ); ?>
								<span class="nowcrm-dash__period-pill">
									<?php
									printf(
										/* translators: %s: period total count. */
										esc_html__( '期間合計 %s', 'now-mailer' ),
										esc_html( number_format_i18n( $period_total ) )
									);
									?>
								</span>
							</h2>
							<a href="<?php echo esc_url( $metric_meta['report_url'] ); ?>"><?php echo esc_html( $metric_meta['report_label'] ); ?></a>
						</div>
						<div class="nowcrm-dash__chart-controls">
							<nav class="nowcrm-dash__tabs" aria-label="<?php esc_attr_e( '趨勢指標', 'now-mailer' ); ?>">
								<?php foreach ( self::metric_labels() as $key => $label ) : ?>
									<a class="nowcrm-dash__tab"
										href="<?php echo esc_url( self::dashboard_url( $days, $key ) ); ?>"
										<?php echo $key === $metric ? 'aria-current="true"' : ''; ?>>
										<?php echo esc_html( $label ); ?>
									</a>
								<?php endforeach; ?>
							</nav>
							<div class="nowcrm-analytics__filter-fields" role="group" aria-label="<?php esc_attr_e( '成長期間', 'now-mailer' ); ?>">
								<?php foreach ( self::GROWTH_DAYS as $option ) : ?>
									<a class="button"
										href="<?php echo esc_url( self::dashboard_url( $option, $metric ) ); ?>"
										<?php echo $option === $days ? 'aria-current="true"' : ''; ?>>
										<?php
										printf(
											/* translators: %d: number of days. */
											esc_html__( '近 %d 天', 'now-mailer' ),
											(int) $option
										);
										?>
									</a>
								<?php endforeach; ?>
							</div>
						</div>
						<p class="nowcrm-analytics__subtle">
							<?php
							printf(
								/* translators: 1: start date, 2: end date, 3: metric description. */
								esc_html__( '目前顯示 %1$s 至 %2$s（網站時區），%3$s；沒有活動的日期仍會保留。', 'now-mailer' ),
								esc_html( $range->from ),
								esc_html( $range->to ),
								esc_html( $metric_meta['description'] )
							);
							?>
						</p>
						<?php
						AnalyticsTrend::render(
							$metric_meta['chart_title'],
							array( $metric_meta['series_label'] => $trend_series )
						);
						?>
					</section>

					<section class="nowcrm-analytics__card">
						<div class="nowcrm-analytics__card-head">
							<h2><?php esc_html_e( '最近的電子報', 'now-mailer' ); ?></h2>
							<a href="<?php echo esc_url( Menu::page_url( Menu::CAMPAIGNS_SLUG ) ); ?>"><?php esc_html_e( '全部電子報', 'now-mailer' ); ?></a>
						</div>
						<?php if ( $campaigns ) : ?>
							<div class="nowcrm-contacts-surface">
								<table class="nowcrm-contacts-table widefat striped">
									<thead><tr>
										<th scope="col"><?php esc_html_e( '名稱', 'now-mailer' ); ?></th>
										<th scope="col"><?php esc_html_e( '狀態', 'now-mailer' ); ?></th>
										<th scope="col"><?php esc_html_e( '已交付（累計）', 'now-mailer' ); ?></th>
										<th scope="col"><?php esc_html_e( '開信（累計）', 'now-mailer' ); ?></th>
										<th scope="col"><?php esc_html_e( '點擊（累計）', 'now-mailer' ); ?></th>
										<th scope="col"><?php esc_html_e( '報表', 'now-mailer' ); ?></th>
									</tr></thead>
									<tbody>
									<?php foreach ( $campaigns as $campaign ) : ?>
										<?php
										$campaign_id = (int) $campaign->ID;
										$state       = Campaigns::state( $campaign_id );
										$counters    = $engagement[ $campaign_id ] ?? null;
										$schedule    = (string) get_post_meta( $campaign_id, Campaigns::META_SCHEDULE, true );
										$accepted    = null === $counters ? 0 : (int) $counters['accepted'];
										$opened      = null === $counters ? 0 : (int) $counters['opened'];
										$clicked     = null === $counters ? 0 : (int) $counters['clicked'];
										$badge_mod   = in_array( $state, array( Campaigns::STATUS_SENT, Campaigns::STATUS_SENDING ), true )
											? 'nowcrm-status-badge--subscribed'
											: '';
										?>
										<tr>
											<th scope="row"><a href="<?php echo esc_url( CampaignPage::url( $campaign_id ) ); ?>"><?php echo esc_html( get_the_title( $campaign ) ); ?></a></th>
											<td>
												<span class="nowcrm-status-badge <?php echo esc_attr( $badge_mod ); ?>">
													<span class="nowcrm-status-dot" aria-hidden="true"></span>
													<?php echo esc_html( Campaigns::status_label( $state ) ); ?>
												</span>
												<?php if ( Campaigns::STATUS_SCHEDULED === $state && '' !== $schedule ) : ?>
													<div class="description">
														<?php
														printf(
															/* translators: %s: scheduled send time. */
															esc_html__( '排程 %s', 'now-mailer' ),
															esc_html( get_date_from_gmt( $schedule, 'm-d H:i' ) )
														);
														?>
													</div>
												<?php endif; ?>
											</td>
											<td><?php echo esc_html( null === $counters ? '—' : number_format_i18n( $accepted ) ); ?></td>
											<td>
												<?php if ( null === $counters ) : ?>
													—
												<?php else : ?>
													<?php echo esc_html( number_format_i18n( $opened ) ); ?>
													<?php if ( $accepted > 0 ) : ?>
														<span class="nowcrm-dash__rate"><?php echo esc_html( '(' . self::format_percent( $opened / $accepted ) . ')' ); ?></span>
													<?php endif; ?>
												<?php endif; ?>
											</td>
											<td>
												<?php if ( null === $counters ) : ?>
													—
												<?php else : ?>
													<?php echo esc_html( number_format_i18n( $clicked ) ); ?>
													<?php if ( $accepted > 0 ) : ?>
														<span class="nowcrm-dash__rate"><?php echo esc_html( '(' . self::format_percent( $clicked / $accepted ) . ')' ); ?></span>
													<?php endif; ?>
												<?php endif; ?>
											</td>
											<td>
												<a href="<?php echo esc_url( Menu::page_url( ReportsPage::SLUG, array( 'tab' => 'email', 'campaign_id' => $campaign_id ) ) ); ?>"><?php esc_html_e( '期間報表', 'now-mailer' ); ?></a>
											</td>
										</tr>
									<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						<?php else : ?>
							<p class="nowcrm-analytics__subtle"><?php echo $can_create ? esc_html__( '還沒有電子報。建立草稿後，依序編輯內容與選擇收件人。', 'now-mailer' ) : esc_html__( '目前沒有可查看的電子報。', 'now-mailer' ); ?></p>
						<?php endif; ?>
						<details class="nowcrm-dash__footnote">
							<summary><?php esc_html_e( '統計口徑說明', 'now-mailer' ); ?></summary>
							<p class="nowcrm-analytics__subtle">
								<?php esc_html_e( '上表為各電子報的累計值（不限日期範圍，與期間報表分開計算）；「已交付」表示郵件系統接受，不等於送達；「開信」為弱訊號，可能含郵件用戶端預取。點選「期間報表」可查看指定期間的明細（預設近 30 天）。', 'now-mailer' ); ?>
							</p>
						</details>
					</section>

					<div class="nowcrm-analytics__grid nowcrm-analytics__grid--split">
						<section class="nowcrm-analytics__card">
							<div class="nowcrm-analytics__card-head">
								<h2><?php esc_html_e( '最近聯絡人', 'now-mailer' ); ?></h2>
								<a href="<?php echo esc_url( Menu::page_url( Menu::SLUG ) ); ?>"><?php esc_html_e( '全部聯絡人', 'now-mailer' ); ?></a>
							</div>
							<?php if ( $recent_contacts ) : ?>
								<ul class="nowcrm-analytics__list">
									<?php foreach ( $recent_contacts as $contact ) : ?>
										<?php
										$contact_id = (int) ( $contact['id'] ?? 0 );
										$email      = (string) ( $contact['email'] ?? '' );
										$name       = trim( (string) ( $contact['first_name'] ?? '' ) . ' ' . (string) ( $contact['last_name'] ?? '' ) );
										$primary    = '' !== $name ? $name : $email;
										$status     = (string) ( $contact['status'] ?? '' );
										?>
										<li>
											<div class="nowcrm-dash__contact-row">
												<div class="nowcrm-dash__contact-main">
													<span class="nowcrm-avatar" aria-hidden="true"><?php echo esc_html( Menu::initials( $name, $email ) ); ?></span>
													<span class="nowcrm-contact-cell__text">
														<a class="nowcrm-contact-name" href="<?php echo esc_url( Menu::page_url( Menu::CONTACT_SLUG, array( 'id' => $contact_id ) ) ); ?>"><?php echo esc_html( $primary ); ?></a>
														<small>
															<?php echo esc_html( '' !== $name ? $email : __( '沒有姓名', 'now-mailer' ) ); ?>
															·
															<?php echo esc_html( Menu::format_datetime( (string) ( $contact['created_at'] ?? '' ) ) ); ?>
														</small>
													</span>
												</div>
												<span class="nowcrm-status-badge nowcrm-status-badge--<?php echo esc_attr( $status ); ?>">
													<span class="nowcrm-status-dot" aria-hidden="true"></span>
													<?php echo esc_html( Status::label( $status ) ); ?>
												</span>
											</div>
										</li>
									<?php endforeach; ?>
								</ul>
							<?php else : ?>
								<p class="nowcrm-analytics__subtle"><?php esc_html_e( '還沒有聯絡人。', 'now-mailer' ); ?></p>
								<p><a href="<?php echo esc_url( Menu::page_url( Menu::SLUG ) ); ?>"><?php esc_html_e( '新增聯絡人', 'now-mailer' ); ?></a></p>
							<?php endif; ?>
						</section>

						<section class="nowcrm-analytics__card">
							<div class="nowcrm-analytics__card-head">
								<h2><?php esc_html_e( '啟用中的自動化', 'now-mailer' ); ?></h2>
								<a href="<?php echo esc_url( Menu::page_url( Menu::AUTOMATIONS_SLUG ) ); ?>"><?php esc_html_e( '所有自動化', 'now-mailer' ); ?></a>
							</div>
							<?php if ( $automations ) : ?>
								<ul class="nowcrm-analytics__list">
									<?php foreach ( $automations as $automation ) : ?>
										<?php
										$automation_id = (int) $automation['id'];
										$run_counts    = $run_map[ $automation_id ] ?? array();
										?>
										<li>
											<span>
												<a href="<?php echo esc_url( Menu::page_url( Menu::AUTOMATION_SLUG, array( 'id' => $automation_id ) ) ); ?>"><?php echo esc_html( (string) $automation['name'] ); ?></a>
												<small>
													<?php echo esc_html( AutomationListPage::trigger_label( (string) $automation['trigger_key'] ) ); ?>
													·
													<?php
													printf(
														/* translators: 1: active runs, 2: waiting runs. */
														esc_html__( '進行中 %1$d／等待 %2$d', 'now-mailer' ),
														(int) ( $run_counts['active'] ?? 0 ),
														(int) ( $run_counts['waiting'] ?? 0 )
													);
													?>
												</small>
											</span>
											<a href="<?php echo esc_url( Menu::page_url( Menu::AUTOMATION_RUNS_SLUG, array( 'id' => $automation_id ) ) ); ?>"><?php esc_html_e( '執行紀錄', 'now-mailer' ); ?></a>
										</li>
									<?php endforeach; ?>
								</ul>
							<?php else : ?>
								<p class="nowcrm-analytics__subtle"><?php esc_html_e( '沒有啟用中的自動化；草稿與暫停中的流程不會執行。', 'now-mailer' ); ?></p>
								<p><a href="<?php echo esc_url( Menu::page_url( Menu::AUTOMATIONS_SLUG, array( 'new' => '1' ) ) ); ?>"><?php esc_html_e( '建立自動化', 'now-mailer' ); ?></a></p>
							<?php endif; ?>
						</section>
					</div>
				</div>

				<aside class="nowcrm-dash__side" aria-label="<?php esc_attr_e( '成效與系統快照', 'now-mailer' ); ?>">
					<section class="nowcrm-analytics__card">
						<div class="nowcrm-analytics__card-head">
							<h2>
								<?php
								printf(
									/* translators: %d: number of days. */
									esc_html__( '郵件成效（近 %d 天）', 'now-mailer' ),
									(int) $days
								);
								?>
							</h2>
							<a href="<?php echo esc_url( Menu::page_url( ReportsPage::SLUG, array( 'tab' => 'email', 'from' => $range->from, 'to' => $range->to ) ) ); ?>"><?php esc_html_e( '詳細報表', 'now-mailer' ); ?></a>
						</div>
						<?php
						$perf_accepted = (int) ( $email_totals['accepted'] ?? 0 );
						$perf_rows     = array(
							array(
								'label' => __( '已交付', 'now-mailer' ),
								'count' => $perf_accepted,
								'rate'  => $perf_accepted > 0 ? 1.0 : 0.0,
								'mod'   => '',
							),
							array(
								'label' => __( '開信', 'now-mailer' ),
								'count' => (int) ( $email_totals['opens'] ?? 0 ),
								'rate'  => (float) ( $email_totals['open_rate'] ?? 0.0 ),
								'mod'   => 'nowcrm-dash__progress--secondary',
							),
							array(
								'label' => __( '點擊', 'now-mailer' ),
								'count' => (int) ( $email_totals['clicks'] ?? 0 ),
								'rate'  => (float) ( $email_totals['click_rate'] ?? 0.0 ),
								'mod'   => 'nowcrm-dash__progress--muted',
							),
							array(
								'label' => __( '退訂', 'now-mailer' ),
								'count' => (int) ( $email_totals['unsubscribes'] ?? 0 ),
								'rate'  => (float) ( $email_totals['unsubscribe_rate'] ?? 0.0 ),
								'mod'   => 'nowcrm-dash__progress--muted',
							),
						);
						?>
						<ul class="nowcrm-dash__perf-list">
							<?php foreach ( $perf_rows as $perf ) : ?>
								<?php
								$pct = $perf_accepted > 0 ? min( 100.0, max( 0.0, $perf['rate'] * 100.0 ) ) : 0.0;
								?>
								<li>
									<div class="nowcrm-dash__perf-head">
										<span><?php echo esc_html( $perf['label'] ); ?></span>
										<span class="nowcrm-dash__perf-val">
											<strong><?php echo esc_html( number_format_i18n( $perf['count'] ) ); ?></strong>
											<?php if ( $perf_accepted > 0 ) : ?>
												<?php echo esc_html( '(' . self::format_percent( $perf['rate'] ) . ')' ); ?>
											<?php endif; ?>
										</span>
									</div>
									<progress class="nowcrm-dash__progress <?php echo esc_attr( $perf['mod'] ); ?>" value="<?php echo esc_attr( (string) round( $pct, 1 ) ); ?>" max="100"></progress>
								</li>
							<?php endforeach; ?>
						</ul>
					</section>

					<section class="nowcrm-analytics__card">
						<div class="nowcrm-analytics__card-head">
							<h2><?php esc_html_e( '訂單與購物車', 'now-mailer' ); ?></h2>
							<a href="<?php echo esc_url( Menu::page_url( ReportsPage::SLUG, array( 'tab' => 'commerce' ) ) ); ?>"><?php esc_html_e( '訂單報表', 'now-mailer' ); ?></a>
						</div>
						<div class="nowcrm-dash__sales-grid">
							<div class="nowcrm-dash__sales-box">
								<span><?php esc_html_e( '今日訂單', 'now-mailer' ); ?></span>
								<strong><?php echo esc_html( self::format_order_revenue( $today_orders ) ); ?></strong>
								<small>
									<?php
									printf(
										/* translators: %s: order count. */
										esc_html__( '%s 筆訂單', 'now-mailer' ),
										esc_html( number_format_i18n( (int) ( $today_orders['orders'] ?? 0 ) ) )
									);
									?>
								</small>
							</div>
							<div class="nowcrm-dash__sales-box">
								<span><?php esc_html_e( '本月訂單', 'now-mailer' ); ?></span>
								<strong><?php echo esc_html( self::format_order_revenue( $month_orders ) ); ?></strong>
								<small>
									<?php
									printf(
										/* translators: %s: order count. */
										esc_html__( '%s 筆訂單', 'now-mailer' ),
										esc_html( number_format_i18n( (int) ( $month_orders['orders'] ?? 0 ) ) )
									);
									?>
								</small>
							</div>
						</div>
						<div class="nowcrm-dash__section-title"><?php esc_html_e( '購物車目前狀態', 'now-mailer' ); ?></div>
						<div class="nowcrm-dash__kv-grid">
							<?php foreach ( CartPage::status_labels() as $state => $label ) : ?>
								<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( Menu::CART_SLUG, array( 'status' => $state ) ) ); ?>">
									<span><?php echo esc_html( $label ); ?></span>
									<strong><?php echo esc_html( number_format_i18n( (int) ( $carts[ $state ] ?? 0 ) ) ); ?></strong>
								</a>
							<?php endforeach; ?>
						</div>
					</section>

					<section class="nowcrm-analytics__card">
						<div class="nowcrm-analytics__card-head">
							<h2><?php esc_html_e( '聯絡人與寄送佇列', 'now-mailer' ); ?></h2>
							<a href="<?php echo esc_url( Menu::page_url( Menu::EMAIL_SLUG ) ); ?>"><?php esc_html_e( '寄送紀錄', 'now-mailer' ); ?></a>
						</div>
						<div class="nowcrm-dash__section-title"><?php esc_html_e( '聯絡人狀態', 'now-mailer' ); ?></div>
						<div class="nowcrm-dash__kv-grid">
							<?php foreach ( Status::all() as $state ) : ?>
								<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( Menu::SLUG, array( 'status' => $state ) ) ); ?>">
									<span><?php echo esc_html( Status::label( $state ) ); ?></span>
									<strong><?php echo esc_html( number_format_i18n( (int) ( $counts[ $state ] ?? 0 ) ) ); ?></strong>
								</a>
							<?php endforeach; ?>
						</div>
						<div class="nowcrm-dash__section-title"><?php esc_html_e( '寄送佇列', 'now-mailer' ); ?></div>
						<div class="nowcrm-dash__kv-grid">
							<?php foreach ( self::queue_labels() as $state => $label ) : ?>
								<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( Menu::EMAIL_SLUG, array( 'status' => $state ) ) ); ?>">
									<span><?php echo esc_html( $label ); ?></span>
									<strong><?php echo esc_html( number_format_i18n( (int) ( $queue[ $state ] ?? 0 ) ) ); ?></strong>
								</a>
							<?php endforeach; ?>
						</div>
						<p class="nowcrm-analytics__subtle">
							<?php esc_html_e( '佇列由 Action Scheduler／WP-Cron 自動推進；此頁不會啟動或重試任何寄送。', 'now-mailer' ); ?>
						</p>
					</section>

					<section class="nowcrm-analytics__card">
						<div class="nowcrm-analytics__card-head">
							<h2><?php esc_html_e( '快速連結', 'now-mailer' ); ?></h2>
						</div>
						<div class="nowcrm-dash__kv-grid">
							<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( Menu::SLUG ) ); ?>"><span><?php esc_html_e( '聯絡人', 'now-mailer' ); ?></span></a>
							<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( Menu::LISTS_SLUG ) ); ?>"><span><?php esc_html_e( '名單', 'now-mailer' ); ?></span></a>
							<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( Menu::TAGS_SLUG ) ); ?>"><span><?php esc_html_e( '標籤', 'now-mailer' ); ?></span></a>
							<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( Menu::CAMPAIGNS_SLUG ) ); ?>"><span><?php esc_html_e( '電子報', 'now-mailer' ); ?></span></a>
							<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( Menu::AUTOMATIONS_SLUG ) ); ?>"><span><?php esc_html_e( '自動化', 'now-mailer' ); ?></span></a>
							<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( Menu::SEQUENCES_SLUG ) ); ?>"><span><?php esc_html_e( '序列', 'now-mailer' ); ?></span></a>
							<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( Menu::CART_SLUG ) ); ?>"><span><?php esc_html_e( '購物車', 'now-mailer' ); ?></span></a>
							<a class="nowcrm-dash__kv-item" href="<?php echo esc_url( Menu::page_url( ReportsPage::SLUG ) ); ?>"><span><?php esc_html_e( '報表', 'now-mailer' ); ?></span></a>
						</div>
					</section>
				</aside>
			</div>
		</div>
		<?php
	}

	/**
	 * Selected growth span from the request, restricted to the offered values.
	 */
	private static function growth_days(): int {
		$days = (int) Menu::query( 'days', (string) self::GROWTH_DEFAULT );

		return in_array( $days, self::GROWTH_DAYS, true ) ? $days : self::GROWTH_DEFAULT;
	}

	/**
	 * Selected trend metric from the request, restricted to the offered values.
	 */
	private static function selected_metric(): string {
		$metric = sanitize_key( Menu::query( 'metric', self::METRIC_DEFAULT ) );

		return in_array( $metric, self::METRICS, true ) ? $metric : self::METRIC_DEFAULT;
	}

	/**
	 * Dashboard URL preserving period and metric without polluting default URLs.
	 */
	private static function dashboard_url( int $days, string $metric ): string {
		$args = array( 'days' => $days );

		if ( self::METRIC_DEFAULT !== $metric ) {
			$args['metric'] = $metric;
		}

		return Menu::page_url( Menu::DASHBOARD_SLUG, $args );
	}

	/**
	 * Labels for the switchable trend chart tabs.
	 *
	 * @return array<string, string>
	 */
	private static function metric_labels(): array {
		return array(
			'contacts' => __( '聯絡人成長', 'now-mailer' ),
			'sent'     => __( '郵件交付', 'now-mailer' ),
			'opens'    => __( '郵件開信', 'now-mailer' ),
			'clicks'   => __( '郵件點擊', 'now-mailer' ),
		);
	}

	/**
	 * Metadata and report target for the selected trend metric.
	 *
	 * @return array{heading: string, chart_title: string, series_label: string, description: string, report_url: string, report_label: string}
	 */
	private static function metric_meta( string $metric, DateRange $range ): array {
		if ( 'contacts' === $metric ) {
			return array(
				'heading'      => __( '新增聯絡人', 'now-mailer' ),
				'chart_title'  => __( '每日新增聯絡人', 'now-mailer' ),
				'series_label' => __( '新增聯絡人', 'now-mailer' ),
				'description'  => __( '依聯絡人建立時間計算', 'now-mailer' ),
				'report_url'   => Menu::page_url(
					ReportsPage::SLUG,
					array(
						'tab'  => 'contacts',
						'from' => $range->from,
						'to'   => $range->to,
					)
				),
				'report_label' => sprintf(
					/* translators: 1: start date, 2: end date. */
					__( '在聯絡人報表查看 %1$s 至 %2$s', 'now-mailer' ),
					$range->from,
					$range->to
				),
			);
		}

		$email_report = Menu::page_url(
			ReportsPage::SLUG,
			array(
				'tab'  => 'email',
				'from' => $range->from,
				'to'   => $range->to,
			)
		);

		$report_label = sprintf(
			/* translators: 1: start date, 2: end date. */
			__( '在電子報報表查看 %1$s 至 %2$s', 'now-mailer' ),
			$range->from,
			$range->to
		);

		return match ( $metric ) {
			'opens'  => array(
				'heading'      => __( '郵件開信趨勢', 'now-mailer' ),
				'chart_title'  => __( '每日郵件開信', 'now-mailer' ),
				'series_label' => __( '開信數', 'now-mailer' ),
				'description'  => __( '折線為每日不重複開信；期間合計依整個區間去重（與報表一致，含可能預取）', 'now-mailer' ),
				'report_url'   => $email_report,
				'report_label' => $report_label,
			),
			'clicks' => array(
				'heading'      => __( '郵件點擊趨勢', 'now-mailer' ),
				'chart_title'  => __( '每日郵件點擊', 'now-mailer' ),
				'series_label' => __( '點擊數', 'now-mailer' ),
				'description'  => __( '折線為每日不重複點擊；期間合計依整個區間去重（與報表一致）', 'now-mailer' ),
				'report_url'   => $email_report,
				'report_label' => $report_label,
			),
			default  => array(
				'heading'      => __( '郵件交付趨勢', 'now-mailer' ),
				'chart_title'  => __( '每日郵件交付', 'now-mailer' ),
				'series_label' => __( '已交付郵件', 'now-mailer' ),
				'description'  => __( '依電子報郵件系統接受時間計算', 'now-mailer' ),
				'report_url'   => $email_report,
				'report_label' => $report_label,
			),
		};
	}

	/**
	 * Inclusive local-day range ending today in the site timezone.
	 */
	private static function growth_range( int $days ): DateRange {
		$zone = wp_timezone();
		$now  = new \DateTimeImmutable( 'now', $zone );
		$from = $now->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );

		return DateRange::parse( $from, $now->format( 'Y-m-d' ), $zone, $now );
	}

	/**
	 * Inclusive local-day range for today.
	 */
	private static function today_range(): DateRange {
		$zone  = wp_timezone();
		$now   = new \DateTimeImmutable( 'now', $zone );
		$today = $now->format( 'Y-m-d' );

		return DateRange::parse( $today, $today, $zone, $now );
	}

	/**
	 * Inclusive local-day range from the first day of this month to today.
	 */
	private static function month_range(): DateRange {
		$zone = wp_timezone();
		$now  = new \DateTimeImmutable( 'now', $zone );

		return DateRange::parse( $now->format( 'Y-m-01' ), $now->format( 'Y-m-d' ), $zone, $now );
	}

	/**
	 * Total count of non-recurring campaigns.
	 */
	private static function campaign_total_count(): int {
		$query = new \WP_Query(
			array(
				'post_type'           => Campaigns::POST_TYPE,
				'post_status'         => 'any',
				'posts_per_page'      => 1,
				'fields'              => 'ids',
				'no_found_rows'       => false,
				'ignore_sticky_posts' => true,
				'meta_query'          => Recurring::exclude_meta_query(),
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Format an order summary's revenue across currencies.
	 *
	 * @param array{by_currency?: array<string, array{revenue: float}>} $summary Order summary.
	 */
	private static function format_order_revenue( array $summary ): string {
		$by_currency = (array) ( $summary['by_currency'] ?? array() );

		if ( array() === $by_currency ) {
			return '—';
		}

		$parts = array();

		foreach ( $by_currency as $currency => $info ) {
			$parts[] = Menu::format_amount( (float) ( $info['revenue'] ?? 0.0 ), '—' === $currency ? '' : (string) $currency );
		}

		return implode( ' / ', $parts );
	}

	/**
	 * Format a 0..1 ratio as a one-decimal percentage.
	 */
	private static function format_percent( float $rate ): string {
		return number_format_i18n( $rate * 100.0, 1 ) . '%';
	}

	/**
	 * Outcome labels for the send queue counters.
	 *
	 * @return array<string, string>
	 */
	private static function queue_labels(): array {
		return array(
			'queued'     => __( '待寄', 'now-mailer' ),
			'sending'    => __( '寄送中', 'now-mailer' ),
			'accepted'   => __( '已交付', 'now-mailer' ),
			'failed'     => __( '失敗', 'now-mailer' ),
			'suppressed' => __( '已抑制', 'now-mailer' ),
			'unknown'    => __( '狀態不明', 'now-mailer' ),
			'cancelled'  => __( '已取消', 'now-mailer' ),
		);
	}
}
