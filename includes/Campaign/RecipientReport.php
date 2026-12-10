<?php
/**
 * Delivered campaign recipient queries.
 *
 * Reads the original campaign jobs and the existing open/click events. It never
 * recalculates the audience and never writes a second recipient list.
 *
 * @package NowCRM
 */

namespace NowCRM\Campaign;

use NowCRM\Email\EmailJobRepository;
use NowCRM\Support\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class RecipientReport {

	public const FILTER_ALL       = 'all';
	public const FILTER_SENT      = 'sent';
	public const FILTER_OPENED    = 'opened';
	public const FILTER_UNOPENED  = 'unopened';
	public const FILTER_CLICKED   = 'clicked';
	public const FILTER_UNCLICKED = 'unclicked';
	public const FILTER_LINK      = 'link';
	public const FILTER_FAILED    = 'failed';
	public const FILTER_UNKNOWN   = 'unknown';
	public const FILTER_RETRYABLE = 'retryable';

	public const PER_PAGE = 20;
	public const MAX_PER_PAGE = 100;
	public const BATCH = 200;

	/**
	 * Per-campaign tracking state cache for one report instance.
	 *
	 * @var array<int, array{open: bool, click: bool, has_open: bool, has_click: bool}>
	 */
	private array $tracking_states = array();

	/**
	 * Filter labels for the report controls.
	 *
	 * Array states distinguish "tracking was enabled" from "historical events
	 * exist". A disabled global setting must not hide old events, but it also
	 * must not turn every non-event into "unopened" or "unclicked".
	 *
	 * @param bool|array{open?: bool, click?: bool, has_open?: bool, has_click?: bool} $tracking Tracking state or legacy boolean.
	 * @return array<string, string>
	 */
	public static function filters( $tracking ): array {
		$open     = is_array( $tracking ) ? ! empty( $tracking['open'] ) : (bool) $tracking;
		$click    = is_array( $tracking ) ? ! empty( $tracking['click'] ) : (bool) $tracking;
		$has_open = is_array( $tracking ) ? ! empty( $tracking['has_open'] ) : false;
		$has_click = is_array( $tracking ) ? ! empty( $tracking['has_click'] ) : false;

		$filters = array(
			self::FILTER_ALL     => __( '全部收件人', 'now-mailer' ),
			self::FILTER_SENT    => __( '已交付郵件系統', 'now-mailer' ),
			self::FILTER_FAILED  => __( '失敗', 'now-mailer' ),
			self::FILTER_UNKNOWN => __( '結果不明', 'now-mailer' ),
		);

		if ( $open || $has_open ) {
			$filters[ self::FILTER_OPENED ] = __( '已開信', 'now-mailer' );
		}

		if ( $open ) {
			$filters[ self::FILTER_UNOPENED ] = __( '未開信', 'now-mailer' );
		}

		if ( $click || $has_click ) {
			$filters[ self::FILTER_CLICKED ] = __( '已點擊', 'now-mailer' );
			$filters[ self::FILTER_LINK ]    = __( '點擊指定連結', 'now-mailer' );
		}

		if ( $click ) {
			$filters[ self::FILTER_UNCLICKED ] = __( '未點擊', 'now-mailer' );
		}

		return $filters;
	}

	/**
	 * Whether one filter can be used with this campaign's tracking state.
	 */
	public function allows_filter( string $filter, array $state ): bool {
		$filter = sanitize_key( $filter );

		if ( '' === $filter ) {
			$filter = self::FILTER_ALL;
		}

		return isset( self::filters( $state )[ $filter ] );
	}

	/**
	 * Tracking intent and historical event availability for one campaign.
	 *
	 * Classification uses the flags actually injected on accepted jobs, not
	 * the current global setting and not the mutable campaign snapshot. A
	 * campaign sent while tracking was off therefore stays unclassifiable
	 * after a later opt-in. If any accepted job lacks a marker, or the
	 * campaign mixed tracked and untracked sends, unopened/unclicked remain
	 * unavailable. Events that already exist remain visible.
	 *
	 * @return array{open: bool, click: bool, has_open: bool, has_click: bool}
	 */
	public function tracking_state( int $campaign_id ): array {
		if ( isset( $this->tracking_states[ $campaign_id ] ) ) {
			return $this->tracking_states[ $campaign_id ];
		}

		$applied = $this->sent_tracking( $campaign_id );
		$total   = (int) $applied['total'];

		$this->tracking_states[ $campaign_id ] = array(
			'open'      => $total > 0 && (int) $applied['open'] === $total,
			'click'     => $total > 0 && (int) $applied['click'] === $total,
			'has_open'  => $this->has_event( $campaign_id, 'open' ),
			'has_click' => $this->has_event( $campaign_id, 'click' ),
		);

		return $this->tracking_states[ $campaign_id ];
	}

	/**
	 * Applied tracking flags across accepted campaign jobs.
	 *
	 * Older jobs have no marker. They are counted in total but never in the
	 * open/click totals, which keeps their classification unknown instead of
	 * inferring from today's setting.
	 *
	 * @return array{total: int, open: int, click: int}
	 */
	private function sent_tracking( int $campaign_id ): array {
		global $wpdb;

		$jobs = Schema::table( 'email_jobs' );
		$row  = (array) $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total,
					COALESCE(SUM(CASE WHEN JSON_VALID(payload)
						AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.tracking.sent.open')) = '1'
						THEN 1 ELSE 0 END), 0) AS open_count,
					COALESCE(SUM(CASE WHEN JSON_VALID(payload)
						AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.tracking.sent.click')) = '1'
						THEN 1 ELSE 0 END), 0) AS click_count
				FROM %i
				WHERE campaign_id = %d AND kind = 'campaign' AND status = %s",
				$jobs,
				$campaign_id,
				EmailJobRepository::STATUS_ACCEPTED
			),
			ARRAY_A
		);

		return array(
			'total' => (int) ( $row['total'] ?? 0 ),
			'open'  => (int) ( $row['open_count'] ?? 0 ),
			'click' => (int) ( $row['click_count'] ?? 0 ),
		);
	}

	/**
	 * Whether one event type already exists for a campaign.
	 */
	private function has_event( int $campaign_id, string $type ): bool {
		global $wpdb;

		$events = Schema::table( 'email_events' );
		$found  = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE campaign_id = %d AND type = %s LIMIT 1',
				$events,
				$campaign_id,
				$type
			)
		);

		return null !== $found;
	}

	/**
	 * One page of recipients.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param array<string, mixed> $args        filter, link, page, per_page.
	 * @return array<string, mixed>|WP_Error
	 */
	public function query( int $campaign_id, array $args = array() ) {
		$state  = $this->tracking_state( $campaign_id );
		$filter = $this->filter( $args['filter'] ?? '', $state );

		if ( is_wp_error( $filter ) ) {
			return $filter;
		}

		$link = $this->link( $args['link'] ?? '' );

		if ( is_wp_error( $link ) ) {
			return $link;
		}

		$search   = $this->search( $args['search'] ?? '' );
		$page     = max( 1, absint( $args['page'] ?? 1 ) );
		$per_page = max( 1, min( self::MAX_PER_PAGE, absint( $args['per_page'] ?? self::PER_PAGE ) ) );
		$where    = $this->where( $campaign_id, $filter, $link, $search );

		if ( is_wp_error( $where ) ) {
			return $where;
		}

		global $wpdb;

		$jobs     = Schema::table( 'email_jobs' );
		$contacts = Schema::table( 'contacts' );
		$events   = Schema::table( 'email_events' );
		$retry    = ( new EmailJobRepository() )->campaign_retry_sql( 'j' );
		$params   = $where['params'];

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i j WHERE {$where['sql']}",
				array_merge( array( $jobs ), $params )
			)
		);

		$offset = ( $page - 1 ) * $per_page;
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT j.id, j.contact_id, j.recipient, j.recipient_name, j.status, j.delivery_status, j.attempts, j.last_error, j.available_at,
					c.email AS contact_email, c.first_name, c.last_name,
					EXISTS (SELECT 1 FROM {$events} eo WHERE eo.job_id = j.id AND eo.type = 'open') AS opened,
					EXISTS (SELECT 1 FROM {$events} ec WHERE ec.job_id = j.id AND ec.type = 'click') AS clicked,
					(SELECT COUNT(*) FROM {$events} ec2 WHERE ec2.job_id = j.id AND ec2.type = 'click') AS click_count,
					({$retry}) AS retryable
				FROM %i j LEFT JOIN %i c ON c.id = j.contact_id
				WHERE {$where['sql']}
				ORDER BY j.id DESC LIMIT %d OFFSET %d",
				array_merge( array( $jobs, $contacts ), $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);

		$items = array();

		foreach ( (array) $rows as $row ) {
			$items[] = array(
				'id'             => (int) $row['id'],
				'contact_id'     => (int) $row['contact_id'],
				'email'          => (string) ( $row['contact_email'] ?: $row['recipient'] ),
				'name'           => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
				'recipient'      => (string) $row['recipient'],
				'recipient_name' => (string) $row['recipient_name'],
				'status'         => (string) $row['status'],
				'delivery_status' => (string) $row['delivery_status'],
				'attempts'       => (int) $row['attempts'],
				'last_error'     => (string) $row['last_error'],
				'opened'         => (bool) $row['opened'],
				'clicked'        => (bool) $row['clicked'],
				'click_count'    => (int) $row['click_count'],
				'retryable'      => (bool) $row['retryable'],
			);
		}

		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) ceil( $total / $per_page ),
			'filter'   => $filter,
			'link'     => $link,
			'search'   => $search,
			'tracking' => $state,
			'counts'   => $this->counts( $campaign_id, $state, $search ),
		);
	}

	/**
	 * Counts for every filter, plus retryable failures.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param array<string, mixed>|null $state Tracking state; computed when omitted.
	 * @param string               $search Search text.
	 * @return array<string, int>
	 */
	public function counts( int $campaign_id, ?array $state = null, string $search = '' ): array {
		global $wpdb;

		$state    = $state ?? $this->tracking_state( $campaign_id );
		$search   = $this->search( $search );
		$jobs     = Schema::table( 'email_jobs' );
		$events   = Schema::table( 'email_events' );
		$retry    = ( new EmailJobRepository() )->campaign_retry_sql( 'j' );
		$params   = array( $campaign_id );
		$where    = "j.campaign_id = %d AND j.kind = 'campaign'" . $this->search_sql( $search, $params );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the retry predicate is built from trusted table names and fixed literals.
		$row      = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) total,
					COALESCE(SUM(j.status = 'accepted'), 0) sent,
					COALESCE(SUM(j.status = 'failed'), 0) failed,
					COALESCE(SUM(j.status = 'unknown'), 0) unknown,
					COALESCE(SUM({$retry}), 0) retryable,
					COALESCE(SUM(EXISTS (SELECT 1 FROM {$events} eo WHERE eo.job_id = j.id AND eo.type = 'open')), 0) opened,
					COALESCE(SUM(EXISTS (SELECT 1 FROM {$events} ec WHERE ec.job_id = j.id AND ec.type = 'click')), 0) clicked,
					COALESCE(SUM(j.status = 'accepted' AND NOT EXISTS (SELECT 1 FROM {$events} eu WHERE eu.job_id = j.id AND eu.type = 'open')), 0) unopened,
					COALESCE(SUM(j.status = 'accepted' AND NOT EXISTS (SELECT 1 FROM {$events} uc WHERE uc.job_id = j.id AND uc.type = 'click')), 0) unclicked
				FROM %i j WHERE {$where}",
				array_merge( array( $jobs ), $params )
			),
			ARRAY_A
		);
		// phpcs:enable

		$counts = array(
			self::FILTER_ALL       => (int) ( $row['total'] ?? 0 ),
			self::FILTER_SENT      => (int) ( $row['sent'] ?? 0 ),
			self::FILTER_FAILED    => (int) ( $row['failed'] ?? 0 ),
			self::FILTER_UNKNOWN   => (int) ( $row['unknown'] ?? 0 ),
			self::FILTER_OPENED    => (int) ( $row['opened'] ?? 0 ),
			self::FILTER_UNOPENED  => ! empty( $state['open'] ) ? (int) ( $row['unopened'] ?? 0 ) : 0,
			self::FILTER_CLICKED   => (int) ( $row['clicked'] ?? 0 ),
			self::FILTER_UNCLICKED => ! empty( $state['click'] ) ? (int) ( $row['unclicked'] ?? 0 ) : 0,
			self::FILTER_RETRYABLE => (int) ( $row['retryable'] ?? 0 ),
		);

		return $counts;
	}

	/**
	 * One contact-id batch for a bulk tag action.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $filter      Filter key.
	 * @param string $link        Click URL when filter is link.
	 * @param int    $after_job   Last job ID already processed.
	 * @param int    $limit       Batch size.
	 * @param string $search      Search text.
	 * @param int    $upper       Fixed maximum job ID; 0 means unbounded.
	 * @return array{contact_ids: int[], next_after: int, done: bool}|WP_Error
	 */
	public function contact_batch( int $campaign_id, string $filter, string $link, int $after_job, int $limit = self::BATCH, string $search = '', int $upper = 0 ) {
		$state  = $this->tracking_state( $campaign_id );
		$filter = $this->filter( $filter, $state );
		$link   = $this->link( $link );
		$search = $this->search( $search );

		if ( is_wp_error( $filter ) || is_wp_error( $link ) ) {
			return is_wp_error( $filter ) ? $filter : $link;
		}

		$where = $this->where( $campaign_id, $filter, $link, $search );

		if ( is_wp_error( $where ) ) {
			return $where;
		}

		global $wpdb;

		$jobs   = Schema::table( 'email_jobs' );
		$limit  = max( 1, min( self::BATCH, $limit ) );
		$params = array_merge( $where['params'], array( max( 0, $after_job ) ) );
		$sql    = "SELECT j.id, j.contact_id FROM %i j WHERE {$where['sql']} AND j.id > %d";

		if ( $upper > 0 ) {
			$sql     .= ' AND j.id <= %d';
			$params[] = $upper;
		}

		$sql     .= ' ORDER BY j.id ASC LIMIT %d';
		$params[] = $limit;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is assembled only from fixed clauses and %d placeholders above.
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				$sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders were appended above and prepare() receives the complete fragment.
				array_merge( array( $jobs ), $params )
			),
			ARRAY_A
		);

		$contacts = array();
		$last     = $after_job;

		foreach ( (array) $rows as $row ) {
			$last = max( $last, (int) $row['id'] );

			if ( (int) $row['contact_id'] > 0 ) {
				$contacts[ (int) $row['contact_id'] ] = (int) $row['contact_id'];
			}
		}

		return array(
			'contact_ids' => array_values( $contacts ),
			'next_after'  => $last,
			'done'        => count( (array) $rows ) < $limit,
		);
	}

	/**
	 * Contact IDs for an explicit job selection, scoped to the campaign.
	 *
	 * @param int[] $job_ids    Job IDs.
	 * @param int   $campaign_id Campaign.
	 * @return int[]
	 */
	public function contacts_for_jobs( array $job_ids, int $campaign_id ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $job_ids ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$jobs         = Schema::table( 'email_jobs' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$params       = array_merge( array( $jobs, $campaign_id ), $ids );

		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT contact_id FROM %i WHERE campaign_id = %d AND kind = 'campaign' AND id IN ({$placeholders}) AND contact_id > 0",
				$params
			)
		);

		return array_map( 'intval', (array) $rows );
	}

	/**
	 * Highest original campaign job ID at the start of a batch operation.
	 */
	public function max_job_id( int $campaign_id ): int {
		global $wpdb;

		$jobs = Schema::table( 'email_jobs' );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(id) FROM %i WHERE campaign_id = %d AND kind = 'campaign'",
				$jobs,
				$campaign_id
			)
		);
	}

	/**
	 * One batch of failed campaign jobs that are safe to retry.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $after_id    Last job ID.
	 * @param int    $limit       Batch size.
	 * @param string $search      Search text.
	 * @param int    $upper       Fixed maximum job ID; 0 means unbounded.
	 * @param string $filter      Current report filter.
	 * @param string $link        Current link filter.
	 * @return array{job_ids: int[], next_after: int, done: bool}|WP_Error
	 */
	public function retry_batch( int $campaign_id, int $after_id = 0, int $limit = self::BATCH, string $search = '', int $upper = 0, string $filter = '', string $link = '' ) {
		global $wpdb;

		$state  = $this->tracking_state( $campaign_id );
		$filter = $this->filter( $filter, $state );
		$link   = $this->link( $link );
		$search = $this->search( $search );

		if ( is_wp_error( $filter ) || is_wp_error( $link ) ) {
			return is_wp_error( $filter ) ? $filter : $link;
		}

		$where = $this->where( $campaign_id, $filter, $link, $search );

		if ( is_wp_error( $where ) ) {
			return $where;
		}

		$jobs    = Schema::table( 'email_jobs' );
		$limit   = max( 1, min( self::BATCH, $limit ) );
		$retry   = ( new EmailJobRepository() )->campaign_retry_sql( 'j' );
		$params  = array_merge( $where['params'], array( max( 0, $after_id ) ) );
		$sql     = "SELECT j.id FROM %i j WHERE {$where['sql']} AND {$retry} AND j.id > %d";

		if ( $upper > 0 ) {
			$sql     .= ' AND j.id <= %d';
			$params[] = $upper;
		}

		$sql     .= ' ORDER BY j.id ASC LIMIT %d';
		$params[] = $limit;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the retry predicate is built from trusted table names and fixed literals.
		$rows    = $wpdb->get_col(
			$wpdb->prepare(
				$sql,
				array_merge( array( $jobs ), $params )
			)
		);
		// phpcs:enable
		$ids    = array_map( 'intval', (array) $rows );
		$last   = $ids ? (int) end( $ids ) : $after_id;

		return array(
			'job_ids'    => $ids,
			'next_after' => $last,
			'done'       => count( $ids ) < $limit,
		);
	}

	/**
	 * Retry the supplied campaign jobs, returning per-job outcomes.
	 *
	 * @param int[] $job_ids    Jobs selected by the operator.
	 * @param int   $campaign_id Campaign.
	 * @return array{retried: int, skipped: int, reasons: array<string, int>}
	 */
	public function retry_jobs( array $job_ids, int $campaign_id ): array {
		$jobs    = new EmailJobRepository();
		$retried = 0;
		$skipped = 0;
		$reasons = array();

		foreach ( array_values( array_unique( array_map( 'absint', $job_ids ) ) ) as $job_id ) {
			if ( $job_id <= 0 ) {
				continue;
			}

			if ( $jobs->retry_campaign( $job_id, $campaign_id ) ) {
				++$retried;
				continue;
			}

			++$skipped;
			$reasons['not_retryable'] = ( $reasons['not_retryable'] ?? 0 ) + 1;
		}

		return array(
			'retried' => $retried,
			'skipped' => $skipped,
			'reasons' => $reasons,
		);
	}

	/**
	 * Validated filter key.
	 *
	 * @param mixed                $filter Raw filter.
	 * @param array<string, mixed> $state  Tracking state.
	 * @return string|WP_Error
	 */
	private function filter( $filter, array $state ) {
		$filter = sanitize_key( (string) $filter );

		if ( '' === $filter ) {
			$filter = self::FILTER_ALL;
		}

		if ( ! $this->allows_filter( $filter, $state ) ) {
			return new WP_Error( 'nowcrm_campaign_recipient_filter', __( '這封電子報沒有可用的開信或點擊追蹤資料，無法使用這個篩選。', 'now-mailer' ) );
		}

		return $filter;
	}

	/**
	 * Validated click URL.
	 *
	 * @param mixed $link Raw URL.
	 * @return string|WP_Error
	 */
	private function link( $link ) {
		$link = esc_url_raw( trim( (string) $link ), array( 'http', 'https' ) );

		if ( '' !== $link && strlen( $link ) > 1000 ) {
			return new WP_Error( 'nowcrm_campaign_recipient_link', __( '連結網址過長。', 'now-mailer' ) );
		}

		return $link;
	}

	/**
	 * Search text for the original job's historical recipient or current contact.
	 *
	 * The frozen recipient stays visible in the result; this search never
	 * rewrites it to the contact's current email.
	 */
	private function search( $search ): string {
		return mb_substr( sanitize_text_field( trim( (string) $search ) ), 0, 100 );
	}

	/**
	 * Search predicate for the original campaign job and its contact.
	 *
	 * @param string             $search Search text.
	 * @param array<int, mixed>  $params Parameters appended in place.
	 */
	private function search_sql( string $search, array &$params ): string {
		if ( '' === $search ) {
			return '';
		}

		global $wpdb;

		$contacts = Schema::table( 'contacts' );
		$like     = '%' . $wpdb->esc_like( $search ) . '%';

		$params[] = $like;
		$params[] = $like;
		$params[] = $like;
		$params[] = $like;
		$params[] = $like;

		return " AND (
			j.recipient LIKE %s
			OR j.recipient_name LIKE %s
			OR EXISTS (
				SELECT 1 FROM {$contacts} sc
				WHERE sc.id = j.contact_id
					AND (sc.email LIKE %s OR sc.first_name LIKE %s OR sc.last_name LIKE %s)
			)
		)";
	}

	/**
	 * WHERE fragment and parameters for one filter.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $filter      Filter key.
	 * @param string $link        Click URL.
	 * @param string $search      Search text.
	 * @return array{sql: string, params: array<int, mixed>}|WP_Error
	 */
	private function where( int $campaign_id, string $filter, string $link, string $search = '' ) {
		$events = Schema::table( 'email_events' );
		$retry  = ( new EmailJobRepository() )->campaign_retry_sql( 'j' );
		$where  = "j.campaign_id = %d AND j.kind = 'campaign'";
		$params = array( $campaign_id );

		switch ( $filter ) {
			case self::FILTER_ALL:
				break;
			case self::FILTER_SENT:
				$where .= ' AND j.status = %s';
				$params[] = 'accepted';
				break;
			case self::FILTER_FAILED:
				$where .= ' AND j.status = %s';
				$params[] = 'failed';
				break;
			case self::FILTER_UNKNOWN:
				$where .= ' AND j.status = %s';
				$params[] = 'unknown';
				break;
			case self::FILTER_RETRYABLE:
				$where .= ' AND ' . $retry;
				break;
			case self::FILTER_OPENED:
				$where .= " AND j.status = 'accepted' AND EXISTS (SELECT 1 FROM {$events} e WHERE e.job_id = j.id AND e.type = 'open')";
				break;
			case self::FILTER_UNOPENED:
				$where .= " AND j.status = 'accepted' AND NOT EXISTS (SELECT 1 FROM {$events} e WHERE e.job_id = j.id AND e.type = 'open')";
				break;
			case self::FILTER_CLICKED:
				$where .= " AND j.status = 'accepted' AND EXISTS (SELECT 1 FROM {$events} e WHERE e.job_id = j.id AND e.type = 'click')";
				break;
			case self::FILTER_UNCLICKED:
				$where .= " AND j.status = 'accepted' AND NOT EXISTS (SELECT 1 FROM {$events} e WHERE e.job_id = j.id AND e.type = 'click')";
				break;
			case self::FILTER_LINK:
				if ( '' === $link ) {
					return new WP_Error( 'nowcrm_campaign_recipient_link', __( '請選擇要篩選的連結。', 'now-mailer' ) );
				}

				$where .= " AND j.status = 'accepted' AND EXISTS (SELECT 1 FROM {$events} e WHERE e.job_id = j.id AND e.type = 'click' AND e.url = %s)";
				$params[] = $link;
				break;
		}

		$where .= $this->search_sql( $search, $params );

		return array(
			'sql'    => $where,
			'params' => $params,
		);
	}

}
