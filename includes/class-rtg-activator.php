<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class RTG_Activator {

    /**
     * Current database schema version.
     * Increment this whenever a migration is added.
     */
    const DB_VERSION = 33;

    public static function activate() {
        self::create_tables();
        self::run_migrations();
        update_option( 'rtg_version', RTG_VERSION );
        update_option( 'rtg_flush_rewrite', 1 );
    }

    /**
     * Run on plugins_loaded to apply pending migrations on update.
     */
    public static function maybe_upgrade() {
        $installed_db = (int) get_option( 'rtg_db_version', 0 );
        if ( $installed_db >= self::DB_VERSION ) {
            return;
        }

        // Every request after a plugin update lands here until the version
        // option catches up; without a lock, concurrent requests each ran
        // the same ALTERs. Whoever holds the lock migrates; the rest skip
        // and find the work done on their next request.
        if ( ! RTG_Lock::acquire( 'db_upgrade', 5 * MINUTE_IN_SECONDS ) ) {
            return;
        }

        try {
            self::create_tables();
            self::run_migrations();
        } finally {
            RTG_Lock::release( 'db_upgrade' );
        }
    }

    /**
     * Create or update tables via dbDelta (idempotent).
     */
    private static function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $tires_table         = $wpdb->prefix . 'rtg_tires';
        $ratings_table       = $wpdb->prefix . 'rtg_ratings';
        $wheels_table        = $wpdb->prefix . 'rtg_wheels';
        $click_events_table  = $wpdb->prefix . 'rtg_click_events';
        $search_events_table = $wpdb->prefix . 'rtg_search_events';
        $candidates_table    = $wpdb->prefix . 'rtg_tire_candidates';
        $saved_table         = $wpdb->prefix . 'rtg_saved_tires';

        $sql = "CREATE TABLE {$wheels_table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL DEFAULT '',
            stock_size VARCHAR(30) NOT NULL DEFAULT '',
            alt_sizes VARCHAR(200) NOT NULL DEFAULT '',
            image TEXT NOT NULL,
            vehicles VARCHAR(200) NOT NULL DEFAULT '',
            source VARCHAR(20) NOT NULL DEFAULT 'oem',
            fitment_note VARCHAR(255) NOT NULL DEFAULT '',
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_sort_order (sort_order)
        ) $charset_collate;

        CREATE TABLE {$tires_table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            tire_id VARCHAR(50) NOT NULL,
            size VARCHAR(30) NOT NULL DEFAULT '',
            diameter VARCHAR(20) NOT NULL DEFAULT '',
            brand VARCHAR(100) NOT NULL DEFAULT '',
            model VARCHAR(200) NOT NULL DEFAULT '',
            model_aliases TEXT NOT NULL,
            category VARCHAR(50) NOT NULL DEFAULT '',
            price DECIMAL(8,2) NOT NULL DEFAULT 0,
            mileage_warranty INT UNSIGNED NOT NULL DEFAULT 0,
            weight_lb DECIMAL(5,1) NOT NULL DEFAULT 0,
            three_pms VARCHAR(10) NOT NULL DEFAULT 'No',
            tread VARCHAR(20) NOT NULL DEFAULT '',
            load_index VARCHAR(20) NOT NULL DEFAULT '',
            max_load_lb INT UNSIGNED NOT NULL DEFAULT 0,
            load_range VARCHAR(10) NOT NULL DEFAULT '',
            speed_rating VARCHAR(20) NOT NULL DEFAULT '',
            psi VARCHAR(10) NOT NULL DEFAULT '',
            utqg VARCHAR(30) NOT NULL DEFAULT '',
            tags VARCHAR(500) NOT NULL DEFAULT '',
            link TEXT NOT NULL,
            image TEXT NOT NULL,
            slug VARCHAR(200) NOT NULL DEFAULT '',
            bundle_link TEXT NOT NULL,
            review_link TEXT NOT NULL,
            roamer_tire_id VARCHAR(100) NOT NULL DEFAULT '',
            roamer_efficiency DECIMAL(4,2) NOT NULL DEFAULT 0,
            roamer_total_km DECIMAL(10,1) NOT NULL DEFAULT 0,
            roamer_vehicle_count INT UNSIGNED NOT NULL DEFAULT 0,
            roamer_vehicle_breakdown TEXT,
            roamer_synced_at DATETIME NULL DEFAULT NULL,
            price_source VARCHAR(100) NOT NULL DEFAULT '',
            price_synced_at DATETIME NULL DEFAULT NULL,
            stock_status VARCHAR(20) NOT NULL DEFAULT '',
            stock_checked_at DATETIME NULL DEFAULT NULL,
            stock_alt_retailer VARCHAR(100) NOT NULL DEFAULT '',
            stock_alt_link TEXT,
            discontinued TINYINT(1) NOT NULL DEFAULT 0,
            replaced_by VARCHAR(50) NOT NULL DEFAULT '',
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY tire_id (tire_id),
            KEY idx_size (size),
            KEY idx_brand (brand),
            KEY idx_category (category),
            KEY idx_price (price),
            KEY idx_warranty (mileage_warranty),
            KEY idx_weight (weight_lb),
            KEY idx_roamer_tire_id (roamer_tire_id),
            KEY idx_slug (slug),
            KEY idx_roamer_efficiency (roamer_efficiency),
            KEY idx_created_at (created_at)
        ) $charset_collate;

        CREATE TABLE {$ratings_table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            tire_id VARCHAR(50) NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            rating TINYINT UNSIGNED NOT NULL,
            review_title VARCHAR(200) NOT NULL DEFAULT '',
            review_text TEXT NOT NULL,
            review_status VARCHAR(20) NOT NULL DEFAULT 'approved',
            guest_name VARCHAR(100) NOT NULL DEFAULT '',
            guest_email VARCHAR(254) NOT NULL DEFAULT '',
            vehicle VARCHAR(10) NOT NULL DEFAULT '',
            miles INT UNSIGNED NOT NULL DEFAULT 0,
            is_owner TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            rating_range TINYINT UNSIGNED NULL DEFAULT NULL,
            rating_noise TINYINT UNSIGNED NULL DEFAULT NULL,
            rating_comfort TINYINT UNSIGNED NULL DEFAULT NULL,
            rating_wet TINYINT UNSIGNED NULL DEFAULT NULL,
            rating_snow TINYINT UNSIGNED NULL DEFAULT NULL,
            rating_wear TINYINT UNSIGNED NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY user_tire (user_id, tire_id, guest_email),
            KEY idx_tire_id (tire_id),
            KEY idx_guest_email (guest_email),
            KEY idx_review_status (review_status)
        ) $charset_collate;

        CREATE TABLE {$click_events_table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            tire_id VARCHAR(50) NOT NULL,
            link_type VARCHAR(20) NOT NULL DEFAULT 'purchase',
            session_hash VARCHAR(64) NOT NULL DEFAULT '',
            referrer_url VARCHAR(500) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_tire_id (tire_id),
            KEY idx_link_type (link_type),
            KEY idx_created_at (created_at),
            KEY idx_session_date (session_hash, created_at)
        ) $charset_collate;

        CREATE TABLE {$search_events_table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            search_query VARCHAR(200) NOT NULL DEFAULT '',
            filters_json VARCHAR(1000) NOT NULL DEFAULT '',
            sort_by VARCHAR(30) NOT NULL DEFAULT '',
            result_count INT UNSIGNED NOT NULL DEFAULT 0,
            search_type VARCHAR(10) NOT NULL DEFAULT 'search',
            session_hash VARCHAR(64) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_created_at (created_at),
            KEY idx_search_query (search_query(50)),
            KEY idx_search_type (search_type),
            KEY idx_session_date (session_hash, created_at)
        ) $charset_collate;

        CREATE TABLE {$candidates_table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            source VARCHAR(30) NOT NULL DEFAULT '',
            advertiser_id VARCHAR(50) NOT NULL DEFAULT '',
            advertiser_name VARCHAR(100) NOT NULL DEFAULT '',
            external_id VARCHAR(191) NOT NULL DEFAULT '',
            brand VARCHAR(100) NOT NULL DEFAULT '',
            model VARCHAR(200) NOT NULL DEFAULT '',
            size VARCHAR(30) NOT NULL DEFAULT '',
            load_index VARCHAR(20) NOT NULL DEFAULT '',
            load_range VARCHAR(10) NOT NULL DEFAULT '',
            speed_rating VARCHAR(20) NOT NULL DEFAULT '',
            price DECIMAL(8,2) NOT NULL DEFAULT 0,
            availability VARCHAR(30) NOT NULL DEFAULT '',
            link TEXT NOT NULL,
            image TEXT NOT NULL,
            match_key VARCHAR(191) NOT NULL DEFAULT '',
            qualifies TINYINT(1) NOT NULL DEFAULT 0,
            fail_reasons TEXT,
            matched_tire_id VARCHAR(50) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'new',
            fits_vehicles VARCHAR(100) NOT NULL DEFAULT '',
            raw_json LONGTEXT,
            first_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reviewed_at DATETIME NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY source_product (source, advertiser_id, external_id(100)),
            KEY idx_status (status),
            KEY idx_qualifies (qualifies),
            KEY idx_match_key (match_key),
            KEY idx_first_seen (first_seen_at),
            KEY idx_fits_vehicles (fits_vehicles)
        ) $charset_collate;";

        // Saved tires: one row per member and tire, with the price on the
        // day they saved it so the saved page can say when it has dropped.
        $sql .= "
        CREATE TABLE {$saved_table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            tire_id VARCHAR(50) NOT NULL,
            price_at_save DECIMAL(10,2) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY user_tire (user_id, tire_id),
            KEY idx_tire_id (tire_id),
            KEY idx_user_id (user_id)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Run numbered migrations sequentially.
     * Each migration only runs once — the current version is stored in rtg_db_version.
     */
    private static function run_migrations() {
        $installed_db = (int) get_option( 'rtg_db_version', 0 );

        $migrations = array(
            1 => 'migrate_1_initial_schema',
            2 => 'migrate_2_add_tags_index',
            3 => 'migrate_3_create_wheels_table',
            4 => 'migrate_4_add_review_link',
            5 => 'migrate_5_add_review_text',
            6 => 'migrate_6_add_review_status',
            7 => 'migrate_7_create_favorites_table',
            8 => 'migrate_8_create_click_events_table',
            9 => 'migrate_9_create_search_events_table',
            10 => 'migrate_10_add_search_type_column',
            11 => 'migrate_11_add_guest_review_columns',
            12 => 'migrate_12_add_roamer_columns',
            13 => 'migrate_13_roamer_drop_sessions_add_breakdown',
            14 => 'migrate_14_ensure_vehicle_breakdown_column',
            // Note: migration 15 (add roamer_crr) was shipped in 1.50.0 then
            // reverted. Migration 16 drops the column on sites that ran 15.
            16 => 'migrate_16_drop_roamer_crr',
            17 => 'migrate_17_add_slug_column',
            18 => 'migrate_18_create_candidates_table',
            19 => 'migrate_19_add_candidate_fits_vehicles',
            20 => 'migrate_20_add_tire_price_source',
            21 => 'migrate_21_add_model_aliases',
            22 => 'migrate_22_remove_retired_features',
            23 => 'migrate_23_add_sort_and_status_indexes',
            24 => 'migrate_24_register_whats_new_route',
            25 => 'migrate_25_add_review_detail_columns',
            26 => 'migrate_26_add_wheel_source',
            27 => 'migrate_27_drop_efficiency_score',
            28 => 'migrate_28_hide_uncovered_brands',
            29 => 'migrate_29_add_candidate_availability',
            30 => 'migrate_30_add_tire_stock',
            31 => 'migrate_31_create_saved_tires_table',
            32 => 'migrate_32_add_discontinued',
            33 => 'migrate_33_drop_default_theme_colors',
        );

        foreach ( $migrations as $version => $method ) {
            if ( $installed_db < $version && method_exists( __CLASS__, $method ) ) {
                call_user_func( array( __CLASS__, $method ) );
                update_option( 'rtg_db_version', $version );
            }
        }
    }


    /**
     * The guide's own dark colors, the fallbacks in rivian-tires.css. A saved
     * theme color is printed inline on :root and wins in both modes, so only
     * colors that differ from these are kept.
     */
    public static function default_theme_colors() {
        return array(
            'accent'       => '#fba919',
            'accent_hover' => '#ffbe4a',
            'bg_primary'   => '#16191e',
            'bg_card'      => '#16191e',
            'bg_input'     => '#3a3e45',
            'bg_deep'      => '#121418',
            'text_primary' => '#ece9e4',
            'text_light'   => '#f6f4f0',
            'text_muted'   => '#a6a39c',
            'text_heading' => '#f6f4f0',
            'border'       => '#3a3e45',
            'star_filled'  => '#fba919',
            'star_user'    => '#4ade80',
            'star_empty'   => '#2c2f34',
        );
    }

    /**
     * Keep only the theme colors someone actually changed.
     *
     * @param array $colors Saved colors, key => hex.
     * @param array $also   Extra values per key to treat as default.
     * @return array
     */
    public static function custom_theme_colors( $colors, $also = array() ) {
        $defaults = self::default_theme_colors();
        $out      = array();
        foreach ( (array) $colors as $key => $hex ) {
            if ( ! isset( $defaults[ $key ] ) || ! is_string( $hex ) ) {
                continue;
            }
            $hex = strtolower( $hex );
            if ( $hex === $defaults[ $key ] || ( isset( $also[ $key ] ) && $hex === $also[ $key ] ) ) {
                continue;
            }
            $out[ $key ] = $hex;
        }
        return $out;
    }

    /**
     * Migration 33: drop saved theme colors that are only the defaults. The
     * Settings page used to save all 14 swatches, which pinned the dark colors
     * inline and kept the guide from following the site's light and dark
     * tokens. The old form defaults count as defaults too.
     */
    private static function migrate_33_drop_default_theme_colors() {
        $settings = get_option( 'rtg_settings', array() );
        if ( ! is_array( $settings ) || empty( $settings['theme_colors'] ) ) {
            return;
        }
        $old_form_defaults = array(
            'accent_hover' => '#fba919',
            'text_light'   => '#ece9e4',
            'text_muted'   => '#ece9e4',
            'text_heading' => '#ece9e4',
        );
        $settings['theme_colors'] = self::custom_theme_colors( $settings['theme_colors'], $old_form_defaults );
        update_option( 'rtg_settings', $settings );
    }

    // --- Individual migrations ---

    /**
     * Migration 1: Initial schema.
     * No-op since dbDelta handles table creation, but marks the baseline.
     */
    private static function migrate_1_initial_schema() {
        // Baseline — tables created by dbDelta above.
    }

    /**
     * Migration 2: Add index on tags column for server-side tag filtering.
     */
    private static function migrate_2_add_tags_index() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tires';

        // Only add if not already present.
        $indexes = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'idx_tags'" );
        if ( empty( $indexes ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD KEY idx_tags (tags(100))" );
        }
    }

    /**
     * Migration 3: Create wheels table for stock wheel guide.
     * Table creation handled by dbDelta above; this marks the migration.
     */
    private static function migrate_3_create_wheels_table() {
        // Table created by dbDelta above.
    }

    /**
     * Migration 4: Add review_link column for linking tire reviews (articles/videos).
     * Column creation handled by dbDelta above; this marks the migration.
     */
    private static function migrate_4_add_review_link() {
        // Column added by dbDelta above.
    }

    /**
     * Migration 5: Add review_title and review_text columns for user text reviews.
     * Columns added by dbDelta above; this marks the migration.
     */
    private static function migrate_5_add_review_text() {
        // Columns added by dbDelta above.
    }

    /**
     * Migration 6: Add review_status column for review moderation.
     * Column added by dbDelta above; existing reviews default to 'approved'.
     */
    private static function migrate_6_add_review_status() {
        // Column added by dbDelta above with DEFAULT 'approved',
        // so all existing rows are automatically approved.
    }

    /**
     * Migration 7: once created the favorites table for user wishlists.
     * The feature was removed in 1.90.0 and the table is no longer created;
     * uninstall.php drops it on sites that still carry it. The slot stays so
     * the numbered sequence is unbroken.
     */
    private static function migrate_7_create_favorites_table() {
        // No-op since 1.90.0.
    }

    /**
     * Migration 8: Create click events table for affiliate click tracking.
     * Table creation handled by dbDelta above; this marks the migration.
     */
    private static function migrate_8_create_click_events_table() {
        // Table created by dbDelta above.
    }

    /**
     * Migration 9: Create search events table for search analytics.
     * Table creation handled by dbDelta above; this marks the migration.
     */
    private static function migrate_9_create_search_events_table() {
        // Table created by dbDelta above.
    }

    /**
     * Migration 10: Add search_type column to distinguish regular searches from AI queries.
     * Column added by dbDelta above; this marks the migration.
     */
    private static function migrate_10_add_search_type_column() {
        // Column added by dbDelta above with DEFAULT 'search',
        // so all existing rows are automatically tagged as regular searches.
    }

    /**
     * Migration 11: Add guest_name and guest_email columns for guest reviews,
     * and update the unique key to allow multiple guests per tire.
     *
     * Columns added by dbDelta above. This migration handles the unique key
     * change which dbDelta cannot do automatically.
     */
    private static function migrate_11_add_guest_review_columns() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_ratings';

        // Drop the old unique key (user_id, tire_id) and add the new one
        // that includes guest_email so different guests can review the same tire.
        $indexes = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'user_tire'" );
        if ( ! empty( $indexes ) ) {
            $wpdb->query( "ALTER TABLE {$table} DROP INDEX user_tire" );
            $wpdb->query( "ALTER TABLE {$table} ADD UNIQUE KEY user_tire (user_id, tire_id, guest_email)" );
        }
    }

    /**
     * Migration 12: Add Roamer real-world efficiency columns.
     * Columns added by dbDelta above; this marks the migration.
     */
    private static function migrate_12_add_roamer_columns() {
        // Columns added by dbDelta above.
    }

    /**
     * Migration 13: Replace roamer_session_count with roamer_vehicle_breakdown.
     * The Roamer feed no longer provides driving session counts; instead it
     * provides total_distance_km (already stored) and a vehicle_breakdown
     * object. dbDelta cannot drop columns, so we handle removal manually.
     */
    private static function migrate_13_roamer_drop_sessions_add_breakdown() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tires';

        // Drop the obsolete session_count column.
        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
        if ( in_array( 'roamer_session_count', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} DROP COLUMN roamer_session_count" );
        }

        // Explicitly add vehicle_breakdown column if dbDelta missed it
        // (TEXT columns with DEFAULT can fail on older MySQL/MariaDB).
        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
        if ( ! in_array( 'roamer_vehicle_breakdown', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN roamer_vehicle_breakdown TEXT AFTER roamer_vehicle_count" );
        }
    }

    /**
     * Migration 14: Ensure roamer_vehicle_breakdown column exists.
     * Migration 13 relied on dbDelta to add the TEXT column, which can
     * fail silently on MySQL < 8.0.13 (TEXT DEFAULT not supported).
     * This migration is a safety net for sites that already ran 13.
     */
    private static function migrate_14_ensure_vehicle_breakdown_column() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tires';

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
        if ( ! in_array( 'roamer_vehicle_breakdown', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN roamer_vehicle_breakdown TEXT AFTER roamer_vehicle_count" );
        }
    }

    /**
     * Migration 16: Drop the roamer_crr column.
     * The rolling-resistance estimate (added by the reverted migration 15 in
     * 1.50.0) was removed in 1.50.2. This drops the now-unused column on any
     * site that ran migration 15 before the rollback.
     */
    private static function migrate_16_drop_roamer_crr() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tires';

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
        if ( in_array( 'roamer_crr', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} DROP COLUMN roamer_crr" );
        }
    }

    /**
     * Migration 17: Add the slug column for individual tire pages, backfill
     * slugs for all existing tires, and flag a rewrite-rule flush so the new
     * /{slug}/{tire}/ route registers on this request.
     *
     * dbDelta adds the column and index above; the explicit ALTERs here are a
     * safety net for environments where dbDelta misses them.
     */
    private static function migrate_17_add_slug_column() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tires';

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
        if ( ! in_array( 'slug', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN slug VARCHAR(200) NOT NULL DEFAULT '' AFTER image" );
        }

        $indexes = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'idx_slug'" );
        if ( empty( $indexes ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD KEY idx_slug (slug)" );
        }

        RTG_Database::backfill_slugs();

        // Register the new rewrite rule on this request.
        update_option( 'rtg_flush_rewrite', 1 );
    }

    /**
     * Migration 18: Create the tire candidates table used by catalog sync.
     *
     * dbDelta above normally creates it. This is the same safety net as
     * migrations 13, 14 and 17: dbDelta can silently skip a table, and the
     * migration loop records version 18 either way, so a site it skipped would
     * never retry and every sync would fail against a missing table.
     */
    private static function migrate_18_create_candidates_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tire_candidates';

        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $exists === $table ) {
            return;
        }

        $charset_collate = $wpdb->get_charset_collate();

        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS {$table} (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                source VARCHAR(30) NOT NULL DEFAULT '',
                advertiser_id VARCHAR(50) NOT NULL DEFAULT '',
                advertiser_name VARCHAR(100) NOT NULL DEFAULT '',
                external_id VARCHAR(191) NOT NULL DEFAULT '',
                brand VARCHAR(100) NOT NULL DEFAULT '',
                model VARCHAR(200) NOT NULL DEFAULT '',
                size VARCHAR(30) NOT NULL DEFAULT '',
                load_index VARCHAR(20) NOT NULL DEFAULT '',
                load_range VARCHAR(10) NOT NULL DEFAULT '',
                speed_rating VARCHAR(20) NOT NULL DEFAULT '',
                price DECIMAL(8,2) NOT NULL DEFAULT 0,
                availability VARCHAR(30) NOT NULL DEFAULT '',
                link TEXT NOT NULL,
                image TEXT NOT NULL,
                match_key VARCHAR(191) NOT NULL DEFAULT '',
                qualifies TINYINT(1) NOT NULL DEFAULT 0,
                fail_reasons TEXT,
                matched_tire_id VARCHAR(50) NOT NULL DEFAULT '',
                status VARCHAR(20) NOT NULL DEFAULT 'new',
                fits_vehicles VARCHAR(100) NOT NULL DEFAULT '',
                raw_json LONGTEXT,
                first_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                reviewed_at DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY source_product (source, advertiser_id, external_id(100)),
                KEY idx_status (status),
                KEY idx_qualifies (qualifies),
                KEY idx_match_key (match_key),
                KEY idx_first_seen (first_seen_at),
                KEY idx_fits_vehicles (fits_vehicles)
            ) {$charset_collate}"
        );
    }

    /**
     * Migration 19: Record which Rivian platforms each candidate is legal on.
     *
     * Size and load index used to be judged as two independent gates, which
     * could not express that an R1 fitment at load index 114 clears a global
     * floor of 112 while being illegal on the only vehicle taking that size.
     * Candidates now carry the vehicles they actually fit, so the review queue
     * can be filtered by platform.
     *
     * Existing rows are left blank and repopulate on the next discovery run;
     * backfilling here would mean re-qualifying every row against rules the
     * next run applies anyway.
     */
    private static function migrate_19_add_candidate_fits_vehicles() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tire_candidates';

        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $exists !== $table ) {
            return;
        }

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
        if ( ! in_array( 'fits_vehicles', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN fits_vehicles VARCHAR(100) NOT NULL DEFAULT '' AFTER status" );
        }

        $indexes = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'idx_fits_vehicles'" );
        if ( empty( $indexes ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD KEY idx_fits_vehicles (fits_vehicles)" );
        }
    }

    /**
     * Migration 20: Record where each tire's price came from, and when.
     *
     * The daily catalog sync can refresh prices from the retailer a tire's
     * affiliate link points to. Without recording the source, a price on the
     * site is indistinguishable from one typed in by hand, so there is no way
     * to tell a stale manual figure from a fresh synced one — or to notice
     * that syncing quietly stopped working for a tire.
     */
    private static function migrate_20_add_tire_price_source() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tires';

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );

        if ( ! in_array( 'price_source', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN price_source VARCHAR(100) NOT NULL DEFAULT '' AFTER roamer_synced_at" );
        }
        if ( ! in_array( 'price_synced_at', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN price_synced_at DATETIME NULL DEFAULT NULL AFTER price_source" );
        }
    }

    /**
     * Migration 21 (1.74.0): alternate model names on tires.
     *
     * Retailers spell a model their own way — "Ridge Grappler LT" for the
     * guide's "Ridge Grappler" — and matching, coverage and pricing all key
     * on the model. An alias lets the matcher accept the retailer's spelling
     * without renaming what readers see. One alias per line.
     */
    private static function migrate_21_add_model_aliases() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tires';

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );

        if ( ! in_array( 'model_aliases', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN model_aliases TEXT NOT NULL AFTER model" );
        }
    }

    /**
     * Migration 22 (1.75.0): sweep up after retired features.
     *
     * Three things left the plugin in 1.75.0 — the direct-lookup pass (its
     * keyword form cannot beat CJ's ranking), the Google category filter (a
     * documented trap: Tire Rack sends no category, so applying one drops the
     * retailer), and the JSON fixture source (dev scaffolding whose bundled
     * sample seeded "Sample Retailer" rows into real queues). Their stored
     * leftovers go with them, so no orphaned option or demo row outlives the
     * code that understood it.
     */
    private static function migrate_22_remove_retired_features() {
        global $wpdb;

        delete_option( 'rtg_cj_targeted_cursor' );

        $settings = get_option( 'rtg_settings', array() );
        if ( is_array( $settings ) ) {
            unset(
                $settings['cj_targeted_enabled'],
                $settings['cj_targeted_budget'],
                $settings['cj_targeted_limit'],
                $settings['cj_category_names'],
                $settings['catalog_fixture_url']
            );
            update_option( 'rtg_settings', $settings );
        }

        $candidates = $wpdb->prefix . 'rtg_tire_candidates';
        $exists     = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $candidates ) );

        if ( $exists === $candidates ) {
            // Demo rows are identifiable by their source, whatever status a
            // human may have set on one — they never described a real product.
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$candidates} WHERE source = %s", 'fixture' ) );
        }
    }

    /**
     * Migration 23: Index the columns the guide actually sorts and filters on.
     *
     * `roamer_efficiency` is the default sort for both the AJAX and REST
     * listings and `created_at` backs the "newest" sort, yet neither was
     * indexed — every server-side page was a filesort. Review moderation
     * filters on `review_status` with no index, and the search-analytics
     * dedup probe filters on `session_hash` (the click table got that index;
     * the search table never did).
     *
     * dbDelta adds these from the schema above; the explicit ALTERs are the
     * same safety net as migration 17.
     */
    private static function migrate_23_add_sort_and_status_indexes() {
        global $wpdb;

        $wanted = array(
            $wpdb->prefix . 'rtg_tires'         => array(
                'idx_roamer_efficiency' => 'roamer_efficiency',
                'idx_created_at'        => 'created_at',
            ),
            $wpdb->prefix . 'rtg_ratings'       => array(
                'idx_review_status' => 'review_status',
            ),
            $wpdb->prefix . 'rtg_search_events' => array(
                'idx_session_date' => 'session_hash, created_at',
            ),
        );

        foreach ( $wanted as $table => $indexes ) {
            $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
            if ( $exists !== $table ) {
                continue;
            }
            foreach ( $indexes as $name => $columns ) {
                $present = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $name ) );
                if ( empty( $present ) ) {
                    $wpdb->query( "ALTER TABLE {$table} ADD KEY {$name} ({$columns})" );
                }
            }
        }
    }
    /**
     * Migration 24: Flush rewrite rules so /tire-guide/whats-new/ resolves.
     *
     * No schema change. The "What's new" page is a rewrite rule, and a site
     * updated in place never re-activates the plugin, so nothing else would
     * register it. Same one-shot flag activation sets.
     */
    private static function migrate_24_register_whats_new_route() {
        update_option( 'rtg_flush_rewrite', 1 );
    }

    /**
     * Migration 25: what a review knows beyond one star.
     *
     * Adds vehicle, miles on the set, the owner flag, and six nullable
     * per-axis ratings (range, noise, comfort, wet, snow, wear) to the
     * ratings table. Columns are added by dbDelta above; this marks the
     * migration. Existing rows keep '' / 0 / NULL, which the page reads
     * as "not answered".
     */
    private static function migrate_25_add_review_detail_columns() {
        // Columns added by dbDelta above.
    }

    /**
     * Migration 26: Wheels carry where they come from.
     *
     * `source` is 'oem' for every wheel Rivian sells and 'third_party' for
     * an aftermarket setup the guide lists so owners who bought one can
     * find tires for it; `fitment_note` is the one sentence shown beside
     * those sizes. Columns added by dbDelta above; the 'oem' default keeps
     * every existing row exactly as it was.
     */
    private static function migrate_26_add_wheel_source() {
        // Columns added by dbDelta above.
    }

    /**
     * Migration 27 (2.6.0): drop the calculated efficiency score and grade.
     *
     * The formula-derived 0-100 score and its A-F grade left the guide's
     * cards in 1.51.0 and the admin form in 1.58.0; the columns kept being
     * written on every save for nothing. Real-world efficiency from Rivian
     * Roamer (roamer_efficiency) is unrelated and stays.
     */
    private static function migrate_27_drop_efficiency_score() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tires';

        $indexes = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'idx_efficiency'" );
        if ( ! empty( $indexes ) ) {
            $wpdb->query( "ALTER TABLE {$table} DROP INDEX idx_efficiency" );
        }

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
        foreach ( array( 'efficiency_score', 'efficiency_grade' ) as $col ) {
            if ( in_array( $col, $cols, true ) ) {
                $wpdb->query( "ALTER TABLE {$table} DROP COLUMN {$col}" );
            }
        }
    }

    /**
     * Migration 28 (2.6.1): the discovery queue lists only brands on the list.
     *
     * The brand policy gains "hide", and it becomes the policy: an uncovered
     * brand is never stored by the sweep, and the rows earlier sweeps stored
     * for such brands go now, so the queue is right today rather than after
     * the next nightly run. Imported rows stay; they are guide tires.
     */
    private static function migrate_28_hide_uncovered_brands() {
        global $wpdb;

        $settings = get_option( 'rtg_settings', array() );
        if ( ! is_array( $settings ) ) {
            $settings = array();
        }
        $settings['catalog_brand_policy'] = RTG_Tire_Qualifier::BRAND_POLICY_HIDE;
        update_option( 'rtg_settings', $settings );

        $candidates = $wpdb->prefix . 'rtg_tire_candidates';
        $exists     = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $candidates ) );
        if ( $exists === $candidates ) {
            RTG_Candidates::purge_uncovered_brands( RTG_Admin::get_dropdown_options( 'brands' ) );
        }
    }

    /**
     * Migration 29 (2.9.0): candidates record the retailer's stock wording.
     *
     * The CJ query has asked for `availability` all along; nothing read it,
     * so the review queue offered tires that could not be bought. Each
     * candidate now carries it in a column of its own, and a qualifying
     * listing the retailer calls out of stock is filed as sold out rather
     * than awaiting review.
     *
     * Every sweep stored the untouched product node beside the row for
     * exactly this kind of afterthought, so the column is filled from it
     * here and the queue is right today rather than after the next nightly
     * run. Rows already awaiting review move to the sold-out tab when their
     * stored node says so; a human decision is left where it is.
     */
    private static function migrate_29_add_candidate_availability() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tire_candidates';

        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $exists !== $table ) {
            return;
        }

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
        if ( ! in_array( 'availability', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN availability VARCHAR(30) NOT NULL DEFAULT '' AFTER price" );
        }

        $last_id = 0;
        do {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, status, raw_json FROM {$table} WHERE id > %d AND raw_json LIKE %s ORDER BY id LIMIT 500",
                $last_id,
                '%availability%'
            ), ARRAY_A );

            foreach ( $rows ?: array() as $row ) {
                $last_id = intval( $row['id'] );
                $raw     = json_decode( (string) $row['raw_json'], true );
                if ( ! is_array( $raw ) ) {
                    continue;
                }

                $availability = RTG_Candidates::normalize_availability(
                    $raw['availability'] ?? ( $raw['_source_node']['availability'] ?? '' )
                );
                if ( '' === $availability ) {
                    continue;
                }

                $data    = array( 'availability' => $availability );
                $formats = array( '%s' );
                if ( RTG_Candidates::STATUS_NEW === (string) $row['status'] && RTG_Candidates::is_out_of_stock( $availability ) ) {
                    $data['status'] = RTG_Candidates::STATUS_SOLD_OUT;
                    $formats[]      = '%s';
                }

                $wpdb->update( $table, $data, array( 'id' => $last_id ), $formats, array( '%d' ) );
            }
        } while ( count( $rows ?: array() ) === 500 );

        RTG_Candidates::forget_matched_by_tire();
    }

    /**
     * Migration 30 (2.10.0): each tire records its linked retailer's stock.
     *
     * The nightly run projects the candidates' stock wording onto the guide:
     * whether the retailer the tire links to can sell it, when that was
     * checked, and the other retailer's in-stock tracked listing when it
     * cannot. The columns fill on the next run; the page shows nothing
     * until then, which is the honest state.
     */
    private static function migrate_30_add_tire_stock() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tires';

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );

        if ( ! in_array( 'stock_status', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN stock_status VARCHAR(20) NOT NULL DEFAULT '' AFTER price_synced_at" );
        }
        if ( ! in_array( 'stock_checked_at', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN stock_checked_at DATETIME NULL DEFAULT NULL AFTER stock_status" );
        }
        if ( ! in_array( 'stock_alt_retailer', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN stock_alt_retailer VARCHAR(100) NOT NULL DEFAULT '' AFTER stock_checked_at" );
        }
        if ( ! in_array( 'stock_alt_link', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN stock_alt_link TEXT AFTER stock_alt_retailer" );
        }
    }

    /**
     * Migration 31: saved tires (2.14.0). The table is created by dbDelta
     * above; this marks the migration. Unrelated to the favorites table
     * migration 7 once made and 1.90.0 removed: that one is still dropped
     * by uninstall.php, this one is a new name with a price column.
     */
    private static function migrate_31_create_saved_tires_table() {
        // Table created by dbDelta above.
    }

    /**
     * Migration 32 (2.16.0): a tire can be marked discontinued, with the
     * tire_id of the model that replaced it. Kept rather than deleted so its
     * page and its Roamer efficiency data stay public. Explicit ALTERs like
     * migration 30, in case dbDelta skipped the columns.
     */
    private static function migrate_32_add_discontinued() {
        global $wpdb;
        $table = $wpdb->prefix . 'rtg_tires';

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );

        if ( ! in_array( 'discontinued', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN discontinued TINYINT(1) NOT NULL DEFAULT 0 AFTER stock_alt_link" );
        }
        if ( ! in_array( 'replaced_by', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN replaced_by VARCHAR(50) NOT NULL DEFAULT '' AFTER discontinued" );
        }
    }
}
