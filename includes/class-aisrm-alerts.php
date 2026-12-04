<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IN() placeholders are built dynamically.

/**
 * Alerts by e-mail and/or Slack (incoming webhook): ranking drops, new 404s found by the crawler,
 * sudden drop of Search Console clicks, and pages that lost indexing (URL Inspection API).
 * Each alert is sent once (deduplicated for 7 days).
 */
final class AISRM_Alerts {

    public static function run() {
        $s = AISRM_Settings::all();
        if (empty($s['alerts_enabled'])) {
            return [];
        }
        $alerts = [];

        foreach (AISRM_Keywords::drops((int) ($s['alert_rank_drop'] ?? 5)) as $d) {
            $alerts[] = ['key' => 'rank:' . $d['keyword'] . ':' . $d['to'], 'msg' => sprintf(/* translators: 1: keyword, 2: previous position, 3: new position. */ __('Ranking drop: "%1$s" moved from %2$d to %3$s', 'ai-seo-rank-manager'), $d['keyword'], $d['from'], $d['to'] === null ? '>100' : $d['to'])];
        }

        $run  = AISRM_Crawler::current_run();
        $prev = (string) get_option('aisrm_crawl_prev_run', '');
        if ($run && get_option('aisrm_crawl_summary_' . $run)) {
            global $wpdb;
            $t     = AISRM_Install::table('crawl');
            $now   = $wpdb->get_col($wpdb->prepare("SELECT url FROM %i WHERE run_id = %s AND status_code IN (404,410) AND depth < 255", $t, $run));
            $known = $prev ? $wpdb->get_col($wpdb->prepare("SELECT url FROM %i WHERE run_id = %s AND status_code IN (404,410)", $t, $prev)) : [];
            $new   = array_diff($now, $known);
            if ($new) {
                $alerts[] = ['key' => '404:' . $run, 'msg' => sprintf(/* translators: 1: number of broken pages, 2: list of URLs. */ _n('%1$d new broken page (404) found by the crawler: %2$s', '%1$d new broken pages (404) found by the crawler: %2$s', count($new), 'ai-seo-rank-manager'), count($new), implode(', ', array_slice($new, 0, 5)))];
            }
        }

        if (AISRM_Google::is_connected() && AISRM_Settings::get('gsc_site')) {
            list($s1, $e1) = AISRM_Google::range(7);
            list($s0, $e0) = AISRM_Google::range(7, 7);
            $a = AISRM_Google::gsc_totals($s1, $e1);
            $b = AISRM_Google::gsc_totals($s0, $e0);
            $threshold = (int) ($s['alert_traffic_drop'] ?? 30);
            if (!is_wp_error($a) && !is_wp_error($b) && $b['clicks'] >= 20) {
                $pct = AISRM_Reports::pct($a['clicks'], $b['clicks']);
                if ($pct !== null && $pct <= -$threshold) {
                    $alerts[] = ['key' => 'traffic:' . $e1, 'msg' => sprintf(/* translators: 1: percentage drop, 2: clicks last week, 3: clicks this week. */ __('Search Console clicks fell %1$s%% week over week (%2$d → %3$d).', 'ai-seo-rank-manager'), number_format_i18n($pct, 1), $b['clicks'], $a['clicks'])];
                }
            }
            // Indexing check of the top pages (rotating 5 URLs/day to respect the 2,000/day inspection quota).
            $top = get_transient('aisrm_top_pages');
            if (!is_array($top)) {
                list($s, $e) = AISRM_Google::range(28);
                $rows = AISRM_Google::gsc_query(['page'], $s, $e, 25);
                $top  = is_wp_error($rows) ? [] : array_map(static function ($r) { return $r['keys'][0]; }, $rows);
                set_transient('aisrm_top_pages', $top, WEEK_IN_SECONDS);
            }
            $offset = (int) get_option('aisrm_inspect_offset', 0);
            $slice  = array_slice($top, $offset, 5);
            update_option('aisrm_inspect_offset', ($offset + 5) >= count($top) ? 0 : $offset + 5, false);
            foreach ($slice as $url) {
                $r = AISRM_Google::inspect_url($url);
                if (is_wp_error($r)) {
                    break;
                }
                $verdict = $r['indexStatusResult']['verdict'] ?? '';
                $state   = $r['indexStatusResult']['coverageState'] ?? '';
                update_option('aisrm_index_' . md5($url), ['url' => $url, 'verdict' => $verdict, 'state' => $state, 'checked' => time()], false);
                if ($verdict && $verdict !== 'PASS') {
                    $alerts[] = ['key' => 'index:' . $url . ':' . $verdict, 'msg' => sprintf(/* translators: 1: URL, 2: indexing status. */ __('Indexing problem: %1$s – %2$s', 'ai-seo-rank-manager'), $url, $state ?: $verdict)];
                }
            }
        }

        $sent    = (array) get_option('aisrm_alerts_sent', []);
        $fresh   = [];
        foreach ($sent as $k => $ts) {
            if ($ts < time() - WEEK_IN_SECONDS) {
                unset($sent[$k]);
            }
        }
        foreach ($alerts as $a) {
            if (!isset($sent[md5($a['key'])])) {
                $fresh[]               = $a['msg'];
                $sent[md5($a['key'])] = time();
            }
        }
        update_option('aisrm_alerts_sent', $sent, false);
        update_option('aisrm_alerts_last', ['time' => time(), 'items' => array_column($alerts, 'msg')], false);
        if ($fresh) {
            self::deliver($fresh);
        }
        return $fresh;
    }

    public static function deliver(array $messages) {
        $s     = AISRM_Settings::all();
        $title = sprintf(/* translators: %s: site name. */ __('[%s] SEO alerts', 'ai-seo-rank-manager'), wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES));
        if (!empty($s['report_email']) && !empty($s['alerts_email'])) {
            wp_mail(array_map('trim', explode(',', $s['report_email'])), $title, "• " . implode("\n• ", $messages) . "\n\n" . admin_url('admin.php?page=aisrm-dashboard'));
        }
        $hook = AISRM_Settings::get_secret('slack_webhook');
        if ($hook && strpos($hook, 'https://hooks.slack.com/') === 0) {
            wp_remote_post($hook, ['timeout' => 15, 'headers' => ['Content-Type' => 'application/json'], 'body' => wp_json_encode(['text' => "*" . $title . "*\n• " . implode("\n• ", $messages)])]);
        }
        AISRM_Log::add('admin', 'alerts_sent', implode(' | ', $messages));
    }
}
