<?php
/**
 * MYAIO Schema Markup API.
 *
 * 1. GET all pages/posts schema markup.
 * 2. GET single URL schema markup.
 * 3. INSERT/REPLACE schema markup.
 * 4. On frontend, remove ALL existing application/ld+json scripts from the final rendered page
 *    and output only MYAIO schema to prevent duplication from any schema plugin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once plugin_dir_path( __FILE__ ) . '../includes/sac-utils.php';

/**
 * Encode schema JSON with the shortest exact float representation.
 *
 * PHP's json_encode() prints floats using the server's serialize_precision
 * setting. Some hosts still use an old value, which turns 44.090544 into
 * 44.09054400000000129011823446489870548248291015625. Instead of changing
 * that setting, floats are formatted here with the fewest digits that still
 * convert back to exactly the same number, then put back into the JSON.
 */
if ( ! function_exists( 'myaio_schema_format_float' ) ) {
	function myaio_schema_format_float( $value ) {
		$value = (float) $value;
		if ( is_nan( $value ) || is_infinite( $value ) ) {
			return 'null';
		}
		for ( $precision = 1; $precision <= 17; $precision++ ) {
			$text = str_replace( ',', '.', sprintf( '%.' . $precision . 'G', $value ) );
			if ( (float) $text === $value ) {
				return $text;
			}
		}
		return str_replace( ',', '.', sprintf( '%.17G', $value ) );
	}
}

if ( ! function_exists( 'myaio_schema_json_encode' ) ) {
	function myaio_schema_json_encode( $data, $flags = 0 ) {
		$floats = array();
		$token  = 'myaio_f_' . wp_generate_password( 12, false, false ) . '_';

		$walk = static function ( $item ) use ( &$walk, &$floats, $token ) {
			if ( is_float( $item ) ) {
				$key            = $token . count( $floats );
				$floats[ $key ] = myaio_schema_format_float( $item );
				return $key;
			}
			if ( is_array( $item ) ) {
				foreach ( $item as $k => $v ) {
					$item[ $k ] = $walk( $v );
				}
			}
			return $item;
		};

		$json = wp_json_encode( $walk( $data ), $flags );
		if ( ! is_string( $json ) || empty( $floats ) ) {
			return $json;
		}

		$search  = array();
		$replace = array();
		foreach ( $floats as $key => $number ) {
			$search[]  = '"' . $key . '"';
			$replace[] = $number;
		}
		return str_replace( $search, $replace, $json );
	}
}

/**
 * The REST server encodes responses itself, so GET /schema-markup would still
 * show long floats inside "decoded". For this route only, send the same data
 * encoded with myaio_schema_json_encode(). Status and headers are already set
 * by WordPress at this point.
 */
add_filter(
	'rest_pre_serve_request',
	function ( $served, $result, $request, $server ) {
		if ( $served || ! ( $request instanceof WP_REST_Request ) || ! ( $result instanceof WP_HTTP_Response ) ) {
			return $served;
		}
		if ( 0 !== strpos( (string) $request->get_route(), '/myaio/v1/schema-markup' ) || 'HEAD' === $request->get_method() ) {
			return $served;
		}
		if ( isset( $_GET['_jsonp'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check; leave JSONP to core.
			return $served;
		}

		$data = ( $server instanceof WP_REST_Server )
			? $server->response_to_data( $result, false )
			: $result->get_data();

		$json = myaio_schema_json_encode( $data );
		if ( ! is_string( $json ) ) {
			return $served;
		}

		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response body.
		return true;
	},
	10,
	4
);

add_action(
	'rest_api_init',
	function () {

		/**
		 * GET SCHEMA MARKUP
		 *
		 * Optional:
		 * ?url=https://example.com/about
		 */
		register_rest_route(
			'myaio/v1',
			'/schema-markup',
			array(
				'methods'             => 'GET',
				'callback'            => 'myaio_get_schema_markup',
				'permission_callback' => 'myaio_sac_rest_permission_check',
			)
		);

		/**
		 * INSERT / UPDATE SCHEMA
		 */
		register_rest_route(
			'myaio/v1',
			'/schema-markup',
			array(
				'methods'             => 'POST',
				'callback'            => 'myaio_insert_schema_markup',
				'permission_callback' => 'myaio_sac_rest_permission_check',
				'args'                => array(
					'url'    => array(
						'required'          => true,
						'sanitize_callback' => 'esc_url_raw',
					),
					'schema' => array(
						'required' => true,
					),
				),
			)
		);
	}
);

/**
 * Recursively process schema array:
 * - Keep areaServed value as-is (do not override)
 * - Cast all 'position' values to integers
 * - Remove 'availability' from Offer nodes inside Service type nodes
 */
function myaio_strip_area_served( $data ) {
	if ( ! is_array( $data ) ) {
		return $data;
	}
	if ( isset( $data['position'] ) ) {
		$data['position'] = (int) $data['position'];
	}
	// Remove availability from Offer inside a Service node
	if ( isset( $data['@type'] ) && $data['@type'] === 'Service' ) {
		if ( isset( $data['offers'] ) && is_array( $data['offers'] ) ) {
			unset( $data['offers']['availability'] );
		}
	}
	foreach ( $data as $key => $value ) {
		if ( $key === 'areaServed' || $key === 'position' ) {
			continue;
		}
		$data[ $key ] = myaio_strip_area_served( $value );
	}
	return $data;
}

/**
 * =========================================================
 * GET SCHEMA MARKUP
 * =========================================================
 */
function myaio_get_schema_markup( WP_REST_Request $request ) {

	$url = esc_url_raw( $request->get_param( 'url' ) );

	// SINGLE URL.
	if ( ! empty( $url ) ) {
		$record = myaio_extract_schema_from_url( $url );

		return rest_ensure_response(
			array(
				'success' => true,
				'count'   => 1,
				'data'    => array( $record ),
			)
		);
	}

	// ALL POST-BACKED CONTENT. Keep posts/pages and include WooCommerce products when present.
	$post_types = array( 'post', 'page' );
	if ( post_type_exists( 'product' ) ) {
		$post_types[] = 'product';
	}

	$posts = get_posts(
		array(
			'post_type'      => $post_types,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
		)
	);

	$results = array();

	foreach ( $posts as $post ) {
		$results[] = myaio_extract_schema_from_url( get_permalink( $post->ID ) );
	}

	// WooCommerce product category/tag/attribute/plugin taxonomy archives.
	if ( function_exists( 'myaio_sac_get_product_taxonomies_for_resolution' ) ) {
		foreach ( myaio_sac_get_product_taxonomies_for_resolution() as $taxonomy ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
				)
			);

			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}

			foreach ( (array) $terms as $term ) {
				$link = get_term_link( $term );
				if ( is_wp_error( $link ) || empty( $link ) ) {
					continue;
				}
				$results[] = myaio_extract_schema_from_url( $link );
			}
		}
	}

	return rest_ensure_response(
		array(
			'success' => true,
			'count'   => count( $results ),
			'data'    => $results,
		)
	);
}

/**
 * =========================================================
 * EXTRACT SCHEMA FROM URL
 * =========================================================
 */
function myaio_extract_schema_from_url( $url ) {

	$response = wp_remote_get(
		$url,
		array(
			'timeout'     => 20,
			'redirection' => 5,
			'user-agent'  => 'MYAIO Schema Markup API/' . ( defined( 'MYAIO_SAC_VERSION' ) ? MYAIO_SAC_VERSION : '1.0' ),
		)
	);

	if ( is_wp_error( $response ) ) {
		return array(
			'url'     => $url,
			'success' => false,
			'error'   => $response->get_error_message(),
		);
	}

	$html = (string) wp_remote_retrieve_body( $response );

	/*
	 * Extract JSON-LD from the rendered HTML.
	 * Do not rely only on DOMDocument/head parsing here: some hosts do not have the DOM extension
	 * enabled, and some optimizers/minifiers can move or rewrite script tags. The API should report
	 * schema whenever application/ld+json exists anywhere in the rendered response.
	 */
	$matches = array();
	preg_match_all(
		'/<script\b[^>]*type\s*=\s*["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is',
		$html,
		$matches
	);

	$schemas = array();

	if ( ! empty( $matches[1] ) ) {
		foreach ( $matches[1] as $schema ) {
			$schema  = trim( html_entity_decode( $schema, ENT_QUOTES, get_bloginfo( 'charset' ) ) );
			$decoded = json_decode( $schema, true );

			$schemas[] = array(
				'raw'     => $schema,
				'decoded' => JSON_ERROR_NONE === json_last_error() ? $decoded : null,
			);
		}
	}

	$context = function_exists( 'myaio_sac_resolve_url_to_content_context' ) ? myaio_sac_resolve_url_to_content_context( $url ) : array();
	$post_id = ! empty( $context['post_id'] ) ? absint( $context['post_id'] ) : 0;

	// url_to_postid() can miss the homepage on some permalink/front-page setups.
	if ( ! $post_id ) {
		$home_url = trailingslashit( home_url() );
		$check_url = trailingslashit( strtok( $url, '?' ) );

		if ( $home_url === $check_url ) {
			$front_page_id = (int) get_option( 'page_on_front' );
			if ( $front_page_id ) {
				$post_id = $front_page_id;
			}
		}
	}

	/*
	 * If the rendered request is blocked/cached/minified and no script is found, still return
	 * the schema saved by MYAIO for this URL. This makes the API reflect what the plugin owns.
	 */
	if ( empty( $schemas ) && $post_id ) {
		$saved_schema = get_post_meta( $post_id, '_myaio_custom_schema', true );

		if ( ! empty( $saved_schema ) && is_string( $saved_schema ) ) {
			$decoded = json_decode( $saved_schema, true );

			if ( JSON_ERROR_NONE === json_last_error() && ! empty( $decoded ) ) {
				$schemas[] = array(
					'raw'     => $saved_schema,
					'decoded' => $decoded,
					'source'  => 'post_meta',
				);
			}
		}
	}

	return array(
		'success'      => true,
		'post_id'      => $post_id,
		'term_id'      => ! empty( $context['term_id'] ) ? absint( $context['term_id'] ) : 0,
		'taxonomy'     => ! empty( $context['taxonomy'] ) ? (string) $context['taxonomy'] : '',
		'object_type'  => ! empty( $context['type'] ) ? (string) $context['type'] : ( $post_id ? 'post' : '' ),
		'url'          => $url,	
		'title'        => ! empty( $context['type'] ) && $context['type'] !== 'none' && function_exists( 'myaio_sac_get_content_context_title' ) ? myaio_sac_get_content_context_title( $context ) : '',
		'type'         => ! empty( $context['type'] ) && $context['type'] !== 'none' && function_exists( 'myaio_sac_get_content_context_type' ) ? myaio_sac_get_content_context_type( $context ) : '',
		'schemas'      => array_map(
			function( $s ) {
				if ( isset( $s['decoded'] ) && is_array( $s['decoded'] ) ) {
					$s['decoded'] = myaio_strip_area_served( $s['decoded'] );
					$s['raw']     = myaio_schema_json_encode( $s['decoded'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
				}
				return $s;
			},
			$schemas
		),
		'schema_count' => count( $schemas ),
	);
}

/**
 * =========================================================
 * INSERT / REPLACE SCHEMA MARKUP
 * =========================================================
 */
function myaio_insert_schema_markup( WP_REST_Request $request ) {

	$url    = esc_url_raw( $request->get_param( 'url' ) );
	$schema = $request->get_param( 'schema' );

	if ( empty( $url ) ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'message' => 'URL is required.',
			),
			400
		);
	}

	$context = function_exists( 'myaio_sac_resolve_url_to_content_context' ) ? myaio_sac_resolve_url_to_content_context( $url ) : array();
	if ( empty( $context['type'] ) || $context['type'] === 'none' ) {
		$post_id = function_exists( 'myaio_sac_resolve_url_to_post_id' ) ? myaio_sac_resolve_url_to_post_id( $url ) : url_to_postid( $url );
		$context = $post_id && function_exists( 'myaio_sac_make_post_content_context' ) ? myaio_sac_make_post_content_context( $post_id ) : array();
	}

	if ( empty( $context['type'] ) || $context['type'] === 'none' ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'message' => 'Supported post/page/product/term archive not found.',
			),
			404
		);
	}

	$post_id = ! empty( $context['post_id'] ) ? absint( $context['post_id'] ) : 0;

	$normalized_schema = myaio_normalize_schema_payload( $schema );

	if ( is_wp_error( $normalized_schema ) ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'message' => $normalized_schema->get_error_message(),
			),
			400
		);
	}

	$schema_json = myaio_schema_json_encode(
		$normalized_schema,
		JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
	);

	if ( ! is_string( $schema_json ) || '' === $schema_json ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'message' => 'Schema could not be encoded as JSON.',
			),
			500
		);
	}

	// Backup currently rendered schema before replacing.
	$current = myaio_extract_schema_from_url( $url );
	if ( ! empty( $current['schemas'] ) ) {
		myaio_sac_update_content_meta(
			$context,
			'_myaio_schema_replace_backup',
			array(
				'url'          => $url,
				'schema_count' => count( $current['schemas'] ),
				'schemas'      => $current['schemas'],
				'backed_up_at' => gmdate( 'c' ),
			)
		);
	}

	// Best-effort: remove known provider post-meta schema settings for post-backed content.
	if ( $post_id > 0 ) {
		myaio_remove_known_provider_schema_meta( $post_id );
	}

	/*
	 * WordPress unslashes metadata before storing it. JSON containing quoted text
	 * (for example, \"best\") therefore has to be pre-slashed or it will be saved
	 * as invalid JSON. Do not delete the previous value first: update it in place
	 * and verify the persisted value before reporting success.
	 */
	myaio_sac_update_content_meta(
		$context,
		'_myaio_custom_schema',
		wp_slash( $schema_json )
	);

	$saved_schema = myaio_sac_get_content_meta( $context, '_myaio_custom_schema', true );
	if ( ! is_string( $saved_schema ) || $saved_schema !== $schema_json ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'message' => 'Schema could not be persisted. The previously stored MYAIO schema was left unchanged where possible.',
			),
			500
		);
	}

	return rest_ensure_response(
		array(
			'success'      => true,
			'message'      => 'Schema markup inserted successfully. All rendered JSON-LD from other plugins will be stripped on frontend output.',
			'post_id'      => $post_id,
				'term_id'      => ! empty( $context['term_id'] ) ? absint( $context['term_id'] ) : 0,
				'taxonomy'     => ! empty( $context['taxonomy'] ) ? (string) $context['taxonomy'] : '',
				'object_type'  => ! empty( $context['type'] ) ? (string) $context['type'] : 'post',
			'url'          => $url,
			'schema_count' => is_array( $normalized_schema ) && myaio_is_list_array( $normalized_schema ) ? count( $normalized_schema ) : 1,
		)
	);
}

/**
 * Accept object, array of objects, or JSON string.
 */
function myaio_normalize_schema_payload( $schema ) {

	if ( is_string( $schema ) ) {
		$decoded = json_decode( wp_unslash( $schema ), true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error( 'invalid_schema_json', 'Schema must be valid JSON.' );
		}
		$schema = $decoded;
	}

	if ( ! is_array( $schema ) || empty( $schema ) ) {
		return new WP_Error( 'invalid_schema', 'Schema must be a valid JSON object or array.' );
	}

	$schemas = myaio_is_list_array( $schema ) ? $schema : array( $schema );
	$schemas = myaio_dedupe_json_ld_schemas( $schemas );

	if ( empty( $schemas ) ) {
		return new WP_Error( 'invalid_schema', 'Schema must contain at least one valid JSON-LD object.' );
	}

	return $schemas;
}

/**
 * Best-effort only.
 * The real generic removal happens with output buffering below.
 */
function myaio_remove_known_provider_schema_meta( $post_id ) {

	$keys = array(
		// Rank Math.
		'rank_math_rich_snippet',
		'rank_math_schema_Builder',
		'rank_math_schema_Service',
		'rank_math_schema_Article',
		'rank_math_schema_BlogPosting',
		'rank_math_schema_Product',
		'rank_math_schema_FAQ',
		'rank_math_schema_HowTo',
		'rank_math_schema_LocalBusiness',
		'rank_math_schema_Recipe',
		'rank_math_schema_VideoObject',

		// Yoast.
		'_yoast_wpseo_schema_page_type',
		'_yoast_wpseo_schema_article_type',

		// AIOSEO.
		'_aioseo_schema',
		'_aioseo_schema_type',
		'_aioseo_schema_settings',

		// Common generic schema plugin custom meta keys.
		'_schema',
		'_schema_type',
		'_schema_json',
		'_schema_markup',
		'_structured_data',
	);

	foreach ( $keys as $key ) {
		delete_post_meta( $post_id, $key );
	}
}

/**
 * =========================================================
 * GENERIC FRONTEND REPLACER
 * =========================================================
 *
 * This is the important part.
 *
 * It removes ALL rendered:
 * <script type="application/ld+json">...</script>
 *
 * from the complete final page HTML, regardless of which plugin generated them.
 * Then it injects only the MYAIO schema before </head>.
 */
add_action(
	'template_redirect',
	function () {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_robots() || is_trackback() ) {
			return;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}

		$context = function_exists( 'myaio_sac_get_current_content_context' )
			? myaio_sac_get_current_content_context( true )
			: array();

		if ( empty( $context['type'] ) || $context['type'] === 'none' ) {
			return;
		}

		$schema = function_exists( 'myaio_sac_get_content_meta' ) ? myaio_sac_get_content_meta( $context, '_myaio_custom_schema', true ) : '';

		if ( empty( $schema ) ) {
			return;
		}

		// Disable known SEO plugin JSON-LD early where possible.
		add_filter( 'wpseo_json_ld_output', '__return_false', 999 );
		add_filter( 'rank_math/json_ld', '__return_empty_array', 999 );
		add_filter( 'aioseo_schema_output', '__return_false', 999 );

		ob_start( 'myaio_replace_all_json_ld_with_custom_schema' );
	},
	0
);

/**
 * Buffer callback: remove every JSON-LD script and inject MYAIO schema.
 */
function myaio_replace_all_json_ld_with_custom_schema( $html ) {

	if ( ! is_string( $html ) || '' === $html ) {
		return $html;
	}

	$context = function_exists( 'myaio_sac_get_current_content_context' )
		? myaio_sac_get_current_content_context( true )
		: array();

	if ( empty( $context['type'] ) || $context['type'] === 'none' ) {
		return $html;
	}

	$schema_json = function_exists( 'myaio_sac_get_content_meta' ) ? myaio_sac_get_content_meta( $context, '_myaio_custom_schema', true ) : '';

	if ( empty( $schema_json ) || ! is_string( $schema_json ) ) {
		return $html;
	}

	$schema_html = myaio_build_schema_script_tags( $schema_json );

	if ( '' === $schema_html ) {
		return $html;
	}

	// Remove ALL application/ld+json scripts from complete page, no matter which plugin generated them.
	$html = preg_replace(
		'/<script\b(?=[^>]*type\s*=\s*["\']application\/ld\+json["\'])[^>]*>.*?<\/script>\s*/is',
		'',
		$html
	);

	// Inject MYAIO schema before </head> if possible.
	if ( false !== stripos( $html, '</head>' ) ) {
		return preg_replace( '/<\/head>/i', $schema_html . "\n</head>", $html, 1 );
	}

	// Fallback if theme has broken HTML.
	return $schema_html . "\n" . $html;
}

/**
 * Build one or multiple clean JSON-LD script tags.
 */
function myaio_build_schema_script_tags( $schema_json ) {

	$decoded = json_decode( $schema_json, true );

	if ( JSON_ERROR_NONE !== json_last_error() || empty( $decoded ) ) {
		return '';
	}

	$html = '';

	$schemas = is_array( $decoded ) && myaio_is_list_array( $decoded ) ? $decoded : array( $decoded );
	$schemas = myaio_dedupe_json_ld_schemas( $schemas );

	if ( empty( $schemas ) ) {
		return '';
	}

	// Print one clean application/ld+json tag containing every unique schema object.
	$html .= "\n<script type=\"application/ld+json\">\n";
$html .= myaio_schema_json_encode(
	count( $schemas ) === 1 ? $schemas[0] : $schemas,
	JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
);
$html .= "\n</script>\n";

	return $html;
}


function myaio_dedupe_json_ld_schemas( array $schemas ) {
	$seen = array();
	$out  = array();

	foreach ( $schemas as $schema ) {
		if ( empty( $schema ) || ! is_array( $schema ) ) {
			continue;
		}

		$normalized = myaio_normalize_json_ld_for_compare( $schema );
		$hash       = md5( (string) myaio_schema_json_encode( $normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

		if ( isset( $seen[ $hash ] ) ) {
			continue;
		}

		$seen[ $hash ] = true;
		$out[]         = $schema;
	}

	return $out;
}

function myaio_normalize_json_ld_for_compare( $value ) {
	if ( ! is_array( $value ) ) {
		return $value;
	}

	foreach ( $value as $key => $child ) {
		$value[ $key ] = myaio_normalize_json_ld_for_compare( $child );
	}

	if ( ! myaio_is_list_array( $value ) ) {
		ksort( $value );
	}

	return $value;
}

function myaio_is_list_array( array $array ) {
	$i = 0;

	foreach ( $array as $key => $_value ) {
		if ( $key !== $i ) {
			return false;
		}
		$i++;
	}

	return true;
}
