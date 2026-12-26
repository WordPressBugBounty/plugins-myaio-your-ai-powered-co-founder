<?php
/**
 * MYAIO Schema Field Extractor API.
 *
 * Returns extracted schema fields for one requested page URL.
 * This endpoint only reads data and never deploys JSON-LD or edits page content.
 * Missing/unavailable values are returned as "NA" so every requested schema field is present.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once plugin_dir_path( __FILE__ ) . '../includes/sac-utils.php';

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'myaio/v1',
			'/schema-field-extract',
			array(
				'methods'             => 'POST',
				'callback'            => 'myaio_sfe_extract_schema_fields',
				'permission_callback' => 'myaio_sac_rest_permission_check',
				'args'                => array(
					'url'  => array(
						'required'          => true,
						'sanitize_callback' => 'esc_url_raw',
					),
					'type' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}
);

function myaio_sfe_extract_schema_fields( WP_REST_Request $request ) {
	$url  = esc_url_raw( (string) $request->get_param( 'url' ) );
	$type = strtolower( sanitize_key( (string) $request->get_param( 'type' ) ) );

	$type_map = array(
		'home'                         => 'homepage',
		'homepage'                     => 'homepage',
		'website'                      => 'homepage',
		'main_service'                 => 'main_service_page',
		'main-service'                 => 'main_service_page',
		'main_service_page'            => 'main_service_page',
		'main-service-page'            => 'main_service_page',
		'services'                     => 'main_service_page',
		'service'                      => 'service_detail_page',
		'service_detail'               => 'service_detail_page',
		'service-detail'               => 'service_detail_page',
		'service_detail_page'          => 'service_detail_page',
		'service-detail-page'          => 'service_detail_page',
		'product'                      => 'product_page',
		'product_page'                 => 'product_page',
		'product-page'                 => 'product_page',
		'area'                         => 'area_location_service_page',
		'location'                     => 'area_location_service_page',
		'area_location'                => 'area_location_service_page',
		'area-location'                => 'area_location_service_page',
		'area_location_service_page'   => 'area_location_service_page',
		'area-location-service-page'   => 'area_location_service_page',
		'category'                     => 'category_page',
		'category_page'                => 'category_page',
		'category-page'                => 'category_page',
		'blog'                         => 'blog_article',
		'blog_post'                    => 'blog_article',
		'blog-post'                    => 'blog_article',
		'post'                         => 'blog_article',
		'article'                      => 'blog_article',
		'blog_article'                 => 'blog_article',
		'blog-article'                 => 'blog_article',
		'blog_listing'                 => 'blog_listing',
		'blog-listing'                 => 'blog_listing',
		'blog_listing_page'            => 'blog_listing',
		'faq'                          => 'faq_page',
		'faq_page'                     => 'faq_page',
		'faq-page'                     => 'faq_page',
		'about'                        => 'about_page',
		'about_page'                   => 'about_page',
		'about-page'                   => 'about_page',
		'contact'                      => 'contact_page',
		'contact_page'                 => 'contact_page',
		'contact-page'                 => 'contact_page',
	);

	if ( empty( $url ) || ! wp_http_validate_url( $url ) ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'error'   => 'invalid_url',
				'message' => 'A valid page URL is required.',
			),
			400
		);
	}

	if ( ! isset( $type_map[ $type ] ) ) {
		return new WP_REST_Response(
			array(
				'success'         => false,
				'error'           => 'invalid_type',
				'message'         => 'Type must be one of: homepage, main_service_page, service_detail_page, product_page, area_location_service_page, category_page, blog_article, blog_listing, faq_page, about_page, contact_page.',
				'supported_types' => array_values( array_unique( $type_map ) ),
			),
			400
		);
	}

	$type    = $type_map[ $type ];
	$content_context = function_exists( 'myaio_sac_resolve_url_to_content_context' ) ? myaio_sac_resolve_url_to_content_context( $url ) : array();
	$post_id = ! empty( $content_context['post_id'] ) ? absint( $content_context['post_id'] ) : myaio_sfe_url_to_post_id_safe( $url );
	$term_id = ! empty( $content_context['term_id'] ) ? absint( $content_context['term_id'] ) : 0;
	$taxonomy = ! empty( $content_context['taxonomy'] ) ? sanitize_key( $content_context['taxonomy'] ) : '';

	if ( $post_id > 0 && 'publish' !== get_post_status( $post_id ) ) {
		return new WP_REST_Response(
			array(
				'success'     => false,
				'error'       => 'page_unpublished',
				'message'     => 'This page is unpublished.',
				'remove_page' => true,
			),
			410
		);
	}

	$remote = myaio_sfe_fetch_html( $url );
	if ( is_wp_error( $remote ) ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'error'   => 'extraction_timeout',
				'message' => 'Extraction timeout. Please retry.',
			),
			504
		);
	}

	if ( ! empty( $remote['status'] ) && 404 === (int) $remote['status'] ) {
		return new WP_REST_Response(
			array(
				'success'     => false,
				'error'       => 'page_unpublished',
				'message'     => 'This page is unpublished.',
				'remove_page' => true,
			),
			410
		);
	}

	$html = isset( $remote['html'] ) ? (string) $remote['html'] : '';
	$ctx  = array(
		'url'      => $url,
		'html'     => $html,
		'post_id'  => $post_id,
		'term_id'  => $term_id,
		'taxonomy' => $taxonomy,
		'context'  => is_array( $content_context ) ? $content_context : array(),
	);

	switch ( $type ) {
		case 'homepage':
			$result = myaio_sfe_extract_homepage_fields( $ctx );
			break;
		case 'main_service_page':
			$result = myaio_sfe_extract_main_service_page_fields( $ctx );
			break;
		case 'service_detail_page':
			$result = myaio_sfe_extract_service_detail_page_fields( $ctx );
			break;
		case 'product_page':
			$result = myaio_sfe_extract_product_page_fields( $ctx );
			break;
		case 'area_location_service_page':
			$result = myaio_sfe_extract_area_location_service_page_fields( $ctx );
			break;
		case 'category_page':
			$result = myaio_sfe_extract_category_page_fields( $ctx );
			break;
		case 'blog_listing':
			$result = myaio_sfe_extract_blog_listing_fields( $ctx );
			break;
		case 'faq_page':
			$result = myaio_sfe_extract_faq_page_fields( $ctx );
			break;
		case 'about_page':
			$result = myaio_sfe_extract_about_page_fields( $ctx );
			break;
		case 'contact_page':
			$result = myaio_sfe_extract_contact_page_fields( $ctx );
			break;
		case 'blog_article':
		default:
			$result = myaio_sfe_extract_blog_article_fields( $ctx );
			break;
	}

	$result['success']      = true;
	$result['type']         = $type;
	$result['page_url']     = $url;
	$result['post_id']      = $post_id;
	$result['term_id']      = $term_id;
	$result['taxonomy']     = $taxonomy;
	$result['object_type']  = ! empty( $content_context['type'] ) ? (string) $content_context['type'] : ( $post_id ? 'post' : ( $term_id ? 'term' : '' ) );
	$result['can_deploy']   = true;
	$result['deploy_block'] = false;
	$result['notice']       = 'Unavailable fields are returned as NA.';

	return rest_ensure_response( $result );
}

function myaio_sfe_extract_homepage_fields( $ctx ) {
	$site_url      = trailingslashit( home_url( '/' ) );
	$site_name     = get_bloginfo( 'name' );
	$business_id   = $site_url . '#localbusiness';
	$breadcrumb_id = $site_url . '#breadcrumblist';

	$description = myaio_sfe_meta_description( $ctx['html'], $ctx['post_id'] );
	$logo        = myaio_sfe_site_logo( $ctx['html'] );
	$image       = myaio_sfe_post_image( $ctx['html'], $ctx['post_id'] );
	$social      = myaio_sfe_social_profiles( $ctx['html'] );
	$address     = myaio_sfe_business_address_parts();
	$hours       = myaio_sfe_business_hours();
	$email       = myaio_sfe_business_email( $ctx['html'] );
	$latitude    = myaio_sfe_option_first( array( 'myaio_latitude', 'myaio_business_latitude' ) );
	$longitude   = myaio_sfe_option_first( array( 'myaio_longitude', 'myaio_business_longitude' ) );
	$area_served = myaio_sfe_area_served();

	$fields = myaio_sfe_normalize_fields(
		array_merge(
			array(
				'@id'          => $business_id,
				'name'         => $site_name,
				'url'          => $site_url,
				'logo'         => $logo,
				'image'        => $image,
				'description'  => $description,
				'telephone'    => myaio_sfe_business_phone( $ctx['html'] ),
				'email'        => $email,
				'priceRange'   => myaio_sfe_option_first( array( 'myaio_price_range', 'myaio_business_price_range' ) ),
			),
			$address,
			array(
				'latitude'     => $latitude,
				'longitude'    => $longitude,
				'opens'        => $hours[0]['opens'] ?? '',
				'closes'       => $hours[0]['closes'] ?? '',
				'dayOfWeek'    => implode( ', ', array_column( $hours, 'dayOfWeek' ) ),
				'areaServed'   => '',
				'sameAs'       => $social,
			)
		)
	);

	// areaServed always empty City placeholder
	$area_served_schema = array( array( '@type' => 'City', 'name' => '' ) );

	// sameAs as array
	$same_as = is_array( $social ) ? $social : ( $social ? array( $social ) : array( 'NA' ) );

	$schema = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			// Node 1: LocalBusiness
			array(
				'@type'       => 'LocalBusiness',
				'@id'         => $business_id,
				'name'        => $fields['name'],
				'url'         => $fields['url'],
				'logo'        => array(
					'@type' => 'ImageObject',
					'url'   => $fields['logo'],
				),
				'image'       => $fields['image'],
				'description' => $fields['description'],
				'telephone'   => $fields['telephone'],
				'email'       => array( $fields['email'] ),
				'priceRange'  => $fields['priceRange'],
				'address'     => array(
					'@type'           => 'PostalAddress',
					'streetAddress'   => $fields['streetAddress'],
					'addressLocality' => $fields['addressLocality'],
					'addressRegion'   => $fields['addressRegion'],
					'postalCode'      => $fields['postalCode'],
					'addressCountry'  => array(
						'@type' => 'Country',
						'name'  => $fields['addressCountry'],
					),
				),
				'geo'         => array(
					'@type'     => 'GeoCoordinates',
					'latitude'  => $fields['latitude'],
					'longitude' => $fields['longitude'],
				),
				'openingHoursSpecification' => array_map( function( $h ) {
					return array(
						'@type'     => 'OpeningHoursSpecification',
						'dayOfWeek' => $h['dayOfWeek'],
						'opens'     => $h['opens'] !== '' ? $h['opens'] : 'NA',
						'closes'    => $h['closes'] !== '' ? $h['closes'] : 'NA',
					);
				}, $hours ),
				'areaServed'  => $area_served_schema,
				'sameAs'      => $same_as,
			),
			// Node 2: BreadcrumbList (placeholder)
			array(
				'@type'           => 'BreadcrumbList',
				'@id'             => $breadcrumb_id,
				'itemListElement' => array(
					array(
						'@type'    => 'ListItem',
						'position' => 1,
						'name'     => 'Home',
						'item'     => $site_url,
					),
				),
			),
		),
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_extract_main_service_page_fields( $ctx ) {
	$items        = myaio_sfe_extract_item_links( $ctx['html'], $ctx['url'] );
	$site_url     = trailingslashit( home_url( '/' ) );
	$page_url     = trailingslashit( $ctx['url'] );
	$page_id      = $page_url . '#webpage';
	$list_id      = $page_url . '#service-list';
	$website_id   = $site_url . '#website';
	$business_id  = $site_url . '#localbusiness';
	$site_name    = get_bloginfo( 'name' );

	$fields = myaio_sfe_normalize_fields(
		array(
			'name (Page)'             => myaio_sfe_meta_title( $ctx['html'], $ctx['post_id'] ),
			'description'             => myaio_sfe_meta_description( $ctx['html'], $ctx['post_id'] ),
			'url'                     => $page_url,
			'isPartOf[@id]'           => $website_id,
			'mainEntity[@id]'         => $list_id,
			'itemList[@id]'           => $list_id,
			'provider[@id]'           => $business_id,
			'itemListElement[].name'  => myaio_sfe_pluck( $items, 'name' ),
			'itemListElement[].url'   => myaio_sfe_pluck( $items, 'url' ),
		)
	);

	// Build service list items with @type Service + provider reference
	$item_list_elements = array();
	$position = 1;
	foreach ( $items as $item ) {
		$item_list_elements[] = array(
			'@type'    => 'ListItem',
			'position' => $position,
			'item'     => array(
				'@type'    => 'Service',
				'name'     => myaio_sfe_na( $item['name'] ),
				'url'      => myaio_sfe_na( $item['url'] ),
				'provider' => array( '@id' => $business_id ),
			),
		);
		$position++;
	}
	if ( empty( $item_list_elements ) ) {
		$item_list_elements[] = array(
			'@type'    => 'ListItem',
			'position' => 1,
			'item'     => array(
				'@type'    => 'Service',
				'name'     => 'NA',
				'url'      => 'NA',
				'provider' => array( '@id' => $business_id ),
			),
		);
	}

	$schema = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			array(
				'@type'       => 'ServiceListing',
				'@id'         => $page_id,
				'url'         => $page_url,
				'name'        => $fields['name (Page)'],
				'description' => $fields['description'],
				'isPartOf'    => array( '@id' => $website_id ),
				'mainEntity'  => array( '@id' => $list_id ),
			),
			array(
				'@type'           => 'ItemList',
				'@id'             => $list_id,
				'name'            => $site_name . ' Services',
				'itemListElement' => $item_list_elements,
			),
		),
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_extract_service_detail_page_fields( $ctx ) {
	$site_url    = trailingslashit( home_url( '/' ) );
	$page_url    = trailingslashit( $ctx['url'] );
	$service_id  = $page_url . '#service';
	$business_id = $page_url . '#localbusiness';
	$provider_id = $site_url . '#localbusiness';
	$webpage_id  = $page_url . '#webpage';

	$address     = myaio_sfe_business_address_parts();
	$logo        = myaio_sfe_site_logo( $ctx['html'] );
	$items       = myaio_sfe_extract_item_links( $ctx['html'], $ctx['url'] );

	// Sub-services: child page links from body content
	$sub_services = array();
	foreach ( $items as $item ) {
		$sub_services[] = array(
			'@type' => 'ListItem',
			'item'  => array(
				'@type'       => 'Offer',
				'itemOffered' => array(
					'@type' => 'Service',
					'name'  => myaio_sfe_na( $item['name'] ),
				),
			),
		);
	}
	if ( empty( $sub_services ) ) {
		$sub_services[] = array(
			'@type' => 'ListItem',
			'item'  => array(
				'@type'       => 'Offer',
				'itemOffered' => array(
					'@type' => 'Service',
					'name'  => 'NA',
				),
			),
		);
	}

	$service_name = myaio_sfe_meta_title( $ctx['html'], $ctx['post_id'] );
	$service_type = myaio_sfe_first_taxonomy_name( $ctx['post_id'] );
	$area_served  = myaio_sfe_area_served();
	$currency     = myaio_sfe_currency();
	$email        = myaio_sfe_business_email( $ctx['html'] );
	$latitude     = myaio_sfe_option_first( array( 'myaio_latitude', 'myaio_business_latitude' ) );
	$longitude    = myaio_sfe_option_first( array( 'myaio_longitude', 'myaio_business_longitude' ) );
	$description  = myaio_sfe_meta_description( $ctx['html'], $ctx['post_id'] );
	$biz_desc     = myaio_sfe_option_first( array( 'myaio_business_description', 'myaio_site_description' ) );
	$additional   = myaio_sfe_option_first( array( 'myaio_additional_type', 'myaio_business_additional_type' ) );
	$catalog_name = ( $service_type ? $service_type : $service_name ) . ' Services'
	                . ( $address['addressLocality'] ? ' in ' . $address['addressLocality'] : '' )
	                . ( $address['addressRegion'] ? ' ' . $address['addressRegion'] : '' );

	$fields = myaio_sfe_normalize_fields(
		array_merge(
			array(
				'name'                          => $service_name,
				'serviceType'                   => $service_type,
				'description'                   => $description,
				'url'                           => $page_url,
				'provider[@id]'                 => $provider_id,
				'areaServed[].name'             => '',
				'priceCurrency'                 => $currency,
				'business.name'                 => get_bloginfo( 'name' ),
				'business.url'                  => $site_url,
				'business.logo'                 => $logo,
				'business.additionalType'       => $additional,
				'business.description'          => $biz_desc,
				'business.email'                => $email,
				'business.latitude'             => $latitude,
				'business.longitude'            => $longitude,
				'business.hasOfferCatalog.name' => $catalog_name,
				'subService[].name'             => myaio_sfe_pluck( $items, 'name' ),
			),
			$address
		)
	);

	$schema = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			// Node 1: Service
			array(
				'@type'       => 'Service',
				'@id'         => $service_id,
				'name'        => $fields['name'],
				'serviceType' => $fields['serviceType'],
				'description' => $fields['description'],
				'url'         => $fields['url'],
				'provider'    => array( '@id' => $provider_id ),
				'areaServed'  => array(
					array( '@type' => 'City', 'name' => '' ),
				),
				'offers'      => array(
					'@type'        => 'Offer',
					'priceCurrency' => $fields['priceCurrency'],
				),
			),
			// Node 2: LocalBusiness
			array(
				'@type'          => 'LocalBusiness',
				'@id'            => $business_id,
				'name'           => $fields['business.name'],
				'url'            => $fields['business.url'],
				'logo'           => array(
					'@type' => 'ImageObject',
					'url'   => $fields['business.logo'],
				),
				'additionalType' => $fields['business.additionalType'],
				'description'    => $fields['business.description'],
				'email'          => array( $fields['business.email'] ),
				'address'        => array(
					'@type'           => 'PostalAddress',
					'addressLocality' => $fields['addressLocality'],
					'addressRegion'   => $fields['addressRegion'],
					'addressCountry'  => array(
						'@type' => 'Country',
						'name'  => $fields['addressCountry'],
					),
				),
				'geo'            => array(
					'@type'     => 'GeoCoordinates',
					'latitude'  => $fields['business.latitude'],
					'longitude' => $fields['business.longitude'],
				),
				'hasOfferCatalog' => array(
					'@type'           => 'OfferCatalog',
					'name'            => $fields['business.hasOfferCatalog.name'],
					'itemListElement' => $sub_services,
				),
			),
			// Node 3: WebPage
			array(
				'@type' => 'WebPage',
				'@id'   => $webpage_id,
				'url'   => $page_url,
				'name'  => $fields['name'],
			),
		),
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_extract_product_page_fields( $ctx ) {
	$post_id     = absint( $ctx['post_id'] );
	$page_url    = trailingslashit( $ctx['url'] );
	$site_url    = trailingslashit( home_url( '/' ) );
	$product_id  = $page_url . '#product';
	$webpage_id  = $page_url . '#webpage';
	$seller_id   = $site_url . '#localbusiness';

	$product     = ( $post_id && function_exists( 'wc_get_product' ) ) ? wc_get_product( $post_id ) : false;
	$images      = myaio_sfe_product_images( $ctx['html'], $post_id, $product );
	$availability = myaio_sfe_product_availability( $product );

	$fields = myaio_sfe_normalize_fields(
		array(
			'name'          => $product ? $product->get_name() : myaio_sfe_meta_title( $ctx['html'], $post_id ),
			'description'   => $product ? wp_strip_all_tags( $product->get_description() ) : myaio_sfe_meta_description( $ctx['html'], $post_id ),
			'image[]'       => $images,
			'brand.name'    => myaio_sfe_product_brand( $post_id ),
			'sku'           => $product ? $product->get_sku() : get_post_meta( $post_id, '_sku', true ),
			'price'         => $product ? $product->get_price() : get_post_meta( $post_id, '_price', true ),
			'priceCurrency' => myaio_sfe_currency(),
			'availability'  => $availability,
			'seller[@id]'   => $seller_id,
		)
	);

	$schema = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			// Node 1: Product
			array(
				'@type'       => 'Product',
				'@id'         => $product_id,
				'name'        => $fields['name'],
				'description' => $fields['description'],
				'image'       => $fields['image[]'],
				'brand'       => array(
					'@type' => 'Brand',
					'name'  => $fields['brand.name'],
				),
				'sku'         => $fields['sku'],
				'offers'      => array(
					'@type'         => 'Offer',
					'price'         => $fields['price'],
					'priceCurrency' => $fields['priceCurrency'],
					'availability'  => $availability ? 'https://schema.org/' . $availability : 'https://schema.org/InStock',
					'itemCondition' => 'https://schema.org/NewCondition',
					'seller'        => array( '@id' => $seller_id ),
				),
			),
			// Node 2: WebPage
			array(
				'@type' => 'WebPage',
				'@id'   => $webpage_id,
				'url'   => $page_url,
				'name'  => $fields['name'],
			),
		),
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_extract_area_location_service_page_fields( $ctx ) {
	$site_url    = trailingslashit( home_url( '/' ) );
	$page_url    = trailingslashit( $ctx['url'] );
	$business_id = $page_url . '#localbusiness';

	$area        = myaio_sfe_area_from_title_or_option( $ctx );
	$address     = myaio_sfe_business_address_parts();
	$logo        = myaio_sfe_site_logo( $ctx['html'] );

	$email       = myaio_sfe_business_email( $ctx['html'] );
	$latitude    = myaio_sfe_option_first( array( 'myaio_latitude', 'myaio_business_latitude' ) );
	$longitude   = myaio_sfe_option_first( array( 'myaio_longitude', 'myaio_business_longitude' ) );
	$additional  = myaio_sfe_option_first( array( 'myaio_additional_type', 'myaio_business_additional_type' ) );
	$page_image  = myaio_sfe_post_image( $ctx['html'], $ctx['post_id'] );
	$page_desc   = myaio_sfe_meta_description( $ctx['html'], $ctx['post_id'] );
	$page_title  = myaio_sfe_meta_title( $ctx['html'], $ctx['post_id'] );
	$city_name   = $area['name'];
	$city_label  = $city_name . ( $area['region'] ? ' ' . $area['region'] : '' );
	$catalog_name = $page_title ? $page_title : ( 'Services' . ( $city_label ? ' in ' . $city_label : '' ) );

	// Single offer item — current page only
	$catalog_items = array(
		array(
			'@type'       => 'Offer',
			'itemOffered' => array(
				'@type'       => 'Service',
				'name'        => $page_title ? $page_title : 'NA',
				'url'         => $page_url,
				'image'       => $page_image ? $page_image : 'NA',
				'description' => $page_desc ? $page_desc : 'NA',
				'areaServed'  => array(
					'@type' => 'Place',
					'name'  => $city_label ? $city_label : 'NA',
				),
			),
		),
	);

	$fields = myaio_sfe_normalize_fields(
		array(
			'name'                 => get_bloginfo( 'name' ),
			'url'                  => $site_url,
			'logo'                 => $logo,
			'additionalType'       => $additional,
			'description'          => $page_desc,
			'addressLocality'      => $address['addressLocality'],
			'addressRegion'        => $address['addressRegion'],
			'addressCountry'       => $address['addressCountry'],
			'latitude'             => $latitude,
			'longitude'            => $longitude,
			'hasOfferCatalog.name' => $catalog_name,
			'service.name'         => $page_title,
			'service.url'          => $page_url,
			'service.image'        => $page_image,
			'service.description'  => $page_desc,
			'service.areaServed'   => $city_label,
		)
	);

	$schema = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			array(
				'@type'          => 'LocalBusiness',
				'@id'            => $business_id,
				'name'           => $fields['name'],
				'url'            => $fields['url'],
				'logo'           => $fields['logo'],
				'additionalType' => $fields['additionalType'],
				'description'    => $fields['description'],
				'address'        => array(
					'@type'           => 'PostalAddress',
					'addressLocality' => $fields['addressLocality'],
					'addressRegion'   => $fields['addressRegion'],
					'addressCountry'  => $fields['addressCountry'],
				),
				'geo'            => array(
					'@type'     => 'GeoCoordinates',
					'latitude'  => $fields['latitude'],
					'longitude' => $fields['longitude'],
				),
				'hasOfferCatalog' => array(
					'@type'           => 'OfferCatalog',
					'name'            => $fields['hasOfferCatalog.name'],
					'itemListElement' => $catalog_items,
				),
			),
		),
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_extract_category_page_fields( $ctx ) {
	$page_url   = trailingslashit( $ctx['url'] );
	$webpage_id = $page_url . '#webpage';
	$list_id    = $page_url . '#itemlist';

	$items = myaio_sfe_extract_item_links( $ctx['html'], $ctx['url'] );

	// Build flat ItemList elements — position, url, name
	$item_list_elements = array();
	$position = 1;
	foreach ( $items as $item ) {
		$item_list_elements[] = array(
			'@type'    => 'ListItem',
			'position' => $position,
			'url'      => myaio_sfe_na( $item['url'] ),
			'name'     => myaio_sfe_na( $item['name'] ),
		);
		$position++;
	}
	if ( empty( $item_list_elements ) ) {
		$item_list_elements[] = array(
			'@type'    => 'ListItem',
			'position' => 1,
			'url'      => 'NA',
			'name'     => 'NA',
		);
	}

	$fields = myaio_sfe_normalize_fields(
		array(
			'name (Page)'            => myaio_sfe_meta_title( $ctx['html'], $ctx['post_id'] ),
			'mainEntity[@id]'        => $list_id,
			'itemListElement[].name' => myaio_sfe_pluck( $items, 'name' ),
			'itemListElement[].url'  => myaio_sfe_pluck( $items, 'url' ),
		)
	);

	$schema = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			// Node 1: CollectionPage
			array(
				'@type'      => 'CollectionPage',
				'@id'        => $webpage_id,
				'name'       => $fields['name (Page)'],
				'mainEntity' => array( '@id' => $list_id ),
			),
			// Node 2: ItemList
			array(
				'@type'           => 'ItemList',
				'itemListElement' => $item_list_elements,
			),
		),
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_extract_blog_article_fields( $ctx ) {
	$post_id      = absint( $ctx['post_id'] );
	$page_url     = trailingslashit( $ctx['url'] );
	$site_url     = trailingslashit( home_url( '/' ) );
	$rich_id      = $page_url . '#richSnippet';
	$webpage_id   = $page_url . '#webpage';
	$org_id       = $site_url . '#organization';

	// Author data
	$author_id    = '';
	$author_name  = '';
	$author_image = '';
	$author_sames = array();
	if ( $post_id ) {
		$author_user_id = (int) get_post_field( 'post_author', $post_id );
		$author_name    = get_the_author_meta( 'display_name', $author_user_id );
		$author_slug    = get_the_author_meta( 'user_nicename', $author_user_id );
		$author_id      = $site_url . 'author/' . $author_slug . '/';
		$avatar_url     = get_avatar_url( $author_user_id, array( 'size' => 96 ) );
		$author_image   = $avatar_url ? $avatar_url : '';
		// Social links stored in user meta
		foreach ( array( 'facebook', 'twitter', 'instagram', 'linkedin', 'youtube' ) as $network ) {
			$val = get_the_author_meta( $network, $author_user_id );
			if ( $val ) { $author_sames[] = esc_url_raw( $val ); }
		}
	} else {
		$author_name = myaio_sfe_meta_name( $ctx['html'], 'author' );
	}

	// Article section from first category
	$article_section = '';
	if ( $post_id ) {
		$cats = get_the_category( $post_id );
		if ( ! empty( $cats ) ) { $article_section = $cats[0]->name; }
	}
	if ( ! $article_section ) { $article_section = myaio_sfe_first_taxonomy_name( $post_id ); }

	// Dates with full ISO format
	$date_published = '';
	$date_modified  = '';
	if ( $post_id ) {
		$pub = get_post_field( 'post_date_gmt', $post_id );
		$mod = get_post_field( 'post_modified_gmt', $post_id );
		if ( $pub ) { $date_published = gmdate( 'Y-m-d\TH:i:s+00:00', strtotime( $pub ) ); }
		if ( $mod ) { $date_modified  = gmdate( 'Y-m-d\TH:i:s+00:00', strtotime( $mod ) ); }
	} else {
		$date_published = myaio_sfe_date_only( myaio_sfe_meta_attr( $ctx['html'], 'article:published_time' ) );
		$date_modified  = myaio_sfe_date_only( myaio_sfe_meta_attr( $ctx['html'], 'article:modified_time' ) );
	}

	// Language
	$language = get_bloginfo( 'language' ) ? get_bloginfo( 'language' ) : 'en-US';

	$headline    = myaio_sfe_meta_title( $ctx['html'], $post_id );
	$description = myaio_sfe_meta_description( $ctx['html'], $post_id );
	$image       = myaio_sfe_post_image( $ctx['html'], $post_id );
	$logo        = myaio_sfe_site_logo( $ctx['html'] );
	$site_name   = get_bloginfo( 'name' );

	$fields = myaio_sfe_normalize_fields( array(
		'headline'             => $headline,
		'description'          => $description,
		'url'                  => $page_url,
		'inLanguage'           => $language,
		'articleSection'       => $article_section,
		'datePublished'        => $date_published,
		'dateModified'         => $date_modified,
		'image'                => $image,
		'author.name'          => $author_name,
		'author[@id]'          => $author_id,
		'author.image'         => $author_image,
		'publisher.name'       => $site_name,
		'publisher[@id]'       => $org_id,
		'publisher.logo'       => $logo,
	) );

	$schema = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			array(
				'@type'           => 'BlogPosting',
				'@id'             => $rich_id,
				'headline'        => $fields['headline'],
				'description'     => $fields['description'],
				'url'             => $fields['url'],
				'inLanguage'      => $fields['inLanguage'],
				'articleSection'  => $fields['articleSection'],
				'datePublished'   => $fields['datePublished'],
				'dateModified'    => $fields['dateModified'],
				'author'          => array(
					'@type' => 'Person',
					'@id'   => $fields['author[@id]'],
					'name'  => $fields['author.name'],
					'image' => array(
						'@type' => 'ImageObject',
						'url'   => $fields['author.image'],
					),
					'sameAs' => ! empty( $author_sames ) ? $author_sames : array( 'NA' ),
				),
				'image'           => array(
					'@type' => 'ImageObject',
					'url'   => $fields['image'],
				),
				'publisher'       => array(
					'@type' => 'Organization',
					'@id'   => $fields['publisher[@id]'],
					'name'  => $fields['publisher.name'],
					'url'   => $site_url,
					'logo'  => array(
						'@type' => 'ImageObject',
						'url'   => $fields['publisher.logo'],
					),
				),
				'mainEntityOfPage' => array(
					'@type'      => 'WebPage',
					'@id'        => $webpage_id,
					'url'        => $fields['url'],
					'name'       => $fields['headline'],
					'inLanguage' => $fields['inLanguage'],
				),
			),
		),
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_extract_blog_listing_fields( $ctx ) {
	$site_url    = trailingslashit( home_url( '/' ) );
	$page_url    = trailingslashit( $ctx['url'] );
	$blog_id     = $page_url . '#blog';
	$business_id = $site_url . '#localbusiness';
	$site_name   = get_bloginfo( 'name' );

	$items = myaio_sfe_recent_posts_items();
	if ( empty( $items ) ) {
		$items = myaio_sfe_extract_item_links( $ctx['html'], $ctx['url'] );
	}

	// Build ItemList elements — position, url, name (flat, no @type Service)
	$item_list_elements = array();
	$position = 1;
	foreach ( $items as $item ) {
		$item_list_elements[] = array(
			'@type'    => 'ListItem',
			'position' => $position,
			'url'      => myaio_sfe_na( $item['url'] ),
			'name'     => myaio_sfe_na( $item['name'] ),
		);
		$position++;
	}
	if ( empty( $item_list_elements ) ) {
		$item_list_elements[] = array(
			'@type'    => 'ListItem',
			'position' => 1,
			'url'      => 'NA',
			'name'     => 'NA',
		);
	}

	$breadcrumb_id = $page_url . '#breadcrumblist';

	$fields = myaio_sfe_normalize_fields(
		array(
			'name (Blog)'              => $site_name . ' Blog',
			'url'                      => $page_url,
			'publisher[@id]'           => $business_id,
			'name (Page)'              => myaio_sfe_meta_title( $ctx['html'], $ctx['post_id'] ),
			'itemListElement[].name'   => myaio_sfe_pluck( $items, 'name' ),
			'itemListElement[].url'    => myaio_sfe_pluck( $items, 'url' ),
			'breadcrumb[1].name'       => 'Home',
			'breadcrumb[1].item'       => $site_url,
			'breadcrumb[2].name'       => $site_name . ' Blog',
			'breadcrumb[2].item'       => $page_url,
		)
	);

	$schema = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			// Node 1: Blog
			array(
				'@type'     => 'Blog',
				'@id'       => $blog_id,
				'name'      => $fields['name (Blog)'],
				'url'       => $fields['url'],
				'publisher' => array( '@id' => $business_id ),
			),
			// Node 2: CollectionPage
			array(
				'@type' => 'CollectionPage',
				'name'  => $fields['name (Page)'],
				'url'   => $fields['url'],
			),
			// Node 3: ItemList
			array(
				'@type'           => 'ItemList',
				'itemListElement' => $item_list_elements,
			),
			// Node 4: BreadcrumbList
			array(
				'@type'           => 'BreadcrumbList',
				'@id'             => $breadcrumb_id,
				'itemListElement' => array(
					array(
						'@type'    => 'ListItem',
						'position' => 1,
						'name'     => 'Home',
						'item'     => $site_url,
					),
					array(
						'@type'    => 'ListItem',
						'position' => 2,
						'name'     => $fields['name (Page)'],
						'item'     => $page_url,
					),
				),
			),
		),
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_extract_faq_page_fields( $ctx ) {
	$faqs     = myaio_sfe_extract_faqs( $ctx['html'] );
	$page_url = trailingslashit( $ctx['url'] );
	$faq_id   = $page_url . '#faqpage';

	$fields = myaio_sfe_normalize_fields(
		array(
			'mainEntity[].name'                => myaio_sfe_pluck( $faqs, 'question' ),
			'mainEntity[].acceptedAnswer.text' => myaio_sfe_pluck( $faqs, 'answer' ),
		)
	);

	$main_entity = array();
	foreach ( $faqs as $faq ) {
		$main_entity[] = array(
			'@type'          => 'Question',
			'name'           => myaio_sfe_na( $faq['question'] ),
			'acceptedAnswer' => array(
				'@type' => 'Answer',
				'text'  => myaio_sfe_na( $faq['answer'] ),
			),
		);
	}
	if ( empty( $main_entity ) ) {
		$main_entity[] = array(
			'@type'          => 'Question',
			'name'           => 'NA',
			'acceptedAnswer' => array( '@type' => 'Answer', 'text' => 'NA' ),
		);
	}

	$schema = array(
		'@context'   => 'https://schema.org',
		'@type'      => 'FAQPage',
		'@id'        => $faq_id,
		'mainEntity' => $main_entity,
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_extract_about_page_fields( $ctx ) {
	$site_url    = trailingslashit( home_url( '/' ) );
	$page_url    = trailingslashit( $ctx['url'] );
	$webpage_id  = $page_url . '#webpage';
	$business_id = $site_url . '#localbusiness';
	$website_id  = $site_url . '#website';
	$founder_id  = $page_url . '#founder';

	$address = myaio_sfe_business_address_parts();
	$email   = myaio_sfe_business_email( $ctx['html'] );

	$fields = myaio_sfe_normalize_fields(
		array_merge(
			array(
				'name (Page)'      => myaio_sfe_meta_title( $ctx['html'], $ctx['post_id'] ),
				'description'      => myaio_sfe_meta_description( $ctx['html'], $ctx['post_id'] ),
				'url'              => $page_url,
				'isPartOf[@id]'    => $website_id,
				'about[@id]'       => $business_id,
				'name (Business)'  => get_bloginfo( 'name' ),
				'telephone'        => myaio_sfe_business_phone( $ctx['html'] ),
				'email'            => $email,
				'founder.name'     => myaio_sfe_option_first( array( 'myaio_founder_name', 'myaio_owner_name' ) ),
				'founder.jobTitle' => myaio_sfe_option_first( array( 'myaio_founder_job_title', 'myaio_owner_job_title' ) ),
			),
			$address
		)
	);

	$schema = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			// Node 1: AboutPage
			array(
				'@type'       => 'AboutPage',
				'@id'         => $webpage_id,
				'url'         => $fields['url'],
				'name'        => $fields['name (Page)'],
				'description' => $fields['description'],
				'isPartOf'    => array( '@id' => $website_id ),
				'about'       => array( '@id' => $business_id ),
			),
			// Node 2: LocalBusiness
			array(
				'@type'     => 'LocalBusiness',
				'@id'       => $business_id,
				'name'      => $fields['name (Business)'],
				'telephone' => $fields['telephone'],
				'email'     => array( $fields['email'] ),
				'address'   => array(
					'@type'           => 'PostalAddress',
					'streetAddress'   => $fields['streetAddress'],
					'addressLocality' => $fields['addressLocality'],
					'addressRegion'   => $fields['addressRegion'],
					'postalCode'      => $fields['postalCode'],
					'addressCountry'  => array(
						'@type' => 'Country',
						'name'  => $fields['addressCountry'],
					),
				),
			),
			// Node 3: Person (Founder)
			array(
				'@type'    => 'Person',
				'@id'      => $founder_id,
				'name'     => $fields['founder.name'],
				'jobTitle' => $fields['founder.jobTitle'],
				'worksFor' => array( '@id' => $business_id ),
			),
		),
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_extract_contact_page_fields( $ctx ) {
	$site_url     = trailingslashit( home_url( '/' ) );
	$page_url     = trailingslashit( $ctx['url'] );
	$webpage_id   = $page_url . '#webpage';
	$business_id  = $site_url . '#localbusiness';
	$website_id   = $site_url . '#website';

	$address = myaio_sfe_business_address_parts();
	$email   = myaio_sfe_business_email( $ctx['html'] );

	$fields = myaio_sfe_normalize_fields(
		array_merge(
			array(
				'name (Page)'     => myaio_sfe_meta_title( $ctx['html'], $ctx['post_id'] ),
				'description'     => myaio_sfe_meta_description( $ctx['html'], $ctx['post_id'] ),
				'url'             => $page_url,
				'isPartOf[@id]'   => $website_id,
				'about[@id]'      => $business_id,
				'name (Business)' => get_bloginfo( 'name' ),
				'telephone'       => myaio_sfe_business_phone( $ctx['html'] ),
				'email'           => $email,
			),
			$address
		)
	);

	$schema = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			// Node 1: ContactPage
			array(
				'@type'       => 'ContactPage',
				'@id'         => $webpage_id,
				'url'         => $fields['url'],
				'name'        => $fields['name (Page)'],
				'description' => $fields['description'],
				'isPartOf'    => array( '@id' => $website_id ),
				'about'       => array( '@id' => $business_id ),
			),
			// Node 2: LocalBusiness
			array(
				'@type'     => 'LocalBusiness',
				'@id'       => $business_id,
				'name'      => $fields['name (Business)'],
				'url'       => $site_url,
				'telephone' => $fields['telephone'],
				'email'     => array( $fields['email'] ),
				'address'   => array(
					'@type'           => 'PostalAddress',
					'streetAddress'   => $fields['streetAddress'],
					'addressLocality' => $fields['addressLocality'],
					'addressRegion'   => $fields['addressRegion'],
					'postalCode'      => $fields['postalCode'],
					'addressCountry'  => array(
						'@type' => 'Country',
						'name'  => $fields['addressCountry'],
					),
				),
			),
		),
	);

	return myaio_sfe_build_result( $fields, $schema );
}

function myaio_sfe_url_to_post_id_safe( $url ) {
	$post_id = function_exists( 'myaio_sac_resolve_url_to_post_id' ) ? myaio_sac_resolve_url_to_post_id( $url ) : url_to_postid( $url );
	return $post_id ? absint( $post_id ) : 0;
}

function myaio_sfe_fetch_html( $url ) {
	$response = wp_remote_get(
		$url,
		array(
			'timeout'     => 15,
			'redirection' => 3,
			'user-agent'  => 'MYAIO Schema Field Extractor/' . get_bloginfo( 'version' ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	return array( 'status' => (int) wp_remote_retrieve_response_code( $response ), 'html' => (string) wp_remote_retrieve_body( $response ) );
}

function myaio_sfe_build_result( $fields, $schema ) {
	$fields = myaio_sfe_normalize_fields( $fields );
	return array(
		'fields'         => $fields,
		'missing_fields' => myaio_sfe_collect_missing_field_keys( $fields ),
		'preview_schema' => myaio_sfe_replace_empty_with_na( $schema ),
		'json_ld'        => wp_json_encode( myaio_sfe_replace_empty_with_na( $schema ), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ),
	);
}

/**
 * Keys in $fields whose normalized value is NA (or an array of only NA).
 */
function myaio_sfe_collect_missing_field_keys( $fields ) {
	$missing = array();
	foreach ( $fields as $key => $value ) {
		if ( myaio_sfe_is_missing_value( $value ) ) {
			$missing[] = $key;
		}
	}
	return array_values( $missing );
}

function myaio_sfe_is_missing_value( $value ) {
	if ( is_array( $value ) ) {
		if ( empty( $value ) ) {
			return true;
		}
		foreach ( $value as $item ) {
			if ( ! myaio_sfe_is_missing_value( $item ) ) {
				return false;
			}
		}
		return true;
	}
	return 'NA' === $value;
}

function myaio_sfe_normalize_fields( $fields ) {
	foreach ( $fields as $key => $value ) {
		$fields[ $key ] = myaio_sfe_na( $value );
	}
	return $fields;
}

function myaio_sfe_na( $value ) {
	if ( is_array( $value ) ) {
		$out = array();
		foreach ( $value as $item ) {
			$item = myaio_sfe_na( $item );
			if ( 'NA' !== $item ) {
				$out[] = $item;
			}
		}
		return empty( $out ) ? array( 'NA' ) : $out;
	}
	// Preserve integers and floats — do not cast to string
	if ( is_int( $value ) || is_float( $value ) ) {
		return $value;
	}
	// Decode all HTML entities (&amp; &#8217; &nbsp; etc.) and strip tags
	$value = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$value = trim( wp_strip_all_tags( $value ) );
	// Remove any remaining numeric/hex entities
	$value = preg_replace( '/&#?[a-zA-Z0-9]+;/', '', $value );
	$value = trim( $value );
	return '' === $value ? 'NA' : $value;
}

function myaio_sfe_replace_empty_with_na( $value ) {
	if ( is_array( $value ) ) {
		foreach ( $value as $key => $item ) {
			$value[ $key ] = myaio_sfe_replace_empty_with_na( $item );
		}
		return $value;
	}
	return myaio_sfe_na( $value );
}

function myaio_sfe_meta_title( $html, $post_id = 0 ) {
	if ( $post_id ) {
		$title = get_post_meta( $post_id, '_yoast_wpseo_title', true );
		if ( empty( $title ) ) { $title = get_post_meta( $post_id, 'rank_math_title', true ); }
		if ( empty( $title ) ) { $title = get_post_meta( $post_id, '_aioseo_title', true ); }
		if ( empty( $title ) ) { $title = get_the_title( $post_id ); }
		if ( ! empty( $title ) ) { return trim( wp_strip_all_tags( html_entity_decode( (string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ); }
	}
	$og = myaio_sfe_meta_attr( $html, 'og:title' );
	if ( $og ) { return html_entity_decode( $og, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); }
	if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $html, $m ) ) {
		return trim( wp_strip_all_tags( html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}
	return '';
}

function myaio_sfe_meta_description( $html, $post_id = 0 ) {
	if ( $post_id ) {
		$desc = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
		if ( empty( $desc ) ) { $desc = get_post_meta( $post_id, 'rank_math_description', true ); }
		if ( empty( $desc ) ) { $desc = get_post_meta( $post_id, '_aioseo_description', true ); }
		if ( empty( $desc ) ) { $desc = get_the_excerpt( $post_id ); }
		if ( ! empty( $desc ) ) { return trim( wp_strip_all_tags( html_entity_decode( (string) $desc, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ); }
	}
	$desc = myaio_sfe_meta_name( $html, 'description' );
	if ( ! $desc ) { $desc = myaio_sfe_meta_attr( $html, 'og:description' ); }
	return $desc ? html_entity_decode( $desc, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
}

function myaio_sfe_meta_name( $html, $name ) {
	$pattern = '/<meta[^>]+name=["\']' . preg_quote( $name, '/' ) . '["\'][^>]+content=["\']([^"\']*)["\'][^>]*>/i';
	if ( preg_match( $pattern, $html, $m ) ) {
		return trim( wp_strip_all_tags( html_entity_decode( $m[1], ENT_QUOTES, get_bloginfo( 'charset' ) ) ) );
	}
	return '';
}

function myaio_sfe_meta_attr( $html, $property ) {
	$pattern = '/<meta[^>]+(?:property|name)=["\']' . preg_quote( $property, '/' ) . '["\'][^>]+content=["\']([^"\']*)["\'][^>]*>/i';
	if ( preg_match( $pattern, $html, $m ) ) {
		return esc_url_raw( $m[1] ) === $m[1] ? esc_url_raw( $m[1] ) : trim( wp_strip_all_tags( html_entity_decode( $m[1], ENT_QUOTES, get_bloginfo( 'charset' ) ) ) );
	}
	return '';
}

function myaio_sfe_site_logo( $html ) {
	$custom_logo_id = get_theme_mod( 'custom_logo' );
	if ( $custom_logo_id ) {
		$src = wp_get_attachment_image_url( $custom_logo_id, 'full' );
		if ( $src ) { return esc_url_raw( $src ); }
	}
	$site_icon = get_site_icon_url();
	if ( $site_icon ) { return esc_url_raw( $site_icon ); }
	$og = myaio_sfe_meta_attr( $html, 'og:logo' );
	if ( $og ) { return esc_url_raw( $og ); }
	if ( preg_match( '/<header[\s\S]*?<img[^>]+src=["\']([^"\']+)["\'][^>]*>/i', $html, $m ) ) {
		return esc_url_raw( myaio_sfe_abs_url( $m[1] ) );
	}
	return '';
}

function myaio_sfe_post_image( $html, $post_id ) {
	if ( $post_id && has_post_thumbnail( $post_id ) ) {
		$src = get_the_post_thumbnail_url( $post_id, 'full' );
		if ( $src ) { return esc_url_raw( $src ); }
	}
	$og = myaio_sfe_meta_attr( $html, 'og:image' );
	if ( $og ) { return esc_url_raw( myaio_sfe_abs_url( $og ) ); }
	if ( preg_match( '/<article[\s\S]*?<img[^>]+src=["\']([^"\']+)["\'][^>]*>/i', $html, $m ) ) {
		return esc_url_raw( myaio_sfe_abs_url( $m[1] ) );
	}
	if ( preg_match( '/<img[^>]+src=["\']([^"\']+)["\'][^>]*>/i', $html, $m ) ) {
		return esc_url_raw( myaio_sfe_abs_url( $m[1] ) );
	}
	return '';
}

function myaio_sfe_social_profiles( $html ) {
	$profiles = array();
	$domains  = array( 'facebook.com', 'linkedin.com', 'twitter.com', 'x.com', 'instagram.com', 'youtube.com', 'tiktok.com', 'pinterest.com' );
	if ( preg_match_all( '/<a[^>]+href=["\']([^"\']+)["\'][^>]*>/i', $html, $matches ) ) {
		foreach ( $matches[1] as $href ) {
			$href = esc_url_raw( myaio_sfe_abs_url( $href ) );
			foreach ( $domains as $domain ) {
				if ( false !== stripos( $href, $domain ) ) { $profiles[] = $href; break; }
			}
		}
	}
	return array_values( array_unique( array_filter( $profiles ) ) );
}

function myaio_sfe_extract_item_links( $html, $base_url ) {
	$items    = array();
	$seen_urls = array();
	$page_url  = trailingslashit( $base_url );

	if ( preg_match_all( '/<a[^>]+href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', $html, $matches, PREG_SET_ORDER ) ) {
		foreach ( $matches as $m ) {
			$raw_href = trim( $m[1] );

			// Skip tel:, mailto:, javascript: and other non-http schemes
			if ( preg_match( '/^(tel:|mailto:|javascript:|#)/i', $raw_href ) ) { continue; }

			$name = trim( wp_strip_all_tags( html_entity_decode( $m[2], ENT_QUOTES, get_bloginfo( 'charset' ) ) ) );
			$url  = esc_url_raw( myaio_sfe_abs_url( $raw_href ) );

			// Basic validity checks
			if ( '' === $name || '' === $url || strlen( $name ) < 3 ) { continue; }
			if ( false !== strpos( $url, '#' ) ) { continue; }

			// Must be internal link
			if ( 0 !== strpos( $url, home_url() ) ) { continue; }

			// Skip the current page URL itself
			if ( trailingslashit( $url ) === $page_url ) { continue; }

			// Deduplicate by URL
			$url_key = trailingslashit( $url );
			if ( isset( $seen_urls[ $url_key ] ) ) { continue; }
			$seen_urls[ $url_key ] = true;

			$items[] = array( 'name' => $name, 'url' => $url );
			if ( count( $items ) >= 20 ) { break; }
		}
	}
	return $items;
}

function myaio_sfe_itemlist_schema( $items ) {
	$out = array();
	$i = 1;
	foreach ( $items as $item ) {
		$out[] = array( '@type' => 'ListItem', 'position' => $i, 'name' => myaio_sfe_na( $item['name'] ), 'url' => myaio_sfe_na( $item['url'] ) );
		$i++;
	}
	if ( empty( $out ) ) { $out[] = array( '@type' => 'ListItem', 'position' => 1, 'name' => 'NA', 'url' => 'NA' ); }
	return $out;
}

function myaio_sfe_pluck( $items, $key ) {
	$out = array();
	foreach ( $items as $item ) {
		if ( isset( $item[ $key ] ) && '' !== trim( (string) $item[ $key ] ) ) { $out[] = $item[ $key ]; }
	}
	return $out;
}

function myaio_sfe_extract_faqs( $html ) {
	$faqs = array();
	if ( preg_match_all( '/<h[2-4][^>]*>(.*?)<\/h[2-4]>\s*<p[^>]*>(.*?)<\/p>/is', $html, $matches, PREG_SET_ORDER ) ) {
		foreach ( $matches as $m ) {
			$q = trim( wp_strip_all_tags( $m[1] ) );
			if ( false === strpos( $q, '?' ) ) { continue; }
			$faqs[] = array( 'question' => $q, 'answer' => trim( wp_strip_all_tags( $m[2] ) ) );
			if ( count( $faqs ) >= 20 ) { break; }
		}
	}
	return $faqs;
}

function myaio_sfe_schema_nodes( $data ) {
	$nodes = array();
	if ( empty( $data ) || ! is_array( $data ) ) { return $nodes; }
	if ( isset( $data['@graph'] ) && is_array( $data['@graph'] ) ) { return $data['@graph']; }
	$nodes[] = $data;
	return $nodes;
}

function myaio_sfe_recent_posts_items() {
	$items = array();
	$q = new WP_Query( array( 'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 10, 'no_found_rows' => true ) );
	if ( $q->have_posts() ) {
		foreach ( $q->posts as $post ) {
			$items[] = array( 'name' => get_the_title( $post ), 'url' => get_permalink( $post ) );
		}
	}
	wp_reset_postdata();
	return $items;
}

function myaio_sfe_product_images( $html, $post_id, $product ) {
	$images = array();
	if ( $product ) {
		$image_id = $product->get_image_id();
		if ( $image_id ) { $images[] = wp_get_attachment_image_url( $image_id, 'full' ); }
		foreach ( $product->get_gallery_image_ids() as $gid ) { $images[] = wp_get_attachment_image_url( $gid, 'full' ); }
	}
	$main = myaio_sfe_post_image( $html, $post_id );
	if ( $main ) { $images[] = $main; }
	return array_values( array_unique( array_filter( array_map( 'esc_url_raw', $images ) ) ) );
}

function myaio_sfe_product_brand( $post_id ) {
	if ( ! $post_id ) { return ''; }
	foreach ( array( 'product_brand', 'pa_brand', 'brand' ) as $tax ) {
		$terms = get_the_terms( $post_id, $tax );
		if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) { return $terms[0]->name; }
	}
	return get_post_meta( $post_id, 'brand', true );
}

function myaio_sfe_product_availability( $product ) {
	if ( ! $product ) { return ''; }
	$status = $product->get_stock_status();
	if ( 'instock' === $status ) { return 'InStock'; }
	if ( 'outofstock' === $status ) { return 'OutOfStock'; }
	if ( 'onbackorder' === $status ) { return 'PreOrder'; }
	return '';
}

function myaio_sfe_business_address_parts() {
	return array(
		'streetAddress'   => myaio_sfe_option_first( array( 'myaio_street_address', 'myaio_business_street_address', 'myaio_address' ) ),
		'addressLocality' => myaio_sfe_option_first( array( 'myaio_address_locality', 'myaio_business_city', 'myaio_city' ) ),
		'addressRegion'   => myaio_sfe_option_first( array( 'myaio_address_region', 'myaio_business_state', 'myaio_state' ) ),
		'postalCode'      => myaio_sfe_option_first( array( 'myaio_postal_code', 'myaio_business_zip', 'myaio_zip' ) ),
		'addressCountry'  => myaio_sfe_option_first( array( 'myaio_address_country', 'myaio_business_country', 'myaio_country' ) ),
	);
}

function myaio_sfe_business_phone( $html = '' ) {
	// 1. WP options first
	$phone = myaio_sfe_option_first( array( 'myaio_business_phone', 'myaio_phone', 'myaio_telephone' ) );
	if ( $phone ) { return $phone; }

	if ( ! $html ) { return ''; }

	// 2. tel: href — get the display text of the anchor, not the href value
	if ( preg_match( '/href=["\']tel:[^"\']+["\'][^>]*>(.*?)<\/a>/is', $html, $m ) ) {
		$display = trim( wp_strip_all_tags( $m[1] ) );
		if ( $display && preg_match( '/[\d]/', $display ) ) {
			return sanitize_text_field( $display );
		}
	}

	// 3. Fallback: raw tel: href value
	if ( preg_match( '/href=["\']tel:([^"\']+)["\']/', $html, $m ) ) {
		$tel = trim( $m[1] );
		if ( $tel ) { return sanitize_text_field( $tel ); }
	}

	// 4. Existing JSON-LD on page
	if ( preg_match_all( '/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $matches ) ) {
		foreach ( $matches[1] as $json ) {
			$data  = json_decode( trim( $json ), true );
			if ( ! is_array( $data ) ) { continue; }
			$nodes = isset( $data['@graph'] ) ? $data['@graph'] : array( $data );
			foreach ( $nodes as $node ) {
				if ( ! empty( $node['telephone'] ) ) { return sanitize_text_field( $node['telephone'] ); }
			}
		}
	}

	// 5. Phone number pattern in visible text
	if ( preg_match( '/(?:\+?[\d][\d\s\-().]{6,}[\d])/', wp_strip_all_tags( $html ), $m ) ) {
		$cleaned = trim( $m[0] );
		if ( strlen( preg_replace( '/\D/', '', $cleaned ) ) >= 7 ) {
			return sanitize_text_field( $cleaned );
		}
	}

	return '';
}

function myaio_sfe_business_email( $html = '' ) {
	// 1. WP options first
	$email = myaio_sfe_option_first( array( 'myaio_business_email', 'myaio_email' ) );
	if ( $email ) { return $email; }

	if ( ! $html ) { return ''; }

	// 2. mailto: href links only — most reliable source on the page
	if ( preg_match( '/href=["\']mailto:([^"\'?]+)["\']/', $html, $m ) ) {
		$mail = trim( $m[1] );
		if ( $mail && is_email( $mail ) ) { return sanitize_email( $mail ); }
	}

	return '';
}

function myaio_sfe_business_hours() {
	// Try to get per-day hours from WP options
	$days = array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' );
	$specs = array();

	foreach ( $days as $day ) {
		$day_key  = strtolower( $day );
		$opens    = myaio_sfe_option_first( array(
			'myaio_hours_' . $day_key . '_opens',
			'myaio_' . $day_key . '_opens',
		) );
		$closes   = myaio_sfe_option_first( array(
			'myaio_hours_' . $day_key . '_closes',
			'myaio_' . $day_key . '_closes',
		) );
		$specs[] = array(
			'dayOfWeek' => $day,
			'opens'     => $opens ? $opens : '',
			'closes'    => $closes ? $closes : '',
		);
	}

	// Fallback: single opens/closes for all days
	$global_opens  = myaio_sfe_option_first( array( 'myaio_business_opens', 'myaio_opening_time' ) );
	$global_closes = myaio_sfe_option_first( array( 'myaio_business_closes', 'myaio_closing_time' ) );
	$days_array    = myaio_sfe_option_first_array( array( 'myaio_business_days', 'myaio_day_of_week' ) );

	if ( $global_opens || $global_closes ) {
		// If global hours set, apply to all days (or specific days if dayOfWeek set)
		$apply_days = ! empty( $days_array ) ? $days_array : $days;
		$specs = array();
		foreach ( $days as $day ) {
			$opens  = in_array( $day, $apply_days, true ) ? $global_opens  : '';
			$closes = in_array( $day, $apply_days, true ) ? $global_closes : '';
			$specs[] = array(
				'dayOfWeek' => $day,
				'opens'     => $opens,
				'closes'    => $closes,
			);
		}
	}

	return $specs;
}

function myaio_sfe_area_served() {
	$value = myaio_sfe_option_first( array( 'myaio_area_served', 'myaio_business_area_served', 'myaio_knowledge_graph_area_served' ) );
	return $value ? $value : wp_parse_url( home_url( '/' ), PHP_URL_HOST );
}

function myaio_sfe_currency() {
	if ( function_exists( 'get_woocommerce_currency' ) ) { return get_woocommerce_currency(); }
	$value = myaio_sfe_option_first( array( 'myaio_price_currency', 'myaio_currency' ) );
	return $value ? $value : '';
}

function myaio_sfe_available_languages() {
	return myaio_sfe_option_first_array( array( 'myaio_available_languages', 'myaio_languages' ) );
}

function myaio_sfe_area_from_title_or_option( $ctx ) {
	$title = myaio_sfe_meta_title( $ctx['html'], $ctx['post_id'] );
	$name = myaio_sfe_option_first( array( 'myaio_area_name', 'myaio_city' ) );
	if ( ! $name && preg_match( '/\bin\s+([^,|\-]+)(?:,\s*([A-Z]{2}))?/i', $title, $m ) ) {
		$name = trim( $m[1] );
		$region = isset( $m[2] ) ? trim( $m[2] ) : '';
	} else {
		$region = myaio_sfe_option_first( array( 'myaio_address_region', 'myaio_business_state', 'myaio_state' ) );
	}
	$country = myaio_sfe_option_first( array( 'myaio_address_country', 'myaio_business_country', 'myaio_country' ) );
	return array( 'name' => $name, 'region' => $region, 'country' => $country );
}

function myaio_sfe_first_taxonomy_name( $post_id ) {
	if ( ! $post_id ) { return ''; }
	foreach ( array( 'service_category', 'product_cat', 'category' ) as $tax ) {
		$terms = get_the_terms( $post_id, $tax );
		if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) { return $terms[0]->name; }
	}
	return '';
}

function myaio_sfe_option_first( $keys ) {
	foreach ( $keys as $key ) {
		$value = get_option( $key, '' );
		if ( is_array( $value ) ) { $value = implode( ', ', array_filter( array_map( 'sanitize_text_field', $value ) ) ); }
		if ( is_string( $value ) && '' !== trim( $value ) ) { return sanitize_text_field( $value ); }
	}
	return '';
}

function myaio_sfe_option_first_array( $keys ) {
	foreach ( $keys as $key ) {
		$value = get_option( $key, '' );
		if ( is_array( $value ) && ! empty( $value ) ) { return array_values( array_filter( array_map( 'sanitize_text_field', $value ) ) ); }
		if ( is_string( $value ) && '' !== trim( $value ) ) { return array_map( 'trim', explode( ',', sanitize_text_field( $value ) ) ); }
	}
	return array();
}

function myaio_sfe_date_only( $value ) {
	$value = trim( (string) $value );
	if ( '' === $value ) { return ''; }
	$time = strtotime( $value );
	return $time ? gmdate( 'Y-m-d', $time ) : $value;
}

function myaio_sfe_abs_url( $maybe_url ) {
	$maybe_url = trim( (string) $maybe_url );
	if ( '' === $maybe_url ) { return ''; }
	if ( 0 === strpos( $maybe_url, '//' ) ) { return is_ssl() ? 'https:' . $maybe_url : 'http:' . $maybe_url; }
	if ( preg_match( '#^https?://#i', $maybe_url ) ) { return $maybe_url; }
	return esc_url_raw( home_url( '/' . ltrim( $maybe_url, '/' ) ) );
}
