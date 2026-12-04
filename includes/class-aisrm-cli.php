<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * WP-CLI commands: wp aisrm <command>
 */
final class AISRM_CLI {

    /**
     * Crawl the site synchronously and print a summary.
     *
     * ## OPTIONS
     * [--limit=<n>]
     * : Maximum URLs (overrides the setting for this run).
     */
    public function crawl($args, $assoc) {
        if (!empty($assoc['limit'])) {
            AISRM_Settings::update(['crawl_limit' => max(10, (int) $assoc['limit'])]);
        }
        $run = AISRM_Crawler::start();
        WP_CLI::log('Crawl run ' . $run . ' started.');
        while (AISRM_Crawler::process_batch(10)) {
            $s = AISRM_Crawler::state();
            WP_CLI::log(sprintf('Done %d, queued %d', $s['done'] ?? 0, $s['queued'] ?? 0));
        }
        $sum = get_option('aisrm_crawl_summary_' . $run, []);
        WP_CLI::success(sprintf('Crawl finished: %d pages, health %d/100, %d errors, %d warnings.', $sum['pages'] ?? 0, $sum['health'] ?? 0, $sum['by_level']['error'] ?? 0, $sum['by_level']['warning'] ?? 0));
    }

    /** Check positions of all tracked keywords now (DataForSEO, costs apply). */
    public function ranks() {
        AISRM_Keywords::reset_cycle();
        while (AISRM_Keywords::check_batch(10)) {
            WP_CLI::log('Batch done…');
        }
        $err = get_option('aisrm_rank_last_error');
        if ($err) {
            WP_CLI::error($err);
        }
        WP_CLI\Utils\format_items('table', array_map(static function ($k) {
            return ['keyword' => $k->keyword, 'position' => $k->last_position === null ? '>100' : $k->last_position, 'previous' => $k->prev_position === null ? '–' : $k->prev_position];
        }, AISRM_Keywords::all()), ['keyword', 'position', 'previous']);
    }

    /**
     * Send the report e-mail now.
     *
     * [--days=<days>]
     * : 7, 28 or 90. Default 7.
     * [--to=<emails>]
     */
    public function report($args, $assoc) {
        $r = AISRM_Reports::send_email((int) ($assoc['days'] ?? 7), (string) ($assoc['to'] ?? ''));
        is_wp_error($r) ? WP_CLI::error($r->get_error_message()) : WP_CLI::success('Report sent.');
    }

    /** Store today's GSC/GA4 snapshot and run alerts. */
    public function daily() {
        AISRM_Cron::tick();
        WP_CLI::success('Daily tasks executed.');
    }

    /**
     * Manage the change queue.
     *
     * ## OPTIONS
     * <action>
     * : list | apply | reject | rollback
     * [<id>]
     * [--status=<status>]
     * [--force]
     */
    public function changes($args, $assoc) {
        $action = $args[0] ?? 'list';
        $id     = (int) ($args[1] ?? 0);
        if ($action === 'list') {
            $rows = AISRM_Changes::query($assoc['status'] ?? 'pending', 100);
            WP_CLI\Utils\format_items('table', array_map(static function ($c) {
                return ['id' => $c->id, 'object' => AISRM_Changes::object_label($c), 'field' => $c->field, 'status' => $c->status, 'source' => $c->source, 'created' => $c->created_at];
            }, $rows), ['id', 'object', 'field', 'status', 'source', 'created']);
            return;
        }
        $force = !empty($assoc['force']);
        $map   = ['apply' => 'apply', 'reject' => 'reject', 'rollback' => 'rollback'];
        if (!isset($map[$action]) || !$id) {
            WP_CLI::error('Usage: wp aisrm changes <list|apply|reject|rollback> [<id>] [--force]');
        }
        $r = $action === 'reject' ? AISRM_Changes::reject($id) : call_user_func(['AISRM_Changes', $map[$action]], $id, $force);
        is_wp_error($r) ? WP_CLI::error($r->get_error_message()) : WP_CLI::success(ucfirst($action) . ' #' . $id . ' done.');
    }

    /** Image audit summary. */
    public function images() {
        $s = AISRM_Images::summary();
        WP_CLI::log(sprintf('%d images, %d without ALT text.', $s['total'], $s['missing_alt']));
    }
}
