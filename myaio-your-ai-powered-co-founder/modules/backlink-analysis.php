<?php
// Backlink Analysis API Endpoint

if ( ! defined('ABSPATH') ) { exit; }

// Use the shared key validation used across ALL modules
require_once plugin_dir_path(__FILE__) . '../includes/sac-utils.php';

add_action('rest_api_init', function () {
    register_rest_route('myaio/v1', '/backlink-analysis', [
        'methods'  => 'GET',
        'callback' => 'myaio_sac_backlink_analysis',
        'permission_callback' => 'myaio_sac_backlink_analysis_permission',
    ]);
});

/**
 * Permission callback for backlink-analysis
 * Uses the shared myaio_sac_validate_api_key() from includes/sac-utils.php
 */
if ( ! function_exists('myaio_sac_backlink_analysis_permission') ) {
    function myaio_sac_backlink_analysis_permission( WP_REST_Request $request ) {
        if ( function_exists('myaio_sac_validate_api_key') && myaio_sac_validate_api_key($request) ) {
            return true;
        }
        return new WP_Error('unauthorized', 'Invalid or unverified API key', ['status' => 401]);
    }
}


/**
 * Main callback
 */
function myaio_sac_backlink_analysis(WP_REST_Request $request) {
    $urls = myaio_sac_get_all_crawlable_urls();
    $results = [];
    $total_dofollow = 0;
    $total_nofollow = 0;

    foreach ($urls as $url_data) {
        $url = $url_data['url'];
        $type = $url_data['type'];
        $category = $url_data['category'];

        $dofollow = 0;
        $nofollow = 0;
        $dofollow_urls = [];
        $nofollow_urls = [];

        $response = wp_remote_get($url);
        if (is_wp_error($response)) continue;

        $html = wp_remote_retrieve_body($response);
        if (empty($html)) continue;

        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        @$dom->loadHTML($html);

        foreach ($dom->getElementsByTagName('a') as $link) {
            $href = $link->getAttribute('href');
            if (empty($href) || !filter_var($href, FILTER_VALIDATE_URL)) continue;

            $rel = strtolower($link->getAttribute('rel'));
            if (stripos($rel, 'nofollow') !== false) {
                $nofollow++;
                $nofollow_urls[] = $href;
            } else {
                $dofollow++;
                $dofollow_urls[] = $href;
            }
        }

        $results[] = [
            'url' => $url,
            'type' => $type,
            'category' => $category,
            'dofollow_links' => $dofollow,
            'nofollow_links' => $nofollow,
            'dofollow_urls' => $dofollow_urls,
            'nofollow_urls' => $nofollow_urls,
        ];

        $total_dofollow += $dofollow;
        $total_nofollow += $nofollow;
    }

    return rest_ensure_response([
        'summary' => [
            'total_pages' => count($results),
            'total_dofollow' => $total_dofollow,
            'total_nofollow' => $total_nofollow,
        ],
        'pages' => $results,
    ]);
}

/**
 * Helper function to collect all crawlable URLs
 */
function myaio_sac_get_all_crawlable_urls() {
    if ( function_exists( 'myaio_sac_get_all_page_like_entries' ) ) {
        $urls = [];
        foreach ( myaio_sac_get_all_page_like_entries() as $entry ) {
            $type = 'Page';
            if ( ! empty( $entry['post_type'] ) && $entry['post_type'] === 'post' ) {
                $type = 'Post';
            } elseif ( ! empty( $entry['post_type'] ) && $entry['post_type'] === 'product' ) {
                $type = 'Page';
            } elseif ( ! empty( $entry['object_type'] ) && $entry['object_type'] === 'term' ) {
                $type = 'Page';
            }

            $urls[] = [
                'url'      => $entry['url'],
                'type'     => $type,
                'category' => ! empty( $entry['taxonomy'] ) ? $entry['taxonomy'] : null,
            ];
        }
        return $urls;
    }

    $urls = [];
    $post_types = post_type_exists('product') ? ['post', 'page', 'product'] : ['post', 'page'];
    $posts = get_posts([
        'post_type' => $post_types,
        'post_status' => 'publish',
        'fields' => 'ids',
        'posts_per_page' => -1,
    ]);

    foreach ($posts as $post_id) {
        $urls[] = [
            'url' => get_permalink($post_id),
            'type' => get_post_type($post_id) === 'post' ? 'Post' : 'Page',
            'category' => null,
        ];
    }

    return $urls;
}
