<?php
/**
 * Tests for RTG_Link_Sync.
 *
 * The rules being pinned are the refusals as much as the writes: a link the
 * admin made affiliate is never touched, a plain link is only upgraded within
 * its own retailer, a stale listing's link is never applied, and an untracked
 * candidate link is recognized as the problem rather than offered as the fix.
 */
class Test_RTG_Link_Sync extends WP_UnitTestCase {

    private $now;
    private $domains;

    public function setUp(): void {
        parent::setUp();
        $this->now     = strtotime( '2026-08-25 09:00:00' );
        $this->domains = array( 'anrdoezrs.net', 'tkqlhce.com' );
    }

    private function tire( $link ) {
        return array( 'tire_id' => 't1', 'link' => $link, 'size' => '275/65R20' );
    }

    /** The tire's fitment, marked as completely read by the last sweep. */
    private function fitment_read() {
        return array( RTG_Tire_Qualifier::normalize_size( '275/65R20' ) => true );
    }

    private function listing( $overrides = array() ) {
        return array_merge( array(
            'link'            => 'https://www.tkqlhce.com/click-101098512-13697786?url=https%3A%2F%2Fwww.tirerack.com%2Fx',
            'advertiser_name' => 'The Tire Rack',
            'price'           => 350.00,
            'last_seen_at'    => gmdate( 'Y-m-d H:i:s', $this->now - HOUR_IN_SECONDS ),
        ), $overrides );
    }

    // --- The refusals ---

    /**
     * An existing affiliate link may carry a hand-chosen campaign or a
     * preferred retailer. It is never overwritten, whatever the catalog holds.
     */
    public function test_an_affiliate_link_is_never_touched() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( 'https://www.anrdoezrs.net/links/101098512/type/dlg/https://simpletire.com/y' ),
            array( $this->listing( array( 'price' => 1.00 ) ) ),
            $this->domains,
            $this->now
        );

        $this->assertFalse( $decision['update'] );
        $this->assertSame( 'already_affiliate', $decision['code'] );
    }

    /**
     * A listing the sweep hasn't seen in days may describe a delisted product;
     * its link is not applied.
     */
    public function test_a_stale_listings_link_is_not_applied() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( '' ),
            array( $this->listing( array( 'last_seen_at' => gmdate( 'Y-m-d H:i:s', $this->now - 10 * DAY_IN_SECONDS ) ) ) ),
            $this->domains,
            $this->now
        );

        $this->assertFalse( $decision['update'] );
        $this->assertSame( 'no_tracked_link', $decision['code'] );
    }

    /**
     * An untracked candidate link is the problem this sync fixes, not a fix —
     * and the reason names the missing website ID, since that is the cause.
     */
    public function test_an_untracked_candidate_link_is_not_a_fix() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( '' ),
            array( $this->listing( array( 'link' => 'https://www.tirerack.com/tires/x' ) ) ),
            $this->domains,
            $this->now
        );

        $this->assertFalse( $decision['update'] );
        $this->assertStringContainsString( 'website ID', $decision['label'] );
    }

    /**
     * A regular link to a retailer the catalog doesn't cover is an editorial
     * choice; switching retailers is not this sync's call.
     */
    public function test_a_link_elsewhere_is_left_alone() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( 'https://www.discounttire.com/p/x' ),
            array( $this->listing() ),
            $this->domains,
            $this->now
        );

        $this->assertFalse( $decision['update'] );
        $this->assertSame( 'link_elsewhere', $decision['code'] );
    }

    /**
     * A plain Tire Rack link is not upgraded with a SimpleTire tracked link —
     * same reason: where the reader lands was already chosen.
     */
    public function test_an_upgrade_never_switches_retailers() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( 'https://www.tirerack.com/tires/x' ),
            array( $this->listing( array( 'advertiser_name' => 'SimpleTire',
                'link' => 'https://www.tkqlhce.com/click-101098512-1?url=https%3A%2F%2Fsimpletire.com%2Fy' ) ) ),
            $this->domains,
            $this->now
        );

        $this->assertFalse( $decision['update'] );
        $this->assertSame( 'no_tracked_link_same_retailer', $decision['code'] );
    }

    // --- The writes ---

    /**
     * A missing link gets the cheapest fresh tracked listing.
     */
    public function test_a_missing_link_gets_the_cheapest_tracked_listing() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( '' ),
            array(
                $this->listing( array( 'price' => 400.00 ) ),
                $this->listing( array( 'advertiser_name' => 'SimpleTire', 'price' => 320.00,
                    'link' => 'https://www.tkqlhce.com/click-101098512-2?url=https%3A%2F%2Fsimpletire.com%2Fy' ) ),
            ),
            $this->domains,
            $this->now
        );

        $this->assertTrue( $decision['update'] );
        $this->assertSame( 'link_set', $decision['code'] );
        $this->assertSame( 'SimpleTire', $decision['retailer'] );
    }

    /**
     * A plain retailer link is upgraded in place: same retailer, now tracked.
     */
    public function test_a_regular_link_is_upgraded_within_its_retailer() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( 'https://www.tirerack.com/tires/x' ),
            array( $this->listing() ),
            $this->domains,
            $this->now
        );

        $this->assertTrue( $decision['update'] );
        $this->assertSame( 'link_upgraded', $decision['code'] );
        $this->assertStringContainsString( 'tkqlhce.com', $decision['link'] );
    }

    /**
     * CJ spells the advertiser "The Tire Rack"; the resolver says "Tire Rack".
     * The upgrade must meet them in the middle, exactly as pricing does — the
     * mismatch that once kept every Tire Rack price frozen must not be
     * reintroduced here.
     */
    public function test_the_retailer_comparison_survives_cjs_spelling() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( 'https://www.tirerack.com/tires/x' ),
            array( $this->listing( array( 'advertiser_name' => 'The Tire Rack' ) ) ),
            $this->domains,
            $this->now
        );

        $this->assertTrue( $decision['update'] );
    }

    // --- Delisted retailers ---

    /**
     * The one exception to "affiliate links are never touched": the retailer
     * this link points to has dropped the tire (its rows went stale in a
     * completely-read fitment) while others still list it. The link moves to
     * the cheapest tracked alternative — a link to a delisted listing still
     * resolves, and earns nothing.
     */
    public function test_a_delisted_retailers_link_moves_to_one_still_listing() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( 'https://www.anrdoezrs.net/links/101098512/type/dlg/https://simpletire.com/y' ),
            array(
                $this->listing( array( 'advertiser_name' => 'SimpleTire',
                    'last_seen_at' => gmdate( 'Y-m-d H:i:s', $this->now - 10 * DAY_IN_SECONDS ) ) ),
                $this->listing( array( 'price' => 400.00 ) ),
                $this->listing( array( 'advertiser_name' => 'Priority Tire', 'price' => 300.00,
                    'link' => 'https://www.tkqlhce.com/click-101098512-3?url=https%3A%2F%2Fprioritytire.com%2Fz' ) ),
            ),
            $this->domains,
            $this->now,
            $this->fitment_read()
        );

        $this->assertTrue( $decision['update'] );
        $this->assertSame( 'link_replaced', $decision['code'] );
        $this->assertSame( 'Priority Tire', $decision['retailer'] );
    }

    /**
     * Without a completely-read fitment, "stale" cannot be told apart from our
     * own sweep gap — so nothing moves, exactly as delisting detection itself
     * refuses to claim a loss it can't prove.
     */
    public function test_a_delisting_claim_requires_the_fitment_to_have_been_read() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( 'https://www.anrdoezrs.net/links/101098512/type/dlg/https://simpletire.com/y' ),
            array(
                $this->listing( array( 'advertiser_name' => 'SimpleTire',
                    'last_seen_at' => gmdate( 'Y-m-d H:i:s', $this->now - 10 * DAY_IN_SECONDS ) ) ),
                $this->listing(),
            ),
            $this->domains,
            $this->now
        );

        $this->assertFalse( $decision['update'] );
        $this->assertSame( 'already_affiliate', $decision['code'] );
    }

    /**
     * A retailer the catalog has never listed this tire under is not
     * "delisted" — it may simply not be in CJ's feed. A hand-placed link to
     * one stays put no matter what other retailers offer.
     */
    public function test_a_retailer_the_catalog_never_knew_is_not_delisted() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( 'https://www.anrdoezrs.net/links/101098512/type/dlg/https://simpletire.com/y' ),
            array( $this->listing( array( 'price' => 1.00 ) ) ),
            $this->domains,
            $this->now,
            $this->fitment_read()
        );

        $this->assertFalse( $decision['update'] );
        $this->assertSame( 'already_affiliate', $decision['code'] );
    }

    /**
     * Delisted with nowhere to move to is reported, not silently kept — the
     * admin should hear "this link no longer earns and there is no tracked
     * replacement" from the report, not from a revenue statement.
     */
    public function test_a_delisting_with_no_alternative_is_reported() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( 'https://www.anrdoezrs.net/links/101098512/type/dlg/https://simpletire.com/y' ),
            array(
                $this->listing( array( 'advertiser_name' => 'SimpleTire',
                    'last_seen_at' => gmdate( 'Y-m-d H:i:s', $this->now - 10 * DAY_IN_SECONDS ) ) ),
            ),
            $this->domains,
            $this->now,
            $this->fitment_read()
        );

        $this->assertFalse( $decision['update'] );
        $this->assertSame( 'delisted_no_alternative', $decision['code'] );
    }

    /**
     * The same rule works from a plain retailer link, and in the other
     * direction between retailers: a regular Tire Rack link whose retailer
     * dropped the tire moves to SimpleTire's tracked listing.
     */
    public function test_a_regular_link_at_a_delisted_retailer_moves_too() {
        $decision = RTG_Link_Sync::decide(
            $this->tire( 'https://www.tirerack.com/tires/x' ),
            array(
                $this->listing( array( 'last_seen_at' => gmdate( 'Y-m-d H:i:s', $this->now - 10 * DAY_IN_SECONDS ) ) ),
                $this->listing( array( 'advertiser_name' => 'SimpleTire',
                    'link' => 'https://www.tkqlhce.com/click-101098512-2?url=https%3A%2F%2Fsimpletire.com%2Fy' ) ),
            ),
            $this->domains,
            $this->now,
            $this->fitment_read()
        );

        $this->assertTrue( $decision['update'] );
        $this->assertSame( 'link_replaced', $decision['code'] );
        $this->assertSame( 'SimpleTire', $decision['retailer'] );
    }

    // --- End to end ---

    /**
     * The whole loop against the database: a linkless tire, a matched
     * candidate with a tracked link, one run — and the tire both carries the
     * link and now classifies as affiliate on the page.
     */
    public function test_run_fills_a_linkless_tire_from_the_catalog() {
        RTG_Activator::activate();

        RTG_Database::insert_tire( array(
            'tire_id' => 'linkless-001',
            'brand'   => 'Nitto',
            'model'   => 'Ridge Grappler',
            'size'    => '275/65R20',
            'price'   => 390.00,
            'link'    => '',
        ) );

        RTG_Candidates::upsert( array(
            'source'          => 'cj',
            'advertiser_id'   => '1463221',
            'advertiser_name' => 'The Tire Rack',
            'external_id'     => 'link-cand-1',
            'brand'           => 'Nitto',
            'model'           => 'Ridge Grappler',
            'size'            => '275/65R20',
            'price'           => 401.00,
            'link'            => 'https://www.tkqlhce.com/click-101098512-13697786?url=https%3A%2F%2Fwww.tirerack.com%2Fx',
            'match_key'       => RTG_Catalog_Sync::match_key( 'Nitto', 'Ridge Grappler', '275/65R20' ),
            'qualifies'       => 1,
        ) );

        $results = RTG_Link_Sync::run();

        $this->assertSame( 1, $results['set'] );

        $stored = RTG_Database::get_tire( 'linkless-001' );
        $this->assertStringContainsString( 'tkqlhce.com', $stored['link'] );
        $this->assertSame(
            'affiliate',
            RTG_Link_Sync::classify( $stored['link'], RTG_Admin::get_affiliate_domains() )
        );
    }

    // --- The product the link names ---

    /**
     * A closeout of the same tire left the feed weeks ago. The link names a
     * product the feed never carried, so nothing was dropped.
     */
    public function test_a_product_the_catalog_never_carried_is_not_dropped() {
        $tire     = $this->tire( 'https://www.anrdoezrs.net/click-101098512-13697786?url=https%3A%2F%2Fwww.tirerack.com%2Fx&cjsku=765QR0G003' );
        $decision = RTG_Link_Sync::decide(
            $tire,
            array(
                $this->listing( array( 'external_id' => '765QR0G003OS', 'last_seen_at' => gmdate( 'Y-m-d H:i:s', $this->now - 40 * DAY_IN_SECONDS ) ) ),
                $this->listing( array( 'external_id' => '200', 'advertiser_name' => 'SimpleTire' ) ),
            ),
            array( 'anrdoezrs.net', 'tkqlhce.com' ),
            $this->now,
            $this->fitment_read()
        );

        $this->assertSame( 'already_affiliate', $decision['code'] );
    }

    /**
     * A missing link is not filled with the same model in another load range.
     */
    public function test_a_sibling_load_range_does_not_fill_a_missing_link() {
        $tire     = array_merge( $this->tire( '' ), array( 'load_index' => '126' ) );
        $decision = RTG_Link_Sync::decide(
            $tire,
            array( $this->listing( array( 'load_index' => '116' ) ) ),
            array( 'tkqlhce.com' ),
            $this->now,
            $this->fitment_read()
        );

        $this->assertFalse( $decision['update'] );
    }

    // --- Tire Rack first ---

    private function simpletire_link() {
        return array_merge(
            $this->tire( 'https://www.tkqlhce.com/click-101098512-15638940?url=https%3A%2F%2Fsimpletire.com%2Fy&cjsku=200' ),
            array( 'load_index' => '126', 'speed_rating' => 'S (112)' )
        );
    }

    private function tire_rack( $overrides = array() ) {
        return $this->listing( array_merge( array(
            'external_id'  => '765SR0KO3',
            'load_index'   => '126/123',
            'speed_rating' => 'S',
            'availability' => 'in stock',
        ), $overrides ) );
    }

    /**
     * Tire Rack is the preferred retailer, even when SimpleTire still sells
     * the tire for less. The new price comes along with the link.
     */
    public function test_the_link_moves_to_tire_rack_when_it_has_the_tire() {
        $decision = RTG_Link_Sync::decide(
            $this->simpletire_link(),
            array(
                $this->tire_rack(),
                $this->tire_rack( array( 'external_id' => '200', 'advertiser_name' => 'SimpleTire', 'price' => 300.00 ) ),
            ),
            $this->domains,
            $this->now
        );

        $this->assertSame( 'link_preferred', $decision['code'] );
        $this->assertStringContainsString( 'tirerack.com', $decision['link'] );
        $this->assertSame( 350.00, $decision['price'] );
    }

    /**
     * Another load range, a different speed rating, no stock, an old listing,
     * a closeout or an unstated rating is no reason to move the link.
     */
    public function test_the_link_stays_when_tire_rack_cannot_sell_this_exact_tire() {
        $not_it = array(
            array( 'load_index' => '116' ),
            array( 'speed_rating' => 'Q' ),
            array( 'availability' => 'out of stock' ),
            array( 'last_seen_at' => gmdate( 'Y-m-d H:i:s', $this->now - 10 * DAY_IN_SECONDS ) ),
            array( 'external_id' => '765SR0KO3OS' ),
            array( 'external_id' => '765SR0KO3OS2' ),
            array( 'speed_rating' => '' ),
        );

        foreach ( $not_it as $overrides ) {
            $decision = RTG_Link_Sync::decide( $this->simpletire_link(), array( $this->tire_rack( $overrides ) ), $this->domains, $this->now );
            $this->assertFalse( $decision['update'], wp_json_encode( $overrides ) );
        }
    }

    public function test_a_tire_rack_link_is_left_as_it_is() {
        $tire         = $this->simpletire_link();
        $tire['link'] = 'https://www.tkqlhce.com/click-101098512-13697786?url=https%3A%2F%2Fwww.tirerack.com%2Fx&cjsku=OTHER';

        $decision = RTG_Link_Sync::decide( $tire, array( $this->tire_rack() ), $this->domains, $this->now );

        $this->assertSame( 'already_affiliate', $decision['code'] );
    }
}
