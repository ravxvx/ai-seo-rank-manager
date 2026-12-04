<?php
/**
 * Integration bootstrap: loads a real WordPress install that has this plugin active.
 * Usage: WP_LOAD=/path/to/wordpress/wp-load.php vendor/bin/phpunit
 */
$wp_load = getenv('WP_LOAD');
if (!$wp_load || !file_exists($wp_load)) {
    fwrite(STDERR, "Set WP_LOAD to the wp-load.php of a test site with the plugin active.\n");
    exit(1);
}
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require $wp_load;
wp_set_current_user(1);
