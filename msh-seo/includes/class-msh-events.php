<?php
/**
 * Signed events from this site to MSH (1.6.4).
 *
 * POST {MSH}/api/plugin/events, body {"event","site_url","occurred_at","data"}, signed with the same secret and
 * header scheme as the msh-seo/v2 routes (X-MSH-Timestamp / X-MSH-Nonce / X-MSH-Signature over method, URL path,
 * timestamp, nonce and body hash; the path here is /api/plugin/events).
 *
 * Events:
 *  content.hand_edited         a person changed the SEO title or description, or the title, body or slug of an MSH post
 *  content.deleted             a person trashed or deleted an MSH-managed post
 *  redirect.created_by_person  a redirect was added in the WordPress admin
 *
 * Sent only when the site is paired (MSH acknowledged the signing secret). Sent at the end of the request, after the
 * page has been delivered where PHP allows, with a 3 second timeout, so saving a post never waits on MSH. A failed
 * send goes into an option queue (100 events, oldest dropped, 5 tries each) that the daily beacon cron retries.
 * No personal data: ids, URLs, field names. Never comment text or e-mail addresses.
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Events {

	const QUEUE_OPTION = 'msh_seo_event_queue';
	const QUEUE_MAX    = 100;
	const MAX_TRIES    = 5;
	const TIMEOUT      = 3;
	const PER_REQUEST  = 10;
	const PER_FLUSH    = 25;

	/** @var array[] Events built during this request, sent at shutdown. */
	private static $pending = array();

	/** @var array post_id => array of field names changed by a person in this request. */
	private static $hand_edits = array();

	public static function init() {
		add_action( 'shutdown', array( __CLASS__, 'on_shutdown' ), 5 );
		add_action( MSH_SEO_Beacon::CRON_HOOK, array( __CLASS__, 'flush_queue' ), 20 );
		add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_trash' ), 10, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 1 );
	}

	/** The site is paired when MSH acknowledged the signing secret. */
	public static function is_paired() {
		return class_exists( 'MSH_SEO_Signing' ) && MSH_SEO_Signing::is_acked();
	}

	public static function endpoint() {
		return MSH_SEO_API::BASE_URL . '/events';
	}

	/** Pure: the JSON body. */
	public static function build_body( $event, $data, $site_url, $occurred_at ) {
		return wp_json_encode(
			array(
				'event'       => (string) $event,
				'site_url'    => (string) $site_url,
				'occurred_at' => (string) $occurred_at,
				'data'        => $data,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * Record an event. It leaves the site at the end of the request.
	 *
	 * @param string $event Event name.
	 * @param array  $data  Event fields (no personal data).
	 */
	public static function emit( $event, $data ) {
		if ( ! self::is_paired() ) {
			return;
		}
		self::$pending[] = array(
			'event'       => (string) $event,
			'site_url'    => home_url(),
			'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'data'        => $data,
			'tries'       => 0,
		);
	}

	/**
	 * One signed POST to MSH.
	 *
	 * @param array $ev { event, site_url, occurred_at, data }
	 * @return bool Delivered (2xx).
	 */
	private static function send( $ev ) {
		$body = self::build_body( $ev['event'], $ev['data'], $ev['site_url'], $ev['occurred_at'] );
		$url  = self::endpoint();
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$sig  = MSH_SEO_Signing::sign( 'POST', $path, $body );
		if ( ! $sig ) {
			return false;
		}
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array_merge(
					array(
						'Content-Type' => 'application/json',
						'User-Agent'   => 'MSH-SEO-WP/' . MSH_SEO_VERSION,
					),
					$sig
				),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		return $code >= 200 && $code < 300;
	}

	/** shutdown: turn the request's hand edits into events, then send. */
	public static function on_shutdown() {
		foreach ( self::$hand_edits as $post_id => $fields ) {
			$post = get_post( $post_id );
			if ( ! $post || 'trash' === $post->post_status ) {
				continue;
			}
			self::emit(
				'content.hand_edited',
				array(
					'post_id'        => (int) $post_id,
					'post_type'      => $post->post_type,
					'msh_content_id' => (string) get_post_meta( $post_id, MSH_SEO_Content::META_ID, true ),
					'permalink'      => get_permalink( $post ),
					'fields'         => array_values( array_unique( $fields ) ),
				)
			);
		}
		self::$hand_edits = array();

		if ( empty( self::$pending ) ) {
			return;
		}
		$batch         = self::$pending;
		self::$pending = array();

		// Let the visitor go first where PHP-FPM allows it.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		$sent = 0;
		foreach ( $batch as $ev ) {
			if ( $sent >= self::PER_REQUEST || ! self::send( $ev ) ) {
				self::enqueue( $ev );
			}
			++$sent;
		}
	}

	/* ------------------------------------------------------------------
	 * Retry queue
	 * ----------------------------------------------------------------*/

	/** Pure: add to a queue list, drop the oldest beyond the cap. */
	public static function queue_push( $queue, $ev, $max = self::QUEUE_MAX ) {
		$queue   = is_array( $queue ) ? $queue : array();
		$queue[] = $ev;
		if ( count( $queue ) > $max ) {
			$queue = array_slice( $queue, -$max );
		}
		return array_values( $queue );
	}

	private static function enqueue( $ev ) {
		$ev['tries'] = (int) ( $ev['tries'] ?? 0 ) + 1;
		if ( $ev['tries'] >= self::MAX_TRIES ) {
			return;
		}
		update_option( self::QUEUE_OPTION, self::queue_push( get_option( self::QUEUE_OPTION, array() ), $ev ), false );
	}

	/** Daily, with the beacon: resend what failed. */
	public static function flush_queue() {
		$queue = get_option( self::QUEUE_OPTION, array() );
		if ( empty( $queue ) || ! is_array( $queue ) || ! self::is_paired() ) {
			return;
		}
		$keep = array();
		$sent = 0;
		foreach ( $queue as $ev ) {
			if ( $sent >= self::PER_FLUSH ) {
				$keep[] = $ev;
				continue;
			}
			++$sent;
			if ( self::send( $ev ) ) {
				continue;
			}
			$ev['tries'] = (int) ( $ev['tries'] ?? 0 ) + 1;
			if ( $ev['tries'] < self::MAX_TRIES ) {
				$keep[] = $ev;
			}
		}
		if ( $keep ) {
			update_option( self::QUEUE_OPTION, array_slice( $keep, -self::QUEUE_MAX ), false );
		} else {
			delete_option( self::QUEUE_OPTION );
		}
	}

	/* ------------------------------------------------------------------
	 * Sources
	 * ----------------------------------------------------------------*/

	/** Called by MSH_SEO_Hand_Edit when a person changes the SEO title or description meta. */
	public static function note_hand_edit( $post_id, $field ) {
		$post_id = (int) $post_id;
		if ( $post_id > 0 && self::is_paired() ) {
			self::$hand_edits[ $post_id ][] = $field;
		}
	}

	private static function is_msh_post( $post_id ) {
		return '' !== (string) get_post_meta( $post_id, MSH_SEO_Content::META_ID, true );
	}

	/** post_updated: a person changed the title, body or slug of an MSH-managed post. */
	public static function on_post_updated( $post_id, $after, $before ) {
		if ( ! $after instanceof WP_Post || ! $before instanceof WP_Post || ! self::is_paired() ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || in_array( $after->post_status, array( 'auto-draft', 'inherit', 'trash' ), true ) ) {
			return;
		}
		if ( 'auto-draft' === $before->post_status || ! MSH_SEO_Hand_Edit::is_person_request() || ! self::is_msh_post( $post_id ) ) {
			return;
		}
		$fields = array();
		if ( $after->post_title !== $before->post_title ) {
			$fields[] = 'post_title';
		}
		if ( $after->post_content !== $before->post_content ) {
			$fields[] = 'body';
		}
		if ( $after->post_name !== $before->post_name && '' !== $before->post_name ) {
			$fields[] = 'slug';
		}
		if ( ! $fields ) {
			return;
		}
		// Only a changed post title locks MSH's title rewrites; body and slug edits are reported, not locked.
		if ( in_array( 'post_title', $fields, true ) ) {
			update_post_meta( $post_id, MSH_SEO_Hand_Edit::META, gmdate( 'Y-m-d\TH:i:s\Z' ) );
		}
		foreach ( $fields as $f ) {
			self::note_hand_edit( $post_id, $f );
		}
	}

	/** The address a post had while it was live (a trashed post's slug ends in __trashed). */
	private static function live_permalink( $post ) {
		if ( 'trash' !== $post->post_status ) {
			return get_permalink( $post );
		}
		$live              = clone $post;
		$live->post_status = 'publish';
		$desired           = get_post_meta( $post->ID, '_wp_desired_post_slug', true );
		$live->post_name   = $desired ? $desired : preg_replace( '/__trashed(?:-\d+)?$/', '', (string) $post->post_name );
		return get_permalink( $live );
	}

	private static function deleted( $post_id, $mode ) {
		if ( ! self::is_paired() || ! MSH_SEO_Hand_Edit::is_person_request() ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || ! self::is_msh_post( $post_id ) ) {
			return;
		}
		self::emit(
			'content.deleted',
			array(
				'post_id'        => (int) $post_id,
				'post_type'      => $post->post_type,
				'msh_content_id' => (string) get_post_meta( $post_id, MSH_SEO_Content::META_ID, true ),
				'permalink'      => self::live_permalink( $post ),
				'mode'           => $mode,
			)
		);
	}

	public static function on_trash( $post_id ) {
		self::deleted( $post_id, 'trash' );
	}

	public static function on_delete( $post_id ) {
		self::deleted( $post_id, 'delete' );
	}
}
