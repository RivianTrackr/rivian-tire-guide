<?php
/**
 * Executable contract check for RTG_Candidate_Groups.
 *
 * Joining too much hides a tire nobody then reviews; joining too little is
 * the double row this class exists to remove. The names below are real ones
 * from the two retailers' feeds.
 *
 * Runs on plain PHP; nothing touches a database or the network.
 *
 * Run with: php tests/contract/candidate-groups.php
 * Exits non-zero on failure, so CI gates on it.
 */

define( 'ABSPATH', __DIR__ );
foreach ( array( 'tire-qualifier', 'candidates', 'link-sync', 'candidate-groups' ) as $file ) {
    require __DIR__ . '/../../includes/class-rtg-' . $file . '.php';
}

$fail = 0;
function check( $label, $ok ) {
    global $fail;
    echo ( $ok ? "  ok   " : "  FAIL " ) . $label . "\n";
    if ( ! $ok ) {
        $fail++;
    }
}

$next_id = 1;
function listing( $store, $model, $overrides = array() ) {
    global $next_id;

    return array_merge( array(
        'id'              => (string) $next_id++,
        'advertiser_name' => $store,
        'brand'           => 'Brand',
        'model'           => $model,
        'size'            => '275/65R18',
        'load_index'      => '123',
        'load_range'      => '',
        'speed_rating'    => 'S',
        'price'           => '300.00',
        'availability'    => 'in stock',
    ), $overrides );
}
function tires( ...$rows ) {
    return count( RTG_Candidate_Groups::group( $rows ) );
}

const TR = 'The Tire Rack';
const ST = 'SimpleTire';

echo "one tire, two retailers\n";
foreach ( array(
    array( 'Dynapro AT2 Xtreme', 'Dynapro AT2 Xtreme (RF12)' ),
    array( 'Geolandar A/T4', 'Geolandar A/T4 G018' ),
    array( 'Road Venture RT', 'Road Venture RT51' ),
    array( 'Crugen GT Pro', 'Crugen GT Pro HP72' ),
    array( 'WildPeak A/T3W A', 'Wildpeak AT3WA' ),
    array( 'Trail-Terrain T/A+', 'Trail-Terrain T/A Plus' ),
    array( 'Discoverer HT', 'Discoverer H/T' ),
) as $pair ) {
    check( implode( ' = ', $pair ), 1 === tires( listing( TR, $pair[0] ), listing( ST, $pair[1] ) ) );
}

echo "different tires\n";
foreach ( array(
    array( 'TerrainContact A/T', 'TerrainContact A/T 2' ),
    array( 'Trail-Terrain T/A', 'Trail-Terrain T/A+' ),
    array( 'Dynapro AT2 Xtreme', 'Dynapro AT2 (RF11)' ),
    array( 'Dynapro HT2', 'Dynapro HT (RH12)' ),
    array( 'Wrangler Workhorse AT', 'Wrangler Workhorse AT2' ),
    array( 'Scorpion', 'Scorpion AS 4' ),
) as $pair ) {
    check( implode( ' / ', $pair ), 2 === tires( listing( TR, $pair[0] ), listing( ST, $pair[1] ) ) );
}
check( 'load index 116 and 123', 2 === tires( listing( TR, 'KO3', array( 'load_index' => '116' ) ), listing( ST, 'KO3' ) ) );
check( 'another size', 2 === tires( listing( TR, 'KO3' ), listing( ST, 'KO3', array( 'size' => '265/60R20' ) ) ) );
check( 'speed rating V and Y', 2 === tires( listing( TR, 'Primacy', array( 'speed_rating' => 'V' ) ), listing( ST, 'Primacy', array( 'speed_rating' => 'Y' ) ) ) );
check( 'one store selling both names', 2 === tires( listing( TR, 'Geolandar X-CV' ), listing( TR, 'Geolandar X-CV 57N' ) ) );

echo "missing ratings\n";
check( 'a blank load range joins the only match', 1 === tires( listing( ST, 'KO3' ), listing( TR, 'KO3', array( 'load_range' => 'E' ) ) ) );
check( 'a blank between two versions joins neither', 3 === tires(
    listing( ST, 'KO3' ),
    listing( TR, 'KO3', array( 'load_range' => 'E' ) ),
    listing( TR, 'KO3', array( 'load_range' => 'C' ) )
) );

echo "which listing leads\n";
$lead = function ( ...$rows ) {
    return RTG_Candidate_Groups::group( $rows )[0][0]['advertiser_name'];
};
check( 'Tire Rack, even when dearer', TR === $lead( listing( ST, 'KO3', array( 'price' => '250' ) ), listing( TR, 'KO3' ) ) );
check( 'the retailer that has it, over Tire Rack without', ST === $lead( listing( TR, 'KO3', array( 'availability' => 'out of stock' ) ), listing( ST, 'KO3' ) ) );

echo "order and loss\n";
$groups = RTG_Candidate_Groups::group( array( listing( ST, 'First' ), listing( ST, 'Second' ), listing( TR, 'First' ) ) );
check( 'the caller\'s order survives', 'First' === $groups[0][0]['model'] && 'Second' === $groups[1][0]['model'] );
check( 'no listing is dropped', 3 === array_sum( array_map( 'count', $groups ) ) );
check( 'nothing in, nothing out', array() === RTG_Candidate_Groups::group( array() ) );

echo $fail ? "\n{$fail} failed\n" : "\nall passed\n";
exit( $fail ? 1 : 0 );
