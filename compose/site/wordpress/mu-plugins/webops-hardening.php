<?php
/*
 * Plugin Name: WebOps hardening
 * Description: Hides CMS and plugin versions and user logins from anonymous visitors, turns off XML-RPC.
 */

remove_action('wp_head', 'wp_generator');
add_filter('the_generator', '__return_empty_string');
add_filter('xmlrpc_enabled', '__return_false');

$webops_hide_asset_version = static function ($src) {
    if (!is_string($src) || !str_contains($src, 'ver=')) {
        return $src;
    }
    $query = (string) parse_url($src, PHP_URL_QUERY);
    parse_str($query, $args);
    if (!isset($args['ver']) || !is_string($args['ver']) || $args['ver'] === '') {
        return $src;
    }
    $hash = substr(hash_hmac('sha256', $args['ver'], wp_salt('auth')), 0, 12);
    return add_query_arg('ver', $hash, $src);
};
add_filter('style_loader_src', $webops_hide_asset_version, PHP_INT_MAX);
add_filter('script_loader_src', $webops_hide_asset_version, PHP_INT_MAX);
add_filter('script_module_loader_src', $webops_hide_asset_version, PHP_INT_MAX);

add_filter('rest_endpoints', static function (array $endpoints): array {
    if (is_user_logged_in()) {
        return $endpoints;
    }
    foreach (array_keys($endpoints) as $route) {
        if (str_starts_with($route, '/wp/v2/users')) {
            unset($endpoints[$route]);
        }
    }
    return $endpoints;
});

add_action('template_redirect', static function (): void {
    if (is_author() && !is_user_logged_in()) {
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
    }
}, 1);

add_filter('oembed_response_data', static function (array $data): array {
    unset($data['author_name'], $data['author_url']);
    return $data;
});

add_filter('wp_sitemaps_add_provider', static function ($provider, string $name) {
    return $name === 'users' ? false : $provider;
}, 10, 2);

add_filter('login_errors', static function (): string {
    return 'Неверный логин или пароль.';
});
