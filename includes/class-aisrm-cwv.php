<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IN() placeholders are built dynamically.

/**
 * Core Web Vitals per URL from the PageSpeed Insights API v5:
 * field data (CrUX, real users, 28 days) when Google has enough traffic for the URL,
 * plus a Lighthouse lab score. Missing field data is shown as missing – never estimated.
 */
final class AISRM_CWV {

    const API  = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
    const META = '_aisrm_cwv';

    public static function test($url, $strategy = 'mobile') {
        $args = ['url' => rawurlencode($url), 'strategy' => $strategy === 'desktop' ? 'desktop' : 'mobile', 'category' => 'performance'];
        $key  = AISRM_Settings::get_secret('psi_key');
        if ($key) {
            $args['key'] = rawurlencode($key);
        }
        $res = AISRM_Http::json('GET', add_query_arg($args, self::API), ['timeout' => 90, 'cache' => 12 * HOUR_IN_SECONDS]);
        if (is_wp_error($res)) {
            AISRM_Log::add('google', 'pagespeed', $res->get_error_message(), 'error');
            return $res;
        }
        $field = [];
        foreach (['loadingExperience' => 'url', 'originLoadingExperience' => 'origin'] as $k => $scope) {
            $m = $res[$k]['metrics'] ?? [];
            if (!$m) {
                continue;
            }
            $field[$scope] = [
                'lcp'     => isset($m['LARGEST_CONTENTFUL_PAINT_MS']) ? ['p75' => (int) $m['LARGEST_CONTENTFUL_PAINT_MS']['percentile'], 'cat' => $m['LARGEST_CONTENTFUL_PAINT_MS']['category']] : null,
                'inp'     => isset($m['INTERACTION_TO_NEXT_PAINT']) ? ['p75' => (int) $m['INTERACTION_TO_NEXT_PAINT']['percentile'], 'cat' => $m['INTERACTION_TO_NEXT_PAINT']['category']] : null,
                'cls'     => isset($m['CUMULATIVE_LAYOUT_SHIFT_SCORE']) ? ['p75' => ((int) $m['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile']) / 100, 'cat' => $m['CUMULATIVE_LAYOUT_SHIFT_SCORE']['category']] : null,
                'overall' => $res[$k]['overall_category'] ?? null,
            ];
        }
        $lh    = $res['lighthouseResult'] ?? [];
        $score = isset($lh['categories']['performance']['score']) ? (int) round($lh['categories']['performance']['score'] * 100) : null;
        $opps  = [];
        foreach ($lh['audits'] ?? [] as $id => $a) {
            if (($a['details']['type'] ?? '') === 'opportunity' && isset($a['score']) && $a['score'] < 0.9) {
                $opps[] = ['id' => $id, 'title' => $a['title'] ?? $id, 'savings_ms' => (int) ($a['details']['overallSavingsMs'] ?? 0)];
            }
        }
        usort($opps, static function ($a, $b) { return $b['savings_ms'] <=> $a['savings_ms']; });
        return [
            'url'      => $url,
            'strategy' => $args['strategy'],
            'tested'   => time(),
            'field'    => $field,
            'lab'      => [
                'score' => $score,
                'lcp'   => $lh['audits']['largest-contentful-paint']['displayValue'] ?? null,
                'cls'   => $lh['audits']['cumulative-layout-shift']['displayValue'] ?? null,
                'tbt'   => $lh['audits']['total-blocking-time']['displayValue'] ?? null,
            ],
            'opportunities' => array_slice($opps, 0, 5),
        ];
    }

    public static function test_post($post_id) {
        $url = get_permalink($post_id);
        if (!$url) {
            return new WP_Error('aisrm_cwv', 'Post not found.');
        }
        $r = self::test($url);
        if (!is_wp_error($r)) {
            update_post_meta($post_id, self::META, $r);
        }
        return $r;
    }

    /** Queue the N most important pages (homepage + most recently modified) for background testing. */
    public static function queue_top($n = 20) {
        $ids = get_posts(['post_type' => AISRM_Crawler::post_types(), 'post_status' => 'publish', 'numberposts' => $n, 'fields' => 'ids', 'orderby' => 'modified', 'no_found_rows' => true]);
        $front = (int) get_option('page_on_front');
        if ($front) {
            array_unshift($ids, $front);
        }
        update_option('aisrm_cwv_queue', array_values(array_unique(array_map('intval', $ids))), false);
        AISRM_Jobs::enqueue('aisrm_job_cwv');
        return count($ids);
    }

    public static function process_batch($n = 3) {
        $q = (array) get_option('aisrm_cwv_queue', []);
        if (!$q) {
            return false;
        }
        $batch = array_splice($q, 0, $n);
        update_option('aisrm_cwv_queue', $q, false);
        foreach ($batch as $id) {
            $r = self::test_post($id);
            if (is_wp_error($r) && strpos($r->get_error_message(), '429') !== false) {
                // Quota hit: put it back and stop for now.
                update_option('aisrm_cwv_queue', array_merge([$id], $q), false);
                return false;
            }
        }
        return (bool) $q;
    }

    public static function results($limit = 100) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id DESC LIMIT %d", self::META, $limit));
        $out  = [];
        foreach ($rows as $r) {
            $v = maybe_unserialize($r->meta_value);
            if (is_array($v)) {
                $v['post_id'] = (int) $r->post_id;
                $out[]        = $v;
            }
        }
        return $out;
    }
}
