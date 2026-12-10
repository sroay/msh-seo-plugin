<?php
/**
 * Post call-to-action boxes: one after the first paragraph (or the quick-answer
 * box) and one before the middle H2, worded for the post's topic and the
 * site's real offer. Links carry UTM tags.
 *
 * Per-post override (post meta `msh_cta_override`, array or JSON):
 *   top, mid  copy line for each box
 *   button    button label
 *   url       target URL (UTM tags are still appended)
 *   off       1 to hide both boxes on this post
 * Site switch: option `msh_seo_pcta_enabled` (default on).
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MSH_SEO_Post_CTA {

	private static $styled = false;

	public static function init() {
		add_filter( 'the_content', array( __CLASS__, 'filter' ), 15 );
	}

	/**
	 * Per-site offers. Each topic: regex on title + slug + categories, copy for
	 * the top and mid box, button label, optional url. Last topic is the default.
	 * Offers are the ones on the live pricing pages (checked 10 Dec 2026).
	 */
	private static function config() {
		$host = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		$sites = array(
			'believele.com' => array(
				'url'    => 'https://app.believele.com/signup',
				'topics' => array(
					array( '/cover[ -]?letter/', 'Write this cover letter in 2 minutes with Believele, free.', 'Paste the job ad and Believele writes the cover letter for it. Free plan, no card.', 'Write my cover letter' ),
					array( '/\b(resume|cv|curriculum)\b/', 'Tailor your CV to the job you are applying for with Believele. Free, no card.', 'Paste the job ad and Believele rewrites your CV to fit it. Free plan, no card.', 'Tailor my CV' ),
					array( '/interview/', 'Practise the interview for your target job with Believele. Free to start.', 'Run practice questions for the exact job you applied to. Free plan, no card.', 'Practise free' ),
					array( '/simplyhired|simply hired|ziprecruiter|zip recruiter|indeed|flexjobs|glassdoor|job board|job site|alternative/', 'Found a job on one of these sites? Paste it into Believele and see how your CV fits it. Free.', 'Paste any job ad into Believele, get an analysis and a CV tailored to it. Free plan, no card.', 'Analyse a job free' ),
					array( '/./', 'Applying for roles like this? Paste the listing into Believele and get a CV and cover letter tailored to it. Free.', 'Believele analyses the job, tailors your CV and writes the cover letter. Free plan, no card.', 'Try it free' ),
				),
			),
			'kompense.com' => array(
				'url'    => 'https://app.kompense.com/signup',
				'topics' => array(
					array( '/battle[ -]?card|sales enablement|sales playbook/', 'Build a battlecard for your top competitor with Kompense. Free, no card.', 'Kompense builds the battlecard for you and keeps it current. Free plan, no card.', 'Make a free battlecard', 'https://app.kompense.com/battlecard' ),
					array( '/pricing|price|packaging/', 'See your competitors\' pricing and product changes every week with Kompense.', 'Kompense alerts you when a rival changes pricing or ships a feature. Free plan tracks one competitor, no card.', 'Track a competitor free' ),
					array( '/alternative|\bvs\b|versus|crayon|klue|contify|competitor tracking|monitoring/', 'Kompense tracks your rivals and builds battlecards. The free plan covers one competitor, no card.', 'Weekly refresh, pricing and feature change alerts, instant battlecards. Free plan, no card.', 'Start free' ),
					array( '/./', 'Get weekly alerts when a competitor changes pricing or ships a feature. Free with Kompense, no card.', 'Kompense tracks competitors and builds battlecards from what it finds. Free plan, no card.', 'Start free' ),
				),
			),
			'marketingsohigh.com' => array(
				'url'    => 'https://app.marketingsohigh.com/login',
				'topics' => array(
					array( '/\bseo\b|organic|keyword|ranking|search engine|audit|backlink/', 'See where your site loses organic traffic. Run the free audit: paste your URL, no login, no card.', 'Get a free organic growth audit of your site with a 90-day plan. No login, no card.', 'Run the free audit', 'https://app.marketingsohigh.com/free-audit' ),
					array( '/automation|software|platform|tool/', 'Let MSH write and schedule your marketing posts. You approve each one. Free plan, no card.', 'MSH drafts and schedules the posts, you approve each one before it goes out. Free plan, no card.', 'Start free' ),
					array( '/./', 'Let MSH write and schedule these posts for you. You approve each one. Free plan, no card.', 'MSH drafts and schedules the posts, you approve each one before it goes out. Free plan, no card.', 'Start free' ),
				),
			),
		);

		foreach ( $sites as $domain => $site ) {
			if ( $host === $domain || substr( $host, -strlen( $domain ) - 1 ) === '.' . $domain ) {
				return $site;
			}
		}
		return null;
	}

	public static function filter( $content ) {
		if ( is_admin() || is_feed() || ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		if ( ! get_option( 'msh_seo_pcta_enabled', true ) || false !== strpos( $content, 'msh-pcta' ) ) {
			return $content;
		}
		$cfg = self::config();
		$post = get_post();
		if ( ! $cfg || ! $post || 'publish' !== $post->post_status ) {
			return $content;
		}

		$ov = get_post_meta( $post->ID, 'msh_cta_override', true );
		if ( is_string( $ov ) && '' !== $ov ) {
			$ov = json_decode( $ov, true );
		}
		$ov = is_array( $ov ) ? $ov : array();
		if ( ! empty( $ov['off'] ) ) {
			return $content;
		}

		$cats = '';
		foreach ( (array) get_the_category( $post->ID ) as $c ) {
			$cats .= ' ' . $c->name;
		}
		$hay = strtolower( $post->post_title . ' ' . str_replace( '-', ' ', $post->post_name ) . $cats );

		$pick = end( $cfg['topics'] );
		foreach ( $cfg['topics'] as $t ) {
			if ( preg_match( $t[0], $hay ) ) {
				$pick = $t;
				break;
			}
		}
		$top = ! empty( $ov['top'] ) ? $ov['top'] : $pick[1];
		$mid = ! empty( $ov['mid'] ) ? $ov['mid'] : $pick[2];
		$btn = ! empty( $ov['button'] ) ? $ov['button'] : $pick[3];
		$url = ! empty( $ov['url'] ) ? $ov['url'] : ( isset( $pick[4] ) ? $pick[4] : $cfg['url'] );
		$slug = substr( $post->post_name, 0, 90 );

		$box_top = self::box( $top, $btn, $url, $slug, 'top' );
		$box_mid = self::box( $mid, $btn, $url, $slug, 'mid' );

		// Top: after a leading quick-answer box, else after the first paragraph.
		$pos = false;
		if ( preg_match( '/^\s*<div class="msh-answer".*?<\/div>/s', $content, $m ) ) {
			$pos = strlen( $m[0] );
		} elseif ( preg_match( '/<\/p>/i', $content, $m, PREG_OFFSET_CAPTURE ) ) {
			$pos = $m[0][1] + 4;
		}
		// Mid: before the middle H2 (needs at least 2).
		$mid_pos = false;
		if ( preg_match_all( '/<h2[\s>]/i', $content, $hm, PREG_OFFSET_CAPTURE ) && count( $hm[0] ) >= 2 ) {
			$mid_pos = $hm[0][ (int) floor( count( $hm[0] ) / 2 ) ][1];
		}

		// Insert the later one first so offsets stay valid.
		if ( false !== $mid_pos && ( false === $pos || $mid_pos > $pos ) ) {
			$content = substr( $content, 0, $mid_pos ) . $box_mid . substr( $content, $mid_pos );
		}
		if ( false !== $pos ) {
			$content = substr( $content, 0, $pos ) . $box_top . substr( $content, $pos );
		}
		return $content;
	}

	private static function box( $copy, $label, $url, $slug, $where ) {
		$link = add_query_arg(
			array(
				'utm_source'   => 'blog',
				'utm_medium'   => 'cta',
				'utm_campaign' => $slug,
				'utm_content'  => $where,
			),
			$url
		);
		$style = '';
		if ( ! self::$styled ) {
			self::$styled = true;
			$style = '<style>.msh-pcta{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px 20px;margin:1.6em 0;padding:14px 18px;background:#f6f7f9;border:1px solid #e3e6ea;border-left:4px solid #111;border-radius:8px;font-size:1rem;line-height:1.45;box-sizing:border-box}.msh-pcta__t{margin:0!important;flex:1 1 260px;color:#222}.msh-pcta__b{flex:0 0 auto;background:#111;color:#fff!important;padding:10px 18px;border-radius:6px;text-decoration:none!important;font-weight:600;white-space:nowrap}.msh-pcta__b:hover{opacity:.88}@media(max-width:520px){.msh-pcta__b{width:100%;text-align:center;box-sizing:border-box;white-space:normal}}</style>';
		}
		return $style . '<aside class="msh-pcta" data-msh-cta="' . esc_attr( $where ) . '"><p class="msh-pcta__t">' . esc_html( $copy ) . '</p><a class="msh-pcta__b" data-tbs-cta="post-' . esc_attr( $where ) . '" href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a></aside>';
	}
}

MSH_SEO_Post_CTA::init();
