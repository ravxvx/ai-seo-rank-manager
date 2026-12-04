<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IN() placeholders are built dynamically.

/**
 * Tracked keywords: metrics (volume, difficulty, intent) and position history from live Google SERPs.
 */
final class AISRM_Keywords {

    private static function t() {
        return AISRM_Install::table('keywords');
    }

    public static function add($keyword, $target_url = '') {
        global $wpdb;
        $keyword = mb_strtolower(trim(sanitize_text_field($keyword)));
        if ($keyword === '' || mb_strlen($keyword) > 80) {
            return new WP_Error('aisrm_kw', 'Keyword is empty or too long (max 80 characters).');
        }
        $max = (int) AISRM_Settings::get('max_tracked', 50);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE tracked = 1', self::t())) >= $max) {
            return new WP_Error('aisrm_kw_limit', sprintf('You are tracking the maximum of %d keywords. Raise the limit in Settings.', $max));
        }
        $loc  = (int) AISRM_Settings::get('dfs_location_code');
        $lang = (string) AISRM_Settings::get('dfs_language_code');
        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (keyword, target_url, location_code, language_code, tracked, created_at) VALUES (%s, %s, %d, %s, 1, %s)
             ON DUPLICATE KEY UPDATE tracked = 1, target_url = VALUES(target_url)', self::t(),
            $keyword, esc_url_raw($target_url), $loc, $lang, current_time('mysql', true)
        ));
        AISRM_Log::add('admin', 'keyword_added', $keyword);
        return true;
    }

    public static function remove($id) {
        global $wpdb;
        $wpdb->update(self::t(), ['tracked' => 0], ['id' => (int) $id]);
        AISRM_Log::add('admin', 'keyword_untracked', '#' . (int) $id);
    }

    /** Tracked keywords with the previous position, for change arrows. */
    public static function all() {
        global $wpdb;
        $h = AISRM_Install::table('rank_history');
        return $wpdb->get_results($wpdb->prepare(
            'SELECT k.*, (SELECT position FROM %i p WHERE p.keyword_id = k.id ORDER BY p.checked_at DESC LIMIT 1,1) AS prev_position,
                    (SELECT url FROM %i p2 WHERE p2.keyword_id = k.id ORDER BY p2.checked_at DESC LIMIT 1) AS ranking_url,
                    (SELECT COUNT(*) FROM %i p3 WHERE p3.keyword_id = k.id) AS checks
             FROM %i k WHERE k.tracked = 1 ORDER BY k.keyword ASC'
        , $h, $h, $h, self::t()));
    }

    public static function history($id, $limit = 90) {
        global $wpdb;
        return array_reverse($wpdb->get_results($wpdb->prepare(
            'SELECT checked_at, position, url FROM %i WHERE keyword_id = %d ORDER BY checked_at DESC LIMIT %d', AISRM_Install::table('rank_history'),
            $id, $limit
        )));
    }

    /** Pull volume/difficulty/intent for all tracked keywords (one DataForSEO call per 700 keywords). */
    public static function refresh_metrics() {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, keyword FROM %i WHERE tracked = 1', self::t()));
        if (!$rows) {
            return new WP_Error('aisrm_kw_none', 'No tracked keywords yet.');
        }
        $map = [];
        foreach ($rows as $r) {
            $map[$r->keyword] = (int) $r->id;
        }
        $data = AISRM_DataForSEO::keyword_overview(array_keys($map));
        if (is_wp_error($data)) {
            return $data;
        }
        $n = 0;
        foreach ($data as $d) {
            if (!isset($map[$d['keyword']])) {
                continue;
            }
            $wpdb->update(self::t(), [
                'search_volume' => $d['volume'],
                'difficulty'    => $d['difficulty'],
                'cpc'           => $d['cpc'],
                'intent'        => $d['intent'] ? substr($d['intent'], 0, 20) : null,
                'metrics_at'    => current_time('mysql', true),
            ], ['id' => $map[$d['keyword']]]);
            $n++;
        }
        return $n;
    }

    /** Start a new check cycle: every tracked keyword becomes due. */
    public static function reset_cycle() {
        update_option('aisrm_rank_cycle', current_time('mysql', true), false);
    }

    /**
     * Check up to $n keywords that were not checked in the current cycle.
     * @return bool true if more keywords remain.
     */
    public static function check_batch($n = 10) {
        global $wpdb;
        $cycle = get_option('aisrm_rank_cycle', '1970-01-01 00:00:00');
        $rows  = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE tracked = 1 AND (last_checked IS NULL OR last_checked < %s) ORDER BY last_checked ASC LIMIT %d', self::t(),
            $cycle, $n
        ));
        foreach ($rows as $r) {
            $res = AISRM_DataForSEO::serp_position($r->keyword, null, ['location_code' => (int) $r->location_code, 'language_code' => $r->language_code]);
            if (is_wp_error($res)) {
                // Stop the cycle on API/budget errors; do not record a fake "not ranking" result.
                update_option('aisrm_rank_last_error', $res->get_error_message(), false);
                return false;
            }
            $now = current_time('mysql', true);
            $wpdb->insert(AISRM_Install::table('rank_history'), [
                'keyword_id' => $r->id,
                'checked_at' => $now,
                'position'   => $res['position'],
                'url'        => substr((string) $res['url'], 0, 255),
            ]);
            $wpdb->update(self::t(), ['last_checked' => $now, 'last_position' => $res['position']], ['id' => $r->id]);
        }
        delete_option('aisrm_rank_last_error');
        $remaining = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE tracked = 1 AND (last_checked IS NULL OR last_checked < %s)', self::t(), $cycle));
        return $remaining > 0;
    }

    /** Keywords whose position dropped by >= $threshold places (or fell out of top 100) in the last check. */
    public static function drops($threshold = 5) {
        $out = [];
        foreach (self::all() as $k) {
            if ((int) $k->checks < 2 || $k->prev_position === null) {
                continue;
            }
            $now  = $k->last_position === null ? 101 : (int) $k->last_position;
            $prev = (int) $k->prev_position;
            if ($now - $prev >= $threshold) {
                $out[] = ['keyword' => $k->keyword, 'from' => $prev, 'to' => $k->last_position === null ? null : $now];
            }
        }
        return $out;
    }
}
