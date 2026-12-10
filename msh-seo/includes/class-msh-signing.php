<?php
/**
 * Signed requests between this site and MSH (msh-seo/v2, plugin 1.6.0).
 *
 * The site holds a 32-byte random secret. It is sent to MSH once, inside the
 * /api/plugin/verify exchange over TLS, until MSH answers signing.accepted.
 * Every msh-seo/v2 request then carries:
 *
 *   X-MSH-Timestamp  unix seconds
 *   X-MSH-Nonce      random, base64url
 *   X-MSH-Signature  hex HMAC-SHA256(secret, METHOD \n route \n timestamp \n nonce \n sha256hex(body))
 *
 * `route` is the REST route ("/msh-seo/v2/health"), so pretty permalinks and
 * ?rest_route= sign the same. Older than 5 minutes, or a nonce seen before:
 * refused. MSH's src/lib/cms/plugin-signing.ts builds the same string; keep
 * them in step.
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Signing {

	const OPTION_SECRET = 'msh_seo_signing_secret';
	const OPTION_ACKED  = 'msh_seo_signing_acked';
	const MAX_SKEW      = 300;
	const NONCE_PREFIX  = 'msh_seo_nonce_';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_post_msh_seo_rotate_signing', array( __CLASS__, 'handle_rotate' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'no_store' ), 10, 3 );
	}

	/** Is this a msh-seo/v2 request? */
	private static function is_v2( $request ) {
		return $request instanceof WP_REST_Request && 0 === strpos( $request->get_route(), '/msh-seo/v2/' );
	}

	/**
	 * Signed answers must never be cached: a page cache (LiteSpeed caches REST
	 * GETs) would hand a signed answer to an unsigned caller and make every
	 * replay succeed. no-store on every v2 response, signed or refused.
	 */
	public static function no_store( $response, $server, $request ) {
		if ( self::is_v2( $request ) && $response instanceof WP_HTTP_Response ) {
			$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
			$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
			$response->header( 'CDN-Cache-Control', 'no-store' );
		}
		return $response;
	}

	/** base64url without padding. */
	private static function b64url( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
	}

	/**
	 * The site's signing secret, created on first use. Stored with a fresh
	 * random IV per write (MSH_SEO_Auth::encrypt).
	 */
	public static function secret() {
		$stored = get_option( self::OPTION_SECRET, '' );
		if ( $stored ) {
			$plain = MSH_SEO_Auth::decrypt( $stored );
			if ( is_string( $plain ) && preg_match( '/^[A-Za-z0-9_-]{43}$/', $plain ) ) {
				return $plain;
			}
		}
		return self::rotate();
	}

	/** New secret; MSH learns it on the next verify. */
	public static function rotate() {
		$secret = self::b64url( random_bytes( 32 ) );
		$enc    = MSH_SEO_Auth::encrypt( $secret );
		if ( false === $enc ) {
			return '';
		}
		update_option( self::OPTION_SECRET, $enc, false );
		delete_option( self::OPTION_ACKED );
		return $secret;
	}

	/** Is MSH holding this site's current secret? */
	public static function is_acked() {
		return (bool) get_option( self::OPTION_ACKED, false );
	}

	/** Fields for the verify request: the secret until MSH confirms it. */
	public static function verify_fields() {
		if ( self::is_acked() ) {
			return array();
		}
		$secret = self::secret();
		return $secret ? array( 'signing_secret' => $secret ) : array();
	}

	/** Read MSH's answer to verify. */
	public static function absorb( $result ) {
		if ( is_array( $result ) && isset( $result['signing']['accepted'] ) && true === $result['signing']['accepted'] ) {
			update_option( self::OPTION_ACKED, 1, false );
		}
	}

	public static function canonical( $method, $route, $timestamp, $nonce, $body ) {
		return implode( "\n", array( strtoupper( $method ), $route, $timestamp, $nonce, hash( 'sha256', (string) $body ) ) );
	}

	/** Headers for an outbound signed request. */
	public static function sign( $method, $route, $body = '' ) {
		$secret = self::secret();
		if ( ! $secret ) {
			return array();
		}
		$ts    = (string) time();
		$nonce = self::b64url( random_bytes( 16 ) );
		return array(
			'X-MSH-Timestamp' => $ts,
			'X-MSH-Nonce'     => $nonce,
			'X-MSH-Signature' => hash_hmac( 'sha256', self::canonical( $method, $route, $ts, $nonce, $body ), $secret ),
		);
	}

	/**
	 * permission_callback for msh-seo/v2: a request MSH signed with this
	 * site's secret, fresh, nonce unseen.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function verify_request( $request ) {
		// Tell page-cache plugins before anything is answered (LiteSpeed reads this action).
		do_action( 'litespeed_control_set_nocache', 'msh-seo signed route' );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		$ts    = (string) $request->get_header( 'x_msh_timestamp' );
		$nonce = (string) $request->get_header( 'x_msh_nonce' );
		$sig   = strtolower( (string) $request->get_header( 'x_msh_signature' ) );
		if ( ! preg_match( '/^\d{9,11}$/', $ts ) || strlen( $nonce ) < 16 || strlen( $nonce ) > 128 || ! preg_match( '/^[0-9a-f]{64}$/', $sig ) ) {
			return new WP_Error( 'msh_unsigned', 'Signed request required.', array( 'status' => 401 ) );
		}
		if ( ! self::is_acked() ) {
			return new WP_Error( 'msh_not_paired', 'This site has not shared its signing secret with MSH yet.', array( 'status' => 401 ) );
		}
		if ( abs( time() - (int) $ts ) > self::MAX_SKEW ) {
			return new WP_Error( 'msh_stale', 'Request timestamp outside 5 minutes.', array( 'status' => 401 ) );
		}
		$secret   = self::secret();
		$expected = hash_hmac( 'sha256', self::canonical( $request->get_method(), $request->get_route(), $ts, $nonce, $request->get_body() ), $secret );
		if ( ! hash_equals( $expected, $sig ) ) {
			return new WP_Error( 'msh_bad_signature', 'Signature does not match.', array( 'status' => 401 ) );
		}
		// Nonce claimed only after the signature checks out, so junk cannot fill the table.
		$key = self::NONCE_PREFIX . md5( $nonce );
		if ( false !== get_transient( $key ) ) {
			return new WP_Error( 'msh_replay', 'Nonce already used.', array( 'status' => 401 ) );
		}
		set_transient( $key, 1, 2 * self::MAX_SKEW );
		return true;
	}

	public static function register_routes() {
		register_rest_route( 'msh-seo/v2', '/health', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'rest_health' ),
			'permission_callback' => array( __CLASS__, 'verify_request' ),
		) );
	}

	/** Cheap health: no outbound HTTP (the beacon does the probing). */
	public static function rest_health() {
		global $wp_version;

		$log    = get_transient( MSH_SEO_Indexing::LOG_TRANSIENT );
		$recent = is_array( $log ) ? array_slice( $log, 0, 5 ) : array(); // newest first
		$check  = get_transient( MSH_SEO_Indexing::KEY_CHECK_TRANSIENT );

		$cache = array();
		if ( defined( 'WP_CACHE' ) && WP_CACHE ) {
			$cache[] = 'WP_CACHE';
		}
		foreach ( array( 'WpFastestCache' => 'WP Fastest Cache', 'W3TC' => 'W3 Total Cache', 'LiteSpeed\\Core' => 'LiteSpeed Cache', 'WP_Rocket\\Plugin' => 'WP Rocket' ) as $class => $label ) {
			if ( class_exists( $class ) ) {
				$cache[] = $label;
			}
		}
		if ( defined( 'WPCACHEHOME' ) ) {
			$cache[] = 'WP Super Cache';
		}

		return rest_ensure_response( array(
			'version'     => MSH_SEO_VERSION,
			'api'         => 2,
			'wp_version'  => $wp_version,
			'php_version' => PHP_VERSION,
			'site_url'    => home_url(),
			'conflicts'   => MSH_SEO_Conflicts::detected(),
			'head_owner'  => MSH_SEO_Conflicts::has_conflict() ? 'other' : 'msh',
			'indexing'    => (bool) get_option( 'blog_public' ),
			'indexnow'    => array(
				'enabled'       => MSH_SEO_Indexing::enabled(),
				'has_key'       => '' !== (string) get_option( MSH_SEO_Indexing::INDEXNOW_KEY_OPTION, '' ),
				'key_file'      => is_array( $check ) && isset( $check['result'] ) ? ( true === $check['result'] ? 'ok' : 'error' ) : 'unknown',
				'recent'        => $recent,
			),
			'cron'        => array(
				'beacon_last_run' => get_option( 'msh_seo_beacon_last_run', null ),
				'disabled'        => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			),
			'page_cache'  => array_values( array_unique( $cache ) ),
			'time'        => time(),
		) );
	}

	/** Settings → MSH SEO: rotate the secret. */
	public static function handle_rotate() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'msh-seo' ) );
		}
		check_admin_referer( 'msh_seo_rotate_signing' );
		self::rotate();
		// Hand the new secret to MSH now rather than at the next hourly verify.
		MSH_SEO_Auth::verify_connection();
		wp_safe_redirect( add_query_arg( 'msh_signing', self::is_acked() ? 'rotated' : 'pending', wp_get_referer() ?: admin_url() ) );
		exit;
	}

	/** Link for the settings screen. */
	public static function rotate_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=msh_seo_rotate_signing' ), 'msh_seo_rotate_signing' );
	}
}
