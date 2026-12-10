<?php
/**
 * Phase 4 attribution in the campaign, sequence, automation and commerce
 * reports, including the CSV encoding and the StepStats UUID join.
 *
 * @package NowCRM
 */

use NowCRM\Campaign\Campaigns;
use NowCRM\Reports\DateRange;
use NowCRM\Reports\ReportCsv;
use NowCRM\Reports\ReportService;
use NowCRM\Sequences\SequenceRepository;
use NowCRM\Sequences\StepStats;
use NowCRM\Support\Schema;

/**
 * @covers \NowCRM\Reports\ReportService
 * @covers \NowCRM\Reports\ReportCsv
 * @covers \NowCRM\Sequences\StepStats
 */
final class AttributionReportsTest extends NowCrmTestCase {

	/**
	 * Next order id so fixtures never collide inside one test.
	 */
	private int $next_order = 900000;

	/**
	 * Range pinned to UTC so fixed fixtures stay stable.
	 */
	private function range(): DateRange {
		return DateRange::parse( '2026-01-01', '2026-01-31', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Attribution columns arrive with Phase 4 attribution. Skip cleanly when
	 * the database has not run that migration yet instead of failing every
	 * assertion against a missing column.
	 */
	private function require_attribution(): void {
		global $wpdb;

		$column = $wpdb->get_var(
			$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', Schema::table( 'order_links' ), 'attribution_source' )
		);

		if ( null === $column ) {
			$this->markTestSkipped( 'order_links attribution columns are not installed.' );
		}
	}

	/**
	 * Insert one counted order with an optional attribution source.
	 *
	 * @param array<string, mixed> $args source/source_id/step/currency/net/date/contact_id.
	 */
	private function order( array $args ): int {
		global $wpdb;

		$created  = (string) ( $args['date'] ?? '2026-01-10 10:00:00' );
		$order_id = $this->next_order++;

		$inserted = $wpdb->insert(
			Schema::table( 'order_links' ),
			array(
				'order_id'              => $order_id,
				'contact_id'            => (int) ( $args['contact_id'] ?? 0 ),
				'billing_email'         => 'attr@example.test',
				'status'                => 'processing',
				'total'                 => (float) $args['net'],
				'net_total'             => (float) $args['net'],
				'currency'              => (string) $args['currency'],
				'is_counted'            => 1,
				'date_created'          => $created,
				'synced_at'             => $created,
				'attribution_source'    => (string) ( $args['source'] ?? '' ),
				'attribution_source_id' => (int) ( $args['source_id'] ?? 0 ) > 0 ? (int) $args['source_id'] : null,
				'attribution_step'      => (string) ( $args['step'] ?? '' ),
			)
		);

		$this->assertNotFalse( $inserted );

		return $order_id;
	}

	/**
	 * Insert one accepted campaign job so the campaign row exists.
	 */
	private function campaign_job( int $campaign_id, string $at = '2026-01-05 10:00:00' ): void {
		global $wpdb;

		$inserted = $wpdb->insert(
			Schema::table( 'email_jobs' ),
			array(
				'job_key'      => 'campaign:' . $campaign_id . ':attr-' . wp_generate_password( 8, false ),
				'kind'         => 'campaign',
				'campaign_id'  => $campaign_id,
				'recipient'    => 'attr@example.test',
				'subject'      => 'Fixture',
				'status'       => 'accepted',
				'available_at' => $at,
				'accepted_at'  => $at,
				'created_at'   => $at,
				'updated_at'   => $at,
			)
		);

		$this->assertNotFalse( $inserted );
	}

	/**
	 * Insert one accepted sequence job carrying a step UUID.
	 */
	private function sequence_job( int $sequence_id, array $payload ): void {
		global $wpdb;

		$at = '2026-01-05 10:00:00';

		$inserted = $wpdb->insert(
			Schema::table( 'email_jobs' ),
			array(
				'job_key'      => 'sequence:' . $sequence_id . ':tracker:' . wp_rand( 1000, 99999 ) . ':step:0',
				'kind'         => 'sequence',
				'recipient'    => 'seq-' . wp_generate_password( 6, false ) . '@example.test',
				'subject'      => 'Fixture',
				'payload'      => wp_json_encode( $payload ),
				'status'       => 'accepted',
				'available_at' => $at,
				'accepted_at'  => $at,
				'created_at'   => $at,
				'updated_at'   => $at,
			)
		);

		$this->assertNotFalse( $inserted );
	}

	public function test_campaign_attribution_groups_by_campaign_and_keeps_currencies_separate(): void {
		$this->require_attribution();

		$range    = $this->range();
		$campaign = $this->make_campaign( array( 'title' => 'Attributed', 'status' => Campaigns::STATUS_SENT ) );
		$other    = $this->make_campaign( array( 'title' => 'Plain', 'status' => Campaigns::STATUS_SENT ) );

		$this->campaign_job( $campaign );
		$this->campaign_job( $other );

		$contact = $this->make_contact();

		$this->order( array( 'source' => 'campaign', 'source_id' => $campaign, 'currency' => 'TWD', 'net' => 100, 'contact_id' => $contact ) );
		$this->order( array( 'source' => 'campaign', 'source_id' => $campaign, 'currency' => 'twd', 'net' => 50, 'contact_id' => $contact ) );
		$this->order( array( 'source' => 'campaign', 'source_id' => $campaign, 'currency' => 'EUR', 'net' => 25, 'contact_id' => $contact ) );
		// Another source and a row outside the range never join this campaign.
		$this->order( array( 'source' => 'sequence', 'source_id' => $campaign, 'currency' => 'TWD', 'net' => 999, 'contact_id' => $contact ) );
		$this->order( array( 'source' => 'campaign', 'source_id' => $other, 'currency' => 'TWD', 'net' => 40, 'contact_id' => $contact, 'date' => '2026-02-01 00:00:00' ) );
		// Not counted, so it is invisible to every report.
		$uncounted = $this->order( array( 'source' => 'campaign', 'source_id' => $other, 'currency' => 'TWD', 'net' => 500, 'contact_id' => $contact ) );
		global $wpdb;
		$wpdb->update( Schema::table( 'order_links' ), array( 'is_counted' => 0 ), array( 'order_id' => $uncounted ), array( '%d' ), array( '%d' ) );

		$service = new ReportService();
		$map     = $service->campaign_attribution( $range );

		$this->assertSame( 3, $map[ $campaign ]['orders'] );
		$this->assertSame( array( 'EUR' => 25.0, 'TWD' => 150.0 ), $map[ $campaign ]['by_currency'] );
		$this->assertArrayNotHasKey( $other, $map );

		$rows = array_column( $service->campaign_rows( $range ), null, 'campaign_id' );

		$this->assertSame( 3, $rows[ $campaign ]['attributed_orders'] );
		$this->assertSame( array( 'EUR' => 25.0, 'TWD' => 150.0 ), $rows[ $campaign ]['attributed_revenue'] );
		$this->assertSame( 0, $rows[ $other ]['attributed_orders'] );
		$this->assertSame( array(), $rows[ $other ]['attributed_revenue'] );

		$totals = $service->totals( array_values( $rows ) );

		$this->assertSame( 3, $totals['attributed_orders'] );
		$this->assertSame( array( 'EUR' => 25.0, 'TWD' => 150.0 ), $totals['attributed_revenue'] );
	}

	public function test_sequence_and_automation_attribution_group_by_step_and_ignore_other_sources(): void {
		$this->require_attribution();

		$range   = $this->range();
		$service = new ReportService();

		$this->order( array( 'source' => 'sequence', 'source_id' => 70, 'step' => 'uuid-a', 'currency' => 'TWD', 'net' => 10 ) );
		$this->order( array( 'source' => 'sequence', 'source_id' => 70, 'step' => 'uuid-a', 'currency' => 'TWD', 'net' => 5 ) );
		$this->order( array( 'source' => 'sequence', 'source_id' => 70, 'step' => 'uuid-b', 'currency' => 'EUR', 'net' => 20 ) );
		$this->order( array( 'source' => 'sequence', 'source_id' => 70, 'step' => '', 'currency' => 'TWD', 'net' => 7 ) );
		// Other sequence, campaign with the same numeric id, and an excluded date.
		$this->order( array( 'source' => 'sequence', 'source_id' => 71, 'step' => 'uuid-a', 'currency' => 'EUR', 'net' => 30 ) );
		$this->order( array( 'source' => 'campaign', 'source_id' => 70, 'step' => 'uuid-a', 'currency' => 'TWD', 'net' => 999 ) );
		$this->order( array( 'source' => 'sequence', 'source_id' => 70, 'step' => 'uuid-a', 'currency' => 'TWD', 'net' => 500, 'date' => '2026-02-02 00:00:00' ) );

		$sequence = $service->sequence_attribution( $range, 70 );

		$this->assertSame( 4, $sequence['orders'] );
		$this->assertSame( 22.0, $sequence['by_currency']['TWD'] );
		$this->assertSame( 20.0, $sequence['by_currency']['EUR'] );
		$this->assertSame( 2, $sequence['by_step']['uuid-a']['orders'] );
		$this->assertSame( 15.0, $sequence['by_step']['uuid-a']['by_currency']['TWD'] );
		$this->assertSame( array( 'EUR' => 20.0 ), $sequence['by_step']['uuid-b']['by_currency'] );
		$this->assertSame( array( 'TWD' => 7.0 ), $sequence['by_step']['']['by_currency'] );

		$all_sequences = $service->sequence_attribution( $range );

		$this->assertSame( 5, $all_sequences['orders'] );
		$this->assertSame( array( '', 'uuid-a', 'uuid-b' ), array_keys( $all_sequences['by_step'] ) );

		$this->order( array( 'source' => 'automation', 'source_id' => 90, 'step' => '3', 'currency' => 'TWD', 'net' => 40 ) );
		$this->order( array( 'source' => 'automation', 'source_id' => 91, 'step' => '3', 'currency' => 'EUR', 'net' => 60 ) );

		$automation = $service->automation_attribution( $range, 90 );

		$this->assertSame( 1, $automation['orders'] );
		$this->assertSame( array( 'TWD' => 40.0 ), $automation['by_currency'] );
		$this->assertSame( array( 'TWD' => 40.0 ), $automation['by_step']['3']['by_currency'] );

		$all_automation = $service->automation_attribution( $range );

		$this->assertSame( 2, $all_automation['orders'] );
		$this->assertSame( array( 'TWD' => 40.0, 'EUR' => 60.0 ), $all_automation['by_currency'] );
	}

	public function test_commerce_attribution_categories_are_mutually_exclusive_and_reconcile(): void {
		$this->require_attribution();

		$range   = $this->range();
		$contact = $this->make_contact();

		// Email-attributed orders.
		$this->order( array( 'source' => 'campaign', 'source_id' => 12, 'currency' => 'TWD', 'net' => 100, 'contact_id' => $contact ) );
		$this->order( array( 'source' => 'sequence', 'source_id' => 8, 'step' => 'uuid-a', 'currency' => 'TWD', 'net' => 50, 'contact_id' => $contact ) );
		// Unattributed order.
		$this->order( array( 'currency' => 'TWD', 'net' => 25, 'contact_id' => $contact ) );
		// Cart-recovered order that also carries campaign attribution.
		$recovered_order = $this->order( array( 'source' => 'campaign', 'source_id' => 12, 'currency' => 'EUR', 'net' => 30, 'contact_id' => $contact ) );

		global $wpdb;
		$cart = $this->make_cart();
		$wpdb->update(
			Schema::table( 'carts' ),
			array( 'status' => 'recovered', 'recovered_order_id' => $recovered_order ),
			array( 'id' => (int) $cart['id'] ),
			array( '%s', '%d' ),
			array( '%d' )
		);

		$service  = new ReportService();
		$commerce = $service->commerce_attribution( $range );
		$total    = $service->order_summary( $range );

		$this->assertSame( 1, $commerce['cart_recovered']['orders'] );
		$this->assertSame( array( 'EUR' => 30.0 ), $commerce['cart_recovered']['by_currency'] );
		$this->assertSame( 2, $commerce['email']['orders'] );
		$this->assertSame( array( 'TWD' => 150.0 ), $commerce['email']['by_currency'] );
		$this->assertSame( 1, $commerce['unattributed']['orders'] );
		$this->assertSame( array( 'TWD' => 25.0 ), $commerce['unattributed']['by_currency'] );

		// The total is the same counted revenue the commerce task already shows.
		$this->assertSame( $total['orders'], $commerce['total']['orders'] );
		$this->assertSame( 4, $commerce['total']['orders'] );
		$this->assertSame( $total['by_currency'], $commerce['total']['by_currency'] );

		// Categories never double count and reconcile per currency.
		foreach ( array( 'TWD', 'EUR' ) as $currency ) {
			$sum = 0.0;

			foreach ( array( 'cart_recovered', 'email', 'unattributed' ) as $category ) {
				$sum += (float) ( $commerce[ $category ]['by_currency'][ $currency ] ?? 0 );
			}

			$this->assertSame( (float) $commerce['total']['by_currency'][ $currency ]['revenue'], $sum );
		}
	}

	public function test_cart_recovered_order_with_campaign_attribution_counts_only_as_cart_recovered(): void {
		$this->require_attribution();

		$range = $this->range();
		$order = $this->order( array( 'source' => 'campaign', 'source_id' => 55, 'currency' => 'TWD', 'net' => 200 ) );

		global $wpdb;
		$cart = $this->make_cart();
		$wpdb->update(
			Schema::table( 'carts' ),
			array( 'status' => 'recovered', 'recovered_order_id' => $order ),
			array( 'id' => (int) $cart['id'] ),
			array( '%s', '%d' ),
			array( '%d' )
		);

		$commerce = ( new ReportService() )->commerce_attribution( $range );

		$this->assertSame( 1, $commerce['cart_recovered']['orders'] );
		$this->assertSame( 0, $commerce['email']['orders'] );
		$this->assertSame( 0, $commerce['unattributed']['orders'] );
		$this->assertSame( array( 'TWD' => 200.0 ), $commerce['cart_recovered']['by_currency'] );
		$this->assertSame( array(), $commerce['email']['by_currency'] );
	}

	public function test_campaign_sent_before_range_with_an_in_range_order_is_listed(): void {
		$this->require_attribution();

		$range    = $this->range();
		$campaign = $this->make_campaign( array( 'title' => 'Pre-range send', 'status' => Campaigns::STATUS_SENT ) );

		// The send and click happened before the report range; only the order is
		// inside it. The campaign must still be included through attribution.
		$this->campaign_job( $campaign, '2025-12-20 10:00:00' );

		global $wpdb;
		$wpdb->insert(
			Schema::table( 'email_events' ),
			array(
				'event_key'  => 'pre-range-click-' . $campaign,
				'type'       => 'click',
				'campaign_id'=> $campaign,
				'job_id'     => 999999,
				'contact_id' => 0,
				'url'        => 'https://example.test/offer',
				'occurred_at'=> '2025-12-20 10:05:00',
			)
		);

		$contact = $this->make_contact();
		$this->order(
			array(
				'source'     => 'campaign',
				'source_id'  => $campaign,
				'currency'   => 'TWD',
				'net'        => 80,
				'contact_id' => $contact,
				'date'       => '2026-01-10 12:00:00',
			)
		);

		$service = new ReportService();
		$rows    = array_column( $service->campaign_rows( $range, array( 'status' => Campaigns::STATUS_SENT ) ), null, 'campaign_id' );

		$this->assertArrayHasKey( $campaign, $rows );
		$this->assertSame( 0, $rows[ $campaign ]['accepted'], 'Pre-range sends keep their own date semantics.' );
		$this->assertSame( 0, $rows[ $campaign ]['clicks'], 'Pre-range events keep their own date semantics.' );
		$this->assertSame( 1, $rows[ $campaign ]['attributed_orders'] );
		$this->assertSame( array( 'TWD' => 80.0 ), $rows[ $campaign ]['attributed_revenue'] );

		$filtered = $service->campaign_rows(
			$range,
			array(
				'campaign_id' => $campaign,
				'status'      => Campaigns::STATUS_SENT,
			)
		);

		$this->assertCount( 1, $filtered );
		$this->assertSame( $campaign, $filtered[0]['campaign_id'] );

		$table = $service->campaign_table(
			$range,
			array(
				'campaign_id' => $campaign,
				'status'      => Campaigns::STATUS_SENT,
			)
		);

		$this->assertSame( 1, $table['total'] );
		$this->assertSame( 1, $table['totals']['attributed_orders'] );
		$this->assertSame( array( 'TWD' => 80.0 ), $table['totals']['attributed_revenue'] );

		$csv = ReportCsv::row( $table['rows'][0] );
		$this->assertSame( '1', $csv[ count( $csv ) - 2 ] );
		$this->assertSame( 'TWD:80.00', $csv[ count( $csv ) - 1 ] );
	}

	public function test_all_email_sources_exclude_recovered_cart_revenue(): void {
		$this->require_attribution();

		$range = $this->range();

		$this->order( array( 'source' => 'campaign', 'source_id' => 70, 'currency' => 'TWD', 'net' => 10 ) );
		$this->order( array( 'source' => 'sequence', 'source_id' => 71, 'step' => 'uuid-a', 'currency' => 'TWD', 'net' => 20 ) );
		$this->order( array( 'source' => 'automation', 'source_id' => 72, 'step' => '3', 'currency' => 'TWD', 'net' => 30 ) );
		$recovered = $this->order( array( 'source' => 'automation', 'source_id' => 72, 'step' => '3', 'currency' => 'TWD', 'net' => 300 ) );

		global $wpdb;
		$cart = $this->make_cart();
		$wpdb->update(
			Schema::table( 'carts' ),
			array( 'status' => 'recovered', 'recovered_order_id' => $recovered ),
			array( 'id' => (int) $cart['id'] ),
			array( '%s', '%d' ),
			array( '%d' )
		);

		$service  = new ReportService();
		$campaign = $service->campaign_attribution( $range );
		$sequence = $service->sequence_attribution( $range );
		$automation = $service->automation_attribution( $range );
		$commerce = $service->commerce_attribution( $range );

		$this->assertSame( 1, $campaign[70]['orders'] );
		$this->assertSame( 1, $sequence['orders'] );
		$this->assertSame( 1, $automation['orders'] );
		$this->assertSame( array( 'TWD' => 60.0 ), $commerce['email']['by_currency'] );
		$this->assertSame( array( 'TWD' => 300.0 ), $commerce['cart_recovered']['by_currency'] );

		$detail = (float) $campaign[70]['by_currency']['TWD']
			+ (float) $sequence['by_currency']['TWD']
			+ (float) $automation['by_currency']['TWD'];

		$this->assertSame( (float) $commerce['email']['by_currency']['TWD'], $detail );
	}

	public function test_automation_summary_includes_attributed_sources_outside_the_run_limit(): void {
		$this->require_attribution();

		global $wpdb;

		for ( $i = 1; $i <= 51; $i++ ) {
			$id = 70000 + $i;

			$wpdb->insert(
				Schema::table( 'automations' ),
				array(
					'id'          => $id,
					'name'        => 'Limited automation ' . $i,
					'status'      => 'active',
					'trigger_key' => 'contact_created',
					'created_at'  => '2026-01-01 00:00:00',
					'updated_at'  => '2026-01-01 00:00:00',
				)
			);
			$wpdb->insert(
				Schema::table( 'automation_runs' ),
				array(
					'automation_id' => $id,
					'contact_id'    => 1000 + $i,
					'status'        => 'completed',
					'entry_key'     => '',
					'started_at'    => '2026-01-10 10:00:00',
					'updated_at'    => '2026-01-10 10:00:00',
				)
			);
		}

		$wpdb->insert(
			Schema::table( 'automations' ),
			array(
				'id'          => 70999,
				'name'        => 'Attributed without a run',
				'status'      => 'active',
				'trigger_key' => 'contact_created',
				'created_at'  => '2026-01-01 00:00:00',
				'updated_at'  => '2026-01-01 00:00:00',
			)
		);

		$this->order( array( 'source' => 'automation', 'source_id' => 70051, 'step' => '3', 'currency' => 'TWD', 'net' => 120 ) );
		$this->order( array( 'source' => 'automation', 'source_id' => 70999, 'step' => '3', 'currency' => 'EUR', 'net' => 70 ) );

		$summary = ( new ReportService() )->automation_summary( $this->range() );
		$rows    = array_column( $summary['rows'], null, 'automation_id' );

		$this->assertSame( 51, $summary['total'] );
		$this->assertSame( 52, $summary['automations'], 'The attributed-only automation joins the headline distinct count.' );
		$this->assertSame( 2, $summary['attributed_orders'] );
		$this->assertSame( array( 'TWD' => 120.0, 'EUR' => 70.0 ), $summary['attributed_revenue'] );

		$this->assertArrayHasKey( 70051, $rows, 'The 51st run source must survive the top-50 limit.' );
		$this->assertSame( 1, $rows[70051]['total'] );
		$this->assertSame( 1, $rows[70051]['attributed_orders'] );

		$this->assertArrayHasKey( 70999, $rows );
		$this->assertSame( 0, $rows[70999]['total'] );
		$this->assertSame( 0, $rows[70999]['active'] );
		$this->assertSame( 0, $rows[70999]['waiting'] );
		$this->assertSame( 0, $rows[70999]['completed'] );
		$this->assertSame( 0, $rows[70999]['cancelled'] );
		$this->assertSame( 0, $rows[70999]['failed'] );
		$this->assertSame( '', $rows[70999]['first_start'] );
		$this->assertSame( '', $rows[70999]['last_start'] );
		$this->assertSame( 1, $rows[70999]['attributed_orders'] );
		$this->assertSame( array( 'EUR' => 70.0 ), $rows[70999]['attributed_revenue'] );
	}

	public function test_csv_includes_attribution_columns(): void {
		$this->require_attribution();

		$header = ReportCsv::header();

		$this->assertSame( '歸因訂單', $header[ count( $header ) - 2 ] );
		$this->assertSame( '歸因營收', $header[ count( $header ) - 1 ] );

		$row = ReportCsv::row(
			array(
				'campaign_id'        => 5,
				'name'               => 'Campaign',
				'status'             => Campaigns::STATUS_SENT,
				'accepted'           => 10,
				'attributed_orders'  => 2,
				'attributed_revenue' => array( 'TWD' => 150.0, 'EUR' => 25.0 ),
			)
		);

		$this->assertCount( count( $header ), $row );
		$this->assertSame( '2', $row[ count( $row ) - 2 ] );
		$this->assertSame( 'EUR:25.00;TWD:150.00', $row[ count( $row ) - 1 ] );

		$empty = ReportCsv::row( array( 'campaign_id' => 6, 'name' => 'None', 'status' => '' ) );

		$this->assertSame( '0', $empty[ count( $empty ) - 2 ] );
		$this->assertSame( '', $empty[ count( $empty ) - 1 ] );
	}

	public function test_step_stats_matches_attribution_by_uuid_not_step_index(): void {
		$this->require_attribution();

		$sequence = ( new SequenceRepository() )->create(
			array(
				'name'     => 'Attribution fixture ' . wp_generate_password( 6, false ),
				'status'   => SequenceRepository::STATUS_DRAFT,
				'audience' => array( 'type' => 'all' ),
				'steps'    => array(
					array( 'name' => 'First', 'subject' => 'First', 'mode' => 'html', 'content' => '<p>First</p>', 'delay_seconds' => 0 ),
					array( 'name' => 'Second', 'subject' => 'Second', 'mode' => 'html', 'content' => '<p>Second</p>', 'delay_seconds' => 60 ),
				),
			)
		);

		$this->assertNotWPError( $sequence );

		$saved = ( new SequenceRepository() )->get( (int) $sequence );

		$this->assertNotNull( $saved );

		$uuid0 = (string) $saved['steps'][0]['uuid'];
		$uuid1 = (string) $saved['steps'][1]['uuid'];

		$this->assertNotSame( '', $uuid0 );
		$this->assertNotSame( '', $uuid1 );

		// Both steps have a job, so both buckets exist before attribution.
		$this->sequence_job( (int) $sequence, array( 'step_index' => 0, 'step_uuid' => $uuid0 ) );
		$this->sequence_job( (int) $sequence, array( 'step_index' => 1, 'step_uuid' => $uuid1 ) );

		// Revenue was locked for the second step; an index-based join would
		// wrongly assign it to the first row.
		$this->order( array( 'source' => 'sequence', 'source_id' => (int) $sequence, 'step' => $uuid1, 'currency' => 'TWD', 'net' => 120 ) );

		$stats = ( new StepStats() )->for_sequence( (int) $sequence );

		$this->assertSame( 0, $stats['steps'][ $uuid0 ]['attributed_orders'] );
		$this->assertSame( array(), $stats['steps'][ $uuid0 ]['attributed_revenue'] );
		$this->assertSame( 1, $stats['steps'][ $uuid1 ]['attributed_orders'] );
		$this->assertSame( array( 'TWD' => 120.0 ), $stats['steps'][ $uuid1 ]['attributed_revenue'] );
		$this->assertSame( 1, $stats['totals']['attributed_orders'] );
		$this->assertSame( array( 'TWD' => 120.0 ), $stats['totals']['attributed_revenue'] );
	}
}
