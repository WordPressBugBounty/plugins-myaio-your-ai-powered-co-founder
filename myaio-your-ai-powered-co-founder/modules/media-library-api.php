<?php
/**
 * REST endpoints for listing and uploading Media Library images.
 *
 * Authentication is handled by the plugin-wide unified API-key callback.
 *
 * @package MYAIO
 */

defined( 'ABSPATH' ) || exit;

require_once plugin_dir_path( __FILE__ ) . '../includes/sac-utils.php';

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'myaio/v1',
			'/media-library-images',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'myaio_sac_get_media_library_images',
				'permission_callback' => 'myaio_sac_rest_permission_check',
			)
		);

		register_rest_route(
			'myaio/v1',
			'/upload-media-image',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'myaio_sac_upload_media_library_image',
				'permission_callback' => 'myaio_sac_rest_permission_check',
				'args'                => array(
					'alt_text'   => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'title'      => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'caption'    => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'description' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'parent_id'  => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'default'           => 0,
					),
				),
			)
		);
	}
);

if ( ! function_exists( 'myaio_sac_prepare_media_image' ) ) {
	/**
	 * Format an image attachment for an API response.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array
	 */
	function myaio_sac_prepare_media_image( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		$attachment    = get_post( $attachment_id );
		$metadata      = wp_get_attachment_metadata( $attachment_id );
		$metadata      = is_array( $metadata ) ? $metadata : array();
		$sizes         = array();

		foreach ( get_intermediate_image_sizes() as $size_name ) {
			$source = wp_get_attachment_image_src( $attachment_id, $size_name );
			if ( ! is_array( $source ) ) {
				continue;
			}

			$sizes[ $size_name ] = array(
				'url'    => esc_url_raw( $source[0] ),
				'width'  => absint( $source[1] ),
				'height' => absint( $source[2] ),
			);
		}

		return array(
			'id'          => $attachment_id,
			'title'       => $attachment instanceof WP_Post ? get_the_title( $attachment ) : '',
			'filename'    => wp_basename( (string) get_attached_file( $attachment_id ) ),
			'mime_type'   => (string) get_post_mime_type( $attachment_id ),
			'url'         => esc_url_raw( (string) wp_get_attachment_url( $attachment_id ) ),
			'alt_text'    => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'caption'     => $attachment instanceof WP_Post ? (string) $attachment->post_excerpt : '',
			'description' => $attachment instanceof WP_Post ? (string) $attachment->post_content : '',
			'width'       => isset( $metadata['width'] ) ? absint( $metadata['width'] ) : 0,
			'height'      => isset( $metadata['height'] ) ? absint( $metadata['height'] ) : 0,
			'filesize'    => isset( $metadata['filesize'] ) ? absint( $metadata['filesize'] ) : 0,
			'date'        => $attachment instanceof WP_Post ? mysql_to_rfc3339( $attachment->post_date_gmt ) : '',
			'modified'    => $attachment instanceof WP_Post ? mysql_to_rfc3339( $attachment->post_modified_gmt ) : '',
			'sizes'       => $sizes,
		);
	}
}

if ( ! function_exists( 'myaio_sac_get_media_library_images' ) ) {
	/**
	 * Return all image attachments from the WordPress Media Library.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	function myaio_sac_get_media_library_images( WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$image_ids = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => 'image',
				'posts_per_page'         => -1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$images = array_map( 'myaio_sac_prepare_media_image', $image_ids );

		return new WP_REST_Response(
			array(
				'success' => true,
				'count'   => count( $images ),
				'images'  => $images,
			),
			200
		);
	}
}

if ( ! function_exists( 'myaio_sac_upload_media_library_image' ) ) {
	/**
	 * Upload one multipart image into the WordPress Media Library.
	 *
	 * The multipart file field must be named "image".
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	function myaio_sac_upload_media_library_image( WP_REST_Request $request ) {
		$files = $request->get_file_params();
		if ( empty( $files['image'] ) || ! is_array( $files['image'] ) ) {
			return new WP_Error(
				'myaio_missing_image',
				'The multipart file field "image" is required.',
				array( 'status' => 400 )
			);
		}

		$file = $files['image'];
		if ( ! empty( $file['error'] ) ) {
			return new WP_Error(
				'myaio_image_upload_error',
				'WordPress could not receive the uploaded image.',
				array( 'status' => 400 )
			);
		}

		$file_name = isset( $file['name'] ) ? sanitize_file_name( wp_unslash( $file['name'] ) ) : '';
		$temp_name = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		$file_type = wp_check_filetype_and_ext( $temp_name, $file_name );

		if (
			'' === $file_name ||
			'' === $temp_name ||
			empty( $file_type['ext'] ) ||
			empty( $file_type['type'] ) ||
			0 !== strpos( $file_type['type'], 'image/' )
		) {
			return new WP_Error(
				'myaio_invalid_image',
				'The uploaded file must be a valid image type allowed by WordPress.',
				array( 'status' => 400 )
			);
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$parent_id = absint( $request->get_param( 'parent_id' ) );
		if ( $parent_id > 0 && ! get_post( $parent_id ) ) {
			return new WP_Error(
				'myaio_invalid_parent',
				'The supplied parent_id does not identify an existing post.',
				array( 'status' => 400 )
			);
		}

		$post_data = array();
		if ( null !== $request->get_param( 'title' ) ) {
			$post_data['post_title'] = sanitize_text_field( $request->get_param( 'title' ) );
		}
		if ( null !== $request->get_param( 'caption' ) ) {
			$post_data['post_excerpt'] = sanitize_textarea_field( $request->get_param( 'caption' ) );
		}
		if ( null !== $request->get_param( 'description' ) ) {
			$post_data['post_content'] = sanitize_textarea_field( $request->get_param( 'description' ) );
		}

		$file['name'] = $file_name;
		$tracker_suppressed = is_callable( array( 'MYAIO_Manual_Change_Tracker', 'begin_internal_operation' ) )
			&& is_callable( array( 'MYAIO_Manual_Change_Tracker', 'end_internal_operation' ) );
		if ( $tracker_suppressed ) {
			MYAIO_Manual_Change_Tracker::begin_internal_operation();
		}

		try {
			$attachment_id = media_handle_sideload( $file, $parent_id, null, $post_data );

			if ( is_wp_error( $attachment_id ) ) {
				return new WP_Error(
					'myaio_image_upload_failed',
					$attachment_id->get_error_message(),
					array( 'status' => 400 )
				);
			}

			if ( null !== $request->get_param( 'alt_text' ) ) {
				update_post_meta(
					$attachment_id,
					'_wp_attachment_image_alt',
					sanitize_text_field( $request->get_param( 'alt_text' ) )
				);
			}
		} finally {
			if ( $tracker_suppressed ) {
				MYAIO_Manual_Change_Tracker::end_internal_operation();
			}
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'image'   => myaio_sac_prepare_media_image( $attachment_id ),
			),
			201
		);
	}
}
