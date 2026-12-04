<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bootstrap: wires modules. Front-end requests only load what is needed for schema output and
 * WooCommerce rules; admin pages, AJAX, REST and CLI load the rest.
 */
final class AISRM_Plugin {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        AISRM_Install::maybe_upgrade();
        if (get_option('aisrm_roles_version') !== AISRM_VERSION) {
            AISRM_Roles::install();
        }
        add_action('init', [$this, 'load_textdomain']);

        AISRM_Cron::init();
        AISRM_Jobs::init();
        AISRM_Content::init();
        AISRM_REST::init();
        AISRM_Woo::init();
        add_action('wp', ['AISRM_Schema', 'init']);

        if (is_admin()) {
            AISRM_Admin::init();
            AISRM_Ajax::init();
            add_action('admin_post_aisrm_google_connect', ['AISRM_Google', 'handle_connect']);
            add_action('admin_post_aisrm_google_callback', ['AISRM_Google', 'handle_callback']);
            add_action('enqueue_block_editor_assets', [$this, 'editor_assets']);
        }
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('aisrm', 'AISRM_CLI');
        }
    }

    public function load_textdomain() {
        load_plugin_textdomain('ai-seo-rank-manager', false, dirname(plugin_basename(AISRM_FILE)) . '/languages');
    }

    public function editor_assets() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || empty($screen->post_type) || !AISRM_Roles::can_view() || !current_user_can('edit_posts')) {
            return;
        }
        wp_enqueue_script('aisrm-editor', AISRM_URL . 'assets/editor.js', ['wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n'], AISRM_VERSION, true);
        wp_set_script_translations('aisrm-editor', 'ai-seo-rank-manager', AISRM_DIR . 'languages');
    }
}
