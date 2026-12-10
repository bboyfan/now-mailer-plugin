<?php
/**
 * Multisite isolation: nothing may leak outside the allowed site IDs.
 *
 * @package NowCRM
 */

use NowCRM\Email\Attribution;
use NowCRM\Email\Tracking;
use NowCRM\Support\Multisite;
use NowCRM\Support\Schema;

/**
 * @covers \NowCRM\Support\Multisite
 */
final class MultisiteTest extends NowCrmTestCase {

	public function test_single_site_installs_are_supported(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single-site assertion; the multisite run covers the other branch.' );
		}

		$this->assertTrue( Multisite::is_supported() );
	}

	public function test_other_sites_are_not_supported(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires the multisite test run (tests/bin/run-tests.sh --multisite).' );
		}

		$this->assertTrue( Multisite::is_supported(), 'Site 1 must stay supported in the network.' );

		$blog_id = self::factory()->blog->create();

		switch_to_blog( $blog_id );

		try {
			$this->assertFalse( Multisite::is_supported() );
			$this->assertFalse( Schema::maybe_upgrade(), 'No migration may run on a foreign site.' );

			global $wpdb;

			$table = $wpdb->prefix . 'nowcrm_contacts';
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

			$this->assertNotSame( $table, $found, 'A foreign site must not receive CRM tables.' );
		} finally {
			restore_current_blog();
		}
	}

	public function test_tracking_and_attribution_tokens_are_site_scoped(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires the multisite test run (tests/bin/run-tests.sh --multisite).' );
		}

		$tracking = new Tracking();
		$payload  = $tracking->verify(
			$tracking->sign(
				array(
					'j' => 1,
					'c' => 2,
					't' => 3,
					'u' => home_url( '/offer' ),
				)
			)
		);

		$this->assertIsArray( $payload );
		$this->assertTrue( $tracking->site_matches( $payload ) );
		$this->assertSame( get_current_blog_id(), (int) $payload['b'] );

		$source = array(
			'job_id'      => 1,
			'source_type' => 'campaign',
			'source_id'   => 2,
			'step'        => '',
			'run_id'      => 0,
			'window_days' => 14,
		);
		$cookie_name = Attribution::cookie_name();
		$token       = ( new Attribution() )->issue_token( $source, time() );
		$order       = $this->make_order(
			array(
				'billing_email' => 'site-scope@example.test',
				'total'         => 100,
			)
		);

		$blog_id = self::factory()->blog->create();

		switch_to_blog( $blog_id );

		try {
			$this->assertNotSame( $cookie_name, Attribution::cookie_name() );
			$this->assertFalse( $tracking->site_matches( $payload ) );
			$this->assertFalse( ( new Attribution() )->remember_click( $payload, home_url( '/offer' ) ) );

			$_COOKIE[ Attribution::cookie_name() ] = $token;

			$this->assertFalse( ( new Attribution() )->lock_order( $order ) );
			$this->assertSame( array(), ( new Attribution() )->order_meta( $order ) );
		} finally {
			unset( $_COOKIE[ Attribution::cookie_name() ] );
			restore_current_blog();
		}
	}

	public function test_allowed_site_ids_are_filterable(): void {
		add_filter(
			'nowcrm_allowed_site_ids',
			static function ( array $ids ): array {
				$ids[] = 99;

				return $ids;
			}
		);

		$this->assertContains( 99, Multisite::allowed_site_ids() );
		$this->assertContains( 1, Multisite::allowed_site_ids() );
	}
}
