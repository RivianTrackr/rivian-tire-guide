<?php
/**
 * Tests for RTG_Fitment — the load-index rule applied to a tire.
 *
 * The rule the guide's tooltip has always stated (R1 needs 116, R2 needs
 * 112) is judged here for the tire page and, through the localized floors,
 * for the guide cards and the compare page. Pure of the database: the size
 * map and the floors are passed in.
 */
class Test_RTG_Fitment extends WP_UnitTestCase {

    private $map    = array( 'R1' => array( '275/65R20', '275/50R22' ), 'R2' => array( '235/60R19', '255/50R20' ) );
    private $floors = array( 'R1' => 116, 'R2' => 112 );

    public function test_parse_load_index_reads_the_stored_forms() {
        $this->assertSame( 116, RTG_Fitment::parse_load_index( '116' ) );
        $this->assertSame( 116, RTG_Fitment::parse_load_index( '116T' ) );
        $this->assertSame( 121, RTG_Fitment::parse_load_index( '121/118' ), 'the single-tire figure of an LT pair' );
        $this->assertSame( 116, RTG_Fitment::parse_load_index( '116 (2756 lb)' ) );
        $this->assertSame( 0, RTG_Fitment::parse_load_index( '' ) );
        $this->assertSame( 0, RTG_Fitment::parse_load_index( null ) );
        $this->assertSame( 0, RTG_Fitment::parse_load_index( 'n/a' ) );
        $this->assertSame( 0, RTG_Fitment::parse_load_index( '9999' ), 'outside the tire load-index range' );
    }

    public function test_a_named_vehicle_is_judged_alone() {
        $tire = array( 'load_index' => '110', 'size' => '275/65R20' );

        $this->assertSame(
            array( array( 'vehicle' => 'R1', 'floor' => 116 ) ),
            RTG_Fitment::shortfalls( $tire, $this->map, $this->floors, 'R1' )
        );
        $this->assertSame( array(), RTG_Fitment::shortfalls( array( 'load_index' => '116', 'size' => '275/65R20' ), $this->map, $this->floors, 'R1' ) );
    }

    public function test_without_a_vehicle_only_fitting_vehicles_are_judged() {
        $this->assertSame(
            array( array( 'vehicle' => 'R1', 'floor' => 116 ) ),
            RTG_Fitment::shortfalls( array( 'load_index' => '110', 'size' => '275/65R20' ), $this->map, $this->floors )
        );
        $this->assertSame(
            array( array( 'vehicle' => 'R2', 'floor' => 112 ) ),
            RTG_Fitment::shortfalls( array( 'load_index' => '110', 'size' => '235/60r19 ' ), $this->map, $this->floors ),
            'size matching ignores case and whitespace'
        );
        $this->assertSame(
            array(),
            RTG_Fitment::shortfalls( array( 'load_index' => '90', 'size' => '205/55R16' ), $this->map, $this->floors ),
            'a size no vehicle takes raises nothing'
        );
    }

    public function test_a_shared_size_can_fall_short_for_both() {
        $map = array( 'R1' => array( '275/50R20' ), 'R2' => array( '275/50R20' ) );
        $out = RTG_Fitment::shortfalls( array( 'load_index' => '108', 'size' => '275/50R20' ), $map, $this->floors );

        $this->assertSame( array( 'R1', 'R2' ), array_column( $out, 'vehicle' ) );
        $this->assertSame( 'Load index 108 is below the R1 (116) and R2 (112) minimums.', RTG_Fitment::describe( '108', $out ) );
    }

    public function test_an_unknown_load_index_is_never_a_warning() {
        $this->assertSame( array(), RTG_Fitment::shortfalls( array( 'load_index' => '', 'size' => '275/65R20' ), $this->map, $this->floors, 'R1' ) );
        $this->assertSame( array(), RTG_Fitment::verdicts( array( 'load_index' => '', 'size' => '275/65R20' ), $this->map, $this->floors ) );
    }

    public function test_verdicts_list_every_fitting_vehicle_pass_or_fail() {
        $map = array( 'R1' => array( '275/50R20' ), 'R2' => array( '275/50R20' ), 'R3' => array( '245/45R18' ) );
        $out = RTG_Fitment::verdicts( array( 'load_index' => '114', 'size' => '275/50R20' ), $map, array( 'R1' => 116, 'R2' => 112, 'R3' => 100 ) );

        $this->assertSame(
            array(
                array( 'vehicle' => 'R1', 'floor' => 116, 'ok' => false, 'third_party' => false, 'note' => '' ),
                array( 'vehicle' => 'R2', 'floor' => 112, 'ok' => true, 'third_party' => false, 'note' => '' ),
            ),
            $out
        );
    }

    // --- Third-party wheel sizes ---

    private $third_party = array(
        'R2' => array( '245/60R18' => array( 'wheel' => '18" aftermarket wheels', 'note' => 'Needs an 8.5-inch or wider wheel.' ) ),
    );

    public function test_a_verdict_says_when_the_size_is_third_party() {
        $map = array( 'R1' => array( '275/65R18' ), 'R2' => array( '245/60R18', '255/50R20' ) );
        $out = RTG_Fitment::verdicts( array( 'load_index' => '113', 'size' => '245/60R18' ), $map, $this->floors, $this->third_party );

        $this->assertSame(
            array( array( 'vehicle' => 'R2', 'floor' => 112, 'ok' => true, 'third_party' => true, 'note' => 'Needs an 8.5-inch or wider wheel.' ) ),
            $out
        );
        $this->assertFalse( RTG_Fitment::verdicts( array( 'load_index' => '113', 'size' => '255/50R20' ), $map, $this->floors, $this->third_party )[0]['third_party'], 'a factory size' );
    }

    public function test_third_party_fits_judge_the_chosen_vehicle_or_all() {
        $tire = array( 'size' => ' 245/60r18 ' );
        $this->assertSame(
            array( array( 'vehicle' => 'R2', 'wheel' => '18" aftermarket wheels', 'note' => 'Needs an 8.5-inch or wider wheel.' ) ),
            RTG_Fitment::third_party_fits( $tire, $this->third_party, 'R2' ),
            'case and whitespace do not matter'
        );
        $this->assertSame( array(), RTG_Fitment::third_party_fits( $tire, $this->third_party, 'R1' ) );
        $this->assertSame( array( 'R2' ), array_column( RTG_Fitment::third_party_fits( $tire, $this->third_party ), 'vehicle' ) );
        $this->assertSame( array(), RTG_Fitment::third_party_fits( array( 'size' => '255/50R20' ), $this->third_party ) );
        $this->assertSame( array(), RTG_Fitment::third_party_fits( $tire, array() ) );
    }

    public function test_describe_third_party() {
        $this->assertSame( 18, RTG_Fitment::rim_inches( '245/60R18' ) );
        $this->assertSame( 0, RTG_Fitment::rim_inches( 'odd' ) );
        $this->assertSame(
            'Fits R2 on 3rd-party 18" wheels only. Not a factory size, so fitment may vary.',
            RTG_Fitment::describe_third_party( '245/60R18', array( array( 'vehicle' => 'R2' ) ) )
        );
        $this->assertSame(
            'Fits R1 and R2 on 3rd-party 18" wheels only. Not a factory size, so fitment may vary.',
            RTG_Fitment::describe_third_party( '245/60R18', array( array( 'vehicle' => 'R1' ), array( 'vehicle' => 'R2' ) ) )
        );
        $this->assertSame( '', RTG_Fitment::describe_third_party( '245/60R18', array() ) );
    }

    public function test_the_third_party_map_is_built_from_wheel_rows() {
        $wheels = array(
            array( 'name' => '20" All-Terrain', 'stock_size' => '255/55R20', 'alt_sizes' => '265/55R20', 'vehicles' => 'R2', 'source' => 'oem', 'fitment_note' => '' ),
            array( 'name' => '18" aftermarket wheels', 'stock_size' => '245/60R18', 'alt_sizes' => '255/65R18, 255/55r20', 'vehicles' => 'R2', 'source' => 'third_party', 'fitment_note' => 'Fitment may vary.' ),
            array( 'name' => '18" aftermarket R1', 'stock_size' => '275/65R18', 'alt_sizes' => '', 'vehicles' => 'R1T, R1S', 'source' => 'third_party', 'fitment_note' => '' ),
            array( 'name' => '18" All-Terrain', 'stock_size' => '275/65R18', 'alt_sizes' => '', 'vehicles' => 'R1T', 'source' => '', 'fitment_note' => '' ),
        );
        $map = RTG_Database::build_third_party_size_map( $wheels );

        $this->assertSame(
            array(
                'R2' => array(
                    '245/60R18' => array( 'wheel' => '18" aftermarket wheels', 'note' => 'Fitment may vary.' ),
                    '255/65R18' => array( 'wheel' => '18" aftermarket wheels', 'note' => 'Fitment may vary.' ),
                ),
            ),
            $map,
            'a factory listing wins (255/55R20, any case), and R1 has none because a factory R1T wheel carries 275/65R18'
        );
        $this->assertSame( array(), RTG_Database::build_third_party_size_map( array() ) );
    }

    public function test_a_rear_size_no_wheel_takes_in_front_is_rear_only() {
        $wheels = array(
            array( 'stock_size' => '275/50R22', 'alt_sizes' => '305/45R22' ),
            array( 'stock_size' => '255/60R20', 'alt_sizes' => '275/50R22' ),
            array( 'stock_size' => '275/65R20' ),
        );
        $this->assertSame( array( '305/45R22' ), RTG_Database::build_rear_only_sizes( $wheels ), '275/50R22 is also a stock size, so it is bought in fours' );
        $this->assertSame( array(), RTG_Database::build_rear_only_sizes( array() ) );
    }

    public function test_wheel_size_guide_groups_wheels_by_size() {
        $wheels = array(
            array( 'name' => '21" Liquid Tungsten', 'stock_size' => '255/55R21', 'alt_sizes' => '', 'vehicles' => 'R2', 'source' => 'oem', 'fitment_note' => '' ),
            array( 'name' => '20" Bicolor Carbon', 'stock_size' => '255/60R20', 'alt_sizes' => '', 'vehicles' => 'R2', 'source' => 'oem', 'fitment_note' => '' ),
            array( 'name' => '20" Black Sand', 'stock_size' => '255/60R20', 'alt_sizes' => '', 'vehicles' => 'R2', 'source' => 'oem', 'fitment_note' => '' ),
            array( 'name' => '18" Aftermarket', 'stock_size' => '255/70R18', 'alt_sizes' => '', 'vehicles' => 'R2', 'source' => 'third_party', 'fitment_note' => 'Needs spacers.' ),
            array( 'name' => '22" Super Sport', 'stock_size' => '275/50R22', 'alt_sizes' => '305/45R22', 'vehicles' => 'R1T, R1S', 'source' => 'oem', 'fitment_note' => '' ),
            array( 'name' => '20" All-Terrain', 'stock_size' => '275/65R20', 'alt_sizes' => '', 'vehicles' => 'R1S, R1T', 'source' => 'oem', 'fitment_note' => '' ),
            array( 'name' => '22" Aftermarket', 'stock_size' => '275/50R22', 'alt_sizes' => '', 'vehicles' => 'R1T', 'source' => 'third_party', 'fitment_note' => '' ),
        );
        $guide = RTG_Database::build_wheel_size_guide( $wheels );

        $this->assertSame( array( 'R1', 'R2' ), array_keys( $guide ) );
        $this->assertSame( 'R1T and R1S', $guide['R1']['label'] );
        $this->assertSame( 'R2', $guide['R2']['label'] );
        $this->assertSame(
            array(
                array( 'size' => '275/65R20', 'wheels' => array( '20" All-Terrain' ), 'note' => '' ),
                array( 'size' => '275/50R22', 'wheels' => array( '22" Super Sport (front)' ), 'note' => '' ),
                array( 'size' => '305/45R22', 'wheels' => array( '22" Super Sport (rear)' ), 'note' => '' ),
            ),
            $guide['R1']['factory'],
            'rows sort by rim, a staggered wheel shows its front and rear size, and a wheel listed for both R1s appears once'
        );
        $this->assertSame( array(), $guide['R1']['aftermarket'], 'a factory size wins over the same aftermarket size' );
        $this->assertSame( array( '20" Bicolor Carbon', '20" Black Sand' ), $guide['R2']['factory'][0]['wheels'] );
        $this->assertSame(
            array( array( 'size' => '255/70R18', 'wheels' => array( '18" Aftermarket' ), 'note' => 'Needs spacers.' ) ),
            $guide['R2']['aftermarket']
        );
        $this->assertSame( array(), RTG_Database::build_wheel_size_guide( array() ) );
    }

    public function test_admin_wheel_groups_keep_every_wheel() {
        $wheels = array(
            array( 'id' => 1, 'name' => '18" Aftermarket', 'stock_size' => '275/65R18', 'vehicles' => 'R2', 'source' => 'third_party' ),
            array( 'id' => 2, 'name' => '21" Liquid Tungsten', 'stock_size' => '255/55R21', 'vehicles' => 'R2', 'source' => 'oem' ),
            array( 'id' => 3, 'name' => '20" Bicolor Carbon', 'stock_size' => '255/60R20', 'vehicles' => 'R2', 'source' => 'oem' ),
            array( 'id' => 4, 'name' => '20" Black Sand', 'stock_size' => '255/60R20', 'vehicles' => 'R2', 'source' => 'oem' ),
            array( 'id' => 5, 'name' => '22" Range', 'stock_size' => '275/50R22', 'vehicles' => 'R1T, R1S', 'source' => 'oem' ),
            array( 'id' => 6, 'name' => '22" Aftermarket', 'stock_size' => '275/50R22', 'vehicles' => 'R1T', 'source' => 'third_party' ),
            array( 'id' => 7, 'name' => 'Loose', 'stock_size' => '255/65R19', 'vehicles' => '', 'source' => 'oem' ),
        );
        $groups = RTG_Database::group_wheels_by_vehicle( $wheels );

        $this->assertSame( array( 'R1T and R1S', 'R2', 'No vehicle set' ), array_column( $groups, 'label' ) );
        $ids = function ( $rows ) {
            return array_map( function ( $row ) {
                return array_column( $row['wheels'], 'id' );
            }, $rows );
        };
        $this->assertSame( array( '255/60R20', '255/55R21' ), array_column( $groups[1]['factory'], 'size' ), 'one row per size, sorted by rim' );
        $this->assertSame( array( array( 3, 4 ), array( 2 ) ), $ids( $groups[1]['factory'] ), 'wheels in one size keep the sort order' );
        $this->assertSame( array( array( 1 ) ), $ids( $groups[1]['aftermarket'] ) );
        $this->assertSame( array( array( 6 ) ), $ids( $groups[0]['aftermarket'] ), 'an aftermarket wheel in a factory size still shows, so it can be edited' );
        $this->assertSame( 'R1T only', $groups[0]['aftermarket'][0]['wheels'][0]['only'] );
        $this->assertSame( '', $groups[0]['factory'][0]['wheels'][0]['only'] );
        $this->assertSame( array( array( 7 ) ), $ids( $groups[2]['factory'] ) );
        $this->assertSame( array(), RTG_Database::group_wheels_by_vehicle( array() ) );
    }

    public function test_wheel_source_normalizes_to_two_values() {
        $this->assertSame( 'third_party', RTG_Database::normalize_wheel_source( 'third_party' ) );
        $this->assertSame( 'third_party', RTG_Database::normalize_wheel_source( ' Aftermarket ' ) );
        $this->assertSame( 'oem', RTG_Database::normalize_wheel_source( 'oem' ) );
        $this->assertSame( 'oem', RTG_Database::normalize_wheel_source( '' ) );
        $this->assertSame( 'oem', RTG_Database::normalize_wheel_source( 'anything else' ) );
        $this->assertTrue( RTG_Database::is_third_party_wheel( array( 'source' => 'third_party' ) ) );
        $this->assertFalse( RTG_Database::is_third_party_wheel( array() ) );
    }

    public function test_describe_one_vehicle() {
        $this->assertSame(
            'Load index 110 is below the R1 minimum of 116.',
            RTG_Fitment::describe( '110', array( array( 'vehicle' => 'R1', 'floor' => 116 ) ) )
        );
        $this->assertSame( '', RTG_Fitment::describe( '116', array() ) );
    }

    public function test_floors_come_from_the_qualifier_settings() {
        // No wheels in a fresh test database: no vehicles, so no floors —
        // the same source the discovery qualifier gates on.
        $this->assertSame( RTG_Tire_Qualifier::get_vehicle_minimums(), RTG_Fitment::floors() );
    }
}
