<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * One daily tick decides what is due (snapshots, rank checks, crawl, reports, alerts, log pruning),
 * keeping the WP-Cron footprint to a single event.
 */
final class AISRM_Cron {

    const HOOK = 'aisrm_daily_tick';

    public static function init() {
        add_action(self::HOOK, [__CLASS__, 'tick']);
    }

    public static function schedule_all() {
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(strtotime('tomorrow 04:15', current_time('timestamp')) - (int) (get_option('gmt_offset') * HOUR_IN_SECONDS), 'daily', self::HOOK);
        }
    }

    public static function unschedule_all() {
        wp_clear_scheduled_hook(self::HOOK);
        foreach (['aisrm_job_crawl', 'aisrm_job_ranks', 'aisrm_job_cwv'] as $h) {
            wp_clear_scheduled_hook($h);
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions($h, [], AISRM_Jobs::GROUP);
            }
        }
    }

    private static function due($key, $frequency) {
        if ($frequency === 'off') {
            return false;
        }
        $last  = (int) get_option('aisrm_last_' . $key, 0);
        $every = ['daily' => DAY_IN_SECONDS, 'weekly' => WEEK_IN_SECONDS, 'monthly' => 30 * DAY_IN_SECONDS][$frequency] ?? 0;
        return $every && (time() - $last) >= ($every - HOUR_IN_SECONDS);
    }

    private static function mark($key) {
        update_option('aisrm_last_' . $key, time(), false);
    }

    public static function tick() {
        $s = AISRM_Settings::all();

        if (!empty($s['snapshot_daily'])) {
            AISRM_Reports::store_snapshots();
        }
        if (self::due('ranks', $s['rank_frequency']) && AISRM_DataForSEO::is_configured()) {
            AISRM_Keywords::reset_cycle();
            AISRM_Jobs::enqueue('aisrm_job_ranks');
            self::mark('ranks');
        }
        if (self::due('crawl', $s['crawl_frequency'])) {
            AISRM_Crawler::start();
            self::mark('crawl');
        }
        if (self::due('report', $s['report_frequency']) && $s['report_email']) {
            AISRM_Reports::send_email($s['report_frequency'] === 'monthly' ? 30 : 7);
            self::mark('report');
        }
        AISRM_Alerts::run();
        AISRM_Log::prune();
    }
}
