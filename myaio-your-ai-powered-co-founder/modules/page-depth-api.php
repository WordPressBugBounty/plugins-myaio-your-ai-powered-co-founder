<?php
// File: modules/page-depth-api.php

defined('ABSPATH') || exit;

// Shared key validation used across ALL modules
require_once plugin_dir_path(__FILE__) . '../includes/sac-utils.php';

add_action('rest_api_init', function () {
    register_rest_route('myaio/v1', '/page-depth', [
        'methods'             => WP_REST_Server::READABLE,
        'callback'            => 'myaio_sac_get_pages_by_depth',
        'permission_callback' => 'myaio_sac_rest_permission_check',
        'args'                => [
            'depth' => [
                'required'          => true,
                'validate_callback' => function ($param) {
                    return is_numeric($param) && (int) $param >= 1 && (int) $param <= 5;
                }
            ]
        ]
    ]);
});

if (!function_exists('myaio_sac_normalize_url_for_check')) {
    function myaio_sac_normalize_url_for_check($url) {
        $url = html_entity_decode(trim((string) $url), ENT_QUOTES | ENT_XML1, 'UTF-8');
        if ($url === '') return '';

        $parts = wp_parse_url($url);
        if (empty($parts['host'])) {
            return untrailingslashit($url);
        }

        // Sitemap presence should not fail because sitemap uses http while WP permalink uses https.
        // Compare by host + path + query, not scheme.
        $host  = strtolower((string) $parts['host']);
        $path  = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

        $path = '/' . ltrim($path, '/');

        return untrailingslashit($host . $path . $query);
    }
}

if (!function_exists('myaio_sac_extract_sitemap_locs')) {
    function myaio_sac_extract_sitemap_locs($xml) {
        $xml = (string) $xml;
        if ($xml === '') return [];

        preg_match_all('/<loc>\s*(.*?)\s*<\/loc>/is', $xml, $matches);
        $locs = [];

        foreach (($matches[1] ?? []) as $loc) {
            $loc = html_entity_decode(trim((string) $loc), ENT_QUOTES | ENT_XML1, 'UTF-8');
            if ($loc !== '') {
                $locs[] = $loc;
            }
        }

        return array_values(array_unique($locs));
    }
}

if (!function_exists('myaio_sac_url_looks_like_sitemap')) {
    function myaio_sac_url_looks_like_sitemap($url) {
        $path = wp_parse_url((string) $url, PHP_URL_PATH);
        $path = strtolower((string) $path);

        return (
            strpos($path, 'sitemap') !== false &&
            (
                substr($path, -4) === '.xml' ||
                substr($path, -7) === '.xml.gz' ||
                strpos($path, 'sitemap_index') !== false
            )
        );
    }
}

if (!function_exists('myaio_sac_fetch_sitemap_urls_recursive')) {
    function myaio_sac_fetch_sitemap_urls_recursive($sitemap_url, &$visited = [], $depth = 0) {
        $sitemap_url = trim((string) $sitemap_url);
        if ($sitemap_url === '' || $depth > 8) return [];

        $visit_key = myaio_sac_normalize_url_for_check($sitemap_url);
        if ($visit_key === '' || isset($visited[$visit_key])) return [];
        $visited[$visit_key] = true;

        $response = wp_safe_remote_get($sitemap_url, [
            'timeout'     => 15,
            'redirection' => 5,
            'headers'     => [
                'User-Agent' => 'MyAIO-SEO-PageDepth/1.0; ' . home_url(),
            ],
        ]);

        if (is_wp_error($response)) return [];

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) return [];

        $body = (string) wp_remote_retrieve_body($response);
        if ($body === '') return [];

        // Basic support for .xml.gz sitemap responses.
        if (substr(strtolower($sitemap_url), -7) === '.xml.gz' && function_exists('gzdecode')) {
            $decoded = @gzdecode($body);
            if ($decoded !== false) {
                $body = $decoded;
            }
        }

        $locs = myaio_sac_extract_sitemap_locs($body);
        if (empty($locs)) return [];

        $page_urls = [];

        foreach ($locs as $loc) {
            if (myaio_sac_url_looks_like_sitemap($loc)) {
                $child_urls = myaio_sac_fetch_sitemap_urls_recursive($loc, $visited, $depth + 1);
                $page_urls = array_merge($page_urls, $child_urls);
            } else {
                $page_urls[] = myaio_sac_normalize_url_for_check($loc);
            }
        }

        return array_values(array_unique(array_filter($page_urls)));
    }
}

if (!function_exists('myaio_sac_get_all_sitemap_page_urls')) {
    function myaio_sac_get_all_sitemap_page_urls() {
        $home = untrailingslashit(home_url('/'));

        // Covers common WordPress/Yoast/RankMath/AIOSEO sitemap entry points.
        // If sitemap.xml is a urlset, URLs are collected directly.
        // If sitemap.xml is a sitemapindex, child sitemaps such as page-sitemap.xml/post-sitemap.xml are followed.
        $candidate_sitemaps = [
            $home . '/sitemap.xml',
            $home . '/sitemap_index.xml',
            $home . '/wp-sitemap.xml',
            $home . '/page-sitemap.xml',
            $home . '/post-sitemap.xml',
        ];

        $visited = [];
        $all_urls = [];

        foreach ($candidate_sitemaps as $sitemap_url) {
            $all_urls = array_merge(
                $all_urls,
                myaio_sac_fetch_sitemap_urls_recursive($sitemap_url, $visited, 0)
            );
        }

        return array_values(array_unique(array_filter($all_urls)));
    }
}

if (!function_exists('myaio_sac_url_path_matches_robots_rule')) {
    function myaio_sac_url_path_matches_robots_rule($path, $rule_path) {
        $path = '/' . ltrim((string) $path, '/');
        $rule_path = trim((string) $rule_path);

        // Empty Disallow means allow everything.
        if ($rule_path === '') return false;
        if ($rule_path === '/') return true;

        $quoted = preg_quote($rule_path, '#');
        $quoted = str_replace(['\\*', '\\$'], ['.*', '$'], $quoted);

        return (bool) preg_match('#^' . $quoted . '#', $path);
    }
}

if (!function_exists('myaio_sac_robots_allows_url')) {
    function myaio_sac_robots_allows_url($url, $robots_lines, $user_agent = 'MyAIO-SEO-PageDepth') {
        // If robots.txt is missing/unreadable, crawlers are allowed by default unless a rule says otherwise.
        if (empty($robots_lines) || !is_array($robots_lines)) {
            return true;
        }

        $parsed_url = wp_parse_url($url);
        $path = isset($parsed_url['path']) && $parsed_url['path'] !== '' ? $parsed_url['path'] : '/';
        if (!empty($parsed_url['query'])) {
            $path .= '?' . $parsed_url['query'];
        }

        $groups = [];
        $current_agents = [];
        $current_rules = [];

        $flush_group = function () use (&$groups, &$current_agents, &$current_rules) {
            if (!empty($current_agents)) {
                $groups[] = [
                    'agents' => $current_agents,
                    'rules'  => $current_rules,
                ];
            }
            $current_agents = [];
            $current_rules = [];
        };

        foreach ($robots_lines as $line) {
            $line = preg_replace('/#.*/', '', (string) $line);
            $line = trim((string) $line);
            if ($line === '') continue;

            if (!preg_match('/^([a-zA-Z-]+)\s*:\s*(.*)$/', $line, $match)) continue;

            $directive = strtolower(trim($match[1]));
            $value = trim($match[2]);

            if ($directive === 'user-agent') {
                if (!empty($current_rules)) {
                    $flush_group();
                }
                $current_agents[] = strtolower($value);
                continue;
            }

            if (($directive === 'allow' || $directive === 'disallow') && !empty($current_agents)) {
                $current_rules[] = [
                    'type'  => $directive,
                    'path'  => $value,
                    'score' => strlen(str_replace(['*', '$'], '', $value)),
                ];
            }
        }

        $flush_group();

        $ua = strtolower((string) $user_agent);
        $applicable_rules = [];
        $best_agent_score = -1;

        foreach ($groups as $group) {
            $group_score = -1;

            foreach ($group['agents'] as $agent) {
                $agent = strtolower(trim((string) $agent));

                if ($agent === '*') {
                    $group_score = max($group_score, 0);
                } elseif ($agent !== '' && strpos($ua, $agent) !== false) {
                    $group_score = max($group_score, strlen($agent));
                }
            }

            if ($group_score > $best_agent_score) {
                $best_agent_score = $group_score;
                $applicable_rules = $group['rules'];
            } elseif ($group_score === $best_agent_score && $group_score >= 0) {
                $applicable_rules = array_merge($applicable_rules, $group['rules']);
            }
        }

        if ($best_agent_score < 0) {
            return true;
        }

        $matched_rule = null;

        foreach ($applicable_rules as $rule) {
            if ($rule['path'] === '') continue;
            if (!myaio_sac_url_path_matches_robots_rule($path, $rule['path'])) continue;

            if ($matched_rule === null || $rule['score'] > $matched_rule['score']) {
                $matched_rule = $rule;
            } elseif ($matched_rule !== null && $rule['score'] === $matched_rule['score'] && $rule['type'] === 'allow') {
                $matched_rule = $rule;
            }
        }

        return $matched_rule === null || $matched_rule['type'] !== 'disallow';
    }
}

if (!function_exists('myaio_sac_resolve_redirect_location')) {
    function myaio_sac_resolve_redirect_location($location, $current_url) {
        $location = trim((string) $location);
        if ($location === '') return '';

        if (wp_http_validate_url($location)) {
            return $location;
        }

        $current = wp_parse_url($current_url);
        if (empty($current['host'])) return '';

        $scheme = !empty($current['scheme']) ? $current['scheme'] : 'http';
        $host = $current['host'];
        $port = !empty($current['port']) ? ':' . $current['port'] : '';

        if (strpos($location, '//') === 0) {
            return $scheme . ':' . $location;
        }

        if (strpos($location, '/') === 0) {
            return $scheme . '://' . $host . $port . $location;
        }

        $base_path = isset($current['path']) ? $current['path'] : '/';
        $base_dir = preg_replace('#/[^/]*$#', '/', $base_path);

        return $scheme . '://' . $host . $port . $base_dir . $location;
    }
}

if (!function_exists('myaio_sac_http_redirects_to_https')) {
    function myaio_sac_http_redirects_to_https($url) {
        $parsed = wp_parse_url($url);
        if (empty($parsed['host'])) return false;

        $path = isset($parsed['path']) && $parsed['path'] !== '' ? $parsed['path'] : '/';
        $query = isset($parsed['query']) && $parsed['query'] !== '' ? '?' . $parsed['query'] : '';
        $port = !empty($parsed['port']) ? ':' . $parsed['port'] : '';
        $current_url = 'http://' . $parsed['host'] . $port . $path . $query;

        $seen = [];

        for ($i = 0; $i < 6; $i++) {
            $seen_key = myaio_sac_normalize_url_for_check($current_url) . '|' . wp_parse_url($current_url, PHP_URL_SCHEME);
            if (isset($seen[$seen_key])) return false;
            $seen[$seen_key] = true;

            $response = wp_safe_remote_head($current_url, [
                'timeout'     => 12,
                'redirection' => 0,
                'headers'     => [
                    'User-Agent' => 'MyAIO-SEO-PageDepth/1.0; ' . home_url(),
                ],
            ]);

            if (is_wp_error($response)) {
                $response = wp_safe_remote_get($current_url, [
                    'timeout'     => 12,
                    'redirection' => 0,
                    'headers'     => [
                        'User-Agent' => 'MyAIO-SEO-PageDepth/1.0; ' . home_url(),
                    ],
                ]);
            }

            if (is_wp_error($response)) return false;

            $code = (int) wp_remote_retrieve_response_code($response);
            $location = wp_remote_retrieve_header($response, 'location');

            if ($code >= 300 && $code < 400 && is_string($location) && trim($location) !== '') {
                $next_url = myaio_sac_resolve_redirect_location($location, $current_url);
                if ($next_url === '') return false;

                if (stripos($next_url, 'https://') === 0) return true;

                $current_url = $next_url;
                continue;
            }

            return stripos($current_url, 'https://') === 0;
        }

        return false;
    }
}

if (!function_exists('myaio_sac_get_pages_by_depth')) {
    function myaio_sac_get_pages_by_depth(WP_REST_Request $request) {
        $max_depth = (int) $request->get_param('depth');
        $all_results = [];

        $pages_by_parent = [];
        $pages = get_pages(['post_status' => 'publish']);

        foreach ($pages as $page) {
            $pages_by_parent[$page->post_parent][] = $page;
        }

        // Pre-fetch robots.txt.
        $robots_url = home_url('/robots.txt');
        $robots_res = wp_safe_remote_get($robots_url, [
            'timeout'     => 12,
            'redirection' => 3,
            'headers'     => [
                'User-Agent' => 'MyAIO-SEO-PageDepth/1.0; ' . home_url(),
            ],
        ]);
        $robots_raw = is_wp_error($robots_res) ? '' : (string) wp_remote_retrieve_body($robots_res);
        $robots_lines = preg_split("/\r\n|\n|\r/", (string) $robots_raw);

        // Pre-fetch all page/post URLs from sitemap.xml, sitemap indexes, and common child sitemap files.
        $sitemap_urls = myaio_sac_get_all_sitemap_page_urls();
        $sitemap_lookup = array_fill_keys($sitemap_urls, true);

        $process_pages = function ($parent_id, $current_depth) use (
            &$process_pages,
            $pages_by_parent,
            &$all_results,
            $max_depth,
            $robots_lines,
            $sitemap_lookup
        ) {
            if (!isset($pages_by_parent[$parent_id]) || $current_depth > $max_depth) return;

            foreach ($pages_by_parent[$parent_id] as $page) {
                $url = get_permalink($page);
                $title = get_the_title($page);
                $h1 = '';
                $h2 = [];

                // Fetch page HTML.
                $page_res = wp_safe_remote_get($url, [
                    'timeout'     => 15,
                    'redirection' => 5,
                    'headers'     => [
                        'User-Agent' => 'MyAIO-SEO-PageDepth/1.0; ' . home_url(),
                    ],
                ]);
                $html = is_wp_error($page_res) ? '' : (string) wp_remote_retrieve_body($page_res);

                if ($html) {
                    libxml_use_internal_errors(true);
                    $dom = new DOMDocument();
                    @$dom->loadHTML($html);

                    $h1_tags = $dom->getElementsByTagName('h1');
                    if ($h1_tags->length > 0) {
                        $h1 = trim((string) $h1_tags->item(0)->nodeValue);
                    }

                    $h2_tags = $dom->getElementsByTagName('h2');
                    foreach ($h2_tags as $node) {
                        $text = trim((string) $node->nodeValue);
                        if ($text) $h2[] = $text;
                    }
                }

                // Existing robots.txt diagnostic object kept for response compatibility.
                $robot_checks = [
                    'present'            => !empty(array_filter((array) $robots_lines)),
                    'has_sitemap'        => false,
                    'no_block_assets'    => true,
                    'correct_syntax'     => true,
                    'not_barebone'       => false,
                    'no_crawl_delay'     => true,
                    'canonical_only'     => true,
                    'absolute_sitemap'   => false,
                    'valid_directives'   => true,
                    'sitemap_accessible' => false,
                ];

                foreach ((array) $robots_lines as $line) {
                    $line = trim((string) $line);

                    if (stripos($line, 'Sitemap:') === 0) {
                        $robot_checks['has_sitemap'] = true;

                        if (preg_match('/^Sitemap:\s*(https?:\/\/\S+)/i', $line, $match)) {
                            $robot_checks['absolute_sitemap'] = true;

                            $resp = wp_safe_remote_head($match[1], ['timeout' => 10, 'redirection' => 3]);
                            $robot_checks['sitemap_accessible'] = !is_wp_error($resp) && (int) wp_remote_retrieve_response_code($resp) === 200;
                        }
                    }

                    if (preg_match('/^\s*Disallow:\s*\/.*\*/i', $line)) {
                        $robot_checks['no_block_assets'] = false;
                    }

                    if (stripos($line, 'Crawl-delay') !== false) {
                        $robot_checks['no_crawl_delay'] = false;
                    }

                    if ($line !== '' && !preg_match('/^(User-agent|Disallow|Allow|Sitemap|Crawl-delay|Clean-param|Host|#|$)/i', $line)) {
                        $robot_checks['valid_directives'] = false;
                    }
                }

                $directives = array_filter((array) $robots_lines, function ($l) {
                    $l = trim((string) $l);
                    return $l !== '' && stripos($l, '#') !== 0;
                });
                $robot_checks['not_barebone'] = count($directives) >= 3;

                $normalized_url = myaio_sac_normalize_url_for_check($url);

                // Required checks.
                $in_sitemap = isset($sitemap_lookup[$normalized_url]);
                $robots_allows_page = myaio_sac_robots_allows_url($url, $robots_lines, 'MyAIO-SEO-PageDepth');
                $redirects_to_https = myaio_sac_http_redirects_to_https($url);
                $slug_defined = !empty($page->post_name);

                $page_checks = [
                    'sitemap'        => (bool) $in_sitemap,
                    'robots_txt'     => (bool) $robots_allows_page,
                    'url_slug'       => (bool) $slug_defined,
                    'https_redirect' => (bool) $redirects_to_https,
                ];

                $failed_checks = [];
                foreach ($page_checks as $check_name => $passed) {
                    if (!$passed) {
                        $failed_checks[] = $check_name;
                    }
                }

                $failed_count = count($failed_checks);
                if ($failed_count === 0) {
                    $status_color = 'green';
                } elseif ($failed_count <= 2) {
                    $status_color = 'yellow';
                } else {
                    $status_color = 'red';
                }

                $all_results[] = [
                    'url'                => $url,
                    'title'              => $title,
                    'h1'                 => $h1,
                    'h2'                 => $h2,
                    'depth'              => $current_depth,
                    'slug_defined'       => $slug_defined,
                    'in_sitemap'         => $in_sitemap,
                    'redirects_to_https' => $redirects_to_https,
                    'robots_txt_checks'  => $robot_checks,
                    'page_checks'        => $page_checks,
                    'failed_checks'      => $failed_checks,
                    'failed_count'       => $failed_count,
                    'status_color'       => $status_color,
                ];

                $process_pages($page->ID, $current_depth + 1);
            }
        };

        $process_pages(0, 1);

        // WooCommerce products and product taxonomy archives are page-like URLs but do not
        // live in the normal WP page parent tree. Add them as depth-1 entries so page
        // visualization/depth APIs see the same crawlable surface as the rest of the plugin.
        if ( function_exists( 'myaio_sac_get_all_page_like_entries' ) && $max_depth >= 1 ) {
            $seen_urls = [];
            foreach ( (array) $all_results as $existing ) {
                if ( ! empty( $existing['url'] ) ) {
                    $seen_urls[ myaio_sac_normalize_url_for_check( $existing['url'] ) ] = true;
                }
            }

            foreach ( myaio_sac_get_all_page_like_entries() as $entry ) {
                $entry_url = ! empty( $entry['url'] ) ? esc_url_raw( $entry['url'] ) : '';
                if ( $entry_url === '' ) {
                    continue;
                }
                $norm = myaio_sac_normalize_url_for_check( $entry_url );
                if ( isset( $seen_urls[ $norm ] ) ) {
                    continue;
                }
                if ( empty( $entry['is_woocommerce'] ) && ( empty( $entry['post_type'] ) || $entry['post_type'] !== 'product' ) ) {
                    continue;
                }

                $html = '';
                $page_res = wp_safe_remote_get($entry_url, [
                    'timeout'     => 15,
                    'redirection' => 5,
                    'headers'     => [
                        'User-Agent' => 'MyAIO-SEO-PageDepth/1.0; ' . home_url(),
                    ],
                ]);
                $html = is_wp_error($page_res) ? '' : (string) wp_remote_retrieve_body($page_res);

                $h1 = '';
                $h2 = [];
                if ($html) {
                    libxml_use_internal_errors(true);
                    $dom = new DOMDocument();
                    @$dom->loadHTML($html);
                    $h1_tags = $dom->getElementsByTagName('h1');
                    if ($h1_tags->length > 0) {
                        $h1 = trim((string) $h1_tags->item(0)->nodeValue);
                    }
                    $h2_tags = $dom->getElementsByTagName('h2');
                    foreach ($h2_tags as $node) {
                        $text = trim((string) $node->nodeValue);
                        if ($text) $h2[] = $text;
                    }
                }

                $in_sitemap = isset($sitemap_lookup[$norm]);
                $robots_allows_page = myaio_sac_robots_allows_url($entry_url, $robots_lines, 'MyAIO-SEO-PageDepth');
                $redirects_to_https = myaio_sac_http_redirects_to_https($entry_url);
                $slug_defined = true;
                $page_checks = [
                    'sitemap'        => (bool) $in_sitemap,
                    'robots_txt'     => (bool) $robots_allows_page,
                    'url_slug'       => (bool) $slug_defined,
                    'https_redirect' => (bool) $redirects_to_https,
                ];
                $failed_checks = [];
                foreach ($page_checks as $check_name => $passed) {
                    if (!$passed) {
                        $failed_checks[] = $check_name;
                    }
                }
                $failed_count = count($failed_checks);
                $status_color = $failed_count === 0 ? 'green' : ($failed_count <= 2 ? 'yellow' : 'red');

                $all_results[] = [
                    'url'                => $entry_url,
                    'title'              => ! empty( $entry['title'] ) ? (string) $entry['title'] : '',
                    'h1'                 => $h1,
                    'h2'                 => $h2,
                    'depth'              => 1,
                    'slug_defined'       => $slug_defined,
                    'in_sitemap'         => $in_sitemap,
                    'redirects_to_https' => $redirects_to_https,
                    'robots_txt_checks'  => [ 'present' => !empty(array_filter((array) $robots_lines)) ],
                    'page_checks'        => $page_checks,
                    'failed_checks'      => $failed_checks,
                    'failed_count'       => $failed_count,
                    'status_color'       => $status_color,
                    'is_woocommerce'     => true,
                ];
                $seen_urls[$norm] = true;
            }
        }

        return rest_ensure_response([
            'depth'   => $max_depth,
            'results' => $all_results
        ]);
    }
}
