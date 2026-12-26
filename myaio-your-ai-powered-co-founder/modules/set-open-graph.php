<?php
// Prevent direct file access
if (!defined('ABSPATH')) {
    exit;
}

require_once plugin_dir_path(__FILE__) . '../includes/sac-utils.php';

// Register the endpoint properly within rest_api_init
add_action('rest_api_init', function () {
    register_rest_route('myaio/v1', '/set-open-graph', [
        'methods' => 'POST',
        'callback' => 'myaio_sac_set_open_graph_data',
        'permission_callback' => 'myaio_sac_rest_permission_check',
    ]);
});

function myaio_sac_set_open_graph_data(WP_REST_Request $request) {
    // URL is required
    $url = esc_url_raw($request->get_param('url'));
    if (empty($url)) {
        return new WP_REST_Response(['error' => 'Missing required field url'], 400);
    }

    // Resolve URL to a generic content context. Post-backed URLs keep using post meta;
    // product category/tag/plugin product taxonomy archives use term meta.
    $context = function_exists('myaio_sac_resolve_url_to_content_context')
        ? myaio_sac_resolve_url_to_content_context($url)
        : [];

    if (empty($context['type']) || $context['type'] === 'none') {
        $post_id = function_exists('myaio_sac_resolve_url_to_post_id')
            ? myaio_sac_resolve_url_to_post_id($url)
            : (int) url_to_postid($url);
        $context = $post_id ? myaio_sac_make_post_content_context($post_id) : [];
    }

    if (empty($context['type']) || $context['type'] === 'none') {
        return new WP_REST_Response(['error' => 'Unable to resolve url to a supported post/page/product/term archive'], 404);
    }

    $updated = [
        'object_type' => $context['type'],
        'post_id'     => !empty($context['post_id']) ? (int) $context['post_id'] : 0,
        'term_id'     => !empty($context['term_id']) ? (int) $context['term_id'] : 0,
        'taxonomy'    => !empty($context['taxonomy']) ? (string) $context['taxonomy'] : '',
        'url'         => function_exists('myaio_sac_get_content_context_url') ? myaio_sac_get_content_context_url($context) : $url,
    ];

    if ($request->has_param('title')) {
        $og_title = sanitize_text_field($request->get_param('title'));
        if ($og_title !== '') {
            myaio_sac_update_content_meta($context, '_myaio_og_title', $og_title);
            $updated['og:title'] = $og_title;
        }
    }

    if ($request->has_param('description')) {
        $og_desc = sanitize_textarea_field($request->get_param('description'));
        if ($og_desc !== '') {
            myaio_sac_update_content_meta($context, '_myaio_og_description', $og_desc);
            $updated['og:description'] = $og_desc;
        }
    }

    if ($request->has_param('og_url')) {
        $og_url = esc_url_raw($request->get_param('og_url'));
        if ($og_url !== '') {
            myaio_sac_update_content_meta($context, '_myaio_og_url', $og_url);
            $updated['og:url'] = $og_url;
        }
    }

    // Optional og:image. Prefer og_image while retaining the original image field.
    $image_param = null;
    foreach (['og_image', 'og:image', 'image'] as $image_key) {
        if ($request->has_param($image_key)) {
            $image_param = $request->get_param($image_key);
            break;
        }
    }

    if ($image_param !== null) {
        $raw_image = trim((string) $image_param);
        if ($raw_image === '') {
            myaio_sac_delete_content_meta($context, '_myaio_og_image');
            myaio_sac_delete_content_meta($context, '_myaio_social_image');
            $updated['og:image'] = '';
        } else {
            $img = esc_url_raw($raw_image);
        }

        if ($raw_image !== '' && $img !== '') {
            myaio_sac_update_content_meta($context, '_myaio_og_image', $img);
            $updated['og:image'] = $img;
        }
    }

    return rest_ensure_response([
        'success' => true,
        'message' => 'Open Graph meta tags stored for URL',
        'stored'  => $updated,
    ]);
}
