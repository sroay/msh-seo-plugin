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
	/** What was there before is put back as it was, however long. Only something that is no title or description at all is refused. */
	const MAX_OLD_CHARS = 5000;
	/** Marks a description its owner approved, so MSH_SEO_Meta_Tags does not take it for garbled text. */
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

	/** Words that were on the site before and go back: exactly as they were, a plugin's variables and all. */
	public static function as_it_was( $value ) {
		return is_string( $value ) && mb_strlen( $value ) <= self::MAX_OLD_CHARS ? $value : null;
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

	public static function rest_list() {
		$fields = self::fields_for( MSH_SEO_Conflicts::detected() );
		$posts  = get_posts( array(
			'post_type'        => 'page',
			'post_status'      => 'publish',
			'has_password'     => false,
			'posts_per_page'   => self::MAX_PAGES,
			'orderby'          => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
			'suppress_filters' => true,
		) );
		$pages  = array();
		foreach ( $posts as $post ) {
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
			'site_name'  => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'pages'      => $pages,
		) );
	}

	/**
	 * Body: { title?, description?, expect: { title?, description? }, restore? }. An empty string removes what was saved.
	 * `expect` is what MSH saw saved before: when somebody changed it since, nothing is written. Words that are saved already
	 * are not a change: MSH asks again when it never got the answer.
	 * `restore`: these are the old words, put them back exactly as they were, also on a page that was taken offline since.
	 */
	public static function rest_save( $request ) {
		$body   = $request->get_json_params();
		$post   = get_post( (int) $request['id'] );
		$fields = self::fields_for( MSH_SEO_Conflicts::detected() );
		$restore = is_array( $body ) && ! empty( $body['restore'] );
		$public  = $post && 'publish' === $post->post_status && '' === $post->post_password;
		if ( ! $post || 'page' !== $post->post_type || ( ! $public && ! $restore ) ) {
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

		$print = self::fingerprint( $post );
		MSH_SEO_Hand_Edit::machine( function () use ( $post, $write, $restore ) {
			foreach ( $write as $key => $value ) {
				if ( '' === $value ) {
					delete_post_meta( $post->ID, $key );
				} else {
					update_post_meta( $post->ID, $key, wp_slash( $value ) );
				}
				if ( '_msh_seo_description' === $key ) {
					if ( $restore || '' === $value ) {
						delete_post_meta( $post->ID, self::APPROVED );
					} else {
						update_post_meta( $post->ID, self::APPROVED, md5( $value ) );
					}
				}
			}
		} );
		self::forget_cached_copy( $post );

		return rest_ensure_response( array(
			'id'             => $post->ID,
			'seo_plugin'     => $fields[0],
			'before'         => $before,
			'after'          => self::saved( $post->ID, $fields ),
			'page_untouched' => self::fingerprint( get_post( $post->ID ) ) === $print,
		) );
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
