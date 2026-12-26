<?php
// Utility Functions for SAC Plugin
if ( ! defined('ABSPATH') ) exit;

/**
 * Get incoming API key from:
 * - Header: x-api-key
 * - Query/body param: key (legacy)
 * - Query/body param: api_key (alternate)
 */
if ( ! function_exists('myaio_sac_get_incoming_api_key') ) {
    function myaio_sac_get_incoming_api_key( WP_REST_Request $request ): string {
        $incoming = $request->get_header('x-api-key');

        if ( empty($incoming) ) {
            $incoming = $request->get_param('key');
        }

        if ( empty($incoming) ) {
            $incoming = $request->get_param('api_key');
        }

        if ( ! is_string($incoming) ) {
            return '';
        }

        return sanitize_text_field( wp_unslash($incoming) );
    }
}

/**
 * Validate API key against stored option and verified flag.
 */
if ( ! function_exists('myaio_sac_validate_api_key') ) {
    function myaio_sac_validate_api_key( WP_REST_Request $request ): bool {
        $incoming = myaio_sac_get_incoming_api_key($request);

        $expected = (string) get_option('myaio_sac_api_key', '');
        $verified = (bool) get_option('myaio_sac_api_verified', false);

        if ( ! $verified || $expected === '' || $incoming === '' ) {
            return false;
        }

        return hash_equals($expected, $incoming);
    }
}

/**
 * Standard permission callback for REST routes (recommended).
 * Use in register_rest_route(): 'permission_callback' => 'myaio_sac_rest_permission_check'
 */
if ( ! function_exists('myaio_sac_rest_permission_check') ) {
    function myaio_sac_rest_permission_check( WP_REST_Request $request ) {
        if ( myaio_sac_validate_api_key($request) ) {
            return true;
        }
        return new WP_Error('unauthorized', 'Invalid or unverified API key', ['status' => 401]);
    }
}

/**
 * Optional helper if you want EXACT same unauthorized output everywhere.
 * Use at the top of callbacks when you keep permission_callback = __return_true.
 */
if ( ! function_exists('myaio_sac_require_api_key_or_401') ) {
    function myaio_sac_require_api_key_or_401( WP_REST_Request $request ) {
        if ( myaio_sac_validate_api_key($request) ) {
            return true;
        }
        return new WP_REST_Response(['error' => 'Unauthorized'], 401);
    }
}

/**
 * Helper: get all site URLs (posts + pages)
 */
if ( ! function_exists('myaio_sac_get_all_site_urls') ) {
    function myaio_sac_get_all_site_urls(): array {
        $urls = [];

        $post_types = [ 'post', 'page' ];
        if ( function_exists( 'post_type_exists' ) && post_type_exists( 'product' ) ) {
            $post_types[] = 'product';
        }

        $posts = get_posts([
            'post_type'   => $post_types,
            'post_status' => 'publish',
            'numberposts' => -1,
            'fields'      => 'ids',
        ]);

        foreach ( (array) $posts as $post_id ) {
            $post_type = get_post_type($post_id);
            $urls[] = [
                'url'       => get_permalink($post_id),
                'type'      => ( $post_type === 'post' ) ? 'post' : 'page',
                'post_id'   => absint($post_id),
                'post_type' => $post_type,
                'is_woocommerce' => ( $post_type === 'product' || myaio_sac_is_woocommerce_page_id( $post_id ) ),
            ];
        }

        if ( function_exists( 'myaio_sac_get_product_taxonomies_for_resolution' ) ) {
            foreach ( myaio_sac_get_product_taxonomies_for_resolution() as $taxonomy ) {
                if ( ! taxonomy_exists( $taxonomy ) ) {
                    continue;
                }

                $terms = get_terms([
                    'taxonomy'   => $taxonomy,
                    'hide_empty' => false,
                ]);

                if ( is_wp_error( $terms ) ) {
                    continue;
                }

                foreach ( (array) $terms as $term ) {
                    if ( ! $term instanceof WP_Term ) {
                        continue;
                    }

                    $link = get_term_link( $term );
                    if ( is_wp_error( $link ) || empty( $link ) ) {
                        continue;
                    }

                    $urls[] = [
                        'url'      => $link,
                        'type'     => 'page',
                        'term_id'  => absint( $term->term_id ),
                        'taxonomy' => $taxonomy,
                        'post_type' => 'product',
                        'is_woocommerce' => true,
                    ];
                }
            }
        }

        $deduped = [];
        foreach ( $urls as $entry ) {
            $url = ! empty( $entry['url'] ) ? esc_url_raw( $entry['url'] ) : '';
            if ( $url === '' ) {
                continue;
            }
            $key = function_exists( 'myaio_sac_normalize_url_for_content_match' ) ? myaio_sac_normalize_url_for_content_match( $url ) : rtrim( strtolower( $url ), '/' );
            $deduped[ $key ?: $url ] = $entry;
        }

        return array_values( $deduped );
    }
}

/**
 * Normalize an internal URL for matching a requested URL to a WP content object.
 * Ignores scheme, query string, fragments, and trailing slash differences.
 */
if ( ! function_exists('myaio_sac_normalize_url_for_content_match') ) {
    function myaio_sac_normalize_url_for_content_match( $url ): string {
        $url = trim( (string) $url );
        if ( $url === '' ) {
            return '';
        }

        if ( 0 === strpos( $url, '/' ) ) {
            $url = home_url( $url );
        } elseif ( ! preg_match( '~^https?://~i', $url ) ) {
            $url = home_url( '/' . ltrim( $url, '/' ) );
        }

        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) ) {
            return '';
        }

        $home_parts = wp_parse_url( home_url( '/' ) );
        $host       = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : strtolower( (string) ( $home_parts['host'] ?? '' ) );
        $path       = isset( $parts['path'] ) ? (string) $parts['path'] : '/';

        $host = preg_replace( '/^www\./i', '', $host );
        $path = rawurldecode( $path );
        $path = preg_replace( '#/+#', '/', $path );
        $path = '/' . trim( (string) $path, '/' );

        if ( $path !== '/' ) {
            $path = untrailingslashit( $path );
        }

        return $host . $path;
    }
}

/**
 * Match two internal URLs while ignoring scheme, query string, fragments,
 * leading www, and trailing slash differences.
 */
if ( ! function_exists('myaio_sac_urls_match_same_content') ) {
    function myaio_sac_urls_match_same_content( $a, $b ): bool {
        $a_norm = myaio_sac_normalize_url_for_content_match( $a );
        $b_norm = myaio_sac_normalize_url_for_content_match( $b );

        return $a_norm !== '' && $b_norm !== '' && $a_norm === $b_norm;
    }
}

/**
 * Return true only for relative URLs or URLs on the current site host.
 * This keeps fallback resolution from mapping unrelated external URLs to local content.
 */
if ( ! function_exists('myaio_sac_is_internal_or_relative_url') ) {
    function myaio_sac_is_internal_or_relative_url( $url ): bool {
        $url = trim( (string) $url );
        if ( $url === '' ) {
            return false;
        }

        if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
            return true;
        }

        if ( ! preg_match( '~^https?://~i', $url ) ) {
            return true;
        }

        $parts      = wp_parse_url( $url );
        $home_parts = wp_parse_url( home_url( '/' ) );

        $url_host  = is_array( $parts ) && ! empty( $parts['host'] ) ? strtolower( preg_replace( '/^www\./i', '', (string) $parts['host'] ) ) : '';
        $home_host = is_array( $home_parts ) && ! empty( $home_parts['host'] ) ? strtolower( preg_replace( '/^www\./i', '', (string) $home_parts['host'] ) ) : '';

        return $url_host !== '' && $home_host !== '' && $url_host === $home_host;
    }
}

/**
 * Return a configured WooCommerce page ID by page key.
 * Supported WooCommerce keys include shop, cart, checkout, myaccount, pay, view_order, terms.
 */
if ( ! function_exists('myaio_sac_get_woocommerce_page_id') ) {
    function myaio_sac_get_woocommerce_page_id( $page ): int {
        $page = sanitize_key( (string) $page );
        if ( $page === '' ) {
            return 0;
        }

        $page_id = 0;

        if ( function_exists( 'wc_get_page_id' ) ) {
            $page_id = (int) wc_get_page_id( $page );
        }

        if ( $page_id <= 0 ) {
            $option_map = array(
                'shop'       => 'woocommerce_shop_page_id',
                'cart'       => 'woocommerce_cart_page_id',
                'checkout'   => 'woocommerce_checkout_page_id',
                'myaccount'  => 'woocommerce_myaccount_page_id',
                'pay'        => 'woocommerce_pay_page_id',
                'view_order' => 'woocommerce_view_order_page_id',
                'terms'      => 'woocommerce_terms_page_id',
            );

            if ( isset( $option_map[ $page ] ) ) {
                $page_id = (int) get_option( $option_map[ $page ], 0 );
            }
        }

        if ( $page_id <= 0 || get_post_type( $page_id ) !== 'page' ) {
            return 0;
        }

        return absint( $page_id );
    }
}

/**
 * Return the WP page ID assigned as the WooCommerce Shop page.
 * WooCommerce returns -1 when the page is not configured.
 */
if ( ! function_exists('myaio_sac_get_woocommerce_shop_page_id') ) {
    function myaio_sac_get_woocommerce_shop_page_id(): int {
        return myaio_sac_get_woocommerce_page_id( 'shop' );
    }
}

/**
 * Check whether a post ID is one of WooCommerce's configured pages.
 */
if ( ! function_exists('myaio_sac_is_woocommerce_page_id') ) {
    function myaio_sac_is_woocommerce_page_id( $post_id, $pages = array() ): bool {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return false;
        }

        $pages = empty( $pages ) ? array( 'shop', 'cart', 'checkout', 'myaccount', 'pay', 'view_order', 'terms' ) : (array) $pages;
        foreach ( $pages as $page ) {
            if ( $post_id === myaio_sac_get_woocommerce_page_id( $page ) ) {
                return true;
            }
        }

        return false;
    }
}

/**
 * Check whether a post ID is the page assigned to WooCommerce as Shop.
 */
if ( ! function_exists('myaio_sac_is_woocommerce_shop_page_id') ) {
    function myaio_sac_is_woocommerce_shop_page_id( $post_id ): bool {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return false;
        }

        $shop_id = myaio_sac_get_woocommerce_shop_page_id();
        return $shop_id > 0 && $post_id === $shop_id;
    }
}

/**
 * Known WooCommerce endpoint slugs. Options are used where WooCommerce allows renaming.
 */
if ( ! function_exists('myaio_sac_get_woocommerce_endpoint_slugs') ) {
    function myaio_sac_get_woocommerce_endpoint_slugs( $page ): array {
        $page = sanitize_key( (string) $page );

        $checkout = array(
            get_option( 'woocommerce_checkout_order_received_endpoint', 'order-received' ),
            get_option( 'woocommerce_checkout_pay_endpoint', 'order-pay' ),
            'order-received',
            'order-pay',
        );

        $myaccount = array(
            get_option( 'woocommerce_myaccount_orders_endpoint', 'orders' ),
            get_option( 'woocommerce_myaccount_view_order_endpoint', 'view-order' ),
            get_option( 'woocommerce_myaccount_downloads_endpoint', 'downloads' ),
            get_option( 'woocommerce_myaccount_edit_account_endpoint', 'edit-account' ),
            get_option( 'woocommerce_myaccount_edit_address_endpoint', 'edit-address' ),
            get_option( 'woocommerce_myaccount_payment_methods_endpoint', 'payment-methods' ),
            get_option( 'woocommerce_myaccount_add_payment_method_endpoint', 'add-payment-method' ),
            get_option( 'woocommerce_myaccount_lost_password_endpoint', 'lost-password' ),
            get_option( 'woocommerce_logout_endpoint', 'customer-logout' ),
            'orders',
            'view-order',
            'downloads',
            'edit-account',
            'edit-address',
            'payment-methods',
            'add-payment-method',
            'lost-password',
            'customer-logout',
        );

        $map = array(
            'checkout'  => $checkout,
            'myaccount' => $myaccount,
            'cart'      => array(),
            'shop'      => array(),
        );

        $slugs = isset( $map[ $page ] ) ? $map[ $page ] : array();

        // Include endpoint slugs registered by WooCommerce extensions where available.
        if ( in_array( $page, array( 'checkout', 'myaccount' ), true ) && function_exists( 'WC' ) ) {
            $wc = WC();
            if ( is_object( $wc ) && ! empty( $wc->query ) && is_object( $wc->query ) && method_exists( $wc->query, 'get_query_vars' ) ) {
                $query_vars = $wc->query->get_query_vars();
                if ( is_array( $query_vars ) ) {
                    $slugs = array_merge( $slugs, array_values( $query_vars ) );
                }
            }
        }

        $slugs = array_filter( array_map( 'sanitize_title', array_map( 'strval', $slugs ) ) );

        return array_values( array_unique( $slugs ) );
    }
}

/**
 * True when $url equals $base_url or is a supported WooCommerce endpoint under that page.
 */
if ( ! function_exists('myaio_sac_url_matches_base_or_endpoint') ) {
    function myaio_sac_url_matches_base_or_endpoint( $url, $base_url, $endpoint_slugs = array() ): bool {
        if ( ! myaio_sac_is_internal_or_relative_url( $url ) ) {
            return false;
        }

        if ( myaio_sac_urls_match_same_content( $url, $base_url ) ) {
            return true;
        }

        $url_parts  = wp_parse_url( 0 === strpos( (string) $url, '/' ) ? home_url( $url ) : (string) $url );
        $base_parts = wp_parse_url( 0 === strpos( (string) $base_url, '/' ) ? home_url( $base_url ) : (string) $base_url );

        if ( ! is_array( $url_parts ) || ! is_array( $base_parts ) ) {
            return false;
        }

        $url_path  = isset( $url_parts['path'] ) ? '/' . trim( rawurldecode( (string) $url_parts['path'] ), '/' ) : '/';
        $base_path = isset( $base_parts['path'] ) ? '/' . trim( rawurldecode( (string) $base_parts['path'] ), '/' ) : '/';

        if ( $url_path !== '/' ) {
            $url_path = untrailingslashit( preg_replace( '#/+#', '/', $url_path ) );
        }
        if ( $base_path !== '/' ) {
            $base_path = untrailingslashit( preg_replace( '#/+#', '/', $base_path ) );
        }

        if ( $base_path === '/' || strpos( $url_path . '/', $base_path . '/' ) !== 0 ) {
            return false;
        }

        $remaining = trim( substr( $url_path, strlen( $base_path ) ), '/' );
        if ( $remaining === '' ) {
            return true;
        }

        if ( empty( $endpoint_slugs ) ) {
            return false;
        }

        $first = sanitize_title( strtok( $remaining, '/' ) );
        return $first !== '' && in_array( $first, (array) $endpoint_slugs, true );
    }
}

/**
 * Check whether a URL points to one configured WooCommerce page or one of its endpoints.
 */
if ( ! function_exists('myaio_sac_url_matches_woocommerce_page') ) {
    function myaio_sac_url_matches_woocommerce_page( $url, $page ): bool {
        $page_id = myaio_sac_get_woocommerce_page_id( $page );
        if ( $page_id <= 0 ) {
            return false;
        }

        $page = sanitize_key( (string) $page );
        $candidates = array_filter( array(
            get_permalink( $page_id ),
            function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( $page ) : '',
            home_url( '/' . ltrim( (string) get_post_field( 'post_name', $page_id ), '/' ) . '/' ),
        ) );

        $endpoint_slugs = myaio_sac_get_woocommerce_endpoint_slugs( $page );

        foreach ( $candidates as $candidate ) {
            if ( myaio_sac_url_matches_base_or_endpoint( $url, $candidate, $endpoint_slugs ) ) {
                return true;
            }
        }

        return false;
    }
}

/**
 * Check whether a URL points to the configured WooCommerce Shop page.
 */
if ( ! function_exists('myaio_sac_url_matches_woocommerce_shop_page') ) {
    function myaio_sac_url_matches_woocommerce_shop_page( $url ): bool {
        return myaio_sac_url_matches_woocommerce_page( $url, 'shop' );
    }
}

/**
 * Resolve configured WooCommerce pages and endpoints to their backing WP page ID.
 */
if ( ! function_exists('myaio_sac_resolve_woocommerce_url_to_post_id') ) {
    function myaio_sac_resolve_woocommerce_url_to_post_id( $url ): int {
        if ( ! myaio_sac_is_internal_or_relative_url( $url ) ) {
            return 0;
        }

        $pages = array( 'shop', 'cart', 'checkout', 'myaccount', 'pay', 'view_order', 'terms' );
        foreach ( $pages as $page ) {
            if ( myaio_sac_url_matches_woocommerce_page( $url, $page ) ) {
                return myaio_sac_get_woocommerce_page_id( $page );
            }
        }

        return 0;
    }
}

/**
 * WooCommerce product taxonomies, including plugin-added product taxonomies where applicable.
 */
if ( ! function_exists('myaio_sac_get_product_taxonomies_for_resolution') ) {
    function myaio_sac_get_product_taxonomies_for_resolution(): array {
        $taxonomies = array( 'product_cat', 'product_tag' );

        if ( function_exists( 'get_object_taxonomies' ) ) {
            $product_taxonomies = get_object_taxonomies( 'product', 'objects' );
            if ( is_array( $product_taxonomies ) ) {
                foreach ( $product_taxonomies as $name => $tax_obj ) {
                    if ( ! is_string( $name ) || $name === '' ) {
                        continue;
                    }

                    $public = is_object( $tax_obj ) && ( ! empty( $tax_obj->public ) || ! empty( $tax_obj->publicly_queryable ) || ! empty( $tax_obj->rewrite ) );
                    if ( $public || 0 === strpos( $name, 'pa_' ) ) {
                        $taxonomies[] = $name;
                    }
                }
            }
        }

        $taxonomies = array_values( array_unique( array_filter( array_map( 'sanitize_key', $taxonomies ) ) ) );
        $taxonomies = array_values( array_filter( $taxonomies, 'taxonomy_exists' ) );

        return $taxonomies;
    }
}

/**
 * Build a content context array for a term archive.
 */
if ( ! function_exists('myaio_sac_make_term_content_context') ) {
    function myaio_sac_make_term_content_context( $term, $taxonomy = '' ): array {
        if ( ! $term instanceof WP_Term ) {
            $term = get_term( $term, $taxonomy ?: '' );
        }

        if ( ! $term || is_wp_error( $term ) ) {
            return array( 'type' => 'none', 'post_id' => 0, 'term_id' => 0 );
        }

        $link = get_term_link( $term );
        if ( is_wp_error( $link ) ) {
            $link = '';
        }

        return array(
            'type'       => 'term',
            'object_type'=> 'term',
            'post_id'    => 0,
            'term_id'    => absint( $term->term_id ),
            'taxonomy'   => sanitize_key( $term->taxonomy ),
            'subtype'    => sanitize_key( $term->taxonomy ),
            'url'        => $link,
            'title'      => (string) $term->name,
            'description'=> (string) $term->description,
        );
    }
}

/**
 * Resolve product category/tag/attribute/plugin product taxonomy URLs to term context.
 */
if ( ! function_exists('myaio_sac_resolve_url_to_product_term_context') ) {
    function myaio_sac_resolve_url_to_product_term_context( $url ): array {
        if ( ! myaio_sac_is_internal_or_relative_url( $url ) ) {
            return array( 'type' => 'none', 'post_id' => 0, 'term_id' => 0 );
        }

        $taxonomies = myaio_sac_get_product_taxonomies_for_resolution();
        if ( empty( $taxonomies ) ) {
            return array( 'type' => 'none', 'post_id' => 0, 'term_id' => 0 );
        }

        $absolute = trim( (string) $url );
        if ( 0 === strpos( $absolute, '/' ) ) {
            $absolute = home_url( $absolute );
        } elseif ( ! preg_match( '~^https?://~i', $absolute ) ) {
            $absolute = home_url( '/' . ltrim( $absolute, '/' ) );
        }

        $parts = wp_parse_url( $absolute );
        $path  = is_array( $parts ) && ! empty( $parts['path'] ) ? rawurldecode( (string) $parts['path'] ) : '';
        $path  = trim( preg_replace( '#/+#', '/', $path ), '/' );

        if ( $path === '' ) {
            return array( 'type' => 'none', 'post_id' => 0, 'term_id' => 0 );
        }

        $segments = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
        if ( count( $segments ) >= 2 && strtolower( $segments[ count( $segments ) - 2 ] ) === 'page' && preg_match( '/^\d+$/', end( $segments ) ) ) {
            array_pop( $segments );
            array_pop( $segments );
        }

        if ( empty( $segments ) ) {
            return array( 'type' => 'none', 'post_id' => 0, 'term_id' => 0 );
        }

        $last = (string) end( $segments );
        $slug_candidates = array_values( array_unique( array_filter( array(
            sanitize_title( $last ),
            sanitize_title( rawurldecode( $last ) ),
        ) ) ) );

        foreach ( $taxonomies as $taxonomy ) {
            foreach ( $slug_candidates as $slug ) {
                $term = get_term_by( 'slug', $slug, $taxonomy );
                if ( ! $term || is_wp_error( $term ) ) {
                    continue;
                }

                $term_link = get_term_link( $term );
                if ( is_wp_error( $term_link ) || empty( $term_link ) ) {
                    continue;
                }

                if ( myaio_sac_urls_match_same_content( $absolute, $term_link ) || myaio_sac_url_matches_base_or_endpoint( $absolute, $term_link, array() ) ) {
                    return myaio_sac_make_term_content_context( $term );
                }
            }
        }

        return array( 'type' => 'none', 'post_id' => 0, 'term_id' => 0 );
    }
}

/**
 * Resolve normal posts/pages/products and WooCommerce configured pages from a URL.
 * This remains post-ID only for backwards compatibility; term archives are handled by
 * myaio_sac_resolve_url_to_content_context().
 */
if ( ! function_exists('myaio_sac_resolve_url_to_post_id') ) {
    function myaio_sac_resolve_url_to_post_id( $url ): int {
        $raw_url = trim( (string) $url );
        if ( $raw_url === '' ) {
            return 0;
        }

        $post_id = function_exists( 'url_to_postid' ) ? (int) url_to_postid( $raw_url ) : 0;

        if ( $post_id <= 0 && function_exists( 'url_to_postid' ) ) {
            $parts      = wp_parse_url( $raw_url );
            $home_parts = wp_parse_url( home_url( '/' ) );
            $url_host   = is_array( $parts ) && ! empty( $parts['host'] ) ? strtolower( preg_replace( '/^www\./i', '', (string) $parts['host'] ) ) : '';
            $home_host  = is_array( $home_parts ) && ! empty( $home_parts['host'] ) ? strtolower( preg_replace( '/^www\./i', '', (string) $home_parts['host'] ) ) : '';
            $path       = is_array( $parts ) && ! empty( $parts['path'] ) ? (string) $parts['path'] : '';

            if ( $path && ( $url_host === '' || $home_host === '' || $url_host === $home_host ) ) {
                $home_path = is_array( $home_parts ) && ! empty( $home_parts['path'] ) ? '/' . trim( (string) $home_parts['path'], '/' ) : '';
                if ( $home_path && $home_path !== '/' && strpos( $path, $home_path . '/' ) === 0 ) {
                    $path = substr( $path, strlen( $home_path ) );
                    if ( $path === '' ) {
                        $path = '/';
                    }
                }

                $post_id = (int) url_to_postid( home_url( $path ) );
            }
        }

        if ( $post_id > 0 ) {
            return absint( $post_id );
        }

        $wc_page_id = myaio_sac_resolve_woocommerce_url_to_post_id( $raw_url );
        if ( $wc_page_id > 0 ) {
            return absint( $wc_page_id );
        }

        return 0;
    }
}

/**
 * Build a post/page/product content context.
 */
if ( ! function_exists('myaio_sac_make_post_content_context') ) {
    function myaio_sac_make_post_content_context( $post_id, $subtype = '' ): array {
        $post_id = absint( $post_id );
        if ( $post_id <= 0 ) {
            return array( 'type' => 'none', 'post_id' => 0, 'term_id' => 0 );
        }

        $post_type = (string) get_post_type( $post_id );
        if ( $post_type === '' ) {
            return array( 'type' => 'none', 'post_id' => 0, 'term_id' => 0 );
        }

        $url = get_permalink( $post_id );
        return array(
            'type'       => 'post',
            'object_type'=> 'post',
            'post_id'    => $post_id,
            'term_id'    => 0,
            'taxonomy'   => '',
            'post_type'  => $post_type,
            'subtype'    => sanitize_key( $subtype ?: $post_type ),
            'url'        => $url,
            'title'      => get_the_title( $post_id ),
            'description'=> (string) get_post_field( 'post_excerpt', $post_id ),
        );
    }
}

/**
 * Resolve a URL to a generic content context: post/page/product/WooCommerce page or product term archive.
 */
if ( ! function_exists('myaio_sac_resolve_url_to_content_context') ) {
    function myaio_sac_resolve_url_to_content_context( $url ): array {
        $post_id = myaio_sac_resolve_url_to_post_id( $url );
        if ( $post_id > 0 ) {
            $subtype = get_post_type( $post_id );
            if ( myaio_sac_is_woocommerce_shop_page_id( $post_id ) ) {
                $subtype = 'woocommerce_shop';
            } elseif ( myaio_sac_is_woocommerce_page_id( $post_id, array( 'cart' ) ) ) {
                $subtype = 'woocommerce_cart';
            } elseif ( myaio_sac_is_woocommerce_page_id( $post_id, array( 'checkout', 'pay' ) ) ) {
                $subtype = 'woocommerce_checkout';
            } elseif ( myaio_sac_is_woocommerce_page_id( $post_id, array( 'myaccount', 'view_order' ) ) ) {
                $subtype = 'woocommerce_myaccount';
            }
            return myaio_sac_make_post_content_context( $post_id, $subtype );
        }

        $term_context = myaio_sac_resolve_url_to_product_term_context( $url );
        if ( ! empty( $term_context['type'] ) && $term_context['type'] === 'term' ) {
            return $term_context;
        }

        return array( 'type' => 'none', 'post_id' => 0, 'term_id' => 0 );
    }
}

/**
 * Return the current content context for front-end output.
 */
if ( ! function_exists('myaio_sac_get_current_content_context') ) {
    function myaio_sac_get_current_content_context( $include_wc = true ): array {
        if ( function_exists( 'is_singular' ) && is_singular() ) {
            $post_id = absint( get_queried_object_id() );
            if ( $post_id > 0 ) {
                return myaio_sac_make_post_content_context( $post_id );
            }
        }

        if ( $include_wc ) {
            if ( function_exists( 'is_shop' ) && is_shop() ) {
                $shop_id = myaio_sac_get_woocommerce_page_id( 'shop' );
                if ( $shop_id > 0 ) {
                    return myaio_sac_make_post_content_context( $shop_id, 'woocommerce_shop' );
                }
            }

            if ( function_exists( 'is_cart' ) && is_cart() ) {
                $cart_id = myaio_sac_get_woocommerce_page_id( 'cart' );
                if ( $cart_id > 0 ) {
                    return myaio_sac_make_post_content_context( $cart_id, 'woocommerce_cart' );
                }
            }

            if ( ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) || ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) ) {
                $checkout_id = myaio_sac_get_woocommerce_page_id( 'checkout' );
                if ( $checkout_id > 0 ) {
                    return myaio_sac_make_post_content_context( $checkout_id, 'woocommerce_checkout' );
                }
            }

            if ( function_exists( 'is_account_page' ) && is_account_page() ) {
                $account_id = myaio_sac_get_woocommerce_page_id( 'myaccount' );
                if ( $account_id > 0 ) {
                    return myaio_sac_make_post_content_context( $account_id, 'woocommerce_myaccount' );
                }
            }
        }

        if ( function_exists( 'is_tax' ) && is_tax() ) {
            $obj = get_queried_object();
            if ( $obj instanceof WP_Term ) {
                $taxonomies = myaio_sac_get_product_taxonomies_for_resolution();
                if ( in_array( $obj->taxonomy, $taxonomies, true ) ) {
                    return myaio_sac_make_term_content_context( $obj );
                }
            }
        }

        return array( 'type' => 'none', 'post_id' => 0, 'term_id' => 0 );
    }
}

/**
 * Return the current content post/page ID for normal singular views and WooCommerce page views.
 */
if ( ! function_exists('myaio_sac_get_current_content_post_id') ) {
    function myaio_sac_get_current_content_post_id( $include_shop = true ): int {
        $ctx = myaio_sac_get_current_content_context( $include_shop );
        return ( ! empty( $ctx['type'] ) && $ctx['type'] === 'post' && ! empty( $ctx['post_id'] ) ) ? absint( $ctx['post_id'] ) : 0;
    }
}

/**
 * Get/update/delete meta for either a post-backed context or a term archive context.
 */
if ( ! function_exists('myaio_sac_get_content_meta') ) {
    function myaio_sac_get_content_meta( $context, $key, $single = true ) {
        if ( is_numeric( $context ) ) {
            $context = myaio_sac_make_post_content_context( (int) $context );
        }

        if ( ! is_array( $context ) || empty( $context['type'] ) ) {
            return $single ? '' : array();
        }

        $key = (string) $key;
        if ( $context['type'] === 'term' && ! empty( $context['term_id'] ) ) {
            return get_term_meta( absint( $context['term_id'] ), $key, $single );
        }

        if ( $context['type'] === 'post' && ! empty( $context['post_id'] ) ) {
            return get_post_meta( absint( $context['post_id'] ), $key, $single );
        }

        return $single ? '' : array();
    }
}

if ( ! function_exists('myaio_sac_update_content_meta') ) {
    function myaio_sac_update_content_meta( $context, $key, $value ) {
        if ( is_numeric( $context ) ) {
            $context = myaio_sac_make_post_content_context( (int) $context );
        }

        if ( ! is_array( $context ) || empty( $context['type'] ) ) {
            return false;
        }

        $key = (string) $key;
        if ( $context['type'] === 'term' && ! empty( $context['term_id'] ) ) {
            return update_term_meta( absint( $context['term_id'] ), $key, $value );
        }

        if ( $context['type'] === 'post' && ! empty( $context['post_id'] ) ) {
            return update_post_meta( absint( $context['post_id'] ), $key, $value );
        }

        return false;
    }
}

if ( ! function_exists('myaio_sac_delete_content_meta') ) {
    function myaio_sac_delete_content_meta( $context, $key ) {
        if ( is_numeric( $context ) ) {
            $context = myaio_sac_make_post_content_context( (int) $context );
        }

        if ( ! is_array( $context ) || empty( $context['type'] ) ) {
            return false;
        }

        $key = (string) $key;
        if ( $context['type'] === 'term' && ! empty( $context['term_id'] ) ) {
            return delete_term_meta( absint( $context['term_id'] ), $key );
        }

        if ( $context['type'] === 'post' && ! empty( $context['post_id'] ) ) {
            return delete_post_meta( absint( $context['post_id'] ), $key );
        }

        return false;
    }
}

if ( ! function_exists('myaio_sac_get_content_context_url') ) {
    function myaio_sac_get_content_context_url( $context ): string {
        if ( is_numeric( $context ) ) {
            $context = myaio_sac_make_post_content_context( (int) $context );
        }

        if ( ! is_array( $context ) || empty( $context['type'] ) ) {
            return '';
        }

        if ( ! empty( $context['url'] ) ) {
            return (string) $context['url'];
        }

        if ( $context['type'] === 'post' && ! empty( $context['post_id'] ) ) {
            return (string) get_permalink( absint( $context['post_id'] ) );
        }

        if ( $context['type'] === 'term' && ! empty( $context['term_id'] ) ) {
            $term = get_term( absint( $context['term_id'] ), ! empty( $context['taxonomy'] ) ? $context['taxonomy'] : '' );
            if ( $term && ! is_wp_error( $term ) ) {
                $link = get_term_link( $term );
                return is_wp_error( $link ) ? '' : (string) $link;
            }
        }

        return '';
    }
}

if ( ! function_exists('myaio_sac_get_content_context_title') ) {
    function myaio_sac_get_content_context_title( $context ): string {
        if ( is_numeric( $context ) ) {
            $context = myaio_sac_make_post_content_context( (int) $context );
        }

        if ( ! is_array( $context ) || empty( $context['type'] ) ) {
            return '';
        }

        if ( $context['type'] === 'post' && ! empty( $context['post_id'] ) ) {
            return (string) get_the_title( absint( $context['post_id'] ) );
        }

        if ( $context['type'] === 'term' && ! empty( $context['term_id'] ) ) {
            $term = get_term( absint( $context['term_id'] ), ! empty( $context['taxonomy'] ) ? $context['taxonomy'] : '' );
            return ( $term && ! is_wp_error( $term ) ) ? (string) $term->name : '';
        }

        return '';
    }
}

if ( ! function_exists('myaio_sac_get_content_context_type') ) {
    function myaio_sac_get_content_context_type( $context ): string {
        if ( is_numeric( $context ) ) {
            $context = myaio_sac_make_post_content_context( (int) $context );
        }

        if ( ! is_array( $context ) || empty( $context['type'] ) ) {
            return '';
        }

        if ( $context['type'] === 'term' ) {
            return ! empty( $context['taxonomy'] ) ? (string) $context['taxonomy'] : 'term';
        }

        if ( $context['type'] === 'post' ) {
            return ! empty( $context['post_type'] ) ? (string) $context['post_type'] : 'post';
        }

        return (string) $context['type'];
    }
}

if ( ! function_exists('myaio_sac_get_content_description_fallback') ) {
    function myaio_sac_get_content_description_fallback( $context ): string {
        if ( is_numeric( $context ) ) {
            $context = myaio_sac_make_post_content_context( (int) $context );
        }

        if ( ! is_array( $context ) || empty( $context['type'] ) ) {
            return '';
        }

        if ( $context['type'] === 'term' && ! empty( $context['term_id'] ) ) {
            $term = get_term( absint( $context['term_id'] ), ! empty( $context['taxonomy'] ) ? $context['taxonomy'] : '' );
            return ( $term && ! is_wp_error( $term ) ) ? wp_strip_all_tags( (string) $term->description ) : '';
        }

        if ( $context['type'] === 'post' && ! empty( $context['post_id'] ) ) {
            $post_id = absint( $context['post_id'] );
            $excerpt = get_post_field( 'post_excerpt', $post_id );
            if ( $excerpt !== '' ) {
                return wp_strip_all_tags( (string) $excerpt );
            }
            return wp_strip_all_tags( (string) get_post_field( 'post_content', $post_id ) );
        }

        return '';
    }
}

if ( ! function_exists('myaio_sac_get_content_canonical_url') ) {
    function myaio_sac_get_content_canonical_url( $context ): string {
        $custom = myaio_sac_get_content_meta( $context, '_myaio_canonical_url', true );
        if ( is_string( $custom ) && trim( $custom ) !== '' ) {
            return esc_url_raw( $custom );
        }

        if ( is_array( $context ) && ! empty( $context['type'] ) && $context['type'] === 'post' && ! empty( $context['post_id'] ) ) {
            $post_id = absint( $context['post_id'] );
            $canonical = function_exists( 'wp_get_canonical_url' ) ? wp_get_canonical_url( $post_id ) : '';
            if ( ! empty( $canonical ) ) {
                return esc_url_raw( $canonical );
            }
        }

        return esc_url_raw( myaio_sac_get_content_context_url( $context ) );
    }
}

/**
 * Return every public URL that this plugin should treat as a page-like crawl/deploy target.
 * Includes normal posts/pages, WooCommerce products, configured WooCommerce pages,
 * and public product taxonomy archives. Response is intentionally conservative and
 * deduplicated by canonical internal URL so explorer/visualization APIs do not miss
 * WooCommerce URLs or duplicate them.
 */
if ( ! function_exists( 'myaio_sac_get_all_page_like_entries' ) ) {
    function myaio_sac_get_all_page_like_entries( $args = array() ): array {
        $args = is_array( $args ) ? $args : array();
        $include_posts = array_key_exists( 'include_posts', $args ) ? (bool) $args['include_posts'] : true;
        $include_terms = array_key_exists( 'include_terms', $args ) ? (bool) $args['include_terms'] : true;
        $post_types    = isset( $args['post_types'] ) ? (array) $args['post_types'] : array( 'post', 'page' );
        $limit         = isset( $args['limit'] ) ? max( 0, (int) $args['limit'] ) : 0;
        $offset        = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;

        if ( function_exists( 'post_type_exists' ) && post_type_exists( 'product' ) && ! in_array( 'product', $post_types, true ) ) {
            $post_types[] = 'product';
        }

        $entries = array();
        $add_entry = function( $entry ) use ( &$entries ) {
            if ( ! is_array( $entry ) || empty( $entry['url'] ) ) {
                return;
            }
            $url = esc_url_raw( $entry['url'] );
            if ( $url === '' ) {
                return;
            }
            $entry['url'] = $url;
            if ( empty( $entry['title'] ) ) {
                $entry['title'] = '';
            }
            if ( empty( $entry['type'] ) ) {
                $entry['type'] = 'page';
            }
            $key = function_exists( 'myaio_sac_normalize_url_for_content_match' ) ? myaio_sac_normalize_url_for_content_match( $url ) : rtrim( strtolower( $url ), '/' );
            $entries[ $key ?: $url ] = $entry;
        };

        if ( $include_posts ) {
            $ids = get_posts( array(
                'post_type'              => array_values( array_filter( array_unique( $post_types ), 'post_type_exists' ) ),
                'post_status'            => 'publish',
                'posts_per_page'         => -1,
                'fields'                 => 'ids',
                'orderby'                => 'ID',
                'order'                  => 'ASC',
                'no_found_rows'          => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
                'suppress_filters'       => false,
            ) );

            foreach ( (array) $ids as $post_id ) {
                $post_id = absint( $post_id );
                $url     = get_permalink( $post_id );
                if ( ! $url ) {
                    continue;
                }
                $post_type = get_post_type( $post_id );
                $is_wc_page = function_exists( 'myaio_sac_is_woocommerce_page_id' ) && myaio_sac_is_woocommerce_page_id( $post_id );
                $add_entry( array(
                    'url'         => $url,
                    'title'       => get_the_title( $post_id ),
                    'type'        => $is_wc_page ? 'page' : ( $post_type ?: 'page' ),
                    'object_type' => 'post',
                    'post_id'     => $post_id,
                    'post_type'   => $post_type ?: '',
                    'is_woocommerce' => ( $is_wc_page || $post_type === 'product' ),
                ) );
            }
        }

        if ( $include_terms && function_exists( 'myaio_sac_get_product_taxonomies_for_resolution' ) ) {
            foreach ( myaio_sac_get_product_taxonomies_for_resolution() as $taxonomy ) {
                if ( ! taxonomy_exists( $taxonomy ) ) {
                    continue;
                }
                $terms = get_terms( array(
                    'taxonomy'   => $taxonomy,
                    'hide_empty' => false,
                    'orderby'    => 'term_id',
                    'order'      => 'ASC',
                ) );
                if ( is_wp_error( $terms ) ) {
                    continue;
                }
                foreach ( (array) $terms as $term ) {
                    if ( ! $term instanceof WP_Term ) {
                        continue;
                    }
                    $link = get_term_link( $term );
                    if ( is_wp_error( $link ) || empty( $link ) ) {
                        continue;
                    }
                    $add_entry( array(
                        'url'         => $link,
                        'title'       => $term->name,
                        'type'        => 'page',
                        'object_type' => 'term',
                        'term_id'     => absint( $term->term_id ),
                        'taxonomy'    => $taxonomy,
                        'post_type'   => 'product',
                        'is_woocommerce' => true,
                    ) );
                }
            }
        }

        $entries = array_values( $entries );

        usort( $entries, function( $a, $b ) {
            $a_id = ! empty( $a['post_id'] ) ? (int) $a['post_id'] : ( ! empty( $a['term_id'] ) ? 100000000 + (int) $a['term_id'] : 0 );
            $b_id = ! empty( $b['post_id'] ) ? (int) $b['post_id'] : ( ! empty( $b['term_id'] ) ? 100000000 + (int) $b['term_id'] : 0 );
            if ( $a_id === $b_id ) {
                return strcmp( (string) ( $a['url'] ?? '' ), (string) ( $b['url'] ?? '' ) );
            }
            return $a_id <=> $b_id;
        } );

        if ( $offset > 0 || $limit > 0 ) {
            $entries = array_slice( $entries, $offset, $limit > 0 ? $limit : null );
        }

        return $entries;
    }
}

if ( ! function_exists( 'myaio_sac_count_all_page_like_entries' ) ) {
    function myaio_sac_count_all_page_like_entries(): int {
        return count( myaio_sac_get_all_page_like_entries() );
    }
}
