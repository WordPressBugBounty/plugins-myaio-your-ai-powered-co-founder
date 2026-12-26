<?php
/**
 * Module: SEO Fix API (production-ready)
 * Route: POST /wp-json/myaio/v1/fix-issues
 *
 * Notes:
 *  - Keeps SAME issue cases and behavior you shared (working logic).
 *  - Adds function prefix: myaio_sac_
 *  - Uses shared permission callback from includes/sac-utils.php:
 *      myaio_sac_rest_permission_check
 */

if (!defined('ABSPATH')) exit;

// If utils are not loaded globally in your plugin bootstrap, include them here:
if ( ! function_exists( 'myaio_sac_rest_permission_check' ) ) {
	$path = plugin_dir_path( __FILE__ ) . '../includes/sac-utils.php';

	if ( file_exists( $path ) ) {
		require_once $path;
	}
}

// ---------------- API ROUTE ----------------
add_action('rest_api_init', function () {
    register_rest_route('myaio/v1', '/fix-issues', [
        'methods'  => 'POST',
        'callback' => 'myaio_sac_fix_issues',

        // ✅ Use shared API key validation
        'permission_callback' => function ($request) {
            if (function_exists('myaio_sac_rest_permission_check')) {
                return myaio_sac_rest_permission_check($request);
            }
            // If utils not loaded for some reason, fallback to deny (secure default)
            return new WP_Error('unauthorized', 'Invalid or unverified API key', ['status' => 401]);
        },
    ]);
});
add_action('wp_head', function () {
    global $myaio_sac_robots_meta_printed;
    if ( ! empty( $myaio_sac_robots_meta_printed ) ) return;
    // "Discourage search engines" is on: keep WordPress core's noindex only.
    if ( '0' === (string) get_option( 'blog_public', '1' ) ) return;

    $context = function_exists('myaio_sac_get_current_content_context')
        ? myaio_sac_get_current_content_context(true)
        : [];
    if (empty($context['type']) || $context['type'] === 'none') return;

    $robots = function_exists('myaio_sac_get_content_meta') ? myaio_sac_get_content_meta($context, '_myaio_meta_robots', true) : '';
    if (!$robots && function_exists('myaio_sac_get_content_meta')) $robots = myaio_sac_get_content_meta($context, '_myaio_seo_robots', true);

    $robots = trim((string) $robots);
    if ($robots === '') return;

    echo '<meta name="robots" content="' . esc_attr($robots) . '">' . "\n";
    $myaio_sac_robots_meta_printed = true;
}, 1);

add_action('wp_head', function () {
    $context = function_exists('myaio_sac_get_current_content_context')
        ? myaio_sac_get_current_content_context(true)
        : [];
    if (empty($context['type']) || $context['type'] === 'none') return;

    $keywords = function_exists('myaio_sac_get_content_meta') ? myaio_sac_get_content_meta($context, '_myaio_meta_keywords', true) : '';
    if (!$keywords && function_exists('myaio_sac_get_content_meta')) $keywords = myaio_sac_get_content_meta($context, '_myaio_seo_keywords', true);

    $keywords = trim((string) $keywords);
    if ($keywords === '') return;

    echo '<meta name="keywords" content="' . esc_attr($keywords) . '">' . "\n";
}, 1);

// ---------------- META OUTPUT ----------------
add_filter('document_title_parts', function ($title) {
    $context = function_exists('myaio_sac_get_current_content_context')
        ? myaio_sac_get_current_content_context(true)
        : [];

    if (!empty($context['type']) && $context['type'] !== 'none' && function_exists('myaio_sac_get_content_meta')) {
        $seo_title = myaio_sac_get_content_meta($context, '_myaio_seo_title', true);
        if (!empty($seo_title)) {
            $title['title'] = $seo_title;
        }
    }

    return $title;
});

add_filter('rank_math/frontend/description', function ($desc) {
    $context = function_exists('myaio_sac_get_current_content_context')
        ? myaio_sac_get_current_content_context(true)
        : [];

    if (empty($context['type']) || $context['type'] === 'none' || !function_exists('myaio_sac_get_content_meta')) {
        return $desc;
    }

    $custom = myaio_sac_get_content_meta($context, '_myaio_meta_description', true);
    return !empty($custom) ? $custom : $desc;
});


/* -------------------------------------------------------------------------
 * Front-end render-time deployment safety net for WooCommerce/plugin pages.
 *
 * Normal pages/products still keep the existing post-content/Elementor writes.
 * Archive/endpoints/plugin-rendered WooCommerce screens often do not have editable
 * post_content, so persistent fixes are stored in post/term meta and applied to the
 * final HTML only on the matching front-end context.
 * ------------------------------------------------------------------------- */
if (!function_exists('myaio_sac_normalize_frontend_image_url_key')) {
    function myaio_sac_normalize_frontend_image_url_key($url) {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }

        if (strpos($url, '//') === 0) {
            $url = (is_ssl() ? 'https:' : 'http:') . $url;
        } elseif (strpos($url, '/') === 0 && strpos($url, '//') !== 0) {
            $url = home_url($url);
        } elseif (!preg_match('~^https?://~i', $url)) {
            $url = home_url('/' . ltrim($url, '/'));
        }

        if (function_exists('attachment_url_to_postid')) {
            $attachment_id = (int) attachment_url_to_postid($url);
            if ($attachment_id > 0) {
                return 'attachment:' . $attachment_id;
            }
        }

        $parts = wp_parse_url($url);
        if (!is_array($parts)) {
            return '';
        }

        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        $path = isset($parts['path']) ? rawurldecode((string) $parts['path']) : '';
        if ($path === '') {
            return '';
        }

        $host = preg_replace('/^www\./i', '', $host);
        $path = preg_replace('#/+#', '/', $path);
        $path = preg_replace('/-\d+x\d+(?=\.(jpg|jpeg|png|gif|webp|avif)\b)/i', '', $path);
        $path = rtrim($path, '/');

        $home_parts = wp_parse_url(home_url('/'));
        $home_host  = is_array($home_parts) && !empty($home_parts['host']) ? strtolower(preg_replace('/^www\./i', '', (string) $home_parts['host'])) : '';

        if ($home_host !== '' && $host === $home_host) {
            return strtolower($path);
        }

        return strtolower(($host ? $host : '') . $path);
    }
}

if (!function_exists('myaio_sac_get_prepared_image_alt_map')) {
    function myaio_sac_get_prepared_image_alt_map() {
        static $prepared = null;
        if (is_array($prepared)) {
            return $prepared;
        }

        $raw_map = get_option('myaio_image_alt_map', []);
        if (!is_array($raw_map)) {
            $raw_map = [];
        }

        $prepared = [
            'raw'        => [],
            'normalized' => [],
        ];

        foreach ($raw_map as $url => $alt) {
            $url = trim((string) $url);
            $alt = sanitize_text_field((string) $alt);
            if ($url === '' || $alt === '') {
                continue;
            }

            $prepared['raw'][$url] = $alt;
            $norm = myaio_sac_normalize_frontend_image_url_key($url);
            if ($norm !== '') {
                $prepared['normalized'][$norm] = $alt;
            }

            if (function_exists('attachment_url_to_postid')) {
                $attachment_id = (int) attachment_url_to_postid($url);
                if ($attachment_id > 0) {
                    $prepared['normalized']['attachment:' . $attachment_id] = $alt;
                }
            }
        }

        return $prepared;
    }
}

if (!function_exists('myaio_sac_find_deployed_alt_for_image_url')) {
    function myaio_sac_find_deployed_alt_for_image_url($url, $prepared_map = null) {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }

        $prepared_map = is_array($prepared_map) ? $prepared_map : myaio_sac_get_prepared_image_alt_map();
        if (empty($prepared_map['raw']) && empty($prepared_map['normalized'])) {
            return '';
        }

        if (isset($prepared_map['raw'][$url])) {
            return (string) $prepared_map['raw'][$url];
        }

        $norm = myaio_sac_normalize_frontend_image_url_key($url);
        if ($norm !== '' && isset($prepared_map['normalized'][$norm])) {
            return (string) $prepared_map['normalized'][$norm];
        }

        return '';
    }
}

if (!function_exists('myaio_sac_extract_image_urls_from_tag')) {
    function myaio_sac_extract_image_urls_from_tag($img_tag) {
        $img_tag = (string) $img_tag;
        $urls    = [];

        $attrs = [
            'src',
            'data-src',
            'data-lazy-src',
            'data-original',
            'data-src-large',
            'data-large_image',
            'data-o_src',
            'data-full',
            'data-full-url',
        ];

        foreach ($attrs as $attr) {
            if (preg_match('/\b' . preg_quote($attr, '/') . '\s*=\s*(["\'])(.*?)\1/is', $img_tag, $m)) {
                $value = trim(html_entity_decode((string) $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($value !== '') {
                    $urls[] = $value;
                }
            }
        }

        foreach (['srcset', 'data-srcset', 'data-lazy-srcset'] as $attr) {
            if (!preg_match('/\b' . preg_quote($attr, '/') . '\s*=\s*(["\'])(.*?)\1/is', $img_tag, $m)) {
                continue;
            }

            $srcset = html_entity_decode((string) $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            foreach (explode(',', $srcset) as $candidate) {
                $candidate = trim($candidate);
                if ($candidate === '') {
                    continue;
                }
                $parts = preg_split('/\s+/', $candidate);
                if (!empty($parts[0])) {
                    $urls[] = trim((string) $parts[0]);
                }
            }
        }

        $deduped = [];
        foreach ($urls as $url) {
            $url = trim((string) $url);
            if ($url === '' || stripos($url, 'data:image/') === 0) {
                continue;
            }
            $key = myaio_sac_normalize_frontend_image_url_key($url);
            $deduped[$key ?: $url] = $url;
        }

        return array_values($deduped);
    }
}

if (!function_exists('myaio_sac_apply_deployed_alt_to_img_tag')) {
    function myaio_sac_apply_deployed_alt_to_img_tag($img_tag, $prepared_map = null) {
        $img_tag = (string) $img_tag;
        if ($img_tag === '') {
            return $img_tag;
        }

        $prepared_map = is_array($prepared_map) ? $prepared_map : myaio_sac_get_prepared_image_alt_map();
        if (empty($prepared_map['raw']) && empty($prepared_map['normalized'])) {
            return $img_tag;
        }

        $alt = '';
        foreach (myaio_sac_extract_image_urls_from_tag($img_tag) as $candidate_url) {
            $alt = myaio_sac_find_deployed_alt_for_image_url($candidate_url, $prepared_map);
            if ($alt !== '') {
                break;
            }
        }

        if ($alt === '') {
            return $img_tag;
        }

        $alt_attr = 'alt="' . esc_attr($alt) . '"';
        if (preg_match('/\balt\s*=\s*(["\']).*?\1/is', $img_tag)) {
            return preg_replace('/\balt\s*=\s*(["\']).*?\1/is', $alt_attr, $img_tag, 1);
        }

        return preg_replace('/<img\b/i', '<img ' . $alt_attr, $img_tag, 1);
    }
}

if (!function_exists('myaio_sac_apply_deployed_image_alt_map_to_html')) {
    function myaio_sac_apply_deployed_image_alt_map_to_html($html) {
        if (!is_string($html) || stripos($html, '<img') === false) {
            return $html;
        }

        $prepared_map = myaio_sac_get_prepared_image_alt_map();
        if (empty($prepared_map['raw']) && empty($prepared_map['normalized'])) {
            return $html;
        }

        return preg_replace_callback('/<img\b[^>]*>/is', function ($m) use ($prepared_map) {
            return myaio_sac_apply_deployed_alt_to_img_tag($m[0], $prepared_map);
        }, $html);
    }
}

if (!function_exists('myaio_sac_apply_explicit_alt_map_to_attachment_attrs')) {
    function myaio_sac_apply_explicit_alt_map_to_attachment_attrs($attr, $attachment) {
        if (!is_array($attr)) {
            $attr = [];
        }

        $prepared_map = myaio_sac_get_prepared_image_alt_map();
        if (empty($prepared_map['raw']) && empty($prepared_map['normalized'])) {
            return $attr;
        }

        $attachment_id = is_object($attachment) && !empty($attachment->ID) ? absint($attachment->ID) : 0;
        if ($attachment_id > 0) {
            $key = 'attachment:' . $attachment_id;
            if (isset($prepared_map['normalized'][$key])) {
                $attr['alt'] = sanitize_text_field($prepared_map['normalized'][$key]);
                return $attr;
            }
        }

        $url = $attachment_id > 0 ? wp_get_attachment_url($attachment_id) : '';
        $alt = $url ? myaio_sac_find_deployed_alt_for_image_url($url, $prepared_map) : '';
        if ($alt !== '') {
            $attr['alt'] = sanitize_text_field($alt);
        }

        return $attr;
    }
}
add_filter('wp_get_attachment_image_attributes', 'myaio_sac_apply_explicit_alt_map_to_attachment_attrs', 999, 2);

if (!function_exists('myaio_sac_normalize_heading_compare_text')) {
    function myaio_sac_normalize_heading_compare_text($text) {
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = wp_strip_all_tags($text);
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim((string) $text);
    }
}

if (!function_exists('myaio_sac_get_heading_overrides_for_context')) {
    function myaio_sac_get_heading_overrides_for_context($context) {
        if (empty($context['type']) || $context['type'] === 'none' || !function_exists('myaio_sac_get_content_meta')) {
            return [];
        }

        $overrides = myaio_sac_get_content_meta($context, '_myaio_heading_overrides', true);
        return is_array($overrides) ? $overrides : [];
    }
}

if (!function_exists('myaio_sac_store_heading_override_for_context')) {
    function myaio_sac_store_heading_override_for_context($context, $level, $data) {
        if (empty($context['type']) || $context['type'] === 'none' || !function_exists('myaio_sac_update_content_meta')) {
            return false;
        }

        $level = (int) $level;
        if ($level < 1 || $level > 6) {
            return false;
        }

        $overrides = myaio_sac_get_heading_overrides_for_context($context);
        $key       = 'h' . $level;

        $new_override = [
            'level'        => $level,
            'new_text'     => sanitize_text_field((string) ($data['new_text'] ?? '')),
            'new_html'     => wp_kses_post((string) ($data['new_html'] ?? '')),
            'old_text'     => sanitize_text_field((string) ($data['old_text'] ?? '')),
            'old_html'     => wp_kses_post((string) ($data['old_html'] ?? '')),
            'target_index' => max(0, (int) ($data['target_index'] ?? 0)),
            'updated_at'   => gmdate('c'),
        ];

        if ($new_override['new_text'] === '' && $new_override['new_html'] === '') {
            return false;
        }

        // Backward compatible storage: older builds stored one override per tag
        // as an associative array. Newer builds store a list so multiple H2s on
        // product pages, such as Product description and Additional information,
        // can both be deployed without overwriting each other.
        $bucket = isset($overrides[$key]) ? $overrides[$key] : [];
        if (is_array($bucket) && isset($bucket['level'])) {
            $bucket = [$bucket];
        }
        if (!is_array($bucket)) {
            $bucket = [];
        }

        $replaced = false;
        foreach ($bucket as $idx => $existing) {
            if (!is_array($existing)) {
                continue;
            }
            $same_target = false;
            if (!empty($new_override['target_index']) && (int)($existing['target_index'] ?? 0) === (int)$new_override['target_index']) {
                $same_target = true;
            } elseif ($new_override['old_text'] !== '' && sanitize_text_field((string)($existing['old_text'] ?? '')) === $new_override['old_text']) {
                $same_target = true;
            } elseif ($new_override['old_html'] !== '' && wp_kses_post((string)($existing['old_html'] ?? '')) === $new_override['old_html']) {
                $same_target = true;
            }

            if ($same_target) {
                $bucket[$idx] = $new_override;
                $replaced = true;
                break;
            }
        }

        if (!$replaced) {
            $bucket[] = $new_override;
        }

        $overrides[$key] = array_values(array_filter($bucket, 'is_array'));

        $updated = myaio_sac_update_content_meta($context, '_myaio_heading_overrides', $overrides);
        if ($updated) {
            return true;
        }

        $stored = myaio_sac_get_heading_overrides_for_context($context);
        return isset($stored[$key]) && is_array($stored[$key]);
    }
}

if (!function_exists('myaio_sac_replace_heading_in_final_html')) {
    function myaio_sac_replace_heading_in_final_html($html, $tag, $replacement_inner, $old_html = '', $old_text = '', $target_index = 0) {
        $tag = strtolower((string) $tag);
        if (!preg_match('/^h[1-6]$/', $tag) || $replacement_inner === '') {
            return [$html, false];
        }

        $changed = false;

        if ((int) $target_index > 0) {
            $i = 0;
            $new_html = preg_replace_callback('/<' . $tag . '\b[^>]*>.*?<\/' . $tag . '>/is', function ($m) use (&$i, $target_index, $tag, $replacement_inner, &$changed) {
                $i++;
                if ($i !== (int) $target_index) {
                    return $m[0];
                }
                $changed = true;
                return preg_replace('/(<' . $tag . '\b[^>]*>).*?(<\/' . $tag . '>)/is', '$1' . $replacement_inner . '$2', $m[0], 1);
            }, $html);

            return [$new_html ?? $html, $changed];
        }

        if ($old_html !== '') {
            $pattern = '/(<' . $tag . '\b[^>]*>)\s*' . preg_quote($old_html, '/') . '\s*(<\/' . $tag . '>)/is';
            $new_html = preg_replace($pattern, '$1' . $replacement_inner . '$2', $html, 1, $count);
            return [$new_html ?? $html, !empty($count)];
        }

        if ($old_text !== '') {
            $old_norm = myaio_sac_normalize_heading_compare_text($old_text);
            $new_html = preg_replace_callback('/(<' . $tag . '\b[^>]*>)(.*?)(<\/' . $tag . '>)/is', function ($m) use ($old_norm, $replacement_inner, &$changed) {
                if ($changed) {
                    return $m[0];
                }
                $current = myaio_sac_normalize_heading_compare_text($m[2]);
                if ($old_norm !== '' && $current === $old_norm) {
                    $changed = true;
                    return $m[1] . $replacement_inner . $m[3];
                }
                return $m[0];
            }, $html);

            return [$new_html ?? $html, $changed];
        }

        return [$html, false];
    }
}

if (!function_exists('myaio_sac_final_html_contains_heading_text')) {
    function myaio_sac_final_html_contains_heading_text($html, $tag, $text) {
        $text = myaio_sac_normalize_heading_compare_text($text);
        if ($text === '') {
            return false;
        }

        if (!preg_match_all('/<' . preg_quote($tag, '/') . '\b[^>]*>(.*?)<\/' . preg_quote($tag, '/') . '>/is', $html, $matches)) {
            return false;
        }

        foreach ((array) $matches[1] as $inner) {
            if (myaio_sac_normalize_heading_compare_text($inner) === $text) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('myaio_sac_insert_heading_into_final_html')) {
    function myaio_sac_insert_heading_into_final_html($html, $tag, $replacement_inner) {
        $tag = strtolower((string) $tag);
        if (!preg_match('/^h[1-6]$/', $tag) || $replacement_inner === '') {
            return [$html, false];
        }

        $heading_html = '<' . $tag . ' class="myaio-deployed-heading myaio-deployed-' . esc_attr($tag) . '">' . $replacement_inner . '</' . $tag . '>' . "\n";

        $patterns = [
            '/(<main\b[^>]*>)/i',
            '/(<article\b[^>]*>)/i',
            '/(<div\b[^>]*(?:id|class)\s*=\s*(["\'])(?:[^"\']*\b(?:primary|content|main|site-main|woocommerce)\b[^"\']*)\2[^>]*>)/i',
            '/(<body\b[^>]*>)/i',
        ];

        foreach ($patterns as $pattern) {
            $new_html = preg_replace($pattern, '$1' . "\n" . $heading_html, $html, 1, $count);
            if (!empty($count)) {
                return [$new_html, true];
            }
        }

        return [$heading_html . $html, true];
    }
}

if (!function_exists('myaio_sac_apply_heading_overrides_to_html')) {
    function myaio_sac_apply_heading_overrides_to_html($html, $context = null) {
        if (!is_string($html) || stripos($html, '<body') === false) {
            return $html;
        }

        if (!is_array($context)) {
            $context = function_exists('myaio_sac_get_current_content_context') ? myaio_sac_get_current_content_context(true) : [];
        }

        $overrides = myaio_sac_get_heading_overrides_for_context($context);
        if (empty($overrides)) {
            return $html;
        }

        foreach ($overrides as $key => $override_group) {
            $group = [];
            if (is_array($override_group) && isset($override_group['level'])) {
                $group = [$override_group];
            } elseif (is_array($override_group)) {
                $group = $override_group;
            }

            foreach ($group as $override) {
                if (!is_array($override)) {
                    continue;
                }

                $level = !empty($override['level']) ? (int) $override['level'] : (preg_match('/^h([1-6])$/', (string) $key, $m) ? (int) $m[1] : 0);
                if ($level < 1 || $level > 6) {
                    continue;
                }

                $tag       = 'h' . $level;
                $new_html  = !empty($override['new_html']) ? wp_kses_post((string) $override['new_html']) : '';
                $new_text  = !empty($override['new_text']) ? sanitize_text_field((string) $override['new_text']) : '';
                $old_html  = !empty($override['old_html']) ? (string) $override['old_html'] : '';
                $old_text  = !empty($override['old_text']) ? (string) $override['old_text'] : '';
                $target    = !empty($override['target_index']) ? (int) $override['target_index'] : 0;

                $replacement_inner = $new_html !== '' ? $new_html : esc_html($new_text);
                if ($replacement_inner === '') {
                    continue;
                }

                [$html, $changed] = myaio_sac_replace_heading_in_final_html($html, $tag, $replacement_inner, $old_html, $old_text, $target);

                if (!$changed) {
                    $desired_text = $new_text !== '' ? $new_text : myaio_sac_normalize_heading_compare_text($new_html);
                    // Only insert a missing heading when there was no old selector.
                    // If old_text/old_html was provided, failing to match means we
                    // should avoid adding a duplicate heading in a WooCommerce template.
                    if ($old_text === '' && $old_html === '' && !myaio_sac_final_html_contains_heading_text($html, $tag, $desired_text)) {
                        [$html, $changed] = myaio_sac_insert_heading_into_final_html($html, $tag, $replacement_inner);
                    }
                }
            }
        }

        return $html;
    }
}

if (!function_exists('myaio_sac_frontend_html_fixes_buffer')) {
    function myaio_sac_frontend_html_fixes_buffer($html) {
        if (!is_string($html) || $html === '') {
            return $html;
        }

        if (stripos($html, '<html') === false && stripos($html, '<body') === false) {
            return $html;
        }

        $context = function_exists('myaio_sac_get_current_content_context') ? myaio_sac_get_current_content_context(true) : [];
        $html = myaio_sac_apply_heading_overrides_to_html($html, $context);
        $html = myaio_sac_apply_deployed_image_alt_map_to_html($html);

        return $html;
    }
}

add_action('template_redirect', function () {
    if (is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_robots() || is_trackback()) {
        return;
    }

    if (defined('REST_REQUEST') && REST_REQUEST) {
        return;
    }

    $context = function_exists('myaio_sac_get_current_content_context') ? myaio_sac_get_current_content_context(true) : [];
    $has_headings = !empty($context['type']) && $context['type'] !== 'none' && !empty(myaio_sac_get_heading_overrides_for_context($context));

    $prepared_map = myaio_sac_get_prepared_image_alt_map();
    $has_alt_map  = !empty($prepared_map['raw']) || !empty($prepared_map['normalized']);

    if (!$has_headings && !$has_alt_map) {
        return;
    }

    ob_start('myaio_sac_frontend_html_fixes_buffer');
}, 1);

// ---------------- MAIN CALLBACK ----------------
function myaio_sac_fix_issues(WP_REST_Request $request) {
    nocache_headers();

    // --- INPUT (same params) ---
    $url         = esc_url_raw($request->get_param('url'));
    $issues      = (array) ($request->get_param('issues') ?? []);
    $values      = (array) ($request->get_param('values') ?? []);
    $image_fixes = (array) ($request->get_param('image_fixes') ?? []);
    $mode        = strtolower(sanitize_text_field($request->get_param('mode') ?? 'apply'));

    if (empty($url)) {
        return new WP_REST_Response(['error' => 'Missing url'], 400);
    }

    $content_context = function_exists('myaio_sac_resolve_url_to_content_context')
        ? myaio_sac_resolve_url_to_content_context($url)
        : [];

    if (empty($content_context['type']) || $content_context['type'] === 'none') {
        $legacy_post_id = function_exists('myaio_sac_resolve_url_to_post_id')
            ? myaio_sac_resolve_url_to_post_id($url)
            : (int) url_to_postid($url);
        $content_context = $legacy_post_id && function_exists('myaio_sac_make_post_content_context')
            ? myaio_sac_make_post_content_context($legacy_post_id)
            : [];
    }

    if (empty($content_context['type']) || $content_context['type'] === 'none') {
        return new WP_REST_Response(['error' => 'Invalid URL / no supported post, page, product, WooCommerce page, or product term archive found'], 404);
    }

    $post_id         = !empty($content_context['post_id']) ? absint($content_context['post_id']) : 0;
    $term_id         = !empty($content_context['term_id']) ? absint($content_context['term_id']) : 0;
    $is_term_context = !empty($content_context['type']) && $content_context['type'] === 'term';
    $is_post_context = !empty($content_context['type']) && $content_context['type'] === 'post' && $post_id > 0;

    $post = $is_post_context ? get_post($post_id) : null;
    if ($is_post_context && !$post) return new WP_REST_Response(['error' => 'Post not found'], 404);

    $content_original = $is_post_context ? (string) $post->post_content : (function_exists('myaio_sac_get_content_description_fallback') ? myaio_sac_get_content_description_fallback($content_context) : '');
    $content          = $content_original;
    $title_original   = $is_post_context ? (string) $post->post_title : (function_exists('myaio_sac_get_content_context_title') ? myaio_sac_get_content_context_title($content_context) : '');
    $fixed            = [];
    $skipped          = [];

    $get_content_meta = function ($key, $default = '') use ($content_context) {
        if (function_exists('myaio_sac_get_content_meta')) {
            $value = myaio_sac_get_content_meta($content_context, $key, true);
            return ($value === '' || $value === null) ? $default : $value;
        }
        return $default;
    };

    $update_content_meta = function ($key, $value) use ($content_context) {
        if (function_exists('myaio_sac_update_content_meta')) {
            return myaio_sac_update_content_meta($content_context, $key, $value);
        }
        return false;
    };

    $term_safe_issues = [
        'Missing title',
        'Title exceeds 60 characters',
        'Missing meta description',
        'Meta description exceeds 160 characters',
        'Missing meta keywords',
        'Meta keywords exceeds 255 characters',
        'Robots meta update',
        'Missing robots meta tag',
        'Missing h1 tag',
        'Missing h2 tag',
        'Missing h3 tag',
        'Missing h4 tag',
        'Missing h5 tag',
        'Missing h6 tag',
        'Update h1 tag',
        'Update h2 tag',
        'Update h3 tag',
        'Update h4 tag',
        'Update h5 tag',
        'Update h6 tag',
        'H1 tag update',
        'H2 tag update',
        'H3 tag update',
        'H4 tag update',
        'H5 tag update',
        'H6 tag update',
        'Image missing alt',
    ];

    // --- PERMANENT CORE FIELD WRITES (keep same behavior) ---
    if ($mode !== 'dry-run') {
        if (!empty($values['title'])) {
            $perma_title = sanitize_text_field((string) $values['title']);
            $update_content_meta('_myaio_seo_title', $perma_title);
        }

        if (!empty($values['meta_description'])) {
            $perma_desc = sanitize_textarea_field((string) $values['meta_description']);
            $update_content_meta('_myaio_meta_description', $perma_desc);
            $update_content_meta('_myaio_seo_description', $perma_desc);
        }

        if (!empty($values['meta_keywords'])) {
            $perma_kw = sanitize_text_field((string) $values['meta_keywords']);
            $update_content_meta('_myaio_meta_keywords', $perma_kw);
            $update_content_meta('_myaio_seo_keywords', $perma_kw);
        }

        if (!empty($values['robots'])) {
            $perma_robots = strtolower(sanitize_text_field((string) $values['robots']));
            $perma_robots = preg_replace('/\s+/', '', $perma_robots); // index, follow -> index,follow

            $update_content_meta('_myaio_meta_robots', $perma_robots);
            $update_content_meta('_myaio_seo_robots', $perma_robots);

            // Optional compatibility with common SEO plugins. Rank Math expects an array.
            $update_content_meta('rank_math_robots', array_values(array_unique(array_filter(array_map('trim', explode(',', $perma_robots))))));
            if ($is_post_context) update_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', strpos($perma_robots, 'noindex') !== false ? '1' : '2');
            if ($is_post_context) update_post_meta($post_id, '_yoast_wpseo_meta-robots-nofollow', strpos($perma_robots, 'nofollow') !== false ? '1' : '2');
        }
    }

    // --- HELPERS ---
    $truncate_chars = function (string $text, int $limit) {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if (mb_strlen($text) <= $limit) return $text;
        $cut = mb_substr($text, 0, $limit + 1);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false) $cut = mb_substr($cut, 0, $space);
        return rtrim($cut, " \t\n\r\0\x0B.,;:-_—") . '…';
    };

    $myaio_norm_text = function ($s) {
        $s = (string) $s;
        $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
        $s = wp_strip_all_tags($s);
        $s = preg_replace('/\s+/u', ' ', $s);
        return trim($s);
    };

    $myaio_norm_html = function ($s) {
        $s = (string) $s;
        $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
        $s = preg_replace('~<br\s*/?>~i', '<br>', $s);
        $s = preg_replace('/>\s+</', '><', $s);
        $s = preg_replace('/\s+/u', ' ', $s);
        return trim($s);
    };

    /**
     * Replace <hN>...</hN> inner HTML in a given HTML string
     * Supports:
     *  - h{N}_index (Nth occurrence of that tag in the string)
     *  - exact old_html match (innerHTML)
     *  - old_text match (whitespace tolerant)
     */
    $myaio_replace_heading_in_html = function (
        string $html_string,
        string $tag,
        string $replacement_inner,
        string $old_html = '',
        string $old_text = '',
        int $target_index = 0
    ) {
        if ($html_string === '') return [$html_string, false];

        $changed = false;
        $i = 0;

        // 1) Index-based (most reliable)
        if ($target_index > 0) {
            $new = preg_replace_callback(
                '/<' . $tag . '\b[^>]*>.*?<\/' . $tag . '>/is',
                function ($m) use (&$i, $target_index, $tag, $replacement_inner, &$changed) {
                    $i++;
                    if ($i !== $target_index) return $m[0];
                    $changed = true;
                    return preg_replace(
                        '/(<' . $tag . '\b[^>]*>).*?(<\/' . $tag . '>)/is',
                        '$1' . $replacement_inner . '$2',
                        $m[0]
                    );
                },
                $html_string
            );

            return [$new ?? $html_string, $changed];
        }

        // 2) Exact innerHTML match
        if ($old_html !== '') {
            $pattern = '/(<' . $tag . '\b[^>]*>)\s*' . preg_quote($old_html, '/') . '\s*(<\/' . $tag . '>)/is';
            $new = preg_replace($pattern, '$1' . $replacement_inner . '$2', $html_string, 1, $count);
            if (!empty($count)) $changed = true;
            return [$new ?? $html_string, $changed];
        }

        // 3) Text match (whitespace tolerant)
        if ($old_text !== '') {
            $old_text_re = preg_quote($old_text, '/');
            $old_text_re = str_replace('\ ', '\s+', $old_text_re);

            $pattern = '/(<' . $tag . '\b[^>]*>)\s*' . $old_text_re . '\s*(<\/' . $tag . '>)/is';
            $new = preg_replace($pattern, '$1' . $replacement_inner . '$2', $html_string, 1, $count);
            if (!empty($count)) $changed = true;
            return [$new ?? $html_string, $changed];
        }

        return [$html_string, false];
    };

    // --- APPLY FIXES ONLY FOR LISTED ISSUES (same switch/cases) ---
    foreach ($issues as $issue) {
        $issue = (string) $issue;

        if ($is_term_context && !in_array($issue, $term_safe_issues, true)) {
            $skipped[] = [
                'issue'  => $issue,
                'reason' => 'This URL is a WooCommerce/product taxonomy archive. Direct post-content mutations are not available, but title/meta/robots/schema/OG/Twitter, heading overrides, and explicit image-alt deployment are supported.',
            ];
            continue;
        }

        switch ($issue) {

            case 'Missing title':
                if (empty($title_original) || !empty($values['title'])) {
                    $seo_title = !empty($values['title'])
                        ? sanitize_text_field($values['title'])
                        : 'Untitled Page';

                    if ($mode !== 'dry-run') {
                        $update_content_meta('_myaio_seo_title', $seo_title);
                        $update_content_meta('rank_math_title', $seo_title);
                        if ($is_post_context) update_post_meta($post_id, '_yoast_wpseo_title', $seo_title);
                    }

                    $fixed[] = [
                        'issue' => $issue,
                        'fix'   => 'Set SEO title (stored in postmeta)',
                        'value' => $seo_title
                    ];
                }
                break;

            case 'Title exceeds 60 characters':
                if ((!empty($title_original) && mb_strlen($title_original) > 60) || !empty($values['title'])) {
                    $seo_title = !empty($values['title'])
                        ? sanitize_text_field($values['title'])
                        : $truncate_chars($title_original, 60);

                    if ($mode !== 'dry-run') {
                        $update_content_meta('_myaio_seo_title', $seo_title);
                        $update_content_meta('rank_math_title', $seo_title);
                        if ($is_post_context) update_post_meta($post_id, '_yoast_wpseo_title', $seo_title);
                    }

                    $fixed[] = [
                        'issue' => $issue,
                        'fix'   => !empty($values['title']) ? 'Updated SEO title' : 'Truncated SEO title',
                        'value' => $seo_title
                    ];
                }
                break;

            case 'Missing meta description':
                $desc = !empty($values['meta_description'])
                    ? sanitize_text_field($values['meta_description'])
                    : $truncate_chars(wp_strip_all_tags($content), 155);

                if ($mode !== 'dry-run') {
                    $update_content_meta('_myaio_meta_description', $desc);
                    $update_content_meta('_myaio_seo_description', $desc);
                    $update_content_meta('rank_math_description', $desc);
                    if ($is_post_context) update_post_meta($post_id, '_yoast_wpseo_metadesc', $desc);
                }

                $fixed[] = ['issue' => $issue, 'fix' => 'Added meta description', 'value' => $desc];
                break;

            case 'Meta description exceeds 160 characters':
                $existing = $get_content_meta('_myaio_meta_description', '');
                if (!empty($existing) && mb_strlen($existing) > 160) {
                    $desc = $truncate_chars($existing, 160);

                    if ($mode !== 'dry-run') {
                        $update_content_meta('_myaio_meta_description', $desc);
                        $update_content_meta('_myaio_seo_description', $desc);
                        $update_content_meta('rank_math_description', $desc);
                        if ($is_post_context) update_post_meta($post_id, '_yoast_wpseo_metadesc', $desc);
                    }

                    $fixed[] = ['issue' => $issue, 'fix' => 'Truncated meta description', 'value' => $desc];
                }
                break;

            case 'Missing meta keywords':
                $keywords = !empty($values['meta_keywords'])
                    ? sanitize_text_field($values['meta_keywords'])
                    : '';

                if ($mode !== 'dry-run' && !empty($keywords)) {
                    $update_content_meta('_myaio_meta_keywords', $keywords);
                    $update_content_meta('_myaio_seo_keywords', $keywords);
                }

                $fixed[] = ['issue' => $issue, 'fix' => 'Added meta keywords', 'value' => $keywords];
                break;

            case 'Meta keywords exceeds 255 characters':
                $existing = $get_content_meta('_myaio_meta_keywords', '');
                if (!empty($existing) && mb_strlen($existing) > 255) {
                    $keywords = $truncate_chars($existing, 255);

                    if ($mode !== 'dry-run') {
                        $update_content_meta('_myaio_meta_keywords', $keywords);
                        $update_content_meta('_myaio_seo_keywords', $keywords);
                    }

                    $fixed[] = ['issue' => $issue, 'fix' => 'Truncated meta keywords', 'value' => $keywords];
                }
                break;
            case 'Robots meta update':
            case 'Missing robots meta tag':

                $robots = !empty($values['robots'])
                    ? strtolower(sanitize_text_field((string) $values['robots']))
                    : '';

                $robots = preg_replace('/\s+/', '', $robots); // normalize: index, follow => index,follow

                if (empty($robots)) {
                    $skipped[] = [
                        'issue'  => $issue,
                        'reason' => 'No robots value provided in values[robots]'
                    ];
                    break;
                }

                if ($mode !== 'dry-run') {
                    $update_content_meta('_myaio_meta_robots', $robots);
                    $update_content_meta('_myaio_seo_robots', $robots);

                    // Optional compatibility with common SEO plugins. Rank Math expects an array.
                    $update_content_meta('rank_math_robots', array_values(array_unique(array_filter(array_map('trim', explode(',', $robots))))));
                    if ($is_post_context) update_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', strpos($robots, 'noindex') !== false ? '1' : '2');
                    if ($is_post_context) update_post_meta($post_id, '_yoast_wpseo_meta-robots-nofollow', strpos($robots, 'nofollow') !== false ? '1' : '2');

                    if ($is_post_context) clean_post_cache($post_id);
                }

                $fixed[] = [
                    'issue' => $issue,
                    'fix'   => 'Set robots meta tag',
                    'value' => $robots,
                    'output'=> '<meta name="robots" content="' . $robots . '" />'
                ];
                break;

            // ----- Generic heading update (H1–H6) -----
            case 'Missing h1 tag':
            case 'Missing h2 tag':
            case 'Missing h3 tag':
            case 'Missing h4 tag':
            case 'Missing h5 tag':
            case 'Missing h6 tag':
            case 'Update h1 tag':
            case 'Update h2 tag':
            case 'Update h3 tag':
            case 'Update h4 tag':
            case 'Update h5 tag':
            case 'Update h6 tag':
            case 'H1 tag update':
            case 'H2 tag update':
            case 'H3 tag update':
            case 'H4 tag update':
            case 'H5 tag update':
            case 'H6 tag update':

                if (preg_match('/h([1-6])/i', $issue, $m)) {
                    $heading_level = (int) $m[1];
                } else {
                    break;
                }

                $new_text = !empty($values['h' . $heading_level]) ? sanitize_text_field($values['h' . $heading_level]) : '';
                if ($new_text === '' && !empty($values['h' . $heading_level . '_new'])) $new_text = sanitize_text_field($values['h' . $heading_level . '_new']);
                if ($new_text === '' && !empty($values['new_h' . $heading_level])) $new_text = sanitize_text_field($values['new_h' . $heading_level]);
                if ($new_text === '' && !empty($values['heading'])) $new_text = sanitize_text_field($values['heading']);
                if ($new_text === '' && !empty($values['new_heading'])) $new_text = sanitize_text_field($values['new_heading']);

                $old_text = !empty($values['h' . $heading_level . '_old']) ? (string) $values['h' . $heading_level . '_old'] : '';
                if ($old_text === '' && !empty($values['old_h' . $heading_level])) $old_text = (string) $values['old_h' . $heading_level];
                if ($old_text === '' && !empty($values['old_heading'])) $old_text = (string) $values['old_heading'];

                $new_html = !empty($values['h' . $heading_level . '_html']) ? wp_kses_post((string) $values['h' . $heading_level . '_html']) : '';
                $old_html = !empty($values['h' . $heading_level . '_html_old']) ? (string) $values['h' . $heading_level . '_html_old'] : '';

                if ($old_text === '' && $old_html !== '') {
                    $old_text = $myaio_norm_text($old_html);
                }
                if ($new_text === '' && $new_html !== '') {
                    $new_text = $myaio_norm_text($new_html);
                }

                $target_index = !empty($values['h' . $heading_level . '_index']) ? (int) $values['h' . $heading_level . '_index'] : 0;

                $apply_inner_is_html = !empty($new_html);
                if (empty($new_text) && empty($new_html)) {
                    $skipped[] = ['issue' => $issue, 'reason' => 'No new heading value provided'];
                    break;
                }

                $pattern_tag = 'h' . $heading_level;
                $replacement_inner = $apply_inner_is_html ? $new_html : esc_html($new_text);

                $heading_override_stored = false;
                if ($mode !== 'dry-run' && function_exists('myaio_sac_store_heading_override_for_context')) {
                    $heading_override_stored = (bool) myaio_sac_store_heading_override_for_context($content_context, $heading_level, [
                        'new_text'     => $new_text,
                        'new_html'     => $new_html,
                        'old_text'     => $old_text,
                        'old_html'     => $old_html,
                        'target_index' => $target_index,
                    ]);
                }

                if (!$is_post_context) {
                    $fixed[] = [
                        'issue' => $issue,
                        'fix'   => "Stored render-time H{$heading_level} override for WooCommerce/product archive URL",
                        'value' => ($apply_inner_is_html ? $new_html : $new_text),
                        'index' => $target_index ?: null,
                    ];
                    break;
                }

                // Check if this post uses Elementor
                $elementor_flag = get_post_meta($post_id, '_elementor_edit_mode', true);

                if ($elementor_flag === 'builder') {

                    [$data, $source] = myaio_sac_get_elementor_elements_data($post_id);

                    if (empty($data)) {
                        if ($heading_override_stored) {
                            $fixed[] = [
                                'issue' => $issue,
                                'fix'   => "Stored render-time H{$heading_level} override because Elementor data was not readable for direct edit",
                                'value' => ($apply_inner_is_html ? $new_html : $new_text),
                                'index' => $target_index ?: null,
                            ];
                            break;
                        }

                        return new WP_REST_Response([
                            'error' => 'Elementor elements data not readable',
                            'decode_source' => $source,
                            'json_decode' => json_last_error_msg(),
                        ], 500);
                    }

                    $changed = false;

                    $replace_elementor = function (&$elements) use (
                        &$replace_elementor,
                        $myaio_replace_heading_in_html,
                        $myaio_norm_text,
                        $myaio_norm_html,
                        $old_text,
                        $old_html,
                        $new_text,
                        $new_html,
                        $apply_inner_is_html,
                        $heading_level,
                        $pattern_tag,
                        $replacement_inner,
                        $target_index,
                        &$changed
                    ) {
                        foreach ($elements as &$el) {
                            $wt = $el['widgetType'] ?? '';

                            // 1) Elementor Heading widget
                            if ($wt === 'heading' && isset($el['settings']['title'])) {
                                $tag = strtolower((string)($el['settings']['header_size'] ?? ''));
                                if ($tag === '' || $tag === 'h' . $heading_level) {

                                    $current_title = $myaio_norm_text($el['settings']['title']);
                                    $old_text_n    = $myaio_norm_text($old_text);
                                    $old_html_n    = $myaio_norm_text($old_html);

                                    $match = false;

                                    if ($old_text_n !== '' && $current_title === $old_text_n) {
                                        $match = true;
                                    } elseif ($old_html_n !== '' && $current_title === $old_html_n) {
                                        $match = true;
                                    }

                                    if ($match) {
                                        $el['settings']['title'] = ($new_text !== '' ? $new_text : wp_strip_all_tags($new_html));
                                        $el['settings']['header_size'] = 'h' . $heading_level;
                                        $changed = true;
                                    }
                                }
                            }

                            // 2) Elementor Text Editor widget
                            if ($wt === 'text-editor' && isset($el['settings']['editor']) && is_string($el['settings']['editor'])) {
                                [$new_editor, $did] = $myaio_replace_heading_in_html(
                                    (string)$el['settings']['editor'],
                                    $pattern_tag,
                                    $replacement_inner,
                                    (string)$old_html,
                                    (string)$old_text,
                                    $target_index
                                );
                                if ($did) {
                                    $el['settings']['editor'] = $new_editor;
                                    $changed = true;
                                }
                            }

                            // 3) Elementor HTML widget
                            if ($wt === 'html' && isset($el['settings']['html']) && is_string($el['settings']['html'])) {
                                [$new_html_block, $did] = $myaio_replace_heading_in_html(
                                    (string)$el['settings']['html'],
                                    $pattern_tag,
                                    $replacement_inner,
                                    (string)$old_html,
                                    (string)$old_text,
                                    $target_index
                                );
                                if ($did) {
                                    $el['settings']['html'] = $new_html_block;
                                    $changed = true;
                                }
                            }

                            // 4) Elementor Icon Box widget
                            if ($wt === 'icon-box') {
                                $keys = ['title_text', 'title', 'heading_title'];
                                foreach ($keys as $k) {
                                    if (isset($el['settings'][$k]) && is_string($el['settings'][$k])) {
                                        $current = (string) $el['settings'][$k];

                                        $match = false;
                                        if (!empty($old_text) && trim($current) === trim($old_text)) {
                                            $match = true;
                                        } elseif (!empty($old_html)) {
                                            $rendered_text = trim(wp_strip_all_tags($old_html));
                                            if ($rendered_text !== '' && trim($current) === $rendered_text) {
                                                $match = true;
                                            }
                                        }

                                        if ($match) {
                                            $el['settings'][$k] = $new_text !== '' ? $new_text : wp_strip_all_tags($new_html);
                                            $changed = true;
                                            break;
                                        }
                                    }
                                }
                            }

                            // 5) ElementsKit Heading
                            if ($wt === 'elementskit-heading' || $wt === 'elementskit-heading.default') {
                                $keys = ['title', 'heading_title', 'ekit_heading_title'];

                                foreach ($keys as $k) {
                                    if (!isset($el['settings'][$k]) || !is_string($el['settings'][$k])) {
                                        continue;
                                    }

                                    $current = (string)$el['settings'][$k];

                                    $cur_norm = $myaio_norm_html($current);
                                    $old_norm = $myaio_norm_html($old_html);
                                    $old_txtn = $myaio_norm_text($old_text);

                                    $match = false;

                                    if ($old_html !== '' && $cur_norm === $old_norm) {
                                        $match = true;
                                    }

                                    if (!$match && $old_html !== '') {
                                        $cur_txt = $myaio_norm_text(wp_strip_all_tags($current));
                                        $old_txt = $myaio_norm_text(wp_strip_all_tags($old_html));
                                        if ($cur_txt !== '' && $cur_txt === $old_txt) {
                                            $match = true;
                                        }
                                    }

                                    if (!$match && $old_txtn !== '') {
                                        $cur_txt = $myaio_norm_text(wp_strip_all_tags($current));
                                        if ($cur_txt === $old_txtn) {
                                            $match = true;
                                        }
                                    }

                                    if ($match) {
                                        $el['settings'][$k] = $apply_inner_is_html ? $new_html : esc_html($new_text);
                                        $changed = true;
                                        break;
                                    }
                                }
                            }

                            // 6) ElementsKit Icon Box
                            if ($wt === 'elementskit-icon-box' || $wt === 'elementskit-icon-box.default') {
                                if (isset($el['settings']['ekit_icon_box_title_text']) && is_string($el['settings']['ekit_icon_box_title_text'])) {

                                    $current = (string) $el['settings']['ekit_icon_box_title_text'];

                                    $cur_norm = $myaio_norm_text($current);
                                    $old_norm = $myaio_norm_text($old_text);

                                    if ($old_norm !== '' && $cur_norm === $old_norm) {
                                        $el['settings']['ekit_icon_box_title_text'] = ($new_text !== '' ? $new_text : wp_strip_all_tags((string)$new_html));
                                        $changed = true;

                                        if (isset($el['settings']['ekit_icon_box_title_size']) && is_string($el['settings']['ekit_icon_box_title_size'])) {
                                            $el['settings']['ekit_icon_box_title_size'] = 'h' . $heading_level;
                                        }
                                    }
                                }
                            }

                            // Elementor Call To Action widget
                            if ($wt === 'cta' || $wt === 'call-to-action' || $wt === 'elementor-cta') {
                                $title_keys = ['title', 'cta_title', 'heading', 'heading_text'];

                                foreach ($title_keys as $k) {
                                    if (!isset($el['settings'][$k]) || !is_string($el['settings'][$k])) continue;

                                    $current = (string) $el['settings'][$k];

                                    $cur_norm = $myaio_norm_text($current);
                                    $old_norm = $myaio_norm_text($old_text);

                                    if ($old_norm !== '' && $cur_norm === $old_norm) {

                                        $el['settings'][$k] = ($new_text !== '' ? $new_text : wp_strip_all_tags((string)$new_html));
                                        $changed = true;

                                        foreach (['title_tag', 'heading_tag', 'html_tag'] as $tk) {
                                            if (isset($el['settings'][$tk]) && is_string($el['settings'][$tk])) {
                                                $el['settings'][$tk] = 'h' . $heading_level;
                                            }
                                        }

                                        break;
                                    }
                                }
                            }

                            // Elementor Image Box widget
                            if ($wt === 'image-box') {
                                if (isset($el['settings']['title_text']) && is_string($el['settings']['title_text'])) {
                                    $current = (string) $el['settings']['title_text'];

                                    $cur_norm = $myaio_norm_text($current);
                                    $old_norm = $myaio_norm_text($old_text);

                                    if ($old_norm !== '' && $cur_norm === $old_norm) {
                                        $el['settings']['title_text'] = ($new_text !== '' ? $new_text : wp_strip_all_tags((string)$new_html));
                                        $changed = true;

                                        foreach (['title_size', 'title_tag', 'html_tag'] as $tk) {
                                            if (isset($el['settings'][$tk]) && is_string($el['settings'][$tk])) {
                                                $el['settings'][$tk] = 'h' . $heading_level;
                                            }
                                        }
                                    }
                                }
                            }

                            if (!empty($el['elements']) && is_array($el['elements'])) {
                                $replace_elementor($el['elements']);
                            }
                        }
                    };

                    $replace_elementor($data);

                    if ($changed && $mode !== 'dry-run') {
                        update_post_meta($post_id, '_elementor_data', wp_slash(wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
                        if (class_exists('\Elementor\Plugin')) {
                            \Elementor\Plugin::$instance->files_manager->clear_cache();
                        }
                        if ($is_post_context) clean_post_cache($post_id);
                    }

                    if ($changed) {
                        $fixed[] = [
                            'issue' => $issue,
                            'fix'   => "Updated Elementor H{$heading_level} (heading/text-editor/html)",
                            'old'   => ($old_html !== '' ? $old_html : $old_text),
                            'new'   => ($apply_inner_is_html ? $new_html : $new_text),
                            'index' => $target_index ?: null
                        ];
                    } else {
                        // fallback to post_content (same as your old logic)
                        $has_heading_any = (bool) preg_match('/<' . $pattern_tag . '\b[^>]*>.*?<\/' . $pattern_tag . '>/is', $content);

                        if ($target_index > 0) {
                            $i = 0;
                            $new_content = preg_replace_callback(
                                '/<' . $pattern_tag . '\b[^>]*>.*?<\/' . $pattern_tag . '>/is',
                                function ($m) use (&$i, $target_index, $pattern_tag, $replacement_inner) {
                                    $i++;
                                    if ($i !== $target_index) return $m[0];
                                    return preg_replace(
                                        '/(<' . $pattern_tag . '\b[^>]*>).*?(<\/' . $pattern_tag . '>)/is',
                                        '$1' . $replacement_inner . '$2',
                                        $m[0]
                                    );
                                },
                                $content
                            );
                        } elseif (!empty($old_html)) {
                            $pattern = '/(<' . $pattern_tag . '\b[^>]*>)\s*' . preg_quote($old_html, '/') . '\s*(<\/' . $pattern_tag . '>)/is';
                            $new_content = preg_replace($pattern, '$1' . $replacement_inner . '$2', $content, 1);
                        } elseif (!empty($old_text)) {
                            $old_text_re = preg_quote($old_text, '/');
                            $old_text_re = str_replace('\ ', '\s+', $old_text_re);
                            $pattern = '/(<' . $pattern_tag . '\b[^>]*>)\s*' . $old_text_re . '\s*(<\/' . $pattern_tag . '>)/is';
                            $new_content = preg_replace($pattern, '$1' . $replacement_inner . '$2', $content, 1);
                        } elseif (!$has_heading_any) {
                            $new_content = "<{$pattern_tag}>" . $replacement_inner . "</{$pattern_tag}>\n" . $content;
                        } else {
                            $new_content = $content;
                        }

                        if (($new_content ?? $content) !== $content && $mode !== 'dry-run') {
                            $result = wp_update_post([
                                'ID'           => $post_id,
                                'post_content' => $new_content
                            ], true);

                            if (is_wp_error($result)) {
                                return new WP_REST_Response([
                                    'error' => 'Update failed: ' . $result->get_error_message()
                                ], 500);
                            }

                            if ($is_post_context) clean_post_cache($post_id);
                            $content = $new_content;

                            $fixed[] = [
                                'issue' => $issue,
                                'fix'   => "Fallback updated post_content H{$heading_level}",
                                'old'   => ($old_html !== '' ? $old_html : $old_text),
                                'new'   => ($apply_inner_is_html ? $new_html : $new_text),
                                'index' => $target_index ?: null
                            ];
                        } else {
                            if ($heading_override_stored) {
                                $fixed[] = [
                                    'issue' => $issue,
                                    'fix'   => "Stored render-time H{$heading_level} override because no matching Elementor widget was found",
                                    'value' => ($apply_inner_is_html ? $new_html : $new_text),
                                    'index' => $target_index ?: null,
                                ];
                            } else {
                                $skipped[] = [
                                    'issue'  => $issue,
                                    'reason' => 'Elementor builder detected but no matching heading found in widget'
                                ];
                            }
                        }
                    }

                } else {
                    // raw post_content update (same old logic)
                    $has_heading_any = (bool) preg_match('/<' . $pattern_tag . '\b[^>]*>.*?<\/' . $pattern_tag . '>/is', $content);

                    if ($target_index > 0) {
                        $i = 0;
                        $new_content = preg_replace_callback(
                            '/<' . $pattern_tag . '\b[^>]*>.*?<\/' . $pattern_tag . '>/is',
                            function ($m) use (&$i, $target_index, $pattern_tag, $replacement_inner) {
                                $i++;
                                if ($i !== $target_index) return $m[0];
                                return preg_replace(
                                    '/(<' . $pattern_tag . '\b[^>]*>).*?(<\/' . $pattern_tag . '>)/is',
                                    '$1' . $replacement_inner . '$2',
                                    $m[0]
                                );
                            },
                            $content
                        );
                    } elseif (!empty($old_html)) {
                        $pattern = '/(<' . $pattern_tag . '\b[^>]*>)\s*' . preg_quote($old_html, '/') . '\s*(<\/' . $pattern_tag . '>)/is';
                        $new_content = preg_replace($pattern, '$1' . $replacement_inner . '$2', $content, 1);
                    } elseif (!empty($old_text)) {
                        $old_text_re = preg_quote($old_text, '/');
                        $old_text_re = str_replace('\ ', '\s+', $old_text_re);
                        $pattern = '/(<' . $pattern_tag . '\b[^>]*>)\s*' . $old_text_re . '\s*(<\/' . $pattern_tag . '>)/is';
                        $new_content = preg_replace($pattern, '$1' . $replacement_inner . '$2', $content, 1);
                    } elseif (!$has_heading_any) {
                        $new_content = "<{$pattern_tag}>" . $replacement_inner . "</{$pattern_tag}>\n" . $content;
                    } else {
                        $new_content = $content;
                    }

                    if (($new_content ?? $content) !== $content && $mode !== 'dry-run') {
                        $result = wp_update_post([
                            'ID'           => $post_id,
                            'post_content' => $new_content
                        ], true);

                        if (is_wp_error($result)) {
                            return new WP_REST_Response([
                                'error' => 'Update failed: ' . $result->get_error_message()
                            ], 500);
                        }

                        if ($is_post_context) clean_post_cache($post_id);
                        $content = $new_content;

                        $fixed[] = [
                            'issue' => $issue,
                            'fix'   => $has_heading_any ? "Replaced H{$heading_level}" : "Inserted H{$heading_level}",
                            'value' => ($apply_inner_is_html ? $new_html : $new_text),
                            'index' => $target_index ?: null
                        ];
                    } else {
                        if ($heading_override_stored) {
                            $fixed[] = [
                                'issue' => $issue,
                                'fix'   => "Stored render-time H{$heading_level} override because no direct post_content match was found",
                                'value' => ($apply_inner_is_html ? $new_html : $new_text),
                                'index' => $target_index ?: null,
                            ];
                        } else {
                            $skipped[] = [
                                'issue'  => $issue,
                                'reason' => 'No match found in post_content for provided old value / index'
                            ];
                        }
                    }
                }

                break;

          case 'Image missing alt':

    // --- Step 1: Store explicit fixes + update Media Library ALT ---
    if (!empty($image_fixes)) {
        $map = get_option('myaio_image_alt_map', []);
        if (!is_array($map)) {
            $map = [];
        }

        $applied_alt_count = 0;

        foreach ($image_fixes as $fix) {
            if (!empty($fix['target']) && !empty($fix['alt'])) {
                $target_url = esc_url_raw((string) $fix['target']);
                $alt_text   = sanitize_text_field((string) $fix['alt']);

                if ($target_url === '' || $alt_text === '') {
                    continue;
                }

                $map[$target_url] = $alt_text;

                $attachment_id = function_exists('attachment_url_to_postid') ? (int) attachment_url_to_postid($target_url) : 0;

                if ($attachment_id) {
                    update_post_meta($attachment_id, '_wp_attachment_image_alt', $alt_text);

                    $attachment_url = wp_get_attachment_url($attachment_id);
                    if ($attachment_url) {
                        $map[esc_url_raw($attachment_url)] = $alt_text;
                    }
                }

                $applied_alt_count++;

                $fixed[] = [
                    'issue'         => $issue,
                    'fix'           => $attachment_id ? 'Updated Media Library image alt' : 'Stored render-time image alt override',
                    'target'        => $target_url,
                    'attachment_id' => $attachment_id ?: 0,
                    'alt'           => $alt_text
                ];
            }
        }

        update_option('myaio_image_alt_map', $map, false);

        $fixed[] = [
            'issue' => $issue,
            'fix'   => 'Applied explicit alt fixes globally for matching rendered WooCommerce/plugin images',
            'count' => $applied_alt_count
        ];
    }

    // Helper: match URLs safely
    $myaio_url_match = function ($url_a, $url_b) {
        $url_a = esc_url_raw((string) $url_a);
        $url_b = esc_url_raw((string) $url_b);

        if ($url_a === '' || $url_b === '') {
            return false;
        }

        if ($url_a === $url_b) {
            return true;
        }

        if (function_exists('myaio_sac_normalize_frontend_image_url_key')) {
            $a_key = myaio_sac_normalize_frontend_image_url_key($url_a);
            $b_key = myaio_sac_normalize_frontend_image_url_key($url_b);
            if ($a_key !== '' && $b_key !== '' && $a_key === $b_key) {
                return true;
            }
        }

        return untrailingslashit(set_url_scheme($url_a, 'https')) === untrailingslashit(set_url_scheme($url_b, 'https'));
    };

    if (!$is_post_context) {
        $fixed[] = [
            'issue' => $issue,
            'fix'   => 'Image alt deployment stored for rendered WooCommerce/product archive/plugin page output'
        ];
        break;
    }

    // --- Step 2: Fix Elementor Image widget ALT on current page ---
    $elementor_flag = get_post_meta($post_id, '_elementor_edit_mode', true);

    if ($elementor_flag === 'builder' && !empty($image_fixes)) {

        [$data, $source] = myaio_sac_get_elementor_elements_data($post_id);

        if (!empty($data)) {

            $elementor_changed = false;

            $fix_elementor_images = function (&$elements) use (
                &$fix_elementor_images,
                $image_fixes,
                $myaio_url_match,
                &$elementor_changed
            ) {
                foreach ($elements as &$el) {

                    $wt = $el['widgetType'] ?? '';

                    if ($wt === 'image' && !empty($el['settings']['image']) && is_array($el['settings']['image'])) {

                        $img_url = !empty($el['settings']['image']['url'])
                            ? esc_url_raw((string) $el['settings']['image']['url'])
                            : '';

                        $image_id = !empty($el['settings']['image']['id'])
                            ? (int) $el['settings']['image']['id']
                            : 0;

                        foreach ($image_fixes as $fix) {

                            if (empty($fix['target']) || empty($fix['alt'])) {
                                continue;
                            }

                            $target_url = esc_url_raw((string) $fix['target']);
                            $alt_text   = sanitize_text_field((string) $fix['alt']);
                            $target_id  = attachment_url_to_postid($target_url);

                            $matched = false;

                            if ($myaio_url_match($img_url, $target_url)) {
                                $matched = true;
                            }

                            if (
                                !$matched &&
                                $image_id &&
                                $target_id &&
                                $image_id === $target_id
                            ) {
                                $matched = true;
                            }

                            if ($matched) {
                                $el['settings']['image']['alt'] = $alt_text;
                                $el['settings']['image']['alt_source'] = 'custom';

                                $el['settings']['image_alt'] = $alt_text;
                                $el['settings']['alt'] = $alt_text;
                                $el['settings']['custom_alt'] = $alt_text;
                                $el['settings']['alt_source'] = 'custom';

                                $elementor_changed = true;
                            }
                        }
                    }

                    if (!empty($el['elements']) && is_array($el['elements'])) {
                        $fix_elementor_images($el['elements']);
                    }
                }
            };

            $fix_elementor_images($data);

            if ($elementor_changed && $mode !== 'dry-run') {
                update_post_meta($post_id, '_elementor_data', wp_slash(wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));

                if (class_exists('\Elementor\Plugin')) {
                    \Elementor\Plugin::$instance->files_manager->clear_cache();
                }

                if ($is_post_context) clean_post_cache($post_id);

                if (function_exists('wp_cache_flush')) {
                    wp_cache_flush();
                }
            }

            if ($elementor_changed) {
                $fixed[] = [
                    'issue' => $issue,
                    'fix'   => 'Updated Elementor image widget alt on current page'
                ];
            } else {
                $skipped[] = [
                    'issue'  => $issue,
                    'reason' => 'No matching Elementor image widget found on current page'
                ];
            }
        } else {
            $skipped[] = [
                'issue'  => $issue,
                'reason' => 'Elementor data not readable or empty'
            ];
        }
    }

    // --- Step 3: Force alt on all WordPress-generated images during this request as well ---
    add_filter('wp_get_attachment_image_attributes', function ($attr, $attachment) {
        if (!is_array($attr)) {
            $attr = [];
        }

        $map = get_option('myaio_image_alt_map', []);
        if (!is_array($map)) {
            $map = [];
        }

        $attachment_id = is_object($attachment) && !empty($attachment->ID) ? absint($attachment->ID) : 0;
        $url = $attachment_id ? wp_get_attachment_url($attachment_id) : '';
        if (!$url) {
            return $attr;
        }

        foreach ($map as $map_url => $map_alt) {
            if (
                esc_url_raw($map_url) === esc_url_raw($url) ||
                untrailingslashit(set_url_scheme($map_url, 'https')) === untrailingslashit(set_url_scheme($url, 'https'))
            ) {
                $attr['alt'] = sanitize_text_field($map_alt);
                return $attr;
            }
        }

        if (empty($attr['alt'])) {
            $alt_text = pathinfo(basename($url), PATHINFO_FILENAME);
            $alt_text = preg_replace('/[_-]+/', ' ', $alt_text);

            $attr['alt'] = sanitize_text_field($alt_text);
        }

        return $attr;
    }, 10, 2);

    // --- Step 4: Fix all <img> in post_content dynamically ---
    $content = preg_replace_callback(
        '/<img\b([^>]*)\bsrc=["\']([^"\']+)["\']([^>]*)>/i',
        function ($matches) use ($myaio_url_match) {
            $before = $matches[1];
            $src    = $matches[2];
            $after  = $matches[3];

            $map = get_option('myaio_image_alt_map', []);

            if (preg_match('/\balt=["\'](.*?)["\']/', $matches[0], $altMatch)) {
                $alt_text = trim($altMatch[1]);
            } else {
                $alt_text = '';
            }

            $explicit_alt = '';

            foreach ($map as $map_url => $map_alt) {
                if ($myaio_url_match($map_url, $src)) {
                    $explicit_alt = sanitize_text_field($map_alt);
                    break;
                }
            }

            if ($explicit_alt !== '') {
                $alt_text = $explicit_alt;
            }

            if (empty($alt_text)) {
                $parsed_url = wp_parse_url($src);
                $path       = isset($parsed_url['path']) ? $parsed_url['path'] : '';
                $alt_text   = pathinfo(basename($path), PATHINFO_FILENAME);
                $alt_text   = preg_replace('/[_-]+/', ' ', $alt_text);
            }

            $alt_text = sanitize_text_field($alt_text);

            if (preg_match('/\balt=["\'].*?["\']/', $matches[0])) {
                $img_tag = preg_replace(
                    '/\balt=["\'].*?["\']/',
                    'alt="' . esc_attr($alt_text) . '"',
                    $matches[0]
                );
            } else {
                $img_tag = '<img alt="' . esc_attr($alt_text) . '" ' . $before . ' src="' . esc_url($src) . '"' . $after . '>';
            }

            $attachment_id = attachment_url_to_postid($src);

            // IMPORTANT:
            // Only update Media Library with explicit requested ALT.
            // Do not save old frontend alt like "png 1" back to Media Library.
            if ($attachment_id && $explicit_alt !== '') {
                update_post_meta($attachment_id, '_wp_attachment_image_alt', $explicit_alt);
            }

            return $img_tag;
        },
        $content
    );

    // --- Step 5: Save post_content and purge cache ---
    if ($mode !== 'dry-run') {
        wp_update_post([
            'ID'           => $post_id,
            'post_content' => $content,
        ]);

        if ($is_post_context) clean_post_cache($post_id);

        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }

        if (function_exists('rocket_clean_post')) {
            rocket_clean_post($post_id);
        }

        if (function_exists('w3tc_pgcache_flush_post')) {
            w3tc_pgcache_flush_post($post_id);
        }

        if (class_exists('LiteSpeed_Cache_API')) {
            LiteSpeed_Cache_API::purge_post($post_id);
        }

        if (function_exists('wp_optimize_cache_purge')) {
            wp_optimize_cache_purge();
        }
    }

    $fixed[] = [
        'issue' => $issue,
        'fix'   => 'Added/Updated alt attributes without overwriting Media Library with old frontend alt'
    ];

    break;
        }
    }

    // --- SAVE CHANGES (content only) ---
    if ($mode !== 'dry-run' && $content !== $content_original) {
        $result = wp_update_post(['ID' => $post_id, 'post_content' => $content], true);
        if (is_wp_error($result)) {
            return new WP_REST_Response(['error' => 'Update failed: ' . $result->get_error_message()], 500);
        }

        // Core cache
        if ($is_post_context) clean_post_cache($post_id);
        if (function_exists('wp_cache_flush')) wp_cache_flush();

        // WP Rocket
        if (function_exists('rocket_clean_post')) {
            rocket_clean_post($post_id);
        }

        // W3 Total Cache
        if (function_exists('w3tc_pgcache_flush_post')) {
            w3tc_pgcache_flush_post($post_id);
        }

        // LiteSpeed
        if (class_exists('LiteSpeed_Cache_API')) {
            LiteSpeed_Cache_API::purge_post($post_id);
        }

        // WP-Optimize
        if (function_exists('wp_optimize_cache_purge')) {
            wp_optimize_cache_purge();
        }
    }

    // --- RESPONSE (same keys + WooCommerce term context fields) ---
    $resolved_url = function_exists('myaio_sac_get_content_context_url') ? myaio_sac_get_content_context_url($content_context) : '';
    if ($resolved_url === '') {
        $resolved_url = $post_id ? get_permalink($post_id) : $url;
    }

    return rest_ensure_response([
        'post_id'        => (int) $post_id,
        'term_id'        => (int) $term_id,
        'taxonomy'       => !empty($content_context['taxonomy']) ? (string) $content_context['taxonomy'] : '',
        'object_type'    => !empty($content_context['type']) ? (string) $content_context['type'] : 'post',
        'url'            => $resolved_url,
        'fixed_issues'   => $fixed,
        'skipped_issues' => $skipped,
        'mode'           => $mode
		    ]);
}

function myaio_sac_get_elementor_elements_data($post_id) {
    $raw = get_post_meta($post_id, '_elementor_data', true);
    if (!is_string($raw) || $raw === '') return [[], 'empty'];

    // ── FIX: try raw decode FIRST (no wp_unslash) ─────────────────────────────
    // On sites where _elementor_data was stored WITHOUT wp_slash() the DB value
    // is standard JSON that may contain  ’  (single backslash, valid JSON).
    // Calling wp_unslash() / stripslashes() on that strips the backslash and turns
    // ’ into the literal text "u2019" which then lands on the rendered page.
    //
    // Try plain json_decode first.  Only fall back to wp_unslash() if the raw
    // string is NOT valid JSON (= it was stored with wp_slash / double backslashes).
    // ─────────────────────────────────────────────────────────────────────────────
    $data = json_decode($raw, true);
    if (is_array($data)) {
        return [$data, 'meta_json'];
    }

    // Fallback A: data was stored with wp_slash() — strip the extra escaping
    $data = json_decode(wp_unslash($raw), true);
    if (is_array($data)) {
        return [$data, 'meta_json_unslashed'];
    }

    // Fallback B: Elementor Document API (most reliable for edge cases)
    if (class_exists('\Elementor\Plugin')) {
        $doc = \Elementor\Plugin::$instance->documents->get($post_id);
        if ($doc) {
            $elements = $doc->get_elements_data();
            if (is_array($elements) && !empty($elements)) {
                return [$elements, 'elementor_document'];
            }
        }
    }

    return [[], 'failed'];
}
