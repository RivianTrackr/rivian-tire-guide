<?php
/**
 * Tests for RTG_Link_Checker's choice of what to check.
 *
 * A discontinued tire can't be bought, so its old link going dead is
 * expected and must not land in the broken links email.
 */
class Test_RTG_Link_Checker extends WP_UnitTestCase {

    public function setUp(): void {
        parent::setUp();
        RTG_Activator::activate();
        RTG_Database::flush_cache();
    }

    private function tire( $id, $over = array() ) {
        return array_merge( array(
            'tire_id' => $id, 'size' => '275/65R20', 'diameter' => '20"', 'brand' => 'Brand', 'model' => 'Model ' . $id,
            'category' => 'All-Season', 'price' => 300, 'mileage_warranty' => 60000, 'weight_lb' => 40, 'three_pms' => 'No',
            'tread' => '10/32', 'load_index' => '116', 'max_load_lb' => 2756, 'load_range' => 'SL', 'speed_rating' => 'T',
            'psi' => '51', 'utqg' => '620 A B', 'tags' => '', 'link' => 'https://example.com/' . $id, 'image' => '',
            'bundle_link' => '', 'sort_order' => 0,
        ), $over );
    }

    public function test_a_discontinued_tire_is_not_link_checked() {
        RTG_Database::insert_tire( $this->tire( 'lc-live' ) );
        RTG_Database::insert_tire( $this->tire( 'lc-gone', array( 'discontinued' => 1 ) ) );
        RTG_Database::insert_tire( $this->tire( 'lc-nolink', array( 'link' => '' ) ) );
        RTG_Database::flush_cache();

        $ids = wp_list_pluck( RTG_Link_Checker::get_linkable_tires(), 'tire_id' );

        $this->assertContains( 'lc-live', $ids );
        $this->assertNotContains( 'lc-gone', $ids );
        $this->assertNotContains( 'lc-nolink', $ids );
    }

    public function test_a_replaced_link_drops_its_old_verdict() {
        RTG_Database::insert_tire( $this->tire( 'lc-same' ) );
        RTG_Database::insert_tire( $this->tire( 'lc-changed' ) );
        RTG_Database::flush_cache();
        update_option( RTG_Link_Checker::RESULTS_OPTION, array( 'broken' => array(
            array( 'tire_id' => 'lc-same', 'url' => 'https://example.com/lc-same', 'reason' => 'HTTP 404' ),
            array( 'tire_id' => 'lc-changed', 'url' => 'https://example.com/old', 'reason' => 'HTTP 404' ),
            array( 'tire_id' => 'lc-deleted', 'url' => 'https://example.com/x', 'reason' => 'HTTP 404' ),
        ) ) );

        $this->assertSame( array( 'lc-same' => 'HTTP 404' ), RTG_Link_Checker::get_broken_tire_ids() );
    }

    public function test_only_a_dead_page_counts_as_broken() {
        $code = 200;
        add_filter( 'pre_http_request', function () use ( &$code ) {
            return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array() );
        } );
        foreach ( array( 200 => 'ok', 429 => 'ok', 503 => 'ok', 404 => 'http_error', 500 => 'http_error' ) as $code => $expected ) {
            $this->assertSame( $expected, RTG_Link_Checker::check_single_link( 'https://example.com/tire' )['status'], "HTTP $code" );
        }
        $code = 500;
        $this->assertSame( 'ok', RTG_Link_Checker::check_single_link( 'https://link.amazon/B000' )['status'] );
    }
}
