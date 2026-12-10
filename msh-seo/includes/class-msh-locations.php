<?php
/**
 * Location pages (1.6.3): the msh_location post type and its "Where we work" hub.
 *
 * MSH writes one page per place through msh-seo/v2/content (post_type
 * msh_location). This class owns what WordPress needs around those pages:
 * the post type itself, a rewrite slug the owner can change, the hub archive,
 * and the helpers the sitemap, schema, breadcrumb and meta-tag classes use to
 * treat these pages correctly. Single pages use the theme's own template.
 *
 * @package MSH_SEO
 * @since   1.6.3
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Locations {

	const POST_TYPE     = 'msh_location';
	const DEFAULT_SLUG  = 'locations';
	const FLUSH_OPTION  = 'msh_seo_locations_flushed';
	const FLUSH_VERSION = '1.6.3';
	const HUB_LIMIT     = 200;

	/**
	 * Register hooks.
	 *
	 * The post type is registered whether or not another SEO plugin owns the
	 * head: the pages exist either way, only the head output is gated.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		// After every post type is registered, so the flush sees the final rules.
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		add_action( 'pre_get_posts', array( __CLASS__, 'shape_hub_query' ) );
		add_filter( 'post_type_archive_title', array( __CLASS__, 'filter_archive_title' ), 10, 2 );
		add_filter( 'get_the_archive_title', array( __CLASS__, 'filter_the_archive_title' ) );
	}

	/**
	 * The rewrite slug (also the archive slug): "locations" unless the owner
	 * set the msh_seo_location_slug option, then the msh_seo_location_slug filter.
	 *
	 * @return string
	 */
	public static function slug() {
		$slug   = self::DEFAULT_SLUG;
		$stored = get_option( 'msh_seo_location_slug', '' );
		if ( is_string( $stored ) && '' !== sanitize_title( $stored ) ) {
			$slug = sanitize_title( $stored );
		}
		$filtered = apply_filters( 'msh_seo_location_slug', $slug );
		$filtered = is_string( $filtered ) ? sanitize_title( $filtered ) : '';
		return '' !== $filtered ? $filtered : self::DEFAULT_SLUG;
	}

	/**
	 * Register the msh_location post type.
	 *
	 * @return void
	 */
	public static function register_post_type() {
		$slug = self::slug();

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Locations', 'msh-seo' ),
					'singular_name' => __( 'Location', 'msh-seo' ),
					'menu_name'     => __( 'Locations', 'msh-seo' ),
					'all_items'     => __( 'All Locations', 'msh-seo' ),
					'add_new_item'  => __( 'Add New Location', 'msh-seo' ),
					'edit_item'     => __( 'Edit Location', 'msh-seo' ),
					'new_item'      => __( 'New Location', 'msh-seo' ),
					'view_item'     => __( 'View Location', 'msh-seo' ),
					'search_items'  => __( 'Search Locations', 'msh-seo' ),
					'not_found'     => __( 'No locations found.', 'msh-seo' ),
					'archives'      => __( 'Where we work', 'msh-seo' ),
				),
				'description'         => self::hub_description(),
				'public'              => true,
				'publicly_queryable'  => true,
				'exclude_from_search' => false,
				'show_ui'             => true,
				// Listed under MSH SEO by msh_seo_admin_menu(), after the other
				// entries, so MSH SEO's own page stays the menu's landing page.
				'show_in_menu'        => false,
				'show_in_rest'        => true,
				'menu_icon'           => 'dashicons-location',
				'hierarchical'        => false,
				'has_archive'         => $slug,
				'rewrite'             => array(
					'slug'       => $slug,
					'with_front' => false,
				),
				'supports'            => array( 'title', 'editor', 'excerpt', 'thumbnail', 'custom-fields', 'revisions' ),
			)
		);
	}

	/**
	 * Flush rewrite rules once when 1.6.3 first runs, and again only if the
	 * slug changes. Never on an ordinary request.
	 *
	 * @return void
	 */
	public static function maybe_flush() {
		$mark = self::FLUSH_VERSION . '|' . self::slug();
		if ( get_option( self::FLUSH_OPTION ) === $mark ) {
			return;
		}
		flush_rewrite_rules( false );
		update_option( self::FLUSH_OPTION, $mark, false );
	}

	/**
	 * Called from the activation hook, before its flush: the post type must be
	 * registered then, because init has not fired yet.
	 *
	 * @return void
	 */
	public static function on_activate() {
		self::register_post_type();
		update_option( self::FLUSH_OPTION, self::FLUSH_VERSION . '|' . self::slug(), false );
	}

	/**
	 * Hub archive title ("Where we work").
	 *
	 * @return string
	 */
	public static function hub_title() {
		$title = apply_filters( 'msh_seo_location_hub_title', __( 'Where we work', 'msh-seo' ) );
		return is_string( $title ) && '' !== $title ? $title : __( 'Where we work', 'msh-seo' );
	}

	/**
	 * Hub meta description.
	 *
	 * @return string
	 */
	public static function hub_description() {
		/* translators: %s: site name. */
		$desc = sprintf( __( 'The places %s works, with local detail for each.', 'msh-seo' ), get_bloginfo( 'name' ) );
		$desc = apply_filters( 'msh_seo_location_hub_description', $desc );
		return is_string( $desc ) ? $desc : '';
	}

	/**
	 * The hub address, or an empty string when the archive is not registered.
	 *
	 * @return string
	 */
	public static function hub_url() {
		$url = get_post_type_archive_link( self::POST_TYPE );
		return $url ? $url : '';
	}

	/**
	 * Whether the current request is the hub archive.
	 *
	 * @param WP_Query|null $query Query to test; defaults to the main query.
	 * @return bool
	 */
	private static function is_hub( $query = null ) {
		$query = $query ? $query : $GLOBALS['wp_query'];
		return $query instanceof WP_Query && $query->is_post_type_archive( self::POST_TYPE );
	}

	/**
	 * Hub: every published location, by title, up to HUB_LIMIT, on one page.
	 *
	 * @param WP_Query $query The query being built.
	 * @return void
	 */
	public static function shape_hub_query( $query ) {
		if ( is_admin() || ! $query->is_main_query() || ! self::is_hub( $query ) ) {
			return;
		}
		$query->set( 'posts_per_page', self::HUB_LIMIT );
		$query->set( 'orderby', 'title' );
		$query->set( 'order', 'ASC' );
		$query->set( 'paged', 1 );
		$query->set( 'no_found_rows', true );
	}

	/**
	 * Title the hub's heading and document title.
	 *
	 * @param string $title     Archive title.
	 * @param string $post_type Post type.
	 * @return string
	 */
	public static function filter_archive_title( $title, $post_type = '' ) {
		return self::POST_TYPE === $post_type ? self::hub_title() : $title;
	}

	/**
	 * Themes print get_the_archive_title(), which prefixes "Archives: " for
	 * post type archives. The hub reads better without it.
	 *
	 * @param string $title Archive title.
	 * @return string
	 */
	public static function filter_the_archive_title( $title ) {
		return self::is_hub() ? self::hub_title() : $title;
	}

	/**
	 * Whether at least one published location exists.
	 *
	 * @return bool
	 */
	public static function has_published() {
		if ( ! post_type_exists( self::POST_TYPE ) ) {
			return false;
		}
		$counts = wp_count_posts( self::POST_TYPE );
		return $counts && ! empty( $counts->publish );
	}

	/**
	 * The JSON-LD nodes MSH stored for a post, only for an msh_location.
	 * Empty when there is nothing usable, so callers fall back to the defaults.
	 *
	 * @param mixed $post Queried object.
	 * @return array
	 */
	public static function stored_schema_nodes( $post ) {
		if ( ! $post instanceof WP_Post || self::POST_TYPE !== $post->post_type ) {
			return array();
		}
		$stored = json_decode( (string) get_post_meta( $post->ID, '_msh_seo_schema_json', true ), true );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$nodes = array();
		foreach ( $stored as $node ) {
			if ( is_array( $node ) && isset( $node['@type'] ) ) {
				$nodes[] = $node;
			}
		}
		return $nodes;
	}

	/**
	 * Whether a stored node list contains the given @type (string or list).
	 *
	 * @param array  $nodes Nodes.
	 * @param string $type  Type to find.
	 * @return bool
	 */
	public static function nodes_have_type( $nodes, $type ) {
		foreach ( $nodes as $node ) {
			$types = (array) ( isset( $node['@type'] ) ? $node['@type'] : array() );
			if ( in_array( $type, $types, true ) ) {
				return true;
			}
		}
		return false;
	}
}
