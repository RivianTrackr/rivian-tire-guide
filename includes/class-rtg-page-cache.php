<?php
/**
 * Refresh the pages Cloudflare keeps when a tire or a wheel changes.
 *
 * The site's Cloudflare plugin caches whole pages and purges them when a
 * post is saved. A tire is a table row, not a post, so nothing purged its
 * page: a new store link stayed invisible until someone cleared the cache by
 * hand. RTG_Database calls in here on every tire and wheel write, and one
 * purge runs at the end of the request for the pages that show the change:
 * the tire's own page (old and new address), the guide and the compare page.
 *
 * The five-minute Roamer sync and the nightly stock check stay out on
 * purpose. They touch tires all day, and purging the guide each time would
 * leave it uncached.
 *
 * Without the Cloudflare plugin this does nothing.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class RTG_Page_Cache {

    /** @var array<string,string> tire_id => the slug it had when it was queued. */
    private static $tires = array();

    /** @var array<string,true> Tire sizes whose fit changed with a wheel. */
    private static $sizes = array();

    /** @var bool Whether anything is waiting for the end of the request. */
    private static $queued = false;

    /**
     * A tire is about to change. Call before the write, so a renamed or
     * deleted tire's old address is known.
     *
     * @param string $tire_id Tire identifier.
     */
    public static function tire( $tire_id ) {
        $tire_id = (string) $tire_id;
        if ( ! isset( self::$tires[ $tire_id ] ) ) {
            $tire = RTG_Database::get_tire( $tire_id );
            self::$tires[ $tire_id ] = (string) ( $tire['slug'] ?? '' );
        }
        self::queue();
    }

    /**
     * A wheel changed: the guide lists it, and the tires in its sizes say
     * what they fit.
     *
     * @param array|null $wheel Wheel row or data (stock_size, alt_sizes).
     */
    public static function wheel( $wheel ) {
        $sizes = explode( ',', ( $wheel['stock_size'] ?? '' ) . ',' . ( $wheel['alt_sizes'] ?? '' ) );
        foreach ( array_filter( array_map( 'trim', $sizes ) ) as $size ) {
            self::$sizes[ $size ] = true;
        }
        self::queue();
    }

    private static function queue() {
        if ( ! self::$queued ) {
            self::$queued = true;
            add_action( 'shutdown', array( __CLASS__, 'purge' ) );
        }
    }

    /**
     * The pages waiting to be refreshed.
     *
     * @return string[]
     */
    public static function urls() {
        if ( ! self::$queued ) {
            return array();
        }
        $settings = get_option( 'rtg_settings', array() );
        $urls     = array(
            RTG_Tire_Page::guide_url(),
            home_url( '/' . sanitize_title( $settings['compare_slug'] ?? 'tire-compare' ) . '/' ),
        );
        $slugs = array_merge(
            array_values( self::$tires ),
            RTG_Database::get_tire_slugs( array_map( 'strval', array_keys( self::$tires ) ), array_map( 'strval', array_keys( self::$sizes ) ) )
        );
        foreach ( array_unique( array_filter( $slugs ) ) as $slug ) {
            $urls[] = RTG_Tire_Page::tire_url( $slug );
        }
        return $urls;
    }

    /** Forget everything queued. */
    public static function reset() {
        self::$tires  = array();
        self::$sizes  = array();
        self::$queued = false;
        remove_action( 'shutdown', array( __CLASS__, 'purge' ) );
    }

    /**
     * Hand the pages to the Cloudflare plugin. It purges by post, so the
     * guide's page is the post and a filter swaps in the list.
     */
    public static function purge() {
        $urls = self::urls();
        self::reset();
        if ( ! $urls || ! class_exists( '\Cloudflare\APO\WordPress\Hooks' ) ) {
            return;
        }
        $post_id = url_to_postid( $urls[0] );
        if ( ! $post_id ) {
            return;
        }
        $swap = function () use ( $urls ) {
            return $urls;
        };
        add_filter( 'cloudflare_purge_by_url', $swap, PHP_INT_MAX );
        try {
            $hooks = new \Cloudflare\APO\WordPress\Hooks();
            $hooks->purgeCacheByRelevantURLs( $post_id );
        } catch ( \Throwable $e ) {
            // The save already happened. A page that refreshes late is not
            // worth an error on it.
            error_log( 'Rivian Tire Guide: Cloudflare purge failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
        remove_filter( 'cloudflare_purge_by_url', $swap, PHP_INT_MAX );
    }
}
