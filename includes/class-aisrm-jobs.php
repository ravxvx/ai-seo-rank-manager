<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Background jobs. Uses Action Scheduler when available (bundled with WooCommerce and many plugins),
 * otherwise falls back to single WP-Cron events. Long tasks (crawl, rank checks) run in small batches
 * that re-queue themselves, so they never block the admin panel or hit PHP time limits.
 */
final class AISRM_Jobs {

    const GROUP = 'aisrm';

    public static function init() {
        add_action('aisrm_job_crawl', [__CLASS__, 'run_crawl']);
        add_action('aisrm_job_ranks', [__CLASS__, 'run_ranks']);
        add_action('aisrm_job_cwv', [__CLASS__, 'run_cwv']);
    }

    public static function uses_action_scheduler() {
        return function_exists('as_enqueue_async_action') && function_exists('as_has_scheduled_action');
    }

    public static function is_queued($hook) {
        if (self::uses_action_scheduler()) {
            return (bool) as_has_scheduled_action($hook, null, self::GROUP);
        }
        return (bool) wp_next_scheduled($hook);
    }

    public static function enqueue($hook, $delay = 0) {
        if (self::is_queued($hook)) {
            return;
        }
        if (self::uses_action_scheduler()) {
            if ($delay > 0 && function_exists('as_schedule_single_action')) {
                as_schedule_single_action(time() + $delay, $hook, [], self::GROUP);
            } else {
                as_enqueue_async_action($hook, [], self::GROUP);
            }
            return;
        }
        wp_schedule_single_event(time() + max(5, $delay), $hook);
    }

    public static function run_crawl() {
        $more = AISRM_Crawler::process_batch(10);
        if ($more) {
            self::enqueue('aisrm_job_crawl', 2);
        }
    }

    public static function run_ranks() {
        $more = AISRM_Keywords::check_batch(10);
        if ($more) {
            self::enqueue('aisrm_job_ranks', 5);
        }
    }

    public static function run_cwv() {
        $more = AISRM_CWV::process_batch(3);
        if ($more) {
            self::enqueue('aisrm_job_cwv', 10);
        }
    }
}
