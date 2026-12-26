<?php
/**
 * Main pages (1.6.6, putting back 1.6.7): GET msh-seo/v2/pages and POST msh-seo/v2/pages/{id}/seo.
 *
 * MSH reads which pages a site has and what is saved for search engines, and sets a page's search title and search
 * description after its owner approved them. That is all these routes can do: the page's own title, text, design, address
 * and date are never written (no wp_update_post), so nothing a visitor sees on the page can change.
 *
 * With Yoast SEO or Rank Math active the words go into THEIR fields, because theirs are the ones that reach the page
 * (MSH_SEO_Conflicts: this plugin's own tags stand down). With another SEO plugin the routes say so and write nothing.
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Page_SEO {

	const MAX_PAGES = 200;
	const MAX_CHARS = 320;
	/** MSH stops waiting before this. What lands later would change a page after MSH said that nothing was changed. */
	const TOO_LATE = 35;
	/** Marks of the descriptions somebody wrote or approved on purpose, so MSH_SEO_Meta_Tags does not take them for garbled text. */
	const APPROVED = '_msh_seo_description_ok';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route( 'msh-seo/v2', '/pages', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'rest_list' ),
			'permission_callback' => array( 'MSH_SEO_Signing', 'verify_request' ),
		) );
		register_rest_route( 'msh-seo/v2', '/pages/(?P<id>\d+)/seo', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_save' ),
			'permission_callback' => array( 'MSH_SEO_Signing', 'verify_request' ),
		) );
	}

	/**
	 * Whose fields reach the page: array( name, title key, description key ), or null when MSH cannot write them.
	 *
	 * @param array $others Names of the other SEO plugins that are active.
	 */
	public static function fields_for( $others ) {
		if ( ! $others ) {
			return array( 'MSH SEO', '_msh_seo_title', '_msh_seo_description' );
		}
		if ( array( 'Yoast SEO' ) === array_values( $others ) ) {
			return array( 'Yoast SEO', '_yoast_wpseo_title', '_yoast_wpseo_metadesc' );
		}
		if ( array( 'Rank Math SEO' ) === array_values( $others ) ) {
			return array( 'Rank Math SEO', 'rank_math_title', 'rank_math_description' );
		}
		return null;
	}

	/** The fields of one SEO plugin by its name, active or not. */
	public static function fields_named( $name ) {
		return self::fields_for( 'MSH SEO' === $name ? array() : array( $name ) );
	}

	/**
	 * Words fit to save, or null. Yoast and Rank Math read %word% as a variable, so such words would print something else.
	 */
	public static function clean( $value ) {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$text = trim( preg_replace( '/\s+/u', ' ', $value ) );
		if ( '' === $text ) {
			return '';
		}
		if ( preg_match( '/[<>]|%[a-z_]+(\([^)]*\))?%/iu', $text ) || mb_strlen( $text ) > self::MAX_CHARS ) {
			return null;
		}
		return $text;
	}

	/** Words that were on the site before and go back: exactly as they were, however long, a plugin's variables and all. */
	public static function as_it_was( $value ) {
		return is_string( $value ) ? $value : null;
	}

	/** Remember which descriptions of a page were written on purpose: the one there now, and the one that may come back. */
	public static function mark( $post_id, $texts ) {
		$marks = array_unique( array_map( 'md5', array_filter( $texts, 'strlen' ) ) );
		if ( $marks ) {
			update_post_meta( $post_id, self::APPROVED, implode( ' ', $marks ) );
		} else {
			delete_post_meta( $post_id, self::APPROVED );
		}
	}

	public static function is_marked( $post_id, $text ) {
		return in_array( md5( (string) $text ), explode( ' ', (string) get_post_meta( $post_id, self::APPROVED, true ) ), true );
	}

	/** Changes when anything a visitor reads or sees on the page is edited. */
	private static function fingerprint( $post ) {
		return hash( 'sha256', implode( "\n", array( $post->post_title, $post->post_content, $post->post_excerpt, $post->post_name, $post->post_status, (string) get_page_template_slug( $post->ID ) ) ) );
	}

	private static function saved( $post_id, $fields ) {
		return array(
			'title'       => (string) get_post_meta( $post_id, $fields[1], true ),
			'description' => (string) get_post_meta( $post_id, $fields[2], true ),
		);
	}

	private static function is_public_page( $post ) {
		return $post && 'page' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password;
	}

	public static function rest_list() {
		global $wpdb;
		$fields = self::fields_for( MSH_SEO_Conflicts::detected() );
		$found  = new WP_Query( array(
			'post_type'              => 'page',
			'post_status'            => 'publish',
			'has_password'           => false,
			'posts_per_page'         => self::MAX_PAGES,
			'orderby'                => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
			'suppress_filters'       => true,
			'update_post_term_cache' => false,
		) );
		$posts  = $found->posts;
		// On a big site the pages that matter most could be missing: the home page, the blog and the shop.
		$static = 'page' === get_option( 'show_on_front' );
		foreach ( array( function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'shop' ) : 0, $static ? get_option( 'page_for_posts' ) : 0, $static ? get_option( 'page_on_front' ) : 0 ) as $id ) {
			$post = (int) $id > 0 ? get_post( (int) $id ) : null;
			if ( self::is_public_page( $post ) && ! in_array( $post->ID, wp_list_pluck( $posts, 'ID' ), true ) ) {
				array_unshift( $posts, $post );
			}
		}
		$pages = array();
		foreach ( array_slice( $posts, 0, self::MAX_PAGES ) as $post ) {
			$saved   = $fields ? self::saved( $post->ID, $fields ) : array( 'title' => '', 'description' => '' );
			$pages[] = array(
				'id'          => $post->ID,
				'url'         => get_permalink( $post ),
				'name'        => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
				'type'        => MSH_SEO_Page_Types::detect_page_type( $post->ID ),
				'title'       => $saved['title'],
				'description' => $saved['description'],
				'made_by_msh' => '' !== (string) get_post_meta( $post->ID, MSH_SEO_Content::META_ID, true ),
			);
		}
		return rest_ensure_response( array(
			'seo_plugin' => $fields ? $fields[0] : implode( ', ', MSH_SEO_Conflicts::detected() ),
			'writable'   => (bool) $fields,
			// MSH suggests nothing on a site where the old words could not be put back.
			'restores'   => true,
			// Switched off in this plugin's settings, no description it saves is ever printed.
			'shows_descriptions' => ! $fields || 'MSH SEO' !== $fields[0] || (bool) get_option( 'msh_seo_enable_meta', true ),
			'site_name'  => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'total'      => (int) $found->found_posts,
			// A page with a higher number is made later: it can be a copy of another one, with MSH's words in it.
			'newest'     => (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			'pages'      => $pages,
		) );
	}

	/**
	 * Body: { title?, description?, expect: { title?, description? }, restore?, seo_plugin? }. An empty string removes what was saved.
	 * `expect` is what MSH saw saved before: when somebody changed it since, nothing is written. Words that are saved already
	 * are not a change: MSH asks again when it never got the answer.
	 * `restore`: these are the old words, put them back exactly as they were, also on a page that was taken offline since. With
	 * `seo_plugin` they go into the fields of that plugin: the site may have another one by now, and they are not its words.
	 */
	public static function rest_save( $request ) {
		$body    = $request->get_json_params();
		$post    = get_post( (int) $request['id'] );
		$restore = is_array( $body ) && ! empty( $body['restore'] );
		$fields  = $restore && isset( $body['seo_plugin'] ) ? self::fields_named( $body['seo_plugin'] ) : self::fields_for( MSH_SEO_Conflicts::detected() );
		if ( ! $post || 'page' !== $post->post_type || ( ! $restore && ! self::is_public_page( $post ) ) ) {
			return new WP_Error( 'msh_no_page', 'There is no public page with this number.', array( 'status' => 404 ) );
		}
		if ( ! $fields ) {
			return new WP_Error( 'msh_other_seo_plugin', 'Another SEO plugin owns the titles on this site.', array( 'status' => 409 ) );
		}
		$before = self::saved( $post->ID, $fields );
		$write  = array();
		$asked  = false;
		foreach ( array( 'title' => $fields[1], 'description' => $fields[2] ) as $name => $key ) {
			if ( ! is_array( $body ) || ! array_key_exists( $name, $body ) ) {
				continue;
			}
			$asked = true;
			$value = $restore ? self::as_it_was( $body[ $name ] ) : self::clean( $body[ $name ] );
			if ( null === $value ) {
				return new WP_Error( 'msh_bad_words', 'The ' . $name . ' cannot be saved as it is.', array( 'status' => 400 ) );
			}
			if ( $value === $before[ $name ] ) {
				continue;
			}
			if ( ! isset( $body['expect'][ $name ] ) || (string) $body['expect'][ $name ] !== $before[ $name ] ) {
				return new WP_Error( 'msh_changed', 'The ' . $name . ' was changed on the website since MSH read it.', array( 'status' => 409 ) );
			}
			$write[ $key ] = $value;
		}
		if ( ! $asked ) {
			return new WP_Error( 'msh_nothing', 'Send a title or a description.', array( 'status' => 400 ) );
		}
		if ( $write && time() - (int) ( $_SERVER['REQUEST_TIME'] ?? time() ) > self::TOO_LATE ) {
			return new WP_Error( 'msh_too_late', 'This website was too slow. Nothing was saved.', array( 'status' => 409 ) );
		}

		$print = self::fingerprint( $post );
		MSH_SEO_Hand_Edit::machine( function () use ( $post, $write, $restore, $before ) {
			foreach ( $write as $key => $value ) {
				if ( '' === $value ) {
					delete_post_meta( $post->ID, $key );
				} else {
					update_post_meta( $post->ID, $key, wp_slash( $value ) );
				}
				if ( '_msh_seo_description' === $key ) {
					// The old words may come back, and are shown then only if they were before.
					$old = $restore ? $value : $before['description'];
					self::mark( $post->ID, array_merge( $restore ? array() : array( $value ), self::is_marked( $post->ID, $old ) ? array( $old ) : array() ) );
				}
			}
		} );
		if ( $write && 'Yoast SEO' === $fields[0] && ! in_array( 'Yoast SEO', MSH_SEO_Conflicts::detected(), true ) ) {
			self::correct_yoast_copy( $post->ID, $write, $fields );
		}
		self::forget_cached_copy( $post );

		return rest_ensure_response( array(
			'id'             => $post->ID,
			'seo_plugin'     => $fields[0],
			'before'         => $before,
			'after'          => self::saved( $post->ID, $fields ),
			'page_untouched' => self::fingerprint( get_post( $post->ID ) ) === $print,
		) );
	}

	/**
	 * Yoast prints from a table of its own and keeps it up to date only while it is on. Switched on again, it would print the
	 * words that were taken back. The page's line stays, because the breadcrumbs of the pages below it point to that line.
	 */
	private static function correct_yoast_copy( $post_id, $write, $fields ) {
		global $wpdb;
		$table = $wpdb->prefix . 'yoast_indexable';
		$line  = array();
		foreach ( array( 'title' => $fields[1], 'description' => $fields[2] ) as $column => $key ) {
			if ( isset( $write[ $key ] ) ) {
				$line[ $column ] = '' === $write[ $key ] ? null : $write[ $key ];
			}
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- another plugin's table, and that plugin is off.
		if ( $line && $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			$wpdb->update( $table, $line, array( 'object_id' => $post_id, 'object_type' => 'post' ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/** Page caches clear a page when it is saved. It is not saved here, so they are told. */
	private static function forget_cached_copy( $post ) {
		clean_post_cache( $post->ID );
		do_action( 'litespeed_purge_post', $post->ID );
		do_action( 'wpfc_clear_post_cache_by_id', false, $post->ID );
		foreach ( array( 'rocket_clean_post', 'w3tc_flush_post', 'wp_cache_post_change' ) as $clear ) {
			if ( function_exists( $clear ) ) {
				call_user_func( $clear, $post->ID );
			}
		}
	}
}
