<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * DataForSEO v3 client: keyword research, difficulty, intent, backlinks, competitors, rank tracking.
 * The real cost of each call (returned by DataForSEO in the "cost" field) is logged and checked
 * against the monthly budget set in Settings.
 */
final class AISRM_DataForSEO {

    const BASE = 'https://api.dataforseo.com/v3/';

    public static function is_configured() {
        return AISRM_Settings::secret_state('dfs_login') === 'set' && AISRM_Settings::secret_state('dfs_password') === 'set';
    }

    private static function loc() {
        return [
            'location_code' => (int) AISRM_Settings::get('dfs_location_code', 2372),
            'language_code' => (string) AISRM_Settings::get('dfs_language_code', 'en'),
        ];
    }

    /**
     * POST one task to a "live" endpoint. Returns tasks[0].result (array) or WP_Error.
     */
    public static function post($endpoint, array $task, $cache = DAY_IN_SECONDS) {
        if (!self::is_configured()) {
            return new WP_Error('aisrm_dfs_missing', 'DataForSEO is not configured. Add your API login and password in Settings → DataForSEO.');
        }
        $budget = (float) AISRM_Settings::get('dfs_budget', 0);
        if ($budget > 0 && AISRM_Log::month_cost('dataforseo') >= $budget) {
            return new WP_Error('aisrm_dfs_budget', sprintf('Monthly DataForSEO budget of $%.2f has been reached. Raise it in Settings or wait until next month.', $budget));
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth header required by the DataForSEO API.
        $auth = base64_encode(AISRM_Settings::get_secret('dfs_login') . ':' . AISRM_Settings::get_secret('dfs_password'));
        $res  = AISRM_Http::json('POST', self::BASE . $endpoint, [
            'headers' => ['Authorization' => 'Basic ' . $auth],
            'body'    => [$task],
            'timeout' => 60,
            'cache'   => $cache,
        ]);
        if (is_wp_error($res)) {
            AISRM_Log::add('dataforseo', $endpoint, $res->get_error_message(), 'error');
            return $res;
        }
        $cached = !empty($res['_cached']);
        $t      = $res['tasks'][0] ?? null;
        if ((int) ($res['status_code'] ?? 0) !== 20000 || !$t || (int) ($t['status_code'] ?? 0) !== 20000) {
            $msg = $t['status_message'] ?? ($res['status_message'] ?? 'Unknown DataForSEO error');
            if (!$cached) {
                AISRM_Log::add('dataforseo', $endpoint, $msg, 'error', (float) ($res['cost'] ?? 0));
            }
            return new WP_Error('aisrm_dfs_task', 'DataForSEO: ' . $msg);
        }
        if (!$cached) {
            AISRM_Log::add('dataforseo', $endpoint, 'ok', 'ok', (float) ($res['cost'] ?? 0));
        }
        return is_array($t['result'] ?? null) ? $t['result'] : [];
    }

    private static function norm_kw(array $item) {
        $info  = $item['keyword_info'] ?? [];
        $props = $item['keyword_properties'] ?? [];
        $trend = [];
        foreach (array_slice($info['monthly_searches'] ?? [], 0, 12) as $m) {
            $trend[] = (int) ($m['search_volume'] ?? 0);
        }
        return [
            'keyword'     => $item['keyword'] ?? '',
            'volume'      => isset($info['search_volume']) ? (int) $info['search_volume'] : null,
            'cpc'         => isset($info['cpc']) ? (float) $info['cpc'] : null,
            'competition' => isset($info['competition']) ? (float) $info['competition'] : null,
            'difficulty'  => isset($props['keyword_difficulty']) ? (int) $props['keyword_difficulty'] : null,
            'intent'      => $item['search_intent_info']['main_intent'] ?? null,
            'trend'       => array_reverse($trend),
        ];
    }

    /** Volume, CPC, difficulty, intent and 12-month trend for up to 700 keywords. */
    public static function keyword_overview(array $keywords) {
        $keywords = array_values(array_unique(array_filter(array_map(static function ($k) {
            return mb_strtolower(trim(sanitize_text_field($k)));
        }, $keywords))));
        if (!$keywords) {
            return new WP_Error('aisrm_dfs_input', 'Enter at least one keyword.');
        }
        $res = self::post('dataforseo_labs/google/keyword_overview/live', array_merge(self::loc(), ['keywords' => array_slice($keywords, 0, 700)]));
        if (is_wp_error($res)) {
            return $res;
        }
        $out = [];
        foreach ($res[0]['items'] ?? [] as $it) {
            $out[] = self::norm_kw($it);
        }
        return $out;
    }

    public static function keyword_ideas($seed, $limit = 100) {
        $res = self::post('dataforseo_labs/google/keyword_ideas/live', array_merge(self::loc(), [
            'keywords' => [mb_strtolower(sanitize_text_field($seed))],
            'limit'    => max(10, min(1000, (int) $limit)),
            'order_by' => ['keyword_info.search_volume,desc'],
        ]));
        if (is_wp_error($res)) {
            return $res;
        }
        $out = [];
        foreach ($res[0]['items'] ?? [] as $it) {
            $out[] = self::norm_kw($it);
        }
        return $out;
    }

    /** Keywords a domain or URL already ranks for (weekly-updated DataForSEO Labs index). */
    public static function ranked_keywords($target, $limit = 200) {
        $res = self::post('dataforseo_labs/google/ranked_keywords/live', array_merge(self::loc(), [
            'target'   => $target,
            'limit'    => max(10, min(1000, (int) $limit)),
            'order_by' => ['keyword_data.keyword_info.search_volume,desc'],
        ]));
        if (is_wp_error($res)) {
            return $res;
        }
        $r    = $res[0] ?? [];
        $rows = [];
        foreach ($r['items'] ?? [] as $it) {
            $kd    = $it['keyword_data'] ?? [];
            $serp  = $it['ranked_serp_element']['serp_item'] ?? [];
            $row   = self::norm_kw($kd);
            $row['position'] = isset($serp['rank_group']) ? (int) $serp['rank_group'] : null;
            $row['url']      = $serp['url'] ?? '';
            $row['etv']      = isset($serp['etv']) ? (float) $serp['etv'] : null;
            $rows[] = $row;
        }
        return ['total' => (int) ($r['total_count'] ?? 0), 'metrics' => $r['metrics']['organic'] ?? [], 'items' => $rows];
    }

    public static function competitors($target, $limit = 20) {
        $res = self::post('dataforseo_labs/google/competitors_domain/live', array_merge(self::loc(), [
            'target' => $target,
            'limit'  => max(5, min(100, (int) $limit)),
        ]));
        if (is_wp_error($res)) {
            return $res;
        }
        $out = [];
        foreach ($res[0]['items'] ?? [] as $it) {
            $org   = $it['full_domain_metrics']['organic'] ?? [];
            $out[] = [
                'domain'        => $it['domain'] ?? '',
                'intersections' => (int) ($it['intersections'] ?? 0),
                'avg_position'  => isset($it['avg_position']) ? round((float) $it['avg_position'], 1) : null,
                'etv'           => isset($org['etv']) ? (float) $org['etv'] : null,
                'keywords'      => isset($org['count']) ? (int) $org['count'] : null,
            ];
        }
        return $out;
    }

    /** Content gap: keywords where $competitor ranks and $mine does not. */
    public static function keyword_gap($competitor, $mine, $limit = 200) {
        $res = self::post('dataforseo_labs/google/domain_intersection/live', array_merge(self::loc(), [
            'target1'       => $competitor,
            'target2'       => $mine,
            'intersections' => false,
            'limit'         => max(10, min(1000, (int) $limit)),
            'order_by'      => ['keyword_data.keyword_info.search_volume,desc'],
        ]));
        if (is_wp_error($res)) {
            return $res;
        }
        $out = [];
        foreach ($res[0]['items'] ?? [] as $it) {
            $row = self::norm_kw($it['keyword_data'] ?? []);
            $el  = $it['first_domain_serp_element'] ?? [];
            $row['competitor_position'] = isset($el['rank_group']) ? (int) $el['rank_group'] : null;
            $row['competitor_url']      = $el['url'] ?? '';
            $out[] = $row;
        }
        return $out;
    }

    public static function backlinks_summary($target) {
        $res = self::post('backlinks/summary/live', ['target' => $target, 'include_subdomains' => true, 'rank_scale' => 'one_hundred'], 3 * DAY_IN_SECONDS);
        return is_wp_error($res) ? $res : ($res[0] ?? []);
    }

    public static function backlinks_list($target, $limit = 100) {
        $res = self::post('backlinks/backlinks/live', [
            'target'    => $target,
            'mode'      => 'one_per_domain',
            'limit'     => max(10, min(1000, (int) $limit)),
            'order_by'  => ['rank,desc'],
            'rank_scale' => 'one_hundred',
        ], 3 * DAY_IN_SECONDS);
        if (is_wp_error($res)) {
            return $res;
        }
        $out = [];
        foreach ($res[0]['items'] ?? [] as $it) {
            $out[] = [
                'from'       => $it['url_from'] ?? '',
                'domain'     => $it['domain_from'] ?? '',
                'to'         => $it['url_to'] ?? '',
                'anchor'     => $it['anchor'] ?? '',
                'dofollow'   => !empty($it['dofollow']),
                'rank'       => isset($it['domain_from_rank']) ? (int) $it['domain_from_rank'] : (isset($it['rank']) ? (int) $it['rank'] : null),
                'first_seen' => $it['first_seen'] ?? '',
                'is_lost'    => !empty($it['is_lost']),
                'is_broken'  => !empty($it['is_broken']),
            ];
        }
        return $out;
    }

    /**
     * Live Google SERP position of our domain for one keyword (top 100).
     * Returns ['position' => int|null, 'url' => string, 'serp_top' => [...]].
     */
    public static function serp_position($keyword, $domain = null, $loc = null) {
        $domain = $domain ?: AISRM_Settings::site_domain();
        $l      = $loc ?: self::loc();
        $res    = self::post('serp/google/organic/live/advanced', array_merge($l, [
            'keyword' => $keyword,
            'depth'   => 100,
        ]), 12 * HOUR_IN_SECONDS);
        if (is_wp_error($res)) {
            return $res;
        }
        $pos = null;
        $url = '';
        $top = [];
        foreach ($res[0]['items'] ?? [] as $it) {
            if (($it['type'] ?? '') !== 'organic') {
                continue;
            }
            $d = preg_replace('/^www\./', '', strtolower((string) ($it['domain'] ?? '')));
            if (count($top) < 10) {
                $top[] = ['position' => (int) $it['rank_group'], 'domain' => $d, 'url' => $it['url'] ?? '', 'title' => $it['title'] ?? ''];
            }
            if ($pos === null && ($d === $domain || substr($d, -strlen('.' . $domain)) === '.' . $domain)) {
                $pos = (int) $it['rank_group'];
                $url = $it['url'] ?? '';
            }
        }
        return ['position' => $pos, 'url' => $url, 'serp_top' => $top];
    }
}
