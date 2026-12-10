<?php
/**
 * Redirect rule validation and chain collapse (1.6.4). Pure PHP, no WordPress calls, so it can be tested on its own
 * (tests/redirect-rules-test.php).
 *
 * MSH sends batches of rules (PUT msh-seo/v2/redirects). Before any of them is stored:
 *  - `from` must be a same-site relative path ("/old-page", optional query), never "/" and never "//host";
 *  - `to` is a relative path or an http(s) URL; code is 301, 302 or 410 (410 has no target);
 *  - a rule that points at itself, or whose chain comes back to its own start, is refused;
 *  - no chain is longer than one hop: if A -> B and B -> C then A is stored as A -> C. Rules already in the table that
 *    pointed at a rule the batch changed are re-pointed too, when MSH wrote them (a person's rule is reported, not edited).
 *
 * Paths are compared without a trailing slash ("/a/" and "/a" are the same address), keeping case and query string.
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Redirect_Rules {

	const CODES    = array( 301, 302, 410 );
	const MAX_HOPS = 10;
	const MAX_LEN  = 500;

	/** Comparison key: path without trailing slash (root stays "/"), query string kept. */
	public static function key( $path ) {
		$p = (string) $path;
		$q = '';
		$i = strpos( $p, '?' );
		if ( false !== $i ) {
			$q = substr( $p, $i );
			$p = substr( $p, 0, $i );
		}
		$p = rtrim( $p, '/' );
		return ( '' === $p ? '/' : $p ) . $q;
	}

	/** The same path with the trailing slash toggled, for matching a rule stored the other way. */
	public static function alt_slash( $path ) {
		$p = (string) $path;
		if ( '' === $p || false !== strpos( $p, '?' ) || '/' === $p ) {
			return $p;
		}
		return '/' === substr( $p, -1 ) ? rtrim( $p, '/' ) : $p . '/';
	}

	/**
	 * @param mixed $from Raw value.
	 * @return array [ cleaned|null, error|null ]
	 */
	public static function clean_from( $from ) {
		if ( ! is_string( $from ) ) {
			return array( null, 'from_not_string' );
		}
		$from = trim( $from );
		if ( '' === $from || '/' !== $from[0] || 0 === strpos( $from, '//' ) ) {
			return array( null, 'from_not_relative' );
		}
		if ( '/' === $from ) {
			return array( null, 'from_is_root' );
		}
		if ( preg_match( '/[\s#\\\\\x00-\x1f\x7f]/', $from ) ) {
			return array( null, 'from_bad_chars' );
		}
		if ( strlen( $from ) > self::MAX_LEN ) {
			return array( null, 'from_too_long' );
		}
		return array( $from, null );
	}

	/**
	 * @param mixed  $to   Raw value.
	 * @param string $host This site's host, for telling an internal absolute URL from an external one.
	 * @return array [ cleaned|null, key|null (null = leaves the site), error|null ]
	 */
	public static function clean_to( $to, $host ) {
		if ( ! is_string( $to ) || '' === trim( $to ) ) {
			return array( null, null, 'to_missing' );
		}
		$to = trim( $to );
		if ( strlen( $to ) > self::MAX_LEN ) {
			return array( null, null, 'to_too_long' );
		}
		if ( preg_match( '/[\s\\\\\x00-\x1f\x7f]/', $to ) ) {
			return array( null, null, 'to_bad_chars' );
		}
		if ( '/' === $to[0] && 0 !== strpos( $to, '//' ) ) {
			return array( $to, self::key( preg_replace( '/#.*$/', '', $to ) ), null );
		}
		if ( preg_match( '#^https?://#i', $to ) ) {
			$parts = parse_url( $to ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure class, no WordPress available.
			if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return array( null, null, 'to_bad_url' );
			}
			if ( strtolower( $parts['host'] ) === strtolower( (string) $host ) && empty( $parts['port'] ) ) {
				$path = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
				$qs   = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';
				return array( $to, self::key( $path . $qs ), null );
			}
			return array( $to, null, null );
		}
		return array( null, null, 'to_not_url' );
	}

	/**
	 * One raw rule into a checked rule, or an error.
	 *
	 * @param mixed  $raw  { from, to, code }.
	 * @param string $host Site host.
	 * @return array { ok:true, rule:{from,to,code,from_key,to_key} } or { ok:false, from, reason }
	 */
	public static function build( $raw, $host ) {
		$fail = function ( $from, $reason ) {
			return array( 'ok' => false, 'from' => is_string( $from ) ? $from : '', 'reason' => $reason );
		};
		if ( ! is_array( $raw ) ) {
			return $fail( '', 'rule_not_object' );
		}
		$raw_from = $raw['from'] ?? null;
		list( $from, $err ) = self::clean_from( $raw_from );
		if ( $err ) {
			return $fail( $raw_from, $err );
		}
		$code = isset( $raw['code'] ) ? (int) $raw['code'] : 301;
		if ( ! in_array( $code, self::CODES, true ) ) {
			return $fail( $from, 'bad_code' );
		}
		if ( 410 === $code ) {
			return array( 'ok' => true, 'rule' => array( 'from' => $from, 'to' => '', 'code' => 410, 'from_key' => self::key( $from ), 'to_key' => null ) );
		}
		list( $to, $to_key, $err ) = self::clean_to( $raw['to'] ?? null, $host );
		if ( $err ) {
			return $fail( $from, $err );
		}
		$from_key = self::key( $from );
		if ( null !== $to_key && $to_key === $from_key ) {
			return $fail( $from, 'self_redirect' );
		}
		return array( 'ok' => true, 'rule' => array( 'from' => $from, 'to' => $to, 'code' => $code, 'from_key' => $from_key, 'to_key' => $to_key ) );
	}

	/**
	 * Follow a rule through the map to the end of its chain.
	 *
	 * @param array  $map      from_key => rule.
	 * @param string $start    The rule's own from_key (a chain that returns to it is a loop).
	 * @param string $to       The rule's target as written.
	 * @param string $to_key   Its key, or null when it leaves the site.
	 * @return array [ final_to|null, error|null, gone(bool) ]
	 */
	public static function resolve( $map, $start, $to, $to_key ) {
		$seen = array( $start => true );
		$hops = 0;
		$gone = false;
		while ( null !== $to_key && isset( $map[ $to_key ] ) ) {
			$next = $map[ $to_key ];
			if ( 410 === $next['code'] ) {
				$gone = true;
				break;
			}
			if ( isset( $seen[ $to_key ] ) ) {
				return array( null, 'loop', false );
			}
			$seen[ $to_key ] = true;
			if ( ++$hops > self::MAX_HOPS ) {
				return array( null, 'chain_too_long', false );
			}
			$to     = $next['to'];
			$to_key = $next['to_key'];
			if ( null !== $to_key && isset( $seen[ $to_key ] ) ) {
				return array( null, 'loop', false );
			}
		}
		return array( $to, null, $gone );
	}

	/**
	 * Check a batch against the rules already stored and work out what to write.
	 *
	 * @param array[] $existing Stored rules: { from, to, code, managed(bool) }.
	 * @param array[] $batch    Raw rules from MSH: { from, to, code }.
	 * @param string  $host     Site host.
	 * @return array {
	 *     upserts:    list of { from, to, code, from_key } to write (chains already collapsed),
	 *     rewrites:   list of { from, to } stored MSH rules to re-point,
	 *     rejected:   list of { from, reason },
	 *     chains_left: list of stored rules a person wrote that still point at a rule the batch moved,
	 *     gone_targets: from values whose target is itself being retired (left as is)
	 * }
	 */
	public static function plan( $existing, $batch, $host ) {
		$map = array();
		foreach ( (array) $existing as $row ) {
			$b = self::build( array( 'from' => $row['from'] ?? '', 'to' => $row['to'] ?? '', 'code' => $row['code'] ?? 301 ), $host );
			if ( ! $b['ok'] ) {
				// A stored rule this class would not accept (e.g. a 307, a bad shape) still takes part in chains as far as it can.
				continue;
			}
			$rule            = $b['rule'];
			$rule['managed'] = ! empty( $row['managed'] );
			$rule['stored']  = true;
			$map[ $rule['from_key'] ] = $rule;
		}

		$rejected = array();
		$accepted = array(); // from_key => rule (last one in the batch wins).
		foreach ( (array) $batch as $raw ) {
			$b = self::build( $raw, $host );
			if ( ! $b['ok'] ) {
				$rejected[] = array( 'from' => $b['from'], 'reason' => $b['reason'] );
				continue;
			}
			$rule = $b['rule'];
			if ( isset( $accepted[ $rule['from_key'] ] ) ) {
				unset( $accepted[ $rule['from_key'] ] );
			}
			$accepted[ $rule['from_key'] ] = $rule;
		}

		// Overlay the batch on the stored rules, then resolve each batch rule through the combined map.
		foreach ( $accepted as $k => $rule ) {
			$rule['managed'] = true;
			$rule['stored']  = false;
			$map[ $k ]       = $rule;
		}

		$upserts = array();
		$gone    = array();
		foreach ( $accepted as $k => $rule ) {
			if ( 410 === $rule['code'] ) {
				$upserts[] = array( 'from' => $rule['from'], 'to' => '', 'code' => 410, 'from_key' => $k );
				continue;
			}
			list( $final, $err, $is_gone ) = self::resolve( $map, $k, $rule['to'], $rule['to_key'] );
			if ( $err ) {
				$rejected[] = array( 'from' => $rule['from'], 'reason' => $err );
				unset( $map[ $k ], $accepted[ $k ] );
				continue;
			}
			if ( $is_gone ) {
				$gone[] = $rule['from'];
			}
			$map[ $k ]['to']     = $final;
			$map[ $k ]['to_key'] = self::final_key( $final, $rule, $host );
			$upserts[]           = array( 'from' => $rule['from'], 'to' => $final, 'code' => $rule['code'], 'from_key' => $k );
		}

		// Stored rules that pointed at a rule this batch created or changed.
		$rewrites    = array();
		$chains_left = array();
		foreach ( $map as $k => $rule ) {
			if ( empty( $rule['stored'] ) || 410 === $rule['code'] || null === $rule['to_key'] || ! isset( $accepted[ $rule['to_key'] ] ) ) {
				continue;
			}
			list( $final, $err ) = self::resolve( $map, $k, $rule['to'], $rule['to_key'] );
			if ( $err || $final === $rule['to'] ) {
				continue;
			}
			if ( $rule['managed'] ) {
				$rewrites[] = array( 'from' => $rule['from'], 'to' => $final );
			} else {
				$chains_left[] = $rule['from'];
			}
		}

		return array(
			'upserts'      => $upserts,
			'rewrites'     => $rewrites,
			'rejected'     => $rejected,
			'chains_left'  => $chains_left,
			'gone_targets' => $gone,
		);
	}

	/** Key of a resolved target: re-derived so the map stays consistent after a rule is collapsed. */
	private static function final_key( $final, $rule, $host ) {
		if ( $final === $rule['to'] ) {
			return $rule['to_key'];
		}
		list( , $key ) = self::clean_to( $final, $host );
		return $key;
	}
}
