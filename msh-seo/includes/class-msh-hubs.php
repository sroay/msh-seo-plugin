<?php
/**
 * Topic hubs: one page per main topic that lists its articles, and links between those articles.
 *
 *   POST msh-seo/v2/hubs/look   { urls, slugs }                   what is here; changes nothing
 *   PUT  msh-seo/v2/hubs/main   { run, page?, topics?, posts?, merges? }   the whole hub, in one go
 *   POST msh-seo/v2/hubs/undo   { run }                           back to how it was before that run
 *   POST msh-seo/v2/hubs/menu   { menu_id }                       adds the hub to a classic menu; 0 takes it out
 *
 * The text of an article is never changed. Links and the redirects of merged articles are kept in ONE option and added when
 * a visitor opens the page, so sending the same hub twice adds nothing twice, and undo or switching the plugin off leaves
 * every article as its author wrote it. A merged article stays published in WordPress: nothing can be lost.
 *
 * The hub page carries META_KEY. A page without it is somebody else's and is never written. A hub page a person has edited
 * is not overwritten either.
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Hubs {

	const OPTION    = 'msh_seo_hub';
	const BEFORE    = 'msh_seo_hub_before';
	const META_KEY  = '_msh_hub';
	const META_HASH = '_msh_hub_hash';
	const META_SITE = '_msh_hub_site';
	const META_NEXT = '_msh_hub_next';
	const KEEP      = 10;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'the_content', array( __CLASS__, 'add_links' ), 99 );
		// Before the redirect rules (9) and WordPress's own (10), so an old address takes one step.
		add_action( 'template_redirect', array( __CLASS__, 'forward_merged' ), 8 );
		add_action( 'pre_get_posts', array( __CLASS__, 'leave_out_merged' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'leave_out_of_sitemap' ) );
		add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', array( __CLASS__, 'add_merged_ids' ) );
		add_filter( 'aioseo_sitemap_exclude_posts', array( __CLASS__, 'add_merged_ids' ) );
		add_filter( 'rank_math/sitemap/entry', array( __CLASS__, 'leave_out_entry' ), 10, 3 );
	}

	public static function register_routes() {
		foreach ( array(
			'look' => array( 'POST', 'rest_look' ),
			'main' => array( 'PUT', 'rest_put' ),
			'undo' => array( 'POST', 'rest_undo' ),
			'menu' => array( 'POST', 'rest_menu' ),
		) as $path => $r ) {
			register_rest_route(
				'msh-seo/v2',
				'/hubs/' . $path,
				array(
					'methods'             => $r[0],
					'callback'            => array( __CLASS__, $r[1] ),
					'permission_callback' => array( 'MSH_SEO_Signing', 'verify_request' ),
				)
			);
		}
	}

	/* ---- What is stored ---- */

	/** @return array { run, site, page_id, title, topics{name:page id}, posts{id:[topic,[ids]]}, merges{old id:new id}, paths{old path:old id}, menu } or empty. */
	public static function state() {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	private static function merges() {
		$s = self::state();
		return isset( $s['merges'] ) && is_array( $s['merges'] ) ? $s['merges'] : array();
	}

	private static function is_public( $id ) {
		return $id > 0 && 'publish' === get_post_status( $id ) && '' === (string) get_post_field( 'post_password', $id );
	}

	private static function page_hash( $post ) {
		return md5( $post->post_title . "\n" . $post->post_content );
	}

	/** The hub page MSH made, in any state but the bin. */
	private static function own_page() {
		$found = get_posts(
			array(
				'post_type'        => 'page',
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'meta_key'         => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- asked only when MSH publishes.
				'numberposts'      => 1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			)
		);
		return $found ? $found[0] : null;
	}

	private static function is_edited( $post ) {
		// Or as we were about to save it, when WordPress was stopped before it could write down the rest.
		return ! in_array( self::page_hash( $post ), array( (string) get_post_meta( $post->ID, self::META_HASH, true ), (string) get_post_meta( $post->ID, self::META_NEXT, true ) ), true );
	}

	/** One WordPress, two websites in MSH: the hub belongs to the one that made it. */
	private static function is_other_site( $site, $own ) {
		$s  = self::state();
		$is = ! empty( $s['site'] ) ? $s['site'] : ( $own && 'publish' === $own->post_status ? (string) get_post_meta( $own->ID, self::META_SITE, true ) : '' );
		return '' !== $is && $is !== $site;
	}

	private static function site_in( $b ) {
		return isset( $b['site'] ) && is_string( $b['site'] ) && preg_match( '/^[A-Za-z0-9-]{8,64}$/', $b['site'] ) ? $b['site'] : '';
	}

	private static function plain( $s ) {
		return html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES, 'UTF-8' );
	}

	/* ---- Looking ---- */

	/** Who has an address already: null when it is free. */
	private static function holder_of( $slug, $own_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an exact look at every post type at once.
		$id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND ID <> %d AND post_parent = 0 AND post_type NOT IN ('revision','nav_menu_item') AND post_status <> 'trash' LIMIT 1",
				$slug,
				(int) $own_id
			)
		);
		return $id ? self::plain( get_the_title( $id ) ) : null;
	}

	public static function rest_look( $request ) {
		$b     = (array) $request->get_json_params();
		$own   = self::own_page();
		$s     = self::state();
		$pages = array();
		foreach ( array_slice( (array) ( isset( $b['urls'] ) ? $b['urls'] : array() ), 0, 1000 ) as $url ) {
			$id = is_string( $url ) ? url_to_postid( $url ) : 0;
			if ( ! $id ) {
				$pages[ (string) $url ] = array( 'problem' => 'not_found' );
			} elseif ( isset( $s['merges'][ $id ] ) ) {
				$pages[ $url ] = array( 'problem' => 'merged' );
			} elseif ( ! self::is_public( $id ) ) {
				$pages[ $url ] = array( 'problem' => 'not_public' );
			} else {
				$pages[ $url ] = array(
					'id'    => $id,
					'url'   => get_permalink( $id ),
					'title' => self::plain( get_the_title( $id ) ),
				);
			}
		}
		$slug  = '';
		$taken = array();
		foreach ( array_slice( (array) ( isset( $b['slugs'] ) ? $b['slugs'] : array() ), 0, 5 ) as $try ) {
			$try = sanitize_title( (string) $try );
			if ( '' === $try ) {
				continue;
			}
			$who = self::holder_of( $try, $own ? $own->ID : 0 );
			if ( null === $who && self::rule_on( self::page_address( $try ) ) ) {
				$who = __( 'a redirect', 'msh-seo' );
			}
			if ( null === $who ) {
				$slug = $try;
				break;
			}
			$taken[] = array( 'slug' => $try, 'by' => $who );
		}
		$menus = array();
		if ( ! ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) ) {
			$at = array_flip( array_filter( (array) get_nav_menu_locations() ) );
			foreach ( wp_get_nav_menus() as $m ) {
				if ( isset( $at[ $m->term_id ] ) ) {
					$menus[] = array( 'id' => (int) $m->term_id, 'name' => $m->name );
				}
			}
		}
		return rest_ensure_response(
			array(
				'pages'     => $pages,
				'slug'      => $slug,
				'taken'     => $taken,
				'home'      => home_url( '/' ),
				'new_url'   => '' !== $slug ? self::page_address( $slug ) : '',
				// Hub links somebody put on this site by hand. Two sets of them would be double.
				'by_hand'   => function_exists( 'tbs_hubs_map' ),
				'other_site' => self::is_other_site( self::site_in( $b ), $own ),
				'plain'     => '' === self::page_address( 'x' ),
				'menus'     => $menus,
				'menu'      => isset( $s['menu'][0] ) ? (int) $s['menu'][0] : 0,
				'run'       => isset( $s['run'] ) ? $s['run'] : '',
				'hub'       => $own ? array(
					'id'     => $own->ID,
					// Of a draft, WordPress would say ?page_id=12.
					'url'    => 'publish' === $own->post_status ? get_permalink( $own ) : self::page_address( $own->post_name ),
					'slug'   => $own->post_name,
					'live'   => 'publish' === $own->post_status,
					'edited' => self::is_edited( $own ),
				) : null,
			)
		);
	}

	private static function page_address( $slug ) {
		global $wp_rewrite;
		$form = $wp_rewrite->get_page_permastruct();
		return $form ? home_url( user_trailingslashit( str_replace( '%pagename%', $slug, $form ), 'page' ) ) : '';
	}

	/* ---- Writing ---- */

	private static function no( $code, $message, $status = 409 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** Only ids of pages a visitor can open. Anything else would be a link to nothing. */
	private static function clean_links( $b, $s, &$bad ) {
		$topics = array();
		foreach ( (array) ( isset( $b['topics'] ) ? $b['topics'] : array() ) as $name => $page ) {
			$topics[ sanitize_text_field( (string) $name ) ] = (int) $page;
		}
		$posts = array();
		foreach ( (array) ( isset( $b['posts'] ) ? $b['posts'] : array() ) as $id => $v ) {
			$id    = (int) $id;
			$topic = sanitize_text_field( (string) ( isset( $v[0] ) ? $v[0] : '' ) );
			if ( ! self::is_public( $id ) || ! isset( $topics[ $topic ] ) || ( isset( $s['page_id'] ) && $id === (int) $s['page_id'] ) ) {
				$bad[] = $id;
				continue;
			}
			$posts[ $id ] = array( $topic, array_values( array_diff( array_unique( array_map( 'intval', (array) ( isset( $v[1] ) ? $v[1] : array() ) ) ), array( $id, 0 ) ) ) );
		}
		return array( $topics, $posts );
	}

	/**
	 * Old article id => the one that stays, each in one step. A pair that would go round in a circle is refused.
	 *
	 * @return array|WP_Error
	 */
	public static function resolve_merges( $pairs ) {
		$out = array();
		foreach ( $pairs as $from => $to ) {
			$from = (int) $from;
			$to   = (int) $to;
			$seen = array( $from => true );
			while ( isset( $pairs[ $to ] ) && ! isset( $seen[ $to ] ) ) {
				$seen[ $to ] = true;
				$to          = (int) $pairs[ $to ];
			}
			if ( isset( $seen[ $to ] ) ) {
				return self::no( 'msh_hub_loop', 'These articles point at each other.' );
			}
			$out[ $from ] = $to;
		}
		return $out;
	}

	/** A redirect rule on an address, as written or without the folder WordPress is in. */
	private static function rule_on( $url ) {
		global $wpdb;
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$try  = array( $path, rtrim( $path, '/' ) );
		if ( '' !== $home && 0 === strpos( $path, $home . '/' ) ) {
			$try[] = substr( $path, strlen( $home ) );
			$try[] = rtrim( substr( $path, strlen( $home ) ), '/' );
		}
		$try = array_pad( array_values( array_filter( array_unique( $try ) ) ), 4, '-' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source_url IN ( %s, %s, %s, %s ) LIMIT 1', $wpdb->prefix . 'msh_seo_redirects', $try[0], $try[1], $try[2], $try[3] ) );
	}

	public static function rest_put( $request ) {
		$b   = (array) $request->get_json_params();
		$run = isset( $b['run'] ) ? (string) $b['run'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9-]{8,64}$/', $run ) ) {
			return self::no( 'msh_hub_bad', 'A run id is needed.', 400 );
		}
		if ( function_exists( 'tbs_hubs_map' ) ) {
			return self::no( 'msh_hub_by_hand', 'This website has hub links somebody added by hand.' );
		}
		$site = self::site_in( $b );
		$old  = self::state();
		$own  = self::own_page();
		$next = $old;
		if ( '' === $site || self::is_other_site( $site, $own ) ) {
			return self::no( 'msh_hub_other', 'This WordPress has a hub from another website in MSH.' );
		}
		if ( '' === self::page_address( 'x' ) ) {
			return self::no( 'msh_hub_plain', 'Choose readable addresses in WordPress first, under Settings, Permalinks.' );
		}
		$bad  = array();

		// Everything is checked before anything is written.
		if ( isset( $b['page'] ) ) {
			$p     = (array) $b['page'];
			$title = sanitize_text_field( (string) ( isset( $p['title'] ) ? $p['title'] : '' ) );
			$html  = wp_kses_post( (string) ( isset( $p['html'] ) ? $p['html'] : '' ) );
			$slug  = sanitize_title( (string) ( isset( $p['slug'] ) ? $p['slug'] : '' ) );
			if ( '' === $title || '' === trim( $html ) || '' === $slug ) {
				return self::no( 'msh_hub_bad', 'The hub page needs a title, text and an address.', 400 );
			}
			if ( $own && self::is_edited( $own ) ) {
				return self::no( 'msh_hub_edited', 'Somebody edited the hub page in WordPress. Their text was kept.' );
			}
			if ( ! $own && null !== self::holder_of( $slug, 0 ) ) {
				return self::no( 'msh_hub_taken', 'Another page has this address.' );
			}
		} elseif ( ! $own ) {
			return self::no( 'msh_hub_none', 'There is no hub page yet.' );
		}
		if ( isset( $b['posts'] ) ) {
			list( $next['topics'], $next['posts'] ) = self::clean_links( $b, $own ? array( 'page_id' => $own->ID ) : array(), $bad );
			if ( $bad ) {
				return self::no( 'msh_hub_gone', 'These pages are not public any more: ' . implode( ', ', $bad ) );
			}
		}
		if ( isset( $b['merges'] ) ) {
			$pairs = self::merges();
			$new   = array();
			foreach ( (array) $b['merges'] as $from => $to ) {
				$new[ (int) $from ]   = (int) $to;
				$pairs[ (int) $from ] = (int) $to;
			}
			$pairs = self::resolve_merges( $pairs );
			if ( is_wp_error( $pairs ) ) {
				return $pairs;
			}
			// Only the new ones: an old article that was deleted since is no reason to stop.
			foreach ( $new as $from => $unused ) {
				$to = $pairs[ $from ];
				if ( ! self::is_public( $from ) || ! self::is_public( $to ) || ( $own && $from === $own->ID ) ) {
					return self::no( 'msh_hub_gone', 'One of the two articles is not public any more: ' . $from . ', ' . $to );
				}
				if ( self::rule_on( get_permalink( $to ) ) || self::rule_on( get_permalink( $from ) ) ) {
					return self::no( 'msh_hub_rule', 'A redirect is set up already for one of these two addresses: ' . get_permalink( $from ) . ', ' . get_permalink( $to ) );
				}
				// For when the old article is deleted one day: its address still has visitors.
				$next['paths'][ self::address_key( get_permalink( $from ) ) ] = $from;
			}
			$next['merges'] = $pairs;
		}

		// How it was, kept before the first change. The same run sent twice keeps the first picture.
		$stack = get_option( self::BEFORE, array() );
		$stack = is_array( $stack ) ? $stack : array();
		$last  = end( $stack );
		if ( ! $last || $last['run'] !== $run ) {
			$stack[] = array(
				'run'   => $run,
				'state' => $old,
				'page'  => $own ? array(
					'status'  => $own->post_status,
					'title'   => $own->post_title,
					'content' => $own->post_content,
					'seo'     => array( (string) get_post_meta( $own->ID, '_msh_seo_title', true ), (string) get_post_meta( $own->ID, '_msh_seo_description', true ) ),
				) : null,
			);
			update_option( self::BEFORE, array_slice( $stack, -self::KEEP ), false );
		}

		if ( isset( $b['page'] ) ) {
			$id = self::write_page(
				$own ? $own->ID : 0,
				array( 'post_title' => $title, 'post_content' => $html, 'post_status' => 'publish' ) + ( $own ? array() : array( 'post_name' => $slug ) ),
				array( (string) ( isset( $p['seo_title'] ) ? $p['seo_title'] : '' ), (string) ( isset( $p['seo_description'] ) ? $p['seo_description'] : '' ) )
			);
			if ( is_wp_error( $id ) ) {
				return self::no( 'msh_hub_write', 'WordPress did not save the hub page: ' . $id->get_error_message(), 500 );
			}
			update_post_meta( $id, self::META_SITE, $site );
			$next['page_id'] = $id;
			$next['title']   = $title;
		}
		$next['run']  = $run;
		$next['site'] = $site;
		update_option( self::OPTION, $next );
		self::forget_cached_copies();
		return rest_ensure_response( self::report() );
	}

	private static function write_page( $id, $fields, $seo ) {
		return MSH_SEO_Hand_Edit::machine(
			function () use ( $id, $fields, $seo ) {
				$fields += array( 'post_type' => 'page', 'comment_status' => 'closed', 'ping_status' => 'closed' );
				$next    = md5( $fields['post_title'] . "\n" . $fields['post_content'] );
				if ( $id ) {
					$fields['ID'] = $id;
					update_post_meta( $id, self::META_NEXT, $next );
				} else {
					$fields['meta_input'] = array( self::META_KEY => 'main', self::META_NEXT => $next );
				}
				$id = $id ? wp_update_post( wp_slash( $fields ), true ) : wp_insert_post( wp_slash( $fields ), true );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				foreach ( array( '_msh_seo_title', '_msh_seo_description' ) as $i => $key ) {
					if ( '' === $seo[ $i ] ) {
						delete_post_meta( $id, $key );
					} else {
						update_post_meta( $id, $key, wp_slash( sanitize_text_field( $seo[ $i ] ) ) );
					}
				}
				// Read back: what WordPress kept, not what was sent.
				clean_post_cache( $id );
				update_post_meta( $id, self::META_HASH, self::page_hash( get_post( $id ) ) );
				delete_post_meta( $id, self::META_NEXT );
				return $id;
			}
		);
	}

	private static function report() {
		$s = self::state();
		return array(
			'ok'     => true,
			'run'    => isset( $s['run'] ) ? $s['run'] : '',
			'hub'    => ! empty( $s['page_id'] ) ? array( 'id' => (int) $s['page_id'], 'url' => get_permalink( (int) $s['page_id'] ) ) : null,
			'posts'  => isset( $s['posts'] ) ? count( $s['posts'] ) : 0,
			'merges' => count( self::merges() ),
		);
	}

	/**
	 * How it was before this run is not kept any more: only the last changes are. Merges are taken out one by one, and of a hub
	 * the whole of it comes off, because there is nothing to put in its place. Null when there is nothing of this run left.
	 */
	private static function undo_unkept( $run, $merges, $none_kept ) {
		$now = self::state();
		if ( $merges ) {
			$gone = array();
			$did  = false;
			foreach ( $merges as $from ) {
				if ( ! isset( $now['merges'][ $from ] ) ) {
					continue;
				}
				$was = get_post_status( $from );
				if ( ! $was || 'trash' === $was ) {
					$gone[] = $from;
					continue;
				}
				unset( $now['merges'][ $from ] );
				$now['paths'] = array_diff( isset( $now['paths'] ) ? $now['paths'] : array(), array( $from ) );
				$did          = true;
			}
			if ( $did ) {
				$now['run'] = '';
				update_option( self::OPTION, $now );
				self::forget_cached_copies();
			}
			return rest_ensure_response( array( 'gone' => $gone ) + self::report() );
		}
		$is = isset( $now['run'] ) ? $now['run'] : '';
		if ( empty( $now['page_id'] ) || ( $is !== $run && ! ( '' === $is && $none_kept ) ) ) {
			return null;
		}
		self::drop_menu_item( $now );
		$left = array_intersect_key( $now, array( 'merges' => 1, 'paths' => 1, 'site' => 1 ) );
		if ( empty( $left['merges'] ) ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $left );
		}
		$own    = self::own_page();
		$edited = $own && self::is_edited( $own );
		if ( $own ) {
			wp_update_post( array( 'ID' => $own->ID, 'post_status' => 'draft' ) );
		}
		self::forget_cached_copies();
		return rest_ensure_response( array( 'off' => true, 'edited_page_kept' => $edited, 'page_hidden' => $edited ) + self::report() );
	}

	/** Back to before one run, the newest. Sent again, or for a run that never arrived, it changes nothing. */
	public static function rest_undo( $request ) {
		$b     = (array) $request->get_json_params();
		$run   = isset( $b['run'] ) ? (string) $b['run'] : '';
		$stack = get_option( self::BEFORE, array() );
		$stack = is_array( $stack ) ? $stack : array();
		$last  = end( $stack );
		if ( ! $last || $last['run'] !== $run ) {
			foreach ( $stack as $entry ) {
				if ( $entry['run'] === $run ) {
					return self::no( 'msh_hub_newer', 'Something newer was published after this. Take that back first.' );
				}
			}
			if ( self::is_other_site( self::site_in( $b ), self::own_page() ) ) {
				return self::no( 'msh_hub_other', 'This WordPress has a hub from another website in MSH.' );
			}
			$old = self::undo_unkept( $run, isset( $b['merges'] ) ? array_map( 'intval', (array) $b['merges'] ) : array(), ! $stack );
			if ( $old ) {
				return $old;
			}
			$left = array();
			foreach ( array_keys( self::merges() ) as $from ) {
				$was = get_post_status( $from );
				if ( ! $was || 'trash' === $was ) {
					$left[] = (int) $from;
				}
			}
			return rest_ensure_response( array( 'already' => true, 'gone' => $left ) + self::report() );
		}
		$now    = self::state();
		if ( self::is_other_site( self::site_in( $b ), self::own_page() ) ) {
			return self::no( 'msh_hub_other', 'This WordPress has a hub from another website in MSH.' );
		}
		$hidden = false;
		$own    = self::own_page();
		$kept   = false;
		$before = is_array( $last['state'] ) ? $last['state'] : array();
		// The menu is not part of a run. Without a hub it has nothing to point at.
		if ( isset( $now['menu'] ) ) {
			if ( empty( $before['page_id'] ) ) {
				self::drop_menu_item( $now );
			} else {
				$before['menu'] = $now['menu'];
			}
		}
		// A merged article that was deleted since cannot come back. Its address keeps leading to the one that stayed.
		$gone = array();
		foreach ( isset( $now['merges'] ) ? $now['merges'] : array() as $from => $to ) {
			$was = get_post_status( $from );
			if ( ! isset( $before['merges'][ $from ] ) && ( ! $was || 'trash' === $was ) ) {
				$gone[]                    = (int) $from;
				$before['merges'][ $from ] = $to;
				$before['paths']           = array_merge( isset( $before['paths'] ) ? $before['paths'] : array(), array_filter( isset( $now['paths'] ) ? $now['paths'] : array(), function ( $id ) use ( $from ) { return (int) $id === (int) $from; } ) );
			}
		}
		if ( $before ) {
			update_option( self::OPTION, $before );
		} else {
			delete_option( self::OPTION );
		}
		if ( $own ) {
			if ( self::is_edited( $own ) ) {
				// A person wrote in it since. Their words stay; a page that was not there before still comes off the website.
				$kept = true;
				if ( ! $last['page'] || 'publish' !== $last['page']['status'] ) {
					$hidden = true;
					wp_update_post( array( 'ID' => $own->ID, 'post_status' => 'draft' ) );
				}
			} elseif ( $last['page'] ) {
				// A page somebody hid in the meantime stays hidden.
				$r = self::write_page( $own->ID, array( 'post_title' => $last['page']['title'], 'post_content' => $last['page']['content'], 'post_status' => 'publish' === $own->post_status ? $last['page']['status'] : $own->post_status ), $last['page']['seo'] );
				if ( is_wp_error( $r ) ) {
					return self::no( 'msh_hub_write', 'WordPress did not save the hub page: ' . $r->get_error_message(), 500 );
				}
			} else {
				wp_update_post( array( 'ID' => $own->ID, 'post_status' => 'draft' ) );
			}
		}
		array_pop( $stack );
		update_option( self::BEFORE, $stack, false );
		self::forget_cached_copies();
		return rest_ensure_response( array( 'edited_page_kept' => $kept, 'page_hidden' => $hidden, 'gone' => $gone ) + self::report() );
	}

	/* ---- Menu ---- */

	private static function drop_menu_item( $s ) {
		// Only the item this plugin made, and only while it still points at the hub.
		if ( ! empty( $s['menu'][1] ) && ! empty( $s['page_id'] ) && (int) get_post_meta( (int) $s['menu'][1], '_menu_item_object_id', true ) === (int) $s['page_id'] ) {
			wp_delete_post( (int) $s['menu'][1], true );
		}
	}

	public static function rest_menu( $request ) {
		$b    = (array) $request->get_json_params();
		$menu = (int) ( isset( $b['menu_id'] ) ? $b['menu_id'] : 0 );
		$s    = self::state();
		if ( empty( $s['page_id'] ) || ! self::is_public( (int) $s['page_id'] ) ) {
			return self::no( 'msh_hub_none', 'The hub page is not on the website.' );
		}
		if ( $menu && ! is_nav_menu( $menu ) ) {
			return self::no( 'msh_hub_menu', 'This menu is not there any more.' );
		}
		if ( $menu ) {
			foreach ( (array) wp_get_nav_menu_items( $menu ) as $item ) {
				if ( is_object( $item ) && (int) $item->object_id === (int) $s['page_id'] && 'page' === $item->object ) {
					return rest_ensure_response( array( 'already' => true, 'menu' => $menu ) );
				}
			}
		}
		self::drop_menu_item( $s );
		unset( $s['menu'] );
		if ( $menu ) {
			$item = wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-object-id' => (int) $s['page_id'],
					'menu-item-object'    => 'page',
					'menu-item-type'      => 'post_type',
					'menu-item-title'     => isset( $s['title'] ) ? wp_slash( preg_replace( '/:.*$/', '', $s['title'] ) ) : '',
					'menu-item-status'    => 'publish',
				)
			);
			if ( is_wp_error( $item ) ) {
				return self::no( 'msh_hub_menu', $item->get_error_message(), 500 );
			}
			$s['menu'] = array( $menu, (int) $item );
		}
		update_option( self::OPTION, $s );
		self::forget_cached_copies();
		return rest_ensure_response( array( 'menu' => $menu ) );
	}

	/* ---- What a visitor sees ---- */

	/** @param string $words What the link says; the article's own title when left out. */
	private static function link( $id, $words = '' ) {
		$m = self::merges();
		if ( isset( $m[ $id ] ) || ! self::is_public( $id ) ) {
			return '';
		}
		return '<a href="' . esc_url( get_permalink( $id ) ) . '">' . ( '' !== $words ? esc_html( $words ) : esc_html( wp_strip_all_tags( get_the_title( $id ) ) ) ) . '</a>';
	}

	/** Host and path of every link in a text, so that an article already linked by its author is not listed again. */
	private static function linked_in( $html ) {
		$out = array();
		if ( preg_match_all( '/<a\s[^>]*href=(["\'])(.*?)\1/is', $html, $m ) ) {
			foreach ( $m[2] as $href ) {
				$out[ self::address_key( $href ) ] = true;
			}
		}
		return $out;
	}

	private static function address_key( $url ) {
		return rtrim( (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_PATH ), '/' );
	}

	public static function add_links( $content ) {
		// The visitor's page only: never the answer of the REST API, which an app may write back, a feed or an excerpt.
		if ( is_admin() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! is_singular() || is_front_page() || ! in_the_loop() || ! is_main_query() || doing_filter( 'get_the_excerpt' ) || post_password_required() ) {
			return $content;
		}
		$id = get_the_ID();
		$s  = self::state();
		if ( ! $id || $id !== get_queried_object_id() || ! isset( $s['posts'][ $id ] ) || function_exists( 'tbs_hubs_map' ) || false !== strpos( $content, 'class="msh-hub-up"' ) ) {
			return $content;
		}
		$hub = self::link( (int) $s['page_id'], $s['title'] );
		if ( '' === $hub ) {
			return $content;
		}
		list( $topic, $next ) = $s['posts'][ $id ];
		$page                  = isset( $s['topics'][ $topic ] ) ? (int) $s['topics'][ $topic ] : 0;
		$topic_link            = $page && $page !== $id ? self::link( $page, $topic ) : '';
		$up                    = '' !== $topic_link ? $topic_link : esc_html( $topic );
		$have                  = self::linked_in( $content );
		$items                 = '';
		foreach ( $next as $n ) {
			$a = $n === $id || isset( $have[ self::address_key( (string) get_permalink( $n ) ) ] ) ? '' : self::link( $n );
			$items .= $a ? '<li>' . $a . '</li>' : '';
		}
		$top   = '<p class="msh-hub-up" style="font-size:.9em;margin:1em 0 1.4em">' . esc_html__( 'Part of:', 'msh-seo' ) . ' ' . $hub . ' &rsaquo; ' . $up . '</p>';
		$below = $items ? '<nav class="msh-hub-more" aria-label="' . esc_attr__( 'More on this topic', 'msh-seo' ) . '" style="margin-top:2.2em"><h2>'
			/* translators: %s: a topic, for example "Cover letters". */
			. esc_html( sprintf( __( 'More on %s', 'msh-seo' ), $topic ) ) . '</h2><ul>' . $items . '</ul></nav>' : '';
		return $top . $content . $below;
	}

	/** Where an article went, or 0. */
	private static function merged_into( $id ) {
		$m = self::merges();
		return isset( $m[ $id ] ) && self::is_public( (int) $m[ $id ] ) ? (int) $m[ $id ] : 0;
	}

	/** The merged article that had this address before it was deleted, or 0. */
	public static function deleted_at( $path ) {
		$s = self::state();
		return isset( $s['paths'][ $path ] ) ? (int) $s['paths'][ $path ] : 0;
	}

	public static function forward_merged() {
		if ( is_admin() || is_preview() || ! ( is_singular() || is_404() ) || ! self::merges() ) {
			return;
		}
		$asked = self::address_key( esc_url_raw( wp_unslash( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '' ) ) );
		$to    = self::merged_into( is_404() ? self::deleted_at( $asked ) : get_queried_object_id() );
		if ( ! $to ) {
			return;
		}
		$url   = get_permalink( $to );
		$query = (string) wp_parse_url( esc_url_raw( wp_unslash( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '' ) ), PHP_URL_QUERY );
		if ( '' !== $query && false === strpos( $url, '?' ) ) {
			$url .= '?' . $query;
		}
		wp_safe_redirect( $url, 301, 'MSH SEO' );
		exit;
	}

	/**
	 * For a redirect rule that ends at a merged article: the article that stays, so the visitor takes one step and not two.
	 *
	 * @return string The address to send to; '' when it would be the address the visitor asked for.
	 */
	public static function final_address( $target, $asked_path ) {
		if ( ! self::merges() ) {
			return $target;
		}
		$to = self::merged_into( url_to_postid( $target ) );
		if ( ! $to ) {
			return $target;
		}
		$url = get_permalink( $to );
		return self::address_key( $url ) === rtrim( $asked_path, '/' ) ? '' : $url;
	}

	/** Every list a visitor sees, side lists included. Not the admin, not what an app reads, and not an article asked for by itself. */
	public static function leave_out_merged( $q ) {
		if ( is_admin() || ( ! $q->is_main_query() && ! did_action( 'template_redirect' ) ) || $q->is_singular() || ! self::merges() ) {
			return;
		}
		$q->set( 'post__not_in', self::add_merged_ids( $q->get( 'post__not_in' ) ) );
	}

	public static function add_merged_ids( $ids ) {
		return array_values( array_unique( array_merge( array_filter( (array) $ids ), array_keys( self::merges() ) ) ) );
	}

	/** Rank Math asks for each address on its own. */
	public static function leave_out_entry( $entry, $type, $object ) {
		return 'post' === $type && is_object( $object ) && isset( $object->ID ) && isset( self::merges()[ (int) $object->ID ] ) ? false : $entry;
	}

	public static function leave_out_of_sitemap( $args ) {
		$args['post__not_in'] = self::add_merged_ids( isset( $args['post__not_in'] ) ? $args['post__not_in'] : array() );
		return $args;
	}

	/** Links changed on many pages without one of them being saved, so the page caches are told. */
	private static function forget_cached_copies() {
		do_action( 'litespeed_purge_all' );
		do_action( 'wpo_cache_flush' );
		do_action( 'cache_enabler_clear_complete_cache' );
		foreach ( array( 'rocket_clean_domain', 'w3tc_flush_all', 'wp_cache_clear_cache', 'wpfc_clear_all_cache', 'sg_cachepress_purge_cache' ) as $clear ) {
			if ( function_exists( $clear ) ) {
				call_user_func( $clear );
			}
		}
	}
}
