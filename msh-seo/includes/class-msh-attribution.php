<?php
/**
 * Visitor attribution snippet (1.5.12).
 *
 * Loads MSH's tracking script, https://app.marketingsohigh.com/tbs-attr.js, on every front-end page of a site connected to MSH. The script:
 *   - sets the first-party cookie tbs_ft (first source: utm tags, the outside referrer host, the landing page) on the site's registrable domain,
 *     so the signup page on the same domain can tell which article brought the customer; no IP address, query string or account is stored;
 *   - counts page views of real visitors (left off when the site already counts them, see views_enabled());
 *   - counts a click, and the first time it is on screen, for each call-to-action box this plugin adds (links carrying data-tbs-cta);
 *   - adds the first source to links that go to the customer's own signup host (option msh_seo_attr_signup_hosts, comma separated).
 *
 * Switch: option `msh_seo_attr_enabled` (default on; the site must be connected to MSH). Not loaded for logged-in users, feeds, previews, 404s,
 * visitors who send Global Privacy Control or Do Not Track (the script itself checks), or when TBS_VISITS_OFF is defined. The funnel report in the MSH
 * app reads what it sends (Website settings > Funnel).
 *
 * Believele's WordPress theme (believele-theme >= PR 517) enqueues the same handle and address; WordPress loads a handle once and the script
 * guards itself against a second copy, so having both is harmless.
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Attribution {

	const OPTION = 'msh_seo_attr_enabled';
	const HANDLE = 'tbs-attr';
	const SRC    = 'https://app.marketingsohigh.com/tbs-attr.js';

	const KEY_OPTION = 'msh_seo_attr_key';

	/**
	 * The site's tracking key, from the dashboard's daily reply (`attribution.key`). A customer site is named by this key alone: events sent
	 * without it are dropped by MSH. Absent or malformed means "leave things as they are".
	 */
	public static function absorb( $body ) {
		if ( is_array( $body ) && isset( $body['key'] ) && is_string( $body['key'] ) && preg_match( '/^[a-f0-9]{24}$/', $body['key'] ) ) {
			update_option( self::KEY_OPTION, $body['key'], false );
		}
	}

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
		add_filter( 'script_loader_tag', array( __CLASS__, 'tag' ), 10, 3 );
	}

	/** Should the script load on this request? */
	public static function active() {
		if ( ! get_option( self::OPTION, true ) ) {
			return false;
		}
		// Connected means a key is stored. MSH_SEO_Auth::is_connected() re-verifies hourly and answers false on the front end when that has
		// lapsed, which would switch tracking off for visitors until an admin opens the dashboard.
		if ( ! class_exists( 'MSH_SEO_Auth' ) || '' === (string) MSH_SEO_Auth::get_key() ) {
			return false;
		}
		if ( defined( 'TBS_VISITS_OFF' ) && TBS_VISITS_OFF ) {
			return false;
		}
		if ( is_admin() || is_user_logged_in() || is_feed() || is_preview() || is_customize_preview() || is_404() ) {
			return false;
		}
		return true;
	}

	/**
	 * Should this script also count page views? Not where the site already does: our own blogs carry the tbs-visit-counter mu-plugin, and a
	 * second counter would double every visit. The filter lets a site force it either way.
	 */
	public static function views_enabled() {
		$mu = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR . '/tbs-visit-counter.php' : '';
		$on = ! ( '' !== $mu && file_exists( $mu ) );
		return (bool) apply_filters( 'msh_seo_attr_views', $on );
	}

	public static function signup_hosts() {
		$raw   = (string) get_option( 'msh_seo_attr_signup_hosts', '' );
		$hosts = array();
		foreach ( preg_split( '/[\s,]+/', strtolower( $raw ) ) as $h ) {
			$h = preg_replace( '/^https?:\/\//', '', trim( $h ) );
			$h = preg_replace( '/\/.*$/', '', $h );
			if ( '' !== $h && preg_match( '/^[a-z0-9.-]+$/', $h ) ) {
				$hosts[] = $h;
			}
		}
		return array_slice( array_unique( $hosts ), 0, 5 );
	}

	public static function enqueue() {
		if ( ! self::active() ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			self::SRC,
			array(),
			null,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/** data-key, data-views and data-signup go on the tag; the cookie domain is worked out by the script from the page's host. */
	public static function tag( $tag, $handle, $src ) {
		if ( self::HANDLE !== $handle ) {
			return $tag;
		}
		$attrs = ' data-views="' . ( self::views_enabled() ? '1' : '0' ) . '"';
		$key   = (string) get_option( self::KEY_OPTION, '' );
		if ( preg_match( '/^[a-f0-9]{24}$/', $key ) ) {
			$attrs .= ' data-key="' . esc_attr( $key ) . '"';
		}
		$hosts = self::signup_hosts();
		if ( $hosts ) {
			$attrs .= ' data-signup="' . esc_attr( implode( ',', $hosts ) ) . '"';
		}
		return preg_replace( '/<script\s/i', '<script' . $attrs . ' ', $tag, 1 );
	}
}

MSH_SEO_Attribution::init();
