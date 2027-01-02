<?php
/**
 * POST msh-seo/v2/content (1.6.2): MSH's one write path into WordPress.
 *
 * Upsert by MSH content id (post meta _msh_content_id), or by an explicit
 * wp_id MSH already holds. Any public post type (posts, pages, custom post
 * types), parent and template, categories and tags created when missing, a
 * featured image by media id or URL, and an SEO block: title, description,
 * focus keyword, canonical, robots, OG image and extra JSON-LD. Signed
 * requests only (MSH_SEO_Signing::verify_request).
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Content {

	const META_ID     = '_msh_content_id';
	const MAX_SCHEMA  = 10;
	const MAX_HTML    = 2000000;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route( 'msh-seo/v2', '/content', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_upsert' ),
			'permission_callback' => array( 'MSH_SEO_Signing', 'verify_request' ),
		) );
		register_rest_route( 'msh-seo/v2', '/content/(?P<id>[^/]{1,64})', array(
			'methods'             => 'DELETE',
			'callback'            => array( __CLASS__, 'rest_delete' ),
			'permission_callback' => array( 'MSH_SEO_Signing', 'verify_request' ),
		) );
	}

	private static function err( $code, $msg, $status = 400 ) {
		return new WP_Error( $code, $msg, array( 'status' => $status ) );
	}

	/** Public post types MSH may write, minus attachments. */
	public static function writable_types() {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		return array_values( $types );
	}

	/** Find the post this MSH id already wrote (any status but trash). */
	private static function find_by_msh_id( $msh_id ) {
		$q = get_posts( array(
			'post_type'        => 'any',
			'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'meta_key'         => self::META_ID,
			'meta_value'       => $msh_id,
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		) );
		return $q ? (int) $q[0] : 0;
	}

	/**
	 * Validate MSH's JSON-LD: an array of objects with @type, re-encoded so
	 * only plain data is stored. Null on anything else.
	 */
	public static function clean_schema( $schema ) {
		if ( ! is_array( $schema ) ) {
			return null;
		}
		$out = array();
		foreach ( array_slice( $schema, 0, self::MAX_SCHEMA ) as $node ) {
			if ( is_array( $node ) && isset( $node['@type'] ) && is_string( $node['@type'] ) ) {
				unset( $node['@context'] );
				$out[] = $node;
			}
		}
		return $out;
	}

	private static function term_ids( $names, $taxonomy ) {
		$ids = array();
		foreach ( array_slice( (array) $names, 0, 20 ) as $name ) {
			if ( is_int( $name ) || ctype_digit( (string) $name ) ) {
				if ( term_exists( (int) $name, $taxonomy ) ) {
					$ids[] = (int) $name;
				}
				continue;
			}
			$name = sanitize_text_field( (string) $name );
			if ( '' === $name ) {
				continue;
			}
			$term = term_exists( $name, $taxonomy );
			if ( ! $term ) {
				$term = wp_insert_term( $name, $taxonomy );
			}
			if ( ! is_wp_error( $term ) && isset( $term['term_id'] ) ) {
				$ids[] = (int) $term['term_id'];
			}
		}
		return $ids;
	}

	private static function featured_image( $post_id, $img ) {
		if ( ! is_array( $img ) ) {
			return null;
		}
		$alt = sanitize_text_field( (string) ( $img['alt'] ?? '' ) );
		if ( ! empty( $img['media_id'] ) && 'attachment' === get_post_type( (int) $img['media_id'] ) ) {
			$att = (int) $img['media_id'];
		} elseif ( ! empty( $img['url'] ) && 0 === strpos( (string) $img['url'], 'https://' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$url = esc_url_raw( (string) $img['url'] );
			$tmp = download_url( $url, 30 );
			if ( is_wp_error( $tmp ) ) {
				return null;
			}
			$att = media_handle_sideload( array( 'name' => basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ?: 'featured-image.webp', 'tmp_name' => $tmp ), $post_id, $alt );
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			if ( is_wp_error( $att ) ) {
				return null;
			}
		} else {
			return null;
		}
		set_post_thumbnail( $post_id, $att );
		if ( '' !== $alt ) {
			update_post_meta( $att, '_wp_attachment_image_alt', $alt );
		}
		return $att;
	}

	/**
	 * Sanitize article HTML for a request with no logged-in user. wp_kses_post
	 * would drop <script type="application/ld+json"> (the FAQ schema MSH puts
	 * in 650+ articles), so JSON-LD blocks are lifted out, must parse as JSON,
	 * are re-encoded with < > & escaped (no </script> breakout), and are put
	 * back after kses. Every other script is removed.
	 */
	public static function clean_html( $html ) {
		$blocks = array();
		$html   = preg_replace_callback(
			'#<script\s+type=(["\'])application/ld\+json\1\s*>(.*?)</script>#is',
			function ( $m ) use ( &$blocks ) {
				$data = json_decode( trim( $m[2] ), true );
				if ( ! is_array( $data ) ) {
					return '';
				}
				$token            = '<!--msh-ldjson-' . count( $blocks ) . '-->';
				$blocks[ $token ] = '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>';
				return $token;
			},
			(string) $html
		);
		$html = wp_kses_post( $html );
		return strtr( $html, $blocks );
	}

	/** Write (or clear, when empty) one meta value. */
	private static function set_meta( $post_id, $key, $value ) {
		if ( null === $value || '' === $value || false === $value ) {
			delete_post_meta( $post_id, $key );
		} else {
			update_post_meta( $post_id, $key, $value );
		}
	}

	private static function apply_seo( $post_id, $seo ) {
		if ( ! is_array( $seo ) ) {
			return;
		}
		if ( array_key_exists( 'title', $seo ) ) {
			self::set_meta( $post_id, '_msh_seo_title', sanitize_text_field( (string) $seo['title'] ) );
		}
		if ( array_key_exists( 'description', $seo ) ) {
			self::set_meta( $post_id, '_msh_seo_description', sanitize_text_field( (string) $seo['description'] ) );
		}
		MSH_SEO_Article_SEO::copy( $post_id, $seo );
		if ( array_key_exists( 'focus_keyword', $seo ) ) {
			self::set_meta( $post_id, '_msh_seo_focus_keyword', sanitize_text_field( (string) $seo['focus_keyword'] ) );
		}
		if ( array_key_exists( 'canonical', $seo ) ) {
			$c = esc_url_raw( (string) $seo['canonical'] );
			self::set_meta( $post_id, '_msh_seo_canonical', preg_match( '#^https?://#', $c ) ? $c : '' );
		}
		if ( isset( $seo['robots'] ) && is_array( $seo['robots'] ) ) {
			self::set_meta( $post_id, '_msh_seo_noindex', empty( $seo['robots']['index'] ) && array_key_exists( 'index', $seo['robots'] ) ? '1' : '' );
			self::set_meta( $post_id, '_msh_seo_nofollow', empty( $seo['robots']['follow'] ) && array_key_exists( 'follow', $seo['robots'] ) ? '1' : '' );
		}
		if ( array_key_exists( 'og_image', $seo ) ) {
			$o = esc_url_raw( (string) $seo['og_image'] );
			self::set_meta( $post_id, '_msh_seo_og_image', 0 === strpos( $o, 'https://' ) ? $o : '' );
		}
		if ( array_key_exists( 'schema', $seo ) ) {
			$clean = self::clean_schema( $seo['schema'] );
			self::set_meta( $post_id, '_msh_seo_schema_json', $clean ? wp_json_encode( $clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '' );
		}
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_upsert( $request ) {
		$p = $request->get_json_params();
		if ( ! is_array( $p ) ) {
			return self::err( 'msh_bad_json', 'JSON body required.' );
		}
		$msh_id = isset( $p['msh_id'] ) ? sanitize_text_field( (string) $p['msh_id'] ) : '';
		if ( '' === $msh_id || strlen( $msh_id ) > 64 ) {
			return self::err( 'msh_no_id', 'msh_id is required (64 chars max).' );
		}
		$type = isset( $p['post_type'] ) ? sanitize_key( (string) $p['post_type'] ) : 'post';
		if ( ! in_array( $type, self::writable_types(), true ) ) {
			return self::err( 'msh_bad_type', 'post_type is not a public post type on this site.' );
		}
		$status = isset( $p['status'] ) ? (string) $p['status'] : 'publish';
		if ( ! in_array( $status, array( 'publish', 'draft', 'pending', 'private' ), true ) ) {
			return self::err( 'msh_bad_status', 'status must be publish, draft, pending or private.' );
		}
		$html = (string) ( $p['html'] ?? '' );
		if ( strlen( $html ) > self::MAX_HTML ) {
			return self::err( 'msh_too_big', 'html is larger than 2 MB.', 413 );
		}

		// Which post: the one MSH already wrote for this id, else the wp_id MSH
		// holds (adopted only if no other MSH id owns it), else a new one.
		$post_id = self::find_by_msh_id( $msh_id );
		if ( ! $post_id && ! empty( $p['wp_id'] ) ) {
			$cand = get_post( (int) $p['wp_id'] );
			if ( $cand && 'trash' !== $cand->post_status && in_array( $cand->post_type, self::writable_types(), true ) ) {
				$owner = get_post_meta( $cand->ID, self::META_ID, true );
				if ( '' !== $owner && $owner !== $msh_id ) {
					return self::err( 'msh_owned', 'That post belongs to another MSH article.', 409 );
				}
				$post_id = (int) $cand->ID;
			}
		}
		if ( $post_id && get_post_type( $post_id ) !== $type ) {
			return self::err( 'msh_type_change', 'The existing post has a different post_type.', 409 );
		}

		$data = array(
			'post_type'   => $type,
			'post_status' => $status,
		);
		if ( isset( $p['title'] ) ) {
			$data['post_title'] = sanitize_text_field( (string) $p['title'] );
		}
		if ( isset( $p['html'] ) ) {
			$data['post_content'] = self::clean_html( $html );
		}
		if ( isset( $p['excerpt'] ) ) {
			$data['post_excerpt'] = sanitize_text_field( (string) $p['excerpt'] );
		}
		if ( ! empty( $p['slug'] ) ) {
			$data['post_name'] = sanitize_title( (string) $p['slug'] );
		}
		if ( isset( $p['parent'] ) && is_post_type_hierarchical( $type ) ) {
			$parent = (int) $p['parent'];
			if ( 0 === $parent || ( get_post_type( $parent ) === $type && $parent !== $post_id ) ) {
				$data['post_parent'] = $parent;
			}
		}
		if ( ! empty( $p['author'] ) && user_can( (int) $p['author'], 'edit_posts' ) ) {
			$data['post_author'] = (int) $p['author'];
		}
		if ( ! $post_id && empty( $data['post_title'] ) ) {
			return self::err( 'msh_no_title', 'title is required for a new post.' );
		}

		$result = MSH_SEO_Hand_Edit::machine( function () use ( $post_id, $data, $p, $type, $msh_id ) {
			// Content was sanitized by clean_html(); kses would strip the JSON-LD again.
			$kses = has_filter( 'content_save_pre', 'wp_filter_post_kses' );
			if ( $kses ) {
				kses_remove_filters();
			}
			try {
				if ( $post_id ) {
					$data['ID'] = $post_id;
					$id         = wp_update_post( wp_slash( $data ), true );
				} else {
					$id = wp_insert_post( wp_slash( $data ), true );
				}
			} finally {
				if ( $kses ) {
					kses_init_filters();
				}
			}
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			update_post_meta( $id, self::META_ID, $msh_id );

			if ( isset( $p['template'] ) ) {
				$tpl       = sanitize_text_field( (string) $p['template'] );
				$templates = wp_get_theme()->get_page_templates( null, $type );
				if ( '' === $tpl || 'default' === $tpl || isset( $templates[ $tpl ] ) ) {
					update_post_meta( $id, '_wp_page_template', '' === $tpl ? 'default' : $tpl );
				}
			}
			if ( isset( $p['categories'] ) && is_object_in_taxonomy( $type, 'category' ) ) {
				wp_set_post_terms( $id, self::term_ids( $p['categories'], 'category' ), 'category' );
			}
			if ( isset( $p['tags'] ) && is_object_in_taxonomy( $type, 'post_tag' ) ) {
				wp_set_post_terms( $id, self::term_ids( $p['tags'], 'post_tag' ), 'post_tag' );
			}
			$media = isset( $p['featured_image'] ) ? self::featured_image( $id, $p['featured_image'] ) : null;
			self::apply_seo( $id, $p['seo'] ?? null );
			return array( 'id' => (int) $id, 'media' => $media );
		} );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$post = get_post( $result['id'] );
		$hash = hash( 'sha256', $post->post_title . "\n" . $post->post_content . "\n" . (string) get_post_meta( $post->ID, '_msh_seo_title', true ) . "\n" . (string) get_post_meta( $post->ID, '_msh_seo_description', true ) );

		return rest_ensure_response( array(
			'post_id'           => $post->ID,
			'post_type'         => $post->post_type,
			'status'            => $post->post_status,
			'permalink'         => get_permalink( $post ),
			'featured_media_id' => $result['media'],
			'content_hash'      => $hash,
			'action'            => $post_id ? 'updated' : 'created',
		) );
	}

	/** Find the post for an MSH id in any status, trash included. */
	private static function find_any_status( $msh_id ) {
		$q = get_posts( array(
			'post_type'        => 'any',
			'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
			'meta_key'         => self::META_ID,
			'meta_value'       => $msh_id,
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		) );
		return $q ? (int) $q[0] : 0;
	}

	/**
	 * DELETE msh-seo/v2/content/{id} (1.6.4). {id} is the MSH content id.
	 *
	 * Body or query: mode = draft | trash | redirect. redirect also needs target; it writes the 301 from the post's
	 * permalink path to target, trashes the post and announces the old URL to IndexNow, in that order, so the address
	 * never answers 404 in between. Idempotent: an unknown id is 404, a post already in the requested state is 200 with
	 * already:true.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_delete( $request ) {
		$msh_id = sanitize_text_field( (string) $request['id'] );
		$p      = $request->get_json_params();
		$p      = is_array( $p ) ? $p : array();
		// Only the signed JSON body counts: the signature does not cover the query string.
		$mode   = (string) ( $p['mode'] ?? '' );
		$target = (string) ( $p['target'] ?? '' );
		if ( ! in_array( $mode, array( 'draft', 'trash', 'redirect' ), true ) ) {
			return self::err( 'msh_bad_mode', 'mode must be draft, trash or redirect.' );
		}
		if ( 'redirect' === $mode ) {
			list( , , $terr ) = MSH_SEO_Redirect_Rules::clean_to( $target, (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( $terr ) {
				return self::err( 'msh_bad_target', 'redirect mode needs a valid target (' . $terr . ').' );
			}
		}
		$post_id = '' === $msh_id ? 0 : self::find_any_status( $msh_id );
		if ( ! $post_id ) {
			return new WP_REST_Response( array( 'code' => 'msh_unknown_id', 'message' => 'No post carries that MSH content id.', 'data' => array( 'status' => 404 ) ), 404 );
		}
		$post   = get_post( $post_id );
		$status = $post->post_status;

		if ( 'draft' === $mode ) {
			if ( 'draft' === $status ) {
				return rest_ensure_response( array( 'post_id' => $post_id, 'mode' => 'draft', 'already' => true, 'status' => 'draft' ) );
			}
			if ( 'trash' === $status ) {
				return self::err( 'msh_trashed', 'The post is in the trash; it cannot be moved to draft here.', 409 );
			}
			$old_url = get_permalink( $post );
			MSH_SEO_Hand_Edit::machine( function () use ( $post_id ) {
				wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
			} );
			return rest_ensure_response( array( 'post_id' => $post_id, 'mode' => 'draft', 'already' => false, 'status' => 'draft', 'old_url' => $old_url ) );
		}

		// The address the post had while live.
		$live              = clone $post;
		$live->post_status = 'publish';
		if ( 'trash' === $status ) {
			$desired        = get_post_meta( $post_id, '_wp_desired_post_slug', true );
			$live->post_name = $desired ? $desired : preg_replace( '/__trashed(?:-\d+)?$/', '', (string) $post->post_name );
		}
		$old_url = get_permalink( $live );
		$path    = (string) wp_parse_url( $old_url, PHP_URL_PATH );

		$redirect = null;
		if ( 'redirect' === $mode ) {
			if ( '' === $path || '/' === $path ) {
				return self::err( 'msh_no_path', 'This post is the site root and cannot be redirected away.', 409 );
			}
			$redirect = MSH_SEO_Redirect_API::apply( array( array( 'from' => $path, 'to' => $target, 'code' => 301 ) ) );
			if ( is_wp_error( $redirect ) ) {
				return $redirect;
			}
			if ( ! empty( $redirect['rejections'] ) ) {
				return self::err( 'msh_redirect_rejected', 'Redirect refused: ' . $redirect['rejections'][0]['reason'] . '. The post was not changed.', 422 );
			}
		}

		$already = ( 'trash' === $status );
		if ( ! $already ) {
			MSH_SEO_Hand_Edit::machine( function () use ( $post_id ) {
				wp_trash_post( $post_id );
			} );
			$after = get_post_status( $post_id );
			if ( false !== $after && 'trash' !== $after ) { // false: EMPTY_TRASH_DAYS is 0 and WordPress deleted it outright.
				return self::err( 'msh_trash_failed', 'WordPress did not trash the post.', 500 );
			}
		}
		$out = array(
			'post_id' => $post_id,
			'mode'    => $mode,
			'already' => $already && ( 'redirect' !== $mode || ( $redirect && 0 === (int) $redirect['applied'] ) ),
			'status'  => 'trash',
			'old_url' => $old_url,
		);
		if ( 'redirect' === $mode ) {
			$out['redirect'] = array( 'from' => $path, 'to' => $target, 'code' => 301 );
		}
		return rest_ensure_response( $out );
	}
}
