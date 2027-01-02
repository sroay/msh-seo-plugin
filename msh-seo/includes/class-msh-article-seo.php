<?php
/**
 * The search title and description MSH sends with an article, on a site where Yoast SEO or Rank Math prints them.
 *
 * MSH saved them in this plugin's own fields only, and with another SEO plugin active those never reach the page: the article
 * went out under the other plugin's template. They are now copied into that plugin's fields too, for articles and question pages.
 * Words somebody wrote there by hand are never replaced: a field is filled when it is empty, or holds what MSH put there before.
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Article_SEO {

	/** What MSH last put into the other plugin's field: array( meta key => md5 of the words ). */
	const SENT = '_msh_seo_sent_words';

	public static function init() {
		// The signed write calls copy() itself. This is the other way in: WordPress's own REST API, which sets the fields one by one.
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 10, 4 );
	}

	public static function on_meta( $meta_id, $post_id, $key, $value ) {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && ( '_msh_seo_title' === $key || '_msh_seo_description' === $key ) ) {
			self::copy( $post_id, array( ( '_msh_seo_title' === $key ? 'title' : 'description' ) => $value ) );
		}
	}

	/** May MSH write here: nothing is there, or what is there is what MSH wrote. */
	public static function may_write( $now, $sent ) {
		return '' === trim( (string) $now ) || ( is_string( $sent ) && '' !== $sent && md5( (string) $now ) === $sent );
	}

	/**
	 * @param int   $post_id Post.
	 * @param array $words   title and/or description, as MSH sent them.
	 */
	public static function copy( $post_id, $words ) {
		$others = MSH_SEO_Conflicts::detected();
		$fields = $others ? MSH_SEO_Page_SEO::fields_for( $others ) : null;
		if ( ! $fields ) {
			return; // This plugin prints its own, or it is a plugin whose fields MSH does not know.
		}
		$sent = get_post_meta( $post_id, self::SENT, true );
		$sent = is_array( $sent ) ? $sent : array();
		$old  = $sent;
		foreach ( array( 'title' => $fields[1], 'description' => $fields[2] ) as $name => $key ) {
			$value = isset( $words[ $name ] ) ? MSH_SEO_Page_SEO::clean( $words[ $name ] ) : null;
			// Nothing sent, or words the other plugin would read as its variables: its own template stays.
			if ( null === $value || '' === $value || ! self::may_write( get_post_meta( $post_id, $key, true ), $sent[ $key ] ?? '' ) ) {
				continue;
			}
			update_post_meta( $post_id, $key, wp_slash( $value ) );
			$sent[ $key ] = md5( $value );
		}
		if ( $sent !== $old ) {
			update_post_meta( $post_id, self::SENT, $sent );
		}
	}
}
