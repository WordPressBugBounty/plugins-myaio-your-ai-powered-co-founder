<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', function () {
    register_rest_route('myaio/v1', '/site-health-flags', [
        'methods'             => WP_REST_Server::READABLE,
        'callback'            => 'myaio_sac_site_health_flags',
        'permission_callback' => 'myaio_sac_permission_check',
    ]);
});

function myaio_sac_site_health_flags( WP_REST_Request $request ) {

    $base_url    = home_url();
    $robots_url  = trailingslashit( $base_url ) . 'robots.txt';
    $sitemap_url = trailingslashit( $base_url ) . 'sitemap.xml';

    // Check robots.txt
    $robots_response = wp_remote_get( $robots_url, [
        'timeout' => 10,
        'redirection' => 5,
    ]);

    $robots_exists = (
        ! is_wp_error( $robots_response ) &&
        wp_remote_retrieve_response_code( $robots_response ) >= 200 &&
        wp_remote_retrieve_response_code( $robots_response ) < 400
    );

    // Check sitemap.xml
    $sitemap_response = wp_remote_get( $sitemap_url, [
        'timeout' => 10,
        'redirection' => 5,
    ]);

    $sitemap_exists = (
        ! is_wp_error( $sitemap_response ) &&
        wp_remote_retrieve_response_code( $sitemap_response ) >= 200 &&
        wp_remote_retrieve_response_code( $sitemap_response ) < 400
    );

    // Check SSL
    $ssl_installed = is_ssl() || stripos( home_url(), 'https://' ) === 0;

    return new WP_REST_Response([
        'robots_txt'  => $robots_exists,
        'sitemap_xml' => $sitemap_exists,
        'ssl'         => $ssl_installed,
        'urls'        => [
            'robots_txt'  => $robots_url,
            'sitemap_xml' => $sitemap_url,
            'site_url'    => $base_url,
        ],
    ], 200);
}