<?php
/**
 * Executable contract check for RTG_Schema::has_rich_result_data().
 *
 * The promise: a tire's Product node is only output when it carries an
 * offer, an aggregate rating or a review. Google marks a Product with none
 * of them as an error, and one such item fails the guide's whole list.
 *
 * Run with: php tests/contract/schema.php
 */

define( 'ABSPATH', __DIR__ );

class RTG_Database {
    public static function is_discontinued( $tire ) {
        return false;
    }
}
class RTG_Stock_Sync {
    public static function note( $tire, $now ) {
        return array( 'show' => false );
    }
}
function current_time( $type ) {
    return 0;
}

require __DIR__ . '/../../includes/class-rtg-schema.php';

$failures = 0;
function check( $cond, $label ) {
    global $failures;
    echo ( $cond ? 'ok   ' : 'FAIL ' ) . $label . PHP_EOL;
    if ( ! $cond ) {
        $failures++;
    }
}

$tire = array(
    'tire_id' => 'tire377',
    'brand'   => 'BFGoodrich',
    'model'   => 'All-Terrain T/A KO2',
    'size'    => '275/65R20',
    'price'   => '0.00',
);

$bare = RTG_Schema::build_product_item( $tire );
check( ! RTG_Schema::has_rich_result_data( $bare ), 'no price and no rating: left out' );

$priced = RTG_Schema::build_product_item( array_merge( $tire, array( 'price' => '289.99' ) ) );
check( RTG_Schema::has_rich_result_data( $priced ), 'a price makes an offer: kept' );

$rated = RTG_Schema::build_product_item( $tire, array( 'average' => 4.5, 'count' => 2, 'review_count' => 0 ) );
check( RTG_Schema::has_rich_result_data( $rated ), 'ratings without a price: kept' );

$unrated = RTG_Schema::build_product_item( $tire, array( 'average' => 0, 'count' => 0, 'review_count' => 0 ) );
check( ! RTG_Schema::has_rich_result_data( $unrated ), 'a rating row with no ratings: left out' );

exit( $failures ? 1 : 0 );
