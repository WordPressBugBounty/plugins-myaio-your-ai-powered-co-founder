<?php
/**
 * MYAIO - Sitemap Dashboard + Bulk Sitemap Update API
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once plugin_dir_path(__FILE__) . '../includes/sac-utils.php';

add_action('rest_api_init', function () {
    register_rest_route('myaio/v1', '/sitemap-dashboard', [
        'methods'             => 'GET',
        'callback'            => 'myaio_sac_sitemap_dashboard_api',
        'permission_callback' => 'myaio_sac_rest_permission_check',
    ]);

    register_rest_route('myaio/v1', '/sitemap-bulk-update', [
        'methods'             => 'POST',
        'callback'            => 'myaio_sac_bulk_update_multiple_sitemaps_api',
        'permission_callback' => 'myaio_sac_rest_permission_check',
    ]);

    register_rest_route('myaio/v1', '/sitemaps-and-child-sitemaps', [
        'methods'             => 'GET',
        'callback'            => 'myaio_sac_sitemaps_and_child_sitemaps_api',
        'permission_callback' => 'myaio_sac_rest_permission_check',
    ]);

    register_rest_route('myaio/v1', '/child-sitemaps', [
        'methods'             => 'GET',
        'callback'            => 'myaio_sac_child_sitemaps_api',
        'permission_callback' => 'myaio_sac_rest_permission_check',
    ]);

    register_rest_route('myaio/v1', '/child-sitemap-urls', [
        'methods'             => 'GET',
        'callback'            => 'myaio_sac_child_sitemap_urls_api',
        'permission_callback' => 'myaio_sac_rest_permission_check',
        'args'                => [
            'sitemap_url' => ['required' => true, 'type' => 'string'],
            'page'        => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'per_page'    => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
        ],
    ]);

    register_rest_route('myaio/v1', '/meta-robots-detail', [
        'methods'             => 'GET',
        'callback'            => 'myaio_sac_meta_robots_detail_api',
        'permission_callback' => 'myaio_sac_rest_permission_check',
    ]);

    register_rest_route('myaio/v1', '/woocommerce-status', [
        'methods'             => 'GET',
        'callback'            => 'myaio_sac_woocommerce_status_api',
        'permission_callback' => 'myaio_sac_rest_permission_check',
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
}, 1);

/* =========================================================
 * GET API: SITEMAP DASHBOARD
 * ========================================================= */

function myaio_sac_sitemap_dashboard_api(WP_REST_Request $request) {
    try {
        $page     = max(1, (int) ($request->get_param('page') ?: 1));
        $per_page = 25;
        $timeout  = max(3, min(30, (int) ($request->get_param('timeout') ?: 8)));

        $sitemap_data = myaio_sac_dashboard_collect_all_sitemaps();

        $query = new WP_Query([
            'post_type'      => post_type_exists('product') ? ['page', 'post', 'product'] : ['page', 'post'],
            'post_status'    => 'publish',
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'no_found_rows'  => false,
        ]);

        $results = [];

        foreach ((array) $query->posts as $post) {
            if (!$post instanceof WP_Post) {
                continue;
            }

            $url       = get_permalink($post);
            $norm_url  = myaio_sac_dashboard_normalize_url($url);
            $page_type = myaio_sac_dashboard_identify_page_type($post, $url);

            if ($page_type === 'exclude') {
                continue;
            }

            $sitemap_entry = $sitemap_data['urls_map'][$norm_url] ?? [];

            $results[] = [
                'url'              => $url,
                'type'             => $post->post_type,
                'page_type'        => $page_type,
                'http_status'      => myaio_sac_dashboard_http_status($url, $timeout),
                'robots'           => myaio_sac_dashboard_robots($url, $timeout),
                'in_sitemap'       => isset($sitemap_data['urls_map'][$norm_url]),
                'lastmod'          => !empty($sitemap_entry['lastmod'])
                    ? $sitemap_entry['lastmod']
                    : get_post_modified_time('c', true, $post),

                // Always based on our classification, not sitemap XML.
                'priority'         => myaio_sac_dashboard_default_priority($page_type),
                'change_frequency' => myaio_sac_dashboard_default_changefreq($page_type, $post),

                'sitemap_source'   => $sitemap_entry['sitemap_url'] ?? null,
            ];
        }

        usort($results, function ($a, $b) {
            return ((float) $b['priority']) <=> ((float) $a['priority']);
        });

        return rest_ensure_response([
            'page'                  => $page,
            'per_page'              => $per_page,
            'total'                 => (int) $query->found_posts,
            'total_pages'           => (int) $query->max_num_pages,
            'check_sitemap_present' => $sitemap_data['available'],
            'sitemap_summary'       => [
                'sitemap_files_count' => count($sitemap_data['sitemaps']),
                'total_sitemap_urls'  => count($sitemap_data['urls_map']),
                'checked'             => $sitemap_data['checked'],
                'sitemaps'            => $sitemap_data['sitemaps'],
            ],
            'results' => array_values($results),
        ]);

    } catch (Throwable $e) {
        return new WP_REST_Response([
            'error'   => 'Internal Server Error',
            'message' => $e->getMessage(),
        ], 500);
    }
}

/* =========================================================
 * GET API: SITEMAPS AND CHILD SITEMAPS
 * ========================================================= */

function myaio_sac_sitemaps_and_child_sitemaps_api(WP_REST_Request $request) {
    try {
        $page     = max(1, (int) ($request->get_param('page') ?: 1));
        $per_page = 25;

        $sitemap_data = myaio_sac_dashboard_collect_all_sitemaps();

        $all_sitemaps = $sitemap_data['sitemaps'];
        $total        = count($all_sitemaps);
        $total_pages  = (int) max(1, ceil($total / $per_page));
        $offset       = ($page - 1) * $per_page;

        $paged_sitemaps = array_slice($all_sitemaps, $offset, $per_page);

        return rest_ensure_response([
            'page'                  => $page,
            'per_page'              => $per_page,
            'total'                 => $total,
            'total_pages'           => $total_pages,
            'check_sitemap_present' => $sitemap_data['available'],
            'sitemap_summary'       => [
                'sitemap_files_count' => count($sitemap_data['sitemaps']),
                'total_sitemap_urls'  => count($sitemap_data['urls_map']),
                'checked'             => $sitemap_data['checked'],
                'sitemaps'            => array_values($paged_sitemaps),
            ],
        ]);

    } catch (Throwable $e) {
        return new WP_REST_Response([
            'error'   => 'Internal Server Error',
            'message' => $e->getMessage(),
        ], 500);
    }
}

/**
 * Return only the sitemap files declared by the site's root sitemap index.
 * Existing dashboard endpoints intentionally remain unchanged.
 */
function myaio_sac_child_sitemaps_api(WP_REST_Request $request) {
    try {
        $root = myaio_sac_dashboard_find_root_sitemap();

        if ($root === null) {
            return rest_ensure_response([
                'root_sitemap_url' => null,
                'total'            => 0,
                'child_sitemaps'   => [],
            ]);
        }

        $xml_response = myaio_sac_dashboard_fetch_xml($root);
        if (empty($xml_response['xml'])) {
            return new WP_REST_Response(['message' => 'Unable to read the root sitemap.'], 502);
        }

        $type = myaio_sac_dashboard_parse_sitemap_type($xml_response['xml']);
        $urls = $type === 'index'
            ? myaio_sac_dashboard_extract_index_children($xml_response['xml'])
            : [$xml_response['final_url'] ?: $root];

        $children = array_map(function ($url) {
            $path = (string) wp_parse_url($url, PHP_URL_PATH);
            $child_response = myaio_sac_dashboard_fetch_xml($url);
            $child_type = !empty($child_response['xml'])
                ? myaio_sac_dashboard_parse_sitemap_type($child_response['xml'])
                : null;
            $url_count = 0;

            if ($child_type === 'urlset') {
                $child_final_url = $child_response['final_url'] ?: $url;
                $url_count = count(
                    myaio_sac_dashboard_extract_urlset_entries(
                        $child_response['xml'],
                        $child_final_url
                    )
                );
            }

            return [
                'url'            => $url,
                'final_url'      => $child_response['final_url'] ?? $url,
                'filename'       => basename($path),
                'type'           => myaio_sac_dashboard_child_sitemap_type($url),
                'sitemap_status' => $child_type ?: 'fetch_failed',
                'url_count'      => $url_count,
            ];
        }, $urls);

        return rest_ensure_response([
            'root_sitemap_url' => $xml_response['final_url'] ?: $root,
            'total'            => count($children),
            'child_sitemaps'   => array_values($children),
        ]);
    } catch (Throwable $e) {
        return new WP_REST_Response(['error' => 'Internal Server Error', 'message' => $e->getMessage()], 500);
    }
}

/** Return one page of URL entries from a child sitemap. */
function myaio_sac_child_sitemap_urls_api(WP_REST_Request $request) {
    try {
        $sitemap_url = esc_url_raw((string) $request->get_param('sitemap_url'));
        $page         = max(1, (int) $request->get_param('page'));
        $per_page     = max(1, min(100, (int) $request->get_param('per_page')));

        if (!myaio_sac_dashboard_is_allowed_sitemap_url($sitemap_url)) {
            return new WP_REST_Response(['message' => 'Invalid child sitemap URL.'], 400);
        }

        $xml_response = myaio_sac_dashboard_fetch_xml($sitemap_url);
        if (empty($xml_response['xml'])) {
            return new WP_REST_Response(['message' => 'Unable to read the child sitemap.'], 502);
        }
        if (myaio_sac_dashboard_parse_sitemap_type($xml_response['xml']) !== 'urlset') {
            return new WP_REST_Response(['message' => 'The selected sitemap is not a URL sitemap.'], 422);
        }

        $final_url  = $xml_response['final_url'] ?: $sitemap_url;
        $entries    = myaio_sac_dashboard_extract_urlset_entries($xml_response['xml'], $final_url);
        $total      = count($entries);
        $total_pages = (int) max(1, ceil($total / $per_page));

        return rest_ensure_response([
            'sitemap' => [
                'url'       => $sitemap_url,
                'final_url' => $final_url,
                'type'      => 'urlset',
                'url_count' => $total,
            ],
            'page'        => $page,
            'per_page'    => $per_page,
            'total'       => $total,
            'total_pages' => $total_pages,
            'results'     => array_values(array_slice($entries, ($page - 1) * $per_page, $per_page)),
        ]);
    } catch (Throwable $e) {
        return new WP_REST_Response(['error' => 'Internal Server Error', 'message' => $e->getMessage()], 500);
    }
}

/* =========================================================
 * GET API: META ROBOTS DETAIL
 * ========================================================= */

function myaio_sac_meta_robots_detail_api(WP_REST_Request $request) {
    try {
        $page     = max(1, (int) ($request->get_param('page') ?: 1));
        $per_page = 25;
        $timeout  = max(3, min(30, (int) ($request->get_param('timeout') ?: 8)));

        $sitemap_data = myaio_sac_dashboard_collect_all_sitemaps();

        $query = new WP_Query([
            'post_type'      => post_type_exists('product') ? ['page', 'post', 'product'] : ['page', 'post'],
            'post_status'    => 'publish',
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'no_found_rows'  => false,
        ]);

        $results = [];

        foreach ((array) $query->posts as $post) {
            if (!$post instanceof WP_Post) {
                continue;
            }

            $url       = get_permalink($post);
            $norm_url  = myaio_sac_dashboard_normalize_url($url);
            $page_type = myaio_sac_dashboard_identify_page_type($post, $url);

            if ($page_type === 'exclude') {
                continue;
            }

            $sitemap_entry = $sitemap_data['urls_map'][$norm_url] ?? [];

            $results[] = [
                'url'              => $url,
                'type'             => $post->post_type,
                'page_type'        => $page_type,
                'http_status'      => myaio_sac_dashboard_http_status($url, $timeout),
                'robots'           => myaio_sac_dashboard_robots($url, $timeout),
                'in_sitemap'       => isset($sitemap_data['urls_map'][$norm_url]),
                'lastmod'          => !empty($sitemap_entry['lastmod'])
                    ? $sitemap_entry['lastmod']
                    : get_post_modified_time('c', true, $post),

                // Always based on our classification, not sitemap XML.
                'priority'         => myaio_sac_dashboard_default_priority($page_type),
                'change_frequency' => myaio_sac_dashboard_default_changefreq($page_type, $post),

                'sitemap_source'   => $sitemap_entry['sitemap_url'] ?? null,
            ];
        }

        usort($results, function ($a, $b) {
            return ((float) $b['priority']) <=> ((float) $a['priority']);
        });

        return rest_ensure_response([
            'page'        => $page,
            'per_page'    => $per_page,
            'total'       => (int) $query->found_posts,
            'total_pages' => (int) $query->max_num_pages,
            'results'     => array_values($results),
        ]);

    } catch (Throwable $e) {
        return new WP_REST_Response([
            'error'   => 'Internal Server Error',
            'message' => $e->getMessage(),
        ], 500);
    }
}

/* =========================================================
 * GET API: WOOCOMMERCE STATUS
 * ========================================================= */

function myaio_sac_woocommerce_status_api(WP_REST_Request $request) {
    try {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $active = is_plugin_active('woocommerce/woocommerce.php')
            || class_exists('WooCommerce')
            || function_exists('WC');

        return rest_ensure_response([
            'woocommerce_active'  => (bool) $active,
            'woocommerce_version' => defined('WC_VERSION') ? WC_VERSION : null,
        ]);

    } catch (Throwable $e) {
        return new WP_REST_Response([
            'error'   => 'Internal Server Error',
            'message' => $e->getMessage(),
        ], 500);
    }
}

/* =========================================================
 * POST API: BULK UPDATE MULTIPLE SITEMAPS
 * ========================================================= */

function myaio_sac_bulk_update_multiple_sitemaps_api(WP_REST_Request $request) {
    try {
        $items = $request->get_param('items');

        if (!is_array($items) || empty($items)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'Required param: items array.',
            ], 400);
        }

        $allowed_freq = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];

        $grouped = [];
        $processed = [];

        foreach ($items as $index => $item) {
            $sitemap_url = esc_url_raw((string) ($item['sitemap_url'] ?? ''));
            $url         = esc_url_raw((string) ($item['url'] ?? ''));
            $priority    = trim((string) ($item['priority'] ?? '0.5'));
            $changefreq  = trim((string) ($item['changefreq'] ?? 'monthly'));
            $action      = strtolower(trim((string) ($item['action'] ?? 'add')));
            $robots      = trim((string) ($item['robots'] ?? ''));

            if (!$sitemap_url || !$url || !in_array($action, ['add', 'remove'], true)) {
                $processed[] = [
                    'index'   => $index,
                    'url'     => $url,
                    'success' => false,
                    'message' => 'Invalid sitemap_url, url, or action.',
                ];
                continue;
            }

            if (!preg_match('/^(0(\.\d+)?|1(\.0)?)$/', $priority)) {
                $processed[] = [
                    'index'       => $index,
                    'sitemap_url' => $sitemap_url,
                    'url'         => $url,
                    'success'     => false,
                    'message'     => 'Invalid priority.',
                ];
                continue;
            }

            if (!in_array($changefreq, $allowed_freq, true)) {
                $processed[] = [
                    'index'       => $index,
                    'sitemap_url' => $sitemap_url,
                    'url'         => $url,
                    'success'     => false,
                    'message'     => 'Invalid changefreq.',
                ];
                continue;
            }

            $grouped[$sitemap_url][] = [
                'index'      => $index,
                'url'        => $url,
                'priority'   => $priority,
                'changefreq' => $changefreq,
                'action'     => $action,
                'robots'     => $robots,
            ];
        }

        $sitemaps_processed = [];

        foreach ($grouped as $sitemap_url => $sitemap_items) {
            $file_path = myaio_sac_sitemap_url_to_local_path($sitemap_url);

            global $wp_filesystem;

				if ( ! isset( $wp_filesystem ) ) {
					require_once ABSPATH . 'wp-admin/includes/file.php';
					WP_Filesystem();
				}

            if (!$file_path) {
                foreach ($sitemap_items as $sitemap_item) {
                    $processed[] = [
                        'index'       => $sitemap_item['index'],
                        'sitemap_url' => $sitemap_url,
                        'url'         => $sitemap_item['url'],
                        'success'     => false,
                        'message'     => 'Invalid sitemap URL or sitemap path.',
                        'file_path'   => $file_path,
                    ];
                }
                continue;
            }

            $has_add_action = false;
            foreach ($sitemap_items as $sitemap_item) {
                if ($sitemap_item['action'] === 'add') {
                    $has_add_action = true;
                    break;
                }
            }

            $sitemap_created = false;
            $index_updated   = false;

            if ($has_add_action) {
                // Always ensure both the child file and sitemap.xml registration.
                // This also repairs a child file that was created by an earlier
                // request but was never added to sitemap.xml.
                $ensure_result = myaio_sac_ensure_child_sitemap_exists($sitemap_url, $file_path);

                if (empty($ensure_result['success'])) {
                    foreach ($sitemap_items as $sitemap_item) {
                        $processed[] = [
                            'index'       => $sitemap_item['index'],
                            'sitemap_url' => $sitemap_url,
                            'url'         => $sitemap_item['url'],
                            'success'     => false,
                            'message'     => $ensure_result['message'] ?? 'Failed to prepare sitemap file.',
                            'file_path'   => $file_path,
                        ];
                    }
                    continue;
                }

                $sitemap_created = !empty($ensure_result['created']);
                $index_updated   = !empty($ensure_result['index_updated']);
            } elseif (!$wp_filesystem->exists($file_path)) {
                foreach ($sitemap_items as $sitemap_item) {
                    $processed[] = [
                        'index'       => $sitemap_item['index'],
                        'sitemap_url' => $sitemap_url,
                        'url'         => $sitemap_item['url'],
                        'success'     => false,
                        'message'     => 'Sitemap file does not exist. A remove action will not create it.',
                        'file_path'   => $file_path,
                    ];
                }
                continue;
            }

            if (!$wp_filesystem->is_writable($file_path)) {
                foreach ($sitemap_items as $sitemap_item) {
                    $processed[] = [
                        'index'       => $sitemap_item['index'],
                        'sitemap_url' => $sitemap_url,
                        'url'         => $sitemap_item['url'],
                        'success'     => false,
                        'message'     => 'Sitemap file is not writable.',
                        'file_path'   => $file_path,
                    ];
                }
                continue;
            }

            $xml_string = $wp_filesystem->get_contents($file_path);

            // Some WP_Filesystem implementations can fail to read a local file
            // even though it exists. Use a direct local read as a safe fallback.
            if (($xml_string === false || trim((string) $xml_string) === '') && is_readable($file_path)) {
                $direct_contents = file_get_contents($file_path);

                if ($direct_contents !== false) {
                    $xml_string = $direct_contents;
                }
            }

            $load_result = myaio_sac_load_urlset_xml_for_update(
                $xml_string,
                $has_add_action
            );

            if (empty($load_result['success']) || !isset($load_result['xml'])) {
                foreach ($sitemap_items as $sitemap_item) {
                    $processed[] = [
                        'index'       => $sitemap_item['index'],
                        'sitemap_url' => $sitemap_url,
                        'url'         => $sitemap_item['url'],
                        'success'     => false,
                        'message'     => $load_result['message'] ?? 'Invalid XML sitemap.',
                    ];
                }
                continue;
            }

            /** @var SimpleXMLElement $xml */
            $xml = $load_result['xml'];
            $sitemap_repaired = !empty($load_result['repaired']);

            $type = myaio_sac_dashboard_parse_sitemap_type($xml);

            if ($type !== 'urlset') {
                foreach ($sitemap_items as $sitemap_item) {
                    $processed[] = [
                        'index'       => $sitemap_item['index'],
                        'sitemap_url' => $sitemap_url,
                        'url'         => $sitemap_item['url'],
                        'success'     => false,
                        'message'     => 'Only urlset sitemap files can be updated. Sitemap index files cannot contain page URLs.',
                    ];
                }
                continue;
            }

            foreach ($sitemap_items as $sitemap_item) {
                $result = myaio_sac_update_urlset_xml(
                    $xml,
                    $sitemap_item['url'],
                    $sitemap_item['priority'],
                    $sitemap_item['changefreq'],
                    $sitemap_item['action'],
                    $sitemap_url
                );

                $robots_content = isset($sitemap_item['robots'])
                    ? trim((string) $sitemap_item['robots'])
                    : '';

                $robots_result = [
                    'success' => false,
                    'message' => 'Robots value not provided.',
                ];

                if ($robots_content !== '') {
                    $robots_result = myaio_sac_set_url_robots_meta(
                        $sitemap_item['url'],
                        $robots_content
                    );
                }

                $processed[] = [
                    'index'       => $sitemap_item['index'],
                    'sitemap_url' => $sitemap_url,
                    'url'         => $sitemap_item['url'],
                    'action'      => $sitemap_item['action'],
                    'priority'    => $sitemap_item['priority'],
                    'changefreq'  => $sitemap_item['changefreq'],
                    'success'     => true,
                    'message'     => $result['message'],
                    'robots_updated' => $robots_result['success'],
                    'robots_content' => $robots_content,
                    'robots_message' => $robots_result['message'],
                ];
            }

            myaio_sac_prune_excluded_urls_from_urlset_xml($xml);

            $dom_node = dom_import_simplexml($xml);

            if (!$dom_node || !$dom_node->ownerDocument) {
                foreach ($sitemap_items as $sitemap_item) {
                    $processed[] = [
                        'index'       => $sitemap_item['index'],
                        'sitemap_url' => $sitemap_url,
                        'url'         => $sitemap_item['url'],
                        'success'     => false,
                        'message'     => 'Unable to prepare the sitemap XML for saving.',
                    ];
                }
                continue;
            }

            $dom = $dom_node->ownerDocument;
            $dom->formatOutput = true;

            // LIBXML_NOEMPTYTAG keeps an empty sitemap as:
            // <urlset ...></urlset>
            // instead of serializing it as <urlset .../>.
            $serialized_xml = myaio_sac_serialize_urlset_dom($dom);

            $saved = $wp_filesystem->put_contents(
                $file_path,
                $serialized_xml,
                FS_CHMOD_FILE
            );

            if ($saved === false) {
                foreach ($sitemap_items as $sitemap_item) {
                    $processed[] = [
                        'index'       => $sitemap_item['index'],
                        'sitemap_url' => $sitemap_url,
                        'url'         => $sitemap_item['url'],
                        'success'     => false,
                        'message'     => 'Failed to save sitemap file.',
                    ];
                }
                continue;
            }

            $sitemaps_processed[] = [
                'sitemap_url'    => $sitemap_url,
                'file_path'      => $file_path,
                'items_count'    => count($sitemap_items),
                'created'        => $sitemap_created,
                'repaired'       => $sitemap_repaired,
                'index_updated'  => $index_updated,
                'saved'          => true,
            ];
        }

        usort($processed, function ($a, $b) {
            return ((int) $a['index']) <=> ((int) $b['index']);
        });

        return rest_ensure_response([
            'success'            => true,
            'total'              => count($items),
            'sitemaps_processed' => $sitemaps_processed,
            'processed'          => $processed,
        ]);

    } catch (Throwable $e) {
        return new WP_REST_Response([
            'success' => false,
            'message' => $e->getMessage(),
        ], 500);
    }
}

function myaio_sac_set_url_robots_meta($url, $content) {
    $context = function_exists('myaio_sac_resolve_url_to_content_context') ? myaio_sac_resolve_url_to_content_context($url) : [];
    if (empty($context['type']) || $context['type'] === 'none') {
        $post_id = function_exists('myaio_sac_resolve_url_to_post_id') ? myaio_sac_resolve_url_to_post_id($url) : url_to_postid($url);
        $context = $post_id && function_exists('myaio_sac_make_post_content_context') ? myaio_sac_make_post_content_context($post_id) : [];
    }

    if (empty($context['type']) || $context['type'] === 'none') {
        return [
            'success' => false,
            'message' => 'No supported WordPress post/page/product/term archive found for this URL.',
        ];
    }

    $post_id = !empty($context['post_id']) ? absint($context['post_id']) : 0;

    $robots = strtolower(sanitize_text_field((string) $content));
    $robots = preg_replace('/\s+/', '', $robots); // index, follow => index,follow

    if ($robots === '') {
        return [
            'success' => false,
            'message' => 'Robots value is empty.',
        ];
    }

    $allowed_simple = [
        'index',
        'noindex',
        'follow',
        'nofollow',
        'noarchive',
        'noimageindex',
        'nosnippet',
    ];

    $allowed_advanced = [
        'max-snippet',
        'max-video-preview',
        'max-image-preview',
    ];

    $directives = [];

    foreach (explode(',', $robots) as $directive) {
        $directive = trim((string) $directive);

        if ($directive === '') {
            continue;
        }

        if (in_array($directive, $allowed_simple, true)) {
            $directives[] = $directive;
            continue;
        }

        if (strpos($directive, ':') === false) {
            continue;
        }

        [$key, $value] = array_map('trim', explode(':', $directive, 2));

        if (!in_array($key, $allowed_advanced, true) || $value === '') {
            continue;
        }

        if (in_array($key, ['max-snippet', 'max-video-preview'], true)) {
            if (preg_match('/^-?\d+$/', $value)) {
                $directives[] = $key . ':' . $value;
            }
            continue;
        }

        if ($key === 'max-image-preview' && in_array($value, ['none', 'standard', 'large'], true)) {
            $directives[] = $key . ':' . $value;
        }
    }

    $directives = array_values(array_unique($directives));

    if (empty($directives)) {
        return [
            'success' => false,
            'message' => 'No valid robots directives found.',
        ];
    }

    $robots_content = implode(',', $directives);

    myaio_sac_update_content_meta($context, '_myaio_meta_robots', $robots_content);
    myaio_sac_update_content_meta($context, '_myaio_seo_robots', $robots_content);

    // Compatibility with Rank Math. Rank Math stores robots directives as an array.
    myaio_sac_update_content_meta($context, 'rank_math_robots', $directives);

    // Compatibility with Yoast. These Yoast fields only support post meta.
    if ($post_id > 0) {
        update_post_meta(
            $post_id,
            '_yoast_wpseo_meta-robots-noindex',
            in_array('noindex', $directives, true) ? '1' : '2'
        );

        update_post_meta(
            $post_id,
            '_yoast_wpseo_meta-robots-nofollow',
            in_array('nofollow', $directives, true) ? '1' : '2'
        );

        clean_post_cache($post_id);
    }

    return [
        'success' => true,
        'post_id' => $post_id,
        'message' => 'Robots meta updated for this URL.',
        'robots'  => $robots_content,
    ];
}
/* =========================================================
 * SITEMAP CRAWLER - NO CACHE
 * ========================================================= */

function myaio_sac_dashboard_collect_all_sitemaps() {
    $starts = [
        home_url('/sitemap.xml'),
        home_url('/sitemap_index.xml'),
        home_url('/wp-sitemap.xml'),
    ];

    $checked = [];
    $queue   = [];

    foreach ($starts as $start_url) {
        $checked[] = $start_url;

        if (myaio_sac_dashboard_url_exists($start_url)) {
            $queue[] = $start_url;
            break;
        }
    }

    $visited  = [];
    $sitemaps = [];
    $urls_map = [];

    while (!empty($queue) && count($visited) < 150) {
        $sitemap_url = array_shift($queue);
        $norm_map    = myaio_sac_dashboard_normalize_url($sitemap_url);

        if (isset($visited[$norm_map])) {
            continue;
        }

        $visited[$norm_map] = true;

        $xml_response = myaio_sac_dashboard_fetch_xml($sitemap_url);

        if (empty($xml_response['xml'])) {
            $sitemaps[] = [
                'url'            => $sitemap_url,
                'final_url'      => $xml_response['final_url'] ?? $sitemap_url,
                'type'           => 'fetch_failed',
                'url_count'      => 0,
                'urls'           => [],
                'child_sitemaps' => [],
            ];
            continue;
        }

        $xml       = $xml_response['xml'];
        $final_url = $xml_response['final_url'] ?: $sitemap_url;
        $type      = myaio_sac_dashboard_parse_sitemap_type($xml);

        if ($type === 'index') {
            $children = myaio_sac_dashboard_extract_index_children($xml);

            $sitemaps[] = [
                'url'            => $sitemap_url,
                'final_url'      => $final_url,
                'type'           => 'index',
                'url_count'      => 0,
                'urls'           => [],
                'child_sitemaps' => $children,
            ];

            foreach ($children as $child_url) {
                $queue[] = $child_url;
            }

            continue;
        }

        if ($type === 'urlset') {
            $entries = myaio_sac_dashboard_extract_urlset_entries($xml, $final_url);

            foreach ($entries as $entry) {
                $norm_url = myaio_sac_dashboard_normalize_url($entry['url']);

                if ($norm_url !== '') {
                    $urls_map[$norm_url] = $entry;
                }
            }

            $sitemaps[] = [
                'url'            => $sitemap_url,
                'final_url'      => $final_url,
                'type'           => 'urlset',
                'url_count'      => count($entries),
                'urls'           => $entries,
                'child_sitemaps' => [],
            ];

            continue;
        }

        $sitemaps[] = [
            'url'            => $sitemap_url,
            'final_url'      => $final_url,
            'type'           => 'unknown',
            'url_count'      => 0,
            'urls'           => [],
            'child_sitemaps' => [],
        ];
    }

    return [
        'available' => !empty($sitemaps),
        'checked'   => $checked,
        'sitemaps'  => $sitemaps,
        'urls_map'  => $urls_map,
    ];
}

function myaio_sac_dashboard_find_root_sitemap() {
    foreach ([home_url('/sitemap.xml'), home_url('/sitemap_index.xml'), home_url('/wp-sitemap.xml')] as $url) {
        if (myaio_sac_dashboard_url_exists($url)) {
            return $url;
        }
    }
    return null;
}

function myaio_sac_dashboard_is_allowed_sitemap_url($url) {
    $site_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    $url_host  = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
    $scheme    = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
    $path      = (string) wp_parse_url($url, PHP_URL_PATH);

    return $url !== ''
        && $site_host !== ''
        && hash_equals($site_host, $url_host)
        && in_array($scheme, ['http', 'https'], true)
        && (bool) preg_match('/\.xml(?:\.gz)?$/i', $path);
}

function myaio_sac_dashboard_child_sitemap_type($url) {
    $filename = basename((string) wp_parse_url($url, PHP_URL_PATH));
    $type = preg_replace('/(?:-sitemap)?(?:-index)?\.xml(?:\.gz)?$/i', '', $filename);
    return sanitize_key((string) $type);
}

function myaio_sac_dashboard_url_exists($url) {
    $res = wp_remote_head($url, [
        'timeout'     => 5,
        'redirection' => 5,
        'sslverify'   => true,
        'headers'     => [
            'User-Agent' => 'MYAIO-Sitemap-Dashboard/1.0',
            'Accept'     => '*/*',
        ],
    ]);

    if (!is_wp_error($res)) {
        $code = (int) wp_remote_retrieve_response_code($res);

        if ($code >= 200 && $code < 400) {
            return true;
        }

        if (!in_array($code, [0, 400, 401, 403, 405], true)) {
            return false;
        }
    }

    $res = wp_remote_get($url, [
        'timeout'     => 5,
        'redirection' => 5,
        'sslverify'   => true,
        'headers'     => [
            'User-Agent' => 'MYAIO-Sitemap-Dashboard/1.0',
            'Accept'     => 'application/xml,text/xml,text/plain;q=0.9,*/*;q=0.8',
            'Range'      => 'bytes=0-4096',
        ],
    ]);

    if (is_wp_error($res)) {
        return false;
    }

    $code = (int) wp_remote_retrieve_response_code($res);

    return $code >= 200 && $code < 400;
}

function myaio_sac_dashboard_fetch_xml($url) {
    $res = wp_remote_get($url, [
        'timeout'     => 12,
        'redirection' => 5,
        'sslverify'   => true,
        'headers'     => [
            'User-Agent' => 'MYAIO-Sitemap-Dashboard/1.0',
            'Accept'     => 'application/xml,text/xml,text/plain;q=0.9,*/*;q=0.8',
        ],
    ]);

    if (is_wp_error($res)) {
        return [
            'xml'       => null,
            'final_url' => $url,
        ];
    }

    $code = (int) wp_remote_retrieve_response_code($res);

    if ($code < 200 || $code >= 400) {
        return [
            'xml'       => null,
            'final_url' => $url,
        ];
    }

    $body = (string) wp_remote_retrieve_body($res);

    if ($body === '') {
        return [
            'xml'       => null,
            'final_url' => $url,
        ];
    }

    $final_url = wp_remote_retrieve_header($res, 'x-http-redirect-url');

    if (!$final_url) {
        $final_url = $url;
    }

    $is_gz_url = (bool) preg_match('/\.gz(\?|$)/i', $url);
    $looks_gz  = strlen($body) >= 2 && ord($body[0]) === 0x1f && ord($body[1]) === 0x8b;

    if (($is_gz_url || $looks_gz) && function_exists('gzdecode')) {
        $decoded = @gzdecode($body);

        if ($decoded !== false && $decoded !== '') {
            $body = $decoded;
        }
    }

    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($body);
    libxml_clear_errors();

    return [
        'xml'       => ($xml === false ? null : $xml),
        'final_url' => $final_url,
    ];
}

function myaio_sac_dashboard_parse_sitemap_type($xml) {
    if ($xml === false || $xml === null) {
        return null;
    }

    $is_index  = $xml->xpath('/*[local-name()="sitemapindex"]');
    $is_urlset = $xml->xpath('/*[local-name()="urlset"]');

    if ($is_index && !empty($is_index)) {
        return 'index';
    }

    if ($is_urlset && !empty($is_urlset)) {
        return 'urlset';
    }

    return null;
}

function myaio_sac_dashboard_extract_index_children($xml) {
    $nodes = $xml->xpath('/*[local-name()="sitemapindex"]/*[local-name()="sitemap"]/*[local-name()="loc"]');
    $out = [];

    foreach ((array) $nodes as $node) {
        $loc = trim((string) $node);

        if ($loc !== '') {
            $out[] = $loc;
        }
    }

    return array_values(array_unique($out));
}

function myaio_sac_dashboard_extract_urlset_entries($xml, $sitemap_url) {
    $nodes = $xml->xpath('/*[local-name()="urlset"]/*[local-name()="url"]');
    $out = [];

    foreach ((array) $nodes as $node) {
        $loc = myaio_sac_dashboard_xml_child_value($node, 'loc');

        if ($loc === '') {
            continue;
        }

        $detected_page_type = myaio_sac_dashboard_identify_page_type_from_url($loc);

        if ($detected_page_type === 'exclude') {
            continue;
        }

        $out[] = [
            'url'        => $loc,
            'sitemap_url'=> $sitemap_url,
            'page_type'  => $detected_page_type,
            'lastmod'    => myaio_sac_dashboard_xml_child_value($node, 'lastmod'),
            'priority'   => myaio_sac_dashboard_xml_child_value($node, 'priority'),
            'changefreq' => myaio_sac_dashboard_xml_child_value($node, 'changefreq'),
        ];
    }

    return $out;
}

function myaio_sac_dashboard_xml_child_value($node, $name) {
    $found = $node->xpath('./*[local-name()="' . esc_attr($name) . '"]');

    if (!$found || empty($found[0])) {
        return '';
    }

    return trim((string) $found[0]);
}

/* =========================================================
 * PAGE TYPE, PRIORITY, CHANGEFREQ
 * ========================================================= */

function myaio_sac_dashboard_identify_page_type(WP_Post $post, $url) {
	$url_parts = wp_parse_url( $url );
	$path      = trim( (string) ( $url_parts['path'] ?? '' ), '/' );	
    $title = strtolower((string) get_the_title($post));
    $full  = strtolower($url . ' ' . $title . ' ' . $post->post_name);

    if ((int) get_option('page_on_front') === (int) $post->ID || $path === '') {
        return 'homepage';
    }

    if (function_exists('myaio_sac_is_woocommerce_shop_page_id') && myaio_sac_is_woocommerce_shop_page_id($post->ID)) {
        return 'page';
    }

    if (function_exists('myaio_sac_is_woocommerce_page_id') && myaio_sac_is_woocommerce_page_id($post->ID, ['cart', 'checkout', 'myaccount', 'pay', 'view_order'])) {
        return 'page';
    }

    if (preg_match('/search|thank-you|thanks|login|sign-in|wp-login|cart|checkout|account/i', $full)) {
        return 'exclude';
    }

    if ($post->post_type === 'post') {
        return 'blog_post';
    }

    if (preg_match('/service|services|solution|solutions/i', $full)) {
        return 'service_page';
    }

    if (preg_match('/product|products/i', $full)) {
        return 'product_page';
    }

    if (preg_match('/location|locations|near-me|city|area|state/i', $full)) {
        return 'location_landing_page';
    }

    if (preg_match('/category/i', $full)) {
        return 'category_page';
    }

    if (preg_match('/(^|\/)blog(\/)?$/i', '/' . $path)) {
        return 'blog_listing';
    }

    if (preg_match('/faq|faqs|frequently-asked/i', $full)) {
        return 'faq';
    }

    if (preg_match('/testimonial|testimonials|review|reviews/i', $full)) {
        return 'testimonials_reviews';
    }

    if (preg_match('/about|contact|team/i', $full)) {
        return 'about_contact_team';
    }

    if (preg_match('/tag\/|author\//i', $url)) {
        return 'tag_author_archive';
    }

    if (preg_match('/privacy|terms|policy|legal|cookie|disclaimer/i', $full)) {
        return 'legal_policy';
    }

    if (preg_match('/page\/[0-9]+/i', $url)) {
        return 'pagination';
    }

    return 'page';
}

function myaio_sac_dashboard_identify_page_type_from_url($url) {
    $url_parts = wp_parse_url( $url );
	$path      = trim( (string) ( $url_parts['path'] ?? '' ), '/' );
    $full = strtolower($url);

    if ($path === '') {
        return 'homepage';
    }

    if (function_exists('myaio_sac_url_matches_woocommerce_shop_page') && myaio_sac_url_matches_woocommerce_shop_page($url)) {
        return 'page';
    }

    if (function_exists('myaio_sac_resolve_woocommerce_url_to_post_id') && myaio_sac_resolve_woocommerce_url_to_post_id($url) > 0) {
        return 'page';
    }

    if (preg_match('/search|thank-you|thanks|login|sign-in|wp-login|cart|checkout|account/i', $full)) {
        return 'exclude';
    }

    if (preg_match('/service|services|solution|solutions/i', $full)) {
        return 'service_page';
    }

    if (preg_match('/product|products/i', $full)) {
        return 'product_page';
    }

    if (preg_match('/location|locations|near-me|city|area|state/i', $full)) {
        return 'location_landing_page';
    }

    if (preg_match('/category/i', $full)) {
        return 'category_page';
    }

    if (preg_match('/blog\/.+/i', $full)) {
        return 'blog_post';
    }

    if (preg_match('/(^|\/)blog(\/)?$/i', '/' . $path)) {
        return 'blog_listing';
    }

    if (preg_match('/faq|faqs|frequently-asked/i', $full)) {
        return 'faq';
    }

    if (preg_match('/testimonial|testimonials|review|reviews/i', $full)) {
        return 'testimonials_reviews';
    }

    if (preg_match('/about|contact|team/i', $full)) {
        return 'about_contact_team';
    }

    if (preg_match('/tag\/|author\//i', $full)) {
        return 'tag_author_archive';
    }

    if (preg_match('/privacy|terms|policy|legal|cookie|disclaimer/i', $full)) {
        return 'legal_policy';
    }

    if (preg_match('/page\/[0-9]+/i', $full)) {
        return 'pagination';
    }

    return 'page';
}

function myaio_sac_dashboard_default_priority($page_type) {
    $map = [
        'homepage'              => '1.0',
        'service_page'          => '0.9',
        'product_page'          => '0.9',
        'location_landing_page' => '0.9',
        'category_page'         => '0.8',
        'blog_post'             => '0.7',
        'blog_listing'          => '0.6',
        'faq'                   => '0.5',
        'testimonials_reviews'  => '0.5',
        'about_contact_team'    => '0.4',
        'tag_author_archive'    => '0.2',
        'legal_policy'          => '0.1',
        'pagination'            => '0.1',
    ];

    return $map[$page_type] ?? '0.4';
}

function myaio_sac_dashboard_default_changefreq($page_type, WP_Post $post) {
    if (in_array($page_type, ['homepage', 'category_page'], true)) {
        return 'weekly';
    }

    if (in_array($page_type, ['service_page', 'product_page', 'location_landing_page'], true)) {
        return 'monthly';
    }

    if ($page_type === 'blog_post') {
        $post_time = strtotime($post->post_date_gmt ?: $post->post_date);
        $days = $post_time ? floor((time() - $post_time) / DAY_IN_SECONDS) : 999;

        if ($days < 14) {
            return 'daily';
        }

        if ($days <= 60) {
            return 'weekly';
        }

        return 'monthly';
    }

    if (in_array($page_type, ['faq', 'pagination', 'tag_author_archive'], true)) {
        return 'monthly';
    }

    if ($page_type === 'legal_policy') {
        return 'yearly';
    }

    return 'monthly';
}

/* =========================================================
 * BULK UPDATE HELPERS
 * ========================================================= */

function myaio_sac_update_urlset_xml(SimpleXMLElement $xml, $url, $priority, $changefreq, $action, $sitemap_url = '') {
    $target_norm = myaio_sac_dashboard_normalize_url($url);

    if ($action === 'remove') {
        myaio_sac_add_sitemap_exclusion($url);
        myaio_sac_remove_sitemap_manual_override($url);
    } else {
        myaio_sac_remove_sitemap_exclusion($url);
        myaio_sac_save_sitemap_manual_override($url, $priority, $changefreq, $sitemap_url);
    }

    $nodes = $xml->xpath('/*[local-name()="urlset"]/*[local-name()="url"]');

    foreach ((array) $nodes as $node) {
        $loc_nodes = $node->xpath('./*[local-name()="loc"]');
        $loc = $loc_nodes ? trim((string) $loc_nodes[0]) : '';

        if (myaio_sac_dashboard_normalize_url($loc) !== $target_norm) {
            continue;
        }

        if ($action === 'remove') {
            $dom_node = dom_import_simplexml($node);

            if ($dom_node && $dom_node->parentNode) {
                $dom_node->parentNode->removeChild($dom_node);
            }

            return [
                'message' => 'URL removed from sitemap.',
            ];
        }

        myaio_sac_set_or_update_xml_child($node, 'lastmod', gmdate('c'));
        myaio_sac_set_or_update_xml_child($node, 'changefreq', $changefreq);
        myaio_sac_set_or_update_xml_child($node, 'priority', $priority);

        return [
            'message' => 'URL already existed. Sitemap entry overwritten.',
        ];
    }

    if ($action === 'remove') {
        return [
            'message' => 'URL was not found in sitemap. Exclusion saved.',
        ];
    }

    $new = $xml->addChild('url');
    $new->addChild('loc', esc_url_raw($url));
    $new->addChild('lastmod', gmdate('c'));
    $new->addChild('changefreq', $changefreq);
    $new->addChild('priority', $priority);

    return [
        'message' => 'URL added to sitemap.',
    ];
}


function myaio_sac_get_sitemap_manual_overrides() {
    $overrides = get_option('myaio_sac_sitemap_manual_overrides', []);
    return is_array($overrides) ? $overrides : [];
}

function myaio_sac_save_sitemap_manual_override($url, $priority, $changefreq, $sitemap_url = '') {
    $norm = myaio_sac_dashboard_normalize_url($url);
    if ($norm === '') {
        return;
    }

    $allowed_freq = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];
    $priority = trim((string) $priority);
    $changefreq = trim((string) $changefreq);

    if (!preg_match('/^(0(\.\d+)?|1(\.0)?)$/', $priority)) {
        $priority = '0.5';
    }
    if (!in_array($changefreq, $allowed_freq, true)) {
        $changefreq = 'monthly';
    }

    $overrides = myaio_sac_get_sitemap_manual_overrides();
    $overrides[$norm] = [
        'url'        => esc_url_raw($url),
        'sitemap_url'=> esc_url_raw($sitemap_url),
        'priority'   => $priority,
        'changefreq' => $changefreq,
        'lastmod'    => gmdate('c'),
        'updated_at' => time(),
    ];

    update_option('myaio_sac_sitemap_manual_overrides', $overrides, false);
}

function myaio_sac_remove_sitemap_manual_override($url) {
    $norm = myaio_sac_dashboard_normalize_url($url);
    if ($norm === '') {
        return;
    }

    $overrides = myaio_sac_get_sitemap_manual_overrides();
    if (isset($overrides[$norm])) {
        unset($overrides[$norm]);
        update_option('myaio_sac_sitemap_manual_overrides', $overrides, false);
    }
}

function myaio_sac_get_sitemap_exclusions() {
    $excluded = get_option('myaio_sac_sitemap_excluded_urls', []);

    if (!is_array($excluded)) {
        return [];
    }

    return $excluded;
}

function myaio_sac_add_sitemap_exclusion($url) {
    $norm = myaio_sac_dashboard_normalize_url($url);

    if ($norm === '') {
        return;
    }

    $excluded = myaio_sac_get_sitemap_exclusions();
    $excluded[$norm] = true;

    update_option('myaio_sac_sitemap_excluded_urls', $excluded, false);
}

function myaio_sac_remove_sitemap_exclusion($url) {
    $norm = myaio_sac_dashboard_normalize_url($url);

    if ($norm === '') {
        return;
    }

    $excluded = myaio_sac_get_sitemap_exclusions();

    if (isset($excluded[$norm])) {
        unset($excluded[$norm]);
        update_option('myaio_sac_sitemap_excluded_urls', $excluded, false);
    }
}

function myaio_sac_is_sitemap_excluded($url) {
    $url = trim((string) $url);

    if ($url === '') {
        return false;
    }

    $excluded = myaio_sac_get_sitemap_exclusions();

    if (empty($excluded)) {
        return false;
    }

    $norm = myaio_sac_dashboard_normalize_url($url);

    if ($norm !== '' && !empty($excluded[$norm])) {
        return true;
    }

    $target_parts = wp_parse_url($url);
    $target_host  = isset($target_parts['host']) ? strtolower(preg_replace('/^www\./i', '', (string) $target_parts['host'])) : '';
    $target_path  = isset($target_parts['path']) ? rtrim((string) $target_parts['path'], '/') : '';
    $target_query = isset($target_parts['query']) ? (string) $target_parts['query'] : '';

    if ($target_path === '') {
        $target_path = '/';
    }

    $target_no_scheme = preg_replace('#^https?://#i', '', $norm);
    $target_no_scheme = preg_replace('#^www\.#i', '', $target_no_scheme);

    foreach ($excluded as $maybe_url => $maybe_value) {
        // Normal storage is [normalized_url => true], but support legacy
        // indexed arrays too.
        $candidate = is_string($maybe_url) && trim($maybe_url) !== '' && (string) $maybe_url !== '1'
            ? $maybe_url
            : $maybe_value;

        if ($candidate === true || $candidate === false || $candidate === null) {
            continue;
        }

        $candidate = trim((string) $candidate);
        if ($candidate === '') {
            continue;
        }

        $candidate_norm = myaio_sac_dashboard_normalize_url($candidate);

        if ($candidate_norm !== '' && $candidate_norm === $norm) {
            return true;
        }

        $candidate_no_scheme = preg_replace('#^https?://#i', '', $candidate_norm);
        $candidate_no_scheme = preg_replace('#^www\.#i', '', $candidate_no_scheme);

        if ($candidate_no_scheme !== '' && $candidate_no_scheme === $target_no_scheme) {
            return true;
        }

        $candidate_parts = wp_parse_url($candidate);
        if (!is_array($candidate_parts)) {
            continue;
        }

        $candidate_host  = isset($candidate_parts['host']) ? strtolower(preg_replace('/^www\./i', '', (string) $candidate_parts['host'])) : '';
        $candidate_path  = isset($candidate_parts['path']) ? rtrim((string) $candidate_parts['path'], '/') : '';
        $candidate_query = isset($candidate_parts['query']) ? (string) $candidate_parts['query'] : '';

        if ($candidate_path === '') {
            $candidate_path = '/';
        }

        if ($candidate_host === $target_host && $candidate_path === $target_path && $candidate_query === $target_query) {
            return true;
        }
    }

    return false;
}

function myaio_sac_prune_excluded_urls_from_urlset_xml(SimpleXMLElement $xml) {
    $nodes = $xml->xpath('/*[local-name()="urlset"]/*[local-name()="url"]');

    foreach ((array) $nodes as $node) {
        $loc_nodes = $node->xpath('./*[local-name()="loc"]');
        $loc = $loc_nodes ? trim((string) $loc_nodes[0]) : '';

        if ($loc === '' || !myaio_sac_is_sitemap_excluded($loc)) {
            continue;
        }

        $dom_node = dom_import_simplexml($node);

        if ($dom_node && $dom_node->parentNode) {
            $dom_node->parentNode->removeChild($dom_node);
        }
    }
}

function myaio_sac_set_or_update_xml_child(SimpleXMLElement $node, $child_name, $value) {
    $children = $node->xpath('./*[local-name()="' . esc_attr($child_name) . '"]');

    if ($children && isset($children[0])) {
        $children[0][0] = $value;
        return;
    }

    $node->addChild($child_name, $value);
}

/**
 * Load a child URL sitemap for an update.
 *
 * Empty files and root-only URL sets are repaired only when at least one add
 * action is being processed. We intentionally do not replace arbitrary broken
 * XML because that could destroy sitemap data that needs manual recovery.
 */
function myaio_sac_load_urlset_xml_for_update($xml_string, $allow_empty_repair = false) {
    if ($xml_string === false || $xml_string === null) {
        return [
            'success' => false,
            'message' => 'The sitemap file could not be read.',
        ];
    }

    $xml_string = (string) $xml_string;

    // Remove a UTF-8 BOM, which can be introduced by some editors or uploads.
    $xml_string = preg_replace('/^\xEF\xBB\xBF/', '', $xml_string);
    $trimmed    = trim($xml_string);
    $repaired   = false;

    if ($trimmed === '') {
        if (!$allow_empty_repair) {
            return [
                'success' => false,
                'message' => 'The sitemap file is empty.',
            ];
        }

        $trimmed  = myaio_sac_empty_urlset_xml();
        $repaired = true;
    }

    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($trimmed, 'SimpleXMLElement', LIBXML_NOBLANKS | LIBXML_NOCDATA);
    $errors = libxml_get_errors();
    libxml_clear_errors();

    if ($xml === false && $allow_empty_repair && myaio_sac_is_root_only_urlset_content($trimmed)) {
        $trimmed  = myaio_sac_empty_urlset_xml();
        $repaired = true;

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($trimmed, 'SimpleXMLElement', LIBXML_NOBLANKS | LIBXML_NOCDATA);
        $errors = libxml_get_errors();
        libxml_clear_errors();
    }

    if ($xml === false) {
        $details = '';

        if (!empty($errors) && isset($errors[0]->message)) {
            $details = trim((string) $errors[0]->message);
        }

        return [
            'success' => false,
            'message' => $details !== ''
                ? 'Invalid XML sitemap: ' . $details
                : 'Invalid XML sitemap.',
        ];
    }

    if (myaio_sac_dashboard_parse_sitemap_type($xml) !== 'urlset') {
        return [
            'success' => false,
            'message' => 'Only urlset sitemap files can be updated. Sitemap index files cannot contain page URLs.',
        ];
    }

    return [
        'success'  => true,
        'xml'      => $xml,
        'repaired' => $repaired,
    ];
}

/**
 * Return a canonical empty URL sitemap with explicit opening and closing tags.
 */
function myaio_sac_empty_urlset_xml() {
    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
        . '</urlset>' . "\n";
}

/**
 * Detect only an empty/root-only urlset representation.
 *
 * Accepted examples:
 *   <urlset xmlns="..."/>
 *   <urlset xmlns="..."></urlset>
 *   <urlset xmlns="...">
 *
 * The last form is tolerated because it is a common result of manually
 * deleting all URL nodes and accidentally leaving the root unclosed.
 */
function myaio_sac_is_root_only_urlset_content($xml_string) {
    $content = trim((string) $xml_string);

    $content = preg_replace('/^<\?xml\s+[^?]*\?>\s*/i', '', $content);
    $content = trim((string) $content);

    if ($content === '') {
        return true;
    }

    return (bool) preg_match(
        '#^<urlset\b[^>]*(?:/\s*>|>\s*</urlset\s*>|>)$#is',
        $content
    );
}

/**
 * Serialize a URL sitemap without collapsing an empty root into <urlset/>.
 */
function myaio_sac_serialize_urlset_dom(DOMDocument $dom) {
    $options = defined('LIBXML_NOEMPTYTAG') ? LIBXML_NOEMPTYTAG : 0;
    $xml     = $dom->saveXML(null, $options);

    if ($xml === false || $xml === '') {
        return myaio_sac_empty_urlset_xml();
    }

    // Fallback for older libxml builds that ignore LIBXML_NOEMPTYTAG.
    $xml = preg_replace_callback(
        '#<urlset\b([^>]*)\s*/>#i',
        static function ($matches) {
            return '<urlset' . rtrim((string) $matches[1]) . '></urlset>';
        },
        $xml,
        1
    );

    return $xml;
}

/**
 * Create a missing child sitemap and make sure it is listed in /sitemap.xml.
 *
 * The child file is created first. If updating the sitemap index fails, the
 * newly-created child file is removed so sitemap.xml is never left pointing
 * at a file that this request could not finish registering.
 */
function myaio_sac_ensure_child_sitemap_exists($sitemap_url, $file_path) {
    global $wp_filesystem;

    if (!$wp_filesystem || !$file_path) {
        return [
            'success' => false,
            'message' => 'WordPress filesystem is unavailable or the sitemap path is invalid.',
        ];
    }

    $child_created = false;

    if (!$wp_filesystem->exists($file_path)) {
        $directory = dirname($file_path);

        if (!$wp_filesystem->is_dir($directory)) {
            if (!function_exists('wp_mkdir_p') || !wp_mkdir_p($directory)) {
                return [
                    'success' => false,
                    'message' => 'Unable to create the sitemap directory.',
                ];
            }
        }

        if (!$wp_filesystem->is_writable($directory)) {
            return [
                'success' => false,
                'message' => 'The sitemap directory is not writable.',
            ];
        }

        $created = $wp_filesystem->put_contents(
            $file_path,
            myaio_sac_empty_urlset_xml(),
            FS_CHMOD_FILE
        );

        if ($created === false) {
            return [
                'success' => false,
                'message' => 'Failed to create the child sitemap file.',
            ];
        }

        $child_created = true;
    }

    // Always verify sitemap.xml, even when the child file already existed.
    $index_result = myaio_sac_ensure_sitemap_index_contains_child($sitemap_url);

    if (empty($index_result['success'])) {
        if ($child_created) {
            $wp_filesystem->delete($file_path, false, 'f');
        }

        return [
            'success' => false,
            'message' => $index_result['message'] ?? 'Failed to register the child sitemap in sitemap.xml.',
        ];
    }

    return [
        'success'       => true,
        'created'       => $child_created,
        'index_updated' => !empty($index_result['updated']),
        'message'       => !empty($index_result['updated'])
            ? ($child_created
                ? 'Child sitemap created and added to sitemap.xml.'
                : 'Existing child sitemap added to sitemap.xml.')
            : ($child_created
                ? 'Child sitemap created; it was already listed in sitemap.xml.'
                : 'Child sitemap already existed and was already listed in sitemap.xml.'),
    ];
}

/**
 * Ensure that /sitemap.xml is a sitemap index containing the child sitemap.
 * If sitemap.xml does not exist, a new sitemap index is created.
 */
function myaio_sac_ensure_sitemap_index_contains_child($child_sitemap_url) {
    global $wp_filesystem;

    $index_url  = home_url('/sitemap.xml');
    $index_path = myaio_sac_sitemap_url_to_local_path($index_url);

    if (!$wp_filesystem || !$index_path) {
        return [
            'success' => false,
            'message' => 'Unable to resolve the local sitemap.xml path.',
        ];
    }

    // Do not register sitemap.xml as its own child.
    if (myaio_sac_dashboard_normalize_url($index_url) === myaio_sac_dashboard_normalize_url($child_sitemap_url)) {
        return [
            'success' => true,
            'updated' => false,
            'message' => 'The target sitemap is sitemap.xml itself.',
        ];
    }

    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->formatOutput = true;

    if ($wp_filesystem->exists($index_path)) {
        if (!$wp_filesystem->is_writable($index_path)) {
            return [
                'success' => false,
                'message' => 'sitemap.xml exists but is not writable.',
            ];
        }

        $index_xml = $wp_filesystem->get_contents($index_path);

        if ($index_xml === false || trim((string) $index_xml) === '') {
            return [
                'success' => false,
                'message' => 'sitemap.xml is empty or could not be read.',
            ];
        }

        libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($index_xml);
        libxml_clear_errors();

        if (!$loaded || !$dom->documentElement || strtolower($dom->documentElement->localName) !== 'sitemapindex') {
            return [
                'success' => false,
                'message' => 'sitemap.xml must be a valid sitemapindex before child sitemaps can be registered.',
            ];
        }
    } else {
        $directory = dirname($index_path);

        if (!$wp_filesystem->is_dir($directory)) {
            if (!function_exists('wp_mkdir_p') || !wp_mkdir_p($directory)) {
                return [
                    'success' => false,
                    'message' => 'Unable to create the sitemap.xml directory.',
                ];
            }
        }

        if (!$wp_filesystem->is_writable($directory)) {
            return [
                'success' => false,
                'message' => 'The sitemap.xml directory is not writable.',
            ];
        }

        $root = $dom->createElementNS(
            'http://www.sitemaps.org/schemas/sitemap/0.9',
            'sitemapindex'
        );
        $dom->appendChild($root);
    }

    $xpath = new DOMXPath($dom);
    $loc_nodes = $xpath->query(
        '/*[local-name()="sitemapindex"]/*[local-name()="sitemap"]/*[local-name()="loc"]'
    );

    $child_norm = myaio_sac_dashboard_normalize_url($child_sitemap_url);

    if ($loc_nodes) {
        foreach ($loc_nodes as $loc_node) {
            if (myaio_sac_dashboard_normalize_url(trim((string) $loc_node->textContent)) === $child_norm) {
                return [
                    'success' => true,
                    'updated' => false,
                    'message' => 'Child sitemap already exists in sitemap.xml.',
                ];
            }
        }
    }

    $root = $dom->documentElement;
    $namespace = $root->namespaceURI ?: 'http://www.sitemaps.org/schemas/sitemap/0.9';

    $sitemap_node = $dom->createElementNS($namespace, 'sitemap');
    $loc_node     = $dom->createElementNS($namespace, 'loc');
    $lastmod_node = $dom->createElementNS($namespace, 'lastmod');

    $loc_node->appendChild($dom->createTextNode(esc_url_raw($child_sitemap_url)));
    $lastmod_node->appendChild($dom->createTextNode(gmdate('c')));

    $sitemap_node->appendChild($loc_node);
    $sitemap_node->appendChild($lastmod_node);
    $root->appendChild($sitemap_node);

    $saved = $wp_filesystem->put_contents($index_path, $dom->saveXML(), FS_CHMOD_FILE);

    if ($saved === false) {
        return [
            'success' => false,
            'message' => 'Failed to save sitemap.xml after adding the child sitemap.',
        ];
    }

    return [
        'success' => true,
        'updated' => true,
        'message' => 'Child sitemap added to sitemap.xml.',
    ];
}

function myaio_sac_sitemap_url_to_local_path($sitemap_url) {
    $site_url = home_url('/');

    $site_parts    = wp_parse_url($site_url);
    $sitemap_parts = wp_parse_url($sitemap_url);

    if (empty($site_parts['host']) || empty($sitemap_parts['host'])) {
        return false;
    }

    if (strtolower($site_parts['host']) !== strtolower($sitemap_parts['host'])) {
        return false;
    }

    $path = rawurldecode((string) ($sitemap_parts['path'] ?? ''));

    if ($path === '') {
        return false;
    }

    // ABSPATH already points at this WordPress installation. When WordPress is
    // installed in a subdirectory (for example /swagstore), remove that same
    // home_url path before appending the sitemap path to ABSPATH.
    $site_path = trim(rawurldecode((string) ($site_parts['path'] ?? '')), '/');
    $path      = ltrim($path, '/');

    if ($site_path !== '') {
        $prefix = trailingslashit($site_path);

        if (strpos($path, $prefix) !== 0) {
            return false;
        }

        $path = substr($path, strlen($prefix));
    }

    if ($path === '' || preg_match('#(^|/)\.\.?(?:/|$)#', $path)) {
        return false;
    }

    if (!preg_match('/sitemap.*\.xml$/i', basename($path))) {
        return false;
    }

    return trailingslashit(ABSPATH) . $path;
}

/* =========================================================
 * HTTP STATUS, ROBOTS, URL NORMALIZATION
 * ========================================================= */

function myaio_sac_dashboard_http_status($url, $timeout = 8) {
    $res = wp_remote_head($url, [
        'timeout'     => $timeout,
        'redirection' => 5,
        'sslverify'   => true,
        'headers'     => [
            'User-Agent' => 'MYAIO-Sitemap-Dashboard/1.0',
        ],
    ]);

    if (is_wp_error($res)) {
        return null;
    }

    return (int) wp_remote_retrieve_response_code($res);
}

function myaio_sac_dashboard_robots($url, $timeout = 8) {
    $res = wp_remote_get($url, [
        'timeout'     => $timeout,
        'redirection' => 5,
        'sslverify'   => true,
        'headers'     => [
            'User-Agent' => 'MYAIO-Sitemap-Dashboard/1.0',
            'Accept'     => 'text/html,*/*;q=0.8',
        ],
    ]);

    if (is_wp_error($res)) {
        return '';
    }

    $html = (string) wp_remote_retrieve_body($res);

    if ($html === '') {
        return '';
    }

    $doc = new DOMDocument();

    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();

    $head = $doc->getElementsByTagName('head')->item(0);

    if (!$head) {
        return '';
    }

    $directives = [];

    foreach ($head->getElementsByTagName('meta') as $meta) {
        if (strtolower((string) $meta->getAttribute('name')) !== 'robots') {
            continue;
        }

        $content = strtolower(trim((string) $meta->getAttribute('content')));

        if ($content === '') {
            continue;
        }

        foreach (explode(',', $content) as $directive) {
            $directive = trim($directive);

            if ($directive !== '') {
                $directives[] = $directive;
            }
        }
    }

    return myaio_sac_dashboard_resolve_robots($directives);
}

function myaio_sac_dashboard_resolve_robots($directives) {
    $directives = array_values(array_unique(array_filter(array_map('trim', (array) $directives))));

    if (empty($directives)) {
        return '';
    }

    $has_noindex  = in_array('noindex', $directives, true);
    $has_index    = in_array('index', $directives, true);
    $has_nofollow = in_array('nofollow', $directives, true);
    $has_follow   = in_array('follow', $directives, true);

    $resolved = [];

    if ($has_noindex) {
        $resolved[] = 'noindex';
    } elseif ($has_index) {
        $resolved[] = 'index';
    }

    if ($has_nofollow) {
        $resolved[] = 'nofollow';
    } elseif ($has_follow) {
        $resolved[] = 'follow';
    }

    foreach ($directives as $directive) {
        if (!in_array($directive, ['index', 'noindex', 'follow', 'nofollow'], true)) {
            $resolved[] = $directive;
        }
    }

    return implode(', ', array_values(array_unique($resolved)));
}

function myaio_sac_dashboard_normalize_url($url) {
    $url = trim((string) $url);

    if ($url === '') {
        return '';
    }

    $parts = wp_parse_url($url);

    if (!is_array($parts)) {
        return rtrim($url, '/');
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
    $host   = strtolower((string) ($parts['host'] ?? ''));
    $port   = isset($parts['port']) ? ':' . $parts['port'] : '';
    $path   = (string) ($parts['path'] ?? '');
    $query  = isset($parts['query']) ? '?' . $parts['query'] : '';

    if ($path !== '/') {
        $path = rtrim($path, '/');
    }

    return $scheme . '://' . $host . $port . $path . $query;
}
