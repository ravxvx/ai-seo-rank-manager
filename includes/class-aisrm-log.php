<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IN() placeholders are built dynamically.

/**
 * Admin activity and API usage log (with real costs where the provider reports them).
 */
final class AISRM_Log {

    public static function add($channel, $action, $message = '', $status = 'ok', $cost = 0, $tokens_in = 0, $tokens_out = 0) {
        global $wpdb;
        $wpdb->insert(AISRM_Install::table('log'), [
            'created_at' => current_time('mysql', true),
            'user_id'    => get_current_user_id(),
            'channel'    => substr(sanitize_key($channel), 0, 20),
            'action'     => substr(sanitize_text_field($action), 0, 80),
            'status'     => $status === 'ok' ? 'ok' : 'error',
            'message'    => is_string($message) ? wp_strip_all_tags($message) : wp_json_encode($message),
            'cost'       => (float) $cost,
            'tokens_in'  => (int) $tokens_in,
            'tokens_out' => (int) $tokens_out,
        ]);
    }

    /** Sum of logged cost for a channel in the current calendar month (UTC). */
    public static function month_cost($channel) {
        global $wpdb;
        $start = gmdate('Y-m-01 00:00:00');
        return (float) $wpdb->get_var($wpdb->prepare(
            'SELECT COALESCE(SUM(cost),0) FROM %i WHERE channel = %s AND created_at >= %s', AISRM_Install::table('log'),
            $channel,
            $start
        ));
    }

    /** Number of calls in this month whose cost could not be computed (unknown model price). */
    public static function month_unpriced($channel) {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i' . " WHERE channel = %s AND created_at >= %s AND cost = 0 AND tokens_in > 0 AND status = 'ok'", AISRM_Install::table('log'),
            $channel,
            gmdate('Y-m-01 00:00:00')
        ));
    }

    public static function recent($limit = 100, $channel = '') {
        global $wpdb;
        $t = AISRM_Install::table('log');
        if ($channel) {
            return $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE channel = %s ORDER BY id DESC LIMIT %d", $t, $channel, $limit));
        }
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY id DESC LIMIT %d", $t, $limit));
    }

    public static function prune() {
        global $wpdb;
        $days = (int) AISRM_Settings::get('log_retention_days', 180);
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s', AISRM_Install::table('log'), gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)));
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s', AISRM_Install::table('ai_history'), gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)));
    }
}
