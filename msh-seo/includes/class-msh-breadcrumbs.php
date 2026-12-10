<?php
/**
 * MSH Breadcrumbs
 *
 * Outputs accessible breadcrumb navigation with BreadcrumbList JSON-LD schema.
 * Can be used in theme templates via MSH_SEO_Breadcrumbs::render() or via
 * the [msh_seo_breadcrumbs] shortcode.
 *
 * @package MSH_SEO
 * @since   0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MSH_SEO_Breadcrumbs {

    /**
     * Default arguments for breadcrumb rendering.
     *
     * @var array
     */
    private static $defaults = array(
        'separator'    => '&#8250;',
        'home_text'    => '',
        'wrap_class'   => 'msh-breadcrumbs',
        'show_current' => true,
    );

    /**
     * Initialize breadcrumbs functionality.
     *
     * Registers the shortcode. The stylesheet is enqueued by render(), so it
     * loads only on pages that actually show breadcrumbs.
     *
     * @return void
     */
    public static function init() {
        add_shortcode( 'msh_seo_breadcrumbs', array( __CLASS__, 'shortcode_handler' ) );
    }

    /**
     * Render breadcrumb navigation with BreadcrumbList schema.
     *
     * Can be called directly in theme templates:
     *   MSH_SEO_Breadcrumbs::render();
     *
     * Supports customization via $args:
     *   - separator:    Separator character (default: >)
     *   - home_text:    Home link text (default: "Home")
     *   - wrap_class:   CSS class for the nav wrapper (default: "msh-breadcrumbs")
     *   - show_current: Show current page title (default: true)
     *
     * Outputs both HTML (with accessibility attributes) and JSON-LD schema.
     *
     * @param array $args Optional. Customization arguments.
     * @return string The breadcrumb HTML output.
     */
    public static function render( $args = array() ) {
        $args = wp_parse_args( $args, self::$defaults );

        // Set default home text with translation support.
        if ( empty( $args['home_text'] ) ) {
            $args['home_text'] = __( 'Home', 'msh-seo' );
        }

        $trail = self::get_trail();

        if ( empty( $trail ) || count( $trail ) < 2 ) {
            return '';
        }

        wp_enqueue_style( 'msh-seo-breadcrumbs', MSH_SEO_URL . 'assets/css/breadcrumbs.css', array(), MSH_SEO_VERSION );

        $output = '';

        // Build HTML.
        $output .= '<nav class="' . esc_attr( $args['wrap_class'] ) . '" aria-label="' . esc_attr__( 'breadcrumb', 'msh-seo' ) . '">';

        $last_index = count( $trail ) - 1;
        foreach ( $trail as $index => $item ) {
            $is_last = ( $index === $last_index );

            if ( $index > 0 ) {
                $output .= '<span class="separator" aria-hidden="true">' . esc_html( $args['separator'] ) . '</span>';
            }

            if ( $is_last && $args['show_current'] ) {
                $output .= '<span class="current" aria-current="page">';
                $output .= '<span itemscope itemtype="https://schema.org/ListItem" itemprop="itemListElement">';
                $output .= '<span itemprop="name">' . esc_html( $item['title'] ) . '</span>';
                $output .= '<meta itemprop="position" content="' . esc_attr( $item['position'] ) . '" />';
                $output .= '</span>';
                $output .= '</span>';
            } elseif ( $is_last && ! $args['show_current'] ) {
                // Skip current page if show_current is false.
                continue;
            } else {
                $output .= '<span itemscope itemtype="https://schema.org/ListItem" itemprop="itemListElement">';
                $output .= '<a itemprop="item" href="' . esc_url( $item['url'] ) . '">';
                $output .= '<span itemprop="name">' . esc_html( $item['title'] ) . '</span>';
                $output .= '</a>';
                $output .= '<meta itemprop="position" content="' . esc_attr( $item['position'] ) . '" />';
                $output .= '</span>';
            }
        }

        $output .= '</nav>';

        // Build JSON-LD schema.
        $schema_items = array();
        foreach ( $trail as $item ) {
            $schema_item = array(
                '@type'    => 'ListItem',
                'position' => $item['position'],
                // Titles arrive texturized (&#8217;, &#038;); JSON-LD wants the characters.
                'name'     => html_entity_decode( wp_strip_all_tags( $item['title'] ), ENT_QUOTES, 'UTF-8' ),
            );

            if ( ! empty( $item['url'] ) ) {
                $schema_item['item'] = esc_url_raw( $item['url'] );
            }

            $schema_items[] = $schema_item;
        }

        $schema = array(
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => $schema_items,
        );

        // JSON_HEX_TAG writes < and > as \u003C and \u003E, so a title that
        // contains "</script>" cannot end the script element early.
        $json = wp_json_encode( $schema, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );

        // 1.6.3: a location page already prints the BreadcrumbList MSH stored
        // with it; a second one is duplicate structured data.
        $stored_has_crumbs = is_singular()
            && MSH_SEO_Locations::nodes_have_type( MSH_SEO_Locations::stored_schema_nodes( get_queried_object() ), 'BreadcrumbList' );

        if ( $json && ! $stored_has_crumbs ) {
            $output .= "\n" . wp_get_inline_script_tag( $json, array( 'type' => 'application/ld+json' ) );
        }

        return $output;
    }

    /**
     * Handle the [msh_seo_breadcrumbs] shortcode.
     *
     * Parses shortcode attributes and returns rendered breadcrumb output.
     *
     * Supported attributes:
     *   - separator:    Separator character.
     *   - home_text:    Home link text.
     *   - wrap_class:   CSS class for wrapper.
     *   - show_current: "true" or "false".
     *
     * @param array|string $atts Shortcode attributes.
     * @return string The breadcrumb HTML output.
     */
    public static function shortcode_handler( $atts ) {
        $atts = shortcode_atts( array(
            'separator'    => '',
            'home_text'    => '',
            'wrap_class'   => '',
            'show_current' => '',
        ), $atts, 'msh_seo_breadcrumbs' );

        $args = array();

        if ( ! empty( $atts['separator'] ) ) {
            $args['separator'] = $atts['separator'];
        }
        if ( ! empty( $atts['home_text'] ) ) {
            $args['home_text'] = sanitize_text_field( $atts['home_text'] );
        }
        if ( ! empty( $atts['wrap_class'] ) ) {
            $args['wrap_class'] = sanitize_html_class( $atts['wrap_class'] );
        }
        if ( '' !== $atts['show_current'] ) {
            $args['show_current'] = filter_var( $atts['show_current'], FILTER_VALIDATE_BOOLEAN );
        }

        return self::render( $args );
    }

    /**
     * Get the breadcrumb trail as an array for programmatic use.
     *
     * Each trail item is an associative array:
     *   - title:    (string) The breadcrumb label.
     *   - url:      (string) The URL (empty for the current/last item).
     *   - position: (int) The 1-based position in the trail.
     *
     * @return array Array of breadcrumb items.
     */
    public static function get_trail() {
        $trail    = array();
        $position = 1;

        // Always start with Home.
        $trail[] = array(
            'title'    => __( 'Home', 'msh-seo' ),
            'url'      => home_url( '/' ),
            'position' => $position++,
        );

        if ( is_front_page() || is_home() && is_front_page() ) {
            // On the homepage, just return Home.
            return $trail;
        }

        if ( is_singular() ) {
            $post = get_queried_object();

            if ( ! $post instanceof WP_Post ) {
                return $trail;
            }

            // WooCommerce products.
            if ( 'product' === $post->post_type && taxonomy_exists( 'product_cat' ) ) {
                $terms = get_the_terms( $post->ID, 'product_cat' );
                if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
                    $term = $terms[0];
                    // Add parent categories.
                    $ancestors = get_ancestors( $term->term_id, 'product_cat' );
                    $ancestors = array_reverse( $ancestors );
                    foreach ( $ancestors as $ancestor_id ) {
                        $ancestor = get_term( $ancestor_id, 'product_cat' );
                        if ( $ancestor && ! is_wp_error( $ancestor ) ) {
                            $trail[] = array(
                                'title'    => $ancestor->name,
                                'url'      => get_term_link( $ancestor ),
                                'position' => $position++,
                            );
                        }
                    }
                    $trail[] = array(
                        'title'    => $term->name,
                        'url'      => get_term_link( $term ),
                        'position' => $position++,
                    );
                }
            }
            // Posts — add primary category.
            elseif ( 'post' === $post->post_type ) {
                $categories = get_the_category( $post->ID );
                if ( ! empty( $categories ) ) {
                    $cat = $categories[0];
                    // Add parent categories first.
                    $ancestors = get_ancestors( $cat->term_id, 'category' );
                    $ancestors = array_reverse( $ancestors );
                    foreach ( $ancestors as $ancestor_id ) {
                        $ancestor_cat = get_category( $ancestor_id );
                        if ( $ancestor_cat && ! is_wp_error( $ancestor_cat ) ) {
                            $trail[] = array(
                                'title'    => $ancestor_cat->name,
                                'url'      => get_category_link( $ancestor_cat->term_id ),
                                'position' => $position++,
                            );
                        }
                    }
                    $trail[] = array(
                        'title'    => $cat->name,
                        'url'      => get_category_link( $cat->term_id ),
                        'position' => $position++,
                    );
                }
            }
            // 1.6.3: locations sit under their hub: Home > Where we work > City.
            elseif ( MSH_SEO_Locations::POST_TYPE === $post->post_type && MSH_SEO_Locations::hub_url() ) {
                $trail[] = array(
                    'title'    => MSH_SEO_Locations::hub_title(),
                    'url'      => MSH_SEO_Locations::hub_url(),
                    'position' => $position++,
                );
            }
            // Hierarchical pages — add parent pages.
            elseif ( is_post_type_hierarchical( $post->post_type ) && $post->post_parent ) {
                $parent_ids = get_post_ancestors( $post->ID );
                $parent_ids = array_reverse( $parent_ids );
                foreach ( $parent_ids as $parent_id ) {
                    $trail[] = array(
                        'title'    => get_the_title( $parent_id ),
                        'url'      => get_permalink( $parent_id ),
                        'position' => $position++,
                    );
                }
            }

            // Current page (no URL for the last item).
            $trail[] = array(
                'title'    => get_the_title( $post ),
                'url'      => '',
                'position' => $position,
            );

        } elseif ( is_category() ) {
            $term = get_queried_object();
            if ( $term instanceof WP_Term ) {
                // Add parent categories.
                $ancestors = get_ancestors( $term->term_id, 'category' );
                $ancestors = array_reverse( $ancestors );
                foreach ( $ancestors as $ancestor_id ) {
                    $ancestor_cat = get_category( $ancestor_id );
                    if ( $ancestor_cat && ! is_wp_error( $ancestor_cat ) ) {
                        $trail[] = array(
                            'title'    => $ancestor_cat->name,
                            'url'      => get_category_link( $ancestor_cat->term_id ),
                            'position' => $position++,
                        );
                    }
                }
                $trail[] = array(
                    'title'    => $term->name,
                    'url'      => '',
                    'position' => $position,
                );
            }

        } elseif ( is_tag() ) {
            $term = get_queried_object();
            if ( $term instanceof WP_Term ) {
                $trail[] = array(
                    'title'    => __( 'Tags', 'msh-seo' ),
                    'url'      => '',
                    'position' => $position++,
                );
                $trail[] = array(
                    'title'    => $term->name,
                    'url'      => '',
                    'position' => $position,
                );
            }

        } elseif ( is_tax() ) {
            $term = get_queried_object();
            if ( $term instanceof WP_Term ) {
                $taxonomy = get_taxonomy( $term->taxonomy );
                if ( $taxonomy ) {
                    // Add parent terms.
                    $ancestors = get_ancestors( $term->term_id, $term->taxonomy );
                    $ancestors = array_reverse( $ancestors );
                    foreach ( $ancestors as $ancestor_id ) {
                        $ancestor = get_term( $ancestor_id, $term->taxonomy );
                        if ( $ancestor && ! is_wp_error( $ancestor ) ) {
                            $trail[] = array(
                                'title'    => $ancestor->name,
                                'url'      => get_term_link( $ancestor ),
                                'position' => $position++,
                            );
                        }
                    }
                }
                $trail[] = array(
                    'title'    => $term->name,
                    'url'      => '',
                    'position' => $position,
                );
            }

        } elseif ( is_post_type_archive() ) {
            $post_type = get_queried_object();
            if ( $post_type ) {
                $label = is_object( $post_type ) && isset( $post_type->label )
                    ? $post_type->label
                    : post_type_archive_title( '', false );
                $trail[] = array(
                    'title'    => $label,
                    'url'      => '',
                    'position' => $position,
                );
            }

        } elseif ( is_date() ) {
            if ( is_year() ) {
                $trail[] = array(
                    'title'    => get_the_date( 'Y' ),
                    'url'      => '',
                    'position' => $position,
                );
            } elseif ( is_month() ) {
                $trail[] = array(
                    'title'    => get_the_date( 'F Y' ),
                    'url'      => '',
                    'position' => $position,
                );
            } elseif ( is_day() ) {
                $trail[] = array(
                    'title'    => get_the_date(),
                    'url'      => '',
                    'position' => $position,
                );
            }

        } elseif ( is_author() ) {
            $author = get_queried_object();
            if ( $author ) {
                $trail[] = array(
                    'title'    => $author->display_name,
                    'url'      => '',
                    'position' => $position,
                );
            }

        } elseif ( is_search() ) {
            $trail[] = array(
                'title'    => __( 'Search Results', 'msh-seo' ),
                'url'      => '',
                'position' => $position,
            );

        } elseif ( is_404() ) {
            $trail[] = array(
                'title'    => __( 'Not Found', 'msh-seo' ),
                'url'      => '',
                'position' => $position,
            );
        }

        return $trail;
    }
}
