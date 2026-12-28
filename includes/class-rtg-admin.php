<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class RTG_Admin {

    /**
     * The capability every admin screen in this plugin is registered under.
     * Named once so the frontend's "can this person edit?" question and the
     * menu's own answer can never drift apart.
     */
    const EDIT_CAPABILITY = 'manage_options';

    /**
     * Whether the current user may edit tires.
     *
     * @return bool
     */
    public static function can_edit_tires() {
        return current_user_can( self::EDIT_CAPABILITY );
    }

    /**
     * The admin edit screen for one tire, addressed by its public tire_id.
     *
     * Keyed on tire_id rather than the row number because that is the
     * identifier the frontend already carries — a card, a tire page, a REST
     * payload all know it, and none of them know the database row.
     *
     * @param string $tire_id Tire identifier.
     * @return string Absolute admin URL.
     */
    public static function tire_edit_url( $tire_id ) {
        return self::tire_edit_url_base() . rawurlencode( (string) $tire_id );
    }

    /**
     * The same URL with the identifier left off, for callers that append one
     * themselves — the guide's cards are built in JavaScript and hold only the
     * tire_id, so they complete this rather than reimplement it.
     *
     * @return string Absolute admin URL ending in "tire_id=".
     */
    public static function tire_edit_url_base() {
        return admin_url( 'admin.php?page=rtg-tire-edit&tire_id=' );
    }

    /**
     * Resolve which tire an edit-screen request is for.
     *
     * The screen has always been addressed by row number ("id"). It now also
     * answers to "tire_id", because every link into it from outside the admin
     * carries that instead. Row number wins when both are given: it is the
     * older contract and the one the form itself posts back.
     *
     * @param array $request Query parameters, typically $_GET.
     * @return array {
     *     @type int        $id   Row id being edited, 0 when adding.
     *     @type array|null $tire The tire row, or null when adding.
     * }
     */
    public static function resolve_edit_target( $request ) {
        $id   = isset( $request['id'] ) ? intval( $request['id'] ) : 0;
        $tire = $id ? RTG_Database::get_tire_by_id( $id ) : null;

        if ( ! $tire && isset( $request['tire_id'] ) ) {
            $tire_id = sanitize_text_field( wp_unslash( $request['tire_id'] ) );

            if ( RTG_Database::validate_tire_id( $tire_id ) ) {
                $tire = RTG_Database::get_tire( $tire_id );
            }
        }

        return array(
            // A tire_id that resolved carries the row number the form posts
            // back, so the save path never learns there were two ways in.
            'id'   => $tire ? intval( $tire['id'] ) : 0,
            'tire' => $tire ?: null,
        );
    }

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'register_menu' ) );
        add_filter( 'parent_file', array( $this, 'highlight_parent_menu' ) );
        add_filter( 'submenu_file', array( $this, 'highlight_submenu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'admin_init', array( $this, 'handle_actions' ) );
        add_action( 'admin_notices', array( $this, 'pending_reviews_notice' ) );
        add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
    }

    /**
     * Show an admin notice when there are pending reviews awaiting moderation.
     */
    public function pending_reviews_notice() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        // Only show on the main dashboard and Tire Guide pages.
        $screen = get_current_screen();
        if ( ! $screen ) {
            return;
        }

        $is_dashboard  = $screen->id === 'dashboard';
        $is_rtg_page   = strpos( $screen->id, 'rtg-' ) !== false;
        $is_review_page = strpos( $screen->id, 'rtg-reviews' ) !== false;

        if ( ! $is_dashboard && ! $is_rtg_page ) {
            return;
        }

        // Don't show on the reviews page itself — they can already see them.
        if ( $is_review_page ) {
            return;
        }

        $counts  = RTG_Database::get_review_status_counts();
        $pending = intval( $counts['pending'] ?? 0 );

        if ( $pending < 1 ) {
            return;
        }

        $url = admin_url( 'admin.php?page=rtg-reviews&status=pending' );
        printf(
            '<div class="notice notice-info is-dismissible"><p><strong>Tire Guide:</strong> You have %s pending %s. <a href="%s">Review now</a></p></div>',
            esc_html( $pending ),
            $pending === 1 ? 'review' : 'reviews',
            esc_url( $url )
        );
    }

    /**
     * Register the Tire Guide dashboard widget.
     */
    public function register_dashboard_widget() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        wp_add_dashboard_widget(
            'rtg_dashboard_widget',
            'Tire Guide — Quick Stats',
            array( $this, 'render_dashboard_widget' )
        );
    }

    /**
     * Render the Tire Guide dashboard widget content.
     */
    public function render_dashboard_widget() {
        $stats = RTG_Database::get_dashboard_stats();

        $total_tires    = intval( $stats['core']['total_tires'] ?? 0 );
        $avg_rating     = floatval( $stats['ratings']['avg_rating'] ?? 0 );
        $total_ratings  = intval( $stats['ratings']['total_ratings'] ?? 0 );
        $pending        = intval( $stats['pending_reviews'] ?? 0 );
        $avg_price      = floatval( $stats['core']['avg_price'] ?? 0 );
        $missing_links  = intval( $stats['core']['missing_links'] ?? 0 );
        $missing_images = intval( $stats['core']['missing_images'] ?? 0 );

        echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px 16px;margin-bottom:12px;">';

        printf(
            '<div><strong>%s</strong><br><span style="font-size:20px;font-weight:600;">%d</span></div>',
            'Total Tires',
            $total_tires
        );

        printf(
            '<div><strong>%s</strong><br><span style="font-size:20px;font-weight:600;">%s / 5</span></div>',
            'Avg Rating',
            $avg_rating > 0 ? number_format( $avg_rating, 1 ) : '—'
        );

        printf(
            '<div><strong>%s</strong><br><span style="font-size:20px;font-weight:600;">%d</span></div>',
            'Total Ratings',
            $total_ratings
        );

        printf(
            '<div><strong>%s</strong><br><span style="font-size:20px;font-weight:600;">$%s</span></div>',
            'Avg Price',
            $avg_price > 0 ? number_format( $avg_price, 0 ) : '—'
        );

        echo '</div>';

        if ( $pending > 0 ) {
            printf(
                '<p style="margin:8px 0;"><span class="dashicons dashicons-warning" style="color:#d63638;"></span> <a href="%s"><strong>%d pending %s</strong></a></p>',
                esc_url( admin_url( 'admin.php?page=rtg-reviews&status=pending' ) ),
                $pending,
                $pending === 1 ? 'review' : 'reviews'
            );
        }

        if ( $missing_links > 0 || $missing_images > 0 ) {
            echo '<p style="margin:4px 0;color:#666;">';
            $notices = array();
            if ( $missing_links > 0 ) {
                $notices[] = sprintf(
                    /* translators: %d is the number of tires missing affiliate links. */
                    _n( '%d missing link', '%d missing links', $missing_links, 'rivian-tire-guide' ),
                    $missing_links
                );
            }
            if ( $missing_images > 0 ) {
                $notices[] = sprintf(
                    /* translators: %d is the number of tires missing images. */
                    _n( '%d missing image', '%d missing images', $missing_images, 'rivian-tire-guide' ),
                    $missing_images
                );
            }
            echo esc_html( implode( ' · ', $notices ) );
            echo '</p>';
        }

        // Roamer sync coverage.
        $roamer_linked = intval( $stats['core']['roamer_linked'] ?? 0 );
        if ( $roamer_linked > 0 || $total_tires > 0 ) {
            $roamer_pct = $total_tires > 0 ? round( ( $roamer_linked / $total_tires ) * 100 ) : 0;
            printf(
                '<p style="margin:4px 0;color:#666;">Roamer: %d/%d tires linked (%d%%) · <a href="%s">Manage</a></p>',
                $roamer_linked,
                $total_tires,
                $roamer_pct,
                esc_url( admin_url( 'admin.php?page=rtg-roamer-sync' ) )
            );
        }

        // Top rated tire.
        if ( ! empty( $stats['top_rated'] ) ) {
            $top = $stats['top_rated'][0];
            printf(
                '<p style="margin:8px 0 4px;"><strong>Top Rated:</strong> %s %s (%s★)</p>',
                esc_html( $top['brand'] ),
                esc_html( $top['model'] ),
                esc_html( $top['avg_rating'] )
            );
        }

        printf(
            '<p style="margin:8px 0 0;"><a href="%s">View full dashboard →</a></p>',
            esc_url( admin_url( 'admin.php?page=rtg-dashboard' ) )
        );
    }

    /**
     * Register admin menu pages and submenu items.
     *
     * The order follows the work, not the order the screens were written in:
     * the catalog first (tires, the discovery queue that feeds it, the
     * reviews and wheels around it), then the money and data screens, then
     * the utilities and settings. Screens reached from a row rather than
     * the menu (edit a wheel, the share image) are registered without a
     * menu entry and light up their parent item instead.
     */
    public function register_menu() {
        add_menu_page(
            'Tire Guide',
            'Tire Guide',
            'manage_options',
            'rtg-dashboard',
            array( $this, 'render_dashboard_page' ),
            'dashicons-car',
            30
        );

        add_submenu_page(
            'rtg-dashboard',
            'Dashboard',
            'Dashboard',
            'manage_options',
            'rtg-dashboard',
            array( $this, 'render_dashboard_page' )
        );

        add_submenu_page(
            'rtg-dashboard',
            'Tires',
            'Tires',
            'manage_options',
            'rtg-tires',
            array( $this, 'render_list_page' )
        );

        add_submenu_page(
            'rtg-dashboard',
            'Add New Tire',
            'Add New',
            'manage_options',
            'rtg-tire-edit',
            array( $this, 'render_edit_page' )
        );

        // Newly discovered affiliate tires, badged with the awaiting-review count.
        $candidate_counts = RTG_Candidates::get_counts();
        $awaiting         = intval( $candidate_counts[ RTG_Candidates::STATUS_NEW ] ?? 0 );
        $candidate_badge  = $awaiting > 0
            ? ' <span class="awaiting-mod">' . $awaiting . '</span>'
            : '';

        add_submenu_page(
            'rtg-dashboard',
            'Tire Discovery',
            'Tire Discovery' . $candidate_badge,
            'manage_options',
            'rtg-tire-discovery',
            array( $this, 'render_tire_discovery_page' )
        );

        // Reviews management page with pending count badge.
        $pending = RTG_Database::get_review_status_counts();
        $badge   = $pending['pending'] > 0
            ? ' <span class="awaiting-mod">' . intval( $pending['pending'] ) . '</span>'
            : '';

        add_submenu_page(
            'rtg-dashboard',
            'Reviews',
            'Reviews' . $badge,
            'manage_options',
            'rtg-reviews',
            array( $this, 'render_reviews_page' )
        );

        add_submenu_page(
            'rtg-dashboard',
            'Wheels',
            'Wheels',
            'manage_options',
            'rtg-wheels',
            array( $this, 'render_wheels_page' )
        );

        add_submenu_page(
            null,
            'Add / Edit Wheel',
            '',
            'manage_options',
            'rtg-wheel-edit',
            array( $this, 'render_wheel_edit_page' )
        );

        add_submenu_page(
            'rtg-dashboard',
            'Affiliate Links',
            'Affiliate Links',
            'manage_options',
            'rtg-affiliate-links',
            array( $this, 'render_affiliate_links_page' )
        );

        add_submenu_page(
            'rtg-dashboard',
            'Roamer Data',
            'Roamer Data',
            'manage_options',
            'rtg-roamer-sync',
            array( $this, 'render_roamer_sync_page' )
        );

        add_submenu_page(
            'rtg-dashboard',
            'Analytics',
            'Analytics',
            'manage_options',
            'rtg-analytics',
            array( $this, 'render_analytics_page' )
        );

        // Tools: CSV import / export, the share image and the data feed live
        // on one page. The slug stays "rtg-import" so the README's link and
        // every old bookmark keep working.
        add_submenu_page(
            'rtg-dashboard',
            'Tools',
            'Tools',
            'manage_options',
            'rtg-import',
            array( $this, 'render_import_page' )
        );

        // The share image used to be its own menu item; the slug still
        // answers, opening Tools on that tab.
        add_submenu_page(
            null,
            'Share Image',
            '',
            'manage_options',
            'rtg-share-image',
            array( $this, 'render_share_image_page' )
        );

        add_submenu_page(
            'rtg-dashboard',
            'Settings',
            'Settings',
            'manage_options',
            'rtg-settings',
            array( $this, 'render_settings_page' )
        );
    }

    /**
     * Which menu entry a Tire Guide screen belongs under.
     *
     * Screens with no menu entry of their own (a wheel being edited, an
     * existing tire being edited, the share image) would otherwise leave the
     * menu with nothing highlighted, which reads as "where am I?".
     *
     * @return string Submenu slug, or '' when the current screen is not one of ours.
     */
    private function current_menu_slug() {
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- menu highlight only.
        if ( '' === $page || 0 !== strpos( $page, 'rtg-' ) ) {
            return '';
        }

        switch ( $page ) {
            case 'rtg-wheel-edit':
                return 'rtg-wheels';
            case 'rtg-share-image':
                return 'rtg-import';
            case 'rtg-tire-edit':
                // Editing an existing tire is part of the list; "Add New" is only for a new one.
                $editing = ! empty( $_GET['id'] ) || ! empty( $_GET['tire_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                return $editing ? 'rtg-tires' : 'rtg-tire-edit';
        }

        return $page;
    }

    /**
     * Keep the Tire Guide menu open on screens that have no menu entry.
     *
     * @param string $parent_file The parent menu slug WordPress resolved.
     * @return string
     */
    public function highlight_parent_menu( $parent_file ) {
        return '' !== $this->current_menu_slug() ? 'rtg-dashboard' : $parent_file;
    }

    /**
     * Highlight the submenu item a screen belongs under.
     *
     * @param string $submenu_file The submenu slug WordPress resolved.
     * @return string
     */
    public function highlight_submenu( $submenu_file ) {
        $slug = $this->current_menu_slug();
        return '' !== $slug ? $slug : $submenu_file;
    }

    /**
     * Enqueue admin CSS and JavaScript assets on Tire Guide pages.
     *
     * @param string $hook Current admin page hook suffix.
     */
    public function enqueue_assets( $hook ) {
        if ( strpos( $hook, 'rtg-' ) === false && strpos( $hook, 'rtg_' ) === false ) {
            return;
        }

        $suffix = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ? '' : (
            file_exists( RTG_PLUGIN_DIR . 'admin/css/admin-styles.min.css' ) ? '.min' : ''
        );

        wp_enqueue_style(
            'rtg-admin-styles',
            RTG_PLUGIN_URL . 'admin/css/admin-styles' . $suffix . '.css',
            array(),
            RTG_VERSION
        );

        wp_enqueue_script(
            'rtg-admin-scripts',
            RTG_PLUGIN_URL . 'admin/js/admin-scripts' . $suffix . '.js',
            array( 'jquery' ),
            RTG_VERSION,
            true
        );

        // Localize admin nonce for the admin AJAX endpoints (image fetch, sync, discovery).
        wp_localize_script( 'rtg-admin-scripts', 'rtgAdmin', array(
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'rtg_admin_nonce' ),
        ) );

        // Enqueue Roamer sync JS on the Roamer Sync page.
        if ( strpos( $hook, 'rtg-roamer-sync' ) !== false ) {
            wp_enqueue_script(
                'rtg-roamer-sync',
                RTG_PLUGIN_URL . 'admin/js/rtg-roamer.js',
                array( 'jquery' ),
                RTG_VERSION,
                true
            );
        }

        // Enqueue Tire Discovery JS on the discovery page.
        if ( strpos( $hook, 'rtg-tire-discovery' ) !== false ) {
            wp_enqueue_script(
                'rtg-tire-discovery',
                RTG_PLUGIN_URL . 'admin/js/rtg-discovery.js',
                array( 'jquery' ),
                RTG_VERSION,
                true
            );
        }

        // Enqueue Chart.js on the analytics page.
        if ( strpos( $hook, 'rtg-analytics' ) !== false ) {
            wp_enqueue_script(
                'chartjs',
                'https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js',
                array(),
                '4.4.7',
                true
            );

            wp_localize_script( 'rtg-admin-scripts', 'rtgAnalytics', array(
                'ajaxurl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'rtg_analytics_nonce' ),
            ) );
        }
    }

    /**
     * Render the Tire Discovery review queue.
     */
    public function render_tire_discovery_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        require_once RTG_PLUGIN_DIR . 'admin/views/tire-discovery.php';
    }

    /**
     * Route admin POST/GET actions to the appropriate handler.
     */
    public function handle_actions() {
        // Handle tire save.
        if ( isset( $_POST['rtg_tire_save'] ) ) {
            $this->handle_tire_save();
        }

        // Handle tire delete.
        if ( isset( $_GET['action'] ) && $_GET['action'] === 'delete' && isset( $_GET['tire_id'] ) ) {
            $this->handle_tire_delete();
        }

        // Handle bulk actions from list table.
        if ( isset( $_POST['rtg_bulk_action'] ) && $_POST['rtg_bulk_action'] === 'delete' ) {
            $this->handle_bulk_delete();
        }

        // Bulk edit: step 1 — selection posted from the list, redirect to the form.
        if ( isset( $_POST['rtg_bulk_action'] ) && $_POST['rtg_bulk_action'] === 'bulk_edit' ) {
            $this->handle_bulk_edit_select();
        }

        // Bulk edit: step 2 — apply the posted field changes.
        if ( isset( $_POST['rtg_bulk_edit_save'] ) ) {
            $this->handle_bulk_edit_save();
        }

        // Handle wheel save.
        if ( isset( $_POST['rtg_wheel_save'] ) ) {
            $this->handle_wheel_save();
        }

        // Handle wheel delete.
        if ( isset( $_GET['action'] ) && $_GET['action'] === 'delete_wheel' && isset( $_GET['wheel_id'] ) ) {
            $this->handle_wheel_delete();
        }

        // Handle settings save.
        if ( isset( $_POST['rtg_save_settings'] ) ) {
            $this->handle_settings_save();
        }

        // Tire Discovery and Roamer Sync settings. These used to be saved
        // inside their views with no redirect, so a refresh re-submitted
        // the form; they now follow the same post-redirect-get as the rest.
        if ( isset( $_POST['rtg_catalog_settings_save'] ) ) {
            $this->handle_catalog_settings_save();
        }

        if ( isset( $_POST['rtg_roamer_settings_save'] ) ) {
            $this->handle_roamer_settings_save();
        }

        // Handle CSV import.
        if ( isset( $_POST['rtg_csv_import'] ) ) {
            $this->handle_csv_import();
        }

        // Handle CSV export.
        if ( isset( $_GET['rtg_export'] ) && $_GET['rtg_export'] === 'csv' ) {
            $this->handle_csv_export();
        }

        // Handle review delete.
        if ( isset( $_GET['action'] ) && $_GET['action'] === 'delete_rating' && isset( $_GET['rating_id'] ) ) {
            $this->handle_rating_delete();
        }

        // Handle review moderation.
        if ( isset( $_GET['action'] ) && in_array( $_GET['action'], array( 'approve_review', 'reject_review' ), true ) && isset( $_GET['rating_id'] ) ) {
            $this->handle_review_status();
        }

        // Handle tire duplication.
        if ( isset( $_GET['action'] ) && $_GET['action'] === 'duplicate' && isset( $_GET['tire_id'] ) ) {
            $this->handle_tire_duplicate();
        }

        // Possibly discontinued, from the dashboard: mark the model, or dismiss it.
        if ( isset( $_GET['action'], $_GET['model_key'] ) && in_array( $_GET['action'], array( 'mark_discontinued', 'dismiss_discontinued' ), true ) ) {
            $this->handle_discontinued_suspect();
        }
    }

    /**
     * Act on a "Possibly discontinued" dashboard item.
     *
     * Marking applies to every size of the model the check found. Dismissing
     * remembers the model so the check stops asking about it.
     */
    private function handle_discontinued_suspect() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        $key = sanitize_text_field( wp_unslash( $_GET['model_key'] ) );
        check_admin_referer( 'rtg_discontinued_' . $key );

        $suspects = (array) get_option( RTG_Health::SUSPECTS_OPTION, array() );
        $remaining = array();
        $found     = null;
        foreach ( $suspects as $suspect ) {
            if ( ( $suspect['key'] ?? '' ) === $key ) {
                $found = $suspect;
            } else {
                $remaining[] = $suspect;
            }
        }

        if ( $found ) {
            if ( 'mark_discontinued' === $_GET['action'] ) {
                foreach ( (array) $found['tire_ids'] as $tire_id ) {
                    RTG_Database::update_tire( (string) $tire_id, array( 'discontinued' => 1 ), false );
                }
                RTG_Database::flush_cache();
            } else {
                $dismissed   = (array) get_option( RTG_Health::DISMISSED_OPTION, array() );
                $dismissed[] = $key;
                update_option( RTG_Health::DISMISSED_OPTION, array_values( array_unique( $dismissed ) ), false );
            }
            update_option( RTG_Health::SUSPECTS_OPTION, $remaining, false );
        }

        wp_safe_redirect( admin_url( 'admin.php?page=rtg-dashboard' ) );
        exit;
    }

    // --- Dropdown Options ---

    /**
     * Default affiliate network domains used to classify links.
     */
    private static $default_affiliate_domains = array(
        'anrdoezrs.net',
        'tkqlhce.com',
        'commission-junction.com',
        'cj.com',
        'linksynergy.com',
        'click.linksynergy.com',
        'shareasale.com',
        'avantlink.com',
        'impact.com',
        'partnerize.com',
        'tirerackaffiliates.com',
        'walmart-affiliates.com',
        'costco-affiliates.com',
        'walmart-redirect.com',
        'ebay-redirect.com',
        'simplifytires.com',
    );

    /**
     * Get the list of affiliate domains (user-configured or defaults).
     *
     * @return array List of domain strings.
     */
    public static function get_affiliate_domains() {
        $saved = get_option( 'rtg_affiliate_domains', array() );
        if ( ! empty( $saved ) && is_array( $saved ) ) {
            return $saved;
        }
        return self::$default_affiliate_domains;
    }

    /**
     * Default dropdown options for tire fields.
     */
    private static $default_dropdowns = array(
        'brands'        => array( 'BFGoodrich', 'Continental', 'Cooper', 'Falken', 'Firestone', 'General', 'Goodyear', 'Hankook', 'Kumho', 'Michelin', 'Nitto', 'Pirelli', 'Toyo', 'Yokohama' ),
        'categories'    => array( 'All-Season', 'All-Terrain', 'Highway', 'Mud-Terrain', 'Performance', 'Rugged Terrain', 'Winter' ),
        'sizes'         => array( '255/60R20', '255/55R21', '275/65R18', '275/60R20', '275/55R22' ),
        'size_diameters' => array(
            '255/60R20' => '32"',
            '255/55R21' => '32"',
            '275/65R18' => '32.1"',
            '275/60R20' => '33"',
            '275/55R22' => '33.9"',
        ),
        'load_ranges'   => array( 'SL', 'HL', 'XL', 'RF', 'D', 'E', 'F' ),
        'speed_ratings' => array( 'L', 'M', 'N', 'P', 'Q', 'R', 'S', 'T', 'U', 'H', 'V', 'W', 'Y', 'Z' ),
        'load_indexes'  => array(
            100 => 1764, 101 => 1819, 102 => 1874, 103 => 1929, 104 => 1984,
            105 => 2039, 106 => 2094, 107 => 2149, 108 => 2205, 109 => 2271,
            110 => 2337, 111 => 2403, 112 => 2469, 113 => 2535, 114 => 2601,
            115 => 2679, 116 => 2756, 117 => 2833, 118 => 2910, 119 => 2998,
            120 => 3086, 121 => 3197, 122 => 3307, 123 => 3417, 124 => 3527,
            125 => 3638, 126 => 3748,
        ),
    );

    /**
     * Get dropdown options for a field, with defaults fallback.
     */
    public static function get_dropdown_options( $field ) {
        $saved = get_option( 'rtg_dropdown_options', array() );
        if ( ! empty( $saved[ $field ] ) && is_array( $saved[ $field ] ) ) {
            return $saved[ $field ];
        }
        return self::$default_dropdowns[ $field ] ?? array();
    }

    /**
     * Get size → tire diameter map (associative: size => diameter string).
     */
    public static function get_size_diameter_map() {
        $saved = get_option( 'rtg_dropdown_options', array() );
        if ( ! empty( $saved['size_diameters'] ) && is_array( $saved['size_diameters'] ) ) {
            return $saved['size_diameters'];
        }
        return self::$default_dropdowns['size_diameters'];
    }

    /**
     * Get load index → max load map (associative: index => lbs).
     */
    public static function get_load_index_map() {
        $saved = get_option( 'rtg_dropdown_options', array() );
        if ( ! empty( $saved['load_indexes'] ) && is_array( $saved['load_indexes'] ) ) {
            return $saved['load_indexes'];
        }
        return self::$default_dropdowns['load_indexes'];
    }

    // --- Page Renderers ---

    /**
     * Render the tire list admin page.
     */
    public function render_list_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        // Bulk edit form (step between selecting tires and applying changes).
        if ( isset( $_GET['action'] ) && 'bulk_edit' === $_GET['action'] && ! empty( $_GET['ids'] ) ) {
            require_once RTG_PLUGIN_DIR . 'admin/views/tire-bulk-edit.php';
            return;
        }

        require_once RTG_PLUGIN_DIR . 'admin/views/tire-list.php';
    }

    /**
     * Render the tire add/edit admin page.
     */
    public function render_edit_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        require_once RTG_PLUGIN_DIR . 'admin/views/tire-edit.php';
    }

    /**
     * Render the stock wheels list admin page.
     */
    public function render_wheels_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        require_once RTG_PLUGIN_DIR . 'admin/views/wheel-list.php';
    }

    /**
     * Render the wheel add/edit admin page.
     */
    public function render_wheel_edit_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        require_once RTG_PLUGIN_DIR . 'admin/views/wheel-edit.php';
    }

    /**
     * Render the review moderation admin page.
     */
    public function render_reviews_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        require_once RTG_PLUGIN_DIR . 'admin/views/reviews-list.php';
    }

    /**
     * Render the affiliate links management admin page.
     */
    public function render_affiliate_links_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        require_once RTG_PLUGIN_DIR . 'admin/views/affiliate-links.php';
    }

    /**
     * Render the analytics dashboard admin page.
     */
    public function render_analytics_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        require_once RTG_PLUGIN_DIR . 'admin/views/analytics.php';
    }

    /**
     * Render the Tools page: CSV import / export, the share image, the data feed.
     *
     * @param string $default_tab Tab to open when the URL carries no hash.
     */
    public function render_import_page( $default_tab = 'import' ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $rtg_tools_default_tab = is_string( $default_tab ) ? $default_tab : 'import';
        require_once RTG_PLUGIN_DIR . 'admin/views/tools.php';
    }

    /**
     * Render the plugin settings admin page.
     */
    public function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        require_once RTG_PLUGIN_DIR . 'admin/views/settings.php';
    }

    /**
     * Render the main Tire Guide dashboard admin page.
     */
    public function render_dashboard_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        require_once RTG_PLUGIN_DIR . 'admin/views/dashboard.php';
    }

    /**
     * The old Share Image menu slug: the Tools page, opened on that tab.
     */
    public function render_share_image_page() {
        $this->render_import_page( 'share' );
    }

    /**
     * Render the Roamer Sync management page.
     */
    public function render_roamer_sync_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        require_once RTG_PLUGIN_DIR . 'admin/views/roamer-sync.php';
    }

    // --- Action Handlers ---

    private function handle_tire_save() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        check_admin_referer( 'rtg_tire_save', 'rtg_tire_nonce' );

        $editing_id = isset( $_POST['editing_id'] ) ? intval( $_POST['editing_id'] ) : 0;

        // Strip WordPress magic quotes so characters like " are stored correctly.
        $post = wp_unslash( $_POST );

        $data = array(
            'tire_id'          => sanitize_text_field( $post['tire_id'] ?? '' ),
            'size'             => sanitize_text_field( $post['size'] ?? '' ),
            'diameter'         => sanitize_text_field( $post['diameter'] ?? '' ),
            'brand'            => sanitize_text_field( $post['brand'] ?? '' ),
            'model'            => sanitize_text_field( $post['model'] ?? '' ),
            // One alias per line; sanitized per line so the newlines survive.
            'model_aliases'    => implode( "\n", array_filter( array_map(
                'sanitize_text_field',
                preg_split( '/[\r\n]+/', (string) ( $post['model_aliases'] ?? '' ) )
            ) ) ),
            'category'         => sanitize_text_field( $post['category'] ?? '' ),
            'price'            => floatval( $post['price'] ?? 0 ),
            'mileage_warranty' => intval( $post['mileage_warranty'] ?? 0 ),
            'weight_lb'        => floatval( $post['weight_lb'] ?? 0 ),
            'three_pms'        => sanitize_text_field( $post['three_pms'] ?? 'No' ),
            'tread'            => sanitize_text_field( $post['tread'] ?? '' ),
            'load_index'       => sanitize_text_field( $post['load_index'] ?? '' ),
            'max_load_lb'      => intval( $post['max_load_lb'] ?? 0 ),
            'load_range'       => sanitize_text_field( $post['load_range'] ?? '' ),
            'speed_rating'     => sanitize_text_field( $post['speed_rating'] ?? '' ),
            'psi'              => sanitize_text_field( $post['psi'] ?? '' ),
            'utqg'             => sanitize_text_field( $post['utqg'] ?? '' ),
            'tags'             => sanitize_text_field( $post['tags'] ?? '' ),
            'link'             => esc_url_raw( $post['link'] ?? '' ),
            'bundle_link'      => esc_url_raw( $post['bundle_link'] ?? '' ),
            'image'            => $this->build_image_url( $post['image'] ?? '' ),
            'review_link'      => esc_url_raw( $post['review_link'] ?? '' ),
            'roamer_tire_id'   => sanitize_text_field( $post['roamer_tire_id'] ?? '' ),
            'discontinued'     => empty( $post['discontinued'] ) ? 0 : 1,
            'replaced_by'      => sanitize_text_field( $post['replaced_by'] ?? '' ),
            'sort_order'       => intval( $post['sort_order'] ?? 0 ),
        );

        // A successor must be another tire that exists.
        if ( '' !== $data['replaced_by'] && ( $data['replaced_by'] === $data['tire_id'] || ! RTG_Database::get_tire( $data['replaced_by'] ) ) ) {
            $data['replaced_by'] = '';
        }

        // A new tire imported from discovery with the image field left blank
        // gets the candidate's product image pulled into the tire images
        // folder, named like the hand-added ones (brand-model slug). If the
        // download fails, the remote URL is kept instead — an image that may
        // someday break beats no image, and the edit screen shows which it is.
        $from_candidate = intval( $post['from_candidate'] ?? 0 );
        $image_fallback = false;
        if ( 0 === $editing_id && $from_candidate > 0 && '' === trim( (string) ( $post['image'] ?? '' ) ) ) {
            $candidate = RTG_Candidates::get( $from_candidate );
            if ( $candidate && '' !== trim( (string) $candidate['image'] ) ) {
                // This candidate's own image leads — it is the listing being
                // imported — but the other retailers carrying the same tire
                // are tried after it. One CDN refusing to serve its picture
                // shouldn't cost the tire an image the guide already knows.
                $urls = array_merge(
                    array( $candidate['image'] ),
                    RTG_Tire_Images::catalog_images_for( $data )
                );

                $filename       = RTG_Tire_Images::import_first_working( $urls, $data['brand'], $data['model'] );
                $image_fallback = '' === $filename;
                $data['image']  = ! $image_fallback
                    ? $this->build_image_url( $filename )
                    : esc_url_raw( $candidate['image'] );
            }
        }

        // Validate tire_id.
        if ( empty( $data['tire_id'] ) ) {
            $data['tire_id'] = RTG_Database::get_next_tire_id();
        }

        if ( $editing_id > 0 ) {
            // Update existing.
            $existing = RTG_Database::get_tire_by_id( $editing_id );
            if ( ! $existing ) {
                wp_redirect( admin_url( 'admin.php?page=rtg-tires&message=error' ) );
                exit;
            }

            // Editing a tire into an exact collision with another row used
            // to be accepted silently — the match-key check only ran on
            // insert. The tire is compared against everything but itself.
            if ( empty( $post['allow_duplicate'] ) ) {
                $duplicate_of = self::find_duplicate_excluding( $data, $existing['tire_id'] );
                if ( '' !== $duplicate_of ) {
                    // The slug is not part of $data (it has its own setter
                    // below) but the form should come back with it too.
                    self::stash_blocked_save( array_merge( $data, array(
                        'slug' => sanitize_title( wp_unslash( $post['slug'] ?? '' ) ),
                    ) ) );
                    wp_redirect( add_query_arg( array(
                        'page'         => 'rtg-tire-edit',
                        'id'           => $editing_id,
                        'message'      => 'duplicate_tire',
                        'duplicate_of' => $duplicate_of,
                    ), admin_url( 'admin.php' ) ) );
                    exit;
                }
            }

            RTG_Database::update_tire( $existing['tire_id'], $data );

            // Manual slug override — applied only when the admin actually
            // changed the field (compared against the PRE-save slug, so an
            // untouched field doesn't undo the automatic re-slug that
            // update_tire performs when brand/model/size change).
            $posted_slug = sanitize_title( wp_unslash( $post['slug'] ?? '' ) );
            $pre_slug    = (string) ( $existing['slug'] ?? '' );
            if ( '' !== $posted_slug && $posted_slug !== $pre_slug ) {
                RTG_Database::set_tire_slug( $existing['tire_id'], $posted_slug );
            }

            wp_redirect( admin_url( 'admin.php?page=rtg-tires&message=updated' ) );
        } else {
            // Check uniqueness.
            if ( RTG_Database::tire_id_exists( $data['tire_id'] ) ) {
                self::stash_blocked_save( $data );
                wp_redirect( admin_url( 'admin.php?page=rtg-tire-edit&message=duplicate_id' ) );
                exit;
            }

            // The same physical tire may already be in the guide under an
            // auto-generated ID — the ID check above can't see that. Block it
            // by match key (brand + model/alias + size) unless the admin
            // explicitly said this is a deliberate second entry.
            if ( empty( $post['allow_duplicate'] ) ) {
                $duplicate_of = RTG_Catalog_Sync::find_guide_match( $data );
                if ( '' !== $duplicate_of ) {
                    self::stash_blocked_save( $data );
                    $args = array(
                        'page'         => 'rtg-tire-edit',
                        'message'      => 'duplicate_tire',
                        'duplicate_of' => $duplicate_of,
                        'brand'        => $data['brand'],
                        'model'        => $data['model'],
                        'size'         => $data['size'],
                    );
                    if ( $from_candidate > 0 ) {
                        $args['from_candidate'] = $from_candidate;
                    }
                    wp_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
                    exit;
                }
            }

            RTG_Database::insert_tire( $data );

            // When the tire came from the discovery queue, close out the
            // candidate so it stops appearing as awaiting review.
            if ( $from_candidate > 0 ) {
                // Recording which tire it became is what lets the listing come
                // back to the queue if that tire is ever deleted.
                // Every retailer's listing of the tire goes with it.
                foreach ( RTG_Candidates::get_listing_ids( $from_candidate ) as $listing_id ) {
                    RTG_Candidates::set_status(
                        $listing_id,
                        RTG_Candidates::STATUS_IMPORTED,
                        $data['tire_id']
                    );
                }
            }

            wp_redirect( admin_url( 'admin.php?page=rtg-tires&message=added' . ( $image_fallback ? '&image_fallback=1' : '' ) ) );
        }
        exit;
    }

    /**
     * The tire_id of a guide entry the given data collides with, ignoring
     * one tire (the one being edited).
     *
     * @param array  $data    Tire data as posted.
     * @param string $self_id tire_id to leave out of the comparison.
     * @return string Colliding tire_id, or '' when there is none.
     */
    public static function find_duplicate_excluding( $data, $self_id ) {
        $others = array_values( array_filter( RTG_Database::get_all_tires(), function ( $tire ) use ( $self_id ) {
            return (string) ( $tire['tire_id'] ?? '' ) !== (string) $self_id;
        } ) );

        return RTG_Catalog_Sync::find_guide_match( $data, $others );
    }

    /**
     * Keep everything a blocked save carried so the form comes back filled —
     * a duplicate verdict used to cost the admin every field they had typed
     * except brand, model, and size.
     */
    private static function stash_blocked_save( array $data ) {
        set_transient( 'rtg_blocked_save_' . get_current_user_id(), $data, 10 * MINUTE_IN_SECONDS );
    }

    /**
     * Retrieve (and clear) the last blocked save for the current admin.
     *
     * @return array The stashed form data, or an empty array.
     */
    public static function take_blocked_save() {
        $key  = 'rtg_blocked_save_' . get_current_user_id();
        $data = get_transient( $key );
        delete_transient( $key );
        return is_array( $data ) ? $data : array();
    }

    private function handle_tire_delete() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        $tire_id = sanitize_text_field( wp_unslash( $_GET['tire_id'] ?? '' ) );
        if ( ! RTG_Database::validate_tire_id( $tire_id ) ) {
            wp_die( 'Invalid tire ID' );
        }
        check_admin_referer( 'rtg_delete_' . $tire_id );

        RTG_Database::delete_tire( $tire_id );
        wp_redirect( admin_url( 'admin.php?page=rtg-tires&message=deleted' ) );
        exit;
    }

    private function handle_bulk_delete() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        check_admin_referer( 'rtg_bulk_action', 'rtg_bulk_nonce' );

        $tire_ids = array_map( 'sanitize_text_field', $_POST['tire_ids'] ?? array() );
        if ( ! empty( $tire_ids ) ) {
            RTG_Database::delete_tires( $tire_ids );
        }

        wp_redirect( admin_url( 'admin.php?page=rtg-tires&message=bulk_deleted' ) );
        exit;
    }

    /**
     * Bulk edit step 1: validate the selection from the list table and
     * redirect to the bulk-edit form with the ids in the URL.
     */
    private function handle_bulk_edit_select() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        check_admin_referer( 'rtg_bulk_action', 'rtg_bulk_nonce' );

        $tire_ids = array_filter( array_map( 'sanitize_text_field', $_POST['tire_ids'] ?? array() ), array( 'RTG_Database', 'validate_tire_id' ) );
        if ( empty( $tire_ids ) ) {
            wp_redirect( admin_url( 'admin.php?page=rtg-tires' ) );
            exit;
        }

        $url = add_query_arg(
            array(
                'page'   => 'rtg-tires',
                'action' => 'bulk_edit',
                'ids'    => rawurlencode( implode( ',', $tire_ids ) ),
            ),
            admin_url( 'admin.php' )
        );
        wp_redirect( $url );
        exit;
    }

    /**
     * Bulk edit step 2: apply posted field changes to every selected tire.
     * Blank fields are left untouched ("leave blank to keep").
     */
    private function handle_bulk_edit_save() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        check_admin_referer( 'rtg_bulk_edit', 'rtg_bulk_edit_nonce' );

        $post     = wp_unslash( $_POST );
        $tire_ids = array_filter( array_map( 'sanitize_text_field', $post['tire_ids'] ?? array() ), array( 'RTG_Database', 'validate_tire_id' ) );
        if ( empty( $tire_ids ) ) {
            wp_redirect( admin_url( 'admin.php?page=rtg-tires' ) );
            exit;
        }

        // Only fields the admin filled in are applied.
        $changes = array();

        $category = sanitize_text_field( $post['bulk_category'] ?? '' );
        if ( '' !== $category ) {
            $changes['category'] = $category;
        }

        if ( isset( $post['bulk_price'] ) && '' !== trim( (string) $post['bulk_price'] ) ) {
            $changes['price'] = floatval( $post['bulk_price'] );
        }

        if ( isset( $post['bulk_warranty'] ) && '' !== trim( (string) $post['bulk_warranty'] ) ) {
            $changes['mileage_warranty'] = intval( $post['bulk_warranty'] );
        }

        $tags_value = sanitize_text_field( $post['bulk_tags'] ?? '' );
        $tags_mode  = ( 'replace' === ( $post['bulk_tags_mode'] ?? '' ) ) ? 'replace' : 'append';

        if ( empty( $changes ) && '' === $tags_value ) {
            wp_redirect( admin_url( 'admin.php?page=rtg-tires&message=bulk_edit_empty' ) );
            exit;
        }

        foreach ( $tire_ids as $tire_id ) {
            $data = $changes;

            if ( '' !== $tags_value ) {
                if ( 'replace' === $tags_mode ) {
                    $data['tags'] = $tags_value;
                } else {
                    // Append, deduplicated, comma-separated.
                    $tire     = RTG_Database::get_tire( $tire_id );
                    $existing = array_filter( array_map( 'trim', explode( ',', (string) ( $tire['tags'] ?? '' ) ) ) );
                    $incoming = array_filter( array_map( 'trim', explode( ',', $tags_value ) ) );
                    $merged   = $existing;
                    foreach ( $incoming as $tag ) {
                        if ( ! in_array( strtolower( $tag ), array_map( 'strtolower', $merged ), true ) ) {
                            $merged[] = $tag;
                        }
                    }
                    $data['tags'] = implode( ', ', $merged );
                }
            }

            if ( ! empty( $data ) ) {
                RTG_Database::update_tire( $tire_id, $data );
            }
        }

        wp_redirect( admin_url( 'admin.php?page=rtg-tires&message=bulk_edited' ) );
        exit;
    }

    private function handle_settings_save() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        check_admin_referer( 'rtg_save_settings', 'rtg_settings_nonce' );

        $this->save_settings_from_post();

        wp_redirect( admin_url( 'admin.php?page=rtg-settings&message=saved' ) );
        exit;
    }

    private function handle_catalog_settings_save() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        check_admin_referer( 'rtg_catalog_settings', 'rtg_catalog_settings_nonce' );

        $this->save_catalog_settings_from_post();

        wp_redirect( admin_url( 'admin.php?page=rtg-tire-discovery&message=settings_saved' ) );
        exit;
    }

    /**
     * Persist the Tire Discovery settings form from $_POST. Capability and
     * nonce are the caller's responsibility — handle_catalog_settings_save()
     * checks both.
     *
     * Merges over the stored option: this page owns a subset of the keys
     * and must leave the others alone.
     */
    public function save_catalog_settings_from_post() {
        $settings = get_option( 'rtg_settings', array() );

        $settings['catalog_sync_enabled']       = ! empty( $_POST['catalog_sync_enabled'] );
        $settings['catalog_notify_enabled']     = ! empty( $_POST['catalog_notify_enabled'] );
        $settings['health_alerts_enabled']      = ! empty( $_POST['health_alerts_enabled'] );
        $settings['stale_price_report_enabled'] = ! empty( $_POST['stale_price_report_enabled'] );

        // --- CJ credentials and query ---
        $settings['cj_enabled']      = ! empty( $_POST['cj_enabled'] );
        $settings['cj_company_id']   = preg_replace( '/[^0-9]/', '', wp_unslash( $_POST['cj_company_id'] ?? '' ) );
        $settings['cj_advertisers']  = sanitize_textarea_field( wp_unslash( $_POST['cj_advertisers'] ?? '' ) );
        $settings['cj_website_id']   = preg_replace( '/[^0-9]/', '', wp_unslash( $_POST['cj_website_id'] ?? '' ) );
        $settings['cj_limit']        = max( 1, min( 1000, intval( $_POST['cj_limit'] ?? RTG_Catalog_Source_CJ::DEFAULT_LIMIT ) ) );
        $settings['cj_sweep_budget'] = max( 15, min( 600, intval( $_POST['cj_sweep_budget'] ?? RTG_Catalog_Source_CJ::SWEEP_BUDGET ) ) );
        $settings['cj_max_pages']    = max( 1, min( 50, intval( $_POST['cj_max_pages'] ?? RTG_Catalog_Source_CJ::DEFAULT_MAX_PAGES ) ) );
        $settings['catalog_run_budget'] = max( 30, min( 900, intval( $_POST['catalog_run_budget'] ?? RTG_Catalog_Sync::RUN_BUDGET ) ) );

        // The query document is GraphQL, so it must not be run through a sanitizer
        // that mangles braces or quotes; it is never output unescaped.
        $settings['cj_query'] = trim( (string) wp_unslash( $_POST['cj_query'] ?? '' ) );

        // The token field renders empty, so an empty submission means "leave it
        // alone" rather than "clear it" — otherwise every unrelated settings save
        // would wipe the credential. Clearing is explicit, via the checkbox.
        $posted_pat = trim( (string) wp_unslash( $_POST['cj_pat'] ?? '' ) );
        if ( ! empty( $_POST['cj_pat_clear'] ) ) {
            $settings['cj_pat'] = '';
        } elseif ( '' !== $posted_pat ) {
            $settings['cj_pat'] = $posted_pat;
        }

        // Clamp to the range the load index table actually covers, so a typo can't
        // silently disqualify every tire or admit every tire.
        $posted_index = intval( $_POST['catalog_min_load_index'] ?? RTG_Tire_Qualifier::DEFAULT_MIN_LOAD_INDEX );
        $settings['catalog_min_load_index'] = max( 100, min( 126, $posted_index ) );

        // Per-vehicle load index floors. A blank field means "use the built-in
        // figure for this platform" rather than "no minimum", so it is dropped
        // instead of being stored as zero.
        $posted_minimums = isset( $_POST['catalog_vehicle_min_load_index'] ) && is_array( $_POST['catalog_vehicle_min_load_index'] )
            ? wp_unslash( $_POST['catalog_vehicle_min_load_index'] )
            : array();

        $vehicle_minimums = array();
        foreach ( $posted_minimums as $vehicle => $value ) {
            $value = intval( $value );
            if ( $value > 0 ) {
                $vehicle_minimums[ sanitize_text_field( $vehicle ) ] = max( 100, min( 126, $value ) );
            }
        }
        $settings['catalog_vehicle_min_load_index'] = $vehicle_minimums;

        // Per-vehicle load range floors. A blank means the built-in figure
        // (R2: XL, R1: none); "none" is an explicit "no floor" and is kept.
        $posted_ranges = isset( $_POST['catalog_vehicle_min_load_range'] ) && is_array( $_POST['catalog_vehicle_min_load_range'] )
            ? wp_unslash( $_POST['catalog_vehicle_min_load_range'] )
            : array();

        $vehicle_ranges = array();
        foreach ( $posted_ranges as $vehicle => $value ) {
            $value = strtoupper( sanitize_text_field( (string) $value ) );
            if ( strtoupper( RTG_Tire_Qualifier::LOAD_RANGE_NONE ) === $value ) {
                $vehicle_ranges[ sanitize_text_field( $vehicle ) ] = RTG_Tire_Qualifier::LOAD_RANGE_NONE;
            } elseif ( in_array( $value, RTG_Tire_Qualifier::LOAD_RANGE_ORDER, true ) ) {
                $vehicle_ranges[ sanitize_text_field( $vehicle ) ] = $value;
            }
        }
        $settings['catalog_vehicle_min_load_range'] = $vehicle_ranges;

        $settings['price_sync_enabled']    = ! empty( $_POST['price_sync_enabled'] );
        $settings['link_sync_enabled']     = ! empty( $_POST['link_sync_enabled'] );
        $settings['price_sync_max_change'] = max( 1, min( 100, intval( $_POST['price_sync_max_change'] ?? 50 ) ) );

        $posted_policy = sanitize_text_field( wp_unslash( $_POST['catalog_brand_policy'] ?? '' ) );
        $settings['catalog_brand_policy'] = in_array( $posted_policy, array(
            RTG_Tire_Qualifier::BRAND_POLICY_HIDE,
            RTG_Tire_Qualifier::BRAND_POLICY_OFF,
            RTG_Tire_Qualifier::BRAND_POLICY_WARN,
            RTG_Tire_Qualifier::BRAND_POLICY_REJECT,
        ), true ) ? $posted_policy : RTG_Tire_Qualifier::DEFAULT_BRAND_POLICY;

        update_option( 'rtg_settings', $settings );
    }

    private function handle_roamer_settings_save() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        check_admin_referer( 'rtg_roamer_settings', 'rtg_roamer_settings_nonce' );

        $this->save_roamer_settings_from_post();

        wp_redirect( admin_url( 'admin.php?page=rtg-roamer-sync&message=settings_saved' ) );
        exit;
    }

    /**
     * Persist the Roamer Sync settings form from $_POST. Capability and nonce
     * are the caller's responsibility — handle_roamer_settings_save() checks
     * both.
     */
    public function save_roamer_settings_from_post() {
        $settings = get_option( 'rtg_settings', array() );

        $settings['roamer_sync_enabled']   = ! empty( $_POST['roamer_sync_enabled'] );
        $settings['roamer_notify_enabled'] = ! empty( $_POST['roamer_notify_enabled'] );
        $settings['roamer_sync_url']       = esc_url_raw( wp_unslash( $_POST['roamer_sync_url'] ?? '' ) );

        update_option( 'rtg_settings', $settings );
    }

    /**
     * Persist the Settings page form from $_POST. Capability and nonce are the
     * caller's responsibility — handle_settings_save() checks both.
     */
    public function save_settings_from_post() {
        // Theme colors — sanitize hex values.
        $theme_colors = array();
        $raw_colors = $_POST['rtg_colors'] ?? array();
        $valid_keys = array( 'accent', 'accent_hover', 'bg_primary', 'bg_card', 'bg_input', 'bg_deep', 'text_primary', 'text_light', 'text_muted', 'text_heading', 'border', 'star_filled', 'star_user', 'star_empty' );
        foreach ( $valid_keys as $key ) {
            $val = isset( $raw_colors[ $key ] ) ? trim( $raw_colors[ $key ] ) : '';
            if ( preg_match( '/^#[0-9a-fA-F]{6}$/', $val ) ) {
                $theme_colors[ $key ] = strtolower( $val );
            }
        }
        $theme_colors = RTG_Activator::custom_theme_colors( $theme_colors );

        $retention_days = intval( $_POST['analytics_retention_days'] ?? 90 );
        $retention_days = max( 7, min( 365, $retention_days ) );

        $rows_per_page = intval( $_POST['rows_per_page'] ?? 12 );
        $rows_per_page = max( 4, min( 48, $rows_per_page ) );

        // Merge over the stored option: rtg_settings also carries the keys the
        // Roamer Sync and Tire Discovery pages save (CJ credentials, sync
        // toggles, …). Replacing the whole option here would wipe them.
        $settings = get_option( 'rtg_settings', array() );
        if ( ! is_array( $settings ) ) {
            $settings = array();
        }

        $settings = array_merge( $settings, array(
            'rows_per_page'            => $rows_per_page,
            'cdn_prefix'               => esc_url_raw( $_POST['cdn_prefix'] ?? '' ),
            'share_image'              => esc_url_raw( wp_unslash( $_POST['share_image'] ?? '' ) ),
            'compare_slug'             => sanitize_title( $_POST['compare_slug'] ?? 'tire-compare' ),
            'user_reviews_slug'        => sanitize_title( $_POST['user_reviews_slug'] ?? 'user-reviews' ),
            'tire_review_slug'         => sanitize_title( $_POST['tire_review_slug'] ?? 'tire-review' ),
            'saved_tires_slug'         => sanitize_title( $_POST['saved_tires_slug'] ?? 'saved-tires' ),
            'server_side_pagination'   => ! empty( $_POST['server_side_pagination'] ),
            'theme_colors'             => $theme_colors,
            'analytics_retention_days' => $retention_days,
        ) );

        // AI Tire Advisor. The key field renders empty (same rule as the CJ
        // token): an empty submission leaves it alone, clearing is explicit.
        $settings['ai_enabled'] = ! empty( $_POST['ai_enabled'] );
        $posted_key = trim( (string) wp_unslash( $_POST['ai_api_key'] ?? '' ) );
        if ( ! empty( $_POST['ai_api_key_clear'] ) ) {
            $settings['ai_api_key'] = '';
        } elseif ( '' !== $posted_key ) {
            $settings['ai_api_key'] = $posted_key;
        }
        $posted_model = sanitize_text_field( wp_unslash( $_POST['ai_model'] ?? '' ) );
        $settings['ai_model'] = isset( RTG_Advisor::MODELS[ $posted_model ] ) ? $posted_model : RTG_Advisor::DEFAULT_MODEL;
        $settings['ai_rate_limit'] = max( 1, min( 60, intval( $_POST['ai_rate_limit'] ?? RTG_Advisor::DEFAULT_RATE_LIMIT ) ) );

        update_option( 'rtg_settings', $settings );

        // Save dropdown options (one value per line in textareas).
        $dropdown_fields = array( 'brands', 'categories', 'sizes', 'load_ranges', 'speed_ratings' );
        $dropdowns = array();
        foreach ( $dropdown_fields as $field ) {
            $raw = wp_unslash( $_POST[ 'rtg_dd_' . $field ] ?? '' );
            $lines = array_filter( array_map( 'trim', explode( "\n", sanitize_textarea_field( $raw ) ) ), 'strlen' );
            if ( ! empty( $lines ) ) {
                $dropdowns[ $field ] = array_values( $lines );
            }
        }

        // Save size → diameter map (format: "275/65R20 = 34.1"" per line).
        $sd_raw   = wp_unslash( $_POST['rtg_dd_size_diameters'] ?? '' );
        $sd_lines = array_filter( array_map( 'trim', explode( "\n", sanitize_textarea_field( $sd_raw ) ) ), 'strlen' );
        $sd_map   = array();
        foreach ( $sd_lines as $line ) {
            if ( strpos( $line, '=' ) !== false ) {
                list( $size, $diam ) = array_map( 'trim', explode( '=', $line, 2 ) );
                if ( ! empty( $size ) && ! empty( $diam ) ) {
                    $sd_map[ sanitize_text_field( $size ) ] = sanitize_text_field( $diam );
                }
            }
        }
        if ( ! empty( $sd_map ) ) {
            $dropdowns['size_diameters'] = $sd_map;
        }

        // Save load index map (format: "119 = 2998" per line).
        $li_raw   = wp_unslash( $_POST['rtg_dd_load_indexes'] ?? '' );
        $li_lines = array_filter( array_map( 'trim', explode( "\n", sanitize_textarea_field( $li_raw ) ) ), 'strlen' );
        $li_map   = array();
        foreach ( $li_lines as $line ) {
            if ( strpos( $line, '=' ) !== false ) {
                list( $idx, $lbs ) = array_map( 'trim', explode( '=', $line, 2 ) );
                $idx = intval( $idx );
                $lbs = intval( $lbs );
                if ( $idx > 0 && $lbs > 0 ) {
                    $li_map[ $idx ] = $lbs;
                }
            }
        }
        if ( ! empty( $li_map ) ) {
            ksort( $li_map );
            $dropdowns['load_indexes'] = $li_map;
        }

        update_option( 'rtg_dropdown_options', $dropdowns );

        // Save affiliate domains (one per line).
        $aff_raw   = wp_unslash( $_POST['rtg_affiliate_domains'] ?? '' );
        $aff_lines = array_filter( array_map( 'trim', explode( "\n", sanitize_textarea_field( $aff_raw ) ) ), 'strlen' );
        // Normalize: strip protocol/www, lowercase.
        $aff_domains = array();
        foreach ( $aff_lines as $line ) {
            $domain = strtolower( preg_replace( '#^(https?://)?(www\.)?#', '', $line ) );
            $domain = rtrim( $domain, '/' );
            if ( ! empty( $domain ) ) {
                $aff_domains[] = $domain;
            }
        }
        update_option( 'rtg_affiliate_domains', array_values( array_unique( $aff_domains ) ) );

        // Flush rewrite rules if compare slug changed.
        update_option( 'rtg_flush_rewrite', 1 );
    }

    private function handle_rating_delete() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        $rating_id = intval( $_GET['rating_id'] );
        check_admin_referer( 'rtg_delete_rating_' . $rating_id );

        RTG_Database::delete_rating( $rating_id );

        $redirect_args = array( 'page' => 'rtg-reviews', 'message' => 'deleted' );
        if ( ! empty( $_GET['status'] ) ) {
            $redirect_args['status'] = sanitize_text_field( $_GET['status'] );
        }
        wp_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
        exit;
    }

    private function handle_review_status() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        $rating_id = intval( $_GET['rating_id'] );
        $action    = sanitize_text_field( $_GET['action'] );
        $status    = $action === 'approve_review' ? 'approved' : 'rejected';

        check_admin_referer( 'rtg_review_' . $action . '_' . $rating_id );

        RTG_Database::update_review_status( $rating_id, $status );

        // Send approval notification email to the reviewer.
        if ( $status === 'approved' ) {
            $review = RTG_Database::get_review_by_id( $rating_id );
            if ( $review ) {
                $user_id = (int) $review['user_id'];

                if ( $user_id > 0 ) {
                    $user  = get_user_by( 'ID', $user_id );
                    $email = $user ? $user->user_email : '';
                    $name  = $user ? $user->display_name : 'Reviewer';
                } else {
                    $email = $review['guest_email'] ?? '';
                    $name  = $review['guest_name'] ?? 'Guest';
                }

                if ( $email ) {
                    RTG_Mailer::send_approval_notification( $email, $name, $review, $review );
                }
            }
        }

        // Preserve current tab in redirect.
        $redirect_args = array( 'page' => 'rtg-reviews', 'message' => $status );
        if ( ! empty( $_GET['status'] ) ) {
            $redirect_args['status'] = sanitize_text_field( $_GET['status'] );
        }

        wp_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
        exit;
    }

    private function handle_tire_duplicate() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        $tire_id = sanitize_text_field( $_GET['tire_id'] );
        check_admin_referer( 'rtg_duplicate_' . $tire_id );

        $source = RTG_Database::get_tire( $tire_id );
        if ( ! $source ) {
            wp_redirect( admin_url( 'admin.php?page=rtg-tires&message=error' ) );
            exit;
        }

        // Build new tire data from source, with a new tire_id.
        $new_tire_id = RTG_Database::get_next_tire_id();
        $data = $source;
        unset( $data['id'], $data['created_at'], $data['updated_at'] );
        $data['tire_id'] = $new_tire_id;

        $new_id = RTG_Database::insert_tire( $data );
        if ( $new_id ) {
            wp_redirect( admin_url( 'admin.php?page=rtg-tire-edit&id=' . $new_id . '&message=duplicated' ) );
        } else {
            wp_redirect( admin_url( 'admin.php?page=rtg-tires&message=error' ) );
        }
        exit;
    }

    // --- Wheel Handlers ---

    private function handle_wheel_save() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        check_admin_referer( 'rtg_wheel_save', 'rtg_wheel_nonce' );

        $editing_id = isset( $_POST['editing_id'] ) ? intval( $_POST['editing_id'] ) : 0;

        $post = wp_unslash( $_POST );

        $vehicles_arr = isset( $post['vehicles'] ) && is_array( $post['vehicles'] )
            ? array_map( 'sanitize_text_field', $post['vehicles'] )
            : array();

        // The rear size of a staggered wheel, stored in alt_sizes. The same
        // size front and rear isn't staggered.
        $rear_size = sanitize_text_field( $post['rear_size'] ?? '' );
        if ( sanitize_text_field( $post['stock_size'] ?? '' ) === $rear_size ) {
            $rear_size = '';
        }

        $data = array(
            'name'         => sanitize_text_field( $post['wheel_name'] ?? '' ),
            'stock_size'   => sanitize_text_field( $post['stock_size'] ?? '' ),
            'alt_sizes'    => $rear_size,
            'vehicles'     => implode( ', ', $vehicles_arr ),
            // No image: the guide lists sizes, not wheel photos. The column
            // keeps whatever it had, since an update only writes these keys.
            // Factory or third-party, and the one sentence shown beside a
            // third-party wheel's sizes. The column is 255 wide.
            'source'       => RTG_Database::normalize_wheel_source( $post['wheel_source'] ?? '' ),
            'fitment_note' => mb_substr( sanitize_text_field( $post['fitment_note'] ?? '' ), 0, 255 ),
            'sort_order'   => intval( $post['sort_order'] ?? 0 ),
        );

        if ( $editing_id > 0 ) {
            $existing = RTG_Database::get_wheel( $editing_id );
            if ( ! $existing ) {
                wp_redirect( admin_url( 'admin.php?page=rtg-wheels&message=error' ) );
                exit;
            }
            RTG_Database::update_wheel( $editing_id, $data );
            wp_redirect( admin_url( 'admin.php?page=rtg-wheels&message=updated' ) );
        } else {
            RTG_Database::insert_wheel( $data );
            wp_redirect( admin_url( 'admin.php?page=rtg-wheels&message=added' ) );
        }
        exit;
    }

    private function handle_wheel_delete() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        $wheel_id = intval( $_GET['wheel_id'] );
        check_admin_referer( 'rtg_delete_wheel_' . $wheel_id );

        RTG_Database::delete_wheel( $wheel_id );
        wp_redirect( admin_url( 'admin.php?page=rtg-wheels&message=deleted' ) );
        exit;
    }

    /**
     * Build full image URL by prepending the standard prefix if needed.
     */
    private function build_image_url( $value ) {
        $value = trim( $value );
        if ( empty( $value ) ) {
            return '';
        }
        // If it already starts with http(s), treat as a full URL.
        if ( preg_match( '#^https?://#i', $value ) ) {
            return esc_url_raw( $value );
        }
        // Otherwise prepend the standard prefix.
        $prefix = 'https://riviantrackr.com/assets/tire-guide/images/';
        return esc_url_raw( $prefix . $value );
    }

    // --- CSV Import / Export ---

    /**
     * CSV column order — matches the database columns used for tire data.
     */
    private static $csv_columns = array(
        'tire_id', 'size', 'diameter', 'brand', 'model', 'model_aliases', 'category',
        'price', 'mileage_warranty', 'weight_lb', 'three_pms', 'tread',
        'load_index', 'max_load_lb', 'load_range', 'speed_rating', 'psi',
        'utqg', 'tags', 'link', 'bundle_link', 'image', 'review_link', 'sort_order',
        'slug', 'roamer_tire_id',
    );

    private function handle_csv_export() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        check_admin_referer( 'rtg_csv_export' );

        $tires = RTG_Database::get_all_tires();

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="rivian-tire-guide-' . gmdate( 'Y-m-d' ) . '.csv"' );
        header( 'Pragma: no-cache' );
        header( 'Expires: 0' );

        $output = fopen( 'php://output', 'w' );

        // Header row.
        fputcsv( $output, self::$csv_columns );

        // Data rows.
        foreach ( $tires as $tire ) {
            $row = array();
            foreach ( self::$csv_columns as $col ) {
                $row[] = isset( $tire[ $col ] ) ? $tire[ $col ] : '';
            }
            fputcsv( $output, $row );
        }

        fclose( $output );
        exit;
    }

    private function handle_csv_import() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }

        check_admin_referer( 'rtg_csv_import', 'rtg_import_nonce' );

        if ( empty( $_FILES['rtg_csv_file']['tmp_name'] ) ) {
            wp_redirect( admin_url( 'admin.php?page=rtg-import&message=no_file' ) );
            exit;
        }

        $file = $_FILES['rtg_csv_file'];

        // Validate file type by extension and MIME type.
        $ext = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        if ( $ext !== 'csv' ) {
            wp_redirect( admin_url( 'admin.php?page=rtg-import&message=invalid_type' ) );
            exit;
        }

        if ( function_exists( 'finfo_open' ) ) {
            $finfo = finfo_open( FILEINFO_MIME_TYPE );
            $mime  = finfo_file( $finfo, $file['tmp_name'] );
            finfo_close( $finfo );
            $allowed_mimes = array( 'text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel' );
            if ( ! in_array( $mime, $allowed_mimes, true ) ) {
                wp_redirect( admin_url( 'admin.php?page=rtg-import&message=invalid_type' ) );
                exit;
            }
        }

        // Limit file size to 2MB.
        if ( $file['size'] > 2 * 1024 * 1024 ) {
            wp_redirect( admin_url( 'admin.php?page=rtg-import&message=too_large' ) );
            exit;
        }

        $handle = fopen( $file['tmp_name'], 'r' );
        if ( ! $handle ) {
            wp_redirect( admin_url( 'admin.php?page=rtg-import&message=read_error' ) );
            exit;
        }

        // Read header row.
        $header = fgetcsv( $handle );
        if ( ! $header ) {
            fclose( $handle );
            wp_redirect( admin_url( 'admin.php?page=rtg-import&message=empty_file' ) );
            exit;
        }

        // Normalize headers.
        $header = array_map( function ( $h ) {
            return strtolower( trim( $h ) );
        }, $header );

        // Build column index map.
        $col_map = array();
        foreach ( self::$csv_columns as $col ) {
            $index = array_search( $col, $header, true );
            if ( false !== $index ) {
                $col_map[ $col ] = $index;
            }
        }

        // Must have at least brand and model columns.
        if ( ! isset( $col_map['brand'] ) || ! isset( $col_map['model'] ) ) {
            fclose( $handle );
            wp_redirect( admin_url( 'admin.php?page=rtg-import&message=missing_columns' ) );
            exit;
        }

        $imported = 0;
        $updated  = 0;
        $skipped  = 0;
        $mode     = sanitize_text_field( wp_unslash( $_POST['import_mode'] ?? 'skip' ) );

        while ( ( $row = fgetcsv( $handle ) ) !== false ) {
            if ( empty( array_filter( $row ) ) ) {
                continue; // Skip blank rows.
            }

            $result = $this->import_csv_row( $row, $col_map, $mode );
            if ( 'imported' === $result ) {
                $imported++;
            } elseif ( 'updated' === $result ) {
                $updated++;
            } else {
                $skipped++;
            }
        }

        fclose( $handle );

        $args = array(
            'page'     => 'rtg-import',
            'message'  => 'imported',
            'imported' => $imported,
            'updated'  => $updated,
            'skipped'  => $skipped,
        );
        wp_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Import a single CSV data row.
     *
     * @param array  $row     Raw cells from fgetcsv.
     * @param array  $col_map Column name => cell index, only for columns
     *                        actually present in the file's header.
     * @param string $mode    'update' overwrites an existing tire_id;
     *                        anything else skips it.
     * @return string 'imported', 'updated', or 'skipped'.
     */
    public function import_csv_row( $row, $col_map, $mode ) {
        $data = array();
        foreach ( self::$csv_columns as $col ) {
            if ( isset( $col_map[ $col ] ) && isset( $row[ $col_map[ $col ] ] ) ) {
                $data[ $col ] = trim( $row[ $col_map[ $col ] ] );
            } else {
                $data[ $col ] = '';
            }
        }

        // Sanitize.
        $data = $this->sanitize_tire_import( $data );

        // Auto-generate tire_id if blank.
        if ( empty( $data['tire_id'] ) ) {
            $data['tire_id'] = RTG_Database::get_next_tire_id();
        }

        // Check for duplicates.
        if ( RTG_Database::tire_id_exists( $data['tire_id'] ) ) {
            if ( $mode !== 'update' ) {
                return 'skipped';
            }

            // Only write the columns the file actually carries — a column
            // absent from the header must not blank the stored value.
            $partial = array_intersect_key( $data, $col_map );
            unset( $partial['tire_id'] );

            // The slug is applied through its own setter, which keeps it
            // unique and records the 301 from the old one; a blank cell
            // leaves the stored slug alone.
            $slug = (string) ( $partial['slug'] ?? '' );
            unset( $partial['slug'] );

            RTG_Database::update_tire( $data['tire_id'], $partial );
            if ( '' !== $slug ) {
                RTG_Database::set_tire_slug( $data['tire_id'], $slug );
            }
            return 'updated';
        }

        $slug = (string) ( $data['slug'] ?? '' );
        unset( $data['slug'] );

        RTG_Database::insert_tire( $data );
        if ( '' !== $slug ) {
            RTG_Database::set_tire_slug( $data['tire_id'], $slug );
        }
        return 'imported';
    }

    private function sanitize_tire_import( $data ) {
        $text_fields = array(
            'tire_id', 'size', 'diameter', 'brand', 'model', 'category',
            'three_pms', 'tread', 'load_index', 'load_range', 'speed_rating',
            'psi', 'utqg', 'tags', 'roamer_tire_id',
        );
        foreach ( $text_fields as $field ) {
            $data[ $field ] = sanitize_text_field( $data[ $field ] ?? '' );
        }

        $data['price']            = floatval( $data['price'] ?? 0 );
        $data['mileage_warranty'] = intval( $data['mileage_warranty'] ?? 0 );
        $data['weight_lb']        = floatval( $data['weight_lb'] ?? 0 );
        $data['max_load_lb']      = intval( $data['max_load_lb'] ?? 0 );
        $data['sort_order']       = intval( $data['sort_order'] ?? 0 );

        // One alias per line, sanitized per line — sanitize_text_field would
        // strip the newlines the format depends on. Same treatment as the
        // tire edit form.
        $data['model_aliases'] = implode( "\n", array_filter( array_map(
            'sanitize_text_field',
            preg_split( '/[\r\n]+/', (string) ( $data['model_aliases'] ?? '' ) )
        ) ) );

        $data['slug']        = sanitize_title( $data['slug'] ?? '' );
        $data['link']        = esc_url_raw( $data['link'] ?? '' );
        $data['bundle_link'] = esc_url_raw( $data['bundle_link'] ?? '' );
        $data['image']       = esc_url_raw( $data['image'] ?? '' );
        $data['review_link'] = esc_url_raw( $data['review_link'] ?? '' );

        return $data;
    }
}
