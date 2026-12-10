<?php
/**
 * Signed redirect routes (1.6.4): PUT and GET msh-seo/v2/redirects.
 *
 * PUT takes a batch { "rules": [ { from, to, code: 301|302|410, source: "msh" } ] } and applies it at once to the
 * msh_seo_redirects table. Rules are checked by MSH_SEO_Redirect_Rules (relative same-site `from`, no loops, chains
 * collapsed to one hop). Rows MSH writes carry the note "msh-immediate".
 *
 * The daily beacon stays the reconciler and cannot undo these: MSH_SEO_Beacon::apply_redirects() only INSERTs sources
 * that do not exist yet and skips the rest, and revert_auto_redirects() deletes only note "msh-auto-heal".
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Redirect_API {

	const NOTE      = 'msh-immediate';
	const MAX_BATCH = 500;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route( 'msh-seo/v2', '/redirects', array(
			array(
				'methods'             => 'PUT',
				'callback'            => array( __CLASS__, 'rest_put' ),
				'permission_callback' => array( 'MSH_SEO_Signing', 'verify_request' ),
			),
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_get' ),
				'permission_callback' => array( 'MSH_SEO_Signing', 'verify_request' ),
			),
		) );
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'msh_seo_redirects';
	}

	private static function host() {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/** Stored rules in the shape MSH_SEO_Redirect_Rules::plan() wants. */
	private static function stored_rules() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source_url, target_url, redirect_type, note FROM %i LIMIT 20000', self::table() ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'from'    => $r['source_url'],
				'to'      => $r['target_url'],
				'code'    => (int) $r['redirect_type'],
				'managed' => 0 === strpos( (string) $r['note'], 'msh-' ),
			);
		}
		return $out;
	}

	/**
	 * Write one rule. Returns 'created', 'updated', 'unchanged', 'kept_manual' or false.
	 *
	 * A row stored with the other trailing-slash form of the same path is updated in place.
	 */
	private static function write_rule( $from, $to, $code, $note ) {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare(
			'SELECT id, source_url, target_url, redirect_type, note FROM %i WHERE source_url IN ( %s, %s ) ORDER BY ( source_url = %s ) DESC LIMIT 1',
			$table,
			$from,
			MSH_SEO_Redirect_Rules::alt_slash( $from ),
			$from
		) );
		if ( $row ) {
			// Safe default: a rule a person wrote is never overwritten by MSH; it is reported instead.
			if ( 0 !== strpos( (string) $row->note, 'msh-' ) ) {
				return 'kept_manual';
			}
			if ( $row->target_url === $to && (int) $row->redirect_type === (int) $code && 0 === strpos( (string) $row->note, 'msh-' ) ) {
				return 'unchanged';
			}
			$ok = $wpdb->update( $table, array( 'target_url' => $to, 'redirect_type' => (int) $code, 'note' => $note ), array( 'id' => (int) $row->id ), array( '%s', '%d', '%s' ), array( '%d' ) );
			return false === $ok ? false : 'updated';
		}
		$ok = $wpdb->insert( $table, array( 'source_url' => $from, 'target_url' => $to, 'redirect_type' => (int) $code, 'note' => $note ), array( '%s', '%s', '%d', '%s' ) );
		return $ok ? 'created' : false;
	}

	/**
	 * Apply a batch. Shared by the route and by DELETE /content (redirect mode).
	 *
	 * @param array[] $rules Raw rules { from, to, code }.
	 * @return array|WP_Error Counts and per-rule rejections.
	 */
	public static function apply( $rules ) {
		global $wpdb;
		MSH_SEO_Redirects::ensure_schema();
		$table = self::table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return new WP_Error( 'msh_no_redirect_table', 'The redirect table does not exist.', array( 'status' => 500 ) );
		}

		$plan   = MSH_SEO_Redirect_Rules::plan( self::stored_rules(), $rules, self::host() );
		$counts = array( 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'rewritten' => 0, 'failed' => 0 );
		$moved  = array();

		foreach ( $plan['upserts'] as $u ) {
			$r = self::write_rule( $u['from'], $u['to'], $u['code'], self::NOTE );
			if ( false === $r ) {
				++$counts['failed'];
				$plan['rejected'][] = array( 'from' => $u['from'], 'reason' => 'db_error' );
				continue;
			}
			if ( 'kept_manual' === $r ) {
				$plan['rejected'][] = array( 'from' => $u['from'], 'reason' => 'manual_rule_exists' );
				continue;
			}
			++$counts[ $r ];
			if ( 'unchanged' !== $r ) {
				$moved[] = $u['from'];
			}
		}
		foreach ( $plan['rewrites'] as $w ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET target_url = %s WHERE source_url = %s', $table, $w['to'], $w['from'] ) );
			++$counts['rewritten'];
		}

		// Tell the IndexNow engines the addresses changed meaning.
		if ( $moved && class_exists( 'MSH_SEO_Indexing' ) ) {
			MSH_SEO_Indexing::queue_removed_urls( $moved );
		}

		return array(
			'applied'      => $counts['created'] + $counts['updated'],
			'created'      => $counts['created'],
			'updated'      => $counts['updated'],
			'unchanged'    => $counts['unchanged'],
			'rewritten'    => $counts['rewritten'],
			'rejected'     => count( $plan['rejected'] ),
			'rejections'   => array_slice( $plan['rejected'], 0, 100 ),
			'chains_left'  => array_slice( $plan['chains_left'], 0, 100 ),
			'gone_targets' => array_slice( $plan['gone_targets'], 0, 100 ),
		);
	}

	public static function rest_put( $request ) {
		$p = $request->get_json_params();
		if ( ! is_array( $p ) ) {
			return new WP_Error( 'msh_bad_json', 'JSON body required.', array( 'status' => 400 ) );
		}
		$rules = isset( $p['rules'] ) ? $p['rules'] : ( array_keys( $p ) === range( 0, count( $p ) - 1 ) ? $p : null );
		if ( ! is_array( $rules ) || ! $rules ) {
			return new WP_Error( 'msh_no_rules', 'rules[] is required.', array( 'status' => 400 ) );
		}
		if ( count( $rules ) > self::MAX_BATCH ) {
			return new WP_Error( 'msh_too_many', 'At most ' . self::MAX_BATCH . ' rules per request.', array( 'status' => 413 ) );
		}
		foreach ( $rules as $r ) {
			if ( is_array( $r ) && isset( $r['source'] ) && 'msh' !== $r['source'] ) {
				return new WP_Error( 'msh_bad_source', "source must be 'msh'.", array( 'status' => 400 ) );
			}
		}
		$result = self::apply( $rules );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	public static function rest_get( $request ) {
		global $wpdb;
		MSH_SEO_Redirects::ensure_schema();
		$table  = self::table();
		$limit  = max( 1, min( 2000, (int) ( $request->get_param( 'limit' ) ?: 500 ) ) );
		$offset = max( 0, (int) $request->get_param( 'offset' ) );
		$total  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT source_url, target_url, redirect_type, hits, note, updated_at FROM %i ORDER BY id ASC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		$rules  = array();
		foreach ( (array) $rows as $r ) {
			$rules[] = array(
				'from'       => $r['source_url'],
				'to'         => $r['target_url'],
				'code'       => (int) $r['redirect_type'],
				'source'     => 0 === strpos( (string) $r['note'], 'msh-' ) ? 'msh' : 'manual',
				'note'       => $r['note'],
				'hits'       => (int) $r['hits'],
				'updated_at' => $r['updated_at'],
			);
		}
		return rest_ensure_response( array( 'total' => $total, 'offset' => $offset, 'rules' => $rules ) );
	}
}
