<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class RTG_Ajax {

    /**
     * Review-write rate limit (per user/guest fingerprint).
     * Reviews are expensive to moderate and spammy, so the ceiling is tight.
     */
    const RATE_LIMIT_MAX    = 3;
    const RATE_LIMIT_WINDOW = 300; // seconds (5 minutes)

    /**
     * Public read-endpoint rate limit (per fingerprint).
     * Generous enough for interactive filtering and normal browsing.
     */
    const PUBLIC_READ_LIMIT  = 120;
    const PUBLIC_READ_WINDOW = 60; // seconds

    /**
     * Public analytics (track_click / track_search) rate limit.
     * Higher ceiling so typing in the search box isn't throttled.
     */
    const PUBLIC_TRACK_LIMIT  = 240;
    const PUBLIC_TRACK_WINDOW = 60; // seconds

    /**
     * Sort keys allowed from the client when calling get_tires().
     * Centralized here so validation stays in one place; the frontend sort
     * dropdown is the canonical list of user-visible sorts.
     */
    const ALLOWED_SORTS = array(
        'price-asc',
        'price-desc',
        'warranty-desc',
        'weight-asc',
        'newest',
        'roamer-efficiency',
    );

    /**
     * Resolve a stable per-visitor identifier for rate limiting.
     *
     * Prefers the logged-in user ID; otherwise falls back to a hash of
     * REMOTE_ADDR + User-Agent so a single spoofed IP can't bypass the
     * limit from multiple clients.
     *
     * @return string Opaque identifier.
     */
    private function get_client_fingerprint() {
        return RTG_Rate_Limiter::fingerprint();
    }

    /**
     * Log a security-relevant event to error_log when WP_DEBUG_LOG is on.
     * Keeps the user-facing message opaque while preserving an audit trail.
     *
     * @param string $event   Short event identifier (e.g. "nonce_fail").
     * @param string $handler Handler method name.
     * @param array  $context Optional structured context.
     */
    private function log_security_event( $event, $handler, $context = array() ) {
        if ( ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
            return;
        }
        $payload = array_merge(
            array(
                'event'   => $event,
                'handler' => $handler,
                'fp'      => $this->get_client_fingerprint(),
            ),
            $context
        );
        error_log( '[RTG] ' . wp_json_encode( $payload ) );
    }

    public function __construct() {
        // Review handlers — available to both logged-in and logged-out users.
        add_action( 'wp_ajax_get_tire_ratings', array( $this, 'get_tire_ratings' ) );
        add_action( 'wp_ajax_nopriv_get_tire_ratings', array( $this, 'get_tire_ratings' ) );

        // Submit review — logged-in users only.
        add_action( 'wp_ajax_submit_tire_rating', array( $this, 'submit_tire_rating' ) );

        // Delete own rating — logged-in users only.
        add_action( 'wp_ajax_delete_tire_rating', array( $this, 'delete_tire_rating' ) );

        // Submit guest review — non-logged-in users only.
        add_action( 'wp_ajax_nopriv_submit_guest_tire_rating', array( $this, 'submit_guest_tire_rating' ) );

        // Has this email already reviewed this tire? Asked by the review page
        // as soon as the email is typed, so nobody writes a review and then
        // hits the duplicate wall at Submit.
        add_action( 'wp_ajax_nopriv_rtg_check_guest_review', array( $this, 'check_guest_review' ) );

        // Get reviews for a tire — public.
        add_action( 'wp_ajax_get_tire_reviews', array( $this, 'get_tire_reviews' ) );
        add_action( 'wp_ajax_nopriv_get_tire_reviews', array( $this, 'get_tire_reviews' ) );

        // Get reviews by a user — public.
        add_action( 'wp_ajax_rtg_get_user_reviews', array( $this, 'get_user_reviews' ) );
        add_action( 'wp_ajax_nopriv_rtg_get_user_reviews', array( $this, 'get_user_reviews' ) );

        // Saved tires — members only (no nopriv): the heart on a card or a
        // tire page, and the saved page's list.
        add_action( 'wp_ajax_rtg_toggle_saved_tire', array( $this, 'toggle_saved_tire' ) );
        add_action( 'wp_ajax_rtg_get_saved_tires', array( $this, 'get_saved_tires' ) );

        // Server-side filtered tire listing — public.
        add_action( 'wp_ajax_rtg_get_tires', array( $this, 'get_tires' ) );
        add_action( 'wp_ajax_nopriv_rtg_get_tires', array( $this, 'get_tires' ) );

        // Filter dropdown options — public.
        add_action( 'wp_ajax_rtg_get_filter_options', array( $this, 'get_filter_options' ) );
        add_action( 'wp_ajax_nopriv_rtg_get_filter_options', array( $this, 'get_filter_options' ) );

        // Admin: update tire links (affiliate link management).
        add_action( 'wp_ajax_rtg_update_tire_links', array( $this, 'update_tire_links' ) );

        // Analytics: click tracking — public.
        add_action( 'wp_ajax_rtg_track_click', array( $this, 'track_click' ) );
        add_action( 'wp_ajax_nopriv_rtg_track_click', array( $this, 'track_click' ) );

        // Analytics: search tracking — public.
        add_action( 'wp_ajax_rtg_track_search', array( $this, 'track_search' ) );
        add_action( 'wp_ajax_nopriv_rtg_track_search', array( $this, 'track_search' ) );

        // Analytics: admin data endpoint.
        add_action( 'wp_ajax_rtg_get_analytics', array( $this, 'get_analytics' ) );

        // Link health check — admin only.
        add_action( 'wp_ajax_rtg_check_links', array( $this, 'check_links' ) );
        add_action( 'wp_ajax_rtg_check_links_start', array( $this, 'check_links_start' ) );
        add_action( 'wp_ajax_rtg_check_links_batch', array( $this, 'check_links_batch' ) );
        add_action( 'wp_ajax_rtg_check_links_finish', array( $this, 'check_links_finish' ) );

        // Roamer sync — admin only.
        add_action( 'wp_ajax_rtg_roamer_sync_now', array( $this, 'roamer_sync_now' ) );
        add_action( 'wp_ajax_rtg_roamer_assign', array( $this, 'roamer_assign' ) );
        add_action( 'wp_ajax_rtg_roamer_unlink', array( $this, 'roamer_unlink' ) );
        add_action( 'wp_ajax_rtg_roamer_hide', array( $this, 'roamer_hide' ) );
        add_action( 'wp_ajax_rtg_roamer_restore', array( $this, 'roamer_restore' ) );

        // Tire Discovery (affiliate catalog candidates).
        add_action( 'wp_ajax_rtg_catalog_sync_now', array( $this, 'catalog_sync_now' ) );
        add_action( 'wp_ajax_rtg_candidate_set_status', array( $this, 'candidate_set_status' ) );
        add_action( 'wp_ajax_rtg_cj_test_connection', array( $this, 'cj_test_connection' ) );

        add_action( 'wp_ajax_rtg_fetch_tire_image', array( $this, 'fetch_tire_image' ) );
        add_action( 'wp_ajax_rtg_upload_tire_image', array( $this, 'upload_tire_image' ) );
        add_action( 'wp_ajax_rtg_adopt_model_alias', array( $this, 'adopt_model_alias' ) );
        add_action( 'wp_ajax_rtg_price_check', array( $this, 'price_check' ) );
        add_action( 'wp_ajax_rtg_candidate_bulk', array( $this, 'candidate_bulk' ) );
    }

    /**
     * Get ratings for an array of tire IDs.
     * Available to both logged-in and logged-out users.
     * Nonce verified for logged-in users; open for public reads.
     */
    public function get_tire_ratings() {
        // Verify nonce for logged-in users to prevent CSRF.
        if ( is_user_logged_in() ) {
            if ( ! check_ajax_referer( 'tire_rating_nonce', 'nonce', false ) ) {
                wp_send_json_error( 'Security check failed.' );
            }
        }

        $raw_ids  = isset( $_POST['tire_ids'] ) ? (array) $_POST['tire_ids'] : array();
        $raw_ids  = array_slice( $raw_ids, 0, 200 ); // Cap to prevent query explosion.
        $tire_ids = array();

        foreach ( $raw_ids as $id ) {
            $clean = sanitize_text_field( $id );
            if ( RTG_Database::validate_tire_id( $clean ) ) {
                $tire_ids[] = $clean;
            }
        }

        if ( empty( $tire_ids ) ) {
            wp_send_json_success( array(
                'ratings'      => array(),
                'user_ratings' => array(),
                'is_logged_in' => is_user_logged_in(),
            ) );
        }

        $ratings      = RTG_Database::get_tire_ratings( $tire_ids );
        $user_ratings = array();

        if ( is_user_logged_in() ) {
            $user_data = RTG_Database::get_user_ratings( $tire_ids, get_current_user_id() );
            // Extract just the rating number for backward compatibility,
            // and include full user review data separately.
            foreach ( $user_data as $tid => $data ) {
                $user_ratings[ $tid ] = $data['rating'];
            }
        }

        wp_send_json_success( array(
            'ratings'        => $ratings,
            'user_ratings'   => $user_ratings,
            'user_reviews'   => $user_data ?? array(),
            'is_logged_in'   => is_user_logged_in(),
            // The member's saved tires ride along: this response is never
            // page-cached, so the hearts are right even when the page was.
            'saved_tire_ids' => is_user_logged_in() ? RTG_Database::get_saved_tire_ids( get_current_user_id() ) : array(),
        ) );
    }

    /**
     * Submit a tire rating.
     * Logged-in users only, with nonce verification and rate limiting.
     */
    public function submit_tire_rating() {
        // Verify nonce.
        if ( ! check_ajax_referer( 'tire_rating_nonce', 'nonce', false ) ) {
            $this->log_security_event( 'nonce_fail', __METHOD__ );
            wp_send_json_error( 'Security check failed.' );
        }

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( 'You must be logged in to rate tires.' );
        }

        $user_id = get_current_user_id();

        // Rate limiting: max submissions per window per user.
        if ( $this->check_rate_limit( 'review_user', (string) $user_id, self::RATE_LIMIT_MAX, self::RATE_LIMIT_WINDOW ) ) {
            $this->log_security_event( 'rate_limit_hit', __METHOD__, array( 'uid' => $user_id ) );
            wp_send_json_error( 'Too many rating submissions. Please wait a moment and try again.' );
        }

        // Strip WordPress magic quotes before sanitizing.
        $post = wp_unslash( $_POST );

        $tire_id      = sanitize_text_field( $post['tire_id'] ?? '' );
        $rating       = intval( $post['rating'] ?? 0 );
        $review_title = sanitize_text_field( $post['review_title'] ?? '' );
        $review_text  = sanitize_textarea_field( $post['review_text'] ?? '' );

        // Validate tire_id format.
        if ( ! RTG_Database::validate_tire_id( $tire_id ) ) {
            wp_send_json_error( 'Invalid tire ID.' );
        }

        // Validate rating range.
        if ( $rating < 1 || $rating > 5 ) {
            wp_send_json_error( 'Rating must be between 1 and 5.' );
        }

        // Validate review field lengths.
        if ( mb_strlen( $review_title ) > 200 ) {
            wp_send_json_error( 'Review title must be 200 characters or less.' );
        }

        if ( mb_strlen( $review_text ) > 5000 ) {
            wp_send_json_error( 'Review text must be 5,000 characters or less.' );
        }

        // Verify the tire exists before accepting a rating.
        $tire = RTG_Database::get_tire( $tire_id );
        if ( ! $tire ) {
            wp_send_json_error( 'Tire not found.' );
        }

        // Determine the review status that will be applied.
        $is_admin           = user_can( $user_id, 'manage_options' );
        $has_review_content = ! empty( $review_text ) || ! empty( $review_title );
        if ( $has_review_content && ! $is_admin ) {
            $review_status = 'pending';
        } else {
            $review_status = 'approved';
        }

        // Save the rating with optional review and the optional details
        // (vehicle, miles, owner flag, per-axis stars); anything malformed
        // is dropped by normalize_review_details(), never rejected.
        RTG_Database::set_rating( $tire_id, $user_id, $rating, $review_title, $review_text, $post );

        // Return updated rating data.
        $ratings     = RTG_Database::get_tire_ratings( array( $tire_id ) );
        $tire_rating = $ratings[ $tire_id ] ?? array( 'average' => 0, 'count' => 0, 'review_count' => 0 );

        wp_send_json_success( array(
            'average_rating' => $tire_rating['average'],
            'rating_count'   => $tire_rating['count'],
            'review_count'   => $tire_rating['review_count'],
            'user_rating'    => $rating,
            'user_review'    => $review_text,
            'review_status'  => $review_status,
        ) );
    }

    /**
     * Submit a guest tire review (non-logged-in users).
     * Requires name, email, rating, and review content. Always pending.
     */
    public function submit_guest_tire_rating() {
        // Verify nonce.
        if ( ! check_ajax_referer( 'tire_rating_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        // Honeypot: if the hidden website field has a value, it's a bot.
        if ( ! empty( $_POST['website'] ) ) {
            // Silently pretend success so bots don't know they were caught.
            wp_send_json_success( array( 'review_status' => 'pending' ) );
        }

        // Fingerprint-based rate limiting for guests (resists naive IP spoofing).
        $fingerprint = $this->get_client_fingerprint();
        if ( $this->check_rate_limit( 'review_guest', $fingerprint, self::RATE_LIMIT_MAX, self::RATE_LIMIT_WINDOW ) ) {
            $this->log_security_event( 'rate_limit_hit', __METHOD__ );
            wp_send_json_error( 'Too many submissions. Please wait a moment and try again.' );
        }

        // Strip WordPress magic quotes before sanitizing.
        $post = wp_unslash( $_POST );

        $tire_id      = sanitize_text_field( $post['tire_id'] ?? '' );
        $rating       = intval( $post['rating'] ?? 0 );
        $guest_name   = trim( sanitize_text_field( $post['guest_name'] ?? '' ) );
        $guest_email  = sanitize_email( $post['guest_email'] ?? '' );
        $review_title = sanitize_text_field( $post['review_title'] ?? '' );
        $review_text  = sanitize_textarea_field( $post['review_text'] ?? '' );

        // Validate tire_id format.
        if ( ! RTG_Database::validate_tire_id( $tire_id ) ) {
            wp_send_json_error( 'Invalid tire ID.' );
        }

        // Validate rating range.
        if ( $rating < 1 || $rating > 5 ) {
            wp_send_json_error( 'Rating must be between 1 and 5.' );
        }

        // Validate guest name. Trim first so whitespace-only submissions fail.
        if ( '' === $guest_name || mb_strlen( $guest_name ) > 100 ) {
            wp_send_json_error( 'Name is required (100 characters max).' );
        }

        // Validate guest email.
        if ( empty( $guest_email ) || ! is_email( $guest_email ) ) {
            wp_send_json_error( 'A valid email address is required.' );
        }

        // Validate review field lengths.
        if ( mb_strlen( $review_title ) > 200 ) {
            wp_send_json_error( 'Review title must be 200 characters or less.' );
        }

        if ( mb_strlen( $review_text ) > 5000 ) {
            wp_send_json_error( 'Review text must be 5,000 characters or less.' );
        }

        // Guests must provide review content (not just a star rating).
        if ( empty( $review_title ) && empty( $review_text ) ) {
            wp_send_json_error( 'Please write a review title or body text.' );
        }

        // Verify the tire exists.
        $tire = RTG_Database::get_tire( $tire_id );
        if ( ! $tire ) {
            wp_send_json_error( 'Tire not found.' );
        }

        // Check for duplicate guest review on same tire.
        if ( RTG_Database::guest_review_exists( $guest_email, $tire_id ) ) {
            wp_send_json_error( 'You have already reviewed this tire.' );
        }

        // Save the guest review (always pending) with the optional details.
        RTG_Database::set_guest_rating( $tire_id, $guest_name, $guest_email, $rating, $review_title, $review_text, $post );

        // Notify admin about the new guest review.
        RTG_Mailer::send_admin_guest_review_notification( $guest_name, $guest_email, array(
            'tire_id'      => $tire_id,
            'rating'       => $rating,
            'review_title' => $review_title,
            'review_text'  => $review_text,
        ) );

        wp_send_json_success( array(
            'review_status' => 'pending',
        ) );
    }

    /**
     * Whether a guest email already has a review on a tire.
     *
     * Answers only what the tire page already shows beside the reviewer's
     * name: the star and the month. Rate-limited by fingerprint at a higher
     * ceiling than submissions, since a form can ask this a few times.
     */
    public function check_guest_review() {
        if ( ! check_ajax_referer( 'tire_rating_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        if ( ! empty( $_POST['website'] ) ) {
            wp_send_json_success( array( 'exists' => false ) );
        }

        $fingerprint = $this->get_client_fingerprint();
        if ( $this->check_rate_limit( 'review_check', $fingerprint, 20, self::RATE_LIMIT_WINDOW ) ) {
            wp_send_json_error( 'Too many requests. Please wait a moment and try again.' );
        }

        $post        = wp_unslash( $_POST );
        $tire_id     = sanitize_text_field( $post['tire_id'] ?? '' );
        $guest_email = sanitize_email( $post['guest_email'] ?? '' );

        if ( ! RTG_Database::validate_tire_id( $tire_id ) ) {
            wp_send_json_error( 'Invalid tire ID.' );
        }
        if ( empty( $guest_email ) || ! is_email( $guest_email ) ) {
            wp_send_json_error( 'A valid email address is required.' );
        }

        $summary = RTG_Database::get_guest_review_summary( $guest_email, $tire_id );
        if ( ! $summary ) {
            wp_send_json_success( array( 'exists' => false ) );
        }

        wp_send_json_success( array(
            'exists'  => true,
            'rating'  => $summary['rating'],
            'month'   => date_i18n( 'M Y', strtotime( $summary['created_at'] ) ),
            'pending' => 'approved' !== $summary['review_status'],
        ) );
    }

    /**
     * Delete the current user's own rating for a tire.
     * Logged-in users only, with nonce verification.
     */
    public function delete_tire_rating() {
        if ( ! check_ajax_referer( 'tire_rating_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( 'You must be logged in to delete ratings.' );
        }

        $user_id = get_current_user_id();
        $tire_id = sanitize_text_field( $_POST['tire_id'] ?? '' );

        if ( ! RTG_Database::validate_tire_id( $tire_id ) ) {
            wp_send_json_error( 'Invalid tire ID.' );
        }

        $result = RTG_Database::delete_user_rating( $tire_id, $user_id );

        if ( $result ) {
            $ratings     = RTG_Database::get_tire_ratings( array( $tire_id ) );
            $tire_rating = $ratings[ $tire_id ] ?? array( 'average' => 0, 'count' => 0, 'review_count' => 0 );

            wp_send_json_success( array(
                'average_rating' => $tire_rating['average'],
                'rating_count'   => $tire_rating['count'],
                'review_count'   => $tire_rating['review_count'],
            ) );
        } else {
            wp_send_json_error( 'No rating found to delete.' );
        }
    }

    /**
     * Atomically increment a rate-limit counter and report whether the caller
     * has exceeded $limit within $window seconds.
     *
     * When a persistent object cache is available (Redis, Memcached) we use
     * `wp_cache_add` + `wp_cache_incr` for a race-free increment. Otherwise
     * we fall back to the transient approach — best-effort, but still bounded
     * because even under pathological concurrency the counter only drifts by
     * the number of simultaneous writers, not unbounded.
     *
     * @param string $bucket      Logical bucket (e.g. "review", "read").
     * @param string $fingerprint Opaque per-client identifier.
     * @param int    $limit       Max requests allowed in the window.
     * @param int    $window      Window length in seconds.
     * @return bool True when the request should be blocked.
     */
    private function check_rate_limit( $bucket, $fingerprint, $limit, $window ) {
        return RTG_Rate_Limiter::hit( $bucket, $fingerprint, $limit, $window );
    }

    /**
     * Get reviews for a specific tire.
     * Available to both logged-in and logged-out users.
     * Nonce verified for logged-in users to prevent CSRF.
     */
    public function get_tire_reviews() {
        if ( is_user_logged_in() ) {
            if ( ! check_ajax_referer( 'tire_rating_nonce', 'nonce', false ) ) {
                wp_send_json_error( 'Security check failed.' );
            }
        }

        $tire_id = sanitize_text_field( $_POST['tire_id'] ?? '' );

        if ( ! RTG_Database::validate_tire_id( $tire_id ) ) {
            wp_send_json_error( 'Invalid tire ID.' );
        }

        $page     = max( 1, intval( $_POST['page'] ?? 1 ) );
        $per_page = 10;
        $offset   = ( $page - 1 ) * $per_page;

        // Sort and star filter: anything unexpected falls back to the default
        // list, and the response echoes what was actually applied.
        $args = RTG_Database::normalize_review_args( array(
            'orderby' => sanitize_key( $_POST['sort'] ?? '' ),
            'rating'  => intval( $_POST['rating'] ?? 0 ),
        ) );

        $reviews = RTG_Database::get_tire_reviews( $tire_id, $per_page, $offset, $args );
        $total   = RTG_Database::get_tire_review_count( $tire_id, $args['rating'] );

        wp_send_json_success( array(
            'reviews'     => $reviews,
            'total'       => $total,
            'page'        => $page,
            'total_pages' => ceil( $total / $per_page ),
            'sort'        => $args['orderby'],
            'rating'      => $args['rating'],
        ) );
    }

    /**
     * Get all approved reviews by a specific user.
     * Nonce verified for logged-in users to prevent CSRF.
     */
    public function get_user_reviews() {
        if ( is_user_logged_in() ) {
            if ( ! check_ajax_referer( 'tire_rating_nonce', 'nonce', false ) ) {
                wp_send_json_error( 'Security check failed.' );
            }
        }

        $user_id = absint( $_POST['user_id'] ?? 0 );

        if ( ! $user_id ) {
            wp_send_json_error( 'Invalid user ID.' );
        }

        $page     = max( 1, intval( $_POST['page'] ?? 1 ) );
        $per_page = 10;
        $offset   = ( $page - 1 ) * $per_page;

        $reviews = RTG_Database::get_user_reviews( $user_id, $per_page, $offset );
        $total   = RTG_Database::get_user_review_count( $user_id );

        $user = get_user_by( 'ID', $user_id );

        wp_send_json_success( array(
            'reviews'      => $reviews,
            'total'        => $total,
            'page'         => $page,
            'total_pages'  => ceil( $total / $per_page ),
            'display_name' => $user ? $user->display_name : 'Anonymous',
        ) );
    }

    /**
     * Save or unsave a tire for the signed-in member.
     *
     * POST tire_id, saved ("1" to save, "0" to remove; omitted = toggle).
     * Answers the state after the call and the member's count, so the
     * button and the "Saved" chip can repaint without a second request.
     */
    public function toggle_saved_tire() {
        if ( ! check_ajax_referer( 'tire_rating_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }
        if ( ! is_user_logged_in() ) {
            wp_send_json_error( array( 'code' => 'login_required', 'message' => 'Sign in to save tires.' ) );
        }

        $user_id = get_current_user_id();
        $tire_id = sanitize_text_field( wp_unslash( $_POST['tire_id'] ?? '' ) );
        if ( ! RTG_Database::validate_tire_id( $tire_id ) ) {
            wp_send_json_error( 'Invalid tire ID.' );
        }

        $want = isset( $_POST['saved'] )
            ? ( '1' === (string) $_POST['saved'] )
            : ! RTG_Database::is_tire_saved( $user_id, $tire_id );

        if ( $want ) {
            if ( ! RTG_Database::save_tire( $user_id, $tire_id ) ) {
                wp_send_json_error( 'Tire not found.' );
            }
        } else {
            RTG_Database::unsave_tire( $user_id, $tire_id );
        }

        wp_send_json_success( array(
            'tire_id' => $tire_id,
            'saved'   => $want,
            'count'   => RTG_Database::get_saved_count( $user_id ),
        ) );
    }

    /**
     * The signed-in member's saved tires, shaped for the saved page.
     */
    public function get_saved_tires() {
        if ( ! check_ajax_referer( 'tire_rating_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }
        if ( ! is_user_logged_in() ) {
            wp_send_json_error( array( 'code' => 'login_required', 'message' => 'Sign in to see your saved tires.' ) );
        }

        $user_id = get_current_user_id();
        $now     = time();
        $tires   = array();
        foreach ( RTG_Database::get_saved_tires( $user_id ) as $row ) {
            $stock = RTG_Stock_Sync::note( $row, $now );
            $tires[] = array(
                'tire_id'           => (string) $row['tire_id'],
                'slug'              => (string) ( $row['slug'] ?? '' ),
                'brand'             => (string) $row['brand'],
                'model'             => (string) $row['model'],
                'size'              => (string) $row['size'],
                'category'          => (string) ( $row['category'] ?? '' ),
                'image'             => (string) ( $row['image'] ?? '' ),
                'price'             => (float) ( $row['price'] ?? 0 ),
                'price_at_save'     => (float) ( $row['price_at_save'] ?? 0 ),
                'saved_at'          => (string) $row['saved_at'],
                'link'              => (string) ( $row['link'] ?? '' ),
                'retailer'          => RTG_Retailer::label( $row ),
                'three_pms'         => 'yes' === strtolower( (string) ( $row['three_pms'] ?? '' ) ),
                'roamer_efficiency' => (float) ( $row['roamer_efficiency'] ?? 0 ),
                'load_index'        => (string) ( $row['load_index'] ?? '' ),
                'rating_average'    => (float) $row['rating_average'],
                'rating_count'      => (int) $row['rating_count'],
                'review_count'      => (int) $row['review_count'],
                'stock'             => array(
                    'show'         => (bool) $stock['show'],
                    'label'        => (string) $stock['label'],
                    'title'        => (string) $stock['title'],
                    'alt_retailer' => (string) $stock['alt_retailer'],
                    'alt_link'     => (string) $stock['alt_link'],
                ),
            );
        }

        wp_send_json_success( array(
            'tires' => $tires,
            'total' => count( $tires ),
        ) );
    }

    /**
     * Server-side filtered + paginated tire listing.
     * Used when the 'server_side_pagination' setting is enabled.
     */
    public function get_tires() {
        check_ajax_referer( 'rtg_tire_nonce', 'nonce' );

        // Soft rate limit to blunt scrapers that harvest the nonce from the page.
        if ( $this->check_rate_limit( 'read', $this->get_client_fingerprint(), self::PUBLIC_READ_LIMIT, self::PUBLIC_READ_WINDOW ) ) {
            wp_send_json_error( 'Too many requests. Please slow down.', 429 );
        }

        $settings = get_option( 'rtg_settings', array() );
        // Guard against a stored 0/negative value: it would LIMIT 0 below and
        // divide by zero in total_pages.
        $per_page = max( 1, intval( $settings['rows_per_page'] ?? 12 ) );

        $filters = array(
            'tire_id'      => sanitize_text_field( $_POST['tire_id'] ?? '' ),
            'search'       => sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) ),
            'vehicle'      => sanitize_text_field( $_POST['vehicle'] ?? '' ),
            'size'         => sanitize_text_field( $_POST['size'] ?? '' ),
            'brand'        => sanitize_text_field( $_POST['brand'] ?? '' ),
            'category'     => sanitize_text_field( $_POST['category'] ?? '' ),
            'three_pms'    => ! empty( $_POST['three_pms'] ),
            'oem'          => ! empty( $_POST['oem'] ),
            'discontinued' => ! empty( $_POST['discontinued'] ),
        );

        // No price parameter means no price constraint — the old default of
        // 600 quietly capped every request that omitted it.
        if ( isset( $_POST['price_max'] ) ) {
            $price_max = floatval( $_POST['price_max'] );
            if ( $price_max > 0 && $price_max <= 5000 ) {
                $filters['price_max'] = $price_max;
            }
        }

        $warranty_min = isset( $_POST['warranty_min'] ) ? intval( $_POST['warranty_min'] ) : 0;
        if ( $warranty_min >= 0 && $warranty_min <= 100000 ) {
            $filters['warranty_min'] = $warranty_min;
        }

        $sort = sanitize_text_field( $_POST['sort'] ?? 'roamer-efficiency' );
        if ( ! in_array( $sort, self::ALLOWED_SORTS, true ) ) {
            $sort = 'roamer-efficiency';
        }

        $page = max( 1, intval( $_POST['page'] ?? 1 ) );

        $result = RTG_Database::get_filtered_tires( $filters, $sort, $page, $per_page );

        wp_send_json_success( array(
            'rows'       => $result['rows'],
            'total'      => $result['total'],
            'page'       => $page,
            'per_page'   => $per_page,
            'total_pages' => ceil( $result['total'] / $per_page ),
        ) );
    }

    /**
     * Return distinct filter dropdown values (sizes, brands, categories).
     * Lightweight endpoint used only in server-side pagination mode.
     */
    public function get_filter_options() {
        check_ajax_referer( 'rtg_tire_nonce', 'nonce' );

        if ( $this->check_rate_limit( 'read', $this->get_client_fingerprint(), self::PUBLIC_READ_LIMIT, self::PUBLIC_READ_WINDOW ) ) {
            wp_send_json_error( 'Too many requests. Please slow down.', 429 );
        }

        global $wpdb;
        $table = RTG_Database::tires_table_public();

        $db_sizes   = $wpdb->get_col( "SELECT DISTINCT size FROM {$table} WHERE size != '' ORDER BY size ASC" );
        $brands     = $wpdb->get_col( "SELECT DISTINCT brand FROM {$table} WHERE brand != '' ORDER BY brand ASC" );
        $categories = $wpdb->get_col( "SELECT DISTINCT category FROM {$table} WHERE category != '' ORDER BY category ASC" );

        // Merge admin-managed sizes with sizes found in the database.
        $admin_sizes = RTG_Admin::get_dropdown_options( 'sizes' );
        $merged_sizes = array_unique( array_merge( $admin_sizes, $db_sizes ) );
        sort( $merged_sizes );

        wp_send_json_success( array(
            'sizes'          => array_map( 'sanitize_text_field', array_values( $merged_sizes ) ),
            'brands'         => array_map( 'sanitize_text_field', $brands ),
            'categories'     => array_map( 'sanitize_text_field', $categories ),
            'vehicleSizeMap' => RTG_Database::get_vehicle_size_map(),
            'thirdPartySizes' => RTG_Database::get_third_party_size_map(),
            'maxPrice'       => (float) $wpdb->get_var( "SELECT MAX(price) FROM {$table}" ),
        ) );
    }

    /**
     * Admin AJAX: Update tire links from the affiliate links dashboard.
     * Requires manage_options capability.
     */
    public function update_tire_links() {
        if ( ! check_ajax_referer( 'rtg_affiliate_links_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $post = wp_unslash( $_POST );

        $tire_id     = sanitize_text_field( $post['tire_id'] ?? '' );
        $link        = esc_url_raw( $post['link'] ?? '' );
        $bundle_link = esc_url_raw( $post['bundle_link'] ?? '' );
        $review_link = esc_url_raw( $post['review_link'] ?? '' );

        if ( ! RTG_Database::validate_tire_id( $tire_id ) ) {
            wp_send_json_error( 'Invalid tire ID.' );
        }

        // Verify the tire exists.
        $tire = RTG_Database::get_tire( $tire_id );
        if ( ! $tire ) {
            wp_send_json_error( 'Tire not found.' );
        }

        $result = RTG_Database::update_tire_links( $tire_id, $link, $bundle_link, $review_link );

        if ( false !== $result ) {
            wp_send_json_success( array(
                'tire_id'     => $tire_id,
                'link'        => $link,
                'bundle_link' => $bundle_link,
                'review_link' => $review_link,
            ) );
        } else {
            wp_send_json_error( 'Failed to update links.' );
        }
    }

    // --- Analytics Tracking ---

    /**
     * Track an affiliate link click.
     * Available to both logged-in and logged-out users.
     */
    public function track_click() {
        if ( ! check_ajax_referer( 'rtg_analytics_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        // Drop (not error) when throttled — analytics is best-effort.
        if ( $this->check_rate_limit( 'track', $this->get_client_fingerprint(), self::PUBLIC_TRACK_LIMIT, self::PUBLIC_TRACK_WINDOW ) ) {
            wp_send_json_success();
        }

        $tire_id   = sanitize_text_field( $_POST['tire_id'] ?? '' );
        $link_type = sanitize_text_field( $_POST['link_type'] ?? 'purchase' );

        if ( ! RTG_Database::validate_tire_id( $tire_id ) ) {
            wp_send_json_error( 'Invalid tire ID.' );
        }

        $allowed_types = array( 'purchase', 'review' );
        if ( ! in_array( $link_type, $allowed_types, true ) ) {
            $link_type = 'purchase';
        }

        RTG_Database::insert_click_event( $tire_id, $link_type );

        wp_send_json_success();
    }

    /**
     * Track a search/filter event.
     * Available to both logged-in and logged-out users.
     */
    public function track_search() {
        if ( ! check_ajax_referer( 'rtg_analytics_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        // Drop (not error) when throttled — analytics is best-effort.
        if ( $this->check_rate_limit( 'track', $this->get_client_fingerprint(), self::PUBLIC_TRACK_LIMIT, self::PUBLIC_TRACK_WINDOW ) ) {
            wp_send_json_success();
        }

        $search_query = sanitize_text_field( wp_unslash( $_POST['search_query'] ?? '' ) );
        $filters_json = sanitize_text_field( wp_unslash( $_POST['filters_json'] ?? '{}' ) );
        $sort_by      = sanitize_text_field( wp_unslash( $_POST['sort_by'] ?? '' ) );
        $result_count = intval( $_POST['result_count'] ?? 0 );
        $search_type  = sanitize_text_field( $_POST['search_type'] ?? 'search' );

        // Only allow known search types. 'ai' is the advisor's.
        if ( ! in_array( $search_type, array( 'search', 'ai' ), true ) ) {
            $search_type = 'search';
        }

        // Validate filters JSON.
        if ( strlen( $filters_json ) > 1000 ) {
            $filters_json = '{}';
        }
        json_decode( $filters_json );
        if ( json_last_error() !== JSON_ERROR_NONE ) {
            $filters_json = '{}';
        }

        RTG_Database::insert_search_event( $search_query, $filters_json, $sort_by, $result_count, $search_type );

        wp_send_json_success();
    }

    /**
     * Run the affiliate link health check on demand.
     * Requires manage_options capability.
     */
    public function check_links() {
        if ( ! check_ajax_referer( 'rtg_affiliate_links_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        // Each link uses a hard 15s timeout. 50 links × 15s = 12.5 min worst case,
        // but typically finishes in under a minute. Bump PHP's limit only when allowed.
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( RTG_Link_Checker::BATCH_SIZE * ( RTG_Link_Checker::REQUEST_TIMEOUT + 2 ) );
        }

        $results = RTG_Link_Checker::run();

        wp_send_json_success( $results );
    }

    /**
     * Start a batched link check — returns the list of tires to check.
     */
    public function check_links_start() {
        if ( ! check_ajax_referer( 'rtg_affiliate_links_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $tires = RTG_Link_Checker::get_linkable_tires();

        wp_send_json_success( array(
            'tires'      => $tires,
            'total'      => count( $tires ),
            'batch_size' => RTG_Link_Checker::PROGRESS_BATCH_SIZE,
        ) );
    }

    /**
     * Check a single batch of links by tire IDs.
     */
    public function check_links_batch() {
        if ( ! check_ajax_referer( 'rtg_affiliate_links_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $tires = isset( $_POST['tires'] ) ? $_POST['tires'] : array();
        if ( ! is_array( $tires ) || empty( $tires ) ) {
            wp_send_json_error( 'No tires provided.' );
        }

        // Sanitize the batch.
        $batch = array();
        foreach ( $tires as $tire ) {
            $batch[] = array(
                'tire_id' => sanitize_text_field( $tire['tire_id'] ?? '' ),
                'brand'   => sanitize_text_field( $tire['brand'] ?? '' ),
                'model'   => sanitize_text_field( $tire['model'] ?? '' ),
                'link'    => esc_url_raw( $tire['link'] ?? '' ),
            );
        }

        // PROGRESS_BATCH_SIZE × per-link timeout gives a safe upper bound per batch.
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( RTG_Link_Checker::PROGRESS_BATCH_SIZE * ( RTG_Link_Checker::REQUEST_TIMEOUT + 2 ) );
        }

        $result = RTG_Link_Checker::check_batch( $batch );

        wp_send_json_success( $result );
    }

    /**
     * Finalize a batched link check — save results and send notification.
     */
    public function check_links_finish() {
        if ( ! check_ajax_referer( 'rtg_affiliate_links_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $total  = isset( $_POST['total'] ) ? absint( $_POST['total'] ) : 0;
        $broken = isset( $_POST['broken'] ) ? $_POST['broken'] : array();

        // Sanitize broken entries.
        $clean_broken = array();
        if ( is_array( $broken ) ) {
            foreach ( $broken as $entry ) {
                $clean_broken[] = array(
                    'tire_id' => sanitize_text_field( $entry['tire_id'] ?? '' ),
                    'brand'   => sanitize_text_field( $entry['brand'] ?? '' ),
                    'model'   => sanitize_text_field( $entry['model'] ?? '' ),
                    'url'     => esc_url_raw( $entry['url'] ?? '' ),
                    'status'  => sanitize_text_field( $entry['status'] ?? '' ),
                    'reason'  => sanitize_text_field( $entry['reason'] ?? '' ),
                    'http'    => absint( $entry['http'] ?? 0 ),
                );
            }
        }

        $results = RTG_Link_Checker::save_results( $total, $clean_broken );

        wp_send_json_success( $results );
    }

    /**
     * Get analytics data for the admin dashboard.
     * Requires manage_options capability.
     */
    public function get_analytics() {
        if ( ! check_ajax_referer( 'rtg_analytics_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Security check failed.' );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $period = intval( $_POST['period'] ?? 30 );
        $data   = RTG_Database::get_analytics_data( $period );

        wp_send_json_success( $data );
    }

    /**
     * Trigger a Roamer sync immediately.
     */
    public function roamer_sync_now() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $result = RTG_Roamer_Sync::run();
        wp_send_json_success( $result );
    }

    /**
     * Trigger a catalog discovery sync immediately.
     *
     * A run fetches over the network for as long as its budget allows, which
     * is longer than PHP's default execution limit. The link checker beside
     * this already raised the limit for the same reason; discovery did not,
     * and once a lookup started reading a thousand records a run outlived the
     * request and surfaced as a bare "network error" with nothing recorded.
     * The allowance is the run's own budget plus room for the final request
     * and the writes that follow it.
     */
    public function catalog_sync_now() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( RTG_Catalog_Sync::INTERACTIVE_BUDGET + RTG_Catalog_Source_CJ::REQUEST_TIMEOUT + 60 );
        }

        // Capped below the ~100 seconds a fronting proxy waits for the origin
        // (Cloudflare answers 524 past it) — a browser-started run that can't
        // finish inside that window can only ever end as a timeout the admin
        // gets to misread. The nightly cron run keeps the full budget.
        $result = RTG_Catalog_Sync::run( RTG_Catalog_Sync::INTERACTIVE_BUDGET );
        wp_send_json_success( $result );
    }

    /**
     * Download the catalog's product image for the tire on the edit form.
     *
     * The button-driven counterpart to the automatic import that runs when a
     * tire is first added from discovery — this one works on any tire, any
     * time, from the form's current field values (no save needed first).
     * On failure the response IS the reason, because "nothing happened" was
     * exactly the bug this replaces.
     */
    public function fetch_tire_image() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        // Each attempt can cost up to eight outbound requests at fifteen
        // seconds apiece. An admin session is trusted, but a runaway script
        // or a stuck retry loop shouldn't be able to turn the site into a
        // fetch proxy: ten attempts a minute is more than a person makes.
        if ( RTG_Rate_Limiter::hit( 'image_fetch', RTG_Rate_Limiter::fingerprint(), 10, MINUTE_IN_SECONDS ) ) {
            wp_send_json_error( 'Too many image fetches in the last minute. Wait a moment and try again.' );
        }

        $tire = array(
            'brand'         => sanitize_text_field( wp_unslash( $_POST['brand'] ?? '' ) ),
            'model'         => sanitize_text_field( wp_unslash( $_POST['model'] ?? '' ) ),
            'size'          => sanitize_text_field( wp_unslash( $_POST['size'] ?? '' ) ),
            'model_aliases' => implode( "\n", array_filter( array_map(
                'sanitize_text_field',
                preg_split( '/[\r\n]+/', (string) wp_unslash( $_POST['model_aliases'] ?? '' ) )
            ) ) ),
        );

        // Every image the catalog knows for this tire, not just the freshest:
        // one retailer refusing to serve its picture is not the same as there
        // being no picture, and the guide already matches a tire across
        // retailers.
        $urls = RTG_Tire_Images::catalog_images_for( $tire );
        if ( empty( $urls ) ) {
            wp_send_json_error( 'The catalog has no image for this brand, model and size — it only holds what a sweep has seen.' );
        }

        $filename = RTG_Tire_Images::import_first_working( $urls, $tire['brand'], $tire['model'] );
        if ( '' === $filename ) {
            wp_send_json_error( RTG_Tire_Images::get_last_error() );
        }

        wp_send_json_success( array(
            'filename' => $filename,
            'url'      => RTG_Tire_Images::URL_PREFIX . $filename,
        ) );
    }

    /**
     * Save an image picked on the tire edit form into the images folder.
     */
    public function upload_tire_image() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        if ( empty( $_FILES['image_file'] ) ) {
            wp_send_json_error( 'No file was sent.' );
        }

        $filename = RTG_Tire_Images::save_upload(
            $_FILES['image_file'], // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated by save_upload().
            sanitize_text_field( wp_unslash( $_POST['brand'] ?? '' ) ),
            sanitize_text_field( wp_unslash( $_POST['model'] ?? '' ) )
        );

        if ( '' === $filename ) {
            wp_send_json_error( RTG_Tire_Images::get_last_error() );
        }

        wp_send_json_success( array(
            'filename' => $filename,
            'url'      => RTG_Tire_Images::URL_PREFIX . $filename,
        ) );
    }

    /**
     * Probe the CJ Product Search API and report what came back.
     *
     * CJ's schema reference is behind a JavaScript-rendered portal, so the
     * shipped query document is a best effort. This returns CJ's own error
     * text — which names the offending field — and, on an empty-but-successful
     * response, the raw body, so the query can be corrected from the settings
     * form in one round trip instead of by guesswork.
     */
    public function cj_test_connection() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        // An arbitrary keyword may be probed, so "what does CJ do with a
        // tire's full name?" is answerable from the settings screen rather
        // than inferred from a sync's aggregate counts.
        $keyword = sanitize_text_field( wp_unslash( $_POST['keyword'] ?? '' ) );

        // An offset, so the same keyword can be read at two depths and the
        // pages compared. Whether paging advances at all is not otherwise
        // observable: a sweep that re-reads page one looks identical to one
        // that reads the whole match set.
        $offset = max( 0, intval( $_POST['offset'] ?? 0 ) );

        $source = new RTG_Catalog_Source_CJ();
        $result = $source->test_connection( $keyword, $offset );

        // The token is never part of the diagnostics: only CJ's response is
        // recorded, and the request body is not echoed back.
        wp_send_json_success( $result );
    }

    /**
     * Apply one decision to every tire the current filter matches.
     *
     * The confirmation of scope happens client-side; the server enforces the
     * real limits — bulk writes only dismissed or new, over queue or
     * dismissed rows, so a mistaken click is recoverable by the same route.
     */
    public function candidate_bulk() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $to = sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) );

        $changed = RTG_Candidates::bulk_set_status(
            array(
                'status'  => sanitize_text_field( wp_unslash( $_POST['status'] ?? '' ) ),
                'brand'   => sanitize_text_field( wp_unslash( $_POST['brand'] ?? '' ) ),
                'size'    => sanitize_text_field( wp_unslash( $_POST['size'] ?? '' ) ),
                'vehicle' => sanitize_text_field( wp_unslash( $_POST['vehicle'] ?? '' ) ),
            ),
            $to
        );

        wp_send_json_success( array(
            'changed' => $changed,
            'message' => sprintf(
                '%s %s %s.',
                number_format( $changed ),
                1 === $changed ? 'tire' : 'tires',
                RTG_Candidates::STATUS_DISMISSED === $to ? 'dismissed' : 'restored to the queue'
            ),
        ) );
    }

    /**
     * Adopt a retailer's spelling of a model as an alias on a guide tire.
     *
     * The coverage report shows what the retailer calls a tire it likely
     * carries under another name; this makes accepting that spelling one
     * click instead of a copy-paste trip through the edit form. Appended,
     * never replacing — existing aliases keep working.
     */
    public function adopt_model_alias() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $tire_id = sanitize_text_field( wp_unslash( $_POST['tire_id'] ?? '' ) );
        $alias   = sanitize_text_field( wp_unslash( $_POST['alias'] ?? '' ) );

        if ( '' === $tire_id || '' === $alias ) {
            wp_send_json_error( 'Missing tire or alias.' );
        }

        $tire = RTG_Database::get_tire( $tire_id );
        if ( ! $tire ) {
            wp_send_json_error( 'Unknown tire.' );
        }

        $aliases = array_filter( array_map( 'trim', preg_split(
            '/[\r\n]+/',
            (string) ( $tire['model_aliases'] ?? '' )
        ) ) );

        // Compared squashed, the same way the matcher will read them, so
        // "M/S 2" and "M/S2" don't accumulate as two aliases that are one.
        foreach ( $aliases as $existing ) {
            if ( RTG_Tire_Qualifier::normalize_brand( $existing ) === RTG_Tire_Qualifier::normalize_brand( $alias ) ) {
                wp_send_json_success( array( 'message' => 'Already an alias.' ) );
            }
        }

        $aliases[] = $alias;

        RTG_Database::update_tire( $tire_id, array(
            'model_aliases' => implode( "\n", $aliases ),
        ) );

        wp_send_json_success( array(
            'message' => sprintf( '"%s" will now match this tire on the next run.', $alias ),
        ) );
    }

    /**
     * Clear a tire from "Prices to check": save a new price, or confirm the
     * current one. Either way a person looked, so the tire leaves the list.
     */
    public function price_check() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $tire_id = sanitize_text_field( wp_unslash( $_POST['tire_id'] ?? '' ) );
        $mode    = sanitize_key( wp_unslash( $_POST['mode'] ?? '' ) );

        $tire = '' === $tire_id ? null : RTG_Database::get_tire( $tire_id );
        if ( ! $tire ) {
            wp_send_json_error( 'Unknown tire.' );
        }

        if ( 'save' === $mode ) {
            $price = round( floatval( wp_unslash( $_POST['price'] ?? 0 ) ), 2 );
            if ( $price <= 0 || $price > 10000 ) {
                wp_send_json_error( 'Enter a price between $0.01 and $10,000.' );
            }

            if ( (int) round( $price * 100 ) !== (int) round( floatval( $tire['price'] ) * 100 ) ) {
                RTG_Database::update_tire( $tire_id, array( 'price' => $price ) );
                wp_send_json_success( array( 'message' => 'Price saved.' ) );
            }
            // The same price typed back in is a confirmation, not an edit.
        } elseif ( 'unchanged' !== $mode ) {
            wp_send_json_error( 'Unknown action.' );
        }

        RTG_Database::mark_price_checked( $tire_id );
        wp_send_json_success( array( 'message' => 'Marked as checked.' ) );
    }

    /**
     * Record a decision on a discovered tire candidate.
     *
     * Only the two decisions a human makes from the queue are accepted here:
     * dismissing a candidate, and restoring one that was dismissed by mistake.
     * Importing is not one of them — that happens by actually saving the tire,
     * so the queue can never claim a tire was added when it wasn't.
     */
    public function candidate_set_status() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $id     = intval( $_POST['candidate_id'] ?? 0 );
        $status = sanitize_text_field( wp_unslash( $_POST['status'] ?? '' ) );

        if ( $id < 1 ) {
            wp_send_json_error( 'Missing candidate ID.' );
        }

        $allowed = array( RTG_Candidates::STATUS_DISMISSED, RTG_Candidates::STATUS_NEW );
        if ( ! in_array( $status, $allowed, true ) ) {
            wp_send_json_error( 'Unsupported status.' );
        }

        $candidate = RTG_Candidates::get( $id );
        if ( ! $candidate ) {
            wp_send_json_error( 'Candidate not found.' );
        }

        // The row is a tire, so the decision covers every retailer's listing
        // of it. Restoring puts a listing back only if it would still qualify
        // today; otherwise it belongs in the rejected view, not the review
        // queue, and one out of stock belongs in the sold-out tab.
        $applied = $status;
        foreach ( RTG_Candidates::get_listing_ids( $id ) as $listing_id ) {
            $listing = RTG_Candidates::get( $listing_id );
            if ( ! $listing ) {
                continue;
            }

            $listing_status = RTG_Candidates::STATUS_NEW === $status
                ? RTG_Candidates::compute_status( '', ! empty( $listing['qualifies'] ), (string) ( $listing['availability'] ?? '' ) )
                : $status;

            if ( ! RTG_Candidates::set_status( $listing_id, $listing_status ) ) {
                wp_send_json_error( 'Could not update the tire.' );
            }
            if ( $listing_id === $id ) {
                $applied = $listing_status;
            }
        }

        wp_send_json_success( array(
            'id'     => $id,
            'status' => $applied,
            'counts' => RTG_Candidates::get_counts(),
        ) );
    }

    /**
     * Manually assign one or more Roamer tire IDs to a local tire.
     *
     * Accepts a single roamer_tire_id or a JSON array of roamer_tire_ids.
     * Assigning to a tire that is already linked merges the new IDs into its
     * existing ones — Roamer sometimes publishes the same physical tire under
     * several IDs. Efficiency across the set is averaged weighted by total
     * distance and counts are summed; an ID held by a different guide tire is
     * rejected.
     */
    public function roamer_assign() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $tire_id = sanitize_text_field( $_POST['tire_id'] ?? '' );

        if ( ! RTG_Database::validate_tire_id( $tire_id ) ) {
            wp_send_json_error( 'Invalid or missing tire_id.' );
        }

        // Support single or multiple roamer IDs. Every ID must pass the same
        // validation as a local tire_id to protect against a malformed JSON
        // payload slipping through to RTG_Database::update_tire().
        $roamer_ids = array();
        if ( ! empty( $_POST['roamer_tire_ids'] ) ) {
            $raw = json_decode( stripslashes( $_POST['roamer_tire_ids'] ), true );
            if ( is_array( $raw ) ) {
                // Cap the batch size so a giant array can't stall the request.
                $raw = array_slice( $raw, 0, 50 );
                foreach ( $raw as $rid ) {
                    $clean = sanitize_text_field( $rid );
                    if ( '' !== $clean && RTG_Database::validate_tire_id( $clean ) ) {
                        $roamer_ids[] = $clean;
                    }
                }
            }
        } elseif ( ! empty( $_POST['roamer_tire_id'] ) ) {
            $clean = sanitize_text_field( $_POST['roamer_tire_id'] );
            if ( RTG_Database::validate_tire_id( $clean ) ) {
                $roamer_ids[] = $clean;
            }
        }

        if ( empty( $roamer_ids ) ) {
            wp_send_json_error( 'Missing or invalid roamer_tire_id(s).' );
        }

        $target = RTG_Database::get_tire( $tire_id );
        if ( ! $target ) {
            wp_send_json_error( 'Guide tire not found.' );
        }

        // A Roamer ID belongs to exactly one guide tire, but a guide tire may
        // carry several — Roamer sometimes publishes the same physical tire
        // under more than one ID. Assigning to an already-linked tire merges
        // the new IDs in; only an ID held by a *different* tire is rejected.
        foreach ( RTG_Database::get_all_tires() as $other ) {
            if ( $other['tire_id'] === $tire_id || empty( $other['roamer_tire_id'] ) ) {
                continue;
            }
            $other_ids = array_map( 'trim', explode( ',', $other['roamer_tire_id'] ) );
            $clash     = array_intersect( $roamer_ids, $other_ids );
            if ( ! empty( $clash ) ) {
                wp_send_json_error( sprintf(
                    'Roamer ID "%s" is already linked to %s %s. Unlink it there first.',
                    reset( $clash ),
                    $other['brand'],
                    $other['model']
                ) );
            }
        }

        // IDs the target already carries, so a re-assign is idempotent and a
        // merge appends rather than replaces.
        $existing_ids = array();
        if ( ! empty( $target['roamer_tire_id'] ) ) {
            $existing_ids = array_values( array_filter( array_map( 'trim', explode( ',', $target['roamer_tire_id'] ) ) ) );
        }

        // Look up Roamer data from stored sync stats.
        $stats      = get_option( RTG_Roamer_Sync::STATS_OPTION, array() );
        $all_roamer = array_merge(
            $stats['ambiguous_list'] ?? array(),
            $stats['unmatched_list'] ?? array()
        );

        // Build map of roamer_tire_id => data.
        $roamer_map = array();
        foreach ( $all_roamer as $entry ) {
            $roamer_map[ $entry['roamer_tire_id'] ] = $entry;
        }

        // Build the entry list to merge: the tire's current aggregate stands in
        // for the IDs it already carries (those are linked, so they aren't in
        // the stats lists), plus one entry per newly assigned ID.
        $entries = array();

        if ( ! empty( $existing_ids ) ) {
            $entries[] = array(
                'efficiency'        => floatval( $target['roamer_efficiency'] ?? 0 ),
                'total_km'          => floatval( $target['roamer_total_km'] ?? 0 ),
                'vehicle_count'     => intval( $target['roamer_vehicle_count'] ?? 0 ),
                'vehicle_breakdown' => $target['roamer_vehicle_breakdown'] ?? '',
            );
        }

        foreach ( $roamer_ids as $rid ) {
            // Skip IDs already folded into the aggregate above.
            if ( in_array( $rid, $existing_ids, true ) ) {
                continue;
            }
            if ( isset( $roamer_map[ $rid ] ) ) {
                $entries[] = array(
                    'efficiency'        => floatval( $roamer_map[ $rid ]['efficiency'] ?? 0 ),
                    'total_km'          => floatval( $roamer_map[ $rid ]['total_km'] ?? 0 ),
                    'vehicle_count'     => intval( $roamer_map[ $rid ]['vehicle_count'] ?? 0 ),
                    'vehicle_breakdown' => $roamer_map[ $rid ]['vehicle_breakdown'] ?? '',
                );
            }
        }

        $all_ids = array_values( array_unique( array_merge( $existing_ids, $roamer_ids ) ) );

        $update = RTG_Roamer_Sync::merge_entries( $entries );
        $update['roamer_tire_id']   = implode( ',', $all_ids );
        $update['roamer_synced_at'] = current_time( 'mysql' );

        // Roamer columns only — must not bump updated_at (that column tracks
        // human edits, and the stale-price report reads it).
        RTG_Page_Cache::tire( $tire_id );
        $result = RTG_Database::update_roamer_data( $tire_id, $update );
        RTG_Database::flush_cache();

        if ( false === $result ) {
            wp_send_json_error( 'Failed to update tire.' );
        }

        // Remove assigned IDs from stored sync stats so they don't persist.
        if ( ! empty( $stats ) ) {
            $assigned_set = array_flip( $roamer_ids );

            if ( ! empty( $stats['ambiguous_list'] ) ) {
                $stats['ambiguous_list'] = array_values( array_filter(
                    $stats['ambiguous_list'],
                    function ( $item ) use ( $assigned_set ) {
                        return ! isset( $assigned_set[ $item['roamer_tire_id'] ] );
                    }
                ) );
            }

            if ( ! empty( $stats['unmatched_list'] ) ) {
                $stats['unmatched_list'] = array_values( array_filter(
                    $stats['unmatched_list'],
                    function ( $item ) use ( $assigned_set ) {
                        return ! isset( $assigned_set[ $item['roamer_tire_id'] ] );
                    }
                ) );
            }

            update_option( RTG_Roamer_Sync::STATS_OPTION, $stats, false );
        }

        wp_send_json_success( array( 'updated' => $result ) );
    }

    /**
     * Unlink a Roamer tire ID from a local tire.
     */
    public function roamer_unlink() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $tire_id = sanitize_text_field( $_POST['tire_id'] ?? '' );

        if ( empty( $tire_id ) ) {
            wp_send_json_error( 'Missing tire_id.' );
        }

        RTG_Page_Cache::tire( $tire_id );
        $result = RTG_Database::update_roamer_data( $tire_id, array(
            'roamer_tire_id'            => '',
            'roamer_efficiency'         => 0,
            'roamer_total_km'           => 0,
            'roamer_vehicle_count'      => 0,
            'roamer_vehicle_breakdown'  => '',
            'roamer_synced_at'          => null,
        ) );
        RTG_Database::flush_cache();

        if ( false === $result ) {
            wp_send_json_error( 'Failed to unlink tire.' );
        }

        wp_send_json_success( array( 'unlinked' => $tire_id ) );
    }

    /**
     * Permanently hide one or more unmatched Roamer tires.
     *
     * Hidden IDs are stored in a dedicated option and excluded from
     * future syncs and the admin unmatched list.
     */
    public function roamer_hide() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $roamer_ids = array();
        if ( ! empty( $_POST['roamer_tire_ids'] ) ) {
            $raw = json_decode( stripslashes( $_POST['roamer_tire_ids'] ), true );
            if ( is_array( $raw ) ) {
                $raw = array_slice( $raw, 0, 50 );
                foreach ( $raw as $rid ) {
                    $clean = sanitize_text_field( $rid );
                    if ( '' !== $clean && RTG_Database::validate_tire_id( $clean ) ) {
                        $roamer_ids[] = $clean;
                    }
                }
            }
        }

        if ( empty( $roamer_ids ) ) {
            wp_send_json_error( 'Missing or invalid roamer_tire_ids.' );
        }

        // Append to the persistent hidden list.
        $hidden = get_option( RTG_Roamer_Sync::HIDDEN_OPTION, array() );
        if ( ! is_array( $hidden ) ) {
            $hidden = array();
        }
        $hidden = array_unique( array_merge( $hidden, $roamer_ids ) );
        update_option( RTG_Roamer_Sync::HIDDEN_OPTION, $hidden, false );

        // Remove hidden IDs from stored sync stats so they disappear immediately.
        $stats = get_option( RTG_Roamer_Sync::STATS_OPTION, array() );
        if ( ! empty( $stats ) ) {
            $hidden_set = array_flip( $roamer_ids );

            if ( ! empty( $stats['unmatched_list'] ) ) {
                $stats['unmatched_list'] = array_values( array_filter(
                    $stats['unmatched_list'],
                    function ( $item ) use ( $hidden_set ) {
                        return ! isset( $hidden_set[ $item['roamer_tire_id'] ] );
                    }
                ) );
            }

            if ( ! empty( $stats['ambiguous_list'] ) ) {
                $stats['ambiguous_list'] = array_values( array_filter(
                    $stats['ambiguous_list'],
                    function ( $item ) use ( $hidden_set ) {
                        return ! isset( $hidden_set[ $item['roamer_tire_id'] ] );
                    }
                ) );
            }

            update_option( RTG_Roamer_Sync::STATS_OPTION, $stats, false );
        }

        wp_send_json_success( array( 'hidden' => $roamer_ids ) );
    }

    /**
     * Restore previously hidden Roamer tire IDs.
     *
     * Removes IDs from the hidden list so they reappear on the next sync.
     */
    public function roamer_restore() {
        check_ajax_referer( 'rtg_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized.' );
        }

        $roamer_ids = array();
        if ( ! empty( $_POST['roamer_tire_ids'] ) ) {
            $raw = json_decode( stripslashes( $_POST['roamer_tire_ids'] ), true );
            if ( is_array( $raw ) ) {
                $raw = array_slice( $raw, 0, 50 );
                foreach ( $raw as $rid ) {
                    $clean = sanitize_text_field( $rid );
                    if ( '' !== $clean && RTG_Database::validate_tire_id( $clean ) ) {
                        $roamer_ids[] = $clean;
                    }
                }
            }
        }

        if ( empty( $roamer_ids ) ) {
            wp_send_json_error( 'Missing or invalid roamer_tire_ids.' );
        }

        $hidden = get_option( RTG_Roamer_Sync::HIDDEN_OPTION, array() );
        if ( ! is_array( $hidden ) ) {
            $hidden = array();
        }

        $restore_set = array_flip( $roamer_ids );
        $hidden = array_values( array_filter( $hidden, function ( $id ) use ( $restore_set ) {
            return ! isset( $restore_set[ $id ] );
        } ) );

        update_option( RTG_Roamer_Sync::HIDDEN_OPTION, $hidden, false );

        wp_send_json_success( array( 'restored' => $roamer_ids ) );
    }
}
