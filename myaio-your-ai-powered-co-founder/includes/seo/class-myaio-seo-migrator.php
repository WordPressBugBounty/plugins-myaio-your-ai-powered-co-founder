<?php
if (!defined('ABSPATH')) { exit; }

/**
 * SAFELY REPLACEABLE FILE
 *
 * Backward compatible with your existing class:
 * - class name unchanged: MYAIO_SEO_Migrator
 * - public methods unchanged: migrate_all($limit=0), get_report()
 *
 * Adds:
 * - sitemap settings migration (Rank Math / Yoast / AIOSEO best-effort)
 * - MYAIO sitemap server so sitemap keeps working after provider deactivation:
 *   - /sitemap.xml
 *   - /post-sitemap.xml
 *   - /post-sitemap1.xml (Yoast-style paging)
 */
class MYAIO_SEO_Migrator {

    /** Cache rendered frontend HTML so social-meta and schema migration share one request per URL. */
    private static $live_html_cache = [];

    /** Sanitize a DB identifier for safe interpolation (tables/columns). */
    private static function sanitize_db_identifier( $identifier ) {
        $identifier = (string) $identifier;
        return preg_match( '/^[A-Za-z0-9_]+$/', $identifier ) ? $identifier : '';
    }

    private static function normalize_robots_value( $value ) {
        $allowed = [
            'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex',
        ];

        $push_tokens = static function( &$tokens, $raw ) use ( $allowed ) {
            if ( ! is_scalar( $raw ) ) {
                return;
            }

            $raw = strtolower( trim( wp_strip_all_tags( (string) $raw ) ) );
            if ( $raw === '' ) {
                return;
            }

            foreach ( preg_split( '/\s*,\s*|\s+/', $raw ) as $part ) {
                $part = trim( (string) $part );
                if ( $part === '' ) {
                    continue;
                }

                if ( in_array( $part, $allowed, true ) || preg_match( '/^(?:max-snippet:-?\d+|max-image-preview:(?:none|standard|large)|max-video-preview:-?\d+|unavailable_after:.+)$/', $part ) ) {
                    $tokens[] = $part;
                }
            }
        };

        $is_truthy = static function( $raw ) {
            if ( is_bool( $raw ) ) {
                return $raw;
            }
            if ( is_int( $raw ) || is_float( $raw ) ) {
                return (int) $raw === 1;
            }
            if ( is_string( $raw ) ) {
                $raw = strtolower( trim( $raw ) );
                return in_array( $raw, [ '1', 'true', 'yes', 'on', 'default', 'inherit', 'index', 'follow', 'enabled' ], true );
            }
            return false;
        };

        $walk = null;
        $walk = static function( $item, &$tokens ) use ( &$walk, $push_tokens, $is_truthy, $allowed ) {
            $item = maybe_unserialize( $item );
            if ( is_string( $item ) ) {
                $json = json_decode( $item, true );
                if ( json_last_error() === JSON_ERROR_NONE && is_array( $json ) ) {
                    $item = $json;
                }
            }

            if ( is_array( $item ) ) {
                foreach ( $item as $k => $v ) {
                    $key = strtolower( trim( (string) $k ) );

                    if ( ! is_int( $k ) && in_array( $key, $allowed, true ) ) {
                        if ( is_array( $v ) ) {
                            $before = count( $tokens );
                            $walk( $v, $tokens );
                            if ( count( $tokens ) === $before && isset( $v['value'] ) && $is_truthy( $v['value'] ) ) {
                                $tokens[] = $key;
                            }
                        } elseif ( $is_truthy( $v ) || strtolower( trim( (string) $v ) ) === $key ) {
                            $tokens[] = $key;
                        }
                        continue;
                    }

                    $walk( $v, $tokens );
                }
                return;
            }

            $push_tokens( $tokens, $item );
        };

        $tokens = [];
        $walk( $value, $tokens );
        $tokens = array_values( array_unique( array_filter( array_map( 'trim', $tokens ) ) ) );

        if ( in_array( 'noindex', $tokens, true ) ) {
            $tokens = array_values( array_diff( $tokens, [ 'index' ] ) );
        } elseif ( in_array( 'index', $tokens, true ) && ! in_array( 'follow', $tokens, true ) && ! in_array( 'nofollow', $tokens, true ) ) {
            $tokens[] = 'follow';
        }

        if ( in_array( 'nofollow', $tokens, true ) ) {
            $tokens = array_values( array_diff( $tokens, [ 'follow' ] ) );
        } elseif ( in_array( 'follow', $tokens, true ) === false && ( in_array( 'index', $tokens, true ) || in_array( 'noindex', $tokens, true ) ) ) {
            $tokens[] = 'follow';
        }

        if ( ! in_array( 'index', $tokens, true ) && ! in_array( 'noindex', $tokens, true ) && ( in_array( 'follow', $tokens, true ) || in_array( 'nofollow', $tokens, true ) ) ) {
            array_unshift( $tokens, 'index' );
        }

        $preferred_order = [ 'noindex', 'index', 'nofollow', 'follow', 'noarchive', 'nosnippet', 'noimageindex' ];
        usort( $tokens, static function( $a, $b ) use ( $preferred_order ) {
            $pa = array_search( $a, $preferred_order, true );
            $pb = array_search( $b, $preferred_order, true );
            $pa = ( $pa === false ) ? 999 : $pa;
            $pb = ( $pb === false ) ? 999 : $pb;
            if ( $pa === $pb ) {
                return strcmp( $a, $b );
            }
            return $pa <=> $pb;
        } );

        return implode( ',', $tokens );
    }

const REPORT_OPTION = 'myaio_seo_migration_report';

    // NEW: MYAIO sitemap settings (used by the sitemap server in this file)
    const SITEMAP_OPTION = 'myaio_sitemap_settings';

    // NEW: internal flag to flush rewrite rules once after migration
    const SITEMAP_FLUSH_FLAG = 'myaio_sitemap_flush_needed';

    // Stores URL hashes that existed in the source/provider sitemap during migration.
    // These URLs are preserved even if their robots meta says noindex, because the
    // requirement is to migrate URLs already present in the old sitemap as-is.
    const LEGACY_SITEMAP_URLS_OPTION = 'myaio_legacy_sitemap_url_hashes';

    // Child sitemap types that existed in the source/provider sitemap during migration.
    // Archive types (category/tag/author) are only exported when present here or manually enabled.
    const LEGACY_SITEMAP_TYPES_OPTION = 'myaio_legacy_sitemap_types';

    /**
     * Detect + migrate SEO data into MYAIO-owned meta keys / tables.
     * ALSO migrates sitemap settings into MYAIO and enables MYAIO sitemap server.
     */
    public static function migrate_all($limit = 0) {
        global $wpdb;

        $report = [
            'detected' => [],
            'counts' => [
                'posts_scanned' => 0,
                'meta_migrated' => 0,
                'schema_pages_checked' => 0,
                'schema_pages_migrated' => 0,
                'schema_json_ld_blocks_found' => 0,
                'redirects_migrated' => 0,
                'sitemap_settings_migrated' => 0, // NEW
            ],
            'warnings' => [],
            'details' => [
                'providers_meta' => [],
                'providers_redirects' => [],
                'providers_sitemaps' => [],       // NEW
                'schema_backup' => [],            // NEW
                'sitemap_effective' => null,      // NEW
            ],
            'ran_at' => gmdate('c'),
        ];

        // 1) Detect providers by meta-key footprint.
        $providers = self::detect_providers();
        $report['detected'] = $providers;

        if (empty($providers)) {
            $report['warnings'][] = 'No known SEO plugin footprints found in postmeta (Rank Math / Yoast / AIOSEO).';
        }

        // 2) Migrate per-post meta. We scan only posts that actually have SEO meta.
        $post_ids = self::get_candidate_post_ids( $limit, $providers );
        $report['counts']['posts_scanned'] = count($post_ids);

        foreach ($post_ids as $post_id) {
            $migrated = 0;

            // Capture the source plugin's exact rendered social values before
            // writing any MYAIO metadata. These four fields are never inferred
            // from the product title, SEO title, description, or provider postmeta.
            $migrated += self::migrate_live_social_meta( $post_id, $report );

            // Rank Math
            $migrated += self::migrate_rank_math_meta($post_id, $report);

            // Yoast
            $migrated += self::migrate_yoast_meta($post_id, $report);

            // AIOSEO
            $migrated += self::migrate_aioseo_meta($post_id, $report);

            // Preserve all currently rendered JSON-LD schema blocks before the old SEO/schema plugin is removed.
            $schema_count = self::migrate_live_json_ld_schema( $post_id, $report );

            $report['counts']['meta_migrated'] += $migrated;
            $report['counts']['schema_pages_checked']++;
            $report['counts']['schema_json_ld_blocks_found'] += (int) $schema_count;
            if ( $schema_count > 0 ) {
                $report['counts']['schema_pages_migrated']++;
            }
        }

        // 3) Migrate redirects (best-effort). Only Rank Math is implemented robustly here (kept same).
        $redirects_result = 0;
        $redirects_result += self::migrate_rank_math_redirects($report);
        $redirects_result += self::migrate_aioseo_redirects($report);
        $redirects_result += self::migrate_seopress_redirects($report);
        $report['counts']['redirects_migrated'] = $redirects_result;

        // 4) NEW: Migrate sitemap settings into MYAIO + enable MYAIO sitemap server.
        $sitemap_migrated = self::migrate_sitemap_settings($providers, $report);
        $report['counts']['sitemap_settings_migrated'] = $sitemap_migrated;

        // 5) Persist report for UI + for gating uninstall.
        update_option(self::REPORT_OPTION, $report, false);

        // If sitemap settings were migrated/changed, flush rewrites once (safe; migration is not called every request).
        if ($sitemap_migrated > 0) {
            update_option(self::SITEMAP_FLUSH_FLAG, 1, false);
            // If called in admin/CLI, flush now too.
            if (function_exists('flush_rewrite_rules')) {
                flush_rewrite_rules(false);
            }
        }

    return $report;
}

/**
 * Incremental meta migration for large sites / shared hosting.
 * Processes a batch of candidate posts (by post_id) and stores progress in options.
 *
 * Options used:
 *  - myaio_seo_migration_last_id (int)
 *  - myaio_seo_migration_providers (array)
 *  - myaio_seo_migration_counts (array)
 *  - myaio_seo_migration_meta_done (int 0/1)
 */
public static function migrate_meta_batch( $batch = 200, $max_seconds = 10 ) {
    global $wpdb;

    $batch = (int) $batch;
    if ( $batch <= 0 ) { $batch = 200; }

    $max_seconds = (int) $max_seconds;
    if ( $max_seconds <= 0 ) { $max_seconds = 10; }

    $started = microtime( true );

    // Providers (detected once)
    $providers = get_option( 'myaio_seo_migration_providers' );
    if ( ! is_array( $providers ) ) {
        $providers = self::detect_providers();
        update_option( 'myaio_seo_migration_providers', $providers, false );
    }

    // Cumulative counts
    $counts = get_option( 'myaio_seo_migration_counts' );
    if ( ! is_array( $counts ) ) {
        $counts = [
            'posts_scanned' => 0,
            'meta_migrated' => 0,
            'schema_pages_checked' => 0,
            'schema_pages_migrated' => 0,
            'schema_json_ld_blocks_found' => 0,
        ];
    }

    foreach ( [ 'schema_pages_checked', 'schema_pages_migrated', 'schema_json_ld_blocks_found' ] as $myaio_schema_count_key ) {
        if ( ! isset( $counts[ $myaio_schema_count_key ] ) ) {
            $counts[ $myaio_schema_count_key ] = 0;
        }
    }

    $last_id = (int) get_option( 'myaio_seo_migration_last_id', 0 );

    // Fetch a batch of candidate post IDs greater than last_id
    $cache_key = 'myaio_migr_meta_ids_' . md5( (string) $last_id . '|' . (string) $batch );
    $ids = wp_cache_get( $cache_key, 'myaio' );

    if ( false === $ids ) {
        $include_products = in_array( 'rank_math', $providers, true );

        if ( $include_products ) {
            // Rank Math can generate product OG/Twitter tags entirely from global
            // WooCommerce templates. Such products may have no rank_math_* postmeta,
            // so include every real product in the migration candidate stream.
            $sql = $wpdb->prepare(
                "SELECT candidate_id FROM (
                    SELECT DISTINCT pm.post_id AS candidate_id
                    FROM {$wpdb->postmeta} pm
                    WHERE pm.post_id > %d
                      AND (pm.meta_key LIKE %s OR pm.meta_key LIKE %s OR pm.meta_key LIKE %s)
                    UNION
                    SELECT p.ID AS candidate_id
                    FROM {$wpdb->posts} p
                    WHERE p.ID > %d
                      AND p.post_type = %s
                      AND p.post_status NOT IN ('auto-draft', 'trash')
                ) candidates
                ORDER BY candidate_id ASC
                LIMIT %d",
                $last_id,
                'rank_math_%',
                '_yoast_wpseo_%',
                '%aioseo%',
                $last_id,
                'product',
                $batch
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT DISTINCT post_id
                 FROM {$wpdb->postmeta}
                 WHERE post_id > %d
                   AND (meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s)
                 ORDER BY post_id ASC
                 LIMIT %d",
                $last_id,
                'rank_math_%',
                '_yoast_wpseo_%',
                '%aioseo%',
                $batch
            );
        }

        $ids = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        $ids = array_map( 'intval', $ids ?: [] );
        wp_cache_set( $cache_key, $ids, 'myaio', 60 );
    } else {
        $ids = array_map( 'intval', is_array( $ids ) ? $ids : [] );
    }
$ids = array_map( 'intval', $ids ?: [] );

    if ( empty( $ids ) ) {
        update_option( 'myaio_seo_migration_meta_done', 1, false );
        return [ 'done' => true, 'processed' => 0, 'last_id' => $last_id ];
    }

    $report_stub = [
        'details' => [
            'providers_meta' => [],
            'schema_backup' => [],
        ],
        'warnings' => [],
    ];

    $processed = 0;

    foreach ( $ids as $post_id ) {
        $migrated = 0;

        // Capture exact frontend OG/Twitter values before any MYAIO values are written.
        $migrated += self::migrate_live_social_meta( $post_id, $report_stub );

        $migrated += self::migrate_rank_math_meta( $post_id, $report_stub );
        $migrated += self::migrate_yoast_meta( $post_id, $report_stub );
        $migrated += self::migrate_aioseo_meta( $post_id, $report_stub );

        // Preserve all currently rendered JSON-LD schema blocks before the old SEO/schema plugin is removed.
        $schema_count = self::migrate_live_json_ld_schema( $post_id, $report_stub );

        $counts['posts_scanned'] += 1;
        $counts['meta_migrated'] += (int) $migrated;
        $counts['schema_pages_checked'] += 1;
        $counts['schema_json_ld_blocks_found'] += (int) $schema_count;
        if ( $schema_count > 0 ) {
            $counts['schema_pages_migrated'] += 1;
        }

        $last_id = $post_id;
        $processed++;

        if ( ( microtime( true ) - $started ) >= $max_seconds ) {
            break;
        }
    }

    update_option( 'myaio_seo_migration_last_id', $last_id, false );
    update_option( 'myaio_seo_migration_counts', $counts, false );

    return [ 'done' => false, 'processed' => $processed, 'last_id' => $last_id ];
}

/**
 * Finalize incremental migration (redirects + sitemap settings + report).
 * Safe to call multiple times.
 */
public static function finalize_migration() {

    // Avoid running twice
    if ( (int) get_option( 'myaio_seo_migration_final_done', 0 ) === 1 ) {
        return;
    }

    $providers = get_option( 'myaio_seo_migration_providers' );
    if ( ! is_array( $providers ) ) {
        $providers = self::detect_providers();
    }

    $counts = get_option( 'myaio_seo_migration_counts' );
    if ( ! is_array( $counts ) ) {
        $counts = [
            'posts_scanned' => 0,
            'meta_migrated' => 0,
        ];
    }

    $report = [
        'detected' => $providers,
        'counts' => [
            'posts_scanned' => (int) ( $counts['posts_scanned'] ?? 0 ),
            'meta_migrated' => (int) ( $counts['meta_migrated'] ?? 0 ),
            'schema_pages_checked' => (int) ( $counts['schema_pages_checked'] ?? 0 ),
            'schema_pages_migrated' => (int) ( $counts['schema_pages_migrated'] ?? 0 ),
            'schema_json_ld_blocks_found' => (int) ( $counts['schema_json_ld_blocks_found'] ?? 0 ),
            'redirects_migrated' => 0,
            'sitemap_settings_migrated' => 0,
        ],
        'warnings' => [],
        'details' => [
            'providers_meta' => [],
            'providers_redirects' => [],
            'providers_sitemaps' => [],
            'schema_backup' => [],
            'sitemap_effective' => null,
        ],
        'ran_at' => gmdate( 'c' ),
    ];

    // Redirects + sitemap settings (single run)
    $redirects_result = 0;
    $redirects_result += self::migrate_rank_math_redirects( $report );
    $redirects_result += self::migrate_aioseo_redirects( $report );
    $redirects_result += self::migrate_seopress_redirects( $report );
    $report['counts']['redirects_migrated'] = $redirects_result;

    $sitemap_migrated = self::migrate_sitemap_settings( $providers, $report );
    $report['counts']['sitemap_settings_migrated'] = $sitemap_migrated;

    update_option( self::REPORT_OPTION, $report, false );

    if ( $sitemap_migrated > 0 ) {
        update_option( self::SITEMAP_FLUSH_FLAG, 1, false );
        if ( function_exists( 'flush_rewrite_rules' ) ) {
            flush_rewrite_rules( false );
        }
    }

    update_option( 'myaio_seo_migration_final_done', 1, false );
}

public static function get_report() {
        $r = get_option(self::REPORT_OPTION);
        return is_array($r) ? $r : null;
    }

    /* =========================================================
     * Provider detection (unchanged)
     * ========================================================= */
    private static function detect_providers() {
        global $wpdb;
        $found = [];

        $patterns = [
            'rank_math' => 'rank_math_%',
            'yoast'     => '_yoast_wpseo_%',
            'aioseo'    => '%aioseo%',
        ];

        foreach ($patterns as $name => $like) {
            $cnt = (int) $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                "SELECT COUNT(1) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
                $like
            ));
            if ($cnt > 0) {
                $found[] = $name;
            }
        }

        // A provider can generate metadata entirely from global templates without
        // leaving a per-post footprint. Detect active plugin constants/options too.
        if (
            ! in_array( 'rank_math', $found, true ) &&
            ( defined( 'RANK_MATH_VERSION' ) || false !== get_option( 'rank-math-options-titles', false ) || false !== get_option( 'rank_math_options_titles', false ) )
        ) {
            $found[] = 'rank_math';
        }
        if ( ! in_array( 'yoast', $found, true ) && ( defined( 'WPSEO_VERSION' ) || false !== get_option( 'wpseo_titles', false ) ) ) {
            $found[] = 'yoast';
        }
        if ( ! in_array( 'aioseo', $found, true ) && ( defined( 'AIOSEO_VERSION' ) || false !== get_option( 'aioseo_options', false ) ) ) {
            $found[] = 'aioseo';
        }

        return array_values( array_unique( $found ) );
    }

    private static function get_candidate_post_ids( $limit = 0, array $providers = [] ) {
	global $wpdb;

	$limit = ( $limit && is_numeric( $limit ) && (int) $limit > 0 ) ? (int) $limit : 0;
	$include_products = in_array( 'rank_math', $providers, true );

	if ( $include_products ) {

		if ( $limit > 0 ) {
			$sql = $wpdb->prepare(
				"SELECT candidate_id
				FROM (
					SELECT DISTINCT pm.post_id AS candidate_id
					FROM {$wpdb->postmeta} pm
					WHERE pm.meta_key LIKE %s
						OR pm.meta_key LIKE %s
						OR pm.meta_key LIKE %s

					UNION

					SELECT p.ID AS candidate_id
					FROM {$wpdb->posts} p
					WHERE p.post_type = %s
						AND p.post_status NOT IN ( 'auto-draft', 'trash' )
				) candidates
				ORDER BY candidate_id ASC
				LIMIT %d",
				'rank_math_%',
				'_yoast_wpseo_%',
				'%aioseo%',
				'product',
				$limit
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT candidate_id
				FROM (
					SELECT DISTINCT pm.post_id AS candidate_id
					FROM {$wpdb->postmeta} pm
					WHERE pm.meta_key LIKE %s
						OR pm.meta_key LIKE %s
						OR pm.meta_key LIKE %s

					UNION

					SELECT p.ID AS candidate_id
					FROM {$wpdb->posts} p
					WHERE p.post_type = %s
						AND p.post_status NOT IN ( 'auto-draft', 'trash' )
				) candidates
				ORDER BY candidate_id ASC",
				'rank_math_%',
				'_yoast_wpseo_%',
				'%aioseo%',
				'product'
			);
		}
	} else {

		if ( $limit > 0 ) {
			$sql = $wpdb->prepare(
				"SELECT DISTINCT post_id
				FROM {$wpdb->postmeta}
				WHERE meta_key LIKE %s
					OR meta_key LIKE %s
					OR meta_key LIKE %s
				ORDER BY post_id ASC
				LIMIT %d",
				'rank_math_%',
				'_yoast_wpseo_%',
				'%aioseo%',
				$limit
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT DISTINCT post_id
				FROM {$wpdb->postmeta}
				WHERE meta_key LIKE %s
					OR meta_key LIKE %s
					OR meta_key LIKE %s
				ORDER BY post_id ASC",
				'rank_math_%',
				'_yoast_wpseo_%',
				'%aioseo%'
			);
		}
	}

	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared query; direct query is required here.
	$ids = $wpdb->get_col( $sql );

	return array_map( 'intval', $ids ?: array() );
}
    /* =========================================================
     * Meta migration (kept compatible; extended with social/schema raw capture)
     * ========================================================= */

    /** Normalize a social image URL, including provider attachment-ID fields. */
    private static function normalize_social_image( $value, $attachment_id = 0 ) {
        if ( is_array( $value ) ) {
            $attachment_id = ! empty( $value['id'] ) ? absint( $value['id'] ) : absint( $attachment_id );
            $value = ! empty( $value['url'] ) ? $value['url'] : '';
        }

        if ( is_numeric( $value ) ) {
            $attachment_id = absint( $value );
            $value = '';
        }

        if ( '' === trim( (string) $value ) && $attachment_id > 0 ) {
            $value = wp_get_attachment_url( $attachment_id );
        }

        return esc_url_raw( trim( (string) $value ) );
    }

    private static function migrate_rank_math_meta($post_id, &$report) {
        $migrated = 0;

        $map = [
            'rank_math_title'         => '_myaio_seo_title',
            'rank_math_description'   => '_myaio_seo_description',
            'rank_math_canonical_url' => '_myaio_seo_canonical',
        ];

        foreach ($map as $from => $to) {
            $val = get_post_meta($post_id, $from, true);
            if ($val !== '' && $val !== null) {
                update_post_meta($post_id, $to, $val);
                // Keep legacy compatibility keys in sync
                if ($to === '_myaio_seo_description') {
                    update_post_meta($post_id, '_myaio_meta_description', $val);
                }
                $migrated++;
                $report['details']['providers_meta']['rank_math'] = true;
            }
        }

        $rm_robots = self::normalize_robots_value( get_post_meta( $post_id, 'rank_math_robots', true ) );
        if ( $rm_robots !== '' ) {
            update_post_meta( $post_id, '_myaio_seo_robots', $rm_robots );
            $migrated++;
            $report['details']['providers_meta']['rank_math'] = true;
        }

        // Schema blob (existing behavior)
        $schema = get_post_meta($post_id, 'rank_math_schema_Builder', true);
        if (!empty($schema)) {
            update_post_meta($post_id, '_myaio_seo_schema_raw', $schema);
            $migrated++;
        }

        // Social images/card can still use provider postmeta when present.
        // IMPORTANT: og:title, og:description, twitter:title and
        // twitter:description are migrated ONLY from rendered frontend HTML
        // by migrate_live_social_meta(). No title/description fallback is used.
        $rm_og_img  = self::normalize_social_image(
            get_post_meta($post_id, 'rank_math_facebook_image', true),
            get_post_meta($post_id, 'rank_math_facebook_image_id', true)
        );
        $rm_tw_img  = self::normalize_social_image(
            get_post_meta($post_id, 'rank_math_twitter_image', true),
            get_post_meta($post_id, 'rank_math_twitter_image_id', true)
        );
        $rm_tw_card = get_post_meta($post_id, 'rank_math_twitter_card_type', true);

        if ($rm_og_img  !== '' && $rm_og_img  !== null && get_post_meta($post_id, '_myaio_og_image', true) === '') { update_post_meta($post_id, '_myaio_og_image', $rm_og_img); $migrated++; }
        if ($rm_tw_img  !== '' && $rm_tw_img  !== null && get_post_meta($post_id, '_myaio_twitter_image', true) === '') { update_post_meta($post_id, '_myaio_twitter_image', $rm_tw_img); $migrated++; }
        if ($rm_tw_card !== '' && $rm_tw_card !== null && get_post_meta($post_id, '_myaio_twitter_card', true) === '') { update_post_meta($post_id, '_myaio_twitter_card', $rm_tw_card); $migrated++; }

        // Raw capture (debug/forensics)
        $social = [];
        foreach ([
            'rank_math_facebook_title','rank_math_facebook_description','rank_math_facebook_image',
            'rank_math_twitter_title','rank_math_twitter_description','rank_math_twitter_image','rank_math_twitter_card_type','rank_math_twitter_use_facebook',
        ] as $k) {
            $v = get_post_meta($post_id, $k, true);
            if ($v !== '' && $v !== null) $social[$k] = $v;
        }
        if (!empty($social)) {
            $raw_social = get_post_meta( $post_id, '_myaio_seo_social_raw', true );
            $raw_social = is_array( $raw_social ) ? $raw_social : [];
            $raw_social['rank_math'] = $social;
            update_post_meta($post_id, '_myaio_seo_social_raw', $raw_social);
            $report['details']['providers_meta']['rank_math_social'] = true;
        }

        return $migrated;
    }

    private static function migrate_yoast_meta($post_id, &$report) {
        $migrated = 0;

        $map = [
            '_yoast_wpseo_title'     => '_myaio_seo_title',
            '_yoast_wpseo_metadesc'  => '_myaio_seo_description',
            '_yoast_wpseo_canonical' => '_myaio_seo_canonical',
        ];

        foreach ($map as $from => $to) {
            $val = get_post_meta($post_id, $from, true);
            if ($val !== '' && $val !== null) {
                update_post_meta($post_id, $to, $val);
                if ($to === '_myaio_seo_description') {
                    update_post_meta($post_id, '_myaio_meta_description', $val);
                }
                $migrated++;
                $report['details']['providers_meta']['yoast'] = true;
            }
        }

        // Robots: build a full normalized robots string from all Yoast robot keys.
        // _yoast_wpseo_meta-robots-noindex: '1' = noindex, '2' = index (or empty = default index)
        // _yoast_wpseo_meta-robots-nofollow: '1' = nofollow
        // _yoast_wpseo_meta-robots-adv: comma-separated advanced directives (noarchive, nosnippet, etc.)
        $yo_noindex  = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );
        $yo_nofollow = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow', true );
        $yo_adv      = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-adv', true );

        $robots_tokens = [];

        // Index/noindex
        if ( $yo_noindex === '1' ) {
            $robots_tokens[] = 'noindex';
        } elseif ( $yo_noindex !== '' && $yo_noindex !== null ) {
            // '2' or any explicit value means index
            $robots_tokens[] = 'index';
        }

        // Follow/nofollow
        if ( $yo_nofollow === '1' ) {
            $robots_tokens[] = 'nofollow';
        } elseif ( ! empty( $robots_tokens ) ) {
            $robots_tokens[] = 'follow';
        }

        // Advanced directives (noarchive, nosnippet, noimageindex, etc.)
        $allowed_adv = [ 'noarchive', 'nosnippet', 'noimageindex', 'nopreview', 'notranslate' ];
        if ( ! empty( $yo_adv ) && is_string( $yo_adv ) ) {
            foreach ( explode( ',', $yo_adv ) as $adv ) {
                $adv = strtolower( trim( $adv ) );
                if ( $adv !== '' && $adv !== 'none' && in_array( $adv, $allowed_adv, true ) ) {
                    $robots_tokens[] = $adv;
                }
            }
        }

        if ( ! empty( $robots_tokens ) ) {
            $robots_tokens = array_values( array_unique( $robots_tokens ) );
            update_post_meta( $post_id, '_myaio_seo_robots', implode( ',', $robots_tokens ) );
            $migrated++;
            $report['details']['providers_meta']['yoast'] = true;
        }

        // Social images/card may use provider postmeta when rendered capture did not supply them.
        // The four social title/description fields are rendered-only.
        $yo_og_img  = self::normalize_social_image(
            get_post_meta($post_id, '_yoast_wpseo_opengraph-image', true),
            get_post_meta($post_id, '_yoast_wpseo_opengraph-image-id', true)
        );
        $yo_tw_img  = self::normalize_social_image(
            get_post_meta($post_id, '_yoast_wpseo_twitter-image', true),
            get_post_meta($post_id, '_yoast_wpseo_twitter-image-id', true)
        );
        $yo_tw_card = get_post_meta($post_id, '_yoast_wpseo_twitter-card', true);

        if ($yo_og_img  !== '' && $yo_og_img  !== null && get_post_meta($post_id, '_myaio_og_image', true) === '') { update_post_meta($post_id, '_myaio_og_image', $yo_og_img); $migrated++; }
        if ($yo_tw_img  !== '' && $yo_tw_img  !== null && get_post_meta($post_id, '_myaio_twitter_image', true) === '') { update_post_meta($post_id, '_myaio_twitter_image', $yo_tw_img); $migrated++; }
        if ($yo_tw_card !== '' && $yo_tw_card !== null && get_post_meta($post_id, '_myaio_twitter_card', true) === '') { update_post_meta($post_id, '_myaio_twitter_card', $yo_tw_card); $migrated++; }

        // Raw capture (debug/forensics)
        $social = [];
        foreach ([
            '_yoast_wpseo_opengraph-title',
            '_yoast_wpseo_opengraph-description',
            '_yoast_wpseo_opengraph-image',
            '_yoast_wpseo_opengraph-image-id',
            '_yoast_wpseo_twitter-title',
            '_yoast_wpseo_twitter-description',
            '_yoast_wpseo_twitter-image',
            '_yoast_wpseo_twitter-image-id',
            '_yoast_wpseo_twitter-card',
        ] as $k) {
            $v = get_post_meta($post_id, $k, true);
            if ($v !== '' && $v !== null) $social[$k] = $v;
        }
        if (!empty($social)) {
            $raw_social = get_post_meta( $post_id, '_myaio_seo_social_raw', true );
            $raw_social = is_array( $raw_social ) ? $raw_social : [];
            $raw_social['yoast'] = $social;
            update_post_meta($post_id, '_myaio_seo_social_raw', $raw_social);
            $report['details']['providers_meta']['yoast_social'] = true;
        }

        return $migrated;
    }

    private static function migrate_aioseo_meta($post_id, &$report) {
        $migrated = 0;

        $candidates = [
            '_aioseo_title'         => '_myaio_seo_title',
            '_aioseo_description'   => '_myaio_seo_description',
            '_aioseo_canonical_url' => '_myaio_seo_canonical',
        ];

        foreach ($candidates as $from => $to) {
            $val = get_post_meta($post_id, $from, true);
            if ($val !== '' && $val !== null) {
                update_post_meta($post_id, $to, $val);
                if ($to === '_myaio_seo_description') {
                    update_post_meta($post_id, '_myaio_meta_description', $val);
                }
                $migrated++;
                $report['details']['providers_meta']['aioseo'] = true;
            }
        }

        $aio_robots = self::normalize_robots_value( get_post_meta( $post_id, '_aioseo_robots', true ) );
        if ( $aio_robots !== '' ) {
            update_post_meta( $post_id, '_myaio_seo_robots', $aio_robots );
            $migrated++;
            $report['details']['providers_meta']['aioseo'] = true;
        }

        // Social images/card may use provider postmeta when rendered capture did not supply them.
        // The four social title/description fields are rendered-only.
        $aio_og_img  = self::normalize_social_image(
            get_post_meta($post_id, '_aioseo_og_image', true),
            get_post_meta($post_id, '_aioseo_og_image_id', true)
        );
        $aio_tw_img  = self::normalize_social_image(
            get_post_meta($post_id, '_aioseo_twitter_image', true),
            get_post_meta($post_id, '_aioseo_twitter_image_id', true)
        );
        $aio_tw_card = get_post_meta($post_id, '_aioseo_twitter_card', true);

        if ($aio_og_img  !== '' && $aio_og_img  !== null && get_post_meta($post_id, '_myaio_og_image', true) === '') { update_post_meta($post_id, '_myaio_og_image', $aio_og_img); $migrated++; }
        if ($aio_tw_img  !== '' && $aio_tw_img  !== null && get_post_meta($post_id, '_myaio_twitter_image', true) === '') { update_post_meta($post_id, '_myaio_twitter_image', $aio_tw_img); $migrated++; }
        if ($aio_tw_card !== '' && $aio_tw_card !== null && get_post_meta($post_id, '_myaio_twitter_card', true) === '') { update_post_meta($post_id, '_myaio_twitter_card', $aio_tw_card); $migrated++; }

        // NEW: store AIOSEO social/schema raw if present (safe)
        $social = [];
        foreach ([
            '_aioseo_og_title','_aioseo_og_description','_aioseo_og_image',
            '_aioseo_twitter_title','_aioseo_twitter_description','_aioseo_twitter_image',
            '_aioseo_social','_aioseo_social_meta',
        ] as $k) {
            $v = get_post_meta($post_id, $k, true);
            if ($v !== '' && $v !== null) $social[$k] = $v;
        }
        if (!empty($social)) {
            $raw_social = get_post_meta( $post_id, '_myaio_seo_social_raw', true );
            $raw_social = is_array( $raw_social ) ? $raw_social : [];
            $raw_social['aioseo'] = $social;
            update_post_meta($post_id, '_myaio_seo_social_raw', $raw_social);
            $report['details']['providers_meta']['aioseo_social'] = true;
        }

        $schema = [];
        foreach (['_aioseo_schema','_aioseo_schema_type','_aioseo_schema_settings'] as $k) {
            $v = get_post_meta($post_id, $k, true);
            if ($v !== '' && $v !== null) $schema[$k] = $v;
        }
        if (!empty($schema)) {
            update_post_meta($post_id, '_myaio_seo_schema_raw', ['aioseo' => $schema]);
            $migrated++;
        }

        return $migrated;
    }


    /* =========================================================
     * Live frontend metadata + JSON-LD migration
     * ========================================================= */

    /**
     * Persist the exact OG/Twitter tags rendered by the currently active SEO plugin.
     * This preserves Rank Math template expansion and WooCommerce-specific fallbacks.
     */
    private static function migrate_live_social_meta( $post_id, &$report ) {
        $post_id = absint( $post_id );
        if ( ! $post_id ) {
            return 0;
        }

        $html = self::get_live_html( $post_id );
        if ( '' === $html ) {
            return 0;
        }

        $rendered = self::extract_social_meta_from_html( $html );
        if ( empty( $rendered ) ) {
            return 0;
        }

        // These values are authoritative: only what actually exists in the
        // rendered source-plugin HTML is stored. Missing tags are not invented.
        $map = [
            'og:title'            => '_myaio_og_title',
            'og:description'      => '_myaio_og_description',
            'og:image'            => '_myaio_og_image',
            'twitter:title'       => '_myaio_twitter_title',
            'twitter:description' => '_myaio_twitter_description',
            'twitter:image'       => '_myaio_twitter_image',
            'twitter:card'        => '_myaio_twitter_card',
            'twitter:site'        => '_myaio_twitter_site',
        ];

        $migrated = 0;
        foreach ( $map as $source_key => $target_key ) {
            if ( ! isset( $rendered[ $source_key ] ) || '' === $rendered[ $source_key ] ) {
                continue;
            }

            $value = $rendered[ $source_key ];
            if ( in_array( $source_key, [ 'og:image', 'twitter:image' ], true ) ) {
                $value = self::normalize_social_image( $value );
            } else {
                $value = sanitize_text_field( wp_strip_all_tags( $value ) );
            }

            if ( '' === $value ) {
                continue;
            }

            if ( (string) get_post_meta( $post_id, $target_key, true ) !== (string) $value ) {
                update_post_meta( $post_id, $target_key, $value );
                $migrated++;
            }
        }

        $raw = get_post_meta( $post_id, '_myaio_seo_social_raw', true );
        $raw = is_array( $raw ) ? $raw : [];
        $raw['rendered_frontend'] = $rendered;
        update_post_meta( $post_id, '_myaio_seo_social_raw', $raw );

        if ( isset( $report['details']['providers_meta'] ) ) {
            $report['details']['providers_meta']['rendered_social'] = true;
        }

        return $migrated;
    }

    /** Fetch frontend HTML once per post during the current migration request. */
    private static function get_live_html( $post_id ) {
        $post_id = absint( $post_id );
        if ( ! $post_id ) {
            return '';
        }

        if ( array_key_exists( $post_id, self::$live_html_cache ) ) {
            return (string) self::$live_html_cache[ $post_id ];
        }

        $url = get_permalink( $post_id );
        if ( ! $url ) {
            self::$live_html_cache[ $post_id ] = '';
            return '';
        }

        // Use a short-lived signed header so MYAIO continuity does not rewrite
        // the source plugin's tags during this internal frontend request.
        $capture_token = wp_generate_password( 32, false, false );
        set_transient( 'myaio_source_capture_' . $capture_token, 1, 120 );

        // A unique query argument and no-cache headers prevent a CDN/page cache
        // from returning an already-rewritten MYAIO response.
        $capture_url = add_query_arg( '_myaio_source_capture', rawurlencode( $capture_token ), $url );
        $response = wp_remote_get(
            $capture_url,
            [
                'timeout'     => 20,
                'redirection' => 5,
                'user-agent'  => 'MYAIO SEO Migrator/' . ( defined( 'MYAIO_SAC_VERSION' ) ? MYAIO_SAC_VERSION : '1.0' ),
                'headers'     => [
                    'X-MYAIO-Source-Capture' => $capture_token,
                    'Cache-Control'          => 'no-cache, no-store, max-age=0',
                    'Pragma'                 => 'no-cache',
                ],
            ]
        );
        delete_transient( 'myaio_source_capture_' . $capture_token );

        if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) >= 400 ) {
            self::$live_html_cache[ $post_id ] = '';
            return '';
        }

        $html = (string) wp_remote_retrieve_body( $response );
        self::$live_html_cache[ $post_id ] = trim( $html ) !== '' ? $html : '';
        return (string) self::$live_html_cache[ $post_id ];
    }

    /** Extract supported social meta tags, preserving the first rendered value. */
    private static function extract_social_meta_from_html( $html ) {
        $wanted = [
            'og:title', 'og:description', 'og:image',
            'twitter:title', 'twitter:description', 'twitter:image',
            'twitter:card', 'twitter:site',
        ];
        $out = [];

        if ( ! preg_match_all( '/<meta\b[^>]*>/i', (string) $html, $tags ) ) {
            return $out;
        }

        foreach ( $tags[0] as $tag ) {
            $attrs = [];
            preg_match_all(
                '/([:\w-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i',
                $tag,
                $matches,
                PREG_SET_ORDER
            );

            foreach ( $matches as $match ) {
                $name = strtolower( (string) $match[1] );
                $value = '';
                if ( isset( $match[2] ) && $match[2] !== '' ) {
                    $value = $match[2];
                } elseif ( isset( $match[3] ) && $match[3] !== '' ) {
                    $value = $match[3];
                } elseif ( isset( $match[4] ) ) {
                    $value = $match[4];
                }
                $attrs[ $name ] = html_entity_decode( $value, ENT_QUOTES, get_bloginfo( 'charset' ) );
            }

            $key = '';
            if ( ! empty( $attrs['property'] ) ) {
                $key = strtolower( trim( $attrs['property'] ) );
            } elseif ( ! empty( $attrs['name'] ) ) {
                $key = strtolower( trim( $attrs['name'] ) );
            }

            if ( ! in_array( $key, $wanted, true ) || isset( $out[ $key ] ) ) {
                continue;
            }

            $content = isset( $attrs['content'] ) ? trim( (string) $attrs['content'] ) : '';
            if ( '' !== $content ) {
                $out[ $key ] = $content;
            }
        }

        return $out;
    }

    /**
     * Preserve all currently rendered JSON-LD schemas for a post/page.
     *
     * Important:
     * - This stores each schema block separately.
     * - It does NOT merge schemas into @graph.
     * - It removes plugin-specific script tag attributes by storing only JSON content.
     * - Frontend output should print each stored array item as its own script tag.
     */
    private static function migrate_live_json_ld_schema( $post_id, &$report ) {
        $post_id = absint( $post_id );
        if ( ! $post_id ) {
            return 0;
        }

        $schemas = self::extract_live_json_ld_schemas( $post_id );
        if ( empty( $schemas ) ) {
            return 0;
        }

        $schemas = self::dedupe_json_ld_schemas( $schemas );
        if ( empty( $schemas ) ) {
            return 0;
        }

        $existing_schemas = self::get_existing_myaio_custom_schemas( $post_id );
        $merged_schemas   = self::dedupe_json_ld_schemas( array_merge( $existing_schemas, $schemas ) );
        $new_schemas      = array_slice( $merged_schemas, count( self::dedupe_json_ld_schemas( $existing_schemas ) ) );

        // If this page already has the same MYAIO schema saved, do not import it again.
        if ( empty( $new_schemas ) || count( $merged_schemas ) === count( self::dedupe_json_ld_schemas( $existing_schemas ) ) ) {
            return 0;
        }

        $backup = [
            'post_id'      => $post_id,
            'post_type'    => get_post_type( $post_id ),
            'post_title'   => get_the_title( $post_id ),
            'url'          => get_permalink( $post_id ),
            'source'       => 'live_json_ld_scripts',
            'schema_count' => count( $new_schemas ),
            'schemas'      => $new_schemas,
            'backed_up_at' => gmdate( 'c' ),
        ];

        update_post_meta( $post_id, '_myaio_schema_backup', $backup );

        // Store all unique schemas as one JSON array. Frontend output prints this as one clean script tag.
        update_post_meta(
            $post_id,
            '_myaio_custom_schema',
            wp_slash( wp_json_encode( $merged_schemas, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) )
        );

        // Keep your existing compatibility/debug key updated too.
        update_post_meta( $post_id, '_myaio_seo_schema_raw', $backup );

        if ( isset( $report['details'] ) ) {
            if ( ! isset( $report['details']['schema_backup'] ) || ! is_array( $report['details']['schema_backup'] ) ) {
                $report['details']['schema_backup'] = [];
            }
            $report['details']['schema_backup']['live_json_ld_scripts'] = true;
        }

        return count( $schemas );
    }

    /**
     * Extract all <script type="application/ld+json"> blocks from the rendered page.
     * Full-page scan is intentional because some builders/plugins print JSON-LD outside <head>.
     */
    private static function extract_live_json_ld_schemas( $post_id ) {
        $html = self::get_live_html( $post_id );
        if ( '' === $html ) {
            return [];
        }

        preg_match_all(
            '/<script\b[^>]*type\s*=\s*["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is',
            $html,
            $matches
        );

        if ( empty( $matches[1] ) ) {
            return [];
        }

        $schemas = [];

        foreach ( $matches[1] as $json ) {
            $json = trim( html_entity_decode( $json, ENT_QUOTES, get_bloginfo( 'charset' ) ) );

            if ( '' === $json ) {
                continue;
            }

            $decoded = json_decode( $json, true );

            if ( JSON_ERROR_NONE !== json_last_error() || empty( $decoded ) ) {
                continue;
            }

            $schemas[] = $decoded;
        }

        return $schemas;
    }

    private static function dedupe_json_ld_schemas( array $schemas ) {
        $seen = [];
        $out  = [];

        foreach ( $schemas as $schema ) {
            if ( empty( $schema ) || ! is_array( $schema ) ) {
                continue;
            }

            $normalized_schema = self::normalize_json_ld_for_compare( $schema );
            $normalized        = wp_json_encode( $normalized_schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            $hash              = md5( (string) $normalized );

            if ( isset( $seen[ $hash ] ) ) {
                continue;
            }

            $seen[ $hash ] = true;
            $out[]         = $schema;
        }

        return $out;
    }

    private static function get_existing_myaio_custom_schemas( $post_id ) {
        $schema_json = get_post_meta( $post_id, '_myaio_custom_schema', true );
        if ( empty( $schema_json ) || ! is_string( $schema_json ) ) {
            return [];
        }

        $decoded = json_decode( $schema_json, true );
        if ( JSON_ERROR_NONE !== json_last_error() || empty( $decoded ) || ! is_array( $decoded ) ) {
            return [];
        }

        return self::is_list_array( $decoded ) ? $decoded : [ $decoded ];
    }

    private static function normalize_json_ld_for_compare( $value ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }

        foreach ( $value as $key => $child ) {
            $value[ $key ] = self::normalize_json_ld_for_compare( $child );
        }

        if ( ! self::is_list_array( $value ) ) {
            ksort( $value );
        }

        return $value;
    }

    /**
     * Optional frontend output helper.
     * Use this if your schema-markup.php does not already output _myaio_custom_schema.
     */
    public static function output_migrated_schema() {
        if ( is_admin() ) {
            return;
        }

        $post_id = function_exists( 'myaio_sac_get_current_content_post_id' )
            ? myaio_sac_get_current_content_post_id( true )
            : ( is_singular() ? (int) get_queried_object_id() : 0 );
        if ( ! $post_id ) {
            return;
        }

        $schema_json = get_post_meta( $post_id, '_myaio_custom_schema', true );
        if ( empty( $schema_json ) || ! is_string( $schema_json ) ) {
            return;
        }

        $decoded = json_decode( $schema_json, true );
        if ( JSON_ERROR_NONE !== json_last_error() || empty( $decoded ) ) {
            return;
        }

        echo "\n<script type=\"application/ld+json\">\n";
        echo wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
        echo "\n</script>\n";
    }

    private static function is_list_array( array $array ) {
		$i = 0;

		foreach ( $array as $key => $_value ) {
			if ( $key !== $i ) {
				return false;
			}
			$i++;
		}

		return true;
	}

    /* =========================================================
     * Redirect migration (unchanged)
     * ========================================================= */
    private static function migrate_rank_math_redirects(&$report) {
        global $wpdb;

        $table = $wpdb->prefix . 'rank_math_redirections';
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ( $exists !== $table ) {
            $report['warnings'][] = 'Rank Math redirects table not found; redirect migration skipped.';
            return 0;
        }

        // Create our redirects table.
        $dest = $wpdb->prefix . 'myaio_redirects';
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $sql = "CREATE TABLE IF NOT EXISTS {$dest} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            from_url TEXT NOT NULL,
            to_url TEXT NULL,
            http_code SMALLINT NOT NULL DEFAULT 301,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            is_regex TINYINT(1) NOT NULL DEFAULT 0,
            match_query TINYINT(1) NOT NULL DEFAULT 0,
            regex_flags VARCHAR(32) NULL,
            source VARCHAR(32) NOT NULL DEFAULT 'rank_math',
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            PRIMARY KEY  (id)
        ) {$charset};";
        dbDelta( $sql );

        // Pull active redirects from Rank Math (fixed table name; prepared).
        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}rank_math_redirections WHERE status = %s",
                'active'
            ),
            ARRAY_A
        );
        if ( empty( $rows ) ) {
            $report['warnings'][] = 'Rank Math redirects table exists but contains no active redirects.';
            return 0;
        }

        $inserted = 0;
        foreach ($rows as $row) {
            $from = isset($row['sources']) ? maybe_unserialize($row['sources']) : null;
            $to = isset($row['url_to']) ? $row['url_to'] : '';
            $code = isset($row['header_code']) ? (int)$row['header_code'] : 301;

            // Detect regex / query behavior (best-effort).
            $is_regex = 0;
            $match_query = 0;
            $regex_flags = '';
            if (is_array($from) && !empty($from[0])) {
                if (!empty($from[0]['comparison']) && strtolower((string)$from[0]['comparison']) === 'regex') {
                    $is_regex = 1;
                }
                if (isset($from[0]['ignore']) && strtolower((string)$from[0]['ignore']) === 'case') {
                    $regex_flags = 'i';
                }
                // Some versions store query matching rules.
                if (isset($from[0]['query']) && strtolower((string)$from[0]['query']) === 'exact') {
                    $match_query = 1;
                }
            }


            // Rank Math can store multiple sources; normalize to first.
            // Rank Math can store multiple sources; normalize to first.
$from_url = '';
if ( is_array( $from ) && ! empty( $from[0]['pattern'] ) ) {
	$from_url = $from[0]['pattern'];
} elseif ( is_string( $from ) ) {
	$from_url = $from;
}

$from_url = trim( (string) $from_url );
$to       = trim( (string) $to );
$code     = (int) $code;

if ( $from_url === '' ) {
	continue;
}

// Allow empty destination only for 410 and 451.
if ( ! in_array( $code, [ 301, 302, 307, 308, 410, 451 ], true ) ) {
	$code = 301;
}

if ( in_array( $code, [ 410, 451 ], true ) ) {
	$to = '';
} elseif ( $to === '' ) {
	continue;
}

// Normalize source to path-only format for MYAIO runtime matching.
// Examples:
// https://example.com/contact-us/ -> /contact-us/
// contact-us/                    -> /contact-us/
// /contact-us/                   -> /contact-us/
if ( preg_match( '~^https?://~i', $from_url ) ) {
	$parts = wp_parse_url( $from_url );
	$path  = isset( $parts['path'] ) ? $parts['path'] : '/';
	$query = isset( $parts['query'] ) ? $parts['query'] : '';

	if ( $path === '' || $path === null ) {
		$path = '/';
	}

	if ( $path[0] !== '/' ) {
		$path = '/' . $path;
	}

	$from_url = $query !== '' ? $path . '?' . $query : $path;
} else {
	if ( $from_url[0] !== '/' ) {
		$from_url = '/' . $from_url;
	}
}
// Skip duplicate redirect if same source/destination/settings already exist.
$dest = esc_sql( $dest );

$http_code = $code;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
$existing_id = $wpdb->get_var(
	$wpdb->prepare(
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		"SELECT id FROM {$dest} WHERE from_url = %s AND to_url = %s AND http_code = %d AND is_regex = %d AND match_query = %d AND source = %s LIMIT 1",
		$from_url,
		$to,
		$http_code,
		$is_regex,
		$match_query,
		'rank_math'
	)
);

if ( $existing_id ) {
    continue;
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
$wpdb->insert(
    $dest,
    [
        'from_url'     => $from_url,
        'to_url'       => $to,
        'http_code'    => $code,
        'is_active'    => 1,
        'is_regex'     => $is_regex,
        'match_query'  => $match_query,
        'regex_flags'  => $regex_flags,
        'source'       => 'rank_math',
        'created_at'   => current_time( 'mysql' ),
        'updated_at'   => current_time( 'mysql' ),
    ],
    [ '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ]
);
$inserted++;
        }

        $report['details']['providers_redirects']['rank_math'] = true;
        return $inserted;
    }

    
    /**
     * Best-effort: migrate AIOSEO redirects (if Redirects addon is present).
     * Stores into {$wpdb->prefix}myaio_redirects so MU-loader can keep applying them.
     */
    private static function migrate_aioseo_redirects(&$report) {
        global $wpdb;

        // AIOSEO redirects table name varies by addon/version.
        // Keep this whitelist small & safe; if none exist we just skip.
        $possible = [
            $wpdb->prefix . 'aioseo_redirects',
            $wpdb->prefix . 'aioseo_redirections',
            $wpdb->prefix . 'aioseo_redirects_301',
        ];

        $table = '';
        foreach ( $possible as $t ) {
            $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            if ( $exists === $t ) {
                $table = $t;
                break;
            }
        }

        if ( '' === $table ) {
            return 0;
        }

        $dest = $wpdb->prefix . 'myaio_redirects';
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $sql = "CREATE TABLE IF NOT EXISTS {$dest} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            from_url TEXT NOT NULL,
            to_url TEXT NULL,
            http_code SMALLINT NOT NULL DEFAULT 301,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            is_regex TINYINT(1) NOT NULL DEFAULT 0,
            match_query TINYINT(1) NOT NULL DEFAULT 0,
            regex_flags VARCHAR(32) NULL,
            source VARCHAR(32) NOT NULL DEFAULT 'aioseo',
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            PRIMARY KEY  (id)
        ) {$charset};";
        dbDelta( $sql );

        // Inspect columns and map best-effort.
        if ( $table === $wpdb->prefix . 'aioseo_redirects' ) {
            $cols = $wpdb->get_col( "DESC {$wpdb->prefix}aioseo_redirects", 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        } elseif ( $table === $wpdb->prefix . 'aioseo_redirections' ) {
            $cols = $wpdb->get_col( "DESC {$wpdb->prefix}aioseo_redirections", 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        } else {
            $cols = $wpdb->get_col( "DESC {$wpdb->prefix}aioseo_redirects_301", 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        }
        if ( empty( $cols ) ) {
            return 0;
        }

        $from_col = null;
        $to_col = null;
        $code_col = null;
        $active_col = null;
        $regex_col = null;

        foreach ( $cols as $c ) {
            $lc = strtolower( (string) $c );
            if ( ! $from_col && in_array( $lc, [ 'source_url', 'source', 'from_url', 'from', 'old_url', 'url_from' ], true ) ) {
                $from_col = $c;
            }
            if ( ! $to_col && in_array( $lc, [ 'target_url', 'target', 'to_url', 'to', 'new_url', 'url_to', 'destination_url' ], true ) ) {
                $to_col = $c;
            }
            if ( ! $code_col && in_array( $lc, [ 'type', 'http_code', 'status_code', 'code', 'header_code' ], true ) ) {
                $code_col = $c;
            }
            if ( ! $active_col && in_array( $lc, [ 'enabled', 'is_enabled', 'active', 'is_active', 'status' ], true ) ) {
                $active_col = $c;
            }
            if ( ! $regex_col && in_array( $lc, [ 'is_regex', 'regex' ], true ) ) {
                $regex_col = $c;
            }
        }

        if ( ! $from_col || ! $to_col ) {
            $report['warnings'][] = 'AIOSEO redirects table detected but column mapping failed; migration skipped.';
            return 0;
        }

        // Pull rows (no dynamic WHERE; filter in PHP to keep queries safe for PCP).
        if ( $table === $wpdb->prefix . 'aioseo_redirects' ) {
            $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}aioseo_redirects", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        } elseif ( $table === $wpdb->prefix . 'aioseo_redirections' ) {
            $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}aioseo_redirections", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        } else {
            $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}aioseo_redirects_301", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        }
        if ( empty( $rows ) ) {
            return 0;
        }

        if ( $active_col ) {
            $allowed_active = [ 1, '1', 'enabled', 'active', true, 'true' ];
            $rows = array_values( array_filter( $rows, function( $r ) use ( $active_col, $allowed_active ) {
                $v = isset( $r[ $active_col ] ) ? $r[ $active_col ] : null;
                return in_array( $v, $allowed_active, true );
            } ) );
            if ( empty( $rows ) ) {
                return 0;
            }
        }

        $inserted = 0;
        foreach ( $rows as $row ) {
            $from = isset( $row[ $from_col ] ) ? (string) $row[ $from_col ] : '';
            $to   = isset( $row[ $to_col ] ) ? (string) $row[ $to_col ] : '';
            if ( '' === $from || '' === $to ) {
                continue;
            }

            $code = 301;
            if ( $code_col && isset( $row[ $code_col ] ) ) {
                $v = $row[ $code_col ];
                if ( is_numeric( $v ) ) {
                    $code = (int) $v;
                } elseif ( is_string( $v ) && preg_match( '/\d{3}/', $v, $m ) ) {
                    $code = (int) $m[0];
                }
            }

            $is_regex = 0;
            if ( $regex_col && isset( $row[ $regex_col ] ) ) {
                $is_regex = (int) ( (string) $row[ $regex_col ] === '1' || (string) $row[ $regex_col ] === 'true' );
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $wpdb->insert(
                $dest,
                [
                    'from_url'     => $from,
                    'to_url'       => $to,
                    'http_code'    => $code,
                    'is_active'    => 1,
                    'is_regex'     => $is_regex,
                    'match_query'  => 0,
                    'regex_flags'  => null,
                    'source'       => 'aioseo',
                    'created_at'   => current_time( 'mysql', 1 ),
                    'updated_at'   => current_time( 'mysql', 1 ),
                ],
                [ '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s' ]
            );
            $inserted++;
        }

        return $inserted;
    }

private static function migrate_seopress_redirects(&$report) {
        global $wpdb;

        $possible = [
            $wpdb->prefix . 'seopress_redirections',
            $wpdb->prefix . 'seopress_redirects',
        ];

        $table = '';
        foreach ( $possible as $t ) {
            $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            if ( $exists === $t ) {
                $table = $t;
                break;
            }
        }

        if ( '' === $table ) {
            return 0;
        }

        $dest = $wpdb->prefix . 'myaio_redirects';
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $sql = "CREATE TABLE IF NOT EXISTS {$dest} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            from_url TEXT NOT NULL,
            to_url TEXT NULL,
            http_code SMALLINT NOT NULL DEFAULT 301,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            is_regex TINYINT(1) NOT NULL DEFAULT 0,
            match_query TINYINT(1) NOT NULL DEFAULT 0,
            regex_flags VARCHAR(32) NULL,
            source VARCHAR(32) NOT NULL DEFAULT 'seopress',
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            PRIMARY KEY  (id)
        ) {$charset};";
        dbDelta( $sql );

        if ( $table === $wpdb->prefix . 'seopress_redirections' ) {
            $cols = $wpdb->get_col( "DESC {$wpdb->prefix}seopress_redirections", 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        } else {
            $cols = $wpdb->get_col( "DESC {$wpdb->prefix}seopress_redirects", 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        }
        if ( empty( $cols ) ) {
            return 0;
        }

        $from_col = null;
        $to_col = null;
        $code_col = null;
        $active_col = null;

        foreach ( $cols as $c ) {
            $lc = strtolower( (string) $c );
            if ( ! $from_col && in_array( $lc, [ 'source', 'source_url', 'from_url', 'from', 'old_url', 'url_from' ], true ) ) {
                $from_col = $c;
            }
            if ( ! $to_col && in_array( $lc, [ 'target', 'target_url', 'to_url', 'to', 'new_url', 'url_to', 'destination' ], true ) ) {
                $to_col = $c;
            }
            if ( ! $code_col && in_array( $lc, [ 'type', 'http_code', 'status_code', 'code', 'header_code' ], true ) ) {
                $code_col = $c;
            }
            if ( ! $active_col && in_array( $lc, [ 'enabled', 'is_enabled', 'active', 'is_active', 'status' ], true ) ) {
                $active_col = $c;
            }
        }

        if ( ! $from_col || ! $to_col ) {
            return 0;
        }

        if ( $table === $wpdb->prefix . 'seopress_redirections' ) {
            $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}seopress_redirections", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        } else {
            $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}seopress_redirects", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        }
        if ( empty( $rows ) ) {
            return 0;
        }

        if ( $active_col ) {
            $allowed_active = [ 1, '1', 'enabled', 'active', true, 'true' ];
            $rows = array_values( array_filter( $rows, function( $r ) use ( $active_col, $allowed_active ) {
                $v = isset( $r[ $active_col ] ) ? $r[ $active_col ] : null;
                return in_array( $v, $allowed_active, true );
            } ) );
            if ( empty( $rows ) ) {
                return 0;
            }
        }

        $inserted = 0;
        foreach ( $rows as $row ) {
            $from = isset( $row[ $from_col ] ) ? (string) $row[ $from_col ] : '';
            $to   = isset( $row[ $to_col ] ) ? (string) $row[ $to_col ] : '';
            if ( '' === $from || '' === $to ) {
                continue;
            }

            $code = 301;
            if ( $code_col && isset( $row[ $code_col ] ) ) {
                $v = $row[ $code_col ];
                if ( is_numeric( $v ) ) {
                    $code = (int) $v;
                } elseif ( is_string( $v ) && preg_match( '/\d{3}/', $v, $m ) ) {
                    $code = (int) $m[0];
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $wpdb->insert(
                $dest,
                [
                    'from_url'     => $from,
                    'to_url'       => $to,
                    'http_code'    => $code,
                    'is_active'    => 1,
                    'is_regex'     => 0,
                    'match_query'  => 0,
                    'regex_flags'  => null,
                    'source'       => 'seopress',
                    'created_at'   => current_time( 'mysql', 1 ),
                    'updated_at'   => current_time( 'mysql', 1 ),
                ],
                [ '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s' ]
            );
            $inserted++;
        }

        return $inserted;
    }

private static function migrate_sitemap_settings($providers, &$report) {
        // We store “effective” sitemap settings in MYAIO option that our sitemap server uses.
        $existing = get_option(self::SITEMAP_OPTION, []);
        if (!is_array($existing)) $existing = [];

        // Do not overwrite an already configured MYAIO sitemap unless it looks empty.
        $already_configured = isset($existing['configured']) && $existing['configured'] === true;

        // Determine provider priority (you can change this order):
        $source = null;
        if (in_array('rank_math', $providers, true)) $source = 'rank_math';
        elseif (in_array('yoast', $providers, true)) $source = 'yoast';
        elseif (in_array('aioseo', $providers, true)) $source = 'aioseo';

        // If no source found, still ensure MYAIO sitemap is enabled with sane defaults (so sitemap continues).
        $settings = [
            'enabled' => true,
            'configured' => true,
            'provider_source' => $source ?: 'myaio_default',
            'max_urls_per_sitemap' => 2000, // safe paging size; supports Yoast-like page numbering
            'include_lastmod' => true,
            'include_post_types' => self::default_public_post_types(),
            'include_taxonomies' => [],
            'exclude_post_ids' => [],
            'raw_provider_sitemap_options' => [],
            // Root sitemap is served directly at /sitemap.xml. No redirects are used.
            'root_sitemap_redirect' => false,
            'root_sitemap_target' => 'sitemap.xml',
            'migrated_at' => gmdate('c'),
        ];

        // Keep existing if configured (don’t break a running site)
        if ($already_configured) {
            $report['details']['sitemap_effective'] = $existing;
            return 0;
        }

        // Rank Math sitemap settings
        if ($source === 'rank_math') {
            $rm = get_option('rank-math-options-sitemap', null);
            if (is_array($rm)) {
                $settings['raw_provider_sitemap_options']['rank_math']['rank-math-options-sitemap'] = $rm;
                $report['details']['providers_sitemaps']['rank_math'] = true;

                // Best-effort keys (vary by version)
                if (isset($rm['sitemap_enable'])) {
                    $settings['enabled'] = (bool) $rm['sitemap_enable'];
                }

                // Exclude posts list (best-effort)
                foreach (['sitemap_exclude_posts', 'exclude_posts', 'sitemap_exclude_post_ids'] as $k) {
                    if (!empty($rm[$k])) {
                        $settings['exclude_post_ids'] = self::parse_id_list($rm[$k]);
                        break;
                    }
                }

                // Include post types (best-effort)
                $pts = [];
                foreach (['post_types', 'pt_sitemap', 'sitemap_post_types'] as $k) {
                    if (!empty($rm[$k]) && is_array($rm[$k])) {
                        foreach ($rm[$k] as $pt => $flag) {
                            if ($flag) $pts[] = (string)$pt;
                        }
                        break;
                    }
                }
                if (!empty($pts)) {
                    $settings['include_post_types'] = self::filter_allowed_sitemap_post_types( array_values( array_unique( array_filter( $pts ) ) ) );
                }
            }
        }

        // Yoast sitemap settings
        if ($source === 'yoast') {
            $yx = get_option('wpseo_xml', null);
            if (is_array($yx)) {
                $settings['raw_provider_sitemap_options']['yoast']['wpseo_xml'] = $yx;
                $report['details']['providers_sitemaps']['yoast'] = true;

                foreach (['enablexmlsitemap', 'enable_xml_sitemap'] as $k) {
                    if (isset($yx[$k])) {
                        $settings['enabled'] = (bool) $yx[$k];
                        break;
                    }
                }
                // Yoast mostly controls exclusions via noindex meta (already migrated),
                // so we keep include_post_types as all public post types by default.
            }
        }

        // AIOSEO sitemap settings (best-effort nested)
        if ($source === 'aioseo') {
            $ao = get_option('aioseo_options', null);
            if (is_array($ao)) {
                $settings['raw_provider_sitemap_options']['aioseo']['aioseo_options'] = $ao;
                $report['details']['providers_sitemaps']['aioseo'] = true;

                $enabled = self::deep_get($ao, ['sitemap','general','enable']);
                if ($enabled !== null) $settings['enabled'] = (bool) $enabled;

                $pts = self::deep_get($ao, ['sitemap','postTypes']);
                if (is_array($pts)) {
                    $settings['include_post_types'] = self::filter_allowed_sitemap_post_types( array_values( array_keys( array_filter( $pts ) ) ) );
                }
            }
        }

        $settings['include_post_types'] = self::filter_allowed_sitemap_post_types( array_values( array_unique( array_merge( self::allowed_sitemap_post_types(), $settings['include_post_types'] ?? [] ) ) ) );
        $settings['include_taxonomies'] = self::filter_allowed_sitemap_taxonomies( $settings['include_taxonomies'] ?? [] );

        // Preserve the provider sitemap membership before MYAIO takes over the XML endpoints.
        // This lets us keep URLs that were already in the old sitemap, even when robots meta
        // says noindex, while still adding indexable WP URLs that were missing from the old sitemap.
        $legacy_urls  = self::collect_legacy_sitemap_urls();
        $legacy_types = self::collect_legacy_sitemap_types();
        update_option( self::LEGACY_SITEMAP_TYPES_OPTION, $legacy_types, false );
        $settings['legacy_sitemap_types'] = $legacy_types;
        $legacy_hashes = [];
        foreach ( $legacy_urls as $legacy_url ) {
            $normalized = self::normalize_sitemap_url_for_match( $legacy_url );
            if ( $normalized !== '' ) {
                $legacy_hashes[ md5( $normalized ) ] = true;
            }
        }
        update_option( self::LEGACY_SITEMAP_URLS_OPTION, $legacy_hashes, false );
        $settings['legacy_sitemap_url_count'] = count( $legacy_hashes );
        if ( isset( $report['details'] ) ) {
            $report['details']['legacy_sitemap_url_count'] = count( $legacy_hashes );
            $report['details']['legacy_sitemap_types'] = $legacy_types;
        }

        update_option(self::SITEMAP_OPTION, $settings, false);
        update_option(self::SITEMAP_FLUSH_FLAG, 1, false);
        $report['details']['sitemap_effective'] = $settings;

        return 1;
    }

    private static function default_public_post_types() {
        /*
         * Sitemap migration must not inherit every public CPT from the old SEO tool.
         * Only the content types requested for MYAIO migration are allowed here.
         * This prevents attachments, templates, floating buttons, Elementor/ElementsKit
         * library items, headers, footers, design/plain builder objects, etc. from
         * being added to the sitemap after migration.
         */
        return self::filter_allowed_sitemap_post_types( self::allowed_sitemap_post_types() );
    }

    private static function allowed_sitemap_post_types() {
        /*
         * Do not auto-add every public CPT. MYAIO may preserve CPT sitemap files
         * that already existed in the migrated sitemap_index.xml, but automatic
         * live URL backfill is intentionally limited to core WordPress posts/pages.
         */
        return array_values( array_filter( [
            post_type_exists( 'page' ) ? 'page' : '',
            post_type_exists( 'post' ) ? 'post' : '',
        ] ) );
    }

    private static function allowed_sitemap_taxonomies() {
        return [ 'category', 'post_tag' ];
    }

    private static function is_excluded_sitemap_type( $type ) {
        $type = sanitize_key( (string) $type );
        if ( $type === '' || in_array( $type, [ 'image', 'attachment', 'wp_template', 'wp_template_part', 'wp_global_styles' ], true ) ) {
            return true;
        }

        foreach ( self::design_exclusion_patterns() as $pattern ) {
            $pattern = sanitize_key( (string) $pattern );
            if ( $pattern !== '' && strpos( $type, $pattern ) !== false ) {
                return true;
            }
        }

        return false;
    }

    private static function discovered_public_sitemap_post_types() {
        $registered = get_post_types( [ 'public' => true ], 'names' );
        if ( ! is_array( $registered ) ) {
            $registered = [];
        }

        $out = [];
        foreach ( $registered as $pt ) {
            $pt = sanitize_key( (string) $pt );
            if ( self::is_excluded_sitemap_type( $pt ) || ! post_type_exists( $pt ) ) {
                continue;
            }
            $obj = get_post_type_object( $pt );
            if ( ! $obj || empty( $obj->public ) || empty( $obj->publicly_queryable ) ) {
                continue;
            }
            $out[] = $pt;
        }

        return array_values( array_unique( $out ) );
    }

    private static function filter_allowed_sitemap_post_types( $post_types ) {
        if ( ! is_array( $post_types ) ) {
            return self::filter_allowed_sitemap_post_types( self::allowed_sitemap_post_types() );
        }

        $allowed = self::allowed_sitemap_post_types();
        $out     = [];

        foreach ( $post_types as $key => $value ) {
            if ( is_string( $key ) && ! is_numeric( $key ) ) {
                $pt      = $key;
                $enabled = (bool) $value;
            } else {
                $pt      = is_scalar( $value ) ? (string) $value : '';
                $enabled = true;
            }

            $pt = sanitize_key( $pt );
            if ( ! $enabled || self::is_excluded_sitemap_type( $pt ) || ! post_type_exists( $pt ) ) {
                continue;
            }

            $obj = get_post_type_object( $pt );
            if ( ! $obj || empty( $obj->public ) || empty( $obj->publicly_queryable ) ) {
                continue;
            }

            $out[] = $pt;
        }

        return array_values( array_unique( $out ) );
    }

    private static function filter_allowed_sitemap_taxonomies( $taxonomies ) {
        $allowed = self::allowed_sitemap_taxonomies();
        $out     = [];

        if ( ! is_array( $taxonomies ) || empty( $taxonomies ) ) {
            $taxonomies = $allowed;
        }

        foreach ( $taxonomies as $key => $value ) {
            if ( is_string( $key ) && ! is_numeric( $key ) ) {
                $tax     = $key;
                $enabled = (bool) $value;
            } else {
                $tax     = is_scalar( $value ) ? (string) $value : '';
                $enabled = true;
            }

            $tax = sanitize_key( $tax );
            if ( ! $enabled || ! in_array( $tax, $allowed, true ) || ! taxonomy_exists( $tax ) ) {
                continue;
            }

            $obj = get_taxonomy( $tax );
            if ( ! $obj || empty( $obj->public ) ) {
                continue;
            }

            $out[] = $tax;
        }

        return array_values( array_unique( $out ) );
    }


    private static function sitemap_url_types() {
        $types = [ 'page', 'post', 'service', 'product', 'location', 'category', 'tag', 'author', 'faq', 'testimonial', 'legal', 'pagination' ];
        return array_values( array_unique( array_merge( $types, self::allowed_sitemap_post_types() ) ) );
    }

    private static function preferred_sitemap_index_types( $settings = [] ) {
        $types = [];

        if ( isset( $settings['legacy_sitemap_types'] ) && is_array( $settings['legacy_sitemap_types'] ) ) {
            $types = array_merge( $types, $settings['legacy_sitemap_types'] );
        }

        $stored = get_option( self::LEGACY_SITEMAP_TYPES_OPTION, [] );
        if ( is_array( $stored ) ) {
            $types = array_merge( $types, $stored );
        }

        // Always merge the freshly detected Rank Math sitemap_index.xml children.
        // Older MYAIO builds may have stored only post in the option, which caused
        // /sitemap.xml to keep showing only post-sitemap.xml after updates.
        $types = array_merge( $types, self::collect_legacy_sitemap_types() );

        // If no source sitemap was available at all, fall back to the two normal
        // WordPress content sitemaps. Taxonomy archives are added below only when
        // they have indexable terms.
        if ( empty( $types ) ) {
            $types = [ 'post', 'page' ];
        }

        // Add only the normal WordPress post/page sitemap groups when they have
        // indexable published URLs but were missing from the migrated provider index.
        // Do NOT auto-add arbitrary public CPTs here. Custom post type sitemaps are
        // preserved only when they already existed in the migrated sitemap_index.xml
        // or were explicitly configured, which avoids live-store surprises.
        if ( did_action( 'init' ) ) {
            foreach ( self::indexable_core_sitemap_post_types( $settings ) as $indexable_type ) {
                $types[] = $indexable_type;
            }
        }

        // Preserve taxonomy sitemaps if they existed in the migrated Rank Math
        // sitemap_index.xml. For newly generated taxonomy sitemaps, only inspect
        // terms when WordPress rewrite globals are ready. This avoids activation
        // fatals from get_term_link() while still keeping migrated categories.
        if ( in_array( 'category', $types, true ) || ( self::can_resolve_term_links_for_sitemap() && ! empty( self::sitemap_term_items_for_type( 'category', $settings ) ) ) ) {
            $types[] = 'category';
        }
        if ( in_array( 'tag', $types, true ) || ( self::can_resolve_term_links_for_sitemap() && ! empty( self::sitemap_term_items_for_type( 'tag', $settings ) ) ) ) {
            $types[] = 'tag';
        }

        $types = array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ), function( $type ) {
            return ! self::is_excluded_sitemap_type( $type );
        } ) ) );

        $preferred_order = [ 'post', 'page', 'service', 'product', 'location', 'faq', 'testimonial', 'legal', 'pagination', 'category', 'tag', 'author' ];
        $ordered = array_values( array_intersect( $preferred_order, $types ) );
        foreach ( $types as $type ) {
            if ( ! in_array( $type, $ordered, true ) ) {
                $ordered[] = $type;
            }
        }
        return $ordered;
    }

    private static function indexable_core_sitemap_post_types( $settings = [] ) {
        if ( ! did_action( 'init' ) ) {
            return [];
        }

        $post_types = array_values( array_filter( [
            post_type_exists( 'post' ) ? 'post' : '',
            post_type_exists( 'page' ) ? 'page' : '',
        ] ) );

        $out = [];
        foreach ( $post_types as $post_type ) {
            $post_type = sanitize_key( (string) $post_type );
            if ( $post_type === '' || self::is_excluded_sitemap_type( $post_type ) || ! post_type_exists( $post_type ) ) {
                continue;
            }
            if ( ! empty( self::sitemap_post_ids_for_type( $post_type, $settings, 1, 1 ) ) ) {
                $out[] = $post_type;
            }
        }

        return array_values( array_unique( $out ) );
    }

    private static function archive_sitemap_types() {
        return [ 'category', 'tag', 'author' ];
    }

    private static function migrated_or_manual_archive_types( $settings = [] ) {
        $types = [];

        if ( isset( $settings['legacy_sitemap_types'] ) && is_array( $settings['legacy_sitemap_types'] ) ) {
            $types = array_merge( $types, $settings['legacy_sitemap_types'] );
        }

        $stored = get_option( self::LEGACY_SITEMAP_TYPES_OPTION, [] );
        if ( is_array( $stored ) ) {
            $types = array_merge( $types, $stored );
        }

        // Keep migrated archives, and also allow taxonomy archives that currently have
        // indexable terms. This fixes Rank Math migrations where category-sitemap.xml
        // was skipped even though category archive URLs are indexable and should be
        // present in MYAIO's canonical /sitemap.xml.
        if ( ! empty( self::sitemap_term_items_for_type( 'category', $settings ) ) ) {
            $types[] = 'category';
        }
        if ( ! empty( self::sitemap_term_items_for_type( 'tag', $settings ) ) ) {
            $types[] = 'tag';
        }

        return array_values( array_intersect( array_unique( array_map( 'sanitize_key', $types ) ), self::archive_sitemap_types() ) );
    }

    private static function sitemap_type_allowed_in_index( $type, $settings = [] ) {
        $type = sanitize_key( $type );

        // Pages/posts/content CPTs are allowed to be added when indexable content exists.
        // Archive sitemaps are different: do not invent them unless they were migrated or manually enabled.
        if ( in_array( $type, self::archive_sitemap_types(), true ) ) {
            return in_array( $type, self::migrated_or_manual_archive_types( $settings ), true );
        }

        if ( in_array( $type, self::sitemap_url_types(), true ) ) {
            return ! self::is_excluded_sitemap_type( $type );
        }

        return post_type_exists( $type ) && ! self::is_excluded_sitemap_type( $type );
    }

    private static function design_exclusion_patterns() {
        return [
            'elementskit_template',
            'elementskit_content',
            'elementor_library',
            'elementor-hf',
            'elementor_template',
            'ekit_template',
            'ekit_content',
            'header-footer',
            'mega-menu',
            'template',
        ];
    }

    private static function is_design_or_template_content( $url = '', $post_type = '', $post_id = 0 ) {
        $haystack = strtolower( (string) $post_type . ' ' . (string) $url );

        if ( $post_id ) {
            $haystack .= ' ' . strtolower( (string) get_post_field( 'post_name', $post_id ) );
            $haystack .= ' ' . strtolower( (string) get_post_meta( $post_id, '_elementor_template_type', true ) );
            $haystack .= ' ' . strtolower( (string) get_post_meta( $post_id, 'elementskit_template_activation', true ) );
            $haystack .= ' ' . strtolower( (string) get_post_meta( $post_id, 'elementskit_template_type', true ) );
        }

        foreach ( self::design_exclusion_patterns() as $pattern ) {
            if ( $pattern !== '' && strpos( $haystack, strtolower( $pattern ) ) !== false ) {
                return true;
            }
        }

        return false;
    }

    private static function sitemap_exclusion_reason_for_url( $url = '', $post_type = '', $post_id = 0 ) {
        if ( self::is_design_or_template_content( $url, $post_type, $post_id ) ) {
            return 'Design/template content type — excluded from sitemap.';
        }

        $path = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_PATH ) );
        if ( $path === '' ) {
            $path = strtolower( (string) $url );
        }

        $excluded_patterns = [
            '/search',
            '/?s=',
            '/thank-you',
            '/thank-you/',
            '/login',
            '/login/',
            '/wp-login.php',
        ];

        foreach ( $excluded_patterns as $pattern ) {
            if ( strpos( $path, $pattern ) !== false ) {
                return 'Non-indexable utility URL — excluded from sitemap.';
            }
        }

        return '';
    }

    private static function is_sitemap_excluded_post( $post_id, $settings = [] ) {
        $post_id = absint( $post_id );
        if ( ! $post_id ) {
            return true;
        }

        $exclude_ids = isset( $settings['exclude_post_ids'] ) && is_array( $settings['exclude_post_ids'] )
            ? array_values( array_filter( array_map( 'intval', $settings['exclude_post_ids'] ) ) )
            : [];

        if ( in_array( $post_id, $exclude_ids, true ) ) {
            return true;
        }

        $post_type = get_post_type( $post_id );
        $loc       = get_permalink( $post_id );

        if ( self::is_manually_sitemap_excluded_url( $loc ) ) {
            return true;
        }

        if ( self::sitemap_exclusion_reason_for_url( $loc, $post_type, $post_id ) !== '' ) {
            return true;
        }

        // Do not drop noindex URLs if they were already present in the source sitemap.
        // This preserves the migrated sitemap as-is, while still allowing us to add newly
        // discovered indexable WP URLs that the old sitemap missed.
        if ( self::post_has_noindex_robots( $post_id ) && ! self::url_was_in_legacy_sitemap( $loc ) ) {
            return true;
        }

        return false;
    }

    private static function post_has_noindex_robots( $post_id ) {
        $post_id = absint( $post_id );
        if ( ! $post_id ) {
            return false;
        }

        $myaio_robots = get_post_meta( $post_id, '_myaio_seo_robots', true );
        if ( $myaio_robots && strpos( strtolower( (string) $myaio_robots ), 'noindex' ) !== false ) {
            return true;
        }

        $rm_robots = get_post_meta( $post_id, 'rank_math_robots', true );
        if ( $rm_robots ) {
            $rm_flat = is_array( $rm_robots ) ? implode( ',', $rm_robots ) : (string) $rm_robots;
            if ( strpos( strtolower( $rm_flat ), 'noindex' ) !== false ) {
                return true;
            }
        }

        if ( get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) === '1' ) {
            return true;
        }

        $aio_noindex = get_post_meta( $post_id, '_aioseo_noindex', true );
        if ( $aio_noindex && $aio_noindex !== '0' && $aio_noindex !== '' ) {
            return true;
        }

        return false;
    }

    private static function normalize_sitemap_url_for_match( $url ) {
        $url = trim( (string) $url );
        if ( $url === '' ) {
            return '';
        }

        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
            return strtolower( untrailingslashit( $url ) );
        }

        $scheme = ! empty( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
        $host   = strtolower( $parts['host'] );
        $path   = isset( $parts['path'] ) ? $parts['path'] : '/';
        $query  = isset( $parts['query'] ) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

        if ( $path === '' ) {
            $path = '/';
        }

        return untrailingslashit( $scheme . '://' . $host . $path . $query );
    }


    /**
     * Manual sitemap exclusions created from the sitemap-dashboard bulk remove API.
     *
     * The dashboard stores exclusions in myaio_sac_sitemap_excluded_urls, but this
     * SEO migrator also regenerates sitemap.xml/page-sitemap.xml on init and can
     * re-add URLs from WP posts or from migrated legacy sitemap backups. Therefore
     * the migrator must read the same exclusion option directly.
     */
    private static function normalize_sitemap_url_for_manual_exclusion_match( $url ) {
        $url = trim( (string) $url );
        if ( $url === '' ) {
            return '';
        }

        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
            return strtolower( untrailingslashit( $url ) );
        }

        $host = strtolower( (string) $parts['host'] );
        if ( 0 === strpos( $host, 'www.' ) ) {
            $host = substr( $host, 4 );
        }

        $path  = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
        $query = isset( $parts['query'] ) && $parts['query'] !== '' ? '?' . (string) $parts['query'] : '';

        if ( $path === '' ) {
            $path = '/';
        }
        if ( $path !== '/' ) {
            $path = untrailingslashit( $path );
        }

        // Ignore scheme and www so https/http or www/non-www variants cannot slip back in.
        return strtolower( $host . $path . $query );
    }

    private static function is_manually_sitemap_excluded_url( $url ) {
        $needle = self::normalize_sitemap_url_for_manual_exclusion_match( $url );
        if ( $needle === '' ) {
            return false;
        }

        $excluded = get_option( 'myaio_sac_sitemap_excluded_urls', [] );
        if ( ! is_array( $excluded ) || empty( $excluded ) ) {
            return false;
        }

        foreach ( $excluded as $key => $value ) {
            // Current storage is associative: normalized_url => true. Support list-style too.
            $candidate = is_string( $key ) && ! is_numeric( $key ) ? $key : $value;
            if ( ! is_string( $candidate ) || trim( $candidate ) === '' ) {
                continue;
            }
            if ( self::normalize_sitemap_url_for_manual_exclusion_match( $candidate ) === $needle ) {
                return true;
            }
        }

        return false;
    }


    /**
     * Manual sitemap metadata/inclusion overrides created by the dashboard bulk add API.
     * These must be read by the migrator because the migrator regenerates sitemap files
     * after the dashboard has edited the physical XML file.
     */
    private static function manual_sitemap_overrides() {
        $overrides = get_option( 'myaio_sac_sitemap_manual_overrides', [] );
        return is_array( $overrides ) ? $overrides : [];
    }

    private static function manual_sitemap_override_for_url( $url ) {
        $needle = self::normalize_sitemap_url_for_manual_exclusion_match( $url );
        if ( $needle === '' ) {
            return [];
        }

        foreach ( self::manual_sitemap_overrides() as $key => $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }

            $candidate = ! empty( $row['url'] ) ? (string) $row['url'] : (string) $key;
            if ( self::normalize_sitemap_url_for_manual_exclusion_match( $candidate ) === $needle ) {
                return $row;
            }
        }

        return [];
    }

    private static function manual_sitemap_overrides_for_type( $type ) {
        $type = sanitize_key( (string) $type );
        if ( $type === '' ) {
            return [];
        }

        $items = [];
        foreach ( self::manual_sitemap_overrides() as $key => $row ) {
            if ( ! is_array( $row ) || empty( $row['url'] ) ) {
                continue;
            }

            $url = esc_url_raw( (string) $row['url'] );
            if ( $url === '' || self::is_manually_sitemap_excluded_url( $url ) || self::sitemap_exclusion_reason_for_url( $url ) !== '' ) {
                continue;
            }

            $row_type = '';
            if ( ! empty( $row['sitemap_url'] ) ) {
                $row_type = self::sitemap_type_from_sitemap_url( (string) $row['sitemap_url'] );
            }
            if ( $row_type === '' && function_exists( 'url_to_postid' ) ) {
                $pid = url_to_postid( $url );
                if ( $pid ) {
                    $row_type = sanitize_key( (string) get_post_type( $pid ) );
                }
            }
            if ( $row_type === '' ) {
                $row_type = 'page';
            }

            if ( $row_type !== $type ) {
                continue;
            }

            $items[] = $row;
        }

        return $items;
    }

    private static function apply_manual_sitemap_override_values( $loc, &$lastmod, &$priority, &$changefreq ) {
        $row = self::manual_sitemap_override_for_url( $loc );
        if ( empty( $row ) ) {
            return;
        }

        if ( isset( $row['lastmod'] ) && trim( (string) $row['lastmod'] ) !== '' ) {
            $lastmod = sanitize_text_field( (string) $row['lastmod'] );
        }
        if ( isset( $row['priority'] ) && trim( (string) $row['priority'] ) !== '' ) {
            $priority = sanitize_text_field( (string) $row['priority'] );
        }
        if ( isset( $row['changefreq'] ) && trim( (string) $row['changefreq'] ) !== '' ) {
            $changefreq = sanitize_text_field( (string) $row['changefreq'] );
        }
    }

    private static function inject_manual_sitemap_overrides_into_urlset( $xml, $type ) {
        $xml = (string) $xml;
        if ( trim( $xml ) === '' || stripos( $xml, '</urlset>' ) === false ) {
            return $xml;
        }

        $existing = self::extract_sitemap_urls_from_xml( $xml );
        $existing_norm = [];
        foreach ( $existing as $existing_url ) {
            $existing_norm[ self::normalize_sitemap_url_for_manual_exclusion_match( $existing_url ) ] = true;
        }

        $append = '';
        foreach ( self::manual_sitemap_overrides_for_type( $type ) as $row ) {
            $loc = esc_url_raw( (string) $row['url'] );
            $norm = self::normalize_sitemap_url_for_manual_exclusion_match( $loc );
            if ( $loc === '' || $norm === '' || isset( $existing_norm[ $norm ] ) ) {
                continue;
            }

            $lastmod    = ! empty( $row['lastmod'] ) ? sanitize_text_field( (string) $row['lastmod'] ) : gmdate( 'c' );
            $priority   = isset( $row['priority'] ) ? sanitize_text_field( (string) $row['priority'] ) : '';
            $changefreq = isset( $row['changefreq'] ) ? sanitize_text_field( (string) $row['changefreq'] ) : '';

            self::append_sitemap_url_xml( $append, $loc, $lastmod, $priority, $changefreq );
            $existing_norm[ $norm ] = true;
        }

        if ( $append === '' ) {
            return $xml;
        }

        return preg_replace( '~</urlset>~i', $append . '</urlset>', $xml, 1 );
    }

    private static function url_was_in_legacy_sitemap( $url ) {
        $normalized = self::normalize_sitemap_url_for_match( $url );
        if ( $normalized === '' ) {
            return false;
        }

        $hashes = get_option( self::LEGACY_SITEMAP_URLS_OPTION, [] );
        return is_array( $hashes ) && isset( $hashes[ md5( $normalized ) ] );
    }


    private static function extract_sitemap_urls_from_xml( $xml ) {
        $xml = self::strip_image_sitemap_tags( (string) $xml );
        if ( trim( $xml ) === '' ) {
            return [];
        }

        preg_match_all( '~<loc>\s*([^<]+)\s*</loc>~i', $xml, $matches );
        if ( empty( $matches[1] ) ) {
            return [];
        }

        $urls = [];
        foreach ( $matches[1] as $loc ) {
            $loc = html_entity_decode( trim( (string) $loc ), ENT_QUOTES, get_bloginfo( 'charset' ) );
            if ( $loc === '' || self::is_manually_sitemap_excluded_url( $loc ) || self::sitemap_exclusion_reason_for_url( $loc ) !== '' ) {
                continue;
            }
            $urls[] = esc_url_raw( $loc );
        }

        return array_values( array_unique( array_filter( $urls ) ) );
    }

    private static function append_missing_url_to_legacy_sitemap_xml( $legacy_xml, $loc, $lastmod = '', $priority = '', $changefreq = '' ) {
        $legacy_xml = self::clean_legacy_child_sitemap_xml( $legacy_xml );
        $loc        = esc_url_raw( $loc );
        if ( $legacy_xml === '' || $loc === '' || self::is_manually_sitemap_excluded_url( $loc ) ) {
            return $legacy_xml;
        }

        $existing = self::extract_sitemap_urls_from_xml( $legacy_xml );
        $needle   = self::normalize_sitemap_url_for_match( $loc );
        foreach ( $existing as $existing_url ) {
            if ( self::normalize_sitemap_url_for_match( $existing_url ) === $needle ) {
                return $legacy_xml;
            }
        }

        $url_xml = '';
        self::append_sitemap_url_xml( $url_xml, $loc, $lastmod, $priority, $changefreq );
        if ( trim( $url_xml ) === '' ) {
            return $legacy_xml;
        }

        if ( preg_match( '~</urlset>~i', $legacy_xml ) ) {
            return preg_replace( '~</urlset>~i', $url_xml . '</urlset>', $legacy_xml, 1 );
        }

        return $legacy_xml;
    }

    private static function classify_sitemap_url_for_metadata( $url, $default_type = '', $post_id = 0 ) {
        $default_type = sanitize_key( (string) $default_type );
        $post_id      = absint( $post_id );
        $url          = esc_url_raw( (string) $url );

        // Limited sitemap metadata classification only. Do not classify service,
        // product, location, category, or arbitrary page URLs for priority /
        // changefreq. Those URLs stay in the sitemap but receive no extra
        // priority/changefreq tags.
        if ( $url && untrailingslashit( $url ) === untrailingslashit( home_url( '/' ) ) ) {
            return 'home';
        }

        $path = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
        $path = '/' . trim( $path, '/' ) . '/';

        if ( $path === '/about/' || $path === '/about-us/' ) {
            return 'about';
        }

        if ( in_array( $path, [ '/contact/', '/contact-us/' ], true ) ) {
            return 'contact';
        }

        if ( in_array( $path, [ '/blog/', '/blogs/' ], true ) ) {
            return 'blog';
        }

        if ( $post_id ) {
            $post_type = sanitize_key( (string) get_post_type( $post_id ) );
            if ( $post_type === 'post' ) {
                return 'post';
            }
        }

        if ( $default_type === 'post' ) {
            return 'post';
        }

        return '';
    }

    private static function enrich_legacy_child_sitemap_xml( $legacy_xml, $default_type = 'page' ) {
        $legacy_xml = self::clean_legacy_child_sitemap_xml( $legacy_xml );
        if ( trim( $legacy_xml ) === '' || stripos( $legacy_xml, '<url' ) === false ) {
            return $legacy_xml;
        }

        $default_type = sanitize_key( (string) $default_type );
        if ( $default_type === '' ) {
            $default_type = 'page';
        }

        $enriched = preg_replace_callback(
            '~<url\b[^>]*>.*?</url>~is',
            function( $match ) use ( $default_type ) {
                $entry = isset( $match[0] ) ? (string) $match[0] : '';
                if ( $entry === '' || ! preg_match( '~<loc>\s*([^<]+)\s*</loc>~i', $entry, $loc_match ) ) {
                    return $entry;
                }

                $loc = html_entity_decode( trim( (string) $loc_match[1] ), ENT_QUOTES, get_bloginfo( 'charset' ) );
                $loc = esc_url_raw( $loc );
                if ( $loc === '' || self::is_manually_sitemap_excluded_url( $loc ) || self::sitemap_exclusion_reason_for_url( $loc ) !== '' ) {
                    return '';
                }

                $lastmod = '';
                if ( preg_match( '~<lastmod>\s*([^<]+)\s*</lastmod>~i', $entry, $lastmod_match ) ) {
                    $lastmod = sanitize_text_field( html_entity_decode( trim( (string) $lastmod_match[1] ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );
                }

                $post_id = 0;
                if ( function_exists( 'url_to_postid' ) ) {
                    $maybe_post_id = function_exists( 'myaio_sac_resolve_url_to_post_id' ) ? myaio_sac_resolve_url_to_post_id( $loc ) : url_to_postid( $loc );
                    if ( $maybe_post_id ) {
                        $post_id = absint( $maybe_post_id );
                    }
                }

                if ( $lastmod === '' && $post_id ) {
                    $maybe_lastmod = get_post_modified_time( 'c', true, $post_id );
                    if ( $maybe_lastmod ) {
                        $lastmod = $maybe_lastmod;
                    }
                }

                $metadata_type = self::classify_sitemap_url_for_metadata( $loc, $default_type, $post_id );
                $priority      = self::sitemap_priority_for_type( $metadata_type, $loc, $post_id );
                $changefreq    = self::sitemap_changefreq_for_type( $metadata_type, $post_id, $loc );

                $url_xml = '';
                self::append_sitemap_url_xml( $url_xml, $loc, $lastmod, $priority, $changefreq );
                return $url_xml;
            },
            $legacy_xml
        );

        return is_string( $enriched ) ? $enriched : $legacy_xml;
    }


    private static function sitemap_backup_directory() {
        if ( defined( 'MYAIO_BACKUP_SITEMAPS_PATH' ) && MYAIO_BACKUP_SITEMAPS_PATH ) {
            return trailingslashit( MYAIO_BACKUP_SITEMAPS_PATH );
        }
        return '';
    }

    private static function read_sitemap_backup_file( $filename ) {
        $dir = self::sitemap_backup_directory();
        if ( $dir === '' ) {
            return '';
        }

        $filename = basename( (string) $filename );
        $candidates = [
            $dir . $filename . '.backup',
            $dir . $filename,
        ];

        foreach ( $candidates as $path ) {
            if ( is_readable( $path ) && is_file( $path ) ) {
                $body = (string) file_get_contents( $path );
                if ( trim( $body ) !== '' ) {
                    return self::strip_image_sitemap_tags( $body );
                }
            }
        }

        return '';
    }


    private static function legacy_child_sitemap_body_for_type( $type ) {
        $filename = self::sitemap_child_filename_for_type( $type );
        if ( $filename === '' ) {
            return '';
        }

        $body = self::read_sitemap_backup_file( $filename );
        if ( $body === '' ) {
            return '';
        }

        return self::clean_legacy_child_sitemap_xml( $body );
    }

    private static function clean_legacy_child_sitemap_xml( $xml ) {
        $xml = self::strip_image_sitemap_tags( (string) $xml );
        if ( $xml === '' ) {
            return '';
        }

        $xml = preg_replace_callback( '~<url\b[^>]*>.*?</url>~is', function( $m ) {
            $block = (string) $m[0];
            if ( ! preg_match( '~<loc>\s*([^<]+)\s*</loc>~i', $block, $lm ) ) {
                return '';
            }

            $loc = html_entity_decode( trim( (string) $lm[1] ), ENT_QUOTES, get_bloginfo( 'charset' ) );
            if ( $loc === '' || self::sitemap_exclusion_reason_for_url( $loc ) !== '' ) {
                return '';
            }

            // Drop builder/template/plugin generated URLs even when they were inside page-sitemap.xml.
            if ( preg_match( '~/(elementor|elementkit|elementskit|template|wp-template|wp_template|wp_template_part|wp-global-styles|wp_global_styles)(/|-)~i', (string) wp_parse_url( $loc, PHP_URL_PATH ) ) ) {
                return '';
            }

            return self::strip_image_sitemap_tags( $block );
        }, $xml );

        // Make sure the output never advertises an image namespace after image blocks are removed.
        $xml = self::strip_image_sitemap_tags( $xml );
        return trim( $xml );
    }

    private static function legacy_child_sitemap_url_count( $type ) {
        $body = self::legacy_child_sitemap_body_for_type( $type );
        if ( $body === '' ) {
            return 0;
        }
        preg_match_all( '~<url\b[^>]*>~i', $body, $matches );
        return ! empty( $matches[0] ) ? count( $matches[0] ) : 0;
    }

    private static function legacy_child_sitemap_lastmod( $type ) {
        $body = self::legacy_child_sitemap_body_for_type( $type );
        if ( $body !== '' && preg_match( '~<lastmod>\s*([^<]+)\s*</lastmod>~i', $body, $m ) ) {
            return trim( (string) $m[1] );
        }
        return '';
    }

    private static function legacy_sitemap_index_body() {
        // Rank Math's authoritative legacy parent index is sitemap_index.xml.
        // Never use sitemap.xml as a migration source; MYAIO owns /sitemap.xml after migration.
        foreach ( [ 'sitemap_index.xml' ] as $filename ) {
            $body = self::read_sitemap_backup_file( $filename );
            if ( $body !== '' && stripos( $body, '<sitemapindex' ) !== false ) {
                return $body;
            }
        }
        return '';
    }

    private static function sitemap_child_filename_for_type( $type ) {
        $type = sanitize_key( (string) $type );
        if ( $type === 'tag' ) {
            return 'post_tag-sitemap.xml';
        }
        if ( self::is_excluded_sitemap_type( $type ) ) {
            return '';
        }
        if ( in_array( $type, self::sitemap_url_types(), true ) || post_type_exists( $type ) ) {
            return $type . '-sitemap.xml';
        }
        return '';
    }

    private static function sitemap_type_has_backup_file( $type ) {
        $filename = self::sitemap_child_filename_for_type( $type );
        return $filename !== '' && self::read_sitemap_backup_file( $filename ) !== '';
    }

    private static function sitemap_type_from_sitemap_url( $url ) {
        $path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
        $base = basename( $path );

        if ( preg_match( '~^([a-z0-9_-]+)-sitemap(?:[0-9]+)?\.xml(?:\.gz)?$~i', $base, $m ) ) {
            $raw = sanitize_key( $m[1] );
            if ( $raw === 'post_tag' ) {
                return 'tag';
            }
            if ( ! self::is_excluded_sitemap_type( $raw ) ) {
                return $raw;
            }
        }

        return '';
    }

    private static function collect_legacy_sitemap_types() {
        $types = [];

        // Prefer the backed-up source sitemap captured before MYAIO takes over.
        // This prevents stale/current MYAIO output from being re-read as if it were
        // the original provider sitemap.
        $backup_index = self::legacy_sitemap_index_body();
        if ( $backup_index !== '' ) {
            preg_match_all( '~<loc>\s*([^<]+)\s*</loc>~i', $backup_index, $matches );
            if ( ! empty( $matches[1] ) ) {
                foreach ( $matches[1] as $loc ) {
                    $type = self::sitemap_type_from_sitemap_url( html_entity_decode( trim( (string) $loc ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );
                    if ( $type !== '' ) {
                        $types[] = $type;
                    }
                }
            }
        }

        // If there was no usable parent index backup, infer only from backed-up child
        // sitemap files. Do not invent category/author/image sitemaps.
        if ( empty( $types ) ) {
            foreach ( [ 'post', 'page', 'product', 'service', 'location', 'faq', 'testimonial', 'legal', 'pagination', 'category', 'tag', 'author' ] as $candidate ) {
                if ( self::sitemap_type_has_backup_file( $candidate ) ) {
                    $types[] = $candidate;
                }
            }
        }

        // Also infer from every backed-up *-sitemap.xml file so custom CPT child
        // sitemaps that existed before migration remain in the new sitemap index.
        $backup_dir = self::sitemap_backup_directory();
        if ( $backup_dir !== '' ) {
            $backup_files = glob( trailingslashit( $backup_dir ) . '*-sitemap*.xml.backup' );
            if ( is_array( $backup_files ) ) {
                foreach ( $backup_files as $backup_file ) {
                    $type = self::sitemap_type_from_sitemap_url( home_url( '/' . preg_replace( '/\.backup$/', '', basename( $backup_file ) ) ) );
                    if ( $type !== '' && ! in_array( $type, $types, true ) ) {
                        $types[] = $type;
                    }
                }
            }
        }

        // Final safety: if physical page/post child sitemap files already exist in the
        // WordPress root, treat them as migrated source child sitemaps. This prevents
        // stale option state from dropping page-sitemap.xml while still not inventing
        // archive/image sitemaps.
        foreach ( [ 'post' => 'post-sitemap.xml', 'page' => 'page-sitemap.xml' ] as $forced_type => $forced_file ) {
            $physical = trailingslashit( ABSPATH ) . $forced_file;
            if ( ! in_array( $forced_type, $types, true ) && is_readable( $physical ) && is_file( $physical ) ) {
                $body = (string) file_get_contents( $physical );
                if ( stripos( $body, '<urlset' ) !== false || stripos( $body, '<sitemapindex' ) !== false ) {
                    $types[] = $forced_type;
                }
            }
        }

        // Only the source/migrated child sitemap types are allowed here. Image,
        // category, tag, and author are never added unless detected from the actual
        // migrated parent/child sitemap files above.
        return array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ) ) ) );
    }

    private static function collect_legacy_sitemap_urls() {
        $types = self::collect_legacy_sitemap_types();
        $urls  = [];

        // Prefer backed-up child sitemaps captured during migration. This is the
        // source-of-truth for preserving noindex URLs that were already present in
        // the old sitemap, while still allowing MYAIO to add indexable WP URLs that
        // were missing from the old sitemap.
        foreach ( $types as $type ) {
            $filename = self::sitemap_child_filename_for_type( $type );
            if ( $filename === '' ) {
                continue;
            }
            $body = self::read_sitemap_backup_file( $filename );
            if ( $body === '' ) {
                continue;
            }
            preg_match_all( '~<loc>\s*([^<]+)\s*</loc>~i', $body, $matches );
            if ( empty( $matches[1] ) ) {
                continue;
            }
            foreach ( $matches[1] as $loc ) {
                $loc = html_entity_decode( trim( (string) $loc ), ENT_QUOTES, get_bloginfo( 'charset' ) );
                if ( $loc === '' ) {
                    continue;
                }
                // Never preserve image sitemap entries as URL entries.
                if ( preg_match( '~(?:^|[-_/])image(?:[-_/]|sitemap|$)~i', (string) wp_parse_url( $loc, PHP_URL_PATH ) ) ) {
                    continue;
                }
                $urls[] = esc_url_raw( $loc );
            }
        }

        if ( ! empty( $urls ) ) {
            return array_values( array_unique( array_filter( $urls ) ) );
        }

        // Fallback for sites without backup files: read the current provider sitemap
        // only during migration. Image sitemaps are ignored.
        $roots = [ home_url( '/sitemap_index.xml' ) ];
        $roots = apply_filters( 'myaio_legacy_sitemap_roots', array_values( array_unique( $roots ) ) );
        if ( ! is_array( $roots ) ) {
            return [];
        }

        $seen_sitemaps = [];
        $queue         = array_values( array_filter( array_map( 'esc_url_raw', $roots ) ) );
        $max_sitemaps  = 200;
        $max_urls      = 100000;

        while ( ! empty( $queue ) && count( $seen_sitemaps ) < $max_sitemaps && count( $urls ) < $max_urls ) {
            $sitemap_url = array_shift( $queue );
            $sitemap_key = self::normalize_sitemap_url_for_match( $sitemap_url );
            if ( $sitemap_key === '' || isset( $seen_sitemaps[ $sitemap_key ] ) ) {
                continue;
            }
            $seen_sitemaps[ $sitemap_key ] = true;

            $response = wp_remote_get(
                $sitemap_url,
                [
                    'timeout'     => 15,
                    'redirection' => 3,
                    'user-agent'  => 'MYAIO Sitemap Migrator/' . ( defined( 'MYAIO_SAC_VERSION' ) ? MYAIO_SAC_VERSION : '1.0' ),
                ]
            );

            if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) >= 400 ) {
                continue;
            }

            $body = trim( (string) wp_remote_retrieve_body( $response ) );
            if ( $body === '' ) {
                continue;
            }

            preg_match_all( '~<loc>\s*([^<]+)\s*</loc>~i', $body, $matches );
            if ( empty( $matches[1] ) ) {
                continue;
            }

            $is_index = stripos( $body, '<sitemapindex' ) !== false;
            foreach ( $matches[1] as $loc ) {
                $loc = html_entity_decode( trim( (string) $loc ), ENT_QUOTES, get_bloginfo( 'charset' ) );
                if ( $loc === '' ) {
                    continue;
                }
                $path = (string) wp_parse_url( $loc, PHP_URL_PATH );
                if ( preg_match( '~image[-_]?sitemap|image-sitemap|/image~i', $path ) ) {
                    continue;
                }
                if ( $is_index || preg_match( '~sitemap[0-9_-]*\.xml(?:\.gz)?$~i', $path ) ) {
                    if ( count( $seen_sitemaps ) + count( $queue ) < $max_sitemaps ) {
                        $queue[] = esc_url_raw( $loc );
                    }
                    continue;
                }
                $urls[] = esc_url_raw( $loc );
                if ( count( $urls ) >= $max_urls ) {
                    break 2;
                }
            }
        }

        return array_values( array_unique( array_filter( $urls ) ) );
    }

    private static function classify_sitemap_post( $post_id ) {
        $manual = sanitize_key( (string) get_post_meta( $post_id, '_myaio_sitemap_type', true ) );
        if ( $manual && in_array( $manual, self::sitemap_url_types(), true ) ) {
            return $manual;
        }

        $post_type = sanitize_key( (string) get_post_type( $post_id ) );
        $url       = (string) get_permalink( $post_id );
        $path      = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
        $slug      = strtolower( (string) get_post_field( 'post_name', $post_id ) );

        if ( $url && untrailingslashit( $url ) === untrailingslashit( home_url( '/' ) ) ) {
            return 'page';
        }

        if ( $post_type === 'post' ) {
            return 'post';
        }

        // A published WordPress page must stay in page-sitemap.xml.
        // Do not reclassify pages into service/product/location/etc. based on URL
        // slugs, because that drops normal pages such as /services/ from the page
        // sitemap when those custom sitemap groups are not migrated/enabled.
        if ( $post_type === 'page' ) {
            return 'page';
        }

        if ( $post_type === 'product' || strpos( $path, '/product/' ) !== false || strpos( $path, '/shop/' ) !== false ) {
            return 'product';
        }

        if ( in_array( $post_type, [ 'service', 'services' ], true ) || preg_match( '~/(services?|what-we-do)/~', $path ) ) {
            return 'service';
        }

        if ( in_array( $post_type, [ 'location', 'locations' ], true ) || preg_match( '~/(locations?|areas?|city|near-me)/~', $path ) ) {
            return 'location';
        }

        if ( in_array( $post_type, [ 'faq', 'faqs' ], true ) || preg_match( '~/(faqs?|frequently-asked-questions)/~', $path ) || strpos( $slug, 'faq' ) !== false ) {
            return 'faq';
        }

        if ( in_array( $post_type, [ 'testimonial', 'testimonials', 'review', 'reviews' ], true ) || preg_match( '~/(testimonials?|reviews?)/~', $path ) ) {
            return 'testimonial';
        }

        if ( preg_match( '~/(privacy-policy|terms|terms-of-service|cookie-policy|disclaimer|legal|refund-policy|returns?)\/?$~', $path ) ) {
            return 'legal';
        }

        if ( preg_match( '~/page/[0-9]+/?$~', $path ) ) {
            return 'pagination';
        }

        if ( $post_type && ! self::is_excluded_sitemap_type( $post_type ) && post_type_exists( $post_type ) ) {
            return $post_type;
        }

        return 'page';
    }

    private static function classify_sitemap_term( $term, $taxonomy ) {
        return $taxonomy === 'post_tag' ? 'tag' : 'category';
    }

    private static function sitemap_priority_for_type( $type, $url = '', $post_id = 0 ) {
        $metadata_type = self::classify_sitemap_url_for_metadata( $url, $type, $post_id );

        switch ( $metadata_type ) {
            case 'home':
                return '1.0';
            case 'about':
            case 'contact':
                return '0.4';
            case 'blog':
                return '0.6';
            case 'post':
                return '0.7';
            default:
                return '';
        }
    }

    private static function sitemap_changefreq_for_type( $type, $post_id = 0, $url = '' ) {
        $metadata_type = self::classify_sitemap_url_for_metadata( $url, $type, $post_id );

        switch ( $metadata_type ) {
            case 'home':
            case 'blog':
            case 'post':
                return 'weekly';
            case 'about':
            case 'contact':
                return 'monthly';
            default:
                return '';
        }
    }

    private static function sitemap_post_ids_for_type( $type, $settings, $page = 1, $limit = 0 ) {
        $type       = sanitize_key( $type );
        // Only scan the requested sitemap type. This prevents MYAIO from
        // broadening page/post sitemap generation to every public CPT. Custom post
        // type sitemap files are still generated when that exact type was migrated
        // from sitemap_index.xml and is requested explicitly.
        if ( in_array( $type, [ 'post', 'page' ], true ) ) {
            $post_types = [ $type ];
        } elseif ( post_type_exists( $type ) && ! self::is_excluded_sitemap_type( $type ) ) {
            $post_types = [ $type ];
        } else {
            $post_types = [];
        }

        $ids = get_posts(
            [
                'post_type'           => $post_types,
                'post_status'         => 'publish',
                'fields'              => 'ids',
                'posts_per_page'      => -1,
                'orderby'             => 'modified',
                'order'               => 'DESC',
                'ignore_sticky_posts' => true,
                'no_found_rows'       => true,
            ]
        );

        if ( empty( $ids ) ) {
            return [];
        }

        $filtered = [];
        foreach ( $ids as $pid ) {
            $pid = (int) $pid;
            if ( self::is_sitemap_excluded_post( $pid, $settings ) ) {
                continue;
            }

            $pid_post_type = sanitize_key( (string) get_post_type( $pid ) );
            if ( self::classify_sitemap_post( $pid ) === $type || $pid_post_type === $type ) {
                $filtered[] = $pid;
            }
        }

        if ( $limit > 0 ) {
            $offset = max( 0, ( (int) $page - 1 ) * (int) $limit );
            return array_slice( $filtered, $offset, (int) $limit );
        }

        return $filtered;
    }

    private static function term_has_noindex_robots( $term_id, $taxonomy = '' ) {
        $term_id = absint( $term_id );
        if ( ! $term_id ) {
            return false;
        }

        $checks = [
            get_term_meta( $term_id, '_myaio_seo_robots', true ),
            get_term_meta( $term_id, 'rank_math_robots', true ),
            get_term_meta( $term_id, 'rank_math_robots_meta', true ),
            get_term_meta( $term_id, 'wpseo_noindex', true ),
            get_term_meta( $term_id, '_yoast_wpseo_meta-robots-noindex', true ),
            get_term_meta( $term_id, '_aioseo_noindex', true ),
        ];

        foreach ( $checks as $value ) {
            $flat = is_array( $value ) ? implode( ',', array_map( 'strval', $value ) ) : (string) $value;
            $flat = strtolower( trim( $flat ) );
            if ( $flat === '1' || $flat === 'true' || $flat === 'noindex' || strpos( $flat, 'noindex' ) !== false ) {
                return true;
            }
        }

        return false;
    }

    private static function can_resolve_term_links_for_sitemap() {
        global $wp_rewrite;

        // get_term_link() calls $wp_rewrite->get_extra_permastruct(). During
        // plugin activation / early boot, $wp_rewrite can still be null, which
        // causes a fatal error. Taxonomy URLs are therefore generated only after
        // WordPress rewrite globals are available. Legacy migrated taxonomy
        // sitemap files are still preserved in the index without this check.
        return is_object( $wp_rewrite ) && method_exists( $wp_rewrite, 'get_extra_permastruct' );
    }

    private static function sitemap_term_items_for_type( $type, $settings, $page = 1, $limit = 0 ) {
        $taxonomy = $type === 'tag' ? 'post_tag' : 'category';
        if ( ! taxonomy_exists( $taxonomy ) ) {
            return [];
        }

        if ( ! self::can_resolve_term_links_for_sitemap() ) {
            return [];
        }

        $terms = get_terms(
            [
                'taxonomy'   => $taxonomy,
                'hide_empty' => true,
                'orderby'    => 'name',
                'order'      => 'ASC',
            ]
        );

        if ( is_wp_error( $terms ) || empty( $terms ) ) {
            return [];
        }

        $out = [];
        foreach ( $terms as $term ) {
            $url = get_term_link( $term );
            if ( is_wp_error( $url ) || self::sitemap_exclusion_reason_for_url( $url, $taxonomy, 0 ) !== '' ) {
                continue;
            }
            if ( self::term_has_noindex_robots( (int) $term->term_id, $taxonomy ) ) {
                continue;
            }
            if ( self::classify_sitemap_term( $term, $taxonomy ) === $type ) {
                $out[] = $term;
            }
        }

        if ( $limit > 0 ) {
            $offset = max( 0, ( (int) $page - 1 ) * (int) $limit );
            return array_slice( $out, $offset, (int) $limit );
        }

        return $out;
    }

    private static function sitemap_author_items( $page = 1, $limit = 0 ) {
        $users = get_users(
            [
                'has_published_posts' => [ 'post' ],
                'fields'              => 'all',
                'orderby'             => 'display_name',
                'order'               => 'ASC',
            ]
        );

        if ( empty( $users ) ) {
            return [];
        }

        if ( $limit > 0 ) {
            $offset = max( 0, ( (int) $page - 1 ) * (int) $limit );
            return array_slice( $users, $offset, (int) $limit );
        }

        return $users;
    }


    private static function strip_image_sitemap_tags( $xml ) {
        $xml = (string) $xml;
        if ( $xml === '' ) {
            return '';
        }
        $xml = preg_replace( '/\s*<image:image\b[^>]*>.*?<\/image:image>/is', '', $xml );
        $xml = preg_replace( '/\s*<image:image\b[^>]*\/>/is', '', $xml );
        $xml = preg_replace( '/\s*<([a-z0-9_-]+:)?image\b[^>]*>.*?<\/([a-z0-9_-]+:)?image>/is', '', $xml );
        $xml = preg_replace( '/\s*<image:[a-z0-9_-]+\b[^>]*>.*?<\/image:[a-z0-9_-]+>/is', '', $xml );
        $xml = preg_replace( '/\s*<image:[a-z0-9_-]+\b[^>]*\/>/is', '', $xml );
        $xml = preg_replace( '/\s+xmlns:image=("|\')[^"\']+\1/i', '', $xml );
        return $xml;
    }

    private static function append_sitemap_url_xml( &$xml, $loc, $lastmod = '', $priority = '', $changefreq = '' ) {
        $reason = self::sitemap_exclusion_reason_for_url( $loc );
        if ( $reason !== '' ) {
            return;
        }

        self::apply_manual_sitemap_override_values( $loc, $lastmod, $priority, $changefreq );

        $xml .= '<url>';
        $xml .= '<loc>' . esc_url( $loc ) . '</loc>';
        if ( $lastmod !== '' ) {
            $xml .= '<lastmod>' . esc_html( $lastmod ) . '</lastmod>';
        }
        if ( $changefreq !== '' ) {
            $xml .= '<changefreq>' . esc_html( $changefreq ) . '</changefreq>';
        }
        if ( $priority !== '' ) {
            $xml .= '<priority>' . esc_html( $priority ) . '</priority>';
        }
        $xml .= '</url>';
    }

    private static function parse_id_list($val) {
        if (is_string($val)) {
            $val = trim($val);
            if ($val === '') return [];
            $parts = preg_split('/[^0-9]+/', $val);
            return array_values(array_filter(array_map('intval', $parts)));
        }
        if (is_array($val)) {
            return array_values(array_filter(array_map('intval', $val)));
        }
        return [];
    }

    private static function deep_get($arr, $path) {
        if (!is_array($arr)) return null;
        $cur = $arr;
        foreach ($path as $k) {
            if (!is_array($cur) || !array_key_exists($k, $cur)) return null;
            $cur = $cur[$k];
        }
        return $cur;
    }

    /* =========================================================
     * NEW: MYAIO Sitemap Server (auto-enabled by this file)
     * ========================================================= */

    public static function boot() {
        // Keep boot/activation lightweight. Older patched builds tried to crawl,
        // parse, and rewrite sitemap files during plugins_loaded, which can fatal
        // on activation on hosts with strict limits. The actual legacy discovery
        // is done by the installer/deferred migration from sitemap_index.xml.
        $build_version = '2026-05-23-limited-page-blog-post-meta-v10';
        if ( get_option( 'myaio_sitemap_build_version' ) !== $build_version ) {
            update_option( 'myaio_sitemap_build_version', $build_version, false );
            update_option( self::SITEMAP_FLUSH_FLAG, 1, false );
            update_option( 'myaio_primary_sitemap_url', esc_url_raw( home_url( '/sitemap.xml' ) ), false );
            update_option( 'myaio_sac_robots_sitemap_url', esc_url_raw( home_url( '/sitemap.xml' ) ), false );

            $settings = get_option( self::SITEMAP_OPTION, [] );
            if ( ! is_array( $settings ) ) {
                $settings = [];
            }
            $settings['enabled']               = true;
            $settings['configured']            = true;
            $settings['root_sitemap_redirect'] = false;
            $settings['root_sitemap_target']   = 'sitemap.xml';
            $settings['include_lastmod']       = true;
            if ( empty( $settings['include_post_types'] ) || ! is_array( $settings['include_post_types'] ) ) {
                $settings['include_post_types'] = self::default_public_post_types();
            }
            update_option( self::SITEMAP_OPTION, $settings, false );
        }

        // Register rewrite/query vars + serve XML
        add_action('init', [__CLASS__, 'register_sitemap_rewrites']);
        add_action('template_redirect', [__CLASS__, 'maybe_serve_sitemap']);

        // Print migrated JSON-LD schemas as clean script tags with no Rank Math/Yoast class attributes.
        // Remove this line if your schema-markup.php already outputs _myaio_custom_schema.
        // schema-markup.php owns frontend schema output and prints one clean JSON-LD tag.
        // add_action('wp_head', [__CLASS__, 'output_migrated_schema'], 1);

        // Keep the physical /sitemap.xml file in sync when it exists or can be written.
        // This prevents an old static sitemap.xml from overriding the virtual MYAIO sitemap.
        add_action('init', [__CLASS__, 'sync_root_sitemap_file'], 98);

        // Flush rewrite rules once after migration/update so stale sitemap_index.xml rules are removed.
        add_action('init', function() {
            if ((int) get_option(self::SITEMAP_FLUSH_FLAG, 0) === 1) {
                delete_option(self::SITEMAP_FLUSH_FLAG);
                if (function_exists('flush_rewrite_rules')) {
                    flush_rewrite_rules(false);
                }
            }
        }, 99);
    }

    public static function register_sitemap_rewrites() {
        // Root sitemap.xml serves the MYAIO sitemap index directly. No sitemap redirects.
        // Accept optional trailing slash so /sitemap.xml and /sitemap.xml/ are identical.
        add_rewrite_rule('^sitemap\.xml/?$', 'index.php?myaio_sitemap=index', 'top');

        // Disable the old /sitemap_index.xml endpoint. MYAIO's canonical sitemap is /sitemap.xml only.
        add_rewrite_rule('^sitemap_index\.xml/?$', 'index.php?myaio_sitemap_disabled=1', 'top');

        // Post type and taxonomy sitemaps:
        // - post-sitemap.xml / page-sitemap.xml / product-sitemap.xml
        // - category-sitemap.xml
        // - post-sitemap1.xml (Yoast-style paging)
        add_rewrite_rule('^([a-z0-9\-_]+)-sitemap([0-9]+)?\.xml/?$', 'index.php?myaio_sitemap=$matches[1]&myaio_sitemap_page=$matches[2]', 'top');

        add_filter('query_vars', function($vars) {
            $vars[] = 'myaio_sitemap';
            $vars[] = 'myaio_sitemap_page';
            $vars[] = 'myaio_sitemap_disabled';
            return $vars;
        });
    }

    public static function maybe_serve_sitemap() {
        if ( (int) get_query_var('myaio_sitemap_disabled') === 1 ) {
            status_header(404);
            nocache_headers();
            header('Content-Type: text/plain; charset=' . get_bloginfo('charset'), true);
            echo 'MYAIO sitemap is available at /sitemap.xml';
            exit;
        }

        $which = get_query_var('myaio_sitemap');
        if (!$which) return;

        $settings = get_option(self::SITEMAP_OPTION, []);
        if (!is_array($settings)) $settings = [];

        $enabled = isset($settings['enabled']) ? (bool)$settings['enabled'] : true;
        if (!$enabled) {
            status_header(404);
            exit;
        }

        // /sitemap.xml is served directly above; no sitemap redirects are performed.

        nocache_headers();
        header('Content-Type: application/xml; charset=' . get_bloginfo('charset'), true);

        $xml_output = '';
        if ($which === 'index') {
            $xml_output = self::render_sitemap_index( $settings );
        } else {
            $page = get_query_var('myaio_sitemap_page');
            $page = ($page === '' || $page === null) ? 1 : (int)$page;
            if ($page < 1) $page = 1;
            $xml_output = self::inject_manual_sitemap_overrides_into_urlset( self::render_post_type_sitemap($which, $page, $settings), $which );
        }

        // Remove xml-stylesheet processing instruction if present (from RankMath or other SEO plugins)
        $xml_output = preg_replace('/<\?xml-stylesheet[^?]*\?>\s*/i', '', $xml_output);

        echo $xml_output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML is generated/escaped in renderer.
        exit;
    }

    public static function sync_root_sitemap_file() {
        if ( is_admin() || ( defined('WP_CLI') && WP_CLI ) ) {
            // Good places to update physical files without slowing normal frontend requests.
        } elseif ( ! (int) get_option( self::SITEMAP_FLUSH_FLAG, 0 ) ) {
            return;
        }

        $settings = get_option( self::SITEMAP_OPTION, [] );
        if ( ! is_array( $settings ) ) {
            $settings = [];
        }

        $enabled = isset( $settings['enabled'] ) ? (bool) $settings['enabled'] : true;
        if ( ! $enabled ) {
            return;
        }

        // Never build physical sitemap files before rewrite is initialized.
        // This protects activation/admin boot from get_term_link() fatals.
        if ( ! did_action( 'init' ) || ! self::can_resolve_term_links_for_sitemap() ) {
            update_option( self::SITEMAP_FLUSH_FLAG, 1, false );
            return;
        }

        $allowed_types = self::preferred_sitemap_index_types( $settings );
        $root_xml      = self::render_sitemap_index( $settings );
        if ( trim( $root_xml ) !== '' ) {
            self::write_sitemap_file_if_possible( trailingslashit( ABSPATH ) . 'sitemap.xml', $root_xml );
        }

        // Write only the child sitemap files that existed in the migrated parent
        // sitemap (or the safe fallback post/page pair). This prevents stale cPanel
        // files such as category-sitemap.xml, author-sitemap.xml, and image-sitemap.xml
        // from being served after migration.
        foreach ( $allowed_types as $type ) {
            $filename = self::sitemap_child_filename_for_type( $type );
            if ( $filename === '' ) {
                continue;
            }
            $xml = self::inject_manual_sitemap_overrides_into_urlset( self::render_post_type_sitemap( $type, 1, $settings ), $type );
            if ( trim( $xml ) !== '' ) {
                self::write_sitemap_file_if_possible( trailingslashit( ABSPATH ) . $filename, $xml );
            }
        }

        $known_files = [
            'sitemap_index.xml', 'wp-sitemap.xml', 'category-sitemap.xml', 'post_tag-sitemap.xml',
            'author-sitemap.xml', 'image-sitemap.xml', 'news-sitemap.xml', 'video-sitemap.xml',
            'product-sitemap.xml', 'service-sitemap.xml', 'location-sitemap.xml', 'faq-sitemap.xml',
            'testimonial-sitemap.xml', 'legal-sitemap.xml', 'pagination-sitemap.xml',
        ];

        foreach ( $known_files as $file ) {
            $type = self::sitemap_type_from_sitemap_url( home_url( '/' . $file ) );
            if ( $type !== '' && in_array( $type, $allowed_types, true ) ) {
                continue;
            }
            $path = trailingslashit( ABSPATH ) . $file;
            if ( file_exists( $path ) && wp_is_writable( $path ) ) {
                @unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
            }
        }
    }

    private static function write_sitemap_file_if_possible( $path, $xml ) {
        $path = (string) $path;
        $xml  = (string) $xml;
        if ( $path === '' || trim( $xml ) === '' ) {
            return false;
        }
        if ( file_exists( $path ) && ! wp_is_writable( $path ) ) {
            return false;
        }
        if ( ! file_exists( $path ) && ! wp_is_writable( dirname( $path ) ) ) {
            return false;
        }
        $current = file_exists( $path ) ? (string) file_get_contents( $path ) : '';
        if ( trim( $current ) === trim( $xml ) ) {
            return true;
        }
        $xml = self::strip_image_sitemap_tags( $xml );
        return false !== file_put_contents( $path, $xml ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    }

    private static function render_sitemap_index($settings) {
        $max = isset($settings['max_urls_per_sitemap']) ? max(1, (int)$settings['max_urls_per_sitemap']) : 2000;

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        foreach ( self::preferred_sitemap_index_types( $settings ) as $type ) {
            if ( ! self::sitemap_type_allowed_in_index( $type, $settings ) ) {
                continue;
            }

            $legacy_total = self::legacy_child_sitemap_url_count( $type );
            $total = 0;
            $lastmod = null;

            if ( in_array( $type, [ 'category', 'tag' ], true ) ) {
                $generated_total = self::can_resolve_term_links_for_sitemap() ? count( self::sitemap_term_items_for_type( $type, $settings ) ) : 0;
                $total = max( $legacy_total, $generated_total );
                if ( $legacy_total > 0 ) {
                    $lastmod = self::legacy_child_sitemap_lastmod( $type );
                }
            } elseif ( $type === 'author' ) {
                $generated_total = count( self::sitemap_author_items() );
                $total = max( $legacy_total, $generated_total );
                if ( $legacy_total > 0 ) {
                    $lastmod = self::legacy_child_sitemap_lastmod( $type );
                }
            } else {
                $ids = self::sitemap_post_ids_for_type( $type, $settings );
                $generated_total = count( $ids );
                $total = max( $legacy_total, $generated_total );
                if ( ! empty( $ids ) ) {
                    $lastmod = get_post_modified_time( 'c', true, (int) $ids[0] );
                } elseif ( $legacy_total > 0 ) {
                    $lastmod = self::legacy_child_sitemap_lastmod( $type );
                }
            }

            if ( $total <= 0 ) {
                continue;
            }

            $pages = (int) ceil( $total / $max );
            $filename = self::sitemap_child_filename_for_type( $type );
            if ( $filename === '' ) {
                continue;
            }

            for ( $p = 1; $p <= $pages; $p++ ) {
                if ( $legacy_total > 0 && $pages === 1 ) {
                    $loc = home_url( '/' . $filename );
                } else {
                    $loc = home_url( '/' . rawurlencode( $type ) . '-sitemap' . ( $pages > 1 ? $p : '' ) . '.xml' );
                }
                $xml .= '<sitemap>';
                $xml .= '<loc>' . esc_url( $loc ) . '</loc>';
                if ( ! empty( $lastmod ) && ( ! isset( $settings['include_lastmod'] ) || $settings['include_lastmod'] ) ) {
                    $xml .= '<lastmod>' . esc_html( $lastmod ) . '</lastmod>';
                }
                $xml .= '</sitemap>';
            }
        }

        $xml .= '</sitemapindex>';
        $xml .= "\n" . '<!-- XML Sitemap generated by MYAIO SEO Plugin. Canonical root: /sitemap.xml -->';
        return $xml;
    }

    private static function render_post_type_sitemap($post_type, $page, $settings) {
        $type = sanitize_key( $post_type );

        if ( ( ! in_array( $type, self::sitemap_url_types(), true ) && ! post_type_exists( $type ) ) || ! self::sitemap_type_allowed_in_index( $type, $settings ) ) {
            status_header( 404 );
            return '';
        }

        $legacy_body = self::legacy_child_sitemap_body_for_type( $type );
        $use_legacy_body = ( $legacy_body !== '' && (int) $page === 1 );

        $max = isset( $settings['max_urls_per_sitemap'] ) ? max( 1, (int) $settings['max_urls_per_sitemap'] ) : 2000;

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        if ( in_array( $type, [ 'category', 'tag' ], true ) ) {
            $term_items = self::sitemap_term_items_for_type( $type, $settings );
            $total = count( $term_items );

            // If this taxonomy sitemap was migrated from Rank Math, serve that
            // backup even when current term-link generation is unavailable or
            // the present indexability settings would otherwise hide it.
            if ( $total <= 0 && $use_legacy_body ) {
                return self::enrich_legacy_child_sitemap_xml( $legacy_body, $type );
            }

            if ( $total <= 0 || ( $page - 1 ) * $max >= $total ) {
                status_header( 404 );
                return '';
            }

            $terms = self::sitemap_term_items_for_type( $type, $settings, $page, $max );
            foreach ( $terms as $term ) {
                $loc = get_term_link( $term );
                if ( is_wp_error( $loc ) || empty( $loc ) || self::is_manually_sitemap_excluded_url( $loc ) ) {
                    continue;
                }

                self::append_sitemap_url_xml(
                    $xml,
                    $loc,
                    '',
                    self::sitemap_priority_for_type( $type, $loc, 0 ),
                    self::sitemap_changefreq_for_type( $type, 0, $loc )
                );
            }

            $xml .= '</urlset>';
            if ( $use_legacy_body ) {
                foreach ( self::extract_sitemap_urls_from_xml( $xml ) as $generated_url ) {
                    $legacy_body = self::append_missing_url_to_legacy_sitemap_xml( $legacy_body, $generated_url, '', self::sitemap_priority_for_type( $type, $generated_url, 0 ), self::sitemap_changefreq_for_type( $type, 0, $generated_url ) );
                }
                return self::enrich_legacy_child_sitemap_xml( $legacy_body, $type );
            }
            return $xml;
        }

        if ( $type === 'author' ) {
            $total = count( self::sitemap_author_items() );
            if ( $total <= 0 || ( $page - 1 ) * $max >= $total ) {
                status_header( 404 );
                return '';
            }

            $authors = self::sitemap_author_items( $page, $max );
            foreach ( $authors as $author ) {
                $loc = get_author_posts_url( (int) $author->ID );
                if ( empty( $loc ) ) {
                    continue;
                }

                self::append_sitemap_url_xml(
                    $xml,
                    $loc,
                    '',
                    self::sitemap_priority_for_type( 'author', $loc, 0 ),
                    self::sitemap_changefreq_for_type( 'author', 0, $loc )
                );
            }

            $xml .= '</urlset>';
            if ( $use_legacy_body ) {
                foreach ( self::extract_sitemap_urls_from_xml( $xml ) as $generated_url ) {
                    $legacy_body = self::append_missing_url_to_legacy_sitemap_xml( $legacy_body, $generated_url, '', self::sitemap_priority_for_type( 'author', $generated_url, 0 ), self::sitemap_changefreq_for_type( 'author', 0, $generated_url ) );
                }
                return self::enrich_legacy_child_sitemap_xml( $legacy_body, $type );
            }
            return $xml;
        }

        $all_ids = self::sitemap_post_ids_for_type( $type, $settings );
        $total   = count( $all_ids );

        // For migrated child sitemaps, page 1 must always preserve the migrated
        // legacy URLs first. This is especially important for page-sitemap.xml:
        // old Rank Math URLs remain, then live indexable WP pages are appended.
        if ( $total <= 0 || ( $page - 1 ) * $max >= $total ) {
            if ( $use_legacy_body && (int) $page === 1 ) {
                return self::enrich_legacy_child_sitemap_xml( $legacy_body, $type );
            }
            status_header( 404 );
            return '';
        }

        $ids = array_slice( $all_ids, max( 0, ( (int) $page - 1 ) * $max ), $max );
        foreach ( $ids as $pid ) {
            $loc = get_permalink( $pid );
            if ( ! $loc || self::is_manually_sitemap_excluded_url( $loc ) ) {
                continue;
            }

            $lastmod = '';
            if ( ! isset( $settings['include_lastmod'] ) || $settings['include_lastmod'] ) {
                $lm = get_post_modified_time( 'c', true, $pid );
                if ( $lm ) {
                    $lastmod = $lm;
                }
            }

            self::append_sitemap_url_xml(
                $xml,
                $loc,
                $lastmod,
                self::sitemap_priority_for_type( $type, $loc, $pid ),
                self::sitemap_changefreq_for_type( $type, $pid, $loc )
            );
        }

        $xml .= '</urlset>';
        if ( $use_legacy_body ) {
            foreach ( $ids as $pid ) {
                $loc = get_permalink( $pid );
                if ( ! $loc || self::is_manually_sitemap_excluded_url( $loc ) ) {
                    continue;
                }
                $lastmod = '';
                if ( ! isset( $settings['include_lastmod'] ) || $settings['include_lastmod'] ) {
                    $lm = get_post_modified_time( 'c', true, $pid );
                    if ( $lm ) {
                        $lastmod = $lm;
                    }
                }
                $legacy_body = self::append_missing_url_to_legacy_sitemap_xml(
                    $legacy_body,
                    $loc,
                    $lastmod,
                    self::sitemap_priority_for_type( $type, $loc, $pid ),
                    self::sitemap_changefreq_for_type( $type, $pid, $loc )
                );
            }
            return self::enrich_legacy_child_sitemap_xml( $legacy_body, $type );
        }
        return $xml;
    }

    private static function render_taxonomy_sitemap( $taxonomy, $page, $settings ) {
        $taxonomies = self::filter_allowed_sitemap_taxonomies(
            isset( $settings['include_taxonomies'] ) && is_array( $settings['include_taxonomies'] )
                ? $settings['include_taxonomies']
                : [ 'category' ]
        );

        if ( ! in_array( $taxonomy, $taxonomies, true ) || ! taxonomy_exists( $taxonomy ) ) {
            status_header( 404 );
            return '';
        }

        $max    = isset( $settings['max_urls_per_sitemap'] ) ? max( 1, (int) $settings['max_urls_per_sitemap'] ) : 2000;
        $offset = max( 0, ( (int) $page - 1 ) * $max );
        $total  = self::count_terms_for_sitemap( $taxonomy );

        if ( $total <= 0 || $offset >= $total ) {
            status_header( 404 );
            return '';
        }

        $terms = get_terms(
            [
                'taxonomy'   => $taxonomy,
                'hide_empty' => true,
                'number'     => $max,
                'offset'     => $offset,
                'orderby'    => 'name',
                'order'      => 'ASC',
            ]
        );

        if ( is_wp_error( $terms ) || empty( $terms ) ) {
            status_header( 404 );
            return '';
        }

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        foreach ( $terms as $term ) {
            $loc = get_term_link( $term );
            if ( is_wp_error( $loc ) || empty( $loc ) || self::is_manually_sitemap_excluded_url( $loc ) ) {
                continue;
            }

            $xml .= '<url>';
            $xml .= '<loc>' . esc_url( $loc ) . '</loc>';
            $xml .= '</url>';
        }

        $xml .= '</urlset>';
        return $xml;
    }

    private static function count_terms_for_sitemap( $taxonomy ) {
        if ( ! taxonomy_exists( $taxonomy ) ) {
            return 0;
        }

        $count = wp_count_terms(
            [
                'taxonomy'   => $taxonomy,
                'hide_empty' => true,
            ]
        );

        if ( is_wp_error( $count ) ) {
            return 0;
        }

        return (int) $count;
    }

    private static function count_posts_for_sitemap( $post_type, $settings ) {
        $exclude_ids = isset( $settings['exclude_post_ids'] ) && is_array( $settings['exclude_post_ids'] )
            ? array_values( array_filter( array_map( 'intval', $settings['exclude_post_ids'] ) ) )
            : [];

        // Always use WP_Query (not wp_count_posts) so we can exclude noindex posts from the count.
        // wp_count_posts() has no meta_query support — it would over-count and generate phantom paginated sitemaps.
        $args = [
            'post_type'      => $post_type,
            'post_status'    => 'publish',
            'fields'         => 'ids',
            'posts_per_page' => 1,
            'no_found_rows'  => false,
            // Exclude posts where MYAIO robots contains 'noindex'.
            // We use a NOT EXISTS + NOT LIKE pair so posts with no meta (default indexable) are included.
            'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                'relation' => 'OR',
                [
                    'key'     => '_myaio_seo_robots',
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key'     => '_myaio_seo_robots',
                    'value'   => 'noindex',
                    'compare' => 'NOT LIKE',
                ],
            ],
        ];

        if ( ! empty( $exclude_ids ) ) {
            $args['post__not_in'] = $exclude_ids; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
        }

        $q = new WP_Query( $args );
        return (int) $q->found_posts;
    }
    private static function latest_modified_for_post_type( $post_type, $settings ) {
        $exclude_ids = isset( $settings['exclude_post_ids'] ) && is_array( $settings['exclude_post_ids'] )
            ? array_values( array_filter( array_map( 'intval', $settings['exclude_post_ids'] ) ) )
            : [];

        $args = [
            'post_type'           => $post_type,
            'post_status'         => 'publish',
            'fields'              => 'ids',
            'posts_per_page'      => 1,
            'orderby'             => 'modified',
            'order'               => 'DESC',
            'no_found_rows'       => true,
            'ignore_sticky_posts' => true,
        ];

        if ( ! empty( $exclude_ids ) ) {
            $args['post__not_in'] = $exclude_ids; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
        }

        $ids = get_posts( $args );
        if ( empty( $ids ) ) {
            return null;
        }

        $id = (int) $ids[0];
        // 'c' gives ISO-8601; true for GMT.
        return get_post_modified_time( 'c', true, $id );
    }
}
/**
 * AUTO-BOOTSTRAP
 * This makes sitemap serving work just by replacing this file (no other code changes needed).
 */

