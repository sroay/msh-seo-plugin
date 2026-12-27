<?php
/**
 * MSH Meta Tags - Output SEO meta tags in wp_head.
 *
 * @package MSH_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MSH_SEO_Meta_Tags {

    /**
     * Initialize hooks.
     */
    public static function init() {
        add_action( 'wp_head', array( __CLASS__, 'output_meta_tags' ), 1 );
        add_filter( 'document_title_parts', array( __CLASS__, 'filter_document_title' ) );
        add_filter( 'pre_get_document_title', array( __CLASS__, 'title_over_theme' ), 20 );

        // Remove WordPress default canonical to prevent duplicates
        remove_action( 'wp_head', 'rel_canonical' );

        // Remove Divi's canonical/OG output if the theme is active
        add_action( 'wp_head', array( __CLASS__, 'remove_conflicting_tags' ), 0 );
    }

    /**
     * Hook the search-engine ownership tags. Runs on EVERY site, including
     * one where Yoast or Rank Math owns the head and init() never runs.
     *
     * These tags are not SEO output and duplicate nothing: each is a token
     * that Google or Bing issued for this site's MSH connection, and another
     * plugin cannot print it because it never received it. Search Console
     * connect and instant indexing both rely on the tag being on the
     * homepage. Leaving it out alongside the other meta tags meant that a
     * site with Rank Math could never finish connecting.
     */
    public static function init_verification() {
        add_action( 'wp_head', array( __CLASS__, 'output_verification_tags' ), 1 );
    }

    /**
     * Print the Google and Bing site-verification tags, site-wide. Not gated
     * by the meta module toggle: turning meta tags off must not quietly
     * break site ownership.
     */
    public static function output_verification_tags() {
        $google_verification = get_option( 'msh_seo_google_site_verification', '' );
        if ( ! empty( $google_verification ) ) {
            printf( '<meta name="google-site-verification" content="%s" />' . "\n", esc_attr( $google_verification ) );
        }
        $bing_verification = get_option( 'msh_seo_bing_site_verification', '' );
        if ( ! empty( $bing_verification ) ) {
            printf( '<meta name="msvalidate.01" content="%s" />' . "\n", esc_attr( $bing_verification ) );
        }
    }

    /**
     * Remove meta tags from themes/plugins that conflict with MSH SEO.
     */
    public static function remove_conflicting_tags() {
        // WP core canonical — we output our own.
        remove_action( 'wp_head', 'rel_canonical' );

        // Divi theme canonical
        if ( function_exists( 'et_add_canonical' ) ) {
            remove_action( 'wp_head', 'et_add_canonical' );
        }

        // WP core robots — we handle it ourselves
        remove_filter( 'wp_robots', 'wp_robots_max_image_preview_large' );
    }

    /**
     * Output all meta tags.
     */
    public static function output_meta_tags() {
        // Verification tags are printed by output_verification_tags(), which
        // is hooked whether or not this method is.

        if ( ! get_option( 'msh_seo_enable_meta', true ) ) {
            return;
        }

        if ( is_singular() ) {
            $post = get_queried_object();
            if ( ! $post ) {
                return;
            }

            echo "\n<!-- MSH SEO -->\n";

            // Meta description
            $description = self::get_meta_description( $post );
            if ( $description ) {
                printf( '<meta name="description" content="%s" />' . "\n", esc_attr( $description ) );
            }

            // Canonical URL
            $canonical = self::get_canonical_url( $post );
            if ( $canonical ) {
                printf( '<link rel="canonical" href="%s" />' . "\n", esc_url( $canonical ) );
            }

            // Robots tag
            $robots = self::get_robots_tag( $post );
            if ( $robots ) {
                self::print_robots( $robots . ', max-image-preview:large' );
            }

            // Open Graph
            self::output_open_graph( $post );

            // Twitter Card
            self::output_twitter_card( $post );

            echo "<!-- /MSH SEO -->\n\n";

        } elseif ( is_home() ) {
            // Blog listing page (posts page)
            self::output_blog_page_meta();

        } elseif ( is_category() || is_tag() || is_author() || is_date() || is_archive() ) {
            // Archive pages — full meta output
            self::output_archive_meta();
        }
    }

    /**
     * Check if a stored description looks garbled (words concatenated without
     * spaces, typically caused by Divi shortcode stripping).
     *
     * Two words stuck together are one run of 13 letters or more with a
     * capital in the middle, like "HarderIntelligent". Until 1.6.7 the long
     * word and the capital could be two different words, so a good text with
     * "SaaS" and "automatically" in it was never shown.
     *
     * @param string $text The description to check.
     * @return bool True if the text appears garbled.
     */
    public static function is_garbled( $text ) {
        return 1 === preg_match( '/(?=[a-zA-Z]{13})[a-zA-Z]*[a-z][A-Z]/', $text );
    }

    /**
     * A stored description fit to print. One that somebody wrote or approved on
     * purpose always is (1.6.7), also with a name in it that looks like two words
     * stuck together. Texts from before 1.6.7 have no mark, but since 1.5.11 the
     * plugin remembers on which pages a person wrote the search words.
     *
     * @param int    $post_id The page or post.
     * @param string $text    The stored description, with its variables filled in.
     * @return bool
     */
    public static function is_usable( $post_id, $text ) {
        if ( empty( $text ) ) {
            return false;
        }
        return ! self::is_garbled( $text )
            || MSH_SEO_Page_SEO::is_marked( $post_id, (string) get_post_meta( $post_id, '_msh_seo_description', true ) )
            || '' !== (string) get_post_meta( $post_id, '_msh_seo_hand_edited_at', true );
    }

    /**
     * A variable of Yoast SEO (%%title%%), Rank Math (%title%) or All in One SEO
     * (#post_title). "50% off, 20% more" and "#leeds" have none.
     */
    const VARIABLE = '/%%?([a-z_]+)(\([^)]*\))?%%?|#(post_title|site_title|separator_sa|tagline|current_(?:year|month|day|date)|page_number|post_(?:content|excerpt_only|excerpt|date|day|month|year|link)|permalink|author_(?:name|first_name|last_name|bio|link|url)|categories|category_title|category_description|category|taxonomy_(?:title|description)|parent_title|(?:custom_field|tax_name)-[\w-]+)(?![\w-])/i';

    /**
     * The saved search title or description of a page, ready to print (1.6.7).
     *
     * One imported from another SEO plugin can hold its variables, like "Plumber
     * in Leeds %%sep%% %%sitename%%", and they were printed as they are.
     * Those every page has are filled in. With any other in it the words cannot be
     * used, and the page shows what it shows without them.
     *
     * @param int    $post_id The page or post.
     * @param string $key     _msh_seo_title or _msh_seo_description.
     * @return string
     */
    public static function words( $post_id, $key ) {
        return self::filled( (string) get_post_meta( $post_id, $key, true ), get_the_title( $post_id ) );
    }

    /**
     * The same for a product category (1.7.0).
     *
     * @param WP_Term $term The category.
     * @param string  $key  _msh_seo_title or _msh_seo_description.
     * @return string
     */
    private static function category_words( $term, $key ) {
        return self::filled( (string) get_term_meta( $term->term_id, $key, true ), $term->name );
    }

    /** The product category the visitor is on, or null. Its second page lists other products, so it is another one. */
    private static function product_category() {
        $term = is_tax( 'product_cat' ) && ! is_paged() ? get_queried_object() : null;
        return $term instanceof WP_Term ? $term : null;
    }

    /**
     * Saved words with their variables filled in, or '' when one of them is not known.
     *
     * @param string $text The words as they are saved.
     * @param string $name The name of the page or category.
     * @return string
     */
    private static function filled( $text, $name ) {
        $text = trim( $text );
        preg_match_all( self::VARIABLE, $text, $found );
        // "#tagline" or "#category" alone is a hashtag. All in One SEO's own titles have a code like #site_title beside it.
        if ( ! preg_grep( '/^%|_/', $found[0] ) ) {
            return $text;
        }
        $known = array(
            'title'        => $name,
            'post_title'   => $name,
            'sitename'     => get_bloginfo( 'name' ),
            'site_title'   => get_bloginfo( 'name' ),
            'sitedesc'     => get_bloginfo( 'description' ),
            'tagline'      => get_bloginfo( 'description' ),
            'sep'          => '-',
            'separator_sa' => '-',
            'page'         => '',
            'page_number'  => '',
            'currentyear'  => wp_date( 'Y' ),
            'current_year' => wp_date( 'Y' ),
        );
        $open = false;
        $text = preg_replace_callback(
            self::VARIABLE,
            static function ( $m ) use ( $known, &$open ) {
                $name = strtolower( empty( $m[3] ) ? $m[1] : $m[3] );
                if ( ! empty( $m[2] ) || ! isset( $known[ $name ] ) ) {
                    $open = true;
                    return '';
                }
                return $known[ $name ];
            },
            $text
        );
        if ( $open ) {
            return '';
        }
        return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) ), ' -' );
    }

    /**
     * The page behind the blog, or 0. WordPress keeps the old choice when the home
     * page is set back to the latest posts; until 1.6.7 the home page then took the
     * description and the address of that old page.
     *
     * @return int
     */
    private static function posts_page_id() {
        return 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;
    }

    /**
     * The page behind the WooCommerce shop, or null when this is another page.
     * WordPress shows the shop as a list of products, so the page's own search
     * title and description never reached it (1.6.7).
     *
     * @return WP_Post|null
     */
    private static function shop_page() {
        if ( ! function_exists( 'is_shop' ) || ! function_exists( 'wc_get_page_id' ) || ! is_shop() || is_search() ) {
            return null;
        }
        $id   = (int) wc_get_page_id( 'shop' );
        $page = $id > 0 ? get_post( $id ) : null;
        return $page instanceof WP_Post ? $page : null;
    }

    /**
     * Output meta tags for the blog listing page (is_home()).
     */
    private static function output_blog_page_meta() {
        echo "\n<!-- MSH SEO -->\n";

        $site_name   = get_bloginfo( 'name' );
        $description = get_bloginfo( 'description' );
        $blog_url    = self::blog_index_url();

        // If a static page is set as the posts page, use its meta
        $posts_page_id = self::posts_page_id();
        if ( $posts_page_id ) {
            $page_desc = self::words( $posts_page_id, '_msh_seo_description' );
            // Only use stored description if it's not garbled
            if ( self::is_usable( $posts_page_id, $page_desc ) ) {
                $description = $page_desc;
            }
        }

        if ( empty( $description ) ) {
            $description = sprintf( 'Read the latest articles from %s.', $site_name );
        }

        // Trim description
        $description = self::trim_description( $description );

        printf( '<meta name="description" content="%s" />' . "\n", esc_attr( $description ) );
        printf( '<link rel="canonical" href="%s" />' . "\n", esc_url( $blog_url ) );
        self::print_robots( 'index, follow, max-image-preview:large' );

        // OG tags
        printf( '<meta property="og:title" content="%s - Blog" />' . "\n", esc_attr( $site_name ) );
        printf( '<meta property="og:description" content="%s" />' . "\n", esc_attr( $description ) );
        printf( '<meta property="og:url" content="%s" />' . "\n", esc_url( $blog_url ) );
        echo '<meta property="og:type" content="website" />' . "\n";
        printf( '<meta property="og:site_name" content="%s" />' . "\n", esc_attr( $site_name ) );
        printf( '<meta property="og:locale" content="%s" />' . "\n", esc_attr( get_locale() ) );

        // Fallback OG image
        self::output_fallback_og_image();

        // Twitter card
        echo '<meta name="twitter:card" content="summary_large_image" />' . "\n";
        printf( '<meta name="twitter:title" content="%s - Blog" />' . "\n", esc_attr( $site_name ) );
        printf( '<meta name="twitter:description" content="%s" />' . "\n", esc_attr( $description ) );
        self::output_twitter_handle();
        self::output_fallback_twitter_image();

        echo "<!-- /MSH SEO -->\n\n";
    }

    /**
     * Output meta tags for archive pages (category, tag, author, date).
     */
    private static function output_archive_meta() {
        // Check noindex settings first
        $noindex = false;
        if ( is_date() && get_option( 'msh_seo_noindex_archives', false ) ) {
            $noindex = true;
        }
        if ( is_tag() && get_option( 'msh_seo_noindex_tags', false ) ) {
            $noindex = true;
        }
        if ( is_author() && get_option( 'msh_seo_noindex_author', false ) ) {
            $noindex = true;
        }
        // Category archives — use the general archives setting
        if ( is_category() && get_option( 'msh_seo_noindex_archives', false ) ) {
            $noindex = true;
        }

        echo "\n<!-- MSH SEO -->\n";

        $site_name = get_bloginfo( 'name' );
        $title       = '';
        $description = '';
        $canonical   = '';
        $own_title   = '';

        if ( is_category() ) {
            $cat         = get_queried_object();
            $title       = $cat->name;
            $description = ! empty( $cat->description ) ? $cat->description : sprintf( 'Articles about %s from %s.', $cat->name, $site_name );
            $canonical   = get_category_link( $cat->term_id );
        } elseif ( is_tag() ) {
            $tag         = get_queried_object();
            $title       = $tag->name;
            $description = ! empty( $tag->description ) ? $tag->description : sprintf( 'Articles tagged with %s on %s.', $tag->name, $site_name );
            $canonical   = get_tag_link( $tag->term_id );
        } elseif ( is_author() && is_object( get_queried_object() ) ) {
            // Not always a WP_User: plugins for guest authors have their own. An address of nobody has none.
            $author      = get_queried_object();
            $title       = $author->display_name;
            $description = sprintf( 'Articles by %s on %s.', $author->display_name, $site_name );
            $canonical   = get_author_posts_url( $author->ID );
        } elseif ( is_date() ) {
            if ( is_year() ) {
                $title = get_the_date( 'Y' );
            } elseif ( is_month() ) {
                $title = get_the_date( 'F Y' );
            } elseif ( is_day() ) {
                $title = get_the_date( 'F j, Y' );
            }
            $description = sprintf( 'Archive for %s on %s.', $title, $site_name );
            $canonical   = '';  // Let WP handle date archive URLs
        } elseif ( is_post_type_archive( MSH_SEO_Locations::POST_TYPE ) ) {
            // 1.6.3: the "Where we work" hub.
            $title       = MSH_SEO_Locations::hub_title();
            $description = MSH_SEO_Locations::hub_description();
            $canonical   = MSH_SEO_Locations::hub_url();
        } elseif ( ! is_paged() && self::shop_page() ) {
            // Only what somebody saved for the shop. Without that, nothing new.
            $shop  = self::shop_page();
            $words = self::words( $shop->ID, '_msh_seo_description' );
            // Written to stand alone, so the site's name is not put behind it again.
            $own_title = self::words( $shop->ID, '_msh_seo_title' );
            if ( self::is_usable( $shop->ID, $words ) ) {
                $description = $words;
            }
        } elseif ( self::product_category() ) {
            // Only what its owner approved in MSH. Without that, nothing new.
            $own_title   = self::category_words( self::product_category(), '_msh_seo_title' );
            $description = self::category_words( self::product_category(), '_msh_seo_description' );
        }

        // Trim description
        $description = self::trim_description( $description );

        // Meta description
        if ( $description ) {
            printf( '<meta name="description" content="%s" />' . "\n", esc_attr( $description ) );
        }

        // Canonical
        if ( $canonical ) {
            printf( '<link rel="canonical" href="%s" />' . "\n", esc_url( $canonical ) );
        }

        // Robots
        if ( $noindex ) {
            self::print_robots( 'noindex, follow' );
        } else {
            self::print_robots( 'index, follow, max-image-preview:large' );
        }

        // OG tags
        $og_title = '' !== $own_title ? $own_title : ( ! empty( $title ) ? $title . ' - ' . $site_name : $site_name );
        printf( '<meta property="og:title" content="%s" />' . "\n", esc_attr( $og_title ) );
        if ( $description ) {
            printf( '<meta property="og:description" content="%s" />' . "\n", esc_attr( $description ) );
        }
        if ( $canonical ) {
            printf( '<meta property="og:url" content="%s" />' . "\n", esc_url( $canonical ) );
        }
        echo '<meta property="og:type" content="website" />' . "\n";
        printf( '<meta property="og:site_name" content="%s" />' . "\n", esc_attr( $site_name ) );
        printf( '<meta property="og:locale" content="%s" />' . "\n", esc_attr( get_locale() ) );

        // Fallback OG image
        self::output_fallback_og_image();

        // Twitter card
        echo '<meta name="twitter:card" content="summary_large_image" />' . "\n";
        printf( '<meta name="twitter:title" content="%s" />' . "\n", esc_attr( $og_title ) );
        if ( $description ) {
            printf( '<meta name="twitter:description" content="%s" />' . "\n", esc_attr( $description ) );
        }
        self::output_twitter_handle();
        self::output_fallback_twitter_image();

        echo "<!-- /MSH SEO -->\n\n";
    }

    /**
     * Get the SEO title from post meta or fall back to post title.
     *
     * @param WP_Post $post The post object.
     * @return string
     */
    private static function get_seo_title( $post ) {
        $seo_title = self::words( $post->ID, '_msh_seo_title' );
        if ( ! empty( $seo_title ) ) {
            return $seo_title;
        }

        // For front page, use site name instead of "Home"
        if ( is_front_page() ) {
            $site_name = get_bloginfo( 'name' );
            $tagline   = get_bloginfo( 'description' );
            return $tagline ? $site_name . ' - ' . $tagline : $site_name;
        }

        return get_the_title( $post );
    }

    /**
     * Get meta description from post meta or excerpt.
     * Returns 150-160 character description optimized for SERP display.
     *
     * @param WP_Post $post The post object.
     * @return string
     */
    private static function get_meta_description( $post ) {
        // Check for a stored (manually set or auto-generated) description.
        $stored_desc = self::words( $post->ID, '_msh_seo_description' );

        // Use stored description ONLY if it exists and isn't garbled.
        // Garbled descriptions were created by old auto-fix that concatenated
        // words when stripping Divi shortcodes (e.g. "BELIEVEWork").
        if ( self::is_usable( $post->ID, $stored_desc ) ) {
            // Stored description is clean — use it directly (it's already plain text).
            $desc = self::trim_description( $stored_desc );
            return $desc;
        }

        // Fall through to content extraction.
        $desc = $post->post_excerpt;

        if ( empty( $desc ) ) {
            $desc = $post->post_content;
        }

        // Replace ALL shortcode-like tags with spaces.
        // This prevents "[/et_pb_text][et_pb_text]" from concatenating words.
        $desc = preg_replace( '/\[[^\]]*\]/', ' ', $desc );

        // Add spaces after closing HTML tags before stripping them.
        // This prevents "word1</p><p>word2" becoming "word1word2".
        $desc = preg_replace( '/>(\s*)/', '> ', $desc );

        $desc = wp_strip_all_tags( trim( $desc ) );

        // Remove Table of Contents text that often appears at the start.
        $desc = preg_replace( '/^Table of Contents\s*(Show|Hide)?\s*((\d+(\.\d+)*\s+[^\d]+\s*)+)/i', '', $desc );
        $desc = preg_replace( '/^Table of Contents\s*/i', '', $desc );

        // Clean up excessive whitespace.
        $desc = preg_replace( '/\s+/', ' ', trim( $desc ) );

        // For front page with no content, use tagline.
        if ( empty( $desc ) && is_front_page() ) {
            $desc = get_bloginfo( 'description' );
        }

        // Trim to 160 characters at word boundary.
        $desc = self::trim_description( $desc );

        return $desc;
    }

    /**
     * Trim a description to 160 characters at a word boundary.
     *
     * @param string $desc The description text.
     * @return string
     */
    private static function trim_description( $desc ) {
        if ( mb_strlen( $desc ) > 160 ) {
            $desc = mb_substr( $desc, 0, 157 );
            // Cut at last word boundary
            $last_space = mb_strrpos( $desc, ' ' );
            if ( $last_space > 120 ) {
                $desc = mb_substr( $desc, 0, $last_space );
            }
            $desc .= '...';
        }
        return $desc;
    }

    /**
     * The address of the blog listing page the visitor is on.
     *
     * Was `get_permalink( get_option( 'page_for_posts' ) )`. When the latest
     * posts ARE the front page, page_for_posts is 0, and get_permalink(0)
     * falls back to the global $post — the first post in the listing. So the
     * blog index told search engines it was a duplicate of its first article
     * (marketingsohigh.com/blog/ → /blog/gtm-google-tag-manager-guide/,
     * blog.kompense.com/ → /automated-price-monitoring-competitors/, and every
     * /page/N/ → that page's first post), and they dropped the one page that
     * links to every post. Seen live 2026-10-05.
     *
     * Page 2 and beyond point at themselves: each lists different posts, so
     * none is a copy of page 1.
     *
     * @return string
     */
    private static function blog_index_url() {
        $paged = max( 1, (int) get_query_var( 'paged' ) );
        if ( $paged > 1 ) {
            // get_pagenum_link keeps the visit's query string (?utm_source=…);
            // a canonical carries none of it.
            return strtok( get_pagenum_link( $paged, false ), '?' );
        }
        $posts_page_id = self::posts_page_id();
        $url           = $posts_page_id ? get_permalink( $posts_page_id ) : '';
        return $url ? $url : home_url( '/' );
    }

    /**
     * Get the canonical URL for a post.
     *
     * @param WP_Post $post The post object.
     * @return string
     */
    private static function get_canonical_url( $post ) {
        // 1.6.2: MSH may point a page's canonical elsewhere (msh-seo/v2/content seo.canonical).
        $set = (string) get_post_meta( $post->ID, '_msh_seo_canonical', true );
        if ( '' !== $set && preg_match( '#^https?://#', $set ) ) {
            return $set;
        }
        return get_permalink( $post );
    }

    /**
     * Print the robots meta tag, unless the site is set to discourage search
     * engines (Settings > Reading). WordPress itself prints "noindex, nofollow"
     * then; ours said "index, follow" next to it, so a staging or private
     * site carried two robots tags that contradicted each other (1.6.5).
     *
     * @param string $content The robots directives.
     */
    private static function print_robots( $content ) {
        if ( '0' === (string) get_option( 'blog_public' ) ) {
            return;
        }
        printf( '<meta name="robots" content="%s" />' . "\n", esc_attr( $content ) );
    }

    /**
     * Build the robots meta tag value.
     *
     * @param WP_Post $post The post object.
     * @return string
     */
    private static function get_robots_tag( $post ) {
        $noindex  = get_post_meta( $post->ID, '_msh_seo_noindex', true );
        $nofollow = get_post_meta( $post->ID, '_msh_seo_nofollow', true );

        return ( $noindex ? 'noindex' : 'index' ) . ', ' . ( $nofollow ? 'nofollow' : 'follow' );
    }

    /**
     * Output Open Graph meta tags.
     *
     * @param WP_Post $post The post object.
     */
    private static function output_open_graph( $post ) {
        $title       = self::get_seo_title( $post );
        $description = self::get_meta_description( $post );
        $url         = get_permalink( $post );
        $type        = is_front_page() ? 'website' : 'article';

        printf( '<meta property="og:title" content="%s" />' . "\n", esc_attr( $title ) );
        printf( '<meta property="og:description" content="%s" />' . "\n", esc_attr( $description ) );
        printf( '<meta property="og:url" content="%s" />' . "\n", esc_url( $url ) );
        printf( '<meta property="og:type" content="%s" />' . "\n", esc_attr( $type ) );
        printf( '<meta property="og:site_name" content="%s" />' . "\n", esc_attr( get_bloginfo( 'name' ) ) );
        printf( '<meta property="og:locale" content="%s" />' . "\n", esc_attr( get_locale() ) );

        $og_set = (string) get_post_meta( $post->ID, '_msh_seo_og_image', true );
        $image  = 0 === strpos( $og_set, 'https://' ) ? $og_set : get_the_post_thumbnail_url( $post, 'large' );
        if ( $image ) {
            printf( '<meta property="og:image" content="%s" />' . "\n", esc_url( $image ) );
            // Get image dimensions for proper social preview
            $thumb_id = get_post_thumbnail_id( $post );
            if ( $thumb_id ) {
                $img_data = wp_get_attachment_image_src( $thumb_id, 'large' );
                if ( $img_data ) {
                    printf( '<meta property="og:image:width" content="%d" />' . "\n", absint( $img_data[1] ) );
                    printf( '<meta property="og:image:height" content="%d" />' . "\n", absint( $img_data[2] ) );
                }
            }
        } else {
            // Fallback to site logo
            self::output_fallback_og_image();
        }

        if ( 'article' === $type ) {
            printf( '<meta property="article:published_time" content="%s" />' . "\n", esc_attr( get_the_date( 'c', $post ) ) );
            printf( '<meta property="article:modified_time" content="%s" />' . "\n", esc_attr( get_the_modified_date( 'c', $post ) ) );
        }
    }

    /**
     * Output a fallback OG image using the site logo or custom logo.
     */
    private static function output_fallback_og_image() {
        // Try custom logo first
        $custom_logo_id = get_theme_mod( 'custom_logo' );
        if ( $custom_logo_id ) {
            $logo_url = wp_get_attachment_image_url( $custom_logo_id, 'full' );
            if ( $logo_url ) {
                printf( '<meta property="og:image" content="%s" />' . "\n", esc_url( $logo_url ) );
                return;
            }
        }

        // Try site icon
        $site_icon_id = get_option( 'site_icon' );
        if ( $site_icon_id ) {
            $icon_url = wp_get_attachment_image_url( $site_icon_id, 'full' );
            if ( $icon_url ) {
                printf( '<meta property="og:image" content="%s" />' . "\n", esc_url( $icon_url ) );
                return;
            }
        }
    }

    /**
     * Output a fallback Twitter image using the site logo.
     */
    private static function output_fallback_twitter_image() {
        $custom_logo_id = get_theme_mod( 'custom_logo' );
        if ( $custom_logo_id ) {
            $logo_url = wp_get_attachment_image_url( $custom_logo_id, 'full' );
            if ( $logo_url ) {
                printf( '<meta name="twitter:image" content="%s" />' . "\n", esc_url( $logo_url ) );
                return;
            }
        }

        $site_icon_id = get_option( 'site_icon' );
        if ( $site_icon_id ) {
            $icon_url = wp_get_attachment_image_url( $site_icon_id, 'full' );
            if ( $icon_url ) {
                printf( '<meta name="twitter:image" content="%s" />' . "\n", esc_url( $icon_url ) );
                return;
            }
        }
    }

    /**
     * Output Twitter Card meta tags.
     *
     * @param WP_Post $post The post object.
     */
    private static function output_twitter_card( $post ) {
        $title       = self::get_seo_title( $post );
        $description = self::get_meta_description( $post );
        $image       = get_the_post_thumbnail_url( $post, 'large' );

        echo '<meta name="twitter:card" content="summary_large_image" />' . "\n";
        printf( '<meta name="twitter:title" content="%s" />' . "\n", esc_attr( $title ) );
        printf( '<meta name="twitter:description" content="%s" />' . "\n", esc_attr( $description ) );

        // Twitter site/creator from settings
        self::output_twitter_handle();

        if ( $image ) {
            printf( '<meta name="twitter:image" content="%s" />' . "\n", esc_url( $image ) );
        } else {
            // Fallback to site logo
            self::output_fallback_twitter_image();
        }
    }

    /**
     * Output twitter:site and twitter:creator handles if configured.
     */
    private static function output_twitter_handle() {
        $twitter_handle = get_option( 'msh_seo_twitter_handle', '' );
        if ( ! empty( $twitter_handle ) ) {
            $handle = '@' . ltrim( $twitter_handle, '@' );
            printf( '<meta name="twitter:site" content="%s" />' . "\n", esc_attr( $handle ) );
            printf( '<meta name="twitter:creator" content="%s" />' . "\n", esc_attr( $handle ) );
        }
    }

    /**
     * The title saved for the page the visitor is on, or ''.
     *
     * The posts page is a page with a saved title too. Until 1.6.6 only its
     * description was used, and the blog of a site was called "Blog".
     *
     * @return string
     */
    private static function own_title() {
        if ( self::product_category() ) {
            return self::category_words( self::product_category(), '_msh_seo_title' );
        }
        $post = is_singular() || is_home() ? get_queried_object() : self::shop_page();
        return $post instanceof WP_Post ? self::words( $post->ID, '_msh_seo_title' ) : '';
    }

    /**
     * Some themes, Divi for one, answer before WordPress puts a title together, so
     * filter_document_title() was never asked and a saved title never shown
     * (1.6.7). Where nobody answered, nothing changes here. A title without the
     * page's name in it is no theme's: a plugin shows many things on one page then,
     * a house or an event each, and gives every one a title of its own.
     *
     * @param string $title What the theme says, or ''.
     * @return string
     */
    public static function title_over_theme( $title ) {
        $own = '' === (string) $title ? '' : self::own_title();
        if ( '' === $own ) {
            return $title;
        }
        if ( is_singular() && ! is_front_page() ) {
            $name = self::letters( (string) single_post_title( '', false ) );
            if ( '' !== $name && false === strpos( self::letters( $title ), $name ) ) {
                return $title;
            }
        }
        $number = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
        /* translators: %s: page number */
        return esc_html( $number > 1 ? $own . ' - ' . sprintf( __( 'Page %s', 'default' ), $number ) : $own ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WordPress' own sentence, which it has in every language.
    }

    /** Letters and figures only: themes turn quotes and dashes into others. */
    private static function letters( $text ) {
        return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ), 'UTF-8' ) );
    }

    /**
     * Filter the document title to use MSH SEO title if set.
     *
     * @param array $title_parts The document title parts.
     * @return array
     */
    public static function filter_document_title( $title_parts ) {
        $seo_title = self::own_title();
        if ( '' !== $seo_title ) {
            // A SERP title is written to fit Google's ~60 characters on its
            // own. Appending " – Site Name" pushed every one past the cut.
            return array( 'title' => $seo_title ) + array_intersect_key( $title_parts, array( 'page' => 1 ) );
        }

        return $title_parts;
    }
}

// Hooks are registered from msh-seo.php on plugins_loaded: init_verification()
// on every site, init() (which includes the document_title_parts filter) only
// when no other SEO plugin owns the head. The title filter used to be added
// here, at file load, so it stayed on even when MSH SEO had stood down.
