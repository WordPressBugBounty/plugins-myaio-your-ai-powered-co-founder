<?php
// File: modules/keyword-frequency.php

if ( ! defined('ABSPATH') ) { exit; }

require_once plugin_dir_path(__FILE__) . '../includes/sac-utils.php';

add_action('rest_api_init', function () {
    register_rest_route('myaio/v1', '/keyword-frequency', [
        'methods'             => WP_REST_Server::CREATABLE, // POST
        'callback'            => 'myaio_sac_keyword_frequency_check',
        // keep output unchanged (Unauthorized handled in callback)
        'permission_callback' => 'myaio_sac_rest_permission_check',
    ]);
});

function myaio_sac_keyword_frequency_count_for_text($content, array $keywords) {
    $content       = trim(wp_strip_all_tags((string) $content));
    $content_lower = mb_strtolower($content);

    $counts = [];
    foreach ($keywords as $keyword) {
        $kw      = mb_strtolower($keyword);
        $pattern = '/\b' . preg_quote($kw, '/') . '\b/u';
        preg_match_all($pattern, $content_lower, $matches);
        $counts[$kw] = count($matches[0]);
    }

    return $counts;
}

function myaio_sac_keyword_frequency_fetch_url_text($url) {
    $response = wp_remote_get($url, [
        'timeout'     => 15,
        'redirection' => 3,
        'user-agent'  => 'MYAIO Keyword Frequency/' . (defined('MYAIO_SAC_VERSION') ? MYAIO_SAC_VERSION : '1.0'),
    ]);

    if (is_wp_error($response)) {
        return '';
    }

    return (string) wp_remote_retrieve_body($response);
}

function myaio_sac_keyword_frequency_check( WP_REST_Request $request ) {

    // ✅ Consistent auth across all modules (same output)
    $auth = function_exists('myaio_sac_require_api_key_or_401') ? myaio_sac_require_api_key_or_401($request) : null;
    if ($auth !== true) {
        return $auth instanceof WP_REST_Response ? $auth : new WP_REST_Response(['error' => 'Unauthorized'], 401);
    }

    // Support JSON body + params
    $params = $request->get_json_params();
    if ( ! is_array($params) ) {
        $params = [];
    }

    // Keep your original validation + messages
    if (empty($params['keywords'])) {
        return new WP_REST_Response(['error' => 'Keywords are required'], 400);
    }

    $keywords = array_map('trim', explode(',', (string) $params['keywords']));
    $keywords = array_filter($keywords); // Remove empty strings
    $url      = isset($params['url']) ? (string) $params['url'] : null;

    $results = [];

    if ($url) {
        $context = function_exists('myaio_sac_resolve_url_to_content_context') ? myaio_sac_resolve_url_to_content_context($url) : [];
        if (empty($context['type']) || $context['type'] === 'none') {
            return new WP_REST_Response(['error' => 'Invalid or non-existent URL'], 404);
        }

        if ($context['type'] === 'post') {
            $post_id = !empty($context['post_id']) ? absint($context['post_id']) : 0;
            $post = $post_id ? get_post($post_id) : null;
            if (!$post || $post->post_status !== 'publish') {
                return new WP_REST_Response(['error' => 'Post not found or not published'], 404);
            }

            $content = trim(wp_strip_all_tags(apply_filters('myaio_the_content', $post->post_content)));
        } else {
            $content = myaio_sac_keyword_frequency_fetch_url_text($url);
            if ($content === '' && function_exists('myaio_sac_get_content_description_fallback')) {
                $content = myaio_sac_get_content_description_fallback($context);
            }
        }

        $results[] = [
            'title'          => function_exists('myaio_sac_get_content_context_title') ? myaio_sac_get_content_context_title($context) : '',
            'url'            => function_exists('myaio_sac_get_content_context_url') ? myaio_sac_get_content_context_url($context) : $url,
            'object_type'    => !empty($context['type']) ? (string) $context['type'] : '',
            'term_id'        => !empty($context['term_id']) ? (int) $context['term_id'] : 0,
            'taxonomy'       => !empty($context['taxonomy']) ? (string) $context['taxonomy'] : '',
            'keyword_counts' => myaio_sac_keyword_frequency_count_for_text($content, $keywords),
        ];

        return rest_ensure_response(['results' => $results]);
    }

    $post_types = ['post', 'page'];
    if (post_type_exists('product')) {
        $post_types[] = 'product';
    }

    $posts = get_posts([
        'post_type'   => $post_types,
        'post_status' => 'publish',
        'numberposts' => -1,
    ]);

    foreach ($posts as $post) {
        $content = trim(wp_strip_all_tags(apply_filters('myaio_the_content', $post->post_content)));

        $results[] = [
            'title'          => get_the_title($post),
            'url'            => get_permalink($post),
            'keyword_counts' => myaio_sac_keyword_frequency_count_for_text($content, $keywords),
        ];
    }

    if (function_exists('myaio_sac_get_product_taxonomies_for_resolution') && function_exists('myaio_sac_make_term_content_context')) {
        foreach (myaio_sac_get_product_taxonomies_for_resolution() as $taxonomy) {
            $terms = get_terms([
                'taxonomy'   => $taxonomy,
                'hide_empty' => false,
            ]);

            if (is_wp_error($terms) || empty($terms)) {
                continue;
            }

            foreach ((array) $terms as $term) {
                $context = myaio_sac_make_term_content_context($term, $taxonomy);
                $term_url = function_exists('myaio_sac_get_content_context_url') ? myaio_sac_get_content_context_url($context) : get_term_link($term);
                if (is_wp_error($term_url) || empty($term_url)) {
                    continue;
                }

                $content = myaio_sac_keyword_frequency_fetch_url_text($term_url);
                if ($content === '' && function_exists('myaio_sac_get_content_description_fallback')) {
                    $content = myaio_sac_get_content_description_fallback($context);
                }

                $results[] = [
                    'title'          => function_exists('myaio_sac_get_content_context_title') ? myaio_sac_get_content_context_title($context) : $term->name,
                    'url'            => $term_url,
                    'object_type'    => 'term',
                    'term_id'        => (int) $term->term_id,
                    'taxonomy'       => $taxonomy,
                    'keyword_counts' => myaio_sac_keyword_frequency_count_for_text($content, $keywords),
                ];
            }
        }
    }

    return rest_ensure_response(['results' => $results]);
}
