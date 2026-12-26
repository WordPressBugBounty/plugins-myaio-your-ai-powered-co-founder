<?php
// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

require_once plugin_dir_path(__FILE__) . '../includes/sac-utils.php';

// Register the API route properly
add_action('rest_api_init', function () {
    register_rest_route('myaio/v1', '/set-twitter-card', [
        'methods' => 'POST',
        'callback' => 'myaio_sac_set_twitter_card_data',
        'permission_callback' => 'myaio_sac_rest_permission_check',
    ]);
});

function myaio_sac_set_twitter_card_data(WP_REST_Request $request) {
    // Validate URL
    $url = esc_url_raw($request->get_param('url'));
    if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
        return new WP_REST_Response(['error' => 'Invalid or missing URL'], 400);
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

    if ($request->has_param('card')) {
        $card = sanitize_text_field($request->get_param('card'));
        if ($card !== '') {
            myaio_sac_update_content_meta($context, '_myaio_twitter_card', $card);
            $updated['twitter:card'] = $card;
        }
    }

    if ($request->has_param('title')) {
        $title = sanitize_text_field($request->get_param('title'));
        if ($title !== '') {
            myaio_sac_update_content_meta($context, '_myaio_twitter_title', $title);
            $updated['twitter:title'] = $title;
        }
    }

    if ($request->has_param('description')) {
        $desc = sanitize_textarea_field($request->get_param('description'));
        if ($desc !== '') {
            myaio_sac_update_content_meta($context, '_myaio_twitter_description', $desc);
            $updated['twitter:description'] = $desc;
        }
    }

    $image_param = null;
    foreach (['twitter_image', 'twitter:image', 'image'] as $image_key) {
        if ($request->has_param($image_key)) {
            $image_param = $request->get_param($image_key);
            break;
        }
    }

    if ($image_param !== null) {
        $raw_image = trim((string) $image_param);
        if ($raw_image === '') {
            myaio_sac_delete_content_meta($context, '_myaio_twitter_image');
            myaio_sac_update_content_meta($context, '_myaio_twitter_image_disabled', '1');
            $updated['twitter:image'] = '';
        } else {
            $image = esc_url_raw($raw_image);
        }

        if ($raw_image !== '' && $image !== '') {
            myaio_sac_update_content_meta($context, '_myaio_twitter_image', $image);
            myaio_sac_delete_content_meta($context, '_myaio_twitter_image_disabled');
            $updated['twitter:image'] = $image;
        }
    }

    if ($request->has_param('site')) {
        $site = sanitize_text_field($request->get_param('site'));
        if ($site !== '') {
            myaio_sac_update_content_meta($context, '_myaio_twitter_site', $site);
            $updated['twitter:site'] = $site;
        }
    }

    return rest_ensure_response([
        'success' => true,
        'message' => "Twitter card meta tags stored for $url",
        'data'    => $updated,
    ]);
}
