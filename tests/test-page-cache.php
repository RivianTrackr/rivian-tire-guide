<?php
/**
 * Tests for RTG_Page_Cache: which pages a tire or wheel write refreshes.
 */
class Test_RTG_Page_Cache extends WP_UnitTestCase {

    public function set_up() {
        parent::set_up();
        RTG_Activator::activate();
        RTG_Database::insert_tire( array( 'tire_id' => 'pc1', 'brand' => 'Acme', 'model' => 'Trail', 'size' => '275/65R20' ) );
        RTG_Database::insert_tire( array( 'tire_id' => 'pc2', 'brand' => 'Acme', 'model' => 'Road', 'size' => '275/50R22' ) );
        RTG_Page_Cache::reset();
    }

    public function tear_down() {
        RTG_Page_Cache::reset();
        parent::tear_down();
    }

    private function page( $slug ) {
        return RTG_Tire_Page::tire_url( $slug );
    }

    public function test_nothing_is_queued_until_something_changes() {
        $this->assertSame( array(), RTG_Page_Cache::urls() );
    }

    public function test_a_saved_tire_refreshes_its_page_the_guide_and_compare() {
        RTG_Database::update_tire( 'pc1', array( 'link' => 'https://example.com/a' ) );
        $urls = RTG_Page_Cache::urls();
        $this->assertSame( array( RTG_Tire_Page::guide_url(), home_url( '/tire-compare/' ), $this->page( 'acme-trail-275-65r20' ) ), $urls );
        $this->assertNotFalse( has_action( 'shutdown', array( 'RTG_Page_Cache', 'purge' ) ) );
    }

    public function test_a_renamed_tire_refreshes_both_addresses() {
        RTG_Database::update_tire( 'pc1', array( 'model' => 'Summit' ) );
        $urls = RTG_Page_Cache::urls();
        $this->assertContains( $this->page( 'acme-trail-275-65r20' ), $urls );
        $this->assertContains( $this->page( 'acme-summit-275-65r20' ), $urls );
    }

    public function test_a_deleted_tire_refreshes_the_page_it_had() {
        RTG_Database::delete_tire( 'pc1' );
        $this->assertContains( $this->page( 'acme-trail-275-65r20' ), RTG_Page_Cache::urls() );
    }

    public function test_a_wheel_refreshes_the_tires_in_its_old_and_new_sizes() {
        $id = RTG_Database::insert_wheel( array( 'name' => 'W', 'stock_size' => '275/65R20', 'vehicles' => 'R1T' ) );
        RTG_Page_Cache::reset();
        RTG_Database::update_wheel( $id, array( 'stock_size' => '275/50R22' ) );
        $urls = RTG_Page_Cache::urls();
        $this->assertContains( $this->page( 'acme-trail-275-65r20' ), $urls );
        $this->assertContains( $this->page( 'acme-road-275-50r22' ), $urls );
    }

    public function test_the_roamer_and_stock_syncs_do_not_refresh_pages() {
        RTG_Database::update_roamer_data( 'pc1', array( 'roamer_efficiency' => 2.1 ) );
        $this->assertSame( array(), RTG_Page_Cache::urls() );
    }

    public function test_a_purge_without_the_cloudflare_plugin_only_clears_the_queue() {
        RTG_Database::update_tire( 'pc1', array( 'price' => 200 ) );
        RTG_Page_Cache::purge();
        $this->assertSame( array(), RTG_Page_Cache::urls() );
    }
}
