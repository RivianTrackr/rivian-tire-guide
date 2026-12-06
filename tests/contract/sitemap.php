<?php
/**
 * Executable contract check for the tire sitemap dates.
 *
 * The promises: a tire's lastmod is the newest of its edit, fetched price
 * and approved review times, and entries come out newest first, because
 * All in One SEO dates the whole additional-pages sitemap by its first entry.
 *
 * Run with: php tests/contract/sitemap.php
 */

define( 'ABSPATH', __DIR__ );

require __DIR__ . '/../../includes/class-rtg-tire-page.php';

$failures = 0;
function check( $cond, $label ) {
    global $failures;
    echo ( $cond ? 'ok   ' : 'FAIL ' ) . $label . PHP_EOL;
    if ( ! $cond ) {
        $failures++;
    }
}

$tire = array(
    'updated_at'       => '2026-09-01 10:00:00',
    'price_updated_at' => '2026-02-16 08:00:00',
);
check( '2026-09-01T10:00:00+00:00' === RTG_Tire_Page::sitemap_lastmod( $tire ), 'edit date used when it is newest' );
check( '2026-12-01T12:30:00+00:00' === RTG_Tire_Page::sitemap_lastmod( $tire, '2026-12-01 12:30:00' ), 'newer approved review moves the date' );

$tire['price_updated_at'] = '2026-11-20 09:00:00';
check( '2026-11-20T09:00:00+00:00' === RTG_Tire_Page::sitemap_lastmod( $tire ), 'newer fetched price moves the date' );

$synced = array( 'updated_at' => '2026-09-01 10:00:00', 'price_synced_at' => '2026-12-06 11:00:00', 'roamer_synced_at' => '2026-12-06 11:00:00' );
check( '2026-09-01T10:00:00+00:00' === RTG_Tire_Page::sitemap_lastmod( $synced ), 'price checks and Roamer syncs do not move the date' );
check( '' === RTG_Tire_Page::sitemap_lastmod( array() ), 'no dates gives an empty lastmod, not today' );

$sorted = RTG_Tire_Page::newest_first(
    array(
        array( 'loc' => 'a', 'lastmod' => '2026-09-30T16:33:17+00:00' ),
        array( 'loc' => 'b', 'lastmod' => '' ),
        array( 'loc' => 'c', 'lastmod' => '2026-12-06T16:32:11+00:00' ),
        array( 'loc' => 'd', 'lastmod' => '2026-11-02T08:00:00+00:00' ),
    )
);
check( array( 'c', 'd', 'a', 'b' ) === array_column( $sorted, 'loc' ), 'entries sorted newest first, undated last' );

exit( $failures ? 1 : 0 );
