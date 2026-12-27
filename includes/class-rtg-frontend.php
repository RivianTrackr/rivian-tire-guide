<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class RTG_Frontend {

    private $shortcode_present = false;

    public function __construct() {
        add_shortcode( 'rivian_tire_guide', array( $this, 'render_shortcode' ) );
        add_shortcode( 'rivian_user_reviews', array( $this, 'render_user_reviews_shortcode' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_assets' ), 20 );
    }

    public function render_shortcode( $atts ) {
        $this->shortcode_present = true;

        // Parse shortcode attributes for pre-filtering.
        $atts = shortcode_atts( array(
            'vehicle'  => '',
            'size'     => '',
            'brand'    => '',
            'category' => '',
            'sort'     => '',
            '3pms'     => '',
        ), $atts, 'rivian_tire_guide' );

        // Enqueue assets now that we know the shortcode is on the page.
        $this->enqueue_assets( $atts );

        ob_start();
        include RTG_PLUGIN_DIR . 'frontend/templates/tire-guide.php';
        return RTG_Theme_Render::ad_blocklist_markup() . ob_get_clean();
    }

    public function render_user_reviews_shortcode( $atts ) {
        $this->enqueue_user_reviews_assets();

        ob_start();
        include RTG_PLUGIN_DIR . 'frontend/templates/user-reviews.php';
        return RTG_Theme_Render::ad_blocklist_markup() . ob_get_clean();
    }

    /**
     * The page that lists a member's reviews.
     *
     * With a user ID the URL names that member (`?reviewer=ID`), the form a
     * reviewer's name on a tire page links to. Without one it is the bare
     * page, which `user-reviews.js` reads as "the visitor's own reviews" when
     * they are signed in, so a "My reviews" menu item can point at it as is.
     * Guest reviews carry no user ID and get no link: pass 0 and you get the
     * bare page back.
     *
     * @param int $user_id WordPress user ID, or 0 for the bare page.
     * @return string Absolute URL.
     */
    public static function user_reviews_url( $user_id = 0 ) {
        $settings = get_option( 'rtg_settings', array() );
        $slug     = sanitize_title( $settings['user_reviews_slug'] ?? 'user-reviews' );
        $url      = home_url( '/' . ( $slug ?: 'user-reviews' ) . '/' );
        $user_id  = absint( $user_id );
        return $user_id > 0 ? add_query_arg( 'reviewer', $user_id, $url ) : $url;
    }

    private function enqueue_user_reviews_assets() {
        $suffix = self::asset_suffix();

        // The page's own stylesheet (frontend/css/user-reviews.css): the
        // guide's tokens and the tire page's components for this page's
        // markup, built and cached like every other asset. The admin's color
        // overrides land inline on .ur-root from the template.
        wp_enqueue_style(
            'rtg-user-reviews',
            RTG_PLUGIN_URL . 'frontend/css/user-reviews' . $suffix . '.css',
            array(),
            RTG_VERSION
        );
        self::enqueue_light_mode();

        wp_enqueue_script(
            'rtg-user-reviews',
            RTG_PLUGIN_URL . 'frontend/js/user-reviews' . $suffix . '.js',
            array(),
            RTG_VERSION,
            true
        );

        $settings = get_option( 'rtg_settings', array() );

        wp_localize_script( 'rtg-user-reviews', 'rtgUserReviews', array(
            'ajaxurl'       => admin_url( 'admin-ajax.php' ),
            'nonce'         => wp_create_nonce( 'tire_rating_nonce' ),
            'tireGuideUrl'  => RTG_Tire_Page::guide_url(),
            // A card's tire links to its page: base + slug + '/'.
            'tirePageBase'  => home_url( '/' . RTG_Tire_Page::slug_base() . '/' ),
            'tireReviewUrl' => home_url( '/' . sanitize_title( $settings['tire_review_slug'] ?? 'tire-review' ) . '/' ),
            // The bare page (no ?reviewer=) shows the signed-in visitor's own
            // reviews; a signed-out visitor is pointed at the login form and
            // comes back here.
            'currentUserId' => get_current_user_id(),
            'loginUrl'      => wp_login_url( self::user_reviews_url() ),
        ) );
    }

    public function maybe_enqueue_assets() {
        // Early detection via has_shortcode for pages that cache.
        global $post;
        if ( is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, 'rivian_tire_guide' ) ) {
            $this->enqueue_assets();
        }
    }

    /**
     * Return '.min' when minified assets exist and SCRIPT_DEBUG is off.
     */
    /**
     * Site light mode (frontend/css/rtg-light.css, built by tools/build-light.mjs).
     * Every rule in it is scoped to html[data-rt-theme="light"], which RivianTrackr's
     * color modes set on <html>, so it changes nothing on a page without the attribute.
     * Safe to call more than once.
     */
    public static function enqueue_light_mode() {
        wp_enqueue_style(
            'rtg-light',
            RTG_PLUGIN_URL . 'frontend/css/rtg-light' . self::asset_suffix() . '.css',
            array(),
            RTG_VERSION
        );
    }

    private static function asset_suffix() {
        if ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) {
            return '';
        }
        if ( file_exists( RTG_PLUGIN_DIR . 'frontend/js/rivian-tires.min.js' ) ) {
            return '.min';
        }
        return '';
    }

    private function enqueue_assets( $shortcode_atts = array() ) {
        if ( wp_script_is( 'rtg-tire-guide', 'enqueued' ) ) {
            return;
        }

        $settings = get_option( 'rtg_settings', array() );
        $compare_slug = $settings['compare_slug'] ?? 'tire-compare';

        $suffix = self::asset_suffix();

        // The dialog shell first, so the guide's own rules win any tie.
        wp_enqueue_style(
            'rtg-dialog',
            RTG_PLUGIN_URL . 'frontend/css/rtg-dialog' . $suffix . '.css',
            array(),
            RTG_VERSION
        );
        wp_enqueue_style(
            'rtg-styles',
            RTG_PLUGIN_URL . 'frontend/css/rivian-tires' . $suffix . '.css',
            array( 'rtg-dialog' ),
            RTG_VERSION
        );
        self::enqueue_light_mode();

        $this->inject_theme_color_overrides();

        // JS — no PapaParse needed.
        wp_enqueue_script(
            'rtg-tire-guide',
            RTG_PLUGIN_URL . 'frontend/js/rivian-tires' . $suffix . '.js',
            array(),
            RTG_VERSION,
            true
        );

        $server_side        = ! empty( $settings['server_side_pagination'] );

        // Build shortcode pre-filter overrides.
        $prefilters = array();
        if ( ! empty( $shortcode_atts['vehicle'] ) ) {
            $vehicle_val = sanitize_text_field( $shortcode_atts['vehicle'] );
            $vehicle_map = RTG_Database::get_vehicle_size_map();
            if ( isset( $vehicle_map[ $vehicle_val ] ) ) {
                $prefilters['vehicle'] = $vehicle_val;
            }
        }
        if ( ! empty( $shortcode_atts['size'] ) ) {
            $prefilters['size'] = sanitize_text_field( $shortcode_atts['size'] );
        }
        if ( ! empty( $shortcode_atts['brand'] ) ) {
            $prefilters['brand'] = sanitize_text_field( $shortcode_atts['brand'] );
        }
        if ( ! empty( $shortcode_atts['category'] ) ) {
            $prefilters['category'] = sanitize_text_field( $shortcode_atts['category'] );
        }
        if ( ! empty( $shortcode_atts['sort'] ) ) {
            $allowed_sorts = array( 'roamer-efficiency', 'price-asc', 'price-desc', 'warranty-desc', 'weight-asc', 'newest', 'rating-desc', 'most-reviewed' );
            $sort_val = sanitize_text_field( $shortcode_atts['sort'] );
            if ( in_array( $sort_val, $allowed_sorts, true ) ) {
                $prefilters['sort'] = $sort_val;
            }
        }
        if ( strtolower( $shortcode_atts['3pms'] ?? '' ) === 'yes' ) {
            $prefilters['three_pms'] = true;
        }

        // Localize tire data.
        $localized = array(
            'settings' => array(
                'rowsPerPage'     => intval( $settings['rows_per_page'] ?? 12 ),
                'compareUrl'      => home_url( '/' . $compare_slug . '/' ),
                'tirePageUrl'     => home_url( '/' . RTG_Tire_Page::slug_base() . '/' ),
                'userReviewsUrl'  => self::user_reviews_url(),
                // Saved tires: where the list lives, and the member's IDs so
                // the hearts paint on first render (refreshed from the
                // ratings response in case this page came from a cache).
                'savedTiresUrl'   => RTG_Saved_Tires::url(),
                'savedTireIds'    => is_user_logged_in() ? RTG_Database::get_saved_tire_ids( get_current_user_id() ) : array(),
                // A tapped star on a card opens the review page with the tire and star set.
                'tireReviewUrl'   => home_url( '/' . sanitize_title( $settings['tire_review_slug'] ?? 'tire-review' ) . '/' ),
                'serverSide'      => $server_side,
                'ajaxurl'         => admin_url( 'admin-ajax.php' ),
                'tireNonce'       => wp_create_nonce( 'rtg_tire_nonce' ),
                'analyticsNonce'  => wp_create_nonce( 'rtg_analytics_nonce' ),
                'adminSizes'      => array_values( RTG_Admin::get_dropdown_options( 'sizes' ) ),
                'vehicleSizeMap'  => RTG_Database::get_vehicle_size_map(),
                // Per vehicle, the sizes Rivian never offered that an
                // aftermarket wheel in the guide takes: what the size menu
                // suffixes and the card's "3rd-party wheels" note read.
                'thirdPartySizes' => RTG_Database::get_third_party_size_map(),
                // Rear sizes of staggered wheels: priced as a pair, not a set of four.
                'rearOnlySizes'   => RTG_Database::get_rear_only_sizes(),
                // The load-index floor per vehicle (Tire Discovery settings)
                // and the stale-price threshold: what the card's fitment
                // warning and "price as of" hint are judged against.
                'loadIndexFloors' => RTG_Fitment::floors(),
                'stalePriceDays'  => RTG_Stale_Prices::stale_days(),
                // How long a retailer's out-of-stock word stays worth saying.
                'stockFreshDays'  => RTG_Stock_Sync::FRESH_DAYS,
                // The "What's new" pill: where the notes live, the JSON the
                // modal loads, and the newest version so the pill can show
                // a dot until this browser has opened it.
                'whatsNewUrl'     => RTG_Whats_New::url(),
                'whatsNewRest'    => RTG_Whats_New::rest_url(),
                'whatsNewVersion' => RTG_Whats_New::latest_version(),
                // "Help me choose": the route, and the form's choices, so the
                // labels live in one place (PHP) and the modal only renders them.
                'advisor'         => array(
                    'enabled'    => RTG_Advisor::is_enabled(),
                    'live'       => RTG_Advisor::is_live(),
                    'url'        => RTG_Advisor::advise_url(),
                    'priorities' => RTG_Advisor::PRIORITIES,
                    'budgets'    => array_map(
                        function ( $value, $label ) {
                            return array( 'value' => (string) $value, 'label' => $label );
                        },
                        array_keys( RTG_Advisor::BUDGETS ),
                        array_values( RTG_Advisor::BUDGETS )
                    ),
                ),
            ),
        );

        if ( ! empty( $prefilters ) ) {
            $localized['settings']['prefilters'] = $prefilters;
        }

        // Only embed full tire array when client-side mode is active.
        if ( ! $server_side ) {
            $localized['tires'] = RTG_Database::get_tires_as_array();
        }

        wp_localize_script( 'rtg-tire-guide', 'rtgData', $localized );

        // Rating system localization.
        wp_localize_script( 'rtg-tire-guide', 'tireRatingAjax', array(
            'ajaxurl'      => admin_url( 'admin-ajax.php' ),
            'nonce'        => wp_create_nonce( 'tire_rating_nonce' ),
            'is_logged_in' => is_user_logged_in(),
            'login_url'    => wp_login_url( get_permalink() ),
            'timezone'     => wp_timezone_string(),
        ) );
    }

    private function inject_theme_color_overrides() {
        $settings     = get_option( 'rtg_settings', array() );
        $theme_colors = $settings['theme_colors'] ?? array();

        if ( empty( $theme_colors ) ) {
            return;
        }

        $var_map = array(
            'accent'       => '--rtg-accent',
            'accent_hover' => '--rtg-accent-hover',
            'bg_primary'   => '--rtg-bg-primary',
            'bg_card'      => '--rtg-bg-card',
            'bg_input'     => '--rtg-bg-input',
            'bg_deep'      => '--rtg-bg-deep',
            'text_primary' => '--rtg-text-primary',
            'text_light'   => '--rtg-text-light',
            'text_muted'   => '--rtg-text-muted',
            'text_heading' => '--rtg-text-heading',
            'border'       => '--rtg-border',
            'star_filled'  => '--rtg-star-filled',
            'star_user'    => '--rtg-star-user',
            'star_empty'   => '--rtg-star-empty',
        );

        $css_vars = '';
        foreach ( $var_map as $key => $prop ) {
            if ( ! empty( $theme_colors[ $key ] ) ) {
                // Re-validate hex color at render time to prevent CSS injection.
                $color = sanitize_hex_color( $theme_colors[ $key ] );
                if ( $color ) {
                    $css_vars .= $prop . ':' . $color . ';';
                }
            }
        }

        if ( $css_vars ) {
            wp_add_inline_style( 'rtg-styles', ':root{' . $css_vars . '}' );
        }
    }
}
