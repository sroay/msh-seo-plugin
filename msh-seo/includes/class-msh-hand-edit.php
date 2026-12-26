<?php
/**
 * Hand edits of the SEO title and description.
 *
 * MSH rewrites search titles and descriptions on its own (CTR fixes, near-miss rewrites). A person who types their own
 * title in WordPress must be left alone for a while, and MSH can only hold back if it knows. WordPress knows: a person
 * edits through wp-admin or the block editor, while MSH writes through an application password or the plugin's own
 * routes.
 *
 * So this records WHEN a person last changed `_msh_seo_title` or `_msh_seo_description` on a post
 * (`_msh_seo_hand_edited_at`, UTC), and the daily beacon includes the recent ones as `hand_edits`. MSH then sets
 * `seo_meta_locked_until` for that post (30 days) and its automatic rewriters skip it. The report is re-sent every day
 * for 45 days, so a missed beacon loses nothing and MSH needs no inbound connection to this site.
 *
 * It listens to the post-meta hooks rather than post_updated: post_updated carries no meta, and the block editor saves
 * meta after the post itself, so only the meta hooks see every path (classic editor, block editor, quick edit).
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Hand_Edit {

	/** Post meta: UTC time of the last person's edit, e.g. 2026-12-10T09:30:00Z. */
	const META = '_msh_seo_hand_edited_at';

	/** How long a hand edit keeps being reported to MSH. MSH locks for 30 days from the edit itself. */
	const REPORT_DAYS = 45;

	/** The most posts one report carries. */
	const MAX_REPORTED = 200;

	/** The meta keys that count as the SEO title and description. */
	private static $keys = array( '_msh_seo_title', '_msh_seo_description' );

	/** Above zero while the plugin itself is writing these fields for a logged-in user (auto-fix, import). */
	private static $paused = 0;

	public static function init() {
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 10, 4 );
	}

	/**
	 * Run a write the plugin makes itself (the analytics auto-fix, a Yoast import) without it counting as a hand edit.
	 *
	 * @param callable $fn What to run.
	 * @return mixed What $fn returns.
	 */
	public static function machine( $fn ) {
		++self::$paused;
		try {
			return call_user_func( $fn );
		} finally {
			--self::$paused;
		}
	}

	/**
	 * Is the current request a person editing, as opposed to MSH or the plugin?
	 *
	 * A person is logged in by cookie. MSH authenticates with an application password (core fires
	 * application_password_did_authenticate), the plugin's own routes use the MSH key and log nobody in, and WP-CLI and
	 * cron run unattended.
	 */
	public static function is_person_request() {
		if ( self::$paused > 0 ) {
			return false;
		}
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return false;
		}
		if ( did_action( 'application_password_did_authenticate' ) > 0 ) {
			return false;
		}
		return is_user_logged_in();
	}

	/**
	 * added_post_meta / updated_post_meta. Both fire only when the value really changed (or is new).
	 *
	 * @param int    $meta_id    Meta row id (unused).
	 * @param int    $post_id    Post id.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value New value (unused).
	 */
	public static function on_meta( $meta_id, $post_id, $meta_key, $meta_value ) {
		unset( $meta_id, $meta_value );
		if ( ! in_array( $meta_key, self::$keys, true ) ) {
			return;
		}
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		// 1.6.7: written on purpose, by a person or by MSH. Only the plugin's own automatic fix ever glued words together.
		if ( '_msh_seo_description' === $meta_key && 0 === self::$paused ) {
			MSH_SEO_Page_SEO::mark( $post_id, array( (string) get_post_meta( $post_id, $meta_key, true ) ) );
		}
		if ( ! self::is_person_request() ) {
			return;
		}
		update_post_meta( $post_id, self::META, gmdate( 'Y-m-d\TH:i:s\Z' ) );
		// 1.6.4: tell MSH now rather than at the next daily beacon (coalesced per post, sent at shutdown).
		if ( class_exists( 'MSH_SEO_Events' ) ) {
			MSH_SEO_Events::note_hand_edit( $post_id, '_msh_seo_title' === $meta_key ? 'title' : 'description' );
		}
	}

	/**
	 * The posts a person edited in the last REPORT_DAYS, for the daily beacon.
	 *
	 * @return array[] Each { url, edited_at }.
	 */
	public static function recent() {
		$since = gmdate( 'Y-m-d\TH:i:s\Z', time() - self::REPORT_DAYS * DAY_IN_SECONDS );
		$posts = get_posts(
			array(
				'post_type'        => array( 'post', 'page' ),
				'post_status'      => 'publish',
				'numberposts'      => self::MAX_REPORTED,
				'orderby'          => 'meta_value',
				'meta_key'         => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one bounded read a day.
				'order'            => 'DESC',
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one bounded read a day.
					array(
						'key'     => self::META,
						'value'   => $since,
						'compare' => '>=',
					),
				),
				'suppress_filters' => true,
			)
		);

		$out = array();
		foreach ( $posts as $p ) {
			$at = (string) get_post_meta( $p->ID, self::META, true );
			if ( '' === $at ) {
				continue;
			}
			$out[] = array(
				'url'       => get_permalink( $p ),
				'edited_at' => $at,
			);
		}
		return $out;
	}
}
