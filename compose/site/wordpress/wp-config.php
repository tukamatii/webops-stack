<?php
function webops_env(string $name): string
{
    $value = getenv($name);
    return $value === false ? '' : $value;
}

define('DB_NAME', webops_env('DB_NAME'));
define('DB_USER', webops_env('DB_USER'));
define('DB_PASSWORD', webops_env('DB_PASSWORD'));
define('DB_HOST', webops_env('DB_HOST'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');

if (webops_env('DB_SSL') === 'true') {
    define('MYSQL_CLIENT_FLAGS', MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT);
}

foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $key) {
    $value = webops_env('WP_' . $key);
    if (strlen($value) < 32) {
        error_log("wp-config: WP_{$key} is missing or shorter than 32 characters");
        http_response_code(500);
        exit(1);
    }
    define($key, $value);
}

$table_prefix = 'wp_';

define('WP_HOME', 'https://' . webops_env('SITE_DOMAIN'));
define('WP_SITEURL', WP_HOME);
define('WP_ENVIRONMENT_TYPE', 'production');
define('WP_DEBUG', false);
define('WP_DEBUG_DISPLAY', false);
define('FORCE_SSL_ADMIN', true);
define('DISALLOW_FILE_EDIT', true);
define('DISALLOW_FILE_MODS', !(defined('WP_CLI') && WP_CLI));
define('AUTOMATIC_UPDATER_DISABLED', true);
define('DISABLE_WP_CRON', true);
define('WP_POST_REVISIONS', 20);

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/public/');
}

require_once ABSPATH . 'wp-settings.php';
