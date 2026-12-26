<?php
/**
 * File: modules/llm-txt-api.php
 *
 * MYAIO - LLM.txt REST API
 *
 * Endpoints:
 * GET  /wp-json/myaio/v1/llm-txt
 * POST /wp-json/myaio/v1/llm-txt
 */

defined( 'ABSPATH' ) || exit;

/*
 * Load shared unified REST authentication.
 */
require_once plugin_dir_path( __FILE__ ) . '../includes/sac-utils.php';

/**
 * Register LLM.txt REST API endpoints.
 */
add_action(
	'rest_api_init',
	function () {

		/**
		 * GET /wp-json/myaio/v1/llm-txt
		 *
		 * Checks whether llm.txt exists and returns its content.
		 */
		register_rest_route(
			'myaio/v1',
			'/llm-txt',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'myaio_sac_get_llm_txt',
				'permission_callback' => 'myaio_sac_rest_permission_check',
				'args'                => array(
					'api_key' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'location'          => 'query',
					),
				),
			)
		);

		/**
		 * POST /wp-json/myaio/v1/llm-txt
		 *
		 * Creates llm.txt if it does not exist.
		 * Updates/replaces content if it already exists.
		 */
		register_rest_route(
			'myaio/v1',
			'/llm-txt',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'myaio_sac_update_llm_txt',
				'permission_callback' => 'myaio_sac_rest_permission_check',
				'args'                => array(
					'api_key' => array(
						'required' => true,
					),
					'content' => array(
						'required' => true,
					),
				),
			)
		);
	}
);

/**
 * Initialize WordPress filesystem.
 *
 * @return bool True when filesystem is initialized successfully.
 */
if ( ! function_exists( 'myaio_sac_init_filesystem' ) ) {
	function myaio_sac_init_filesystem() {

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			WP_Filesystem();
		}

		return (bool) $wp_filesystem;
	}
}

/**
 * Get the WordPress installation root path.
 *
 * @return string WordPress installation root path.
 */
if ( ! function_exists( 'myaio_sac_get_llm_txt_path' ) ) {
	function myaio_sac_get_llm_txt_path() {

		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		return trailingslashit( get_home_path() ) . 'llm.txt';
	}
}

/**
 * GET: Check whether llm.txt exists and return its content.
 *
 * Endpoint:
 * GET /wp-json/myaio/v1/llm-txt?api_key=YOUR_API_KEY
 *
 * Response when file does not exist:
 * {
 *     "exists": false,
 *     "content": ""
 * }
 *
 * Response when file exists:
 * {
 *     "exists": true,
 *     "content": "..."
 * }
 */
if ( ! function_exists( 'myaio_sac_get_llm_txt' ) ) {
	function myaio_sac_get_llm_txt( WP_REST_Request $request ) {

		/*
		 * Initialize WordPress filesystem.
		 */
		if ( ! myaio_sac_init_filesystem() ) {
			return new WP_REST_Response(
				array(
					'error' => 'Unable to initialize WordPress filesystem.',
				),
				500
			);
		}

		global $wp_filesystem;

		$file_path = myaio_sac_get_llm_txt_path();

		/*
		 * File does not exist.
		 */
		if ( ! $wp_filesystem->exists( $file_path ) ) {
			return new WP_REST_Response(
				array(
					'exists'  => false,
					'content' => '',
				),
				200
			);
		}

		/*
		 * Read file content.
		 */
		$content = $wp_filesystem->get_contents( $file_path );

		if ( false === $content ) {
			return new WP_REST_Response(
				array(
					'error' => 'Failed to read llm.txt.',
				),
				500
			);
		}

		return new WP_REST_Response(
			array(
				'exists'  => true,
				'content' => $content,
			),
			200
		);
	}
}

/**
 * POST: Create or update llm.txt.
 *
 * Endpoint:
 * POST /wp-json/myaio/v1/llm-txt
 *
 * JSON body:
 * {
 *     "api_key": "YOUR_API_KEY",
 *     "content": "# My Website\n\nThis is my LLM content."
 * }
 */
if ( ! function_exists( 'myaio_sac_update_llm_txt' ) ) {
	function myaio_sac_update_llm_txt( WP_REST_Request $request ) {

		$body = (array) $request->get_json_params();

		$content = isset( $body['content'] )
			? (string) $body['content']
			: '';

		/*
		 * llm.txt must live in the site root to be served at /llm.txt, the same
		 * place as robots.txt. Write it through WP_Filesystem so it also works on
		 * hosts that use FTP/SSH filesystem access.
		 */
		$fs = function_exists( 'myaio_get_wp_filesystem' ) ? myaio_get_wp_filesystem() : null;
		if ( ! $fs ) {
			return new WP_REST_Response(
				array(
					'error' => 'WordPress filesystem is not available.',
				),
				500
			);
		}

		$root      = trailingslashit( $fs->abspath() );
		$file_path = $root . 'llm.txt';

		/*
		 * Initialize WordPress filesystem.
		 */
		if ( $fs->exists( $file_path ) && ! $fs->is_writable( $file_path ) ) {
			return new WP_REST_Response(
				array(
					'error' => 'Unable to initialize WordPress filesystem.',
				),
				500
			);
		}

		/*
		 * Check WordPress root directory permissions when
		 * the file does not exist yet.
		 */
		if ( ! $fs->exists( $file_path ) && ! $fs->is_writable( $root ) ) {
			return new WP_REST_Response(
				array(
					'error' => 'WordPress root directory is not writable.',
				),
				500
			);
		}

		/*
		 * Create or replace llm.txt content.
		 */
		$result = $fs->put_contents(
			$file_path,
			$content,
			defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644
		);

		/*
		 * Writing failed.
		 */
		if ( ! $result ) {
			return new WP_REST_Response(
				array(
					'error' => 'Failed to create or update llm.txt.',
				),
				500
			);
		}

		/*
		 * Verify the file exists after writing.
		 */
		if ( ! $fs->exists( $file_path ) ) {
			return new WP_REST_Response(
				array(
					'error' => 'llm.txt was not created successfully.',
				),
				500
			);
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'message' => 'llm.txt created/updated successfully.',
				'url'     => home_url( '/llm.txt' ),
				'bytes'   => strlen( $content ),
			),
			200
		);
	}
}