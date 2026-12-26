<?php
/**
 * MSH Schema Markup Generator
 *
 * Outputs JSON-LD structured data for posts, pages, and archives.
 * Auto-detects FAQ and HowTo content patterns and generates the
 * appropriate schema types. Always includes Organization, WebSite,
 * and BreadcrumbList where applicable.
 *
 * @package MSH_SEO
 * @since   0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MSH_SEO_Schema {

    /**
     * Register wp_head hook at priority 2 (after meta tags at priority 1).
     *
     * @return void
     */
    public static function init() {
        add_action( 'wp_head', array( __CLASS__, 'output_schema' ), 2 );
    }

    /**
     * Build and output the JSON-LD script tag with a @graph array.
     *
     * @return void
     */
    public static function output_schema() {
        // 1.6.5: stand down like the titles, meta tags, sitemap and breadcrumbs
        // do when Yoast, Rank Math or another SEO plugin is active. This was
        // hooked unconditionally, so with Yoast every post carried two article
        // graphs (Yoast's Article plus ours), the duplicate structured data the
        // readme promised could not happen. Same switch, same filter.
        if ( class_exists( 'MSH_SEO_Conflicts' ) && ! MSH_SEO_Conflicts::should_output() ) {
            return;
        }

        // A WooCommerce product page gets its Product block from
        // MSH_SEO_WooCommerce::output_product_schema (wp_head, 3). Printing it
        // here as well gave every product page two identical Product blocks
        // (1.6.5).
        if ( function_exists( 'is_product' ) && is_product() && class_exists( 'MSH_SEO_WooCommerce' ) ) {
            if ( MSH_SEO_WooCommerce::get_product_schema( get_the_ID() ) ) {
                return;
            }
        }

        $graph = array();

        // 1.6.3: a location page carries the graph MSH built for it (Service,
        // areaServed, breadcrumbs, FAQ). Print that once and leave out the
        // defaults that would repeat it. Empty for every other page, and for a
        // location with no stored schema, which keeps the default output.
        $location_nodes = is_singular() ? MSH_SEO_Locations::stored_schema_nodes( get_queried_object() ) : array();

        // Organization schema on every page (lightweight, expected by Google),
        // unless the stored graph already names the organization.
        if ( ! $location_nodes || ! MSH_SEO_Locations::nodes_have_type( $location_nodes, 'Organization' ) ) {
            $graph[] = self::get_organization_schema();
        }

        // WebSite + SearchAction on the homepage only.
        if ( is_front_page() || is_home() ) {
            $graph[] = self::get_website_schema();
        }

        // BreadcrumbList on every page except the homepage.
        if ( ! is_front_page() && ! $location_nodes ) {
            $breadcrumb = self::get_breadcrumb_schema();
            if ( $breadcrumb ) {
                $graph[] = $breadcrumb;
            }
        }

        // Single post / page schemas.
        if ( is_singular() ) {
            $post = get_queried_object();

            if ( $post instanceof WP_Post && $location_nodes ) {
                foreach ( $location_nodes as $node ) {
                    $graph[] = $node;
                }
            } elseif ( $post instanceof WP_Post ) {
                $schemas = self::get_single_schemas( $post );
                foreach ( $schemas as $schema ) {
                    $graph[] = $schema;
                }
                // 1.6.2: JSON-LD MSH sent with the page (msh-seo/v2/content seo.schema),
                // e.g. Service with areaServed. Validated on write; plain data only.
                $extra = json_decode( (string) get_post_meta( $post->ID, '_msh_seo_schema_json', true ), true );
                if ( is_array( $extra ) ) {
                    foreach ( $extra as $node ) {
                        if ( is_array( $node ) && isset( $node['@type'] ) ) {
                            $graph[] = $node;
                        }
                    }
                }
            }
        }

        // Remove any null entries.
        $graph = array_filter( $graph );

        if ( empty( $graph ) ) {
            return;
        }

        $output = array(
            '@context' => 'https://schema.org',
            '@graph'   => array_values( $graph ),
        );

        // JSON_HEX_TAG writes < and > as \u003C and \u003E, so a post title or
        // excerpt that contains "</script>" cannot end the script element early.
        $json = wp_json_encode( $output, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );

        if ( ! $json ) {
            return;
        }

        wp_print_inline_script_tag( $json, array( 'type' => 'application/ld+json' ) );
    }

    /**
     * Determine schema types for a single post or page.
     *
     * Priority:
     *  1. User-chosen _msh_seo_schema_type override.
     *  2. Auto-detect FAQ patterns  -> FAQPage
     *  3. Auto-detect HowTo patterns -> HowTo
     *  4. Default Article / BlogPosting.
     *
     * @param WP_Post $post The current post object.
     * @return array Array of schema arrays.
     */
    /**
     * Whether the post body already holds a FAQPage JSON-LD block.
     *
     * @param string $content Raw post content.
     * @return bool
     */
    public static function content_has_inline_faq_schema( $content ) {
        if ( false === stripos( (string) $content, 'application/ld+json' ) ) {
            return false;
        }
        return (bool) preg_match( '/<script[^>]*application\/ld\+json[^>]*>(?:(?!<\/script>)[\s\S])*?"@type"\s*:\s*"FAQPage"/i', (string) $content );
    }

    private static function get_single_schemas( WP_Post $post ) {
        $schemas = array();
        $content = $post->post_content;

        // Check for user override. The Schema panel saves 'FAQPage', 'HowTo' and 'none'; until 1.6.7 only 'faq' and
        // 'howto' were known here, so a choice of FAQ took that markup away, and "None" switched nothing off.
        $override = strtolower( (string) get_post_meta( $post->ID, '_msh_seo_schema_type', true ) );
        $override = 'faqpage' === $override ? 'faq' : $override;
        if ( 'none' === $override ) {
            return array();
        }

        // MSH's content pipeline writes its own FAQPage JSON-LD into the post
        // body. A second FAQPage here made every such post carry two, which
        // Google reports as duplicate structured data.
        $inline_faq = self::content_has_inline_faq_schema( $content );

        if ( 'faq' === $override && $inline_faq ) {
            // The body already carries it.
        } elseif ( 'faq' === $override ) {
            $faq = self::get_faq_schema( $post );
            if ( $faq ) {
                $schemas[] = $faq;
            }
        } elseif ( 'howto' === $override ) {
            $howto = self::get_howto_schema( $post );
            if ( $howto ) {
                $schemas[] = $howto;
            }
        } elseif ( ! empty( $override ) ) {
            // A specific override that is not faq/howto — fall through to article.
        }

        // Auto-detect only when there is no override.
        if ( empty( $schemas ) && empty( $override ) ) {
            $faq_items   = self::extract_faq_items( $content );
            $howto_steps = self::extract_howto_steps( $content );

            if ( $inline_faq && count( $faq_items ) >= 2 ) {
                // The body carries the FAQPage; this post is a FAQ, not a HowTo.
            } elseif ( count( $faq_items ) >= 2 ) {
                $schemas[] = self::get_faq_schema( $post, $faq_items );
            } elseif ( count( $howto_steps ) >= 2 ) {
                $schemas[] = self::get_howto_schema( $post, $howto_steps );
            }
        }

        // A page of the site is a page, not an article. Pages MSH wrote itself keep theirs, and so does a page
        // whose owner chose Article or BlogPosting in the Schema panel.
        $chosen    = in_array( $override, array( 'article', 'blogposting' ), true );
        $is_page   = 'page' === $post->post_type && ! $chosen && '' === (string) get_post_meta( $post->ID, MSH_SEO_Content::META_ID, true );
        $schemas[] = $is_page ? self::get_page_schema( $post ) : self::get_article_schema( $post );

        return $schemas;
    }

    // ------------------------------------------------------------------
    // Individual schema builders
    // ------------------------------------------------------------------

    /**
     * WebPage schema for a page of the site: home, services, contact and so on (1.6.6). They were all called an Article,
     * with an author and a word count, which tells search engines and AI assistants the wrong thing.
     *
     * @param WP_Post $post The page.
     * @return array Schema array.
     */
    private static function get_page_schema( WP_Post $post ) {
        $types = array( 'about_page' => 'AboutPage', 'contact_page' => 'ContactPage' );
        $kind  = MSH_SEO_Page_Types::detect_page_type( $post->ID );
        $url   = esc_url( get_permalink( $post ) );
        $home  = esc_url( home_url( '/' ) );
        $title = MSH_SEO_Meta_Tags::words( $post->ID, '_msh_seo_title' );

        $schema = array(
            '@type'        => $types[ $kind ] ?? 'WebPage',
            '@id'          => $url . '#webpage',
            'url'          => $url,
            'name'         => wp_strip_all_tags( $title ? $title : get_the_title( $post ) ),
            'isPartOf'     => array( '@type' => 'WebSite', '@id' => $home . '#website', 'name' => wp_strip_all_tags( get_bloginfo( 'name' ) ), 'url' => $home ),
            'dateModified' => get_the_modified_date( 'c', $post ),
            'inLanguage'   => get_bloginfo( 'language' ),
        );
        if ( in_array( $kind, array( 'homepage', 'about_page', 'contact_page' ), true ) ) {
            $schema['about'] = array( '@id' => $home . '#organization' );
        }
        $description = MSH_SEO_Meta_Tags::words( $post->ID, '_msh_seo_description' );
        if ( $description ) {
            $schema['description'] = wp_strip_all_tags( $description );
        }
        $image_url = self::get_post_image_url( $post->ID );
        if ( $image_url ) {
            $schema['primaryImageOfPage'] = array( '@type' => 'ImageObject', 'url' => esc_url( $image_url ) );
        }
        return $schema;
    }

    /**
     * Generate Article or BlogPosting schema.
     *
     * @param WP_Post $post The post object.
     * @return array Schema array.
     */
    private static function get_article_schema( WP_Post $post ) {
        $type = ( 'post' === $post->post_type ) ? 'BlogPosting' : 'Article';

        $schema = array(
            '@type'         => $type,
            '@id'           => esc_url( get_permalink( $post ) ) . '#article',
            'headline'      => esc_html( get_the_title( $post ) ),
            'datePublished' => get_the_date( 'c', $post ),
            'dateModified'  => get_the_modified_date( 'c', $post ),
            'mainEntityOfPage' => array(
                '@type' => 'WebPage',
                '@id'   => esc_url( get_permalink( $post ) ),
            ),
            'publisher'     => array(
                '@type' => 'Organization',
                '@id'   => esc_url( home_url( '/' ) ) . '#organization',
                'name'  => esc_html( get_bloginfo( 'name' ) ),
                'url'   => esc_url( home_url( '/' ) ),
            ),
        );

        // The same profile links as the site-wide Organization, so the
        // publisher of every article is the same entity answer engines see.
        $publisher_same_as = self::social_profile_urls();
        if ( ! empty( $publisher_same_as ) ) {
            $schema['publisher']['sameAs'] = $publisher_same_as;
        }

        // Author. On a founder-run site the author IS the founder: give the
        // Person a job title and profile links, the signals answer engines use
        // to decide who is speaking.
        $author = get_userdata( $post->post_author );
        if ( $author ) {
            $schema['author'] = array(
                '@type' => 'Person',
                'name'  => esc_html( $author->display_name ),
                'url'   => esc_url( get_author_posts_url( $author->ID ) ),
            );
            $founder = get_option( 'msh_seo_founder', array() );
            if ( is_array( $founder ) && ! empty( $founder['name'] ) ) {
                $schema['author']['name'] = esc_html( $founder['name'] );
                if ( ! empty( $founder['job_title'] ) ) {
                    $schema['author']['jobTitle'] = esc_html( $founder['job_title'] );
                }
                if ( ! empty( $founder['same_as'] ) && is_array( $founder['same_as'] ) ) {
                    $schema['author']['sameAs'] = array_values( array_map( 'esc_url_raw', $founder['same_as'] ) );
                }
                $schema['author']['worksFor'] = array( '@id' => esc_url( home_url( '/' ) ) . '#organization' );
            }
        }

        // Featured image.
        $image_url = self::get_post_image_url( $post->ID );
        if ( $image_url ) {
            $schema['image'] = esc_url( $image_url );
        }

        // Word count.
        $word_count = str_word_count( wp_strip_all_tags( $post->post_content ) );
        if ( $word_count > 0 ) {
            $schema['wordCount'] = $word_count;
        }

        // Description from SEO meta or excerpt.
        $description = MSH_SEO_Meta_Tags::words( $post->ID, '_msh_seo_description' );
        if ( empty( $description ) ) {
            $description = get_the_excerpt( $post );
        }
        if ( empty( $description ) ) {
            $description = $post->post_content;
        }
        if ( ! empty( $description ) ) {
            // Strip shortcodes (including Divi page builder shortcodes).
            $description = strip_shortcodes( $description );
            $description = preg_replace( '/\[et_pb_[^\]]*\]/', '', $description );
            $description = preg_replace( '/\[\/et_pb_[^\]]*\]/', '', $description );
            $description = wp_strip_all_tags( trim( $description ) );
            $description = wp_trim_words( $description, 25, '...' );
        }
        if ( ! empty( $description ) ) {
            $schema['description'] = esc_html( $description );
        }

        // AEO: mark the focus keyword as the entity this article is "about" and
        // expose it as keywords — helps answer engines map the page to a topic.
        // NOTE: JSON-LD is not an HTML context — wp_json_encode() handles all
        // escaping. esc_html() here would bake literal entities (&amp;) into
        // the values answer engines read.
        $focus_keyword = get_post_meta( $post->ID, '_msh_seo_focus_keyword', true );
        if ( ! empty( $focus_keyword ) ) {
            $clean_kw           = wp_strip_all_tags( (string) $focus_keyword );
            $schema['about']    = array(
                '@type' => 'Thing',
                'name'  => $clean_kw,
            );
            $schema['keywords'] = $clean_kw;
        }

        // AEO: Speakable — point voice/answer engines at the quotable answer
        // block, but only when the post actually contains one ([msh_seo_answer]
        // shortcode, the msh-seo/answer block, or raw .msh-answer markup).
        if ( false !== strpos( $post->post_content, 'msh_seo_answer' ) || false !== strpos( $post->post_content, 'msh-answer' ) || false !== strpos( $post->post_content, 'msh-seo/answer' ) ) {
            $schema['speakable'] = array(
                '@type'       => 'SpeakableSpecification',
                'cssSelector' => array( '.msh-answer' ),
            );
        }

        return $schema;
    }

    /**
     * Generate FAQPage schema.
     *
     * @param WP_Post    $post  The post object.
     * @param array|null $items Pre-extracted FAQ items or null to extract now.
     * @return array|null Schema array or null if no items found.
     */
    private static function get_faq_schema( WP_Post $post, $items = null ) {
        if ( null === $items ) {
            $items = self::extract_faq_items( self::without_block_marks( $post ) );
        }

        if ( empty( $items ) ) {
            return null;
        }

        $main_entity = array();
        foreach ( $items as $item ) {
            $main_entity[] = array(
                '@type'          => 'Question',
                'name'           => esc_html( $item['question'] ),
                'acceptedAnswer' => array(
                    '@type' => 'Answer',
                    'text'  => wp_kses_post( $item['answer'] ),
                ),
            );
        }

        return array(
            '@type'      => 'FAQPage',
            '@id'        => esc_url( get_permalink( $post ) ) . '#faq',
            'mainEntity' => $main_entity,
        );
    }

    /**
     * Generate HowTo schema.
     *
     * @param WP_Post    $post  The post object.
     * @param array|null $steps Pre-extracted steps or null to extract now.
     * @return array|null Schema array or null if no steps found.
     */
    private static function get_howto_schema( WP_Post $post, $steps = null ) {
        if ( null === $steps ) {
            $steps = self::extract_howto_steps( self::without_block_marks( $post ) );
        }

        if ( empty( $steps ) ) {
            return null;
        }

        $step_items = array();
        foreach ( $steps as $index => $step ) {
            $step_items[] = array(
                '@type'    => 'HowToStep',
                'position' => $index + 1,
                'name'     => esc_html( $step['name'] ),
                'text'     => wp_kses_post( $step['text'] ),
            );
        }

        return array(
            '@type' => 'HowTo',
            '@id'   => esc_url( get_permalink( $post ) ) . '#howto',
            'name'  => esc_html( get_the_title( $post ) ),
            'step'  => $step_items,
        );
    }

    /**
     * Generate BreadcrumbList schema from the page hierarchy / categories.
     *
     * @return array|null Schema array or null if on homepage.
     */
    private static function get_breadcrumb_schema() {
        $items = array();

        // Home is always first.
        $items[] = array(
            '@type'    => 'ListItem',
            'position' => 1,
            'name'     => esc_html__( 'Home', 'msh-seo' ),
            'item'     => esc_url( home_url( '/' ) ),
        );

        $position = 2;

        if ( is_singular() ) {
            $post = get_queried_object();

            // For posts, add the primary category.
            if ( $post instanceof WP_Post && 'post' === $post->post_type ) {
                $categories = get_the_category( $post->ID );
                if ( ! empty( $categories ) ) {
                    $cat = $categories[0];
                    // Add parent categories first.
                    $ancestors = get_ancestors( $cat->term_id, 'category' );
                    $ancestors = array_reverse( $ancestors );
                    foreach ( $ancestors as $ancestor_id ) {
                        $ancestor_cat = get_category( $ancestor_id );
                        if ( $ancestor_cat && ! is_wp_error( $ancestor_cat ) ) {
                            $items[] = array(
                                '@type'    => 'ListItem',
                                'position' => $position++,
                                'name'     => esc_html( $ancestor_cat->name ),
                                'item'     => esc_url( get_category_link( $ancestor_cat->term_id ) ),
                            );
                        }
                    }
                    $items[] = array(
                        '@type'    => 'ListItem',
                        'position' => $position++,
                        'name'     => esc_html( $cat->name ),
                        'item'     => esc_url( get_category_link( $cat->term_id ) ),
                    );
                }
            }

            // 1.6.3: locations sit under their hub (Home > Where we work > City).
            if ( $post instanceof WP_Post && MSH_SEO_Locations::POST_TYPE === $post->post_type && MSH_SEO_Locations::hub_url() ) {
                $items[] = array(
                    '@type'    => 'ListItem',
                    'position' => $position++,
                    'name'     => esc_html( MSH_SEO_Locations::hub_title() ),
                    'item'     => esc_url( MSH_SEO_Locations::hub_url() ),
                );
            }

            // For hierarchical pages, add parent pages.
            if ( $post instanceof WP_Post && is_post_type_hierarchical( $post->post_type ) && $post->post_parent ) {
                $parent_ids = get_post_ancestors( $post->ID );
                $parent_ids = array_reverse( $parent_ids );
                foreach ( $parent_ids as $parent_id ) {
                    $items[] = array(
                        '@type'    => 'ListItem',
                        'position' => $position++,
                        'name'     => esc_html( get_the_title( $parent_id ) ),
                        'item'     => esc_url( get_permalink( $parent_id ) ),
                    );
                }
            }

            // Current page (no item URL for the last breadcrumb per Google spec).
            if ( $post instanceof WP_Post ) {
                $items[] = array(
                    '@type'    => 'ListItem',
                    'position' => $position,
                    'name'     => esc_html( get_the_title( $post ) ),
                );
            }
        } elseif ( is_category() || is_tag() || is_tax() ) {
            $term = get_queried_object();
            if ( $term instanceof WP_Term ) {
                $items[] = array(
                    '@type'    => 'ListItem',
                    'position' => $position,
                    'name'     => esc_html( $term->name ),
                );
            }
        } elseif ( is_search() ) {
            $items[] = array(
                '@type'    => 'ListItem',
                'position' => $position,
                'name'     => esc_html__( 'Search Results', 'msh-seo' ),
            );
        }

        if ( count( $items ) < 2 ) {
            return null;
        }

        return array(
            '@type'           => 'BreadcrumbList',
            '@id'             => esc_url( home_url( add_query_arg( array() ) ) ) . '#breadcrumb',
            'itemListElement' => $items,
        );
    }

    /**
     * The brand's profile URLs (LinkedIn, X, GitHub…) from the settings screen
     * or the MSH dashboard — one list, used wherever the Organization appears.
     *
     * @return array<int,string>
     */
    private static function social_profile_urls() {
        $profiles = get_option( 'msh_seo_social_profiles', array() );
        if ( is_string( $profiles ) ) {
            $profiles = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $profiles ) ) );
        }
        $same_as = array();
        if ( ! empty( $profiles ) && is_array( $profiles ) ) {
            foreach ( $profiles as $profile ) {
                $u = esc_url_raw( $profile );
                if ( $u ) {
                    $same_as[] = $u;
                }
            }
        }
        return array_values( $same_as );
    }

    /**
     * Generate Organization schema from WordPress site settings.
     *
     * @return array Schema array.
     */
    private static function get_organization_schema() {
        $schema = array(
            '@type' => 'Organization',
            '@id'   => esc_url( home_url( '/' ) ) . '#organization',
            'name'  => esc_html( get_bloginfo( 'name' ) ),
            'url'   => esc_url( home_url( '/' ) ),
        );

        $description = get_bloginfo( 'description' );
        if ( ! empty( $description ) ) {
            $schema['description'] = esc_html( $description );
        }

        // Use the site icon as logo if available.
        $site_icon_id = get_option( 'site_icon' );
        if ( $site_icon_id ) {
            $icon_url = wp_get_attachment_image_url( $site_icon_id, 'full' );
            if ( $icon_url ) {
                $schema['logo'] = array(
                    '@type' => 'ImageObject',
                    'url'   => esc_url( $icon_url ),
                );
            }
        }

        // Entity graph: sameAs social/authority profiles (set in MSH SEO
        // settings). Strengthens the brand's knowledge-graph identity.
        $profiles = get_option( 'msh_seo_social_profiles', array() );
        if ( is_string( $profiles ) ) {
            $profiles = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $profiles ) ) );
        }
        if ( ! empty( $profiles ) && is_array( $profiles ) ) {
            $same_as = array();
            foreach ( $profiles as $profile ) {
                $u = esc_url_raw( $profile );
                if ( $u ) {
                    $same_as[] = $u;
                }
            }
            if ( ! empty( $same_as ) ) {
                $schema['sameAs'] = array_values( $same_as );
            }
        }

        return $schema;
    }

    /**
     * Generate WebSite schema with SearchAction.
     *
     * @return array Schema array.
     */
    private static function get_website_schema() {
        return array(
            '@type'           => 'WebSite',
            '@id'             => esc_url( home_url( '/' ) ) . '#website',
            'name'            => esc_html( get_bloginfo( 'name' ) ),
            'url'             => esc_url( home_url( '/' ) ),
            'potentialAction' => array(
                '@type'       => 'SearchAction',
                'target'      => esc_url( home_url( '/' ) ) . '?s={search_term_string}',
                'query-input' => 'required name=search_term_string',
            ),
        );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Get the featured image URL for a post.
     *
     * @param int $post_id The post ID.
     * @return string|false Image URL or false.
     */
    private static function get_post_image_url( $post_id ) {
        $thumb_id = get_post_thumbnail_id( $post_id );
        if ( ! $thumb_id ) {
            return false;
        }

        $url = wp_get_attachment_image_url( $thumb_id, 'full' );
        return $url ? $url : false;
    }

    /** The block editor puts a comment between a heading and the text below it, and the two were never seen as one question. */
    private static function without_block_marks( WP_Post $post ) {
        return (string) preg_replace( '/<!--.*?-->/s', '', $post->post_content );
    }

    /**
     * Extract FAQ items from post content.
     *
     * Looks for patterns:
     *  - <h2>question?</h2> followed by <p>answer</p>
     *  - <h3>question?</h3> followed by <p>answer</p>
     *  - <strong>Q:</strong> text / <p>A: text</p>
     *
     * @param string $content The raw post content.
     * @return array Array of associative arrays with 'question' and 'answer' keys.
     */
    private static function extract_faq_items( $content ) {
        $items = array();

        // Pattern 1: heading with question mark followed by paragraph(s).
        // Use [^<]{3,300} to only match text content within the heading (no nested tags),
        // capped at 300 chars to prevent gobbling malformed HTML.
        if ( preg_match_all(
            '/<h[23][^>]*>\s*([^<]{3,300}\?)\s*<\/h[23]>\s*(?:<p[^>]*>(.*?)<\/p>)/is',
            $content,
            $matches,
            PREG_SET_ORDER
        ) ) {
            foreach ( $matches as $match ) {
                $question = wp_strip_all_tags( trim( $match[1] ) );
                $answer   = wp_strip_all_tags( trim( $match[2] ) );
                // Skip if question is too long (likely malformed content).
                if ( mb_strlen( $question ) > 300 || empty( $question ) || empty( $answer ) ) {
                    continue;
                }
                $items[] = array(
                    'question' => $question,
                    'answer'   => $answer,
                );
            }
        }

        // Pattern 2: Q: / A: pattern.
        if ( empty( $items ) && preg_match_all(
            '/<(?:strong|b)[^>]*>\s*Q:\s*<\/(?:strong|b)>\s*([^<]{3,300})\s*<(?:p|div)[^>]*>\s*(?:<(?:strong|b)[^>]*>\s*)?A:\s*(?:<\/(?:strong|b)>\s*)?(.*?)\s*<\/(?:p|div)>/is',
            $content,
            $matches,
            PREG_SET_ORDER
        ) ) {
            foreach ( $matches as $match ) {
                $question = wp_strip_all_tags( trim( $match[1] ) );
                $answer   = wp_strip_all_tags( trim( $match[2] ) );
                if ( mb_strlen( $question ) > 300 || empty( $question ) || empty( $answer ) ) {
                    continue;
                }
                $items[] = array(
                    'question' => $question,
                    'answer'   => $answer,
                );
            }
        }

        return $items;
    }

    /**
     * Extract HowTo steps from post content.
     *
     * Looks for patterns:
     *  - <h2>Step N: title</h2> or <h3>Step N: title</h3>
     *  - Ordered list items <ol><li>...</li></ol>
     *
     * @param string $content The raw post content.
     * @return array Array of associative arrays with 'name' and 'text' keys.
     */
    private static function extract_howto_steps( $content ) {
        $steps = array();

        // Pattern 1: "Step N:" headings followed by paragraph.
        if ( preg_match_all(
            '/<h[23][^>]*>\s*(?:Step\s+\d+[:\.\)]\s*)(.*?)\s*<\/h[23]>\s*(<p[^>]*>.*?<\/p>)/is',
            $content,
            $matches,
            PREG_SET_ORDER
        ) ) {
            foreach ( $matches as $match ) {
                $name = wp_strip_all_tags( $match[1] );
                $text = wp_strip_all_tags( $match[2] );
                if ( ! empty( $name ) && ! empty( $text ) ) {
                    $steps[] = array(
                        'name' => trim( $name ),
                        'text' => trim( $text ),
                    );
                }
            }
        }

        // Pattern 2: Ordered list items (only if no heading steps found).
        if ( empty( $steps ) && preg_match_all(
            '/<ol[^>]*>(.*?)<\/ol>/is',
            $content,
            $ol_matches
        ) ) {
            // Use only the first ordered list.
            $ol_content = $ol_matches[1][0];
            if ( preg_match_all(
                '/<li[^>]*>(.*?)<\/li>/is',
                $ol_content,
                $li_matches
            ) ) {
                foreach ( $li_matches[1] as $li ) {
                    $text = wp_strip_all_tags( $li );
                    if ( ! empty( $text ) ) {
                        // Use the first sentence as the name, full text as text.
                        $first_sentence = strtok( $text, '.' );
                        $steps[] = array(
                            'name' => trim( $first_sentence ),
                            'text' => trim( $text ),
                        );
                    }
                }
            }
        }

        return $steps;
    }
}
