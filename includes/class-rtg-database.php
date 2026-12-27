<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class RTG_Database {

    private static function tires_table() {
        global $wpdb;
        return $wpdb->prefix . 'rtg_tires';
    }

    /**
     * Public accessor for the tires table name (for use in AJAX queries).
     */
    public static function tires_table_public() {
        return self::tires_table();
    }

    private static function saved_tires_table() {
        global $wpdb;
        return $wpdb->prefix . 'rtg_saved_tires';
    }

    private static function ratings_table() {
        global $wpdb;
        return $wpdb->prefix . 'rtg_ratings';
    }

    private static $cache_key = 'rtg_all_tires';
    private static $dashboard_cache_key = 'rtg_dashboard_stats';

    /** Transient holding get_review_status_counts(), read on every admin screen. */
    const REVIEW_COUNTS_CACHE = 'rtg_review_status_counts';

    /**
     * Flush the tire data cache.
     */
    public static function flush_cache() {
        delete_transient( self::$cache_key );
        delete_transient( self::$dashboard_cache_key );

        // The REST /feed payload is built from the same tire data.
        delete_transient( 'rtg_feed_cache' );

        // The discovery queue is keyed against the guide: a guide write means
        // the throttled reconcile pass runs fresh on the next queue view.
        delete_transient( 'rtg_discovery_reconciled' );

        // The candidate match table is computed against the guide, so a guide
        // write invalidates its request-level memo too.
        if ( class_exists( 'RTG_Candidates' ) ) {
            RTG_Candidates::forget_matched_by_tire();
        }
    }

    /**
     * Validate a tire_id string against the canonical format.
     * Extracted from 15+ duplicate callsites so the rule lives in one place.
     *
     * @param mixed $tire_id Raw input.
     * @return bool True when the value is a safe tire_id.
     */
    public static function validate_tire_id( $tire_id ) {
        if ( ! is_string( $tire_id ) ) {
            return false;
        }
        return (bool) preg_match( '/^[a-zA-Z0-9\-_]+$/', $tire_id ) && strlen( $tire_id ) <= 50;
    }

    // --- Tire slugs (individual tire pages) ---

    /**
     * The slugs of these tires and of every tire in these sizes.
     *
     * @param string[] $tire_ids Tire identifiers.
     * @param string[] $sizes    Tire sizes.
     * @return string[]
     */
    public static function get_tire_slugs( $tire_ids, $sizes ) {
        global $wpdb;
        $table = self::tires_table();
        $slugs = array();
        foreach ( array( 'tire_id' => $tire_ids, 'size' => $sizes ) as $column => $values ) {
            if ( $values ) {
                $in = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table and column are ours, $in is placeholders.
                $slugs = array_merge( $slugs, $wpdb->get_col( $wpdb->prepare( "SELECT slug FROM {$table} WHERE {$column} IN ({$in})", ...$values ) ) );
            }
        }
        return $slugs;
    }

    /**
     * Build a URL slug base from a tire's brand, model, and size.
     * Deterministic; uniqueness is enforced separately by sync_tire_slug().
     *
     * @return string Sanitized slug base (may be empty for blank inputs).
     */
    public static function generate_tire_slug( $brand, $model, $size ) {
        return sanitize_title( trim( "$brand $model $size" ) );
    }

    /**
     * Compute and persist a unique slug for a tire. Called after insert/update.
     *
     * Collisions (a different tire sharing the same brand+model+size) get the
     * tire_id appended, so every tire resolves to exactly one canonical URL.
     *
     * @param string $tire_id Tire identifier.
     * @return string The slug that was stored (empty string if the tire is missing).
     */
    public static function sync_tire_slug( $tire_id ) {
        global $wpdb;
        $table = self::tires_table();

        $tire = self::get_tire( $tire_id );
        if ( ! $tire ) {
            return '';
        }

        $base = self::generate_tire_slug( $tire['brand'], $tire['model'], $tire['size'] );
        if ( '' === $base ) {
            // Nothing to slugify — fall back to the tire_id.
            $base = sanitize_title( $tire_id );
        }

        $slug     = $base;
        $conflict = $wpdb->get_var( $wpdb->prepare(
            "SELECT tire_id FROM {$table} WHERE slug = %s AND tire_id != %s LIMIT 1",
            $slug,
            $tire_id
        ) );
        if ( $conflict ) {
            $slug = $base . '-' . sanitize_title( $tire_id );
        }

        $old_slug = isset( $tire['slug'] ) ? (string) $tire['slug'] : '';
        if ( $old_slug !== $slug ) {
            $wpdb->update( $table, array( 'slug' => $slug ), array( 'tire_id' => $tire_id ), array( '%s' ), array( '%s' ) );

            // Remember the old slug so previously indexed/shared URLs 301 to
            // the new one instead of 404ing (see RTG_Tire_Page::maybe_render).
            if ( '' !== $old_slug ) {
                self::remember_slug_redirect( $old_slug, $tire_id );
            }

            self::flush_cache();
        }

        return $slug;
    }

    /**
     * Record an old slug → tire_id mapping for 301 redirects after renames.
     * Stored in an option, newest last, capped so it can't grow unbounded.
     *
     * @param string $old_slug Previous slug.
     * @param string $tire_id  Tire identifier it should resolve to.
     */
    private static function remember_slug_redirect( $old_slug, $tire_id ) {
        $map = get_option( 'rtg_slug_redirects', array() );
        if ( ! is_array( $map ) ) {
            $map = array();
        }

        // Re-inserting moves the entry to the end (freshest).
        unset( $map[ $old_slug ] );
        $map[ $old_slug ] = $tire_id;

        $cap = 500;
        if ( count( $map ) > $cap ) {
            $map = array_slice( $map, -$cap, null, true );
        }

        update_option( 'rtg_slug_redirects', $map, false );
    }

    /**
     * Apply an admin-chosen slug to a tire (manual override of the generated
     * one). Enforces uniqueness (tire_id suffix on conflict) and records a
     * 301 redirect from the previous slug.
     *
     * @param string $tire_id   Tire identifier.
     * @param string $requested Desired slug (will be sanitized).
     * @return string The slug actually stored ('' if the tire is missing).
     */
    public static function set_tire_slug( $tire_id, $requested ) {
        global $wpdb;
        $table = self::tires_table();

        $tire = self::get_tire( $tire_id );
        if ( ! $tire ) {
            return '';
        }

        RTG_Page_Cache::tire( $tire_id );
        $slug    = sanitize_title( $requested );
        $current = (string) ( $tire['slug'] ?? '' );
        if ( '' === $slug || $slug === $current ) {
            return $current;
        }

        $conflict = $wpdb->get_var( $wpdb->prepare(
            "SELECT tire_id FROM {$table} WHERE slug = %s AND tire_id != %s LIMIT 1",
            $slug,
            $tire_id
        ) );
        if ( $conflict ) {
            $slug .= '-' . sanitize_title( $tire_id );
        }

        $wpdb->update( $table, array( 'slug' => $slug ), array( 'tire_id' => $tire_id ), array( '%s' ), array( '%s' ) );

        if ( '' !== $current ) {
            self::remember_slug_redirect( $current, $tire_id );
        }

        self::flush_cache();
        return $slug;
    }

    /**
     * Resolve a retired slug to its tire_id, if a redirect is recorded.
     *
     * @param string $slug Old slug from the URL.
     * @return string Tire ID or '' when unknown.
     */
    public static function lookup_slug_redirect( $slug ) {
        $map = get_option( 'rtg_slug_redirects', array() );
        return ( is_array( $map ) && isset( $map[ $slug ] ) ) ? (string) $map[ $slug ] : '';
    }

    /**
     * Get a single tire by its URL slug.
     *
     * @param string $slug Tire slug.
     * @return array|null Tire row as associative array, or null if not found.
     */
    public static function get_tire_by_slug( $slug ) {
        global $wpdb;
        $table = self::tires_table();
        return $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$table} WHERE slug = %s", $slug ),
            ARRAY_A
        );
    }

    /**
     * Backfill slugs for every tire. Used by migration 17.
     */
    public static function backfill_slugs() {
        global $wpdb;
        $table = self::tires_table();
        $ids   = $wpdb->get_col( "SELECT tire_id FROM {$table}" );
        foreach ( $ids as $tire_id ) {
            self::sync_tire_slug( $tire_id );
        }
        self::flush_cache();
    }

    // --- Tire CRUD ---

    /**
     * Get all tires, using transient cache for performance.
     *
     * @return array Array of tire rows (associative arrays).
     */
    public static function get_all_tires() {
        $cached = get_transient( self::$cache_key );
        if ( false !== $cached ) {
            return $cached;
        }

        global $wpdb;
        $table = self::tires_table();
        $result = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY sort_order ASC, id ASC", ARRAY_A );

        set_transient( self::$cache_key, $result, HOUR_IN_SECONDS );
        return $result;
    }

    /**
     * Latest approved review time per tire, for sitemap dates.
     *
     * @return array tire_id => 'Y-m-d H:i:s'.
     */
    public static function get_latest_review_times() {
        global $wpdb;
        $table = self::ratings_table();
        $rows  = $wpdb->get_results(
            "SELECT tire_id, MAX(updated_at) AS latest FROM {$table} WHERE review_status = 'approved' GROUP BY tire_id",
            ARRAY_A
        );
        $out = array();
        foreach ( (array) $rows as $row ) {
            $out[ $row['tire_id'] ] = $row['latest'];
        }
        return $out;
    }

    /**
     * Whether a tire row is marked discontinued.
     *
     * A discontinued tire keeps its page and its Roamer data, but nothing
     * that buys, prices or recommends it should touch it.
     *
     * @param array $tire Tire row.
     * @return bool
     */
    public static function is_discontinued( $tire ) {
        return ! empty( $tire['discontinued'] );
    }

    /**
     * Fetch all tires with aggregated rating data in a single query.
     * Avoids the N+1 pattern of calling get_all_tires() + get_tire_ratings() separately.
     *
     * Each returned row contains the tire columns plus:
     *   - rating_average (float|null)
     *   - rating_count   (int)
     *
     * @return array[] Tire rows with appended rating columns.
     */
    public static function get_tires_with_ratings() {
        global $wpdb;
        $tires_table   = self::tires_table();
        $ratings_table = self::ratings_table();

        $sql = "
            SELECT t.*,
                   ROUND(AVG(r.rating), 2) AS rating_average,
                   COUNT(r.id)             AS rating_count
            FROM {$tires_table} t
            LEFT JOIN {$ratings_table} r ON r.tire_id = t.tire_id
            GROUP BY t.id
            ORDER BY t.sort_order ASC, t.id ASC
        ";

        return $wpdb->get_results( $sql, ARRAY_A );
    }

    /**
     * Convert one tire row (associative) into the numerically-indexed frontend
     * row format. Single source of truth: every producer of frontend rows must
     * use this so the column layout can't drift between code paths — the JS
     * reads fixed indexes up to row[29] (retailer label).
     *
     * Indexes 27 and 28 (price_synced_at, updated_at) feed the "price as of"
     * hint; the later of the two is when the price was last touched. Index
     * 29 is the retailer's display name for the "View at …" button, resolved
     * here so the one hostname map lives in PHP. Indexes 30 to 33 are the
     * linked retailer's stock (status, when it was checked) and the other
     * retailer's in-stock tracked listing (name, URL) from RTG_Stock_Sync.
     * Index 34 is '1' for a discontinued tire, 35 the tire_id that replaced it.
     *
     * @param array $tire Tire row as associative array.
     * @return array Numerically-indexed frontend row (36 elements).
     */
    public static function to_frontend_row( $tire ) {
        return array(
            (string) $tire['tire_id'],
            (string) $tire['size'],
            (string) $tire['diameter'],
            (string) $tire['brand'],
            (string) $tire['model'],
            (string) $tire['category'],
            (string) $tire['price'],
            (string) $tire['mileage_warranty'],
            (string) $tire['weight_lb'],
            (string) $tire['three_pms'],
            (string) $tire['tread'],
            (string) $tire['load_index'],
            (string) $tire['max_load_lb'],
            (string) $tire['load_range'],
            (string) $tire['speed_rating'],
            (string) $tire['psi'],
            (string) $tire['utqg'],
            (string) $tire['tags'],
            (string) $tire['link'],
            (string) $tire['image'],
            (string) $tire['review_link'],
            (string) $tire['created_at'],
            (string) $tire['roamer_efficiency'],
            (string) $tire['roamer_total_km'],
            (string) $tire['roamer_vehicle_count'],
            (string) ( $tire['roamer_vehicle_breakdown'] ?? '' ),
            (string) ( $tire['slug'] ?? '' ),
            (string) ( $tire['price_synced_at'] ?? '' ),
            (string) ( $tire['updated_at'] ?? '' ),
            RTG_Retailer::label( $tire ),
            (string) ( $tire['stock_status'] ?? '' ),
            (string) ( $tire['stock_checked_at'] ?? '' ),
            (string) ( $tire['stock_alt_retailer'] ?? '' ),
            (string) ( $tire['stock_alt_link'] ?? '' ),
            empty( $tire['discontinued'] ) ? '' : '1',
            (string) ( $tire['replaced_by'] ?? '' ),
        );
    }

    /**
     * Returns tires as a numerically-indexed array of arrays matching the CSV column order.
     * This is the format the frontend JS expects (same as PapaParse output).
     */
    public static function get_tires_as_array() {
        return array_map( array( __CLASS__, 'to_frontend_row' ), self::get_all_tires() );
    }

    /**
     * Fetch multiple tires by their tire_id values and return them in frontend array format.
     *
     * @param array $tire_ids Array of tire_id strings.
     * @return array Array of tire rows in the same format as get_tires_as_array().
     */
    public static function get_tires_by_ids( $tire_ids ) {
        if ( empty( $tire_ids ) ) {
            return array();
        }

        global $wpdb;
        $table = self::tires_table();

        // Sanitize and build placeholders.
        $clean_ids    = array();
        $placeholders = array();
        foreach ( $tire_ids as $id ) {
            $clean = sanitize_text_field( $id );
            if ( self::validate_tire_id( $clean ) ) {
                $clean_ids[]    = $clean;
                $placeholders[] = '%s';
            }
        }

        if ( empty( $clean_ids ) ) {
            return array();
        }

        $placeholder_sql = implode( ',', $placeholders );
        $sql = $wpdb->prepare(
            "SELECT * FROM {$table} WHERE tire_id IN ({$placeholder_sql})",
            ...$clean_ids
        );
        $rows = $wpdb->get_results( $sql, ARRAY_A );

        return array_map( array( __CLASS__, 'to_frontend_row' ), $rows );
    }

    /**
     * The other sizes this model comes in.
     *
     * Same brand and model (case-insensitive), any other size, smallest rim
     * first. A visitor who landed on the 20" page from a search may drive
     * the 22" wheel.
     *
     * @param array $tire  The tire whose siblings are wanted.
     * @param int   $limit Cap on rows.
     * @return array[] Tire rows (associative), never including $tire itself.
     */
    public static function get_other_sizes( $tire, $limit = 8 ) {
        global $wpdb;
        $table = self::tires_table();

        $brand = trim( (string) ( $tire['brand'] ?? '' ) );
        $model = trim( (string) ( $tire['model'] ?? '' ) );
        if ( '' === $brand || '' === $model ) {
            return array();
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table}
                 WHERE LOWER(brand) = LOWER(%s) AND LOWER(model) = LOWER(%s) AND tire_id != %s
                 ORDER BY diameter ASC, size ASC
                 LIMIT %d",
                $brand,
                $model,
                (string) ( $tire['tire_id'] ?? '' ),
                max( 1, (int) $limit )
            ),
            ARRAY_A
        );

        return is_array( $rows ) ? $rows : array();
    }

    /**
     * Other tires in this size, best real-world efficiency first.
     *
     * Same category when enough of them exist — an all-terrain shopper wants
     * all-terrains — otherwise anything in the size, so the block never
     * stands empty on a page whose size has neighbours.
     *
     * @param array $tire  The tire being viewed.
     * @param int   $limit Cap on rows.
     * @return array[] Tire rows (associative), never including $tire itself.
     */
    public static function get_similar_tires( $tire, $limit = 6 ) {
        global $wpdb;
        $table = self::tires_table();

        $size = trim( (string) ( $tire['size'] ?? '' ) );
        if ( '' === $size ) {
            return array();
        }

        $tire_id  = (string) ( $tire['tire_id'] ?? '' );
        $category = trim( (string) ( $tire['category'] ?? '' ) );
        $limit    = max( 1, (int) $limit );
        // Alternatives to buy, so discontinued tires are left out.
        $order    = 'ORDER BY (roamer_efficiency > 0) DESC, roamer_efficiency DESC, (price > 0) DESC, price ASC, id ASC';

        $rows = array();
        if ( '' !== $category ) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE size = %s AND category = %s AND tire_id != %s AND discontinued = 0 {$order} LIMIT %d",
                    $size,
                    $category,
                    $tire_id,
                    $limit
                ),
                ARRAY_A
            );
        }

        // Fewer than three of its own kind: widen to the whole size.
        if ( count( (array) $rows ) < 3 ) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE size = %s AND tire_id != %s AND discontinued = 0 {$order} LIMIT %d",
                    $size,
                    $tire_id,
                    $limit
                ),
                ARRAY_A
            );
        }

        return is_array( $rows ) ? $rows : array();
    }

    /**
     * Get a single tire by its string tire_id.
     *
     * @param string $tire_id Tire identifier (e.g. 'tire001').
     * @return array|null Tire row as associative array, or null if not found.
     */
    public static function get_tire( $tire_id ) {
        global $wpdb;
        $table = self::tires_table();
        return $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$table} WHERE tire_id = %s", $tire_id ),
            ARRAY_A
        );
    }

    /**
     * Get a single tire by its numeric auto-increment ID.
     *
     * @param int $id Database row ID.
     * @return array|null Tire row as associative array, or null if not found.
     */
    public static function get_tire_by_id( $id ) {
        global $wpdb;
        $table = self::tires_table();
        return $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ),
            ARRAY_A
        );
    }

    /**
     * The wpdb placeholder for a tires-table column.
     *
     * The one place the numeric columns are named, used by insert and update
     * alike so the two can never disagree about a column's type.
     *
     * @param string $column Column name.
     * @return string '%f', '%d' or '%s'.
     */
    private static function column_format( $column ) {
        switch ( $column ) {
            case 'price':
            case 'weight_lb':
            case 'roamer_efficiency':
            case 'roamer_total_km':
                return '%f';
            case 'mileage_warranty':
            case 'max_load_lb':
            case 'sort_order':
            case 'roamer_vehicle_count':
            case 'discontinued':
                return '%d';
            default:
                return '%s';
        }
    }

    /**
     * Insert a new tire into the database.
     *
     * @param array $data Tire data (keys match column names). Missing keys use defaults.
     * @return int|false The new row ID on success, or false on failure.
     */
    public static function insert_tire( $data ) {
        global $wpdb;
        $table = self::tires_table();

        $defaults = array(
            'tire_id'          => '',
            'size'             => '',
            'diameter'         => '',
            'brand'            => '',
            'model'            => '',
            'model_aliases'    => '',
            'category'         => '',
            'price'            => 0,
            'mileage_warranty' => 0,
            'weight_lb'        => 0,
            'three_pms'        => 'No',
            'tread'            => '',
            'load_index'       => '',
            'max_load_lb'      => 0,
            'load_range'       => '',
            'speed_rating'     => '',
            'psi'              => '',
            'utqg'             => '',
            'tags'             => '',
            'link'             => '',
            'image'            => '',
            'bundle_link'          => '',
            'review_link'          => '',
            'roamer_tire_id'            => '',
            'roamer_efficiency'         => 0,
            'roamer_total_km'           => 0,
            'roamer_vehicle_count'      => 0,
            'roamer_vehicle_breakdown'  => '',
            'roamer_synced_at'          => null,
            'sort_order'           => 0,
        );

        $data = wp_parse_args( $data, $defaults );

        // Formats keyed by column, not by position. A positional list has to
        // be kept in step with the defaults above by hand, and when two
        // columns left in 2.6.0 the list was not: every format after them
        // shifted by two, so bundle_link was written through %d as "0".
        $formats = array();
        foreach ( array_keys( $data ) as $key ) {
            $formats[] = self::column_format( $key );
        }

        $result = $wpdb->insert( $table, $data, $formats );
        if ( $result !== false ) {
            self::sync_tire_slug( $data['tire_id'] );
            self::flush_cache();
            RTG_Page_Cache::tire( $data['tire_id'] );
            return $wpdb->insert_id;
        }
        return false;
    }

    /**
     * Update an existing tire by its string tire_id.
     *
     * @param string $tire_id Tire identifier.
     * @param array  $data    Associative array of columns to update.
     * @param bool   $flush   Flush the tire cache afterwards. A sync writing
     *                        many tires passes false and flushes once at the
     *                        end — per-tire flushing left the next visitor
     *                        with a cold cache after every price run.
     * @return int|false Number of rows updated, or false on error.
     */
    public static function update_tire( $tire_id, $data, $flush = true ) {
        global $wpdb;
        $table = self::tires_table();

        RTG_Page_Cache::tire( $tire_id );

        // Remove fields that shouldn't be updated directly.
        unset( $data['id'], $data['created_at'], $data['updated_at'] );

        // The slug is regenerated only when an identifying field actually
        // changes. Re-syncing whenever one was merely *present* meant every
        // form save and every CSV update (both always carry brand, model
        // and size) silently replaced a hand-set slug with the generated
        // one and recorded a redirect for it.
        $resync_slug = false;
        if ( isset( $data['brand'] ) || isset( $data['model'] ) || isset( $data['size'] ) ) {
            $before = self::get_tire( $tire_id );
            if ( ! $before || '' === (string) ( $before['slug'] ?? '' ) ) {
                $resync_slug = true;
            } else {
                foreach ( array( 'brand', 'model', 'size' ) as $identity ) {
                    if ( isset( $data[ $identity ] ) && (string) $data[ $identity ] !== (string) $before[ $identity ] ) {
                        $resync_slug = true;
                        break;
                    }
                }
            }
        }

        $formats = array();
        foreach ( array_keys( $data ) as $key ) {
            $formats[] = self::column_format( $key );
        }

        $result = $wpdb->update( $table, $data, array( 'tire_id' => $tire_id ), $formats, array( '%s' ) );

        // Keep the URL slug in sync when identifying fields change.
        if ( $resync_slug ) {
            self::sync_tire_slug( $tire_id );
        }

        if ( $flush ) {
            self::flush_cache();
        }
        return $result;
    }

    /**
     * Write Roamer feed columns without touching updated_at.
     *
     * Feed data isn't an edit: `updated_at = updated_at` holds the column
     * where it was (its ON UPDATE CURRENT_TIMESTAMP would otherwise fire),
     * so "recently updated" ordering and the stale-price report keep
     * tracking human changes instead of the five-minute sync.
     *
     * Does NOT flush the tire cache — a sync writing many tires flushes
     * once at the end; a caller writing one tire flushes itself.
     *
     * @param string $tire_id Tire identifier.
     * @param array  $data    Roamer columns to write (others are ignored).
     *                        A null value writes SQL NULL.
     * @return int|false Rows updated, or false on error.
     */
    public static function update_roamer_data( $tire_id, $data ) {
        global $wpdb;
        $table = self::tires_table();

        $allowed = array(
            'roamer_tire_id'           => '%s',
            'roamer_efficiency'        => '%f',
            'roamer_total_km'          => '%f',
            'roamer_vehicle_count'     => '%d',
            'roamer_vehicle_breakdown' => '%s',
            'roamer_synced_at'         => '%s',
        );

        $sets   = array();
        $values = array();
        foreach ( $allowed as $col => $format ) {
            if ( ! array_key_exists( $col, $data ) ) {
                continue;
            }
            if ( null === $data[ $col ] ) {
                $sets[] = "{$col} = NULL";
            } else {
                $sets[]   = "{$col} = {$format}";
                $values[] = $data[ $col ];
            }
        }

        if ( empty( $sets ) ) {
            return 0;
        }

        $sets[]   = 'updated_at = updated_at';
        $values[] = $tire_id;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column names and formats come from the $allowed whitelist above.
        return $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE tire_id = %s', ...$values ) );
    }

    /**
     * Write the stock columns RTG_Stock_Sync keeps on a tire.
     *
     * Its own whitelist, like update_roamer_data(): a nightly stock check is
     * not an edit, so updated_at is held where it was and a hand-typed
     * price does not start looking freshly reviewed every morning. Does not
     * flush the tire cache; the sync flushes once after its loop.
     *
     * @param string $tire_id Tire identifier.
     * @param array  $data    Stock columns to write (others are ignored).
     *                        A null value writes SQL NULL.
     * @return int|false Rows updated, or false on error.
     */
    public static function update_stock_data( $tire_id, $data ) {
        global $wpdb;
        $table = self::tires_table();

        $allowed = array(
            'stock_status'       => '%s',
            'stock_checked_at'   => '%s',
            'stock_alt_retailer' => '%s',
            'stock_alt_link'     => '%s',
        );

        $sets   = array();
        $values = array();
        foreach ( $allowed as $col => $format ) {
            if ( ! array_key_exists( $col, $data ) ) {
                continue;
            }
            if ( null === $data[ $col ] ) {
                $sets[] = "{$col} = NULL";
            } else {
                $sets[]   = "{$col} = {$format}";
                $values[] = $data[ $col ];
            }
        }

        if ( empty( $sets ) ) {
            return 0;
        }

        $sets[]   = 'updated_at = updated_at';
        $values[] = $tire_id;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column names and formats come from the $allowed whitelist above.
        return $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE tire_id = %s', ...$values ) );
    }

    /**
     * Record that the price sync found this tire's price already current.
     *
     * A confirmed price is as fresh as a changed one, but writing nothing
     * left it looking untouched, so tires the feed checks every day landed
     * on the monthly "prices to check" list. Not an edit: updated_at holds.
     * Does not flush; the sync flushes once after its loop.
     *
     * @param string $tire_id Tire identifier.
     * @param string $time    MySQL datetime of the check.
     * @return int|false Rows updated, or false on error.
     */
    public static function mark_price_synced( $tire_id, $time ) {
        global $wpdb;
        $table = self::tires_table();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from tires_table().
        return $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET price_synced_at = %s, updated_at = updated_at WHERE tire_id = %s", $time, $tire_id ) );
    }

    /**
     * Record that a person checked this tire's price and it has not changed.
     *
     * The table bumps updated_at only when a value changes, so saving the
     * same price would leave the tire on the list. This bumps it on purpose:
     * a person looked, which is what the list asks for.
     *
     * @param string $tire_id Tire identifier.
     * @return int|false Rows updated, or false on error.
     */
    public static function mark_price_checked( $tire_id ) {
        global $wpdb;
        $table = self::tires_table();
        RTG_Page_Cache::tire( $tire_id );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from tires_table().
        $result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET updated_at = CURRENT_TIMESTAMP WHERE tire_id = %s", $tire_id ) );
        self::flush_cache();
        return $result;
    }

    /**
     * Delete a tire and its associated ratings.
     *
     * @param string $tire_id Tire identifier.
     * @return int|false Number of rows deleted, or false on error.
     */
    public static function delete_tire( $tire_id ) {
        global $wpdb;
        $table = self::tires_table();
        $ratings = self::ratings_table();

        RTG_Page_Cache::tire( $tire_id );

        // Remove associated ratings first.
        $wpdb->delete( $ratings, array( 'tire_id' => $tire_id ), array( '%s' ) );

        $result = $wpdb->delete( $table, array( 'tire_id' => $tire_id ), array( '%s' ) );
        self::flush_cache();
        self::flush_review_counts();
        return $result;
    }

    /**
     * Bulk delete tires and their associated ratings.
     *
     * @param array $tire_ids Array of tire_id strings to delete.
     * @return int Number of tire rows deleted.
     */
    public static function delete_tires( $tire_ids ) {
        global $wpdb;
        $table = self::tires_table();
        $ratings = self::ratings_table();

        if ( empty( $tire_ids ) ) {
            return 0;
        }

        array_map( array( 'RTG_Page_Cache', 'tire' ), $tire_ids );
        $placeholders = implode( ', ', array_fill( 0, count( $tire_ids ), '%s' ) );

        // Remove associated ratings first.
        $wpdb->query(
            $wpdb->prepare( "DELETE FROM {$ratings} WHERE tire_id IN ({$placeholders})", ...$tire_ids )
        );

        $result = $wpdb->query(
            $wpdb->prepare( "DELETE FROM {$table} WHERE tire_id IN ({$placeholders})", ...$tire_ids )
        );
        self::flush_cache();
        self::flush_review_counts();
        return $result;
    }

    /**
     * Count tires matching an optional search term and admin filters.
     *
     * @param string $search        Free-text search (matches tire_id, brand, model, tags).
     * @param array  $admin_filters Optional filters: 'brand', 'size', 'category'.
     * @return int Number of matching tires.
     */
    public static function get_tire_count( $search = '', $admin_filters = array() ) {
        global $wpdb;
        $table = self::tires_table();

        $where  = array( '1=1' );
        $values = array();

        if ( ! empty( $search ) ) {
            $like     = '%' . $wpdb->esc_like( $search ) . '%';
            $where[]  = '( tire_id LIKE %s OR brand LIKE %s OR model LIKE %s OR tags LIKE %s )';
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
        }

        if ( ! empty( $admin_filters['brand'] ) ) {
            $where[]  = 'brand = %s';
            $values[] = $admin_filters['brand'];
        }

        if ( ! empty( $admin_filters['size'] ) ) {
            $where[]  = 'size = %s';
            $values[] = $admin_filters['size'];
        }

        if ( ! empty( $admin_filters['category'] ) ) {
            $where[]  = 'category = %s';
            $values[] = $admin_filters['category'];
        }

        $where_sql = implode( ' AND ', $where );

        if ( ! empty( $values ) ) {
            return (int) $wpdb->get_var(
                $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", ...$values )
            );
        }

        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}" );
    }

    /**
     * Search and paginate tires for the admin list table.
     *
     * @param string $search        Free-text search term.
     * @param int    $per_page      Results per page.
     * @param int    $page          Page number (1-based).
     * @param string $orderby       Column to sort by.
     * @param string $order         Sort direction: 'ASC' or 'DESC'.
     * @param array  $admin_filters Optional filters: 'brand', 'size', 'category'.
     * @return array Array of tire rows (associative arrays).
     */
    public static function search_tires( $search = '', $per_page = 20, $page = 1, $orderby = 'id', $order = 'ASC', $admin_filters = array() ) {
        global $wpdb;
        $table = self::tires_table();

        $allowed_orderby = array( 'id', 'tire_id', 'brand', 'model', 'size', 'category', 'price', 'mileage_warranty', 'weight_lb', 'load_index', 'slug' );
        if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
            $orderby = 'id';
        }
        $order = strtoupper( $order ) === 'DESC' ? 'DESC' : 'ASC';

        $offset = max( 0, ( $page - 1 ) * $per_page );

        $where  = array( '1=1' );
        $values = array();

        if ( ! empty( $search ) ) {
            $like     = '%' . $wpdb->esc_like( $search ) . '%';
            $where[]  = '( tire_id LIKE %s OR brand LIKE %s OR model LIKE %s OR tags LIKE %s )';
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
        }

        if ( ! empty( $admin_filters['brand'] ) ) {
            $where[]  = 'brand = %s';
            $values[] = $admin_filters['brand'];
        }

        if ( ! empty( $admin_filters['size'] ) ) {
            $where[]  = 'size = %s';
            $values[] = $admin_filters['size'];
        }

        if ( ! empty( $admin_filters['category'] ) ) {
            $where[]  = 'category = %s';
            $values[] = $admin_filters['category'];
        }

        $where_sql = implode( ' AND ', $where );
        $values[]  = $per_page;
        $values[]  = $offset;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
                ...$values
            ),
            ARRAY_A
        );
    }

    /**
     * Check whether a tire_id already exists in the database.
     *
     * @param string $tire_id    Tire identifier to check.
     * @param int    $exclude_id Optional numeric ID to exclude (for update uniqueness checks).
     * @return bool True if the tire_id exists.
     */
    public static function tire_id_exists( $tire_id, $exclude_id = 0 ) {
        global $wpdb;
        $table = self::tires_table();

        if ( $exclude_id > 0 ) {
            return (bool) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE tire_id = %s AND id != %d",
                    $tire_id,
                    $exclude_id
                )
            );
        }

        return (bool) $wpdb->get_var(
            $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE tire_id = %s", $tire_id )
        );
    }

    /**
     * Generate the next sequential tire_id (e.g. 'tire001', 'tire002').
     *
     * @return string Next available tire_id.
     */
    public static function get_next_tire_id() {
        global $wpdb;
        $table = self::tires_table();
        $max = $wpdb->get_var( "SELECT MAX(CAST(SUBSTRING(tire_id, 5) AS UNSIGNED)) FROM {$table} WHERE tire_id LIKE 'tire%'" );
        $next = $max ? (int) $max + 1 : 1;
        return sprintf( 'tire%03d', $next );
    }

    /**
     * Server-side filtered + paginated query for the frontend AJAX endpoint.
     *
     * @param array $filters {
     *     @type string $search   Free text search.
     *     @type string $size     Exact size match.
     *     @type string $brand    Exact brand match.
     *     @type string $category Exact category match.
     *     @type bool   $three_pms Filter to 3PMS-rated only.
     *     @type bool   $oem       Filter to OEM tags.
     *     @type bool   $discontinued Include discontinued tires.
     *     @type float  $price_max Max price.
     *     @type int    $warranty_min Min mileage warranty.
     * }
     * @param string $sort       Sort key.
     * @param int    $page       Page number (1-based).
     * @param int    $per_page   Results per page.
     * @return array { 'rows' => array[], 'total' => int }
     */
    /**
     * Build the WHERE clause and bound values for a filter set.
     * Split out of get_filtered_tires() so the query body stays readable.
     *
     * @param array $filters Filter map (see get_filtered_tires() docblock).
     * @return array [ string $where_sql, array $values ]
     */
    private static function build_filter_where_clause( $filters ) {
        global $wpdb;

        $where  = array( '1=1' );
        $values = array();

        if ( ! empty( $filters['tire_id'] ) ) {
            $where[]  = 'tire_id = %s';
            $values[] = $filters['tire_id'];
        }

        if ( ! empty( $filters['search'] ) ) {
            $like     = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
            $where[]  = '( brand LIKE %s OR model LIKE %s OR tire_id LIKE %s OR tags LIKE %s )';
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
        }

        if ( ! empty( $filters['vehicle'] ) ) {
            $vehicle_map   = self::get_vehicle_size_map();
            $vehicle_sizes = $vehicle_map[ $filters['vehicle'] ] ?? array();
            if ( ! empty( $vehicle_sizes ) ) {
                $placeholders = implode( ', ', array_fill( 0, count( $vehicle_sizes ), '%s' ) );
                $where[]      = "size IN ({$placeholders})";
                $values       = array_merge( $values, $vehicle_sizes );
            } else {
                $where[] = '1=0';
            }
        }

        if ( ! empty( $filters['size'] ) ) {
            $where[]  = 'size = %s';
            $values[] = $filters['size'];
        }

        if ( ! empty( $filters['brand'] ) ) {
            $where[]  = 'brand = %s';
            $values[] = $filters['brand'];
        }

        if ( ! empty( $filters['category'] ) ) {
            $where[]  = 'category = %s';
            $values[] = $filters['category'];
        }

        if ( ! empty( $filters['three_pms'] ) ) {
            $where[] = "LOWER(three_pms) = 'yes'";
        }

        if ( ! empty( $filters['oem'] ) ) {
            $where[] = "LOWER(tags) LIKE '%oem%'";
        }

        // Discontinued tires stay out of the list unless asked for, or
        // searched for by name, or opened directly by ID.
        if ( empty( $filters['discontinued'] ) && empty( $filters['search'] ) && empty( $filters['tire_id'] ) ) {
            $where[] = 'discontinued = 0';
        }

        // Any positive ceiling applies. The old `< 600` sentinel dated from
        // a fixed slider: once the slider learned to raise its ceiling to
        // cover the priciest tire, "under $700" arrived here and applied
        // nothing. A ceiling at or above every price is simply a no-op.
        if ( isset( $filters['price_max'] ) && floatval( $filters['price_max'] ) > 0 ) {
            $where[]  = 'price <= %f';
            $values[] = floatval( $filters['price_max'] );
        }

        if ( isset( $filters['warranty_min'] ) && $filters['warranty_min'] > 0 ) {
            $where[]  = 'mileage_warranty >= %d';
            $values[] = intval( $filters['warranty_min'] );
        }

        return array( implode( ' AND ', $where ), $values );
    }

    /**
     * Map a sort key to a SQL ORDER BY clause. Falls back to real-world efficiency.
     *
     * @param string $sort Sort key.
     * @return string ORDER BY clause (no "ORDER BY" prefix).
     */
    private static function build_filter_sort_clause( $sort ) {
        $sort_map = array(
            'price-asc'         => 'price ASC',
            'price-desc'        => 'price DESC',
            'warranty-desc'     => 'mileage_warranty DESC',
            'weight-asc'        => 'weight_lb ASC',
            'newest'            => 'created_at DESC',
            'roamer-efficiency' => 'roamer_efficiency DESC',
        );
        return $sort_map[ $sort ] ?? 'roamer_efficiency DESC';
    }

    public static function get_filtered_tires( $filters = array(), $sort = 'roamer-efficiency', $page = 1, $per_page = 12 ) {
        global $wpdb;
        $table = self::tires_table();

        list( $where_sql, $values ) = self::build_filter_where_clause( $filters );
        $order_sql                  = self::build_filter_sort_clause( $sort );

        // Count.
        $count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
        if ( ! empty( $values ) ) {
            $count_sql = $wpdb->prepare( $count_sql, ...$values );
        }
        $total = (int) $wpdb->get_var( $count_sql );

        // Data.
        $offset   = max( 0, ( $page - 1 ) * $per_page );
        $data_sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$order_sql} LIMIT %d OFFSET %d";
        $all_vals = array_merge( $values, array( $per_page, $offset ) );
        $rows     = $wpdb->get_results( $wpdb->prepare( $data_sql, ...$all_vals ), ARRAY_A );

        return array(
            'rows'  => array_map( array( __CLASS__, 'to_frontend_row' ), $rows ),
            'total' => $total,
        );
    }

    /**
     * Get distinct values for a column (for admin filter dropdowns).
     *
     * @param string $column Column name.
     * @return array Sorted list of distinct non-empty values.
     */
    public static function get_distinct_values( $column ) {
        global $wpdb;
        $table = self::tires_table();

        $allowed = array( 'brand', 'size', 'category', 'diameter', 'load_range', 'speed_rating' );
        if ( ! in_array( $column, $allowed, true ) ) {
            return array();
        }

        return $wpdb->get_col( "SELECT DISTINCT {$column} FROM {$table} WHERE {$column} != '' ORDER BY {$column} ASC" );
    }

    /**
     * Get all statistics for the admin dashboard.
     *
     * @return array Dashboard statistics.
     */
    public static function get_dashboard_stats() {
        $cached = get_transient( self::$dashboard_cache_key );
        if ( false !== $cached ) {
            return $cached;
        }

        global $wpdb;
        $tires_table   = self::tires_table();
        $ratings_table = self::ratings_table();

        $stats = array();

        // Core tire aggregates.
        $stats['core'] = $wpdb->get_row(
            "SELECT
                COUNT(*) as total_tires,
                ROUND(AVG(CASE WHEN price > 0 THEN price ELSE NULL END), 2) as avg_price,
                MIN(CASE WHEN price > 0 THEN price ELSE NULL END) as min_price,
                MAX(price) as max_price,
                MIN(CASE WHEN weight_lb > 0 THEN weight_lb ELSE NULL END) as min_weight,
                MAX(weight_lb) as max_weight,
                ROUND(AVG(CASE WHEN weight_lb > 0 THEN weight_lb ELSE NULL END), 1) as avg_weight,
                SUM(CASE WHEN image = '' OR image IS NULL THEN 1 ELSE 0 END) as missing_images,
                SUM(CASE WHEN ( link = '' OR link IS NULL ) AND discontinued = 0 THEN 1 ELSE 0 END) as missing_links,
                SUM(CASE WHEN roamer_tire_id != '' AND roamer_tire_id IS NOT NULL THEN 1 ELSE 0 END) as roamer_linked,
                ROUND(AVG(CASE WHEN roamer_efficiency > 0 THEN roamer_efficiency ELSE NULL END), 2) as avg_roamer_efficiency,
                MAX(CASE WHEN roamer_efficiency > 0 THEN roamer_efficiency ELSE NULL END) as max_roamer_efficiency,
                MIN(CASE WHEN roamer_efficiency > 0 THEN roamer_efficiency ELSE NULL END) as min_roamer_efficiency,
                SUM(roamer_total_km) as total_roamer_km,
                SUM(roamer_vehicle_count) as total_roamer_vehicles
            FROM {$tires_table}",
            ARRAY_A
        );

        // Tires by category.
        $stats['by_category'] = $wpdb->get_results(
            "SELECT category, COUNT(*) as count
             FROM {$tires_table}
             WHERE category != ''
             GROUP BY category
             ORDER BY count DESC",
            ARRAY_A
        );

        // Tires by brand (top 10).
        $stats['by_brand'] = $wpdb->get_results(
            "SELECT brand, COUNT(*) as count
             FROM {$tires_table}
             WHERE brand != ''
             GROUP BY brand
             ORDER BY count DESC
             LIMIT 10",
            ARRAY_A
        );

        // Tires by size.
        $stats['by_size'] = $wpdb->get_results(
            "SELECT size, COUNT(*) as count
             FROM {$tires_table}
             WHERE size != ''
             GROUP BY size
             ORDER BY count DESC",
            ARRAY_A
        );

        // Ratings summary.
        $stats['ratings'] = $wpdb->get_row(
            "SELECT COUNT(*) as total_ratings,
                    ROUND(AVG(rating), 1) as avg_rating
             FROM {$ratings_table}",
            ARRAY_A
        );

        // Top rated tires (top 5 by average rating, min 1 rating).
        $stats['top_rated'] = $wpdb->get_results(
            "SELECT t.tire_id, t.brand, t.model, t.size, t.image,
                    ROUND(AVG(r.rating), 1) as avg_rating,
                    COUNT(r.id) as rating_count
             FROM {$ratings_table} r
             INNER JOIN {$tires_table} t ON r.tire_id = t.tire_id
             GROUP BY r.tire_id
             HAVING rating_count >= 1
             ORDER BY avg_rating DESC, rating_count DESC
             LIMIT 5",
            ARRAY_A
        );

        // Most reviewed tires (top 5 by approved review count).
        $stats['most_reviewed'] = $wpdb->get_results(
            "SELECT t.tire_id, t.brand, t.model, t.image,
                    COUNT(r.id) as review_count,
                    ROUND(AVG(r.rating), 1) as avg_rating
             FROM {$ratings_table} r
             INNER JOIN {$tires_table} t ON r.tire_id = t.tire_id
             WHERE r.review_text != '' AND r.review_status = 'approved'
             GROUP BY r.tire_id
             ORDER BY review_count DESC
             LIMIT 5",
            ARRAY_A
        );

        // Pending reviews count.
        $stats['pending_reviews'] = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$ratings_table}
             WHERE review_text != '' AND review_status = 'pending'"
        );

        // Recently added tires (last 5).
        $stats['recent_tires'] = $wpdb->get_results(
            "SELECT tire_id, brand, model, category, image, created_at
             FROM {$tires_table}
             ORDER BY created_at DESC
             LIMIT 5",
            ARRAY_A
        );

        // Top real-world efficient tires (by Roamer mi/kWh, top 5).
        $stats['top_roamer'] = $wpdb->get_results(
            "SELECT tire_id, brand, model, size, image,
                    roamer_efficiency, roamer_total_km, roamer_vehicle_count
             FROM {$tires_table}
             WHERE roamer_efficiency > 0
             ORDER BY roamer_efficiency DESC
             LIMIT 5",
            ARRAY_A
        );

        // Affiliate link coverage.
        $affiliate_domains = RTG_Admin::get_affiliate_domains();
        if ( ! empty( $affiliate_domains ) ) {
            $like_clauses = array();
            $values       = array();
            foreach ( $affiliate_domains as $domain ) {
                $like_clauses[] = 'link LIKE %s';
                $values[]       = '%' . $wpdb->esc_like( $domain ) . '%';
            }
            $where = implode( ' OR ', $like_clauses );
            $stats['affiliate_count'] = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$tires_table} WHERE {$where}",
                    ...$values
                )
            );
        } else {
            $stats['affiliate_count'] = 0;
        }

        // Cache for 5 minutes. Invalidated via flush_cache() on tire/rating writes.
        set_transient( self::$dashboard_cache_key, $stats, 5 * MINUTE_IN_SECONDS );

        return $stats;
    }

    /**
     * Get all unique tags used across tires.
     *
     * @return array Sorted list of unique tag strings.
     */
    public static function get_all_tags() {
        global $wpdb;
        $table = self::tires_table();
        $rows = $wpdb->get_col( "SELECT DISTINCT tags FROM {$table} WHERE tags != ''" );

        $tags = array();
        foreach ( $rows as $tag_string ) {
            $parts = array_map( 'trim', explode( ',', $tag_string ) );
            foreach ( $parts as $part ) {
                if ( $part !== '' ) {
                    $tags[ $part ] = true;
                }
            }
        }

        $result = array_keys( $tags );
        sort( $result );
        return $result;
    }

    // --- Ratings ---

    /**
     * Get aggregate rating data (average, count, review_count) for multiple tires.
     *
     * @param array $tire_ids Array of tire_id strings.
     * @return array Associative array keyed by tire_id, each with 'average', 'count', 'review_count'.
     */
    public static function get_tire_ratings( $tire_ids ) {
        global $wpdb;
        $table = self::ratings_table();

        if ( empty( $tire_ids ) ) {
            return array();
        }

        $placeholders = implode( ', ', array_fill( 0, count( $tire_ids ), '%s' ) );
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT tire_id, AVG(rating) as average, COUNT(*) as count, SUM(CASE WHEN review_status = 'approved' THEN 1 ELSE 0 END) as review_count FROM {$table} WHERE tire_id IN ({$placeholders}) GROUP BY tire_id",
                ...$tire_ids
            ),
            ARRAY_A
        );

        $ratings = array();
        foreach ( $results as $row ) {
            $ratings[ $row['tire_id'] ] = array(
                'average'      => round( (float) $row['average'], 1 ),
                'count'        => (int) $row['count'],
                'review_count' => (int) $row['review_count'],
            );
        }

        return $ratings;
    }

    /**
     * Get a specific user's ratings for multiple tires.
     *
     * @param array $tire_ids Array of tire_id strings.
     * @param int   $user_id  WordPress user ID.
     * @return array Associative array keyed by tire_id, each with 'rating', 'review_title', 'review_text'.
     */
    public static function get_user_ratings( $tire_ids, $user_id ) {
        global $wpdb;
        $table = self::ratings_table();

        if ( empty( $tire_ids ) || ! $user_id ) {
            return array();
        }

        $placeholders = implode( ', ', array_fill( 0, count( $tire_ids ), '%s' ) );
        $args = array_merge( $tire_ids, array( $user_id ) );

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT tire_id, rating, review_title, review_text, review_status, created_at, " . self::review_detail_columns() . " FROM {$table} WHERE tire_id IN ({$placeholders}) AND user_id = %d",
                ...$args
            ),
            ARRAY_A
        );

        $ratings = array();
        foreach ( $results as $row ) {
            $entry = array(
                'rating'        => (int) $row['rating'],
                'review_title'  => $row['review_title'],
                'review_text'   => $row['review_text'],
                'review_status' => $row['review_status'],
                'created_at'    => $row['created_at'],
                'vehicle'       => (string) $row['vehicle'],
                'miles'         => (int) $row['miles'],
                'is_owner'      => (int) $row['is_owner'],
            );
            foreach ( self::REVIEW_AXES as $axis ) {
                $entry[ 'rating_' . $axis ] = null === $row[ 'rating_' . $axis ] ? null : (int) $row[ 'rating_' . $axis ];
            }
            $ratings[ $row['tire_id'] ] = $entry;
        }

        return $ratings;
    }

    /**
     * Get summary statistics for all reviews.
     *
     * @return array { 'total' => int, 'tires_rated' => int, 'unique_users' => int, 'avg_rating' => float }
     */
    public static function get_review_summary() {
        global $wpdb;
        $table = self::ratings_table();

        return $wpdb->get_row(
            "SELECT COUNT(*) as total, COUNT(DISTINCT tire_id) as tires_rated, COUNT(DISTINCT user_id) as unique_users, ROUND(AVG(rating), 1) as avg_rating FROM {$table}",
            ARRAY_A
        );
    }

    /**
     * Delete a single rating by its numeric ID (admin use).
     *
     * @param int $id Rating row ID.
     * @return int|false Number of rows deleted, or false on error.
     */
    public static function delete_rating( $id ) {
        global $wpdb;
        $table = self::ratings_table();
        $result = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
        self::flush_review_counts();
        return $result;
    }

    /**
     * Delete a user's own rating for a specific tire.
     *
     * Only deletes if the rating belongs to the given user_id.
     *
     * @param string $tire_id Tire identifier.
     * @param int    $user_id WordPress user ID.
     * @return int|false Number of rows deleted, or false on failure.
     */
    public static function delete_user_rating( $tire_id, $user_id ) {
        global $wpdb;
        $table = self::ratings_table();
        $result = $wpdb->delete(
            $table,
            array( 'tire_id' => $tire_id, 'user_id' => $user_id ),
            array( '%s', '%d' )
        );
        self::flush_review_counts();
        return $result;
    }

    // --- Wheels (Stock Wheel Guide) ---

    private static function wheels_table() {
        global $wpdb;
        return $wpdb->prefix . 'rtg_wheels';
    }

    /**
     * Get all stock wheels ordered by sort_order.
     *
     * @return array Array of wheel rows (associative arrays).
     */
    public static function get_all_wheels() {
        global $wpdb;
        $table = self::wheels_table();
        return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY sort_order ASC, id ASC", ARRAY_A );
    }

    /**
     * Build a vehicle → compatible tire sizes map from wheel data.
     *
     * Groups R1T and R1S under "R1" since they share tire sizes.
     *
     * @return array Associative array: { "R1": ["275/65R18", ...], "R2": ["255/45R21", ...] }
     */
    public static function get_vehicle_size_map() {
        $wheels = self::get_all_wheels();
        $map    = array();

        foreach ( $wheels as $wheel ) {
            $vehicles = array_filter( array_map( 'trim', explode( ',', $wheel['vehicles'] ) ) );
            $sizes    = array_filter( array_map( 'trim', explode( ',', $wheel['stock_size'] . ',' . $wheel['alt_sizes'] ) ) );

            foreach ( $vehicles as $vehicle ) {
                // Group R1T and R1S under "R1".
                $group = ( strpos( $vehicle, 'R1' ) === 0 ) ? 'R1' : $vehicle;

                if ( ! isset( $map[ $group ] ) ) {
                    $map[ $group ] = array();
                }
                $map[ $group ] = array_merge( $map[ $group ], $sizes );
            }
        }

        // De-duplicate and sort each vehicle's sizes.
        foreach ( $map as $vehicle => $sizes ) {
            $map[ $vehicle ] = array_values( array_unique( $sizes ) );
            sort( $map[ $vehicle ] );
        }

        ksort( $map );

        return $map;
    }

    /** A wheel Rivian sells: its sizes are factory sizes for its vehicles. */
    const WHEEL_SOURCE_OEM = 'oem';

    /** An aftermarket setup: its sizes fit only on wheels Rivian never offered. */
    const WHEEL_SOURCE_THIRD_PARTY = 'third_party';

    /**
     * The stored form of a wheel's source; anything unknown is factory.
     *
     * @param mixed $source Raw value.
     * @return string 'oem' or 'third_party'.
     */
    public static function normalize_wheel_source( $source ) {
        $source = strtolower( trim( (string) $source ) );
        return in_array( $source, array( self::WHEEL_SOURCE_THIRD_PARTY, 'aftermarket', '3rd_party', 'third-party' ), true )
            ? self::WHEEL_SOURCE_THIRD_PARTY
            : self::WHEEL_SOURCE_OEM;
    }

    /**
     * Is this wheel row an aftermarket setup?
     *
     * @param array $wheel Wheel row.
     * @return bool
     */
    public static function is_third_party_wheel( $wheel ) {
        return self::WHEEL_SOURCE_THIRD_PARTY === self::normalize_wheel_source( $wheel['source'] ?? '' );
    }

    /**
     * The sizes that only go on the rear of a staggered wheel, so a buyer
     * needs two of them and not four: a wheel's rear size that no wheel
     * takes as its stock size.
     *
     * @return string[]
     */
    public static function get_rear_only_sizes() {
        return self::build_rear_only_sizes( self::get_all_wheels() );
    }

    /**
     * @param array[] $wheels Wheel rows (stock_size, alt_sizes).
     * @return string[]
     */
    public static function build_rear_only_sizes( $wheels ) {
        $stock = array();
        $rear  = array();
        foreach ( (array) $wheels as $wheel ) {
            $stock[] = trim( (string) ( $wheel['stock_size'] ?? '' ) );
            $rear    = array_merge( $rear, array_filter( array_map( 'trim', explode( ',', (string) ( $wheel['alt_sizes'] ?? '' ) ) ) ) );
        }
        return array_values( array_unique( array_diff( $rear, $stock ) ) );
    }

    /**
     * The sizes each vehicle takes only on third-party wheels.
     *
     * A companion to get_vehicle_size_map(), which lists every size a
     * vehicle can wear, factory or not. This one says which of those Rivian
     * never offered: a size is third-party for a vehicle when a third-party
     * wheel for that vehicle lists it and no factory wheel does. A factory
     * listing always wins, so 275/65R18 stays a plain R1 size even if an
     * aftermarket R1 wheel also carries it.
     *
     * Pure of the database once the rows are in: build_third_party_size_map()
     * takes the wheel rows so it can be tested without one.
     *
     * @return array Vehicle => [ size => [ 'wheel' => name, 'note' => fitment note ] ].
     */
    public static function get_third_party_size_map() {
        return self::build_third_party_size_map( self::get_all_wheels() );
    }

    /**
     * @param array[] $wheels Wheel rows (name, stock_size, alt_sizes, vehicles, source, fitment_note).
     * @return array Vehicle => [ size => [ 'wheel', 'note' ] ], vehicles sorted, sizes in wheel order.
     */
    public static function build_third_party_size_map( $wheels ) {
        $factory     = array();
        $third_party = array();

        foreach ( (array) $wheels as $wheel ) {
            $vehicles = array_filter( array_map( 'trim', explode( ',', (string) ( $wheel['vehicles'] ?? '' ) ) ) );
            $sizes    = array_filter( array_map( 'trim', explode( ',', ( $wheel['stock_size'] ?? '' ) . ',' . ( $wheel['alt_sizes'] ?? '' ) ) ) );
            $is_third = self::is_third_party_wheel( $wheel );

            foreach ( $vehicles as $vehicle ) {
                $group = ( strpos( $vehicle, 'R1' ) === 0 ) ? 'R1' : $vehicle;
                foreach ( $sizes as $size ) {
                    $key = strtolower( $size );
                    if ( $is_third ) {
                        if ( ! isset( $third_party[ $group ][ $key ] ) ) {
                            $third_party[ $group ][ $key ] = array(
                                'size'  => $size,
                                'wheel' => trim( (string) ( $wheel['name'] ?? '' ) ),
                                'note'  => trim( (string) ( $wheel['fitment_note'] ?? '' ) ),
                            );
                        }
                    } else {
                        $factory[ $group ][ $key ] = true;
                    }
                }
            }
        }

        $map = array();
        foreach ( $third_party as $group => $sizes ) {
            foreach ( $sizes as $key => $entry ) {
                if ( isset( $factory[ $group ][ $key ] ) ) {
                    continue;
                }
                $map[ $group ][ $entry['size'] ] = array(
                    'wheel' => $entry['wheel'],
                    'note'  => $entry['note'],
                );
            }
        }
        ksort( $map );

        return $map;
    }

    /**
     * The wheel guide drawer's rows: tire sizes per vehicle, each with the
     * wheels that take it.
     *
     * Vehicles group the way the size filter does (R1T and R1S are "R1").
     * Factory sizes come first, sorted by rim diameter; a size only an
     * aftermarket wheel lists goes under "aftermarket", and a factory listing
     * always wins, matching build_third_party_size_map(). A staggered wheel
     * has a rear size too, so it shows on both rows as "(front)" and "(rear)".
     * The rear size lives in the alt_sizes column.
     *
     * @param array[] $wheels Wheel rows (name, stock_size, alt_sizes, vehicles, source, fitment_note).
     * @return array Group => [ 'label' => "R1T and R1S", 'factory' => rows, 'aftermarket' => rows ],
     *               each row [ 'size' => string, 'wheels' => string[], 'note' => string ], groups sorted.
     */
    public static function build_wheel_size_guide( $wheels ) {
        $groups = array();

        foreach ( (array) $wheels as $wheel ) {
            $vehicles = array_filter( array_map( 'trim', explode( ',', (string) ( $wheel['vehicles'] ?? '' ) ) ) );
            $stock    = trim( (string) ( $wheel['stock_size'] ?? '' ) );
            $alts     = array_filter( array_map( 'trim', explode( ',', (string) ( $wheel['alt_sizes'] ?? '' ) ) ) );
            $name     = trim( (string) ( $wheel['name'] ?? '' ) );
            $kind     = self::is_third_party_wheel( $wheel ) ? 'aftermarket' : 'factory';
            $note     = trim( (string) ( $wheel['fitment_note'] ?? '' ) );
            $sizes    = array();
            if ( '' !== $stock ) {
                $sizes[ $stock ] = array_diff( $alts, array( $stock ) ) ? $name . ' (front)' : $name;
            }
            foreach ( $alts as $alt ) {
                if ( ! isset( $sizes[ $alt ] ) ) {
                    $sizes[ $alt ] = $name . ' (rear)';
                }
            }

            foreach ( $vehicles as $vehicle ) {
                $group = ( strpos( $vehicle, 'R1' ) === 0 ) ? 'R1' : $vehicle;
                if ( ! isset( $groups[ $group ] ) ) {
                    $groups[ $group ] = array( 'vehicles' => array(), 'factory' => array(), 'aftermarket' => array() );
                }
                $groups[ $group ]['vehicles'][ $vehicle ] = true;
                foreach ( $sizes as $size => $label ) {
                    $key = strtolower( $size );
                    if ( ! isset( $groups[ $group ][ $kind ][ $key ] ) ) {
                        $groups[ $group ][ $kind ][ $key ] = array( 'size' => $size, 'wheels' => array(), 'note' => '' );
                    }
                    if ( ! in_array( $label, $groups[ $group ][ $kind ][ $key ]['wheels'], true ) ) {
                        $groups[ $group ][ $kind ][ $key ]['wheels'][] = $label;
                    }
                    if ( '' !== $note && '' === $groups[ $group ][ $kind ][ $key ]['note'] ) {
                        $groups[ $group ][ $kind ][ $key ]['note'] = $note;
                    }
                }
            }
        }

        $by_rim = function ( $a, $b ) {
            return self::compare_sizes( $a['size'], $b['size'] );
        };

        $guide = array();
        foreach ( $groups as $group => $data ) {
            $aftermarket = array_diff_key( $data['aftermarket'], $data['factory'] );
            $factory     = array_values( $data['factory'] );
            $aftermarket = array_values( $aftermarket );
            usort( $factory, $by_rim );
            usort( $aftermarket, $by_rim );
            $guide[ $group ] = array(
                'label'       => self::vehicle_group_label( array_keys( $data['vehicles'] ) ),
                'factory'     => $factory,
                'aftermarket' => $aftermarket,
            );
        }
        ksort( $guide );

        return $guide;
    }

    /**
     * The Wheels admin screen's rows: every wheel, under the vehicles it fits.
     *
     * Reads like the wheel guide (same vehicle groups, factory before
     * aftermarket, one row per stock size, sorted by rim) but drops nothing,
     * since this is where the wheels are edited: an aftermarket wheel whose
     * size a factory wheel also lists still shows, and a wheel with no
     * vehicle gets its own group at the end. Wheels that share a size keep
     * the order they came in, which is their sort order.
     *
     * @param array[] $wheels Wheel rows from get_all_wheels().
     * @return array[] Groups of [ 'label' => string, 'factory' => rows, 'aftermarket' => rows ]. A row is
     *                 [ 'size' => string, 'wheels' => wheel rows ], each wheel plus 'only' => "R1T only"
     *                 when it fits just part of its group, '' otherwise.
     */
    public static function group_wheels_by_vehicle( $wheels ) {
        $groups     = array();
        $unassigned = array( 'factory' => array(), 'aftermarket' => array() );

        foreach ( (array) $wheels as $wheel ) {
            $kind    = self::is_third_party_wheel( $wheel ) ? 'aftermarket' : 'factory';
            $by_line = array();
            foreach ( array_filter( array_map( 'trim', explode( ',', (string) ( $wheel['vehicles'] ?? '' ) ) ) ) as $vehicle ) {
                $by_line[ ( strpos( $vehicle, 'R1' ) === 0 ) ? 'R1' : $vehicle ][] = $vehicle;
            }
            if ( ! $by_line ) {
                $unassigned[ $kind ][] = $wheel + array( 'only' => '' );
            }
            foreach ( $by_line as $group => $vehicles ) {
                if ( ! isset( $groups[ $group ] ) ) {
                    $groups[ $group ] = array( 'vehicles' => array(), 'factory' => array(), 'aftermarket' => array() );
                }
                $groups[ $group ]['vehicles'] = array_values( array_unique( array_merge( $groups[ $group ]['vehicles'], $vehicles ) ) );
                $groups[ $group ][ $kind ][]  = $wheel + array( 'fits' => array_values( array_unique( $vehicles ) ) );
            }
        }
        ksort( $groups );

        // One row per size, its wheels in the order they came in.
        $by_size = function ( $rows ) {
            $sizes = array();
            foreach ( $rows as $wheel ) {
                $size = trim( (string) ( $wheel['stock_size'] ?? '' ) );
                $key  = strtolower( $size );
                if ( ! isset( $sizes[ $key ] ) ) {
                    $sizes[ $key ] = array( 'size' => $size, 'wheels' => array() );
                }
                $sizes[ $key ]['wheels'][] = $wheel;
            }
            usort( $sizes, function ( $a, $b ) {
                return self::compare_sizes( $a['size'], $b['size'] );
            } );
            return $sizes;
        };

        $out = array();
        foreach ( $groups as $data ) {
            $row = array( 'label' => self::vehicle_group_label( $data['vehicles'] ) );
            foreach ( array( 'factory', 'aftermarket' ) as $kind ) {
                $row[ $kind ] = array();
                foreach ( $data[ $kind ] as $wheel ) {
                    $partial       = count( $wheel['fits'] ) < count( $data['vehicles'] );
                    $wheel['only'] = $partial ? self::vehicle_group_label( $wheel['fits'] ) . ' only' : '';
                    unset( $wheel['fits'] );
                    $row[ $kind ][] = $wheel;
                }
                $row[ $kind ] = $by_size( $row[ $kind ] );
            }
            $out[] = $row;
        }
        if ( $unassigned['factory'] || $unassigned['aftermarket'] ) {
            $unassigned = array_map( $by_size, $unassigned );
            $out[] = array( 'label' => 'No vehicle set' ) + $unassigned;
        }

        return $out;
    }

    /** Sort order for two tire sizes: rim diameter first, then the size itself. */
    private static function compare_sizes( $a, $b ) {
        $rim_a = preg_match( '/R(\d+)/i', $a, $m ) ? (int) $m[1] : 0;
        $rim_b = preg_match( '/R(\d+)/i', $b, $m ) ? (int) $m[1] : 0;
        return $rim_a === $rim_b ? strcmp( $a, $b ) : $rim_a - $rim_b;
    }

    /** "R1T and R1S" for the vehicles in one group, R1T first. */
    private static function vehicle_group_label( $vehicles ) {
        sort( $vehicles );
        if ( array( 'R1S', 'R1T' ) === $vehicles ) {
            $vehicles = array( 'R1T', 'R1S' );
        }
        return implode( ' and ', $vehicles );
    }

    /**
     * Get a single wheel by its numeric ID.
     *
     * @param int $id Wheel row ID.
     * @return array|null Wheel row as associative array, or null if not found.
     */
    public static function get_wheel( $id ) {
        global $wpdb;
        $table = self::wheels_table();
        return $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ),
            ARRAY_A
        );
    }

    /**
     * Insert a new stock wheel.
     *
     * @param array $data Wheel data (name, stock_size, alt_sizes, image, vehicles, sort_order).
     * @return int|false The new row ID on success, or false on failure.
     */
    public static function insert_wheel( $data ) {
        global $wpdb;
        $table = self::wheels_table();

        $defaults = array(
            'name'         => '',
            'stock_size'   => '',
            'alt_sizes'    => '',
            'image'        => '',
            'vehicles'     => '',
            'source'       => self::WHEEL_SOURCE_OEM,
            'fitment_note' => '',
            'sort_order'   => 0,
        );

        $data = wp_parse_args( $data, $defaults );
        $data['source'] = self::normalize_wheel_source( $data['source'] );

        $formats = array();
        foreach ( $data as $key => $value ) {
            $formats[] = $key === 'sort_order' ? '%d' : '%s';
        }

        $result = $wpdb->insert( $table, $data, $formats );
        $new_id = $result !== false ? $wpdb->insert_id : false;
        RTG_Page_Cache::wheel( $data );

        return $new_id;
    }

    /**
     * Update an existing stock wheel.
     *
     * @param int   $id   Wheel row ID.
     * @param array $data Associative array of columns to update.
     * @return int|false Number of rows updated, or false on error.
     */
    public static function update_wheel( $id, $data ) {
        global $wpdb;
        $table = self::wheels_table();

        unset( $data['id'], $data['created_at'], $data['updated_at'] );
        if ( array_key_exists( 'source', $data ) ) {
            $data['source'] = self::normalize_wheel_source( $data['source'] );
        }
        // The sizes it had and the sizes it gets.
        RTG_Page_Cache::wheel( self::get_wheel( $id ) );
        RTG_Page_Cache::wheel( $data );

        $formats = array();
        foreach ( $data as $key => $value ) {
            $formats[] = $key === 'sort_order' ? '%d' : '%s';
        }

        return $wpdb->update( $table, $data, array( 'id' => $id ), $formats, array( '%d' ) );
    }

    /**
     * Delete a stock wheel by its numeric ID.
     *
     * @param int $id Wheel row ID.
     * @return int|false Number of rows deleted, or false on error.
     */
    public static function delete_wheel( $id ) {
        global $wpdb;
        $table = self::wheels_table();
        RTG_Page_Cache::wheel( self::get_wheel( $id ) );
        return $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
    }

    /**
     * Count total stock wheels in the database.
     *
     * @return int Wheel count.
     */
    public static function get_wheel_count() {
        global $wpdb;
        $table = self::wheels_table();
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
    }

    /** The detail axes a review can rate, in the order the form shows them. Column is rating_<axis>. */
    const REVIEW_AXES = array( 'range', 'noise', 'comfort', 'wet', 'snow', 'wear' );

    /** Vehicles a review can name. The guide's size map groups R1T and R1S as R1; a review keeps them apart. R3 waits until it is on the road. */
    const REVIEW_VEHICLES = array( 'R1T', 'R1S', 'R2' );

    /** Largest mileage a review may claim on one set of tires. */
    const REVIEW_MAX_MILES = 500000;

    /**
     * Normalize the optional review details from any caller.
     *
     * Everything here is optional: an axis outside 1–5 stays NULL, a
     * vehicle not in the list is '', miles are clamped, the owner flag is
     * 0 or 1. Callers can pass the whole $_POST array.
     *
     * @param array $raw Keys: vehicle, miles, is_owner, axis_<axis> or rating_<axis>.
     * @return array Column => value, ready for $wpdb->insert / update.
     */
    public static function normalize_review_details( $raw ) {
        $raw = is_array( $raw ) ? $raw : array();

        $vehicle = strtoupper( trim( (string) ( $raw['vehicle'] ?? '' ) ) );
        if ( ! in_array( $vehicle, self::REVIEW_VEHICLES, true ) ) {
            $vehicle = '';
        }

        $miles = (int) preg_replace( '/[^0-9]/', '', (string) ( $raw['miles'] ?? '' ) );
        $miles = max( 0, min( self::REVIEW_MAX_MILES, $miles ) );

        $is_owner = ! empty( $raw['is_owner'] ) && '0' !== (string) $raw['is_owner'] ? 1 : 0;

        $out = array(
            'vehicle'  => $vehicle,
            'miles'    => $miles,
            'is_owner' => $is_owner,
        );
        foreach ( self::REVIEW_AXES as $axis ) {
            $v = $raw[ 'axis_' . $axis ] ?? ( $raw[ 'rating_' . $axis ] ?? null );
            $v = ( null === $v || '' === $v ) ? null : (int) $v;
            $out[ 'rating_' . $axis ] = ( null !== $v && $v >= 1 && $v <= 5 ) ? $v : null;
        }
        return $out;
    }

    /** $wpdb formats matching normalize_review_details(), in key order. */
    private static function review_detail_formats() {
        return array_merge( array( '%s', '%d', '%d' ), array_fill( 0, count( self::REVIEW_AXES ), '%d' ) );
    }

    /** The detail columns, for SELECT lists. */
    private static function review_detail_columns() {
        $cols = array( 'vehicle', 'miles', 'is_owner' );
        foreach ( self::REVIEW_AXES as $axis ) {
            $cols[] = 'rating_' . $axis;
        }
        return implode( ', ', $cols );
    }

    /**
     * Create or update a logged-in user's rating (and optional review) for a tire.
     *
     * Upserts based on tire_id + user_id. Admin ratings auto-approve; others are
     * set to 'pending' when review content is present.
     *
     * @param string $tire_id      Tire identifier.
     * @param int    $user_id      WordPress user ID.
     * @param int    $rating       Star rating (1-5).
     * @param string $review_title Optional review title.
     * @param string $review_text  Optional review body text.
     * @param array  $details      Optional vehicle, miles, is_owner and per-axis ratings (see normalize_review_details()).
     * @return int|false Rows affected, or false on failure.
     */
    public static function set_rating( $tire_id, $user_id, $rating, $review_title = '', $review_text = '', $details = array() ) {
        global $wpdb;
        $table   = self::ratings_table();
        $details = self::normalize_review_details( $details );

        // Determine review status: admins auto-approve, others pending.
        $has_review_content = ! empty( $review_text ) || ! empty( $review_title );
        $review_status      = 'approved';
        if ( $has_review_content && ! user_can( $user_id, 'manage_options' ) ) {
            $review_status = 'pending';
        }

        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE tire_id = %s AND user_id = %d",
                $tire_id,
                $user_id
            )
        );

        if ( $existing ) {
            $update_data = array_merge( array(
                'rating'       => $rating,
                'review_title' => $review_title,
                'review_text'  => $review_text,
            ), $details );
            $update_formats = array_merge( array( '%d', '%s', '%s' ), self::review_detail_formats() );

            // Reset status to pending whenever review content is present (re-moderation on edit).
            if ( $has_review_content ) {
                $update_data['review_status'] = $review_status;
                $update_formats[]             = '%s';
            }

            $result = $wpdb->update(
                $table,
                $update_data,
                array( 'tire_id' => $tire_id, 'user_id' => $user_id ),
                $update_formats,
                array( '%s', '%d' )
            );
            self::flush_review_counts();
            return $result;
        }

        $result = $wpdb->insert(
            $table,
            array_merge( array(
                'tire_id'       => $tire_id,
                'user_id'       => $user_id,
                'rating'        => $rating,
                'review_title'  => $review_title,
                'review_text'   => $review_text,
                'review_status' => $review_status,
            ), $details ),
            array_merge( array( '%s', '%d', '%d', '%s', '%s', '%s' ), self::review_detail_formats() )
        );
        self::flush_review_counts();
        return $result;
    }

    /**
     * Insert a guest review (user_id = 0, always pending).
     *
     * @param string $tire_id      Tire identifier.
     * @param string $guest_name   Guest display name.
     * @param string $guest_email  Guest email address.
     * @param int    $rating       Star rating 1-5.
     * @param string $review_title Optional review title.
     * @param string $review_text  Review body text.
     * @param array  $details      Optional vehicle, miles, is_owner and per-axis ratings (see normalize_review_details()).
     * @return int|false Rows inserted or false on failure.
     */
    public static function set_guest_rating( $tire_id, $guest_name, $guest_email, $rating, $review_title = '', $review_text = '', $details = array() ) {
        global $wpdb;
        $table   = self::ratings_table();
        $details = self::normalize_review_details( $details );

        $result = $wpdb->insert(
            $table,
            array_merge( array(
                'tire_id'       => $tire_id,
                'user_id'       => 0,
                'rating'        => $rating,
                'review_title'  => $review_title,
                'review_text'   => $review_text,
                'review_status' => 'pending',
                'guest_name'    => $guest_name,
                'guest_email'   => $guest_email,
            ), $details ),
            array_merge( array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ), self::review_detail_formats() )
        );
        self::flush_review_counts();
        return $result;
    }

    /**
     * Get a single review by its ID (for email notifications).
     *
     * @param int $rating_id Rating row ID.
     * @return array|null Review data with tire info, or null.
     */
    public static function get_review_by_id( $rating_id ) {
        global $wpdb;
        $ratings_table = self::ratings_table();
        $tires_table   = self::tires_table();

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT r.*, t.brand, t.model
                 FROM {$ratings_table} r
                 LEFT JOIN {$tires_table} t ON r.tire_id = t.tire_id
                 WHERE r.id = %d",
                $rating_id
            ),
            ARRAY_A
        );
    }

    /**
     * Check if a guest has already reviewed a specific tire.
     *
     * @param string $guest_email Guest email address.
     * @param string $tire_id     Tire identifier.
     * @return bool True if a review exists.
     */
    public static function guest_review_exists( $guest_email, $tire_id ) {
        global $wpdb;
        $table = self::ratings_table();

        return (bool) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE user_id = 0 AND guest_email = %s AND tire_id = %s",
                $guest_email,
                $tire_id
            )
        );
    }

    /**
     * What a guest already said about a tire, for the review page to show
     * before they write a second one: the star and the month, nothing that
     * is not already on the tire page next to their name.
     *
     * @param string $guest_email Guest email address.
     * @param string $tire_id     Tire identifier.
     * @return array|null { 'rating' => int, 'created_at' => string, 'review_status' => string } or null.
     */
    public static function get_guest_review_summary( $guest_email, $tire_id ) {
        global $wpdb;
        $table = self::ratings_table();
        $row   = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT rating, created_at, review_status FROM {$table} WHERE user_id = 0 AND guest_email = %s AND tire_id = %s LIMIT 1",
                $guest_email,
                $tire_id
            ),
            ARRAY_A
        );
        if ( ! $row ) {
            return null;
        }
        return array(
            'rating'        => (int) $row['rating'],
            'created_at'    => (string) $row['created_at'],
            'review_status' => (string) $row['review_status'],
        );
    }

    /**
     * Approved review count for every tire that has one, keyed by tire_id.
     * Feeds the review page's "most reviewed for your Rivian" list.
     *
     * @return array tire_id => int
     */
    public static function get_review_counts_by_tire() {
        global $wpdb;
        $table = self::ratings_table();
        $rows  = $wpdb->get_results(
            "SELECT tire_id, COUNT(*) AS n FROM {$table} WHERE review_status = 'approved' GROUP BY tire_id",
            ARRAY_A
        );
        $out = array();
        foreach ( (array) $rows as $row ) {
            $out[ $row['tire_id'] ] = (int) $row['n'];
        }
        return $out;
    }

    /** Review sort orders the tire page and the review endpoints accept. */
    const REVIEW_SORTS = array( 'recent', 'highest', 'lowest' );

    /**
     * Normalize review list arguments from any caller (AJAX, REST, template).
     *
     * An unknown sort falls back to "recent" and a rating outside 1–5 means
     * "all ratings", so a hand-edited request can never widen the query.
     *
     * @param array $args { orderby?: string, rating?: int|string }
     * @return array { 'orderby' => string, 'rating' => int }
     */
    public static function normalize_review_args( $args ) {
        $args    = is_array( $args ) ? $args : array();
        $orderby = strtolower( trim( (string) ( $args['orderby'] ?? '' ) ) );
        if ( ! in_array( $orderby, self::REVIEW_SORTS, true ) ) {
            $orderby = 'recent';
        }
        $rating = (int) ( $args['rating'] ?? 0 );
        if ( $rating < 1 || $rating > 5 ) {
            $rating = 0;
        }
        return array( 'orderby' => $orderby, 'rating' => $rating );
    }

    /**
     * ORDER BY clause for a normalized review sort.
     *
     * "Recent" orders by created_at, the date the review card shows, not
     * updated_at: the table bumps updated_at on any edit, which used to send
     * a typo fix on an old review to the top of the list. The id tie-break
     * keeps the order stable for reviews written in the same second.
     *
     * @param string $orderby One of REVIEW_SORTS.
     * @return string SQL fragment without the ORDER BY keyword.
     */
    private static function review_order_sql( $orderby ) {
        switch ( $orderby ) {
            case 'highest':
                return 'rating DESC, created_at DESC, id DESC';
            case 'lowest':
                return 'rating ASC, created_at DESC, id DESC';
            default:
                return 'created_at DESC, id DESC';
        }
    }

    /**
     * Get reviews (all approved ratings) for a specific tire.
     *
     * @param string $tire_id Tire identifier.
     * @param int    $limit   Max reviews to return.
     * @param int    $offset  Offset for pagination.
     * @param array  $args    Optional { orderby: recent|highest|lowest, rating: 1–5 or 0 for all }.
     * @return array Reviews with user display names.
     */
    public static function get_tire_reviews( $tire_id, $limit = 20, $offset = 0, $args = array() ) {
        global $wpdb;
        $table = self::ratings_table();
        $args  = self::normalize_review_args( $args );
        $order = self::review_order_sql( $args['orderby'] );

        $where  = "tire_id = %s AND review_status = 'approved'";
        $params = array( $tire_id );
        if ( $args['rating'] > 0 ) {
            $where   .= ' AND rating = %d';
            $params[] = $args['rating'];
        }
        $params[] = $limit;
        $params[] = $offset;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, tire_id, user_id, rating, review_title, review_text, guest_name, created_at, updated_at, " . self::review_detail_columns() . "
                 FROM {$table}
                 WHERE {$where}
                 ORDER BY {$order}
                 LIMIT %d OFFSET %d",
                $params
            ),
            ARRAY_A
        );

        if ( empty( $rows ) ) {
            return array();
        }

        // Map registered user IDs to display names (skip guest rows with user_id=0).
        $user_ids = array_unique( array_filter( array_column( $rows, 'user_id' ) ) );
        $user_map = array();
        if ( ! empty( $user_ids ) ) {
            $users = get_users( array( 'include' => $user_ids, 'fields' => array( 'ID', 'display_name' ) ) );
            foreach ( $users as $user ) {
                $user_map[ $user->ID ] = $user->display_name;
            }
        }

        foreach ( $rows as &$row ) {
            if ( (int) $row['user_id'] === 0 ) {
                $row['display_name'] = $row['guest_name'] ?: 'Guest';
            } else {
                $row['display_name'] = $user_map[ $row['user_id'] ] ?? 'Anonymous';
            }
            unset( $row['guest_name'] );
        }

        return $rows;
    }

    /**
     * Approved review count per star for a tire, 5 down to 1, zeros included.
     *
     * Feeds the star filter chips on the tire page, so a star with nothing
     * behind it can be shown disabled instead of leading to an empty list.
     *
     * @param string $tire_id Tire identifier.
     * @return array { 5 => int, 4 => int, 3 => int, 2 => int, 1 => int }
     */
    public static function get_tire_review_star_counts( $tire_id ) {
        global $wpdb;
        $table = self::ratings_table();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT rating, COUNT(*) AS n FROM {$table}
                 WHERE tire_id = %s AND review_status = 'approved'
                 GROUP BY rating",
                $tire_id
            ),
            ARRAY_A
        );

        $counts = array( 5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0 );
        foreach ( (array) $rows as $row ) {
            $star = (int) $row['rating'];
            if ( isset( $counts[ $star ] ) ) {
                $counts[ $star ] = (int) $row['n'];
            }
        }
        return $counts;
    }

    /**
     * Count reviews (all approved ratings) for a specific tire.
     *
     * @param string $tire_id Tire identifier.
     * @param int    $rating  Count only this star (1–5); 0 counts every approved review.
     * @return int Review count.
     */
    public static function get_tire_review_count( $tire_id, $rating = 0 ) {
        global $wpdb;
        $table  = self::ratings_table();
        $rating = (int) $rating;

        if ( $rating >= 1 && $rating <= 5 ) {
            return (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE tire_id = %s AND review_status = 'approved' AND rating = %d",
                    $tire_id,
                    $rating
                )
            );
        }

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE tire_id = %s AND review_status = 'approved'",
                $tire_id
            )
        );
    }

    // --- Admin Review Management ---

    /**
     * Search reviews for admin management.
     *
     * Every rating entry is considered a review (star-only reviews included).
     *
     * @param string $search   Search term.
     * @param string $status   Filter by review_status (empty = all).
     * @param int    $per_page Results per page.
     * @param int    $page     Page number.
     * @param string $orderby  Column to sort by.
     * @param string $order    ASC or DESC.
     * @return array Reviews with tire and user info.
     */
    public static function search_reviews( $search = '', $status = '', $per_page = 20, $page = 1, $orderby = 'r.updated_at', $order = 'DESC' ) {
        global $wpdb;
        $table = self::ratings_table();
        $tires = self::tires_table();

        $allowed_orderby = array( 'r.id', 'r.tire_id', 'r.rating', 'r.created_at', 'r.updated_at', 'r.review_status', 't.brand', 't.model' );
        if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
            $orderby = 'r.updated_at';
        }
        $order  = strtoupper( $order ) === 'ASC' ? 'ASC' : 'DESC';
        $offset = max( 0, ( $page - 1 ) * $per_page );

        $where  = array( '1=1' );
        $values = array();

        if ( ! empty( $status ) ) {
            $where[]  = 'r.review_status = %s';
            $values[] = $status;
        }

        if ( ! empty( $search ) ) {
            $like     = '%' . $wpdb->esc_like( $search ) . '%';
            $where[]  = '( r.tire_id LIKE %s OR t.brand LIKE %s OR t.model LIKE %s OR r.review_title LIKE %s OR r.review_text LIKE %s OR r.guest_name LIKE %s OR r.guest_email LIKE %s )';
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
        }

        $where_sql = implode( ' AND ', $where );
        $values[]  = $per_page;
        $values[]  = $offset;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT r.*, t.brand, t.model FROM {$table} r LEFT JOIN {$tires} t ON r.tire_id = t.tire_id WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
                ...$values
            ),
            ARRAY_A
        );
    }

    /**
     * Count reviews for admin, optionally filtered by status.
     *
     * Every rating entry is considered a review (star-only reviews included).
     *
     * @param string $search Search term.
     * @param string $status Filter by review_status (empty = all).
     * @return int Count.
     */
    public static function get_review_count( $search = '', $status = '' ) {
        global $wpdb;
        $table = self::ratings_table();
        $tires = self::tires_table();

        $where  = array( '1=1' );
        $values = array();

        if ( ! empty( $status ) ) {
            $where[]  = 'r.review_status = %s';
            $values[] = $status;
        }

        if ( ! empty( $search ) ) {
            $like     = '%' . $wpdb->esc_like( $search ) . '%';
            $where[]  = '( r.tire_id LIKE %s OR t.brand LIKE %s OR t.model LIKE %s OR r.review_title LIKE %s OR r.review_text LIKE %s OR r.guest_name LIKE %s OR r.guest_email LIKE %s )';
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
        }

        $where_sql = implode( ' AND ', $where );

        $sql = "SELECT COUNT(*) FROM {$table} r LEFT JOIN {$tires} t ON r.tire_id = t.tire_id WHERE {$where_sql}";
        if ( ! empty( $values ) ) {
            $sql = $wpdb->prepare( $sql, ...$values );
        }

        return (int) $wpdb->get_var( $sql );
    }

    /**
     * Get review counts by status for the admin tabs.
     *
     * Every rating entry is considered a review (star-only reviews included).
     *
     * @return array { 'all' => int, 'pending' => int, 'approved' => int, 'rejected' => int }
     */
    public static function get_review_status_counts() {
        global $wpdb;
        $table = self::ratings_table();

        // Read on every admin screen for the menu badge, so it is cached and
        // forgotten by every review write (see flush_review_counts).
        $cached = get_transient( self::REVIEW_COUNTS_CACHE );
        if ( is_array( $cached ) ) {
            return $cached;
        }

        $rows = $wpdb->get_results(
            "SELECT review_status, COUNT(*) as cnt FROM {$table} GROUP BY review_status",
            ARRAY_A
        );

        $counts = array( 'all' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0 );
        foreach ( $rows as $row ) {
            $s = $row['review_status'];
            if ( isset( $counts[ $s ] ) ) {
                $counts[ $s ] = (int) $row['cnt'];
            }
            $counts['all'] += (int) $row['cnt'];
        }

        set_transient( self::REVIEW_COUNTS_CACHE, $counts, 5 * MINUTE_IN_SECONDS );

        return $counts;
    }

    /**
     * Forget the cached review status counts. Called by every path that
     * inserts, deletes, or re-statuses a rating.
     */
    public static function flush_review_counts() {
        delete_transient( self::REVIEW_COUNTS_CACHE );
    }

    /**
     * Update review status (approve, reject).
     *
     * @param int    $rating_id Rating row ID.
     * @param string $status    New status: 'approved' or 'rejected'.
     * @return int|false Number of rows updated.
     */
    public static function update_review_status( $rating_id, $status ) {
        global $wpdb;
        $table = self::ratings_table();

        $allowed = array( 'approved', 'rejected', 'pending' );
        if ( ! in_array( $status, $allowed, true ) ) {
            return false;
        }

        $result = $wpdb->update(
            $table,
            array( 'review_status' => $status ),
            array( 'id' => $rating_id ),
            array( '%s' ),
            array( '%d' )
        );
        self::flush_review_counts();
        return $result;
    }

    /**
     * Get a user's review for a specific tire.
     *
     * @param string $tire_id Tire identifier.
     * @param int    $user_id WordPress user ID.
     * @return array|null Review data (rating, review_title, review_text), or null if none.
     */
    public static function get_user_review( $tire_id, $user_id ) {
        global $wpdb;
        $table = self::ratings_table();

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT rating, review_title, review_text FROM {$table} WHERE tire_id = %s AND user_id = %d",
                $tire_id,
                $user_id
            ),
            ARRAY_A
        );
    }

    /**
     * Get all approved reviews by a specific user, joined with tire info.
     *
     * @param int $user_id WordPress user ID.
     * @param int $limit   Max results.
     * @param int $offset  Offset for pagination.
     * @return array Reviews with tire brand/model/image.
     */
    public static function get_user_reviews( $user_id, $limit = 20, $offset = 0 ) {
        global $wpdb;
        $ratings_table = self::ratings_table();
        $tires_table   = self::tires_table();

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT r.id, r.tire_id, r.rating, r.review_title, r.review_text, r.created_at, r.updated_at,
                        r.vehicle, r.miles, r.is_owner,
                        t.brand, t.model, t.size, t.image, t.slug
                 FROM {$ratings_table} r
                 LEFT JOIN {$tires_table} t ON r.tire_id = t.tire_id
                 WHERE r.user_id = %d AND r.review_status = 'approved'
                 ORDER BY r.updated_at DESC
                 LIMIT %d OFFSET %d",
                $user_id,
                $limit,
                $offset
            ),
            ARRAY_A
        );
    }

    /**
     * Count approved reviews by a specific user.
     *
     * @param int $user_id WordPress user ID.
     * @return int Review count.
     */
    public static function get_user_review_count( $user_id ) {
        global $wpdb;
        $table = self::ratings_table();

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND review_status = 'approved'",
                $user_id
            )
        );
    }

    // --- Affiliate Link Management ---

    /**
     * Get link status summary counts for the affiliate links dashboard.
     *
     * @return array { 'total' => int, 'affiliate' => int, 'regular' => int, 'missing' => int, 'bundle_set' => int, 'bundle_missing' => int }
     */
    public static function get_link_status_counts() {
        global $wpdb;
        $table = self::tires_table();

        $row = $wpdb->get_row(
            "SELECT
                COUNT(*) as total,
                SUM(CASE WHEN link = '' AND discontinued = 0 THEN 1 ELSE 0 END) as missing_link,
                SUM(CASE WHEN bundle_link = '' THEN 1 ELSE 0 END) as missing_bundle,
                SUM(CASE WHEN bundle_link != '' THEN 1 ELSE 0 END) as has_bundle,
                SUM(CASE WHEN review_link = '' THEN 1 ELSE 0 END) as missing_review,
                SUM(CASE WHEN review_link != '' THEN 1 ELSE 0 END) as has_review
            FROM {$table}",
            ARRAY_A
        );

        return array(
            'total'          => (int) ( $row['total'] ?? 0 ),
            'missing_link'   => (int) ( $row['missing_link'] ?? 0 ),
            'missing_bundle' => (int) ( $row['missing_bundle'] ?? 0 ),
            'has_bundle'     => (int) ( $row['has_bundle'] ?? 0 ),
            'missing_review' => (int) ( $row['missing_review'] ?? 0 ),
            'has_review'     => (int) ( $row['has_review'] ?? 0 ),
        );
    }

    /**
     * Get all tires with link info for the affiliate links management page.
     *
     * @param string $link_filter Filter: 'all', 'affiliate', 'regular', 'missing'.
     * @param string $search      Search term.
     * @return array Tire rows with id, tire_id, brand, model, size, link, bundle_link, review_link.
     */
    public static function get_tires_for_link_management( $link_filter = 'all', $search = '' ) {
        global $wpdb;
        $table = self::tires_table();

        $where  = array( '1=1' );
        $values = array();

        // Load affiliate domains from settings.
        $affiliate_domains = RTG_Admin::get_affiliate_domains();

        switch ( $link_filter ) {
            case 'missing':
                // A discontinued tire has no link because it can't be bought.
                $where[] = "link = '' AND discontinued = 0";
                break;
            case 'affiliate':
                $clauses = array();
                foreach ( $affiliate_domains as $domain ) {
                    $clauses[] = 'link LIKE %s';
                    $values[]  = '%' . $wpdb->esc_like( $domain ) . '%';
                }
                $where[] = '( ' . implode( ' OR ', $clauses ) . ' )';
                break;
            case 'regular':
                $not_clauses = array( "link != ''" );
                foreach ( $affiliate_domains as $domain ) {
                    $not_clauses[] = 'link NOT LIKE %s';
                    $values[]      = '%' . $wpdb->esc_like( $domain ) . '%';
                }
                $where[] = '( ' . implode( ' AND ', $not_clauses ) . ' )';
                break;
            case 'no_review':
                $where[] = "review_link = ''";
                break;
        }

        if ( ! empty( $search ) ) {
            $like     = '%' . $wpdb->esc_like( $search ) . '%';
            $where[]  = '( tire_id LIKE %s OR brand LIKE %s OR model LIKE %s )';
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
        }

        $where_sql = implode( ' AND ', $where );

        if ( ! empty( $values ) ) {
            $results = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, tire_id, brand, model, size, category, link, bundle_link, review_link, discontinued FROM {$table} WHERE {$where_sql} ORDER BY brand ASC, model ASC",
                    ...$values
                ),
                ARRAY_A
            );
        } else {
            $results = $wpdb->get_results(
                "SELECT id, tire_id, brand, model, size, category, link, bundle_link, review_link, discontinued FROM {$table} WHERE {$where_sql} ORDER BY brand ASC, model ASC",
                ARRAY_A
            );
        }

        return $results;
    }

    /**
     * Update only link fields for a tire (used by affiliate links AJAX).
     *
     * @param string $tire_id     Tire identifier.
     * @param string $link        Primary link URL.
     * @param string $bundle_link Bundle link URL.
     * @param string $review_link Review link URL.
     * @return int|false Number of rows updated.
     */
    public static function update_tire_links( $tire_id, $link, $bundle_link, $review_link ) {
        global $wpdb;
        $table = self::tires_table();
        RTG_Page_Cache::tire( $tire_id );

        $result = $wpdb->update(
            $table,
            array(
                'link'        => $link,
                'bundle_link' => $bundle_link,
                'review_link' => $review_link,
            ),
            array( 'tire_id' => $tire_id ),
            array( '%s', '%s', '%s' ),
            array( '%s' )
        );

        if ( $result !== false ) {
            self::flush_cache();
        }

        return $result;
    }

    // --- Analytics (Click & Search Tracking) ---

    private static function click_events_table() {
        global $wpdb;
        return $wpdb->prefix . 'rtg_click_events';
    }

    private static function search_events_table() {
        global $wpdb;
        return $wpdb->prefix . 'rtg_search_events';
    }

    /**
     * Generate a privacy-safe session hash for deduplication.
     * Uses SHA-256 of IP + User-Agent + date. No PII is stored.
     *
     * @return string 64-character hex hash.
     */
    private static function generate_session_hash() {
        $ip   = $_SERVER['REMOTE_ADDR'] ?? '';
        $ua   = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $date = gmdate( 'Y-m-d' );
        return hash( 'sha256', $ip . '|' . $ua . '|' . $date );
    }

    /**
     * Record an affiliate link click event.
     *
     * @param string $tire_id  Tire identifier.
     * @param string $link_type One of: 'purchase', 'bundle', 'review'.
     * @return bool True on insert, false if deduplicated or failed.
     */
    public static function insert_click_event( $tire_id, $link_type ) {
        global $wpdb;
        $table        = self::click_events_table();
        $session_hash = self::generate_session_hash();

        // Dedup: skip if same session + tire + type within 5 seconds.
        $recent = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE session_hash = %s AND tire_id = %s AND link_type = %s
             AND created_at > DATE_SUB(NOW(), INTERVAL 5 SECOND)",
            $session_hash, $tire_id, $link_type
        ) );

        if ( $recent > 0 ) {
            return false;
        }

        $referrer = isset( $_SERVER['HTTP_REFERER'] )
            ? esc_url_raw( substr( $_SERVER['HTTP_REFERER'], 0, 500 ) )
            : '';

        return (bool) $wpdb->insert( $table, array(
            'tire_id'      => $tire_id,
            'link_type'    => $link_type,
            'session_hash' => $session_hash,
            'referrer_url' => $referrer,
        ), array( '%s', '%s', '%s', '%s' ) );
    }

    /**
     * Record a search/filter event.
     *
     * @param string $search_query User's search text.
     * @param string $filters_json JSON-encoded active filters.
     * @param string $sort_by      Sort option used.
     * @param int    $result_count Number of matching tires.
     * @param string $search_type  'search' for regular searches, 'ai' for AI queries.
     * @return bool True on insert, false if deduplicated or failed.
     */
    public static function insert_search_event( $search_query, $filters_json, $sort_by, $result_count, $search_type = 'search' ) {
        global $wpdb;
        $table        = self::search_events_table();
        $session_hash = self::generate_session_hash();

        // Dedup: skip if same session + query within 3 seconds.
        $recent = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE session_hash = %s AND search_query = %s
             AND created_at > DATE_SUB(NOW(), INTERVAL 3 SECOND)",
            $session_hash, $search_query
        ) );

        if ( $recent > 0 ) {
            return false;
        }

        $allowed_types = array( 'search', 'ai' );
        if ( ! in_array( $search_type, $allowed_types, true ) ) {
            $search_type = 'search';
        }

        return (bool) $wpdb->insert( $table, array(
            'search_query' => substr( $search_query, 0, 200 ),
            'filters_json' => $filters_json,
            'sort_by'      => $sort_by,
            'result_count' => max( 0, $result_count ),
            'search_type'  => $search_type,
            'session_hash' => $session_hash,
        ), array( '%s', '%s', '%s', '%d', '%s', '%s' ) );
    }

    /**
     * Get aggregated analytics data for the admin dashboard.
     *
     * @param int $days Number of days to look back.
     * @return array Analytics data arrays.
     */
    public static function get_analytics_data( $days = 30 ) {
        global $wpdb;
        $clicks = self::click_events_table();
        $search = self::search_events_table();
        $tires  = self::tires_table();
        $days   = max( 1, min( 365, intval( $days ) ) );
        $since  = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

        // Use the WordPress site timezone for daily groupings so charts
        // reflect the site owner's local dates instead of UTC.
        $utc_offset = wp_timezone()->getOffset( new \DateTime( 'now', new \DateTimeZone( 'UTC' ) ) );
        $sign       = $utc_offset >= 0 ? '+' : '-';
        $abs        = abs( $utc_offset );
        $tz_offset  = sprintf( '%s%02d:%02d', $sign, intdiv( $abs, 3600 ), ( $abs % 3600 ) / 60 );

        $data = array();

        // Click totals by type.
        $data['click_totals'] = $wpdb->get_results( $wpdb->prepare(
            "SELECT link_type, COUNT(*) as total, COUNT(DISTINCT session_hash) as unique_sessions
             FROM {$clicks} WHERE created_at >= %s GROUP BY link_type",
            $since
        ), ARRAY_A );

        // Top clicked tires (top 10).
        $data['top_clicked'] = $wpdb->get_results( $wpdb->prepare(
            "SELECT c.tire_id, t.brand, t.model, t.image,
                    COUNT(*) as click_count,
                    COUNT(DISTINCT c.session_hash) as unique_clicks
             FROM {$clicks} c
             INNER JOIN {$tires} t ON c.tire_id = t.tire_id
             WHERE c.created_at >= %s
             GROUP BY c.tire_id
             ORDER BY click_count DESC
             LIMIT 10",
            $since
        ), ARRAY_A );

        // Clicks over time (daily, in site timezone).
        $data['clicks_daily'] = $wpdb->get_results( $wpdb->prepare(
            "SELECT DATE(CONVERT_TZ(created_at, '+00:00', %s)) as date, link_type, COUNT(*) as count
             FROM {$clicks} WHERE created_at >= %s
             GROUP BY DATE(CONVERT_TZ(created_at, '+00:00', %s)), link_type
             ORDER BY date ASC",
            $tz_offset, $since, $tz_offset
        ), ARRAY_A );

        // Top search queries (regular searches only, top 20).
        $data['top_searches'] = $wpdb->get_results( $wpdb->prepare(
            "SELECT search_query, COUNT(*) as count,
                    ROUND(AVG(result_count), 0) as avg_results
             FROM {$search}
             WHERE created_at >= %s AND search_query != ''
               AND (search_type = 'search' OR search_type = '' OR search_type IS NULL)
             GROUP BY search_query
             ORDER BY count DESC
             LIMIT 20",
            $since
        ), ARRAY_A );

        // Top AI queries (top 20).
        $data['top_ai_queries'] = $wpdb->get_results( $wpdb->prepare(
            "SELECT search_query, COUNT(*) as count,
                    ROUND(AVG(result_count), 0) as avg_results
             FROM {$search}
             WHERE created_at >= %s AND search_query != '' AND search_type = 'ai'
             GROUP BY search_query
             ORDER BY count DESC
             LIMIT 20",
            $since
        ), ARRAY_A );

        // Zero-result searches (top 10, regular searches only).
        $data['zero_result_searches'] = $wpdb->get_results( $wpdb->prepare(
            "SELECT search_query, COUNT(*) as count
             FROM {$search}
             WHERE created_at >= %s AND result_count = 0 AND search_query != ''
               AND (search_type = 'search' OR search_type = '' OR search_type IS NULL)
             GROUP BY search_query
             ORDER BY count DESC
             LIMIT 10",
            $since
        ), ARRAY_A );

        // Most used filters.
        $data['filter_usage'] = $wpdb->get_results( $wpdb->prepare(
            "SELECT filters_json, COUNT(*) as count
             FROM {$search}
             WHERE created_at >= %s AND filters_json != '{}' AND filters_json != ''
             GROUP BY filters_json
             ORDER BY count DESC
             LIMIT 50",
            $since
        ), ARRAY_A );

        // Search volume daily (in site timezone).
        $data['searches_daily'] = $wpdb->get_results( $wpdb->prepare(
            "SELECT DATE(CONVERT_TZ(created_at, '+00:00', %s)) as date, COUNT(*) as count
             FROM {$search} WHERE created_at >= %s
             GROUP BY DATE(CONVERT_TZ(created_at, '+00:00', %s))
             ORDER BY date ASC",
            $tz_offset, $since, $tz_offset
        ), ARRAY_A );

        // Summary totals.
        $total_searches = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$search} WHERE created_at >= %s AND (search_type = 'search' OR search_type = '' OR search_type IS NULL)", $since
        ) );
        $total_ai = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$search} WHERE created_at >= %s AND search_type = 'ai'", $since
        ) );

        $data['summary'] = array(
            'total_clicks'    => (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$clicks} WHERE created_at >= %s", $since
            ) ),
            'unique_clickers' => (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT session_hash) FROM {$clicks} WHERE created_at >= %s", $since
            ) ),
            'total_searches'  => $total_searches,
            'total_ai_queries' => $total_ai,
            'unique_searchers' => (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT session_hash) FROM {$search} WHERE created_at >= %s", $since
            ) ),
        );

        return $data;
    }

    /**
     * Delete analytics events older than the retention period.
     *
     * @param int|null $days Retention period in days. Reads from settings if null.
     * @return array { 'deleted_clicks' => int, 'deleted_searches' => int }
     */
    public static function cleanup_analytics( $days = null ) {
        global $wpdb;

        if ( $days === null ) {
            $settings = get_option( 'rtg_settings', array() );
            $days = intval( $settings['analytics_retention_days'] ?? 90 );
        }

        $days   = max( 7, min( 365, $days ) );
        $clicks = self::click_events_table();
        $search = self::search_events_table();
        $cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

        $deleted_clicks = $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$clicks} WHERE created_at < %s", $cutoff
        ) );

        $deleted_searches = $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$search} WHERE created_at < %s", $cutoff
        ) );

        return array(
            'deleted_clicks'   => (int) $deleted_clicks,
            'deleted_searches' => (int) $deleted_searches,
        );
    }

    /* ---------------------------------------------------------------------
     * Saved tires (2.14.0)
     *
     * A member's shortlist: one row per member and tire, kept with the
     * price on the day it was saved so the saved page can say "down $12
     * since you saved it". Members only: a guest has no row to hang it on.
     * ------------------------------------------------------------------ */

    /**
     * Save a tire for a member. Saving one already saved is a no-op that
     * keeps the original date and price.
     *
     * @param int    $user_id WordPress user ID.
     * @param string $tire_id Tire identifier (validated by the caller).
     * @return bool True when the tire is saved after the call.
     */
    public static function save_tire( $user_id, $tire_id ) {
        global $wpdb;
        $user_id = absint( $user_id );
        if ( ! $user_id || ! self::validate_tire_id( $tire_id ) ) {
            return false;
        }
        $tire = self::get_tire( $tire_id );
        if ( ! $tire ) {
            return false;
        }
        if ( self::is_tire_saved( $user_id, $tire_id ) ) {
            return true;
        }
        $ok = $wpdb->insert(
            self::saved_tires_table(),
            array(
                'user_id'       => $user_id,
                'tire_id'       => $tire_id,
                'price_at_save' => (float) ( $tire['price'] ?? 0 ),
                'created_at'    => current_time( 'mysql' ),
            ),
            array( '%d', '%s', '%f', '%s' )
        );
        return false !== $ok;
    }

    /**
     * Take a tire off a member's list.
     *
     * @return bool True when a row was removed.
     */
    public static function unsave_tire( $user_id, $tire_id ) {
        global $wpdb;
        $user_id = absint( $user_id );
        if ( ! $user_id || ! self::validate_tire_id( $tire_id ) ) {
            return false;
        }
        $n = $wpdb->delete( self::saved_tires_table(), array( 'user_id' => $user_id, 'tire_id' => $tire_id ), array( '%d', '%s' ) );
        return (int) $n > 0;
    }

    public static function is_tire_saved( $user_id, $tire_id ) {
        global $wpdb;
        $user_id = absint( $user_id );
        if ( ! $user_id || ! self::validate_tire_id( $tire_id ) ) {
            return false;
        }
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM ' . self::saved_tires_table() . ' WHERE user_id = %d AND tire_id = %s',
            $user_id,
            $tire_id
        ) ) > 0;
    }

    /**
     * The tire IDs a member has saved, newest first. What the guide's cards
     * and the "Saved" filter read.
     *
     * @return string[]
     */
    public static function get_saved_tire_ids( $user_id ) {
        global $wpdb;
        $user_id = absint( $user_id );
        if ( ! $user_id ) {
            return array();
        }
        $ids = $wpdb->get_col( $wpdb->prepare(
            'SELECT tire_id FROM ' . self::saved_tires_table() . ' WHERE user_id = %d ORDER BY created_at DESC, id DESC',
            $user_id
        ) );
        return array_values( array_map( 'strval', (array) $ids ) );
    }

    public static function get_saved_count( $user_id ) {
        global $wpdb;
        $user_id = absint( $user_id );
        if ( ! $user_id ) {
            return 0;
        }
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM ' . self::saved_tires_table() . ' WHERE user_id = %d',
            $user_id
        ) );
    }

    /**
     * A member's saved tires with what the saved page shows: the tire's
     * current row, when it was saved, the price then, and its rating. A
     * tire deleted from the guide drops out of the list (inner join).
     *
     * @return array[] Each: tire columns + saved_at, price_at_save, rating_average, rating_count.
     */
    public static function get_saved_tires( $user_id ) {
        global $wpdb;
        $user_id = absint( $user_id );
        if ( ! $user_id ) {
            return array();
        }
        $saved = self::saved_tires_table();
        $tires = self::tires_table();
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT t.*, s.created_at AS saved_at, s.price_at_save
             FROM {$saved} s
             INNER JOIN {$tires} t ON t.tire_id = s.tire_id
             WHERE s.user_id = %d
             ORDER BY s.created_at DESC, s.id DESC",
            $user_id
        ), ARRAY_A );
        if ( empty( $rows ) ) {
            return array();
        }
        $ratings = self::get_tire_ratings( array_column( $rows, 'tire_id' ) );
        foreach ( $rows as &$row ) {
            $r = $ratings[ $row['tire_id'] ] ?? array();
            $row['rating_average'] = (float) ( $r['average'] ?? 0 );
            $row['rating_count']   = (int) ( $r['count'] ?? 0 );
            $row['review_count']   = (int) ( $r['review_count'] ?? 0 );
        }
        return $rows;
    }
}
