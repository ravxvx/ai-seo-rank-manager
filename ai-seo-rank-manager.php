<?php
/**
 * Plugin Name: AI SEO Rank Manager – AI SEO Optimizer & WooCommerce SEO
 * Plugin URI: https://smartsite.ie/
 * Description: AI SEO workspace compatible with Rank Math: Google Search Console + GA4, keyword research and rank tracking (DataForSEO), technical crawler, Core Web Vitals, content intelligence, WooCommerce SEO, approval workflow with rollback and reports.
 * Version: 5.0.0
 * Author: SmartSite
 * Author URI: https://smartsite.ie/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ai-seo-rank-manager
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

// The 1.x plugin ("AI SEO Rank Math Manager", other folder) uses the same class names: never run both.
if (defined('AISRM_VERSION') || in_array('ai-seo-rank-math-manager/ai-seo-rank-math-manager.php', (array) get_option('active_plugins', []), true)) {
    add_action('admin_notices', static function () {
        echo '<div class="notice notice-error"><p>' . esc_html__('AI SEO Rank Manager 5.0: please deactivate and delete the old "AI SEO Rank Math Manager" 1.x plugin. Your settings are kept and migrated.', 'ai-seo-rank-manager') . '</p></div>';
    });
    return;
}

define('AISRM_VERSION', '5.0.0');
define('AISRM_DB_VERSION', '5.0.0');
define('AISRM_FILE', __FILE__);
define('AISRM_DIR', plugin_dir_path(__FILE__));
define('AISRM_URL', plugin_dir_url(__FILE__));
define('AISRM_CAP', 'manage_options');

spl_autoload_register(static function ($class) {
    if (strpos($class, 'AISRM_') !== 0) {
        return;
    }
    $file = AISRM_DIR . 'includes/class-' . strtolower(str_replace('_', '-', $class)) . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, ['AISRM_Install', 'activate']);
register_deactivation_hook(__FILE__, ['AISRM_Install', 'deactivate']);

add_action('plugins_loaded', static function () {
    AISRM_Plugin::instance();
});
