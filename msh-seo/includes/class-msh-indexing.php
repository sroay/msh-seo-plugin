<?php
/**
 * MSH Instant Indexing (IndexNow)
 *
 * Automatically submits new and updated URLs to IndexNow-compatible
 * search engines (Bing, Yandex, Naver, Seznam) when posts are
 * published or updated.
 *
 * Handles API key generation, key file verification, single and bulk
 * URL submission, and maintains a log of recent submissions.
 *
 * @package MSH_SEO
 * @since   0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MSH_SEO_Indexing {

    /**
     * Option key for storing the IndexNow API key.
     *
     * @var string
     */
    const INDEXNOW_KEY_OPTION = 'msh_seo_indexnow_key';

    /**
     * Transient key for storing the submission log.
     *
     * @var string
     */
    const LOG_TRANSIENT = 'msh_seo_indexnow_log';

    /**
     * Maximum number of log entries to retain.
     *
     * @var int
     */
    const MAX_LOG_ENTRIES = 20;

    /**
     * Largest batch whose URLs are each checked against the live site.
     *
     * @var int
     */
    const RESOLVE_LIMIT = 10;

    /**
     * Redirects followed when finding a URL's public address.
     *
     * @var int
     */
    const MAX_REDIRECTS = 5;

    /**
     * Transient caching whether the key file is reachable.
     *
     * @var string
     */
    const KEY_CHECK_TRANSIENT = 'msh_seo_indexnow_key_check';

    /**
     * Initialize IndexNow hooks.
     *
     * Hooks into post publish/update to auto-submit URLs, and
     * handles serving the IndexNow key verification file.
     *
     * @return void
     */
    const GOOGLE_KEY_OPTION = 'msh_seo_google_indexing_key';

    public static function init() {
        // Auto-submit on post publish.
        add_action( 'transition_post_status', array( __CLASS__, 'on_post_status_change' ), 10, 3 );

        // Serve the IndexNow key verification file.
        add_action( 'init', array( __CLASS__, 'serve_key_file' ), 1 );

        // Bulk re-submit action (triggered from the admin).
        add_action( 'admin_post_msh_seo_bulk_index', array( __CLASS__, 'handle_bulk_index' ) );

        // Deferred submission handler — publish hooks only SCHEDULE this, so
        // the editor's publish request is never blocked by indexing HTTP calls.
        add_action( 'msh_seo_scheduled_submit', array( __CLASS__, 'handle_deferred_submit' ), 10, 2 );

        // Changed addresses that are no longer pages: an unpublished post, the
        // source of a new redirect. Sent as they are, never resolved first.
        add_action( 'msh_seo_scheduled_submit_removed', array( __CLASS__, 'handle_removed_submit' ), 10, 1 );
    }

    /**
     * Announce addresses that stopped being pages, so Bing, Yandex, Seznam and
     * Naver recrawl them and drop or move them instead of waiting weeks.
     * Deferred to wp-cron like a publish. Only this site's own URLs are kept.
     *
     * @param string[] $urls Absolute URLs or site-relative paths.
     * @return void
     */
    public static function queue_removed_urls( $urls ) {
        if ( ! self::enabled() || empty( $urls ) ) {
            return;
        }
        $host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        $clean = array();
        foreach ( (array) $urls as $u ) {
            $u = trim( (string) $u );
            if ( '' === $u ) {
                continue;
            }
            if ( 0 === strpos( $u, '/' ) && 0 !== strpos( $u, '//' ) ) {
                // A rule's source may carry a sub-folder install's prefix
                // (/blog/old-post) or leave it off (/old-post), as matching does.
                $home_path = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
                if ( '' !== $home_path && 0 !== strpos( $u, $home_path . '/' ) ) {
                    $u = $home_path . $u;
                }
                $u = wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . wp_parse_url( home_url(), PHP_URL_HOST ) . $u;
            }
            if ( strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) !== $host ) {
                continue;
            }
            $clean[] = esc_url_raw( $u );
        }
        $clean = array_values( array_unique( array_filter( $clean ) ) );
        if ( empty( $clean ) ) {
            return;
        }
        wp_schedule_single_event( time(), 'msh_seo_scheduled_submit_removed', array( array_slice( $clean, 0, 500 ) ) );
        if ( function_exists( 'spawn_cron' ) ) {
            spawn_cron();
        }
    }

    /**
     * wp-cron runner for queue_removed_urls().
     *
     * @param string[] $urls URLs to announce.
     * @return void
     */
    public static function handle_removed_submit( $urls ) {
        if ( ! empty( $urls ) && is_array( $urls ) ) {
            self::submit_urls( $urls, false );
        }
    }

    /**
     * Generate and store an IndexNow API key, or return the existing one.
     *
     * Generates a 32-character hexadecimal key if none exists.
     *
     * @return string The IndexNow API key.
     */
    public static function get_or_create_key() {
        $key = get_option( self::INDEXNOW_KEY_OPTION, '' );

        if ( ! empty( $key ) ) {
            return $key;
        }

        // Generate a 32-character hex key.
        $key = bin2hex( random_bytes( 16 ) );
        update_option( self::INDEXNOW_KEY_OPTION, $key, false );

        return $key;
    }

    /**
     * Serve the IndexNow key verification file.
     *
     * When a request comes in for /{key}.txt, this method outputs
     * the key as plain text and exits. This verifies key ownership
     * with IndexNow-compatible search engines.
     *
     * @return void
     */
    public static function serve_key_file() {
        $key = get_option( self::INDEXNOW_KEY_OPTION, '' );

        if ( empty( $key ) ) {
            return;
        }

        // Get the request URI without query string.
        $request_uri = isset( $_SERVER['REQUEST_URI'] )
            ? strtok( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), '?' )
            : '';

        // Remove any leading directory from the URI (for subdirectory installs).
        $home_path   = wp_parse_url( home_url(), PHP_URL_PATH );
        $home_path   = $home_path ? trailingslashit( $home_path ) : '/';
        $request_path = preg_replace( '#^' . preg_quote( $home_path, '#' ) . '#', '/', $request_uri );

        if ( '/' . $key . '.txt' === $request_path ) {
            header( 'Content-Type: text/plain; charset=utf-8' );
            header( 'X-Robots-Tag: noindex' );
            // The key is 32 hexadecimal characters, so escaping never changes it.
            echo esc_html( $key );
            exit;
        }
    }

    /**
     * Submit a single URL to the IndexNow API.
     *
     * Sends a POST request to the IndexNow endpoint which notifies
     * all participating search engines (Bing, Yandex, Naver, Seznam).
     *
     * Uses wp_remote_post with a 10-second timeout. Results are logged
     * in a transient for admin display.
     *
     * @param string $url The URL to submit for indexing.
     * @return bool True if the submission was accepted (2xx response), false otherwise.
     */
    public static function submit_url( $url ) {
        return self::submit_urls( array( $url ) );
    }

    /**
     * Submit multiple URLs at once to the IndexNow API.
     *
     * Sends a batch of URLs (max 10,000 per request per IndexNow spec).
     *
     * @param array $urls Array of URL strings to submit.
     * @return bool True if the submission was accepted, false otherwise.
     */
    public static function submit_urls( $urls, $resolve = true ) {
        if ( empty( $urls ) || ! self::enabled() ) {
            return false;
        }

        // Enforce the 10,000 URL limit per batch.
        $urls = array_slice( $urls, 0, 10000 );

        // A publish or an autopilot update sends a handful of URLs, so each is
        // checked against the live site. A bulk run maps its URLs in
        // submit_all() instead: hundreds of lookups would stall the request.
        // Removed addresses are sent as they are: resolving a redirect source
        // would announce its target instead.
        if ( $resolve && count( $urls ) <= self::RESOLVE_LIMIT ) {
            $urls = array_map( array( __CLASS__, 'public_url' ), $urls );
        }
        $urls = array_values( array_unique( $urls ) );

        $key          = self::get_or_create_key();
        $host         = wp_parse_url( home_url(), PHP_URL_HOST );
        $key_location = home_url( '/' . $key . '.txt' );
        $key_check    = self::check_key_file( $key_location, $key );

        $body = array(
            'host'        => $host,
            'key'         => $key,
            'keyLocation' => $key_location,
            'urlList'     => array_values( array_map( 'esc_url_raw', $urls ) ),
        );

        $response = wp_remote_post( 'https://api.indexnow.org/IndexNow', array(
            'timeout'     => 10,
            'httpversion' => '1.1',
            'blocking'    => true,
            'headers'     => array(
                'Content-Type' => 'application/json; charset=utf-8',
            ),
            'body'        => wp_json_encode( $body ),
        ) );

        $success     = false;
        $status_code = 0;
        $error_msg   = '';

        if ( is_wp_error( $response ) ) {
            $error_msg = $response->get_error_message();
        } else {
            $status_code = wp_remote_retrieve_response_code( $response );
            $success     = $status_code >= 200 && $status_code < 300;

            if ( ! $success ) {
                $error_msg = wp_remote_retrieve_body( $response );
            }
        }

        // IndexNow answers 200 before it verifies the key, then silently drops
        // the URLs if the key file is missing. A 200 alone is not a success.
        if ( $success && true !== $key_check ) {
            $success   = false;
            $error_msg = $key_check;
        }

        // Log the submission.
        self::log_submission( $urls, $success, $status_code, $error_msg );

        return $success;
    }

    /**
     * Whether IndexNow submissions are switched on (MSH SEO > Settings).
     *
     * @return bool
     */
    public static function enabled() {
        return (bool) get_option( 'msh_seo_indexnow_enabled', true );
    }

    /**
     * The address a search engine should be told about.
     *
     * On most sites that is the permalink. On a headless site WordPress's
     * permalink can differ from the address the front end serves: WordPress
     * says example.com/my-post/, the front end redirects it to
     * example.com/blog/my-post. Submitting the permalink hands search engines
     * a redirect. This follows the redirects on the live site and returns the
     * address that finally answers 200.
     *
     * Anything uncertain returns the permalink unchanged, so the result is
     * never worse than before: an error, a 4xx or 5xx, a redirect to another
     * host (IndexNow rejects URLs outside the submitted host), or too many hops.
     *
     * @param string $url The permalink.
     * @return string The URL to submit.
     */
    public static function public_url( $url ) {
        $url  = (string) $url;
        $host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

        $current = $url;
        for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
            $response = wp_remote_get( $current, array(
                'timeout'             => 5,
                'redirection'         => 0,
                'limit_response_size' => 2048,
            ) );
            if ( is_wp_error( $response ) ) {
                return $url;
            }

            $code = (int) wp_remote_retrieve_response_code( $response );
            if ( $code >= 200 && $code < 300 ) {
                return $current;
            }
            if ( $code < 300 || $code >= 400 ) {
                return $url;
            }

            $location = wp_remote_retrieve_header( $response, 'location' );
            if ( is_array( $location ) ) {
                $location = end( $location );
            }
            if ( empty( $location ) ) {
                return $url;
            }

            $next = WP_Http::make_absolute_url( $location, $current );
            if ( strtolower( (string) wp_parse_url( $next, PHP_URL_HOST ) ) !== $host ) {
                return $url;
            }
            $current = $next;
        }

        return $url;
    }

    /**
     * Whether search engines can read this site's IndexNow key file, for the
     * daily report. 'off' when submissions are switched off or no key exists
     * yet. On a headless site the front end must pass the file through; when
     * it does not, every submission is silently ignored.
     *
     * @return string 'ok', 'error' or 'off'.
     */
    public static function key_file_state() {
        $key = (string) get_option( self::INDEXNOW_KEY_OPTION, '' );
        if ( ! self::enabled() || '' === $key ) {
            return 'off';
        }
        return true === self::check_key_file( home_url( '/' . $key . '.txt' ), $key ) ? 'ok' : 'error';
    }

    /**
     * Can a search engine fetch the key file from the key location?
     *
     * The key lives in WordPress, but the key location is on the Site Address.
     * On a headless site that address is served by the front end, which may
     * not pass the file through. Cached: 12 hours when it works, 1 hour when it
     * does not, so a fix shows up quickly.
     *
     * @param string $key_location URL of the key file.
     * @param string $key          The IndexNow key.
     * @return true|string True when the key is served, otherwise the reason.
     */
    private static function check_key_file( $key_location, $key ) {
        $cached = get_transient( self::KEY_CHECK_TRANSIENT );
        if ( is_array( $cached ) && isset( $cached['location'], $cached['result'] ) && $cached['location'] === $key_location ) {
            return $cached['result'];
        }

        $response = wp_remote_get( $key_location, array(
            'timeout'             => 5,
            'redirection'         => 0,
            'limit_response_size' => 1024,
        ) );

        if ( is_wp_error( $response ) ) {
            // The check itself failed. Do not blame the key for a network
            // blip; ask again in a few minutes.
            set_transient( self::KEY_CHECK_TRANSIENT, array( 'location' => $key_location, 'result' => true ), 10 * MINUTE_IN_SECONDS );
            return true;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( 200 === $code && trim( wp_remote_retrieve_body( $response ) ) === $key ) {
            set_transient( self::KEY_CHECK_TRANSIENT, array( 'location' => $key_location, 'result' => true ), 12 * HOUR_IN_SECONDS );
            return true;
        }

        if ( 200 === $code ) {
            $what = __( 'does not contain the key', 'msh-seo' );
        } else {
            /* translators: %d: HTTP status code */
            $what = sprintf( __( 'answered HTTP %d', 'msh-seo' ), $code );
        }
        $result = sprintf(
            /* translators: 1: key file URL, 2: what the URL answered */
            __( 'The IndexNow key file %1$s %2$s, so search engines cannot confirm this site owns the key and will ignore these URLs.', 'msh-seo' ),
            $key_location,
            $what
        );
        set_transient( self::KEY_CHECK_TRANSIENT, array( 'location' => $key_location, 'result' => $result ), HOUR_IN_SECONDS );
        return $result;
    }

    /**
     * Handle post status transitions for auto-submission.
     *
     * Submits the permalink to IndexNow when a post is first published
     * or when an already-published post is updated.
     *
     * Skips revisions, autosaves, and non-public post types.
     *
     * @param string  $new_status The new post status.
     * @param string  $old_status The old post status.
     * @param WP_Post $post       The post object.
     * @return void
     */
    public static function on_post_status_change( $new_status, $old_status, $post ) {
        if ( ! self::enabled() ) {
            return;
        }

        // A live post taken down (trash, draft, private): its address now 404s
        // or redirects, and the engines should learn that now.
        if ( 'publish' === $old_status && 'publish' !== $new_status ) {
            self::on_unpublish( $post );
            return;
        }

        // Otherwise only act on publish transitions.
        if ( 'publish' !== $new_status ) {
            return;
        }

        // Skip revisions and autosaves.
        if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
            return;
        }

        // Only submit for public post types.
        $post_type_obj = get_post_type_object( $post->post_type );
        if ( ! $post_type_obj || ! $post_type_obj->public ) {
            return;
        }

        // A NEW publication is announced at once. An edit to a post that is
        // already live is announced at most once a week per URL. Every save of a
        // published post used to ping (with only a 60-second guard), so
        // automated nightly edits — internal-link passes, refreshes — re-sent
        // the same URLs night after night. Bing has said flooding the same URL
        // "can cause search engines to mistrust your content".
        $is_new   = ( 'publish' !== $old_status );
        $cooldown = $is_new ? 60 : WEEK_IN_SECONDS;
        $already_submitted = get_transient( 'msh_seo_indexnow_submitted_' . $post->ID );
        if ( $already_submitted ) {
            return;
        }
        set_transient( 'msh_seo_indexnow_submitted_' . $post->ID, 1, $cooldown );

        $permalink = get_permalink( $post->ID );
        // The page only. sitemap.xml used to ride along on EVERY submission —
        // one URL sent dozens of times a day. Sitemaps are registered with
        // search engines directly; IndexNow is for pages that changed.
        $urls = array( $permalink );

        // DEFER the actual HTTP submissions (IndexNow + optional Google ping):
        // this hook runs inside the editor's publish request, and blocking
        // remote calls here can stack up to ~30s of save latency. The
        // scheduled event runs them out-of-band; spawn_cron() kicks the cron
        // runner immediately via a non-blocking loopback.
        wp_schedule_single_event( time(), 'msh_seo_scheduled_submit', array( $urls, $permalink ) );
        if ( function_exists( 'spawn_cron' ) ) {
            spawn_cron();
        }
    }

    /**
     * Deferred submission runner (wp-cron): IndexNow batch + optional Google
     * Indexing API ping. Never runs inside a user-facing request.
     *
     * @param array  $urls       URLs for IndexNow.
     * @param string $google_url Permalink for the Google Indexing API ping.
     * @return void
     */
    /**
     * The address a post had while it was live, announced as removed.
     *
     * By the time this runs a trashed post's slug ends in "__trashed"; the
     * slug it was published under is kept in _wp_desired_post_slug.
     *
     * @param WP_Post $post The post that stopped being public.
     * @return void
     */
    private static function on_unpublish( $post ) {
        if ( ! $post instanceof WP_Post || wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
            return;
        }
        $type = get_post_type_object( $post->post_type );
        if ( ! $type || ! $type->public ) {
            return;
        }
        $live              = clone $post;
        $live->post_status = 'publish';
        $desired           = get_post_meta( $post->ID, '_wp_desired_post_slug', true );
        if ( $desired ) {
            $live->post_name = $desired;
        } else {
            $live->post_name = preg_replace( '/__trashed(?:-\d+)?$/', '', (string) $post->post_name );
        }
        $url = get_permalink( $live );
        if ( $url ) {
            self::queue_removed_urls( array( $url ) );
        }
    }

    public static function handle_deferred_submit( $urls, $google_url = '' ) {
        if ( ! empty( $urls ) && is_array( $urls ) ) {
            self::submit_urls( $urls );
        }
        if ( ! empty( $google_url ) && self::google_indexing_enabled() ) {
            self::submit_url_google( self::public_url( $google_url ), 'URL_UPDATED' );
        }
    }

    /**
     * Handle scheduled IndexNow submissions via wp-cron.
     *
     * @param array $urls Array of URLs to submit.
     * @return void
     */
    public static function handle_scheduled_submit( $urls ) {
        if ( ! empty( $urls ) && is_array( $urls ) ) {
            self::submit_urls( $urls );
        }
    }

    /**
     * Get recent IndexNow submissions for admin display.
     *
     * Returns the last 20 submissions from the transient log.
     * Each entry contains: urls, success, status_code, error, timestamp.
     *
     * @return array Array of submission log entries.
     */
    public static function get_recent_submissions() {
        $log = get_transient( self::LOG_TRANSIENT );
        return is_array( $log ) ? $log : array();
    }

    /**
     * Is Google Indexing API configured (a service-account JSON is stored)?
     *
     * @return bool
     */
    public static function google_indexing_enabled() {
        return '' !== trim( (string) get_option( self::GOOGLE_KEY_OPTION, '' ) );
    }

    /**
     * Full Google-indexing status for UI chips:
     *  - 'local'   → this site holds its own service-account key (self-hosted pings)
     *  - 'central' → MSH pings Google server-side on every publish (no key needed here)
     *  - 'off'     → neither
     *
     * @return string local|central|off
     */
    public static function google_status() {
        if ( self::google_indexing_enabled() ) {
            return 'local';
        }
        if ( class_exists( 'MSH_SEO_Auth' ) ) {
            $info = MSH_SEO_Auth::get_connection_info();
            if ( is_array( $info ) && ! empty( $info['central_google_indexing'] ) ) {
                return 'central';
            }
        }
        return 'off';
    }

    /**
     * Submit a single URL to Google's Indexing API.
     *
     * Requires a Google Cloud service account (Indexing API enabled) added as
     * an Owner of the property in Search Console. Officially supports JobPosting
     * / BroadcastEvent; widely used to prompt crawl for other content too.
     *
     * @param string $url  The URL to notify.
     * @param string $type URL_UPDATED or URL_DELETED.
     * @return bool True on 2xx.
     */
    public static function submit_url_google( $url, $type = 'URL_UPDATED' ) {
        $token = self::get_google_access_token();
        if ( empty( $token ) ) {
            return false;
        }

        $response = wp_remote_post( 'https://indexing.googleapis.com/v3/urlNotifications:publish', array(
            'timeout' => 10,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode( array(
                'url'  => esc_url_raw( $url ),
                'type' => ( 'URL_DELETED' === $type ) ? 'URL_DELETED' : 'URL_UPDATED',
            ) ),
        ) );

        $success = false;
        $code    = 0;
        $error   = '';
        if ( is_wp_error( $response ) ) {
            $error = $response->get_error_message();
        } else {
            $code    = wp_remote_retrieve_response_code( $response );
            $success = $code >= 200 && $code < 300;
            if ( ! $success ) {
                $error = wp_remote_retrieve_body( $response );
            }
        }

        self::log_submission( array( $url . ' (Google)' ), $success, $code, $error );
        return $success;
    }

    /**
     * Re-submit every published URL to IndexNow (batched) and, when enabled,
     * to Google's Indexing API (capped at 200/run to respect the daily quota).
     *
     * @return array { count, indexnow, google }
     */
    public static function submit_all() {
        $ids = get_posts( array(
            'post_type'   => post_type_exists( MSH_SEO_Locations::POST_TYPE ) ? array( 'post', 'page', MSH_SEO_Locations::POST_TYPE ) : array( 'post', 'page' ),
            'post_status' => 'publish',
            'numberposts' => -1,
            'fields'      => 'ids',
        ) );

        $urls   = array();
        $shapes = array();
        foreach ( $ids as $id ) {
            $permalink = get_permalink( $id );
            if ( $permalink ) {
                $urls[] = self::bulk_public_url( $id, $permalink, $shapes );
            }
        }
        $urls = array_values( array_unique( $urls ) );

        if ( empty( $urls ) ) {
            return array( 'count' => 0, 'indexnow' => false, 'google' => 0 );
        }

        $indexnow = self::submit_urls( $urls );

        $google_count = 0;
        if ( self::google_indexing_enabled() ) {
            foreach ( array_slice( $urls, 0, 200 ) as $u ) {
                if ( self::submit_url_google( $u, 'URL_UPDATED' ) ) {
                    $google_count++;
                }
            }
        }

        return array( 'count' => count( $urls ), 'indexnow' => $indexnow, 'google' => $google_count );
    }

    /**
     * admin-post handler: bulk re-submit all URLs, then redirect back.
     *
     * @return void
     */
    public static function handle_bulk_index() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'msh-seo' ) );
        }
        check_admin_referer( 'msh_seo_bulk_index' );

        $result = self::submit_all();

        // The count is shown on the settings page after the redirect. The nonce
        // lets that page trust the number came from this handler.
        wp_safe_redirect( add_query_arg(
            array(
                'page'               => 'msh-seo',
                'msh_seo_bulk'       => (int) $result['count'],
                'msh_seo_bulk_nonce' => wp_create_nonce( 'msh_seo_bulk_notice' ),
            ),
            admin_url( 'admin.php' )
        ) );
        exit;
    }

    // ------------------------------------------------------------------
    // Private helpers
    // ------------------------------------------------------------------

    /**
     * Public address for one post in a bulk run, without a lookup per post.
     *
     * The first post of each type is resolved against the live site with
     * public_url(). The way its permalink changed (example.com/<slug>/ became
     * example.com/blog/<slug>) is then applied to every other post of that
     * type whose permalink has the same shape. A post that does not fit the
     * shape keeps its permalink.
     *
     * @param int    $post_id   Post ID.
     * @param string $permalink The post's permalink.
     * @param array  $shapes    Per-type shapes found so far, filled in by reference.
     * @return string
     */
    private static function bulk_public_url( $post_id, $permalink, &$shapes ) {
        $type = (string) get_post_type( $post_id );
        $slug = (string) get_post_field( 'post_name', $post_id );
        if ( '' === $slug ) {
            return $permalink;
        }

        if ( ! array_key_exists( $type, $shapes ) ) {
            $shapes[ $type ] = self::url_shape( $permalink, self::public_url( $permalink ), $slug );
        }

        return self::apply_url_shape( $shapes[ $type ], $permalink, $slug );
    }

    /**
     * Split a before/after URL pair around the slug they share.
     *
     * @param string $from Permalink.
     * @param string $to   Public address.
     * @param string $slug Post slug.
     * @return array|false [ from_prefix, from_suffix, to_prefix, to_suffix ], or false when the slug is not in both exactly once.
     */
    private static function url_shape( $from, $to, $slug ) {
        if ( 1 !== substr_count( $from, $slug ) || 1 !== substr_count( $to, $slug ) ) {
            return false;
        }
        $i = strpos( $from, $slug );
        $j = strpos( $to, $slug );
        return array(
            substr( $from, 0, $i ),
            substr( $from, $i + strlen( $slug ) ),
            substr( $to, 0, $j ),
            substr( $to, $j + strlen( $slug ) ),
        );
    }

    /**
     * Rewrite a permalink with a shape from url_shape().
     *
     * @param array|false $shape     Shape, or false for none.
     * @param string      $permalink Permalink.
     * @param string      $slug      Post slug.
     * @return string
     */
    private static function apply_url_shape( $shape, $permalink, $slug ) {
        if ( ! is_array( $shape ) ) {
            return $permalink;
        }
        list( $from_prefix, $from_suffix, $to_prefix, $to_suffix ) = $shape;
        if ( $permalink !== $from_prefix . $slug . $from_suffix ) {
            return $permalink;
        }
        return $to_prefix . $slug . $to_suffix;
    }

    /**
     * Get a cached Google OAuth access token, minting one from the stored
     * service-account JSON via a signed JWT (RS256) when needed.
     *
     * @return string Access token, or '' on failure.
     */
    private static function get_google_access_token() {
        $cached = get_transient( 'msh_seo_google_index_token' );
        if ( $cached ) {
            return $cached;
        }

        $json = trim( (string) get_option( self::GOOGLE_KEY_OPTION, '' ) );
        if ( '' === $json ) {
            return '';
        }
        $creds = json_decode( $json, true );
        if ( empty( $creds['client_email'] ) || empty( $creds['private_key'] ) ) {
            return '';
        }

        $now    = time();
        $header = self::base64url_encode( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
        $claim  = self::base64url_encode( wp_json_encode( array(
            'iss'   => $creds['client_email'],
            'scope' => 'https://www.googleapis.com/auth/indexing',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600,
        ) ) );

        $signing_input = $header . '.' . $claim;
        $signature     = '';
        if ( ! openssl_sign( $signing_input, $signature, $creds['private_key'], OPENSSL_ALGO_SHA256 ) ) {
            return '';
        }
        $jwt = $signing_input . '.' . self::base64url_encode( $signature );

        $response = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
            'timeout' => 10,
            'body'    => array(
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
            ),
        ) );

        if ( is_wp_error( $response ) ) {
            return '';
        }
        $data  = json_decode( wp_remote_retrieve_body( $response ), true );
        $token = isset( $data['access_token'] ) ? $data['access_token'] : '';
        if ( $token ) {
            set_transient( 'msh_seo_google_index_token', $token, 55 * MINUTE_IN_SECONDS );
        }
        return $token;
    }

    /**
     * URL-safe base64 (no padding) for JWT segments.
     *
     * @param string $data Raw data.
     * @return string
     */
    private static function base64url_encode( $data ) {
        return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
    }

    /**
     * Log an IndexNow submission to the transient store.
     *
     * Maintains a rolling log of the last 20 submissions with a
     * 7-day expiration on the transient.
     *
     * @param array  $urls        The submitted URLs.
     * @param bool   $success     Whether the submission was successful.
     * @param int    $status_code The HTTP status code from the API.
     * @param string $error_msg   Error message if the submission failed.
     * @return void
     */
    private static function log_submission( $urls, $success, $status_code, $error_msg = '' ) {
        $log = get_transient( self::LOG_TRANSIENT );

        if ( ! is_array( $log ) ) {
            $log = array();
        }

        $entry = array(
            'urls'        => array_map( 'esc_url_raw', $urls ),
            'success'     => (bool) $success,
            'status_code' => intval( $status_code ),
            'error'       => sanitize_text_field( $error_msg ),
            'timestamp'   => current_time( 'mysql' ),
        );

        // Prepend new entry.
        array_unshift( $log, $entry );

        // Keep only the last N entries.
        $log = array_slice( $log, 0, self::MAX_LOG_ENTRIES );

        // Store for 7 days.
        set_transient( self::LOG_TRANSIENT, $log, 7 * DAY_IN_SECONDS );
    }
}
