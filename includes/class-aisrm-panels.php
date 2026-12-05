<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.

/**
 * Asynchronously loaded admin panels. Each method returns escaped HTML.
 * Any data source that is not connected or fails shows an explicit state – never placeholder numbers.
 */
final class AISRM_Panels {

    /** panel => capability */
    public static function registry() {
        $v = AISRM_Roles::VIEW;
        $m = AISRM_Roles::MANAGE;
        return [
            'dash_kpis' => $v, 'dash_status' => $v, 'metadata_coverage' => $v, 'gsc_trend' => $v, 'gsc_overview' => $v, 'gsc_table' => $v,
            'gsc_decay' => $v, 'decay_short' => $m, 'gsc_opportunities' => $v, 'gsc_sitemaps' => $v, 'index_checks' => $v, 'ga4_overview' => $v, 'history' => $v,
            'kw_tracked' => $m, 'kw_ranked' => $m, 'kw_competitors' => $m, 'backlinks' => $m,
            'tech_crawl' => $m, 'tech_issues' => $m, 'tech_robots' => $m, 'cwv_results' => $m,
            'links_orphans' => $m, 'clusters' => $m, 'languages' => $m, 'images_audit' => $m,
            'woo_audit' => $m, 'woo_feed' => $m, 'woo_ga4' => $m,
            'changes' => $m, 'log' => AISRM_CAP, 'report' => $v, 'connection_tests' => AISRM_CAP,
        ];
    }

    public static function render($name, array $args) {
        $reg = self::registry();
        if (!isset($reg[$name])) {
            return AISRM_UI::error_state(__('Unknown panel.', 'ai-seo-rank-manager'));
        }
        if (!current_user_can($reg[$name]) && !current_user_can(AISRM_CAP)) {
            return AISRM_UI::error_state(__('Permission denied.', 'ai-seo-rank-manager'));
        }
        return call_user_func([__CLASS__, 'p_' . $name], $args);
    }

    private static function head($title, $sub = '', $right = '') {
        return '<div class="aisrm-card-head"><div><h2>' . esc_html($title) . '</h2>' . ($sub ? '<p>' . esc_html($sub) . '</p>' : '') . '</div>' . $right . '</div>';
    }

    private static function need_gsc() {
        if (!AISRM_Google::is_connected()) {
            return AISRM_UI::empty_state(__('Google Search Console is not connected', 'ai-seo-rank-manager'), __('Connect your Google account to see real clicks, impressions, positions and queries.', 'ai-seo-rank-manager'), current_user_can(AISRM_CAP) ? admin_url('admin.php?page=aisrm-settings&tab=google') : '', __('Connect Google', 'ai-seo-rank-manager'));
        }
        if (!AISRM_Settings::get('gsc_site')) {
            return AISRM_UI::empty_state(__('No Search Console property selected', 'ai-seo-rank-manager'), __('Choose the property for this site in Settings → Google.', 'ai-seo-rank-manager'), current_user_can(AISRM_CAP) ? admin_url('admin.php?page=aisrm-settings&tab=google') : '', __('Open settings', 'ai-seo-rank-manager'));
        }
        return '';
    }

    private static function need_ga4() {
        if (!AISRM_Google::is_connected() || !AISRM_Settings::get('ga4_property')) {
            return AISRM_UI::empty_state(__('GA4 is not connected', 'ai-seo-rank-manager'), __('Connect Google and choose a GA4 property to see traffic, sources and key events.', 'ai-seo-rank-manager'), current_user_can(AISRM_CAP) ? admin_url('admin.php?page=aisrm-settings&tab=google') : '', __('Connect GA4', 'ai-seo-rank-manager'));
        }
        return '';
    }

    /** Metadata coverage counted per item (an item needs attention if it lacks title OR description). */
    public static function metrics() {
        $cached = get_transient('aisrm_metrics');
        if (is_array($cached)) {
            return $cached;
        }
        global $wpdb;
        $types = ['post', 'page'];
        if (AISRM_Woo::active()) {
            $types[] = 'product';
        }
        $rows = [];
        foreach ($types as $type) {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT p.post_type,
                    COUNT(*) AS total,
                    SUM(CASE WHEN COALESCE(t.meta_value,'') <> '' THEN 1 ELSE 0 END) AS has_title,
                    SUM(CASE WHEN COALESCE(d.meta_value,'') <> '' THEN 1 ELSE 0 END) AS has_desc,
                    SUM(CASE WHEN COALESCE(k.meta_value,'') <> '' THEN 1 ELSE 0 END) AS has_kw,
                    SUM(CASE WHEN COALESCE(t.meta_value,'') <> '' AND COALESCE(d.meta_value,'') <> '' THEN 1 ELSE 0 END) AS complete
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = 'rank_math_title'
                 LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = 'rank_math_description'
                 LEFT JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = 'rank_math_focus_keyword'
                 WHERE p.post_status = 'publish' AND p.post_type = %s
                 GROUP BY p.post_type",
                $type
            ));
            if ($row) {
                $rows[] = $row;
            }
        }
        $out = ['types' => [], 'total' => 0, 'complete' => 0, 'has_title' => 0, 'has_desc' => 0, 'has_kw' => 0];
        foreach ($rows as $r) {
            $out['types'][$r->post_type] = ['total' => (int) $r->total, 'complete' => (int) $r->complete, 'has_title' => (int) $r->has_title, 'has_desc' => (int) $r->has_desc, 'has_kw' => (int) $r->has_kw];
            foreach (['total', 'complete', 'has_title', 'has_desc', 'has_kw'] as $k) {
                $out[$k] += (int) $r->$k;
            }
        }
        $out['needs_attention'] = $out['total'] - $out['complete'];
        $out['score']           = $out['total'] ? (int) round(($out['has_title'] + $out['has_desc'] + $out['has_kw']) / (3 * $out['total']) * 100) : 0;
        set_transient('aisrm_metrics', $out, 6 * HOUR_IN_SECONDS);
        return $out;
    }

    /* ---------------------------------------------------------------- Dashboard */

    public static function p_dash_kpis($a) {
        $m    = self::metrics();
        $card = static function ($label, $value, $foot, $extra = '') {
            return '<div class="aisrm-card aisrm-stat-card"><div class="aisrm-stat-label">' . esc_html($label) . '</div><div class="aisrm-stat-number">' . $value . '</div>' . $extra . '<div class="aisrm-stat-foot">' . $foot . '</div></div>';
        };
        $h = '<div class="aisrm-grid aisrm-stats">';
        if (AISRM_Google::is_connected() && AISRM_Settings::get('gsc_site')) {
            list($s1, $e1) = AISRM_Google::range(28);
            list($s0, $e0) = AISRM_Google::range(28, 28);
            $c = AISRM_Google::gsc_totals($s1, $e1);
            $p = AISRM_Google::gsc_totals($s0, $e0);
            if (is_wp_error($c) || is_wp_error($p)) {
                $h .= $card(__('ORGANIC CLICKS (28 DAYS)', 'ai-seo-rank-manager'), '–', '<span class="aisrm-error">' . esc_html((is_wp_error($c) ? $c : $p)->get_error_message()) . '</span>');
            } else {
                $h .= $card(__('ORGANIC CLICKS (28 DAYS)', 'ai-seo-rank-manager'), AISRM_UI::num($c['clicks']), AISRM_UI::delta($c['clicks'], $p['clicks']) . '<span class="aisrm-muted">' . esc_html__('vs previous 28 days · Search Console', 'ai-seo-rank-manager') . '</span>');
                $h .= $card(__('AVG. POSITION', 'ai-seo-rank-manager'), $c['position'] === null ? '–' : AISRM_UI::num($c['position'], 1), ($c['position'] === null ? '' : AISRM_UI::delta($c['position'], $p['position'], true, false)) . '<span class="aisrm-muted">' . esc_html(sprintf(/* translators: %s: number of impressions. */ __('%s impressions', 'ai-seo-rank-manager'), number_format_i18n($c['impressions']))) . '</span>');
            }
        } else {
            $h .= $card(__('ORGANIC CLICKS', 'ai-seo-rank-manager'), '–', '<span class="aisrm-pill pill-amber">' . esc_html__('Search Console not connected', 'ai-seo-rank-manager') . '</span>');
        }
        if (AISRM_Google::is_connected() && AISRM_Settings::get('ga4_property')) {
            $end    = gmdate('Y-m-d', strtotime('-1 day', current_time('timestamp')));
            $start  = gmdate('Y-m-d', strtotime('-28 days', current_time('timestamp')));
            $pend   = gmdate('Y-m-d', strtotime('-29 days', current_time('timestamp')));
            $pstart = gmdate('Y-m-d', strtotime('-56 days', current_time('timestamp')));
            $c      = AISRM_Google::ga4_report([], ['sessions', 'keyEvents'], $start, $end, 1, AISRM_Google::organic_filter());
            $p      = AISRM_Google::ga4_report([], ['sessions', 'keyEvents'], $pstart, $pend, 1, AISRM_Google::organic_filter());
            if (is_wp_error($c) || is_wp_error($p)) {
                $h .= $card(__('ORGANIC SESSIONS (GA4)', 'ai-seo-rank-manager'), '–', '<span class="aisrm-error">' . esc_html((is_wp_error($c) ? $c : $p)->get_error_message()) . '</span>');
            } else {
                $cs = (int) ($c['rows'][0][0] ?? 0);
                $ps = (int) ($p['rows'][0][0] ?? 0);
                $ck = (int) ($c['rows'][0][1] ?? 0);
                $h .= $card(__('ORGANIC SESSIONS (GA4)', 'ai-seo-rank-manager'), AISRM_UI::num($cs), AISRM_UI::delta($cs, $ps) . '<span class="aisrm-muted">' . esc_html(sprintf(/* translators: %s: number of key events. */ __('%s key events', 'ai-seo-rank-manager'), number_format_i18n($ck))) . '</span>');
            }
        } else {
            $h .= $card(__('ORGANIC SESSIONS', 'ai-seo-rank-manager'), '–', '<span class="aisrm-pill pill-amber">' . esc_html__('GA4 not connected', 'ai-seo-rank-manager') . '</span>');
        }
        $h .= $card(
            __('SEO METADATA SCORE', 'ai-seo-rank-manager'),
            esc_html($m['score']) . '<small>/100</small>',
            '<span class="aisrm-muted">' . esc_html__('Title, description and focus keyword coverage (not a Google score)', 'ai-seo-rank-manager') . '</span>',
            '<div class="aisrm-progress"><span style="width:' . esc_attr($m['score']) . '%"></span></div>'
        );
        $h .= $card(
            __('NEEDS ATTENTION', 'ai-seo-rank-manager'),
            esc_html($m['needs_attention']) . '<small>/' . esc_html($m['total']) . '</small>',
            '<span class="aisrm-pill pill-amber">' . esc_html__('Items missing SEO title or description', 'ai-seo-rank-manager') . '</span>'
        );
        return $h . '</div>';
    }

    public static function p_dash_status($a) {
        $counts = AISRM_Changes::counts();
        $h      = self::head(__('Workspace status', 'ai-seo-rank-manager'), __('Connections, queue and alerts', 'ai-seo-rank-manager'));
        $row    = static function ($ok, $label, $sub, $link = '') {
            $inner = '<span class="aisrm-status-indicator ' . ($ok ? 'is-ready' : '') . '"></span><span><b>' . esc_html($label) . '</b><small>' . esc_html($sub) . '</small></span>';
            return $link ? '<a class="aisrm-action" href="' . esc_url($link) . '">' . $inner . '<em>→</em></a>' : '<div class="aisrm-action">' . $inner . '</div>';
        };
        $set = current_user_can(AISRM_CAP);
        $h  .= $row(AISRM_Google::is_connected() && AISRM_Settings::get('gsc_site'), 'Google Search Console', AISRM_Settings::get('gsc_site') ?: __('Not connected', 'ai-seo-rank-manager'), $set ? admin_url('admin.php?page=aisrm-settings&tab=google') : '');
        $h  .= $row(AISRM_Google::is_connected() && AISRM_Settings::get('ga4_property'), 'Google Analytics 4', AISRM_Settings::get('ga4_property') ?: __('Not connected', 'ai-seo-rank-manager'), $set ? admin_url('admin.php?page=aisrm-settings&tab=google') : '');
        $h  .= $row(AISRM_DataForSEO::is_configured(), 'DataForSEO', AISRM_DataForSEO::is_configured() ? sprintf(/* translators: %s: amount in US dollars. */ __('$%s spent this month', 'ai-seo-rank-manager'), number_format_i18n(AISRM_Log::month_cost('dataforseo'), 2)) : __('Not configured', 'ai-seo-rank-manager'), $set ? admin_url('admin.php?page=aisrm-settings&tab=dataforseo') : '');
        $h  .= $row(AISRM_AI::is_configured(), AISRM_AI::provider_label(), AISRM_AI::provider() === 'wordpress' ? __('Provider configured in WordPress', 'ai-seo-rank-manager') : (AISRM_AI::is_configured() ? sprintf(/* translators: %s: amount in US dollars. */ __('$%s spent this month', 'ai-seo-rank-manager'), number_format_i18n(AISRM_Log::month_cost('ai'), 2)) : __('API key missing', 'ai-seo-rank-manager')), $set ? admin_url('admin.php?page=aisrm-settings&tab=ai') : '');
        if (AISRM_Roles::can_manage()) {
            $h .= $row(empty($counts['pending']), __('Approval queue', 'ai-seo-rank-manager'), sprintf(/* translators: %d: number of changes. */ __('%d change(s) waiting', 'ai-seo-rank-manager'), $counts['pending'] ?? 0), admin_url('admin.php?page=aisrm-changes'));
        }
        $st = AISRM_Crawler::state();
        $sum = !empty($st['run']) ? get_option('aisrm_crawl_summary_' . $st['run']) : null;
        $h  .= $row(is_array($sum) && $sum['by_level']['error'] === 0, __('Technical health', 'ai-seo-rank-manager'), is_array($sum) ? sprintf(/* translators: 1: health score, 2: number of errors. */ __('Crawl health %1$d/100 · %2$d errors', 'ai-seo-rank-manager'), $sum['health'], $sum['by_level']['error']) : __('No crawl yet', 'ai-seo-rank-manager'), AISRM_Roles::can_manage() ? admin_url('admin.php?page=aisrm-technical') : '');
        $last = get_option('aisrm_alerts_last');
        if (is_array($last) && $last['items']) {
            $h .= '<div class="aisrm-insight"><span class="aisrm-insight-icon">!</span><div><strong>' . esc_html__('Latest alerts', 'ai-seo-rank-manager') . '</strong><p>' . esc_html(implode(' · ', array_slice($last['items'], 0, 3))) . '</p></div></div>';
        }
        return $h;
    }

    public static function p_metadata_coverage($a) {
        $m      = self::metrics();
        $labels = ['post' => __('Posts', 'ai-seo-rank-manager'), 'page' => __('Pages', 'ai-seo-rank-manager'), 'product' => __('Products', 'ai-seo-rank-manager')];
        $rows   = [];
        foreach ($m['types'] as $type => $t) {
            $bar    = static function ($n, $total) {
                $pct = $total ? round($n / $total * 100) : 0;
                return '<div class="aisrm-minibar"><i style="width:' . esc_attr($pct) . '%"></i></div><small>' . esc_html($n . '/' . $total) . '</small>';
            };
            $rows[] = ['<strong>' . esc_html($labels[$type] ?? $type) . '</strong>', $bar($t['has_title'], $t['total']), $bar($t['has_desc'], $t['total']), $bar($t['has_kw'], $t['total']), esc_html($t['total'] - $t['complete'])];
        }
        $recent = get_posts(['post_type' => array_keys($m['types']), 'post_status' => 'publish', 'numberposts' => 8, 'orderby' => 'modified', 'order' => 'DESC', 'no_found_rows' => true]);
        $rrows  = [];
        foreach ($recent as $p) {
            $has     = get_post_meta($p->ID, 'rank_math_title', true) !== '' && get_post_meta($p->ID, 'rank_math_description', true) !== '';
            $rrows[] = ['<strong>' . esc_html(get_the_title($p)) . '</strong><small>' . esc_html((string) wp_parse_url(get_permalink($p), PHP_URL_PATH)) . '</small>', esc_html(ucfirst($p->post_type)), '<span class="aisrm-status-chip ' . ($has ? 'good' : 'attention') . '"><i></i>' . esc_html($has ? __('Metadata set', 'ai-seo-rank-manager') : __('Needs review', 'ai-seo-rank-manager')) . '</span>', esc_html(get_the_modified_date('', $p)), AISRM_Roles::can_manage() ? '<a href="' . esc_url(admin_url('admin.php?page=aisrm-content&post_id=' . $p->ID)) . '">' . esc_html__('Review →', 'ai-seo-rank-manager') . '</a>' : ''];
        }
        return self::head(__('Rank Math metadata coverage', 'ai-seo-rank-manager'), __('Counted per published item. "Needs attention" = items missing an SEO title or meta description.', 'ai-seo-rank-manager'))
            . AISRM_UI::table([__('Type', 'ai-seo-rank-manager'), __('SEO title', 'ai-seo-rank-manager'), __('Meta description', 'ai-seo-rank-manager'), __('Focus keyword', 'ai-seo-rank-manager'), __('Needs attention', 'ai-seo-rank-manager')], $rows)
            . '<h3 class="aisrm-h3">' . esc_html__('Recently updated content', 'ai-seo-rank-manager') . '</h3>'
            . AISRM_UI::table([__('Content', 'ai-seo-rank-manager'), __('Type', 'ai-seo-rank-manager'), 'Rank Math', __('Updated', 'ai-seo-rank-manager'), ''], $rrows, __('No published content found.', 'ai-seo-rank-manager'));
    }

    /* ---------------------------------------------------------------- Search Console */

    public static function p_gsc_trend($a) {
        if ($n = self::need_gsc()) {
            return self::head(__('Organic search trend', 'ai-seo-rank-manager')) . $n;
        }
        $days = min(480, max(7, (int) ($a['days'] ?? 90)));
        list($s, $e) = AISRM_Google::range($days);
        $rows = AISRM_Google::gsc_query(['date'], $s, $e, $days + 5);
        if (is_wp_error($rows)) {
            return self::head(__('Organic search trend', 'ai-seo-rank-manager')) . AISRM_UI::error_state($rows->get_error_message());
        }
        $clicks = [];
        $impr   = [];
        foreach ($rows as $r) {
            $clicks[$r['keys'][0]] = (int) $r['clicks'];
            $impr[$r['keys'][0]]   = (int) $r['impressions'];
        }
        return self::head(__('Organic search trend', 'ai-seo-rank-manager'), sprintf(/* translators: 1: start date, 2: end date. */ __('Daily clicks, %1$s – %2$s (Search Console)', 'ai-seo-rank-manager'), $s, $e))
            . AISRM_UI::line_chart([__('Clicks', 'ai-seo-rank-manager') => $clicks]);
    }

    public static function p_gsc_overview($a) {
        if ($n = self::need_gsc()) {
            return '<section class="aisrm-card">' . $n . '</section>';
        }
        $days = (int) ($a['days'] ?? 28);
        list($s1, $e1) = AISRM_Google::range($days);
        list($s0, $e0) = AISRM_Google::range($days, $days);
        $c = AISRM_Google::gsc_totals($s1, $e1);
        $p = AISRM_Google::gsc_totals($s0, $e0);
        if (is_wp_error($c) || is_wp_error($p)) {
            return '<section class="aisrm-card">' . AISRM_UI::error_state((is_wp_error($c) ? $c : $p)->get_error_message()) . '</section>';
        }
        $card = static function ($label, $value, $delta) {
            return '<div class="aisrm-card aisrm-stat-card"><div class="aisrm-stat-label">' . esc_html($label) . '</div><div class="aisrm-stat-number">' . $value . '</div><div class="aisrm-stat-foot">' . $delta . '</div></div>';
        };
        $h  = '<div class="aisrm-grid aisrm-stats">';
        $h .= $card(__('CLICKS', 'ai-seo-rank-manager'), AISRM_UI::num($c['clicks']), AISRM_UI::delta($c['clicks'], $p['clicks']));
        $h .= $card(__('IMPRESSIONS', 'ai-seo-rank-manager'), AISRM_UI::num($c['impressions']), AISRM_UI::delta($c['impressions'], $p['impressions']));
        $h .= $card(__('CTR', 'ai-seo-rank-manager'), AISRM_UI::num($c['ctr'] * 100, 2) . '%', AISRM_UI::delta($c['ctr'], $p['ctr']));
        $h .= $card(__('AVG. POSITION', 'ai-seo-rank-manager'), $c['position'] === null ? '–' : AISRM_UI::num($c['position'], 1), $c['position'] === null ? '' : AISRM_UI::delta($c['position'], $p['position'], true, false));
        $h .= '</div><p class="aisrm-muted">' . esc_html(sprintf(/* translators: 1: start date, 2: end date, 3: previous start date, 4: previous end date. */ __('%1$s – %2$s compared with %3$s – %4$s. Search Console data is 2–3 days behind.', 'ai-seo-rank-manager'), $s1, $e1, $s0, $e0)) . '</p>';
        $rows = AISRM_Google::gsc_query(['date'], $s0, $e1, 2 * $days + 5);
        if (!is_wp_error($rows) && $rows) {
            $cur  = [];
            $prev = [];
            foreach ($rows as $r) {
                $d = $r['keys'][0];
                if ($d >= $s1) {
                    $cur[$d] = (int) $r['clicks'];
                } else {
                    // Shift the previous period onto the current dates for an overlay comparison.
                    $prev[gmdate('Y-m-d', strtotime($d . ' +' . $days . ' days'))] = (int) $r['clicks'];
                }
            }
            $h .= '<section class="aisrm-card">' . self::head(__('Clicks: current vs previous period', 'ai-seo-rank-manager')) . AISRM_UI::line_chart([__('Current', 'ai-seo-rank-manager') => $cur, __('Previous', 'ai-seo-rank-manager') => $prev]) . '</section>';
        }
        return $h;
    }

    public static function p_gsc_table($a) {
        $dim   = ($a['dim'] ?? 'query') === 'page' ? 'page' : 'query';
        $title = $dim === 'page' ? __('Top pages', 'ai-seo-rank-manager') : __('Top queries', 'ai-seo-rank-manager');
        if ($n = self::need_gsc()) {
            return self::head($title) . $n;
        }
        $cmp = AISRM_Google::gsc_compare($dim, (int) ($a['days'] ?? 28), 1000);
        if (is_wp_error($cmp)) {
            return self::head($title) . AISRM_UI::error_state($cmp->get_error_message());
        }
        $rows = $cmp['rows'];
        usort($rows, static function ($x, $y) { return $y['clicks'] <=> $x['clicks']; });
        $out = [];
        foreach (array_slice($rows, 0, 50) as $r) {
            $label = $dim === 'page' ? AISRM_UI::ext_link($r['key'], (string) wp_parse_url($r['key'], PHP_URL_PATH)) : esc_html($r['key']);
            $out[] = [$label, AISRM_UI::num($r['clicks']) . ' ' . AISRM_UI::delta($r['clicks'], $r['clicks_prev']), AISRM_UI::num($r['impr']), $r['ctr'] === null ? '–' : esc_html($r['ctr']) . '%', $r['position'] === null ? '–' : esc_html($r['position']) . ' ' . AISRM_UI::delta($r['position'], $r['position_prev'], true, false)];
        }
        return self::head($title, sprintf(/* translators: %d: number of rows. */ __('%d rows · sorted by clicks', 'ai-seo-rank-manager'), count($rows))) . AISRM_UI::table([$dim === 'page' ? __('Page', 'ai-seo-rank-manager') : __('Query', 'ai-seo-rank-manager'), __('Clicks', 'ai-seo-rank-manager'), __('Impr.', 'ai-seo-rank-manager'), 'CTR', __('Position', 'ai-seo-rank-manager')], $out, __('Search Console returned no rows for this period.', 'ai-seo-rank-manager'));
    }

    public static function p_gsc_decay($a) {
        $title = __('Content decay – pages losing clicks', 'ai-seo-rank-manager');
        if ($n = self::need_gsc()) {
            return self::head($title) . $n;
        }
        $d = AISRM_Content::decay((int) ($a['days'] ?? 28));
        if (is_wp_error($d)) {
            return self::head($title) . AISRM_UI::error_state($d->get_error_message());
        }
        $rows = [];
        foreach ($d['rows'] as $r) {
            $rows[] = [
                AISRM_UI::ext_link($r['key'], (string) wp_parse_url($r['key'], PHP_URL_PATH)),
                esc_html($r['clicks_prev'] . ' → ' . $r['clicks']) . ' ' . AISRM_UI::delta($r['clicks'], $r['clicks_prev']),
                esc_html($r['impr_prev'] . ' → ' . $r['impr']),
                esc_html(($r['position_prev'] ?? '–') . ' → ' . ($r['position'] ?? '–')),
                esc_html($r['modified'] ?: '–'),
                $r['post_id'] && AISRM_Roles::can_manage() ? '<a href="' . esc_url(admin_url('admin.php?page=aisrm-content&post_id=' . $r['post_id'])) . '">' . esc_html__('Optimise →', 'ai-seo-rank-manager') . '</a>' : '',
            ];
        }
        return self::head($title, sprintf(/* translators: 1: start date, 2: end date. */ __('Drop ≥ 25%% vs previous period, pages with ≥ 10 clicks before. %1$s – %2$s.', 'ai-seo-rank-manager'), $d['period'][0], $d['period'][1]))
            . AISRM_UI::table([__('Page', 'ai-seo-rank-manager'), __('Clicks', 'ai-seo-rank-manager'), __('Impressions', 'ai-seo-rank-manager'), __('Position', 'ai-seo-rank-manager'), __('Last updated', 'ai-seo-rank-manager'), ''], $rows, __('No significant drops found. 🎉', 'ai-seo-rank-manager'));
    }

    public static function p_decay_short($a) {
        $h = '<h2>' . esc_html__('Pages losing traffic', 'ai-seo-rank-manager') . '</h2>';
        if ($n = self::need_gsc()) {
            return $h . $n;
        }
        $d = AISRM_Content::decay(28);
        if (is_wp_error($d)) {
            return $h . AISRM_UI::error_state($d->get_error_message());
        }
        if (!$d['rows']) {
            return $h . '<p class="aisrm-muted">' . esc_html__('No significant click drops in the last 28 days.', 'ai-seo-rank-manager') . '</p>';
        }
        foreach (array_slice($d['rows'], 0, 8) as $r) {
            $h .= '<div class="aisrm-check"><span>' . AISRM_UI::delta($r['clicks'], $r['clicks_prev']) . '</span><div><b>' . esc_html((string) wp_parse_url($r['key'], PHP_URL_PATH)) . '</b><small>' . esc_html(sprintf(/* translators: 1: previous clicks, 2: current clicks. */ __('%1$d → %2$d clicks', 'ai-seo-rank-manager'), $r['clicks_prev'], $r['clicks'])) . ($r['post_id'] ? ' · <a href="' . esc_url(admin_url('admin.php?page=aisrm-content&post_id=' . $r['post_id'])) . '">' . esc_html__('optimise', 'ai-seo-rank-manager') . '</a>' : '') . '</small></div></div>';
        }
        return $h;
    }

    public static function p_gsc_opportunities($a) {
        $title = __('Striking-distance opportunities', 'ai-seo-rank-manager');
        if ($n = self::need_gsc()) {
            return self::head($title) . $n;
        }
        list($s, $e) = AISRM_Google::range((int) ($a['days'] ?? 28));
        $rows = AISRM_Google::gsc_query(['query', 'page'], $s, $e, 5000);
        if (is_wp_error($rows)) {
            return self::head($title) . AISRM_UI::error_state($rows->get_error_message());
        }
        $opps = [];
        foreach ($rows as $r) {
            $pos = (float) $r['position'];
            if ($pos >= 4 && $pos <= 20 && $r['impressions'] >= 50) {
                $opps[] = $r;
            }
        }
        usort($opps, static function ($x, $y) { return $y['impressions'] <=> $x['impressions']; });
        $out = [];
        foreach (array_slice($opps, 0, 60) as $r) {
            $pid   = url_to_postid($r['keys'][1]);
            $out[] = [esc_html($r['keys'][0]), AISRM_UI::ext_link($r['keys'][1], (string) wp_parse_url($r['keys'][1], PHP_URL_PATH)), AISRM_UI::num($r['impressions']), AISRM_UI::num($r['clicks']), AISRM_UI::num($r['ctr'] * 100, 1) . '%', AISRM_UI::num($r['position'], 1), $pid && AISRM_Roles::can_manage() ? '<a href="' . esc_url(admin_url('admin.php?page=aisrm-content&post_id=' . $pid)) . '">' . esc_html__('Optimise →', 'ai-seo-rank-manager') . '</a>' : ''];
        }
        return self::head($title, __('Queries ranking 4–20 with ≥ 50 impressions: small improvements here bring the fastest gains.', 'ai-seo-rank-manager'))
            . AISRM_UI::table([__('Query', 'ai-seo-rank-manager'), __('Page', 'ai-seo-rank-manager'), __('Impr.', 'ai-seo-rank-manager'), __('Clicks', 'ai-seo-rank-manager'), 'CTR', __('Position', 'ai-seo-rank-manager'), ''], $out, __('No striking-distance queries in this period.', 'ai-seo-rank-manager'));
    }

    public static function p_gsc_sitemaps($a) {
        $title = __('Sitemaps in Search Console', 'ai-seo-rank-manager');
        if ($n = self::need_gsc()) {
            return self::head($title) . $n;
        }
        $maps = AISRM_Google::gsc_sitemaps();
        if (is_wp_error($maps)) {
            return self::head($title) . AISRM_UI::error_state($maps->get_error_message());
        }
        $rows = [];
        foreach ($maps as $m) {
            $sub = 0;
            $idx = null;
            foreach ($m['contents'] ?? [] as $c) {
                $sub += (int) ($c['submitted'] ?? 0);
                if (isset($c['indexed'])) {
                    $idx = (int) $idx + (int) $c['indexed'];
                }
            }
            $rows[] = [AISRM_UI::ext_link($m['path']), esc_html($m['lastDownloaded'] ?? '–'), esc_html($sub), esc_html((int) ($m['errors'] ?? 0)), esc_html((int) ($m['warnings'] ?? 0)), !empty($m['isPending']) ? AISRM_UI::badge(__('PENDING', 'ai-seo-rank-manager'), 'amber') : AISRM_UI::badge('OK', 'green')];
        }
        return self::head($title) . AISRM_UI::table([__('Sitemap', 'ai-seo-rank-manager'), __('Last read', 'ai-seo-rank-manager'), __('Submitted URLs', 'ai-seo-rank-manager'), __('Errors', 'ai-seo-rank-manager'), __('Warnings', 'ai-seo-rank-manager'), ''], $rows, __('No sitemaps submitted in Search Console.', 'ai-seo-rank-manager'));
    }

    public static function p_index_checks($a) {
        global $wpdb;
        $rows = $wpdb->get_col($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 100", $wpdb->esc_like('aisrm_index_') . '%'));
        $out  = [];
        foreach ($rows as $r) {
            $v = maybe_unserialize($r);
            if (is_array($v)) {
                $out[] = [AISRM_UI::ext_link($v['url']), $v['verdict'] === 'PASS' ? AISRM_UI::badge('PASS', 'green') : AISRM_UI::badge($v['verdict'] ?: '?', 'red'), esc_html($v['state']), esc_html(wp_date(get_option('date_format'), $v['checked']))];
            }
        }
        return self::head(__('Automatic index monitoring', 'ai-seo-rank-manager'), __('Your top Search Console pages are inspected in rotation (5 per day) when alerts are enabled.', 'ai-seo-rank-manager'))
            . AISRM_UI::table(['URL', __('Verdict', 'ai-seo-rank-manager'), __('Coverage', 'ai-seo-rank-manager'), __('Checked', 'ai-seo-rank-manager')], $out, __('No checks yet.', 'ai-seo-rank-manager'));
    }

    /* ---------------------------------------------------------------- GA4 */

    public static function p_ga4_overview($a) {
        if ($n = self::need_ga4()) {
            return $n;
        }
        $o = AISRM_Google::ga4_overview((int) ($a['days'] ?? 28));
        if (is_wp_error($o)) {
            return AISRM_UI::error_state($o->get_error_message(), __('Check that the Google Analytics Data API is enabled and the account has access to the property.', 'ai-seo-rank-manager'));
        }
        $prev = [];
        if (!is_wp_error($o['prev_channels'])) {
            foreach ($o['prev_channels']['rows'] as $r) {
                $prev[$r[0]] = $r;
            }
        }
        $rows = [];
        foreach ($o['channels']['rows'] as $r) {
            $p      = $prev[$r[0]] ?? null;
            $rows[] = ['<strong>' . esc_html($r[0]) . '</strong>', AISRM_UI::num($r[1]) . ' ' . AISRM_UI::delta($r[1], $p ? $p[1] : null), AISRM_UI::num($r[2]), $r[1] ? AISRM_UI::num($r[3] / $r[1] * 100, 1) . '%' : '–', AISRM_UI::num($r[4]) . ' ' . AISRM_UI::delta($r[4], $p ? $p[4] : null)];
        }
        $h  = self::head(__('Traffic by channel', 'ai-seo-rank-manager'), sprintf(/* translators: 1: start date, 2: end date. */ __('%1$s – %2$s vs previous period (GA4)', 'ai-seo-rank-manager'), $o['period'][0], $o['period'][1]));
        $h .= AISRM_UI::table([__('Channel', 'ai-seo-rank-manager'), __('Sessions', 'ai-seo-rank-manager'), __('Users', 'ai-seo-rank-manager'), __('Engagement rate', 'ai-seo-rank-manager'), __('Key events', 'ai-seo-rank-manager')], $rows, __('No sessions recorded.', 'ai-seo-rank-manager'));
        if (!is_wp_error($o['trend'])) {
            $t = [];
            foreach ($o['trend']['rows'] as $r) {
                $t[substr($r[0], 0, 4) . '-' . substr($r[0], 4, 2) . '-' . substr($r[0], 6, 2)] = (int) $r[1];
            }
            $h .= '<h3 class="aisrm-h3">' . esc_html__('Organic sessions per day', 'ai-seo-rank-manager') . '</h3>' . AISRM_UI::line_chart([__('Organic sessions', 'ai-seo-rank-manager') => $t]);
        }
        if (!is_wp_error($o['landing'])) {
            $lr = [];
            foreach ($o['landing']['rows'] as $r) {
                $lr[] = [esc_html($r[0]), AISRM_UI::num($r[1]), AISRM_UI::num($r[2]), AISRM_UI::num($r[3])];
            }
            $h .= '<h3 class="aisrm-h3">' . esc_html__('Organic landing pages', 'ai-seo-rank-manager') . '</h3>' . AISRM_UI::table([__('Landing page', 'ai-seo-rank-manager'), __('Sessions', 'ai-seo-rank-manager'), __('Engaged', 'ai-seo-rank-manager'), __('Key events', 'ai-seo-rank-manager')], $lr);
        }
        $h .= '<div class="aisrm-grid aisrm-two">';
        if (!is_wp_error($o['sources'])) {
            $sr = [];
            foreach ($o['sources']['rows'] as $r) {
                $sr[] = [esc_html($r[0] . ' / ' . $r[1]), AISRM_UI::num($r[2]), AISRM_UI::num($r[3])];
            }
            $h .= '<div><h3 class="aisrm-h3">' . esc_html__('Sources / medium', 'ai-seo-rank-manager') . '</h3>' . AISRM_UI::table([__('Source / medium', 'ai-seo-rank-manager'), __('Sessions', 'ai-seo-rank-manager'), __('Key events', 'ai-seo-rank-manager')], $sr) . '</div>';
        }
        if (!is_wp_error($o['events'])) {
            $er = [];
            foreach ($o['events']['rows'] as $r) {
                if ($r[1] > 0) {
                    $er[] = [esc_html($r[0]), AISRM_UI::num($r[1])];
                }
            }
            $h .= '<div><h3 class="aisrm-h3">' . esc_html__('Key events (conversions)', 'ai-seo-rank-manager') . '</h3>' . AISRM_UI::table([__('Event', 'ai-seo-rank-manager'), __('Count', 'ai-seo-rank-manager')], $er, __('No key events are marked in GA4 (Admin → Events → Mark as key event).', 'ai-seo-rank-manager')) . '</div>';
        }
        return $h . '</div>';
    }

    public static function p_history($a) {
        $gsc = AISRM_Reports::snapshots('gsc');
        $ga4 = AISRM_Reports::snapshots('ga4');
        $h   = self::head(__('Long-term history', 'ai-seo-rank-manager'), __('Daily snapshots stored by this plugin (kept beyond Search Console\'s 16-month limit).', 'ai-seo-rank-manager'));
        if (!$gsc && !$ga4) {
            return $h . AISRM_UI::empty_state(__('No snapshots yet', 'ai-seo-rank-manager'), __('Snapshots are recorded once a day after Google is connected.', 'ai-seo-rank-manager'));
        }
        $series = [];
        if ($gsc) {
            $series[__('GSC clicks', 'ai-seo-rank-manager')] = array_map(static function ($d) { return (int) ($d['clicks'] ?? 0); }, $gsc);
        }
        if ($ga4) {
            $series[__('GA4 organic sessions', 'ai-seo-rank-manager')] = array_map(static function ($d) { return (int) ($d['sessions'] ?? 0); }, $ga4);
        }
        return $h . AISRM_UI::line_chart($series);
    }

    /* ---------------------------------------------------------------- Keywords */

    public static function p_kw_tracked($a) {
        $kws = AISRM_Keywords::all();
        $err = get_option('aisrm_rank_last_error');
        $right = '<div class="aisrm-btn-group">' . AISRM_UI::button(__('Update volume & difficulty', 'ai-seo-rank-manager'), 'kw_metrics', [], '', __('This makes a paid DataForSEO request. Continue?', 'ai-seo-rank-manager')) . ' ' . AISRM_UI::button(__('Check positions now', 'ai-seo-rank-manager'), 'kw_check', [], 'aisrm-primary-btn', __('This makes one paid SERP request per keyword. Continue?', 'ai-seo-rank-manager')) . '</div>';
        $h = self::head(__('Tracked keywords', 'ai-seo-rank-manager'), sprintf(/* translators: %d: number of keywords. */ __('%d keywords', 'ai-seo-rank-manager'), count($kws)), $right);
        if ($err) {
            $h .= AISRM_UI::notice(__('Last rank check stopped: ', 'ai-seo-rank-manager') . $err, 'error');
        }
        if (AISRM_Jobs::is_queued('aisrm_job_ranks')) {
            $h .= AISRM_UI::notice(__('Rank check is running in the background…', 'ai-seo-rank-manager'));
        }
        $rows = [];
        foreach ($kws as $k) {
            $hist = AISRM_Keywords::history((int) $k->id, 30);
            $vals = array_map(static function ($x) { return $x->position === null ? 101 : (int) $x->position; }, $hist);
            $pos  = $k->last_checked === null ? '<span class="aisrm-muted">' . esc_html__('not checked', 'ai-seo-rank-manager') . '</span>' : ($k->last_position === null ? '<span class="aisrm-muted">&gt;100</span>' : '<strong>' . esc_html($k->last_position) . '</strong>');
            $chg  = ($k->last_position !== null && $k->prev_position !== null) ? AISRM_UI::delta((int) $k->last_position, (int) $k->prev_position, true, false) : '';
            $kd   = $k->difficulty === null ? '–' : '<span class="aisrm-kd kd-' . ((int) $k->difficulty >= 70 ? 'hard' : ((int) $k->difficulty >= 40 ? 'mid' : 'easy')) . '">' . esc_html($k->difficulty) . '</span>';
            $rows[] = [
                '<strong>' . esc_html($k->keyword) . '</strong>' . ($k->ranking_url ? '<small>' . esc_html((string) wp_parse_url($k->ranking_url, PHP_URL_PATH)) . '</small>' : ''),
                $pos . ' ' . $chg,
                AISRM_UI::sparkline($vals, true),
                $k->search_volume === null ? '–' : AISRM_UI::num($k->search_volume),
                $kd,
                esc_html($k->intent ?: '–'),
                esc_html($k->last_checked ? wp_date(get_option('date_format'), strtotime($k->last_checked . ' UTC')) : '–'),
                AISRM_UI::button('×', 'kw_remove', ['id' => (int) $k->id], 'button-small', __('Stop tracking this keyword? History is kept.', 'ai-seo-rank-manager')),
            ];
        }
        return $h . AISRM_UI::table([__('Keyword', 'ai-seo-rank-manager'), __('Position', 'ai-seo-rank-manager'), __('History', 'ai-seo-rank-manager'), __('Volume', 'ai-seo-rank-manager'), 'KD', __('Intent', 'ai-seo-rank-manager'), __('Checked', 'ai-seo-rank-manager'), ''], $rows, __('No keywords tracked yet. Add one above.', 'ai-seo-rank-manager'));
    }

    public static function kw_rows(array $items, $with_add = true, $extra_col = null) {
        $rows = [];
        foreach ($items as $k) {
            $kd    = $k['difficulty'] === null ? '–' : '<span class="aisrm-kd kd-' . ($k['difficulty'] >= 70 ? 'hard' : ($k['difficulty'] >= 40 ? 'mid' : 'easy')) . '">' . esc_html($k['difficulty']) . '</span>';
            $row   = ['<strong>' . esc_html($k['keyword']) . '</strong>', AISRM_UI::num($k['volume']), $kd, esc_html($k['intent'] ?: '–'), $k['cpc'] === null ? '–' : esc_html(number_format_i18n($k['cpc'], 2)), AISRM_UI::sparkline($k['trend'] ?? [])];
            if ($extra_col) {
                $row[] = $extra_col($k);
            }
            if ($with_add) {
                $row[] = AISRM_UI::button(__('Track', 'ai-seo-rank-manager'), 'kw_add', ['keyword' => $k['keyword']], 'button-small');
            }
            $rows[] = $row;
        }
        return $rows;
    }

    public static function p_kw_ranked($a) {
        $target = AISRM_Settings::clean_domain($a['target'] ?? '') ?: AISRM_Settings::site_domain();
        $r      = AISRM_DataForSEO::ranked_keywords($target, 200);
        $title  = sprintf(/* translators: %s: domain name. */ __('Keywords %s ranks for', 'ai-seo-rank-manager'), $target);
        if (is_wp_error($r)) {
            return self::head($title) . AISRM_UI::error_state($r->get_error_message());
        }
        $rows = self::kw_rows($r['items'], true, static function ($k) {
            return '<strong>' . esc_html($k['position'] ?? '–') . '</strong><small>' . esc_html((string) wp_parse_url($k['url'], PHP_URL_PATH)) . '</small>';
        });
        $m = $r['metrics'];
        $sub = sprintf(/* translators: 1: number of keywords, 2: estimated traffic, 3: keywords in top 3, 4: keywords in top 10. */ __('%1$d keywords in DataForSEO index · estimated traffic %2$s · top 3: %3$d · top 10: %4$d (weekly-updated estimate, not GSC data)', 'ai-seo-rank-manager'), $r['total'], number_format_i18n((float) ($m['etv'] ?? 0)), (int) ($m['pos_1'] ?? 0) + (int) ($m['pos_2_3'] ?? 0), (int) ($m['pos_1'] ?? 0) + (int) ($m['pos_2_3'] ?? 0) + (int) ($m['pos_4_10'] ?? 0));
        return self::head($title, $sub) . AISRM_UI::table([__('Keyword', 'ai-seo-rank-manager'), __('Volume', 'ai-seo-rank-manager'), 'KD', __('Intent', 'ai-seo-rank-manager'), 'CPC', __('Trend', 'ai-seo-rank-manager'), __('Position / URL', 'ai-seo-rank-manager'), ''], $rows, __('DataForSEO has no ranking data for this domain yet.', 'ai-seo-rank-manager'));
    }

    public static function p_kw_competitors($a) {
        $title = __('Organic competitors', 'ai-seo-rank-manager');
        $r     = AISRM_DataForSEO::competitors(AISRM_Settings::site_domain(), 20);
        if (is_wp_error($r)) {
            return self::head($title) . AISRM_UI::error_state($r->get_error_message());
        }
        $rows = [];
        foreach ($r as $c) {
            if ($c['domain'] === AISRM_Settings::site_domain()) {
                continue;
            }
            $rows[] = ['<strong>' . esc_html($c['domain']) . '</strong>', AISRM_UI::num($c['intersections']), AISRM_UI::num($c['avg_position'], 1), AISRM_UI::num($c['keywords']), AISRM_UI::num($c['etv'])];
        }
        return self::head($title, __('Domains competing for the same keywords (DataForSEO Labs).', 'ai-seo-rank-manager')) . AISRM_UI::table([__('Domain', 'ai-seo-rank-manager'), __('Shared keywords', 'ai-seo-rank-manager'), __('Avg. position', 'ai-seo-rank-manager'), __('Total keywords', 'ai-seo-rank-manager'), __('Est. traffic', 'ai-seo-rank-manager')], $rows, __('No competitors found – the domain may be too new or small for the index.', 'ai-seo-rank-manager'));
    }

    public static function p_backlinks($a) {
        $target = AISRM_Settings::clean_domain($a['target'] ?? '') ?: AISRM_Settings::site_domain();
        $title  = sprintf(/* translators: %s: domain name. */ __('Backlinks – %s', 'ai-seo-rank-manager'), $target);
        $s      = AISRM_DataForSEO::backlinks_summary($target);
        if (is_wp_error($s)) {
            return self::head($title) . AISRM_UI::error_state($s->get_error_message(), __('The Backlinks API requires a separate DataForSEO subscription.', 'ai-seo-rank-manager'));
        }
        $card = static function ($label, $v) {
            return '<div class="aisrm-card aisrm-stat-card"><div class="aisrm-stat-label">' . esc_html($label) . '</div><div class="aisrm-stat-number">' . $v . '</div></div>';
        };
        $h  = self::head($title, __('Live backlink index (DataForSEO). Rank on a 0–100 scale.', 'ai-seo-rank-manager'));
        $h .= '<div class="aisrm-grid aisrm-stats">' . $card(__('DOMAIN RANK', 'ai-seo-rank-manager'), AISRM_UI::num($s['rank'] ?? null)) . $card(__('BACKLINKS', 'ai-seo-rank-manager'), AISRM_UI::num($s['backlinks'] ?? null)) . $card(__('REFERRING DOMAINS', 'ai-seo-rank-manager'), AISRM_UI::num($s['referring_domains'] ?? null)) . $card(__('BROKEN BACKLINKS', 'ai-seo-rank-manager'), AISRM_UI::num($s['broken_backlinks'] ?? null)) . '</div>';
        $list = AISRM_DataForSEO::backlinks_list($target, 100);
        if (is_wp_error($list)) {
            return $h . AISRM_UI::error_state($list->get_error_message());
        }
        $rows = [];
        foreach ($list as $b) {
            $rows[] = [AISRM_UI::ext_link($b['from'], $b['domain']), esc_html($b['anchor'] ?: '–'), esc_html((string) wp_parse_url($b['to'], PHP_URL_PATH)), $b['dofollow'] ? AISRM_UI::badge('DOFOLLOW', 'green') : AISRM_UI::badge('NOFOLLOW', 'blue'), AISRM_UI::num($b['rank']), $b['is_broken'] ? AISRM_UI::badge(__('BROKEN TARGET', 'ai-seo-rank-manager'), 'red') : '', esc_html(substr((string) $b['first_seen'], 0, 10))];
        }
        return $h . '<h3 class="aisrm-h3">' . esc_html__('Top referring domains (one link per domain)', 'ai-seo-rank-manager') . '</h3>' . AISRM_UI::table([__('From', 'ai-seo-rank-manager'), __('Anchor', 'ai-seo-rank-manager'), __('To', 'ai-seo-rank-manager'), __('Type', 'ai-seo-rank-manager'), __('Rank', 'ai-seo-rank-manager'), '', __('First seen', 'ai-seo-rank-manager')], $rows, __('No backlinks found.', 'ai-seo-rank-manager'));
    }

    /* ---------------------------------------------------------------- Technical */

    public static function p_tech_crawl($a) {
        $st  = AISRM_Crawler::state();
        $run = $st['run'] ?? '';
        $h   = self::head(__('Site crawl', 'ai-seo-rank-manager'), sprintf(/* translators: %d: maximum number of URLs. */ __('Crawls up to %d URLs of your site plus outgoing links. Runs in the background.', 'ai-seo-rank-manager'), AISRM_Settings::get('crawl_limit')), AISRM_UI::button(__('Start new crawl', 'ai-seo-rank-manager'), 'crawl_start', [], 'aisrm-primary-btn', __('Start a new crawl now?', 'ai-seo-rank-manager')));
        if (!$run) {
            return $h . AISRM_UI::empty_state(__('No crawl yet', 'ai-seo-rank-manager'), __('Start the first crawl to find broken links, redirect chains, canonical and indexability problems.', 'ai-seo-rank-manager'));
        }
        if (($st['status'] ?? '') === 'running') {
            $done  = (int) ($st['done'] ?? 0);
            $total = $done + (int) ($st['queued'] ?? 0) + (int) ($st['working'] ?? 0);
            $pct   = $total ? round($done / $total * 100) : 0;
            return $h . '<div class="aisrm-crawl-progress" data-running="1"><div class="aisrm-progress"><span style="width:' . esc_attr($pct) . '%"></span></div><p>' . esc_html(sprintf(/* translators: 1: URLs checked, 2: total URLs. */ __('Crawling… %1$d of %2$d URLs checked. You can leave this page – the crawl continues in the background.', 'ai-seo-rank-manager'), $done, $total)) . '</p></div>';
        }
        $s = get_option('aisrm_crawl_summary_' . $run);
        if (!is_array($s)) {
            return $h . AISRM_UI::error_state(__('Crawl summary missing.', 'ai-seo-rank-manager'));
        }
        $card = static function ($label, $v, $cls = '') {
            return '<div class="aisrm-card aisrm-stat-card ' . esc_attr($cls) . '"><div class="aisrm-stat-label">' . esc_html($label) . '</div><div class="aisrm-stat-number">' . $v . '</div></div>';
        };
        $h .= '<p class="aisrm-muted">' . esc_html(sprintf(/* translators: %s: date and time. */ __('Last crawl finished %s.', 'ai-seo-rank-manager'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $st['finished']))) . '</p>';
        $h .= '<div class="aisrm-grid aisrm-stats">' . $card(__('CRAWL HEALTH', 'ai-seo-rank-manager'), esc_html($s['health']) . '<small>/100</small>') . $card(__('PAGES', 'ai-seo-rank-manager'), esc_html($s['pages'])) . $card(__('ERRORS', 'ai-seo-rank-manager'), esc_html($s['by_level']['error'])) . $card(__('WARNINGS', 'ai-seo-rank-manager'), esc_html($s['by_level']['warning'])) . '</div>';
        $labels = [
            'not_found' => __('404 / 410 pages', 'ai-seo-rank-manager'), 'server_error' => __('5xx server errors', 'ai-seo-rank-manager'), 'broken_internal_links' => __('Pages linking to broken URLs', 'ai-seo-rank-manager'),
            'external_broken' => __('Broken external links', 'ai-seo-rank-manager'), 'redirect_chain' => __('Redirect chains', 'ai-seo-rank-manager'), 'redirect_loop' => __('Redirect loops', 'ai-seo-rank-manager'), 'redirect' => __('Internal URLs that redirect', 'ai-seo-rank-manager'),
            'missing_title' => __('Missing title', 'ai-seo-rank-manager'), 'duplicate_title' => __('Duplicate titles', 'ai-seo-rank-manager'), 'missing_description' => __('Missing meta description', 'ai-seo-rank-manager'), 'duplicate_description' => __('Duplicate descriptions', 'ai-seo-rank-manager'),
            'missing_h1' => __('Missing H1', 'ai-seo-rank-manager'), 'multiple_h1' => __('Multiple H1', 'ai-seo-rank-manager'), 'canonicalised' => __('Canonical to another URL', 'ai-seo-rank-manager'), 'missing_canonical' => __('Missing canonical', 'ai-seo-rank-manager'),
            'noindex' => __('noindex pages', 'ai-seo-rank-manager'), 'orphan' => __('Orphan pages', 'ai-seo-rank-manager'), 'not_in_sitemap' => __('Indexable but not in sitemap', 'ai-seo-rank-manager'), 'bad_sitemap_entry' => __('Non-indexable URLs in sitemap', 'ai-seo-rank-manager'),
            'thin_content' => __('Thin content', 'ai-seo-rank-manager'), 'slow' => __('Slow responses', 'ai-seo-rank-manager'), 'img_alt' => __('Images without ALT', 'ai-seo-rank-manager'), 'mixed_content' => __('Mixed content', 'ai-seo-rank-manager'), 'unreachable' => __('Unreachable', 'ai-seo-rank-manager'), 'external_unreachable' => __('Unreachable external links', 'ai-seo-rank-manager'), 'long_title' => __('Long titles', 'ai-seo-rank-manager'), 'short_title' => __('Short titles', 'ai-seo-rank-manager'), 'long_description' => __('Long descriptions', 'ai-seo-rank-manager'), 'client_error' => __('Other 4xx', 'ai-seo-rank-manager'),
        ];
        arsort($s['by_code']);
        $rows = [];
        foreach ($s['by_code'] as $code => $n) {
            $rows[] = ['<a href="' . esc_url(admin_url('admin.php?page=aisrm-technical&tab=issues&code=' . $code)) . '">' . esc_html($labels[$code] ?? $code) . '</a>', esc_html($n)];
        }
        return $h . AISRM_UI::table([__('Issue', 'ai-seo-rank-manager'), __('URLs', 'ai-seo-rank-manager')], $rows, __('No issues found.', 'ai-seo-rank-manager'));
    }

    public static function p_tech_issues($a) {
        $code = sanitize_key($a['code'] ?? '');
        $list = AISRM_Crawler::issues_list($code, 300);
        $rows = [];
        foreach ($list as $r) {
            $msgs = '';
            foreach ($r->issues as $i) {
                $msgs .= '<div>' . AISRM_UI::level_badge($i['level']) . ' ' . esc_html($i['msg']) . '</div>';
            }
            $chain = $r->redirect_chain ? json_decode($r->redirect_chain, true) : [];
            $chain_html = '';
            foreach ((array) $chain as $c) {
                $chain_html .= '<small>' . esc_html($c['status'] . ' ' . $c['url']) . '</small>';
            }
            $rows[] = [AISRM_UI::ext_link($r->url, (string) wp_parse_url($r->url, PHP_URL_PATH) ?: $r->url) . $chain_html . ((int) $r->depth === 255 ? '<small>' . esc_html__('external link', 'ai-seo-rank-manager') . '</small>' : ''), esc_html($r->status_code ?: '–'), $msgs];
        }
        return self::head($code ? sprintf(/* translators: %s: issue name. */ __('Issues: %s', 'ai-seo-rank-manager'), $code) : __('All issues', 'ai-seo-rank-manager'), $code ? '' : __('Latest crawl', 'ai-seo-rank-manager'), $code ? '<a class="button" href="' . esc_url(admin_url('admin.php?page=aisrm-technical&tab=issues')) . '">' . esc_html__('Show all', 'ai-seo-rank-manager') . '</a>' : '')
            . AISRM_UI::table(['URL', 'HTTP', __('Issues', 'ai-seo-rank-manager')], $rows, __('No issues (or no crawl yet).', 'ai-seo-rank-manager'));
    }

    public static function p_tech_robots($a) {
        $r = AISRM_Crawler::robots_check();
        $h = self::head('robots.txt', AISRM_Crawler::robots_url());
        foreach ($r['warnings'] ?? [] as $w) {
            $h .= AISRM_UI::notice($w, 'error');
        }
        if (!$r['ok']) {
            $h .= AISRM_UI::error_state($r['msg'] ?? sprintf(/* translators: %d: HTTP status code. */ __('robots.txt returned HTTP %d', 'ai-seo-rank-manager'), $r['code'] ?? 0));
        } else {
            $h .= '<pre class="aisrm-pre">' . esc_html($r['body']) . '</pre>';
        }
        $maps = AISRM_Crawler::sitemap_urls(5000);
        $h   .= '<h3 class="aisrm-h3">' . esc_html__('XML sitemap', 'ai-seo-rank-manager') . '</h3>';
        $h   .= $maps ? '<p>' . esc_html(sprintf(/* translators: %d: number of URLs. */ __('%d URLs found in the sitemap index.', 'ai-seo-rank-manager'), count($maps))) . '</p>' : AISRM_UI::error_state(__('No XML sitemap found. Neither Rank Math nor WordPress core sitemaps report a sitemap index, or it could not be read.', 'ai-seo-rank-manager'));
        return $h;
    }

    public static function cwv_html(array $r) {
        $cat = static function ($m, $fmt) {
            if (!$m) {
                return '<span class="aisrm-muted">–</span>';
            }
            $cls = ['FAST' => 'good', 'AVERAGE' => 'mid', 'SLOW' => 'bad'][$m['cat']] ?? '';
            return '<span class="aisrm-cwv ' . esc_attr($cls) . '">' . esc_html($fmt($m['p75'])) . '</span>';
        };
        $ms  = static function ($v) { return number_format_i18n($v / 1000, 2) . ' s'; };
        $msi = static function ($v) { return number_format_i18n($v) . ' ms'; };
        $cl  = static function ($v) { return number_format_i18n($v, 2); };
        $f   = $r['field']['url'] ?? null;
        $field = $f ? $cat($f['lcp'], $ms) . ' ' . $cat($f['inp'], $msi) . ' ' . $cat($f['cls'], $cl) : '<span class="aisrm-muted">' . esc_html__('No field data for this URL', 'ai-seo-rank-manager') . (isset($r['field']['origin']) ? ' · ' . esc_html__('origin:', 'ai-seo-rank-manager') . ' </span>' . $cat($r['field']['origin']['lcp'], $ms) . ' ' . $cat($r['field']['origin']['inp'], $msi) . ' ' . $cat($r['field']['origin']['cls'], $cl) : '</span>');
        $opps = '';
        foreach ($r['opportunities'] ?? [] as $o) {
            $opps .= '<small>' . esc_html($o['title'] . ($o['savings_ms'] ? ' (~' . number_format_i18n($o['savings_ms']) . ' ms)' : '')) . '</small>';
        }
        return [AISRM_UI::ext_link($r['url'], (string) wp_parse_url($r['url'], PHP_URL_PATH) ?: '/'), $field, $r['lab']['score'] === null ? '–' : '<strong>' . esc_html($r['lab']['score']) . '</strong>', $opps, esc_html(wp_date(get_option('date_format'), $r['tested']))];
    }

    public static function p_cwv_results($a) {
        $rows = [];
        foreach (AISRM_CWV::results(100) as $r) {
            $rows[] = self::cwv_html($r);
        }
        $q = (array) get_option('aisrm_cwv_queue', []);
        return ($q ? AISRM_UI::notice(sprintf(/* translators: %d: number of URLs. */ __('%d URL(s) waiting to be tested in the background.', 'ai-seo-rank-manager'), count($q))) : '')
            . AISRM_UI::table(['URL', __('Field LCP · INP · CLS (p75, mobile)', 'ai-seo-rank-manager'), __('Lab score', 'ai-seo-rank-manager'), __('Top opportunities', 'ai-seo-rank-manager'), __('Tested', 'ai-seo-rank-manager')], $rows, __('No tests yet.', 'ai-seo-rank-manager'));
    }

    /* ---------------------------------------------------------------- Content */

    public static function p_links_orphans($a) {
        $g       = AISRM_Content::link_graph();
        $orphans = AISRM_Content::orphans();
        $rows    = [];
        foreach (array_slice($orphans, 0, 100) as $id) {
            $sugs = AISRM_Content::inbound_suggestions($id, 3);
            $btns = '';
            foreach ($sugs as $s) {
                $btns .= '<div class="aisrm-sug">' . esc_html(sprintf(/* translators: 1: source page title, 2: link anchor text. */ __('From "%1$s" with anchor "%2$s"', 'ai-seo-rank-manager'), get_the_title($s['source']), $s['anchor'])) . ' ' . AISRM_UI::button(__('Propose link', 'ai-seo-rank-manager'), 'link_propose', ['source' => $s['source'], 'target' => $s['target'], 'anchor' => $s['anchor']], 'button-small') . '</div>';
            }
            $rows[] = [AISRM_UI::link_post($id), esc_html(get_post_type($id)), $btns ?: '<span class="aisrm-muted">' . esc_html__('No natural anchor found in other posts. Set a focus keyword or link it manually.', 'ai-seo-rank-manager') . '</span>'];
        }
        return self::head(__('Orphan pages', 'ai-seo-rank-manager'), sprintf(/* translators: 1: orphan pages, 2: published items, 3: date and time. */ __('%1$d of %2$d published items have no internal links from other content. Graph built %3$s.', 'ai-seo-rank-manager'), count($orphans), count($g['ids']), human_time_diff($g['built']) . ' ' . __('ago', 'ai-seo-rank-manager')))
            . AISRM_UI::table([__('Page', 'ai-seo-rank-manager'), __('Type', 'ai-seo-rank-manager'), __('Suggested inbound links', 'ai-seo-rank-manager')], $rows, __('No orphan pages. 🎉', 'ai-seo-rank-manager'));
    }

    public static function p_clusters($a) {
        $c     = get_option('aisrm_clusters');
        $right = AISRM_UI::button(is_array($c) ? __('Rebuild with AI', 'ai-seo-rank-manager') : __('Build clusters with AI', 'ai-seo-rank-manager'), 'clusters_build', [], 'aisrm-primary-btn', __('This sends your post titles (and GSC queries) to OpenAI. Continue?', 'ai-seo-rank-manager'));
        $h     = self::head(__('Topic clusters, content gaps & publishing plan', 'ai-seo-rank-manager'), __('AI groups your content using real Search Console queries; planned keywords are verified with DataForSEO.', 'ai-seo-rank-manager'), $right);
        if (!is_array($c)) {
            return $h . AISRM_UI::empty_state(__('No clusters yet', 'ai-seo-rank-manager'), __('Build clusters to see topical authority, gaps and a publication plan.', 'ai-seo-rank-manager'));
        }
        $h .= '<p class="aisrm-muted">' . esc_html(sprintf(/* translators: 1: date and time, 2 and 3: notes about the data sources used. */ __('Built %1$s. %2$s %3$s', 'ai-seo-rank-manager'), wp_date(get_option('date_format'), $c['built']), $c['used_gsc'] ? __('Search Console queries were used.', 'ai-seo-rank-manager') : __('Search Console data was NOT available.', 'ai-seo-rank-manager'), $c['metrics_note'])) . '</p><div class="aisrm-clusters">';
        foreach ($c['clusters'] as $cl) {
            $h .= '<div class="aisrm-cluster"><h3>' . esc_html($cl['name'] ?? '') . '</h3><p>' . esc_html($cl['summary'] ?? '') . '</p>';
            if (!empty($cl['pillar_post_id']) && get_post((int) $cl['pillar_post_id'])) {
                $h .= '<p><b>' . esc_html__('Pillar:', 'ai-seo-rank-manager') . '</b> ' . AISRM_UI::link_post((int) $cl['pillar_post_id']) . '</p>';
            }
            $items = [];
            foreach ((array) ($cl['post_ids'] ?? []) as $pid) {
                if (get_post((int) $pid)) {
                    $items[] = AISRM_UI::link_post((int) $pid);
                }
            }
            $h .= '<p><small>' . implode(' · ', $items) . '</small></p>';
            if (!empty($cl['gaps'])) {
                $h .= '<p><b>' . esc_html__('Gaps:', 'ai-seo-rank-manager') . '</b> ' . esc_html(implode(', ', (array) $cl['gaps'])) . '</p>';
            }
            $h .= '</div>';
        }
        $h   .= '</div><h3 class="aisrm-h3">' . esc_html__('Publishing plan', 'ai-seo-rank-manager') . '</h3>';
        $rows = [];
        foreach ($c['plan'] as $p) {
            $rows[] = [esc_html($p['priority'] ?? ''), '<strong>' . esc_html($p['title'] ?? '') . '</strong><small>' . esc_html($p['reason'] ?? '') . '</small>', esc_html($p['target_keyword'] ?? ''), array_key_exists('volume', $p) ? AISRM_UI::num($p['volume']) : '<span class="aisrm-muted">' . esc_html__('not checked', 'ai-seo-rank-manager') . '</span>', array_key_exists('difficulty', $p) ? AISRM_UI::num($p['difficulty']) : '–', esc_html($p['intent'] ?? ''), esc_html($p['cluster'] ?? ''), AISRM_UI::button(__('Brief', 'ai-seo-rank-manager'), 'brief', ['keyword' => $p['target_keyword'] ?? ''], 'button-small aisrm-to-modal')];
        }
        return $h . AISRM_UI::table(['#', __('Article', 'ai-seo-rank-manager'), __('Keyword', 'ai-seo-rank-manager'), __('Volume', 'ai-seo-rank-manager'), 'KD', __('Intent', 'ai-seo-rank-manager'), __('Cluster', 'ai-seo-rank-manager'), ''], $rows);
    }

    public static function p_languages($a) {
        $prov = AISRM_Multilang::provider();
        $h    = self::head(__('Multilingual SEO', 'ai-seo-rank-manager'), $prov ? sprintf(/* translators: %s: multilingual plugin name. */ __('Detected: %s', 'ai-seo-rank-manager'), strtoupper($prov)) : '');
        if (!$prov) {
            return $h . AISRM_UI::empty_state(__('No multilingual plugin detected', 'ai-seo-rank-manager'), __('WPML or Polylang is required for language coverage and AI translation of SEO metadata.', 'ai-seo-rank-manager'));
        }
        $rows = [];
        foreach (AISRM_Multilang::coverage() as $code => $c) {
            $rows[] = ['<strong>' . esc_html($c['name']) . '</strong> <small>' . esc_html($code) . '</small>', esc_html($c['total']), esc_html($c['title'] . '/' . $c['total']), esc_html($c['desc'] . '/' . $c['total']), esc_html($c['keyword'] . '/' . $c['total'])];
        }
        $h .= AISRM_UI::table([__('Language', 'ai-seo-rank-manager'), __('Items', 'ai-seo-rank-manager'), __('SEO title', 'ai-seo-rank-manager'), __('Description', 'ai-seo-rank-manager'), __('Focus keyword', 'ai-seo-rank-manager')], $rows);
        $h .= '<h3 class="aisrm-h3">' . esc_html__('Translate SEO metadata to linked translations', 'ai-seo-rank-manager') . '</h3><p class="aisrm-muted">' . esc_html__('Creates pending changes for translations that are missing metadata. Nothing is applied until you approve.', 'ai-seo-rank-manager') . '</p>';
        $h .= '<form class="aisrm-ajax-form aisrm-inline-form" data-action="translate" data-target="#aisrm-tr-out"><input type="number" name="post_id" placeholder="' . esc_attr__('Source post ID', 'ai-seo-rank-manager') . '" required> <label><input type="checkbox" name="overwrite" value="1"> ' . esc_html__('Overwrite existing', 'ai-seo-rank-manager') . '</label> <button class="button button-primary aisrm-primary-btn">' . esc_html__('Translate', 'ai-seo-rank-manager') . '</button></form><div id="aisrm-tr-out"></div>';
        return $h;
    }

    /* ---------------------------------------------------------------- Images */

    public static function p_images_audit($a) {
        $filter  = sanitize_key($a['filter'] ?? '');
        $page    = max(1, (int) ($a['page'] ?? 1));
        $summary = AISRM_Images::summary();
        $audit   = AISRM_Images::audit($page, 60, $filter);
        $filters = ['' => __('All', 'ai-seo-rank-manager'), 'missing_alt' => __('Missing ALT', 'ai-seo-rank-manager'), 'heavy' => __('Heavy (>300 KB)', 'ai-seo-rank-manager'), 'oversized' => __('Oversized (>2560px)', 'ai-seo-rank-manager'), 'weak_filename' => __('Weak file name', 'ai-seo-rank-manager'), 'legacy_format' => __('JPEG/PNG → WebP candidate', 'ai-seo-rank-manager')];
        $h       = self::head(__('Image audit', 'ai-seo-rank-manager'), sprintf(/* translators: 1: number of images, 2: images without ALT text. */ __('%1$d images · %2$d without ALT text', 'ai-seo-rank-manager'), $summary['total'], $summary['missing_alt']));
        $h      .= '<div class="aisrm-subtabs">';
        foreach ($filters as $k => $l) {
            $h .= '<a class="' . ($k === $filter ? 'active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aisrm-images' . ($k ? '&filter=' . $k : ''))) . '">' . esc_html($l) . '</a>';
        }
        $h     .= '</div><div class="aisrm-image-grid">';
        $labels = ['missing_alt' => __('No ALT', 'ai-seo-rank-manager'), 'heavy' => __('Heavy', 'ai-seo-rank-manager'), 'oversized' => __('Oversized', 'ai-seo-rank-manager'), 'weak_filename' => __('Weak file name', 'ai-seo-rank-manager'), 'legacy_format' => __('Consider WebP/AVIF', 'ai-seo-rank-manager')];
        foreach ($audit['items'] as $img) {
            $badges = '';
            foreach ($img['issues'] as $i) {
                $badges .= AISRM_UI::badge($labels[$i] ?? $i, $i === 'missing_alt' ? 'red' : 'amber') . ' ';
            }
            $h .= '<article class="aisrm-image-item" id="aisrm-img-' . esc_attr($img['id']) . '"><div class="aisrm-image-thumb">' . wp_get_attachment_image($img['id'], 'medium', false, ['loading' => 'lazy']) . '</div><div class="aisrm-image-info"><strong>' . esc_html($img['file']) . '</strong><small>' . esc_html($img['width'] . '×' . $img['height']) . ' · ' . AISRM_UI::bytes($img['bytes']) . '</small><div>' . $badges . '</div>';
            $h .= '<input type="text" class="aisrm-alt-input" data-image="' . esc_attr($img['id']) . '" value="' . esc_attr($img['alt']) . '" placeholder="' . esc_attr__('ALT text', 'ai-seo-rank-manager') . '"><div class="aisrm-btn-group">';
            $h .= AISRM_UI::button(__('✦ AI ALT', 'ai-seo-rank-manager'), 'alt_generate', ['image_id' => $img['id']], 'button-small') . AISRM_UI::button(__('Save ALT', 'ai-seo-rank-manager'), 'alt_save', ['image_id' => $img['id']], 'button-small');
            if (in_array('heavy', $img['issues'], true) || in_array('oversized', $img['issues'], true)) {
                $h .= AISRM_UI::button(__('Compress', 'ai-seo-rank-manager'), 'img_compress', ['image_id' => $img['id']], 'button-small', __('Re-compress this image (quality 82, max 2560px)? The original is backed up and can be restored.', 'ai-seo-rank-manager'));
            }
            if ($img['backup']) {
                $h .= AISRM_UI::button(__('Restore original', 'ai-seo-rank-manager'), 'img_restore', ['image_id' => $img['id']], 'button-small');
            }
            $h .= '</div><div class="aisrm-img-msg"></div></div></article>';
        }
        $h .= '</div>';
        if (!$audit['items']) {
            $h .= AISRM_UI::empty_state(__('Nothing to show', 'ai-seo-rank-manager'), __('No images match this filter on this page.', 'ai-seo-rank-manager'));
        }
        $pages = (int) ceil($audit['total'] / $audit['per_page']);
        if ($pages > 1) {
            $h .= '<div class="aisrm-pager">';
            for ($i = 1; $i <= min($pages, 50); $i++) {
                $h .= '<a class="' . ($i === $page ? 'active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aisrm-images&paged=' . $i . ($filter ? '&filter=' . $filter : ''))) . '">' . esc_html($i) . '</a>';
            }
            $h .= '</div>';
        }
        return $h . '<p class="aisrm-muted">' . esc_html__('File names are only recommended – renaming files changes their URLs, so it is never done automatically.', 'ai-seo-rank-manager') . '</p>';
    }

    /* ---------------------------------------------------------------- WooCommerce */

    public static function p_woo_audit($a) {
        if (!AISRM_Woo::active()) {
            return AISRM_UI::error_state(__('WooCommerce is not active.', 'ai-seo-rank-manager'));
        }
        $r      = AISRM_Woo::audit(500);
        $labels = ['no_description' => __('No description', 'ai-seo-rank-manager'), 'thin_description' => __('Thin description', 'ai-seo-rank-manager'), 'no_short_description' => __('No short description', 'ai-seo-rank-manager'), 'no_image' => __('No image', 'ai-seo-rank-manager'), 'image_no_alt' => __('Image without ALT', 'ai-seo-rank-manager'), 'no_meta_description' => __('No meta description', 'ai-seo-rank-manager'), 'no_price' => __('No price', 'ai-seo-rank-manager'), 'out_of_stock' => __('Out of stock', 'ai-seo-rank-manager'), 'duplicate_title' => __('Duplicate name', 'ai-seo-rank-manager'), 'duplicate_description' => __('Duplicate description', 'ai-seo-rank-manager'), 'thin_category' => __('< 3 products', 'ai-seo-rank-manager')];
        $rows   = [];
        foreach ($r['products'] as $p) {
            if (!$p['issues']) {
                continue;
            }
            $b = '';
            foreach (array_unique($p['issues']) as $i) {
                $b .= AISRM_UI::badge($labels[$i] ?? $i, in_array($i, ['no_description', 'no_image', 'no_price', 'duplicate_description'], true) ? 'red' : 'amber') . ' ';
            }
            $rows[] = [AISRM_UI::link_post($p['id'], $p['name']), $b, AISRM_UI::button(__('✦ AI SEO + short description', 'ai-seo-rank-manager'), 'woo_ai_product', ['product_id' => $p['id']], 'button-small')];
        }
        $crow = [];
        foreach ($r['categories'] as $c) {
            $b = '';
            foreach ($c['issues'] as $i) {
                $b .= AISRM_UI::badge($labels[$i] ?? $i, 'amber') . ' ';
            }
            $crow[] = ['<a href="' . esc_url(get_edit_term_link($c['id'], 'product_cat')) . '">' . esc_html($c['name']) . '</a>', esc_html($c['count']), $b, AISRM_UI::button(__('✦ AI category SEO', 'ai-seo-rank-manager'), 'woo_ai_category', ['term_id' => $c['id']], 'button-small')];
        }
        return self::head(__('Store audit', 'ai-seo-rank-manager'), sprintf(/* translators: %d: number of products. */ __('%d products checked. AI results become pending changes for approval.', 'ai-seo-rank-manager'), $r['checked']))
            . AISRM_UI::table([__('Product', 'ai-seo-rank-manager'), __('Issues', 'ai-seo-rank-manager'), ''], $rows, __('No product issues found.', 'ai-seo-rank-manager'))
            . '<h3 class="aisrm-h3">' . esc_html__('Categories', 'ai-seo-rank-manager') . '</h3>'
            . AISRM_UI::table([__('Category', 'ai-seo-rank-manager'), __('Products', 'ai-seo-rank-manager'), __('Issues', 'ai-seo-rank-manager'), ''], $crow, __('No category issues found.', 'ai-seo-rank-manager'));
    }

    public static function p_woo_feed($a) {
        if (!AISRM_Woo::active()) {
            return AISRM_UI::error_state(__('WooCommerce is not active.', 'ai-seo-rank-manager'));
        }
        $r   = AISRM_Woo::audit(1000);
        $f   = $r['feed'];
        $pct = $f['total'] ? round($f['complete'] / $f['total'] * 100) : 0;
        $h   = self::head(__('Google Merchant Center feed readiness', 'ai-seo-rank-manager'), __('Local check of product attributes Google requires or strongly recommends. This does not read your Merchant Center account.', 'ai-seo-rank-manager'));
        $h  .= '<div class="aisrm-grid aisrm-stats"><div class="aisrm-card aisrm-stat-card"><div class="aisrm-stat-label">' . esc_html__('COMPLETE PRODUCTS', 'ai-seo-rank-manager') . '</div><div class="aisrm-stat-number">' . esc_html($f['complete']) . '<small>/' . esc_html($f['total']) . '</small></div><div class="aisrm-progress"><span style="width:' . esc_attr($pct) . '%"></span></div></div></div>';
        $rows = [];
        arsort($f['missing']);
        foreach ($f['missing'] as $attr => $n) {
            $rows[] = ['<code>' . esc_html($attr) . '</code>', esc_html($n)];
        }
        $h  .= AISRM_UI::table([__('Missing attribute', 'ai-seo-rank-manager'), __('Products', 'ai-seo-rank-manager')], $rows, __('All checked products have the core attributes.', 'ai-seo-rank-manager'));
        return $h . '<p class="aisrm-muted">' . esc_html__('GTIN is read from WooCommerce\'s GTIN/EAN field (9.2+) or common GTIN plugin fields; brand from a brand taxonomy. Found values are also added to WooCommerce\'s Product structured data.', 'ai-seo-rank-manager') . '</p>';
    }

    public static function p_woo_ga4($a) {
        if ($n = self::need_ga4()) {
            return $n;
        }
        $r = AISRM_Woo::ga4_ecommerce(28);
        if (is_wp_error($r)) {
            return AISRM_UI::error_state($r->get_error_message(), __('E-commerce events (view_item, purchase with items) must be sent to GA4.', 'ai-seo-rank-manager'));
        }
        $h = self::head(__('E-commerce performance (GA4)', 'ai-seo-rank-manager'), sprintf('%s – %s', $r['period'][0], $r['period'][1]));
        if (!empty($r['organic']['error'])) {
            $h .= AISRM_UI::error_state($r['organic']['error']);
        } else {
            $row = $r['organic']['rows'][0] ?? [0, 0, 0];
            $h  .= '<p>' . wp_kses_post(sprintf(/* translators: 1: revenue, 2: number of purchases, 3: number of sessions. */ __('Organic search: <b>%1$s</b> revenue from <b>%2$s</b> purchases in <b>%3$s</b> sessions.', 'ai-seo-rank-manager'), esc_html(number_format_i18n((float) $row[0], 2)), esc_html(number_format_i18n((float) $row[1])), esc_html(number_format_i18n((float) $row[2])))) . '</p>';
        }
        $rows = [];
        foreach ($r['items']['rows'] as $it) {
            $rows[] = [esc_html($it[0]), AISRM_UI::num($it[1], 2), AISRM_UI::num($it[2]), AISRM_UI::num($it[3])];
        }
        return $h . AISRM_UI::table([__('Product', 'ai-seo-rank-manager'), __('Revenue', 'ai-seo-rank-manager'), __('Purchased', 'ai-seo-rank-manager'), __('Viewed', 'ai-seo-rank-manager')], $rows, __('No e-commerce item data in GA4.', 'ai-seo-rank-manager'))
            . '<p class="aisrm-muted">' . esc_html__('GA4 cannot split item-level revenue by session channel, so per-product revenue covers all channels; organic revenue is shown as a total above.', 'ai-seo-rank-manager') . '</p>';
    }

    /* ---------------------------------------------------------------- Changes, log, report */

    public static function p_changes($a) {
        $status = sanitize_key($a['status'] ?? 'pending');
        $rows   = AISRM_Changes::visible(AISRM_Changes::query($status, 100));
        $fields = AISRM_Changes::fields();
        $out    = [];
        foreach ($rows as $c) {
            $is_long = in_array($c->field, ['post_content', 'term:description', '_aisrm_schema'], true);
            $before  = (string) $c->before_value;
            $after   = (string) $c->after_value;
            $preview = $is_long ? self::diff_preview($before, $after) : '<div class="aisrm-before">' . esc_html($before !== '' ? $before : '∅') . '</div><div class="aisrm-after">' . esc_html($after !== '' ? $after : '∅') . '</div>';
            $actions = '';
            if ($c->status === 'pending') {
                $actions = AISRM_UI::button(__('Approve & apply', 'ai-seo-rank-manager'), 'change_op', ['id' => (int) $c->id, 'op' => 'apply'], 'button-small aisrm-primary-btn') . AISRM_UI::button(__('Reject', 'ai-seo-rank-manager'), 'change_op', ['id' => (int) $c->id, 'op' => 'reject'], 'button-small');
            } elseif ($c->status === 'applied') {
                $actions = AISRM_UI::button(__('Roll back', 'ai-seo-rank-manager'), 'change_op', ['id' => (int) $c->id, 'op' => 'rollback'], 'button-small', __('Restore the previous value?', 'ai-seo-rank-manager'));
            }
            $who   = get_userdata((int) $c->created_by);
            $out[] = [
                '<strong>' . ($c->object_type === 'post' ? AISRM_UI::link_post((int) $c->object_id, AISRM_Changes::object_label($c)) : esc_html(AISRM_Changes::object_label($c))) . '</strong><small>' . esc_html(($fields[$c->field][2] ?? $c->field) . ' · ' . $c->source) . '</small>' . ($c->note ? '<small>' . esc_html($c->note) . '</small>' : ''),
                $preview,
                AISRM_UI::badge(strtoupper(str_replace('_', ' ', $c->status)), ['pending' => 'amber', 'applied' => 'green', 'rolled_back' => 'blue', 'rejected' => 'red', 'superseded' => 'blue'][$c->status] ?? 'blue'),
                '<small>' . esc_html(wp_date(get_option('date_format') . ' H:i', strtotime($c->created_at . ' UTC'))) . '</small><small>' . esc_html($who ? $who->display_name : __('system', 'ai-seo-rank-manager')) . '</small>',
                '<div class="aisrm-btn-group">' . $actions . '</div>',
            ];
        }
        $bulk = $status === 'pending' && $rows ? AISRM_UI::button(__('Approve all pending', 'ai-seo-rank-manager'), 'change_bulk', [], 'aisrm-primary-btn', __('Apply all pending changes? Each one can still be rolled back.', 'ai-seo-rank-manager')) : '';
        return self::head(__('Changes', 'ai-seo-rank-manager'), __('Before (red) and after (green). Conflicts are detected if a field was edited elsewhere in the meantime.', 'ai-seo-rank-manager'), $bulk)
            . AISRM_UI::table([__('Item', 'ai-seo-rank-manager'), __('Before → after', 'ai-seo-rank-manager'), __('Status', 'ai-seo-rank-manager'), __('Created', 'ai-seo-rank-manager'), ''], $out, __('Nothing here.', 'ai-seo-rank-manager'));
    }

    /** Compact diff for long values: shows only the changed region. */
    public static function diff_preview($a, $b) {
        $la = strlen($a);
        $lb = strlen($b);
        $p  = 0;
        while ($p < $la && $p < $lb && $a[$p] === $b[$p]) {
            $p++;
        }
        $s = 0;
        while ($s < $la - $p && $s < $lb - $p && $a[$la - 1 - $s] === $b[$lb - 1 - $s]) {
            $s++;
        }
        $start = max(0, $p - 80);
        $ctx   = static function ($str, $from, $to) {
            return mb_strcut($str, $from, max(0, $to - $from));
        };
        return '<div class="aisrm-before"><small>…</small>' . esc_html($ctx($a, $start, $la - $s + 80)) . '<small>…</small></div><div class="aisrm-after"><small>…</small>' . esc_html($ctx($b, $start, $lb - $s + 80)) . '<small>…</small></div>';
    }

    public static function p_log($a) {
        $rows = [];
        foreach (AISRM_Log::recent(200) as $l) {
            $u      = get_userdata((int) $l->user_id);
            $rows[] = ['<small>' . esc_html(wp_date('Y-m-d H:i', strtotime($l->created_at . ' UTC'))) . '</small>', esc_html($l->channel), esc_html($l->action), $l->status === 'ok' ? AISRM_UI::badge('OK', 'green') : AISRM_UI::badge('ERROR', 'red'), '<small>' . esc_html(mb_substr((string) $l->message, 0, 300)) . '</small>', $l->cost > 0 ? '$' . esc_html(number_format_i18n((float) $l->cost, 4)) : ($l->tokens_in ? '<small>' . esc_html($l->tokens_in . '/' . $l->tokens_out . ' tok') . '</small>' : ''), esc_html($u ? $u->user_login : 'system')];
        }
        $ai  = AISRM_Log::month_cost('ai');
        $dfs = AISRM_Log::month_cost('dataforseo');
        $unp = AISRM_Log::month_unpriced('ai');
        return self::head(__('Activity & API log', 'ai-seo-rank-manager'), sprintf(/* translators: 1: OpenAI cost in USD, 2: note about unpriced calls, 3: DataForSEO cost in USD. */ __('This month: OpenAI $%1$s%2$s · DataForSEO $%3$s', 'ai-seo-rank-manager'), number_format_i18n($ai, 4), $unp ? sprintf(__(' (+%d calls with unknown price)', 'ai-seo-rank-manager'), $unp) : '', number_format_i18n($dfs, 4)))
            . AISRM_UI::table([__('Time', 'ai-seo-rank-manager'), __('Channel', 'ai-seo-rank-manager'), __('Action', 'ai-seo-rank-manager'), '', __('Details', 'ai-seo-rank-manager'), __('Cost', 'ai-seo-rank-manager'), __('User', 'ai-seo-rank-manager')], $rows);
    }

    public static function p_report($a) {
        return AISRM_Reports::render_html(AISRM_Reports::data((int) ($a['days'] ?? 28)));
    }

    public static function p_connection_tests($a) {
        $rows = [];
        $rows[] = [AISRM_AI::provider_label(), AISRM_AI::is_configured() ? AISRM_UI::badge(AISRM_AI::provider() === 'wordpress' ? __('CONFIGURED', 'ai-seo-rank-manager') : __('KEY SAVED', 'ai-seo-rank-manager'), 'green') : AISRM_UI::badge(__('MISSING', 'ai-seo-rank-manager'), 'amber'), AISRM_AI::is_configured() ? AISRM_UI::button(__('Test', 'ai-seo-rank-manager'), 'test_connection', ['service' => 'openai'], 'button-small') : ''];
        $rows[] = ['Google', AISRM_Google::is_connected() ? AISRM_UI::badge(__('CONNECTED', 'ai-seo-rank-manager'), 'green') : AISRM_UI::badge(__('NOT CONNECTED', 'ai-seo-rank-manager'), 'amber'), AISRM_Google::is_connected() ? AISRM_UI::button(__('Test', 'ai-seo-rank-manager'), 'test_connection', ['service' => 'google'], 'button-small') : ''];
        $rows[] = ['DataForSEO', AISRM_DataForSEO::is_configured() ? AISRM_UI::badge(__('CONFIGURED', 'ai-seo-rank-manager'), 'green') : AISRM_UI::badge(__('MISSING', 'ai-seo-rank-manager'), 'amber'), AISRM_DataForSEO::is_configured() ? AISRM_UI::button(__('Test', 'ai-seo-rank-manager'), 'test_connection', ['service' => 'dataforseo'], 'button-small') : ''];
        $rows[] = ['Rank Math', defined('RANK_MATH_VERSION') ? AISRM_UI::badge(RANK_MATH_VERSION, 'green') : AISRM_UI::badge(__('NOT ACTIVE', 'ai-seo-rank-manager'), 'amber'), ''];
        $rows[] = ['WooCommerce', AISRM_Woo::active() ? AISRM_UI::badge(__('ACTIVE', 'ai-seo-rank-manager'), 'green') : AISRM_UI::badge(__('NOT ACTIVE', 'ai-seo-rank-manager'), 'blue'), ''];
        $rows[] = [__('Background jobs', 'ai-seo-rank-manager'), AISRM_UI::badge(AISRM_Jobs::uses_action_scheduler() ? 'ACTION SCHEDULER' : 'WP-CRON', 'blue'), ''];
        return '<h3 class="aisrm-h3">' . esc_html__('Connections', 'ai-seo-rank-manager') . '</h3>' . AISRM_UI::table([__('Service', 'ai-seo-rank-manager'), __('State', 'ai-seo-rank-manager'), ''], $rows);
    }
}
