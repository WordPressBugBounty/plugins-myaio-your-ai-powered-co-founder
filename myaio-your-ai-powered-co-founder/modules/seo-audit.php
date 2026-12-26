<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// SEO Audit Module - Crawl Pages and Prepare API Endpoint (with API Key protection)

require_once plugin_dir_path(__FILE__) . '../includes/sac-utils.php';

if ( ! function_exists('myaio_sac_audit_normalize_image_key') ) {
    function myaio_sac_audit_normalize_image_key($url) {
        $url = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '' || stripos($url, 'data:image/') === 0) return '';

        if (function_exists('myaio_sac_normalize_image_dedupe_key')) {
            $key = myaio_sac_normalize_image_dedupe_key($url);
            if ($key !== '') return $key;
        }

        if (strpos($url, '//') === 0) {
            $url = (is_ssl() ? 'https:' : 'http:') . $url;
        } elseif (strpos($url, '/') === 0 && strpos($url, '//') !== 0) {
            $url = home_url($url);
        } elseif (!preg_match('#^https?://#i', $url)) {
            $url = home_url('/' . ltrim($url, '/'));
        }

        if (function_exists('attachment_url_to_postid')) {
            $attachment_id = (int) attachment_url_to_postid($url);
            if ($attachment_id > 0) return 'attachment:' . $attachment_id;
        }

        $parts = wp_parse_url($url);
        if (!is_array($parts)) return '';
        $host = isset($parts['host']) ? strtolower(preg_replace('/^www\./i', '', (string) $parts['host'])) : '';
        $path = isset($parts['path']) ? rawurldecode((string) $parts['path']) : '';
        if ($path === '') return '';
        $path = preg_replace('#/+#', '/', $path);
        $path = preg_replace('/-\d+x\d+(?=\.(jpg|jpeg|png|gif|webp|avif)\b)/i', '', $path);
        return strtolower(($host ? $host : '') . rtrim($path, '/'));
    }
}

if ( ! function_exists('myaio_sac_audit_img_candidate_urls') ) {
    function myaio_sac_audit_img_candidate_urls(DOMElement $img) {
        $attrs = ['data-large_image','data-o_src','data-full','data-full-url','data-src-large','data-src','data-lazy-src','data-original','src'];
        $urls = [];
        foreach ($attrs as $attr) {
            $value = trim((string) $img->getAttribute($attr));
            if ($value !== '') $urls[] = $value;
        }
        foreach (['srcset','data-srcset','data-lazy-srcset'] as $attr) {
            $srcset = trim((string) $img->getAttribute($attr));
            if ($srcset === '') continue;
            foreach (explode(',', $srcset) as $candidate) {
                $parts = preg_split('/\s+/', trim($candidate));
                if (!empty($parts[0])) $urls[] = (string) $parts[0];
            }
        }
        return array_values(array_filter(array_unique($urls)));
    }
}


add_action('rest_api_init', function () {
    register_rest_route('myaio/v1', '/crawl-site', [
        'methods'  => 'GET',
        'callback' => 'myaio_sac_crawl_site',
        'permission_callback' => 'myaio_sac_crawl_site_permission',
    ]);
});

/**
 * Permission callback for crawl-site endpoint
 * Uses the shared myaio_sac_validate_api_key() from includes/sac-utils.php
 */
if ( ! function_exists('myaio_sac_crawl_site_permission') ) {
    function myaio_sac_crawl_site_permission( WP_REST_Request $request ) {
        if ( function_exists('myaio_sac_validate_api_key') && myaio_sac_validate_api_key($request) ) {
            return true;
        }
        return new WP_Error('unauthorized', 'Invalid or unverified API key', ['status' => 401]);
    }
}


/**
 * Main crawl function
 */
function myaio_sac_crawl_site() {
    try {
        $urls = myaio_sac_audit_get_all_site_urls();
        $results = [];
        // Keep image reporting globally unique across the whole crawl response.
        // The same media file can appear on products, category archives, shop,
        // and normal pages; report/fetch it only at its first occurrence.
        $globalSeenImageKeys = [];

        foreach ($urls as $entry) {
            $url = $entry['url'];
            $type = $entry['type'];

            $context = function_exists('myaio_sac_resolve_url_to_content_context') ? myaio_sac_resolve_url_to_content_context($url) : [];
            if (empty($context['type']) || $context['type'] === 'none') continue;

            $post_id = !empty($context['post_id']) ? absint($context['post_id']) : 0;
            $post = $post_id ? get_post($post_id) : null;

            if ($post) {
                $content_html = $post->post_content;
            } else {
                $content_html = '';
                $response = wp_remote_get($url, [
                    'timeout'     => 12,
                    'redirection' => 3,
                    'user-agent'  => 'MYAIO SEO Audit/' . (defined('MYAIO_SAC_VERSION') ? MYAIO_SAC_VERSION : '1.0'),
                ]);
                if (!is_wp_error($response)) {
                    $content_html = (string) wp_remote_retrieve_body($response);
                }
                if ($content_html === '' && function_exists('myaio_sac_get_content_description_fallback')) {
                    $content_html = myaio_sac_get_content_description_fallback($context);
                }
            }

            if (empty($content_html)) continue;

            libxml_use_internal_errors(true);
            $dom = new DOMDocument();
            @$dom->loadHTML(mb_convert_encoding($content_html, 'HTML-ENTITIES', 'UTF-8'));

            // Title
            $seo_title = function_exists('myaio_sac_get_content_meta') ? myaio_sac_get_content_meta($context, '_myaio_seo_title', true) : '';
            $title = !empty($seo_title) ? $seo_title : (function_exists('myaio_sac_get_content_context_title') ? myaio_sac_get_content_context_title($context) : '');
            $title_length = mb_strlen($title);

            // Meta
            $metaDesc = function_exists('myaio_sac_get_content_meta') ? myaio_sac_get_content_meta($context, '_myaio_meta_description', true) : '';
            $metaDesc_length = mb_strlen((string) $metaDesc);

            $metaKeywords = function_exists('myaio_sac_get_content_meta') ? myaio_sac_get_content_meta($context, '_myaio_meta_keywords', true) : '';
            $metaKeywords_length = mb_strlen((string) $metaKeywords);

            // Headings H1-H4
            $heading_data = [];
            $heading_tags = ['h1','h2','h3','h4'];
            foreach ($heading_tags as $tag) {
                $nodes = $dom->getElementsByTagName($tag);
                $items = [];
                $index = 1;
                foreach ($nodes as $node) {
                    $text = trim($node->nodeValue);
                    $items[] = [
                        'index' => $index,
                        'text' => $text,
                        'length' => mb_strlen($text),
                        'within_limit' => mb_strlen($text) <= 60
                    ];
                    $index++;
                }
                $heading_data[$tag] = $items;
            }

            // Images missing alt: dedupe WooCommerce thumbnails/galleries by attachment/canonical URL.
            $missingAltImages = [];
            $seenImageKeys =& $globalSeenImageKeys;
            foreach ($dom->getElementsByTagName('img') as $img) {
                if (!$img instanceof DOMElement) continue;
                $alt = trim($img->getAttribute('alt'));
                if ($alt !== '') continue;

                $candidates = myaio_sac_audit_img_candidate_urls($img);
                if (empty($candidates)) continue;

                $displayUrl = $candidates[0];
                $key = '';
                foreach ($candidates as $candidate) {
                    $candidate_key = myaio_sac_audit_normalize_image_key($candidate);
                    if ($candidate_key !== '') {
                        $key = $candidate_key;
                        break;
                    }
                }
                if ($key === '') continue;
                if (isset($seenImageKeys[$key])) continue;

                $seenImageKeys[$key] = true;
                $missingAltImages[] = preg_replace('/-\d+x\d+(?=\.(jpg|jpeg|png|gif|webp|avif)\b)/i', '', $displayUrl);
            }

            // Compile issues
            $issues = [];
            if (empty($title)) $issues[] = 'Missing title tag';
            if ($title_length > 60) $issues[] = 'Title exceeds 60 characters';
            if (empty($metaDesc)) $issues[] = 'Missing meta description';
            if ($metaDesc_length > 160) $issues[] = 'Meta description exceeds 160 characters';
            if (empty($metaKeywords)) $issues[] = 'Missing meta keywords';
            if ($metaKeywords_length > 255) $issues[] = 'Meta keywords exceeds 255 characters';
            foreach ($heading_tags as $tag) {
                if (empty($heading_data[$tag])) $issues[] = "Missing $tag tag";
            }
            foreach ($missingAltImages as $imgUrl) {
                $issues[] = "Image missing alt: $imgUrl";
            }

            $results[] = [
                'url' => $url,
                'type' => function_exists('myaio_sac_get_content_context_type') ? myaio_sac_get_content_context_type($context) : $type,
                'object_type' => !empty($context['type']) ? (string) $context['type'] : '',
                'post_id' => $post_id,
                'term_id' => !empty($context['term_id']) ? absint($context['term_id']) : 0,
                'taxonomy' => !empty($context['taxonomy']) ? (string) $context['taxonomy'] : '',
                'title' => $title,
                'title_length' => $title_length,
                'meta_description' => $metaDesc,
                'meta_description_length' => $metaDesc_length,
                'meta_keywords' => $metaKeywords,
                'meta_keywords_length' => $metaKeywords_length,
                'headings' => $heading_data,
                'images_missing_alt' => $missingAltImages,
                'issues' => $issues
            ];
        }

        return rest_ensure_response(['results' => $results]);

    } catch (Throwable $e) {
        return new WP_REST_Response([
            'error' => 'Internal Server Error',
            'message' => $e->getMessage(),
        ], 500);
    }
}

/**
 * Helper function to get all site URLs (posts + pages)
 */
function myaio_sac_audit_get_all_site_urls() {
    $urls = [];
    $args = [
        'post_type' => post_type_exists('product') ? ['post','page','product'] : ['post','page'],
        'post_status' => 'publish',
        'fields' => 'ids',
        'posts_per_page' => -1
    ];
    $posts = get_posts($args);
    foreach ($posts as $post_id) {
        $urls[] = [
            'url' => get_permalink($post_id),
            'type' => get_post_type($post_id)
        ];
    }

    if (function_exists('myaio_sac_get_product_taxonomies_for_resolution')) {
        foreach (myaio_sac_get_product_taxonomies_for_resolution() as $taxonomy) {
            $terms = get_terms([
                'taxonomy' => $taxonomy,
                'hide_empty' => false,
            ]);
            if (is_wp_error($terms) || empty($terms)) continue;
            foreach ($terms as $term) {
                $link = get_term_link($term);
                if (!is_wp_error($link)) {
                    $urls[] = [
                        'url' => $link,
                        'type' => $taxonomy,
                    ];
                }
            }
        }
    }

    return $urls;
}
