<?php
/**
 * Uninstall: removes data only when "Delete all plugin data" is enabled in Settings → Advanced.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- removes the plugin's own tables and options on uninstall.

$aisrm_settings = get_option('aisrm_settings', []);

// Always revoke scheduled events and custom roles.
wp_clear_scheduled_hook('aisrm_daily_tick');
foreach (['aisrm_job_crawl', 'aisrm_job_ranks', 'aisrm_job_cwv'] as $aisrm_hook) {
    wp_clear_scheduled_hook($aisrm_hook);
}
remove_role('aisrm_seo_editor');
remove_role('aisrm_client');
foreach (['administrator', 'editor'] as $aisrm_role_name) {
    $aisrm_role = get_role($aisrm_role_name);
    if ($aisrm_role) {
        $aisrm_role->remove_cap('aisrm_view_reports');
        $aisrm_role->remove_cap('aisrm_manage_seo');
    }
}

if (empty($aisrm_settings['delete_on_uninstall'])) {
    return;
}

global $wpdb;
foreach (['changes', 'log', 'keywords', 'rank_history', 'crawl', 'snapshots', 'ai_history'] as $aisrm_table) {
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'aisrm_' . $aisrm_table)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own tables.
}
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
    $wpdb->esc_like('aisrm_') . '%',
    $wpdb->esc_like('_transient_aisrm_') . '%',
    $wpdb->esc_like('_transient_timeout_aisrm_') . '%'
));
$wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_aisrm_cwv', '_aisrm_schema')");
// Image backups are kept on purpose (uploads/aisrm-backups) so originals are never lost by an uninstall.
