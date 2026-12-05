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
            return AISRM_UI::error_state(__('Unknown panel.', 'serplio'));
        }
        if (!current_user_can($reg[$name]) && !current_user_can(AISRM_CAP)) {
            return AISRM_UI::error_state(__('Permission denied.', 'serplio'));
        }
        return call_user_func([__CLASS__, 'p_' . $name], $args);
    }

    private static function head($title, $sub = '', $right = '') {
        return '<div class="aisrm-card-head"><div><h2>' . esc_html($title) . '</h2>' . ($sub ? '<p>' . esc_html($sub) . '</p>' : '') . '</div>' . $right . '</div>';
    }

    private static function need_gsc() {
        if (!AISRM_Google::is_connected()) {
            return AISRM_UI::empty_state(__('Google Search Console is not connected', 'serplio'), __('Connect your Google account to see real clicks, impressions, positions and queries.', 'serplio'), current_user_can(AISRM_CAP) ? admin_url('admin.php?page=aisrm-settings&tab=google') : '', __('Connect Google', 'serplio'));
        }
        if (!AISRM_Settings::get('gsc_site')) {
            return AISRM_UI::empty_state(__('No Search Console property selected', 'serplio'), __('Choose the property for this site in Settings → Google.', 'serplio'), current_user_can(AISRM_CAP) ? admin_url('admin.php?page=aisrm-settings&tab=google') : '', __('Open settings', 'serplio'));
        }
        return '';
    }

    private static function need_ga4() {
        if (!AISRM_Google::is_connected() || !AISRM_Settings::get('ga4_property')) {
            return AISRM_UI::empty_state(__('GA4 is not connected', 'serplio'), __('Connect Google and choose a GA4 property to see traffic, sources and key events.', 'serplio'), current_user_can(AISRM_CAP) ? admin_url('admin.php?page=aisrm-settings&tab=google') : '', __('Connect GA4', 'serplio'));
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
                $h .= $card(__('ORGANIC CLICKS (28 DAYS)', 'serplio'), '–', '<span class="aisrm-error">' . esc_html((is_wp_error($c) ? $c : $p)->get_error_message()) . '</span>');
            } else {
                $h .= $card(__('ORGANIC CLICKS (28 DAYS)', 'serplio'), AISRM_UI::num($c['clicks']), AISRM_UI::delta($c['clicks'], $p['clicks']) . '<span class="aisrm-muted">' . esc_html__('vs previous 28 days · Search Console', 'serplio') . '</span>');
                $h .= $card(__('AVG. POSITION', 'serplio'), $c['position'] === null ? '–' : AISRM_UI::num($c['position'], 1), ($c['position'] === null ? '' : AISRM_UI::delta($c['position'], $p['position'], true, false)) . '<span class="aisrm-muted">' . esc_html(sprintf(/* translators: %s: number of impressions. */ __('%s impressions', 'serplio'), number_format_i18n($c['impressions']))) . '</span>');
            }
        } else {
            $h .= $card(__('ORGANIC CLICKS', 'serplio'), '–', '<span class="aisrm-pill pill-amber">' . esc_html__('Search Console not connected', 'serplio') . '</span>');
        }
        if (AISRM_Google::is_connected() && AISRM_Settings::get('ga4_property')) {
            $end    = gmdate('Y-m-d', strtotime('-1 day', current_time('timestamp')));
            $start  = gmdate('Y-m-d', strtotime('-28 days', current_time('timestamp')));
            $pend   = gmdate('Y-m-d', strtotime('-29 days', current_time('timestamp')));
            $pstart = gmdate('Y-m-d', strtotime('-56 days', current_time('timestamp')));
            $c      = AISRM_Google::ga4_report([], ['sessions', 'keyEvents'], $start, $end, 1, AISRM_Google::organic_filter());
            $p      = AISRM_Google::ga4_report([], ['sessions', 'keyEvents'], $pstart, $pend, 1, AISRM_Google::organic_filter());
            if (is_wp_error($c) || is_wp_error($p)) {
                $h .= $card(__('ORGANIC SESSIONS (GA4)', 'serplio'), '–', '<span class="aisrm-error">' . esc_html((is_wp_error($c) ? $c : $p)->get_error_message()) . '</span>');
            } else {
                $cs = (int) ($c['rows'][0][0] ?? 0);
                $ps = (int) ($p['rows'][0][0] ?? 0);
                $ck = (int) ($c['rows'][0][1] ?? 0);
                $h .= $card(__('ORGANIC SESSIONS (GA4)', 'serplio'), AISRM_UI::num($cs), AISRM_UI::delta($cs, $ps) . '<span class="aisrm-muted">' . esc_html(sprintf(/* translators: %s: number of key events. */ __('%s key events', 'serplio'), number_format_i18n($ck))) . '</span>');
            }
        } else {
            $h .= $card(__('ORGANIC SESSIONS', 'serplio'), '–', '<span class="aisrm-pill pill-amber">' . esc_html__('GA4 not connected', 'serplio') . '</span>');
        }
        $h .= $card(
            __('SEO METADATA SCORE', 'serplio'),
            esc_html($m['score']) . '<small>/100</small>',
            '<span class="aisrm-muted">' . esc_html__('Title, description and focus keyword coverage (not a Google score)', 'serplio') . '</span>',
            '<div class="aisrm-progress"><span style="width:' . esc_attr($m['score']) . '%"></span></div>'
        );
        $h .= $card(
            __('NEEDS ATTENTION', 'serplio'),
            esc_html($m['needs_attention']) . '<small>/' . esc_html($m['total']) . '</small>',
            '<span class="aisrm-pill pill-amber">' . esc_html__('Items missing SEO title or description', 'serplio') . '</span>'
        );
        return $h . '</div>';
    }

    public static function p_dash_status($a) {
        $counts = AISRM_Changes::counts();
        $h      = self::head(__('Workspace status', 'serplio'), __('Connections, queue and alerts', 'serplio'));
        $row    = static function ($ok, $label, $sub, $link = '') {
            $inner = '<span class="aisrm-status-indicator ' . ($ok ? 'is-ready' : '') . '"></span><span><b>' . esc_html($label) . '</b><small>' . esc_html($sub) . '</small></span>';
            return $link ? '<a class="aisrm-action" href="' . esc_url($link) . '">' . $inner . '<em>→</em></a>' : '<div class="aisrm-action">' . $inner . '</div>';
        };
        $set = current_user_can(AISRM_CAP);
        $h  .= $row(AISRM_Google::is_connected() && AISRM_Settings::get('gsc_site'), 'Google Search Console', AISRM_Settings::get('gsc_site') ?: __('Not connected', 'serplio'), $set ? admin_url('admin.php?page=aisrm-settings&tab=google') : '');
        $h  .= $row(AISRM_Google::is_connected() && AISRM_Settings::get('ga4_property'), 'Google Analytics 4', AISRM_Settings::get('ga4_property') ?: __('Not connected', 'serplio'), $set ? admin_url('admin.php?page=aisrm-settings&tab=google') : '');
        $h  .= $row(AISRM_DataForSEO::is_configured(), 'DataForSEO', AISRM_DataForSEO::is_configured() ? sprintf(/* translators: %s: amount in US dollars. */ __('$%s spent this month', 'serplio'), number_format_i18n(AISRM_Log::month_cost('dataforseo'), 2)) : __('Not configured', 'serplio'), $set ? admin_url('admin.php?page=aisrm-settings&tab=dataforseo') : '');
        $h  .= $row(AISRM_AI::is_configured(), AISRM_AI::provider_label(), AISRM_AI::provider() === 'wordpress' ? __('Provider configured in WordPress', 'serplio') : (AISRM_AI::is_configured() ? sprintf(/* translators: %s: amount in US dollars. */ __('$%s spent this month', 'serplio'), number_format_i18n(AISRM_Log::month_cost('ai'), 2)) : __('API key missing', 'serplio')), $set ? admin_url('admin.php?page=aisrm-settings&tab=ai') : '');
        if (AISRM_Roles::can_manage()) {
            $h .= $row(empty($counts['pending']), __('Approval queue', 'serplio'), sprintf(/* translators: %d: number of changes. */ __('%d change(s) waiting', 'serplio'), $counts['pending'] ?? 0), admin_url('admin.php?page=aisrm-changes'));
        }
        $st = AISRM_Crawler::state();
        $sum = !empty($st['run']) ? get_option('aisrm_crawl_summary_' . $st['run']) : null;
        $h  .= $row(is_array($sum) && $sum['by_level']['error'] === 0, __('Technical health', 'serplio'), is_array($sum) ? sprintf(/* translators: 1: health score, 2: number of errors. */ __('Crawl health %1$d/100 · %2$d errors', 'serplio'), $sum['health'], $sum['by_level']['error']) : __('No crawl yet', 'serplio'), AISRM_Roles::can_manage() ? admin_url('admin.php?page=aisrm-technical') : '');
        $last = get_option('aisrm_alerts_last');
        if (is_array($last) && $last['items']) {
            $h .= '<div class="aisrm-insight"><span class="aisrm-insight-icon">!</span><div><strong>' . esc_html__('Latest alerts', 'serplio') . '</strong><p>' . esc_html(implode(' · ', array_slice($last['items'], 0, 3))) . '</p></div></div>';
        }
        return $h;
    }

    public static function p_metadata_coverage($a) {
        $m      = self::metrics();
        $labels = ['post' => __('Posts', 'serplio'), 'page' => __('Pages', 'serplio'), 'product' => __('Products', 'serplio')];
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
            $rrows[] = ['<strong>' . esc_html(get_the_title($p)) . '</strong><small>' . esc_html((string) wp_parse_url(get_permalink($p), PHP_URL_PATH)) . '</small>', esc_html(ucfirst($p->post_type)), '<span class="aisrm-status-chip ' . ($has ? 'good' : 'attention') . '"><i></i>' . esc_html($has ? __('Metadata set', 'serplio') : __('Needs review', 'serplio')) . '</span>', esc_html(get_the_modified_date('', $p)), AISRM_Roles::can_manage() ? '<a href="' . esc_url(admin_url('admin.php?page=aisrm-content&post_id=' . $p->ID)) . '">' . esc_html__('Review →', 'serplio') . '</a>' : ''];
        }
        return self::head(__('Rank Math metadata coverage', 'serplio'), __('Counted per published item. "Needs attention" = items missing an SEO title or meta description.', 'serplio'))
            . AISRM_UI::table([__('Type', 'serplio'), __('SEO title', 'serplio'), __('Meta description', 'serplio'), __('Focus keyword', 'serplio'), __('Needs attention', 'serplio')], $rows)
            . '<h3 class="aisrm-h3">' . esc_html__('Recently updated content', 'serplio') . '</h3>'
            . AISRM_UI::table([__('Content', 'serplio'), __('Type', 'serplio'), 'Rank Math', __('Updated', 'serplio'), ''], $rrows, __('No published content found.', 'serplio'));
    }

    /* ---------------------------------------------------------------- Search Console */

    public static function p_gsc_trend($a) {
        if ($n = self::need_gsc()) {
            return self::head(__('Organic search trend', 'serplio')) . $n;
        }
        $days = min(480, max(7, (int) ($a['days'] ?? 90)));
        list($s, $e) = AISRM_Google::range($days);
        $rows = AISRM_Google::gsc_query(['date'], $s, $e, $days + 5);
        if (is_wp_error($rows)) {
            return self::head(__('Organic search trend', 'serplio')) . AISRM_UI::error_state($rows->get_error_message());
        }
        $clicks = [];
        $impr   = [];
        foreach ($rows as $r) {
            $clicks[$r['keys'][0]] = (int) $r['clicks'];
            $impr[$r['keys'][0]]   = (int) $r['impressions'];
        }
        return self::head(__('Organic search trend', 'serplio'), sprintf(/* translators: 1: start date, 2: end date. */ __('Daily clicks, %1$s – %2$s (Search Console)', 'serplio'), $s, $e))
            . AISRM_UI::line_chart([__('Clicks', 'serplio') => $clicks]);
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
        $h .= $card(__('CLICKS', 'serplio'), AISRM_UI::num($c['clicks']), AISRM_UI::delta($c['clicks'], $p['clicks']));
        $h .= $card(__('IMPRESSIONS', 'serplio'), AISRM_UI::num($c['impressions']), AISRM_UI::delta($c['impressions'], $p['impressions']));
        $h .= $card(__('CTR', 'serplio'), AISRM_UI::num($c['ctr'] * 100, 2) . '%', AISRM_UI::delta($c['ctr'], $p['ctr']));
        $h .= $card(__('AVG. POSITION', 'serplio'), $c['position'] === null ? '–' : AISRM_UI::num($c['position'], 1), $c['position'] === null ? '' : AISRM_UI::delta($c['position'], $p['position'], true, false));
        $h .= '</div><p class="aisrm-muted">' . esc_html(sprintf(/* translators: 1: start date, 2: end date, 3: previous start date, 4: previous end date. */ __('%1$s – %2$s compared with %3$s – %4$s. Search Console data is 2–3 days behind.', 'serplio'), $s1, $e1, $s0, $e0)) . '</p>';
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
            $h .= '<section class="aisrm-card">' . self::head(__('Clicks: current vs previous period', 'serplio')) . AISRM_UI::line_chart([__('Current', 'serplio') => $cur, __('Previous', 'serplio') => $prev]) . '</section>';
        }
        return $h;
    }

    public static function p_gsc_table($a) {
        $dim   = ($a['dim'] ?? 'query') === 'page' ? 'page' : 'query';
        $title = $dim === 'page' ? __('Top pages', 'serplio') : __('Top queries', 'serplio');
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
        return self::head($title, sprintf(/* translators: %d: number of rows. */ __('%d rows · sorted by clicks', 'serplio'), count($rows))) . AISRM_UI::table([$dim === 'page' ? __('Page', 'serplio') : __('Query', 'serplio'), __('Clicks', 'serplio'), __('Impr.', 'serplio'), 'CTR', __('Position', 'serplio')], $out, __('Search Console returned no rows for this period.', 'serplio'));
    }

    public static function p_gsc_decay($a) {
        $title = __('Content decay – pages losing clicks', 'serplio');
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
                $r['post_id'] && AISRM_Roles::can_manage() ? '<a href="' . esc_url(admin_url('admin.php?page=aisrm-content&post_id=' . $r['post_id'])) . '">' . esc_html__('Optimise →', 'serplio') . '</a>' : '',
            ];
        }
        return self::head($title, sprintf(/* translators: 1: start date, 2: end date. */ __('Drop ≥ 25%% vs previous period, pages with ≥ 10 clicks before. %1$s – %2$s.', 'serplio'), $d['period'][0], $d['period'][1]))
            . AISRM_UI::table([__('Page', 'serplio'), __('Clicks', 'serplio'), __('Impressions', 'serplio'), __('Position', 'serplio'), __('Last updated', 'serplio'), ''], $rows, __('No significant drops found. 🎉', 'serplio'));
    }

    public static function p_decay_short($a) {
        $h = '<h2>' . esc_html__('Pages losing traffic', 'serplio') . '</h2>';
        if ($n = self::need_gsc()) {
            return $h . $n;
        }
        $d = AISRM_Content::decay(28);
        if (is_wp_error($d)) {
            return $h . AISRM_UI::error_state($d->get_error_message());
        }
        if (!$d['rows']) {
            return $h . '<p class="aisrm-muted">' . esc_html__('No significant click drops in the last 28 days.', 'serplio') . '</p>';
        }
        foreach (array_slice($d['rows'], 0, 8) as $r) {
            $h .= '<div class="aisrm-check"><span>' . AISRM_UI::delta($r['clicks'], $r['clicks_prev']) . '</span><div><b>' . esc_html((string) wp_parse_url($r['key'], PHP_URL_PATH)) . '</b><small>' . esc_html(sprintf(/* translators: 1: previous clicks, 2: current clicks. */ __('%1$d → %2$d clicks', 'serplio'), $r['clicks_prev'], $r['clicks'])) . ($r['post_id'] ? ' · <a href="' . esc_url(admin_url('admin.php?page=aisrm-content&post_id=' . $r['post_id'])) . '">' . esc_html__('optimise', 'serplio') . '</a>' : '') . '</small></div></div>';
        }
        return $h;
    }

    public static function p_gsc_opportunities($a) {
        $title = __('Striking-distance opportunities', 'serplio');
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
            $out[] = [esc_html($r['keys'][0]), AISRM_UI::ext_link($r['keys'][1], (string) wp_parse_url($r['keys'][1], PHP_URL_PATH)), AISRM_UI::num($r['impressions']), AISRM_UI::num($r['clicks']), AISRM_UI::num($r['ctr'] * 100, 1) . '%', AISRM_UI::num($r['position'], 1), $pid && AISRM_Roles::can_manage() ? '<a href="' . esc_url(admin_url('admin.php?page=aisrm-content&post_id=' . $pid)) . '">' . esc_html__('Optimise →', 'serplio') . '</a>' : ''];
        }
        return self::head($title, __('Queries ranking 4–20 with ≥ 50 impressions: small improvements here bring the fastest gains.', 'serplio'))
            . AISRM_UI::table([__('Query', 'serplio'), __('Page', 'serplio'), __('Impr.', 'serplio'), __('Clicks', 'serplio'), 'CTR', __('Position', 'serplio'), ''], $out, __('No striking-distance queries in this period.', 'serplio'));
    }

    public static function p_gsc_sitemaps($a) {
        $title = __('Sitemaps in Search Console', 'serplio');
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
            $rows[] = [AISRM_UI::ext_link($m['path']), esc_html($m['lastDownloaded'] ?? '–'), esc_html($sub), esc_html((int) ($m['errors'] ?? 0)), esc_html((int) ($m['warnings'] ?? 0)), !empty($m['isPending']) ? AISRM_UI::badge(__('PENDING', 'serplio'), 'amber') : AISRM_UI::badge('OK', 'green')];
        }
        return self::head($title) . AISRM_UI::table([__('Sitemap', 'serplio'), __('Last read', 'serplio'), __('Submitted URLs', 'serplio'), __('Errors', 'serplio'), __('Warnings', 'serplio'), ''], $rows, __('No sitemaps submitted in Search Console.', 'serplio'));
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
        return self::head(__('Automatic index monitoring', 'serplio'), __('Your top Search Console pages are inspected in rotation (5 per day) when alerts are enabled.', 'serplio'))
            . AISRM_UI::table(['URL', __('Verdict', 'serplio'), __('Coverage', 'serplio'), __('Checked', 'serplio')], $out, __('No checks yet.', 'serplio'));
    }

    /* ---------------------------------------------------------------- GA4 */

    public static function p_ga4_overview($a) {
        if ($n = self::need_ga4()) {
            return $n;
        }
        $o = AISRM_Google::ga4_overview((int) ($a['days'] ?? 28));
        if (is_wp_error($o)) {
            return AISRM_UI::error_state($o->get_error_message(), __('Check that the Google Analytics Data API is enabled and the account has access to the property.', 'serplio'));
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
        $h  = self::head(__('Traffic by channel', 'serplio'), sprintf(/* translators: 1: start date, 2: end date. */ __('%1$s – %2$s vs previous period (GA4)', 'serplio'), $o['period'][0], $o['period'][1]));
        $h .= AISRM_UI::table([__('Channel', 'serplio'), __('Sessions', 'serplio'), __('Users', 'serplio'), __('Engagement rate', 'serplio'), __('Key events', 'serplio')], $rows, __('No sessions recorded.', 'serplio'));
        if (!is_wp_error($o['trend'])) {
            $t = [];
            foreach ($o['trend']['rows'] as $r) {
                $t[substr($r[0], 0, 4) . '-' . substr($r[0], 4, 2) . '-' . substr($r[0], 6, 2)] = (int) $r[1];
            }
            $h .= '<h3 class="aisrm-h3">' . esc_html__('Organic sessions per day', 'serplio') . '</h3>' . AISRM_UI::line_chart([__('Organic sessions', 'serplio') => $t]);
        }
        if (!is_wp_error($o['landing'])) {
            $lr = [];
            foreach ($o['landing']['rows'] as $r) {
                $lr[] = [esc_html($r[0]), AISRM_UI::num($r[1]), AISRM_UI::num($r[2]), AISRM_UI::num($r[3])];
            }
            $h .= '<h3 class="aisrm-h3">' . esc_html__('Organic landing pages', 'serplio') . '</h3>' . AISRM_UI::table([__('Landing page', 'serplio'), __('Sessions', 'serplio'), __('Engaged', 'serplio'), __('Key events', 'serplio')], $lr);
        }
        $h .= '<div class="aisrm-grid aisrm-two">';
        if (!is_wp_error($o['sources'])) {
            $sr = [];
            foreach ($o['sources']['rows'] as $r) {
                $sr[] = [esc_html($r[0] . ' / ' . $r[1]), AISRM_UI::num($r[2]), AISRM_UI::num($r[3])];
            }
            $h .= '<div><h3 class="aisrm-h3">' . esc_html__('Sources / medium', 'serplio') . '</h3>' . AISRM_UI::table([__('Source / medium', 'serplio'), __('Sessions', 'serplio'), __('Key events', 'serplio')], $sr) . '</div>';
        }
        if (!is_wp_error($o['events'])) {
            $er = [];
            foreach ($o['events']['rows'] as $r) {
                if ($r[1] > 0) {
                    $er[] = [esc_html($r[0]), AISRM_UI::num($r[1])];
                }
            }
            $h .= '<div><h3 class="aisrm-h3">' . esc_html__('Key events (conversions)', 'serplio') . '</h3>' . AISRM_UI::table([__('Event', 'serplio'), __('Count', 'serplio')], $er, __('No key events are marked in GA4 (Admin → Events → Mark as key event).', 'serplio')) . '</div>';
        }
        return $h . '</div>';
    }

    public static function p_history($a) {
        $gsc = AISRM_Reports::snapshots('gsc');
        $ga4 = AISRM_Reports::snapshots('ga4');
        $h   = self::head(__('Long-term history', 'serplio'), __('Daily snapshots stored by this plugin (kept beyond Search Console\'s 16-month limit).', 'serplio'));
        if (!$gsc && !$ga4) {
            return $h . AISRM_UI::empty_state(__('No snapshots yet', 'serplio'), __('Snapshots are recorded once a day after Google is connected.', 'serplio'));
        }
        $series = [];
        if ($gsc) {
            $series[__('GSC clicks', 'serplio')] = array_map(static function ($d) { return (int) ($d['clicks'] ?? 0); }, $gsc);
        }
        if ($ga4) {
            $series[__('GA4 organic sessions', 'serplio')] = array_map(static function ($d) { return (int) ($d['sessions'] ?? 0); }, $ga4);
        }
        return $h . AISRM_UI::line_chart($series);
    }

    /* ---------------------------------------------------------------- Keywords */

    public static function p_kw_tracked($a) {
        $kws = AISRM_Keywords::all();
        $err = get_option('aisrm_rank_last_error');
        $right = '<div class="aisrm-btn-group">' . AISRM_UI::button(__('Update volume & difficulty', 'serplio'), 'kw_metrics', [], '', __('This makes a paid DataForSEO request. Continue?', 'serplio')) . ' ' . AISRM_UI::button(__('Check positions now', 'serplio'), 'kw_check', [], 'aisrm-primary-btn', __('This makes one paid SERP request per keyword. Continue?', 'serplio')) . '</div>';
        $h = self::head(__('Tracked keywords', 'serplio'), sprintf(/* translators: %d: number of keywords. */ __('%d keywords', 'serplio'), count($kws)), $right);
        if ($err) {
            $h .= AISRM_UI::notice(__('Last rank check stopped: ', 'serplio') . $err, 'error');
        }
        if (AISRM_Jobs::is_queued('aisrm_job_ranks')) {
            $h .= AISRM_UI::notice(__('Rank check is running in the background…', 'serplio'));
        }
        $rows = [];
        foreach ($kws as $k) {
            $hist = AISRM_Keywords::history((int) $k->id, 30);
            $vals = array_map(static function ($x) { return $x->position === null ? 101 : (int) $x->position; }, $hist);
            $pos  = $k->last_checked === null ? '<span class="aisrm-muted">' . esc_html__('not checked', 'serplio') . '</span>' : ($k->last_position === null ? '<span class="aisrm-muted">&gt;100</span>' : '<strong>' . esc_html($k->last_position) . '</strong>');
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
                AISRM_UI::button('×', 'kw_remove', ['id' => (int) $k->id], 'button-small', __('Stop tracking this keyword? History is kept.', 'serplio')),
            ];
        }
        return $h . AISRM_UI::table([__('Keyword', 'serplio'), __('Position', 'serplio'), __('History', 'serplio'), __('Volume', 'serplio'), 'KD', __('Intent', 'serplio'), __('Checked', 'serplio'), ''], $rows, __('No keywords tracked yet. Add one above.', 'serplio'));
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
                $row[] = AISRM_UI::button(__('Track', 'serplio'), 'kw_add', ['keyword' => $k['keyword']], 'button-small');
            }
            $rows[] = $row;
        }
        return $rows;
    }

    public static function p_kw_ranked($a) {
        $target = AISRM_Settings::clean_domain($a['target'] ?? '') ?: AISRM_Settings::site_domain();
        $r      = AISRM_DataForSEO::ranked_keywords($target, 200);
        $title  = sprintf(/* translators: %s: domain name. */ __('Keywords %s ranks for', 'serplio'), $target);
        if (is_wp_error($r)) {
            return self::head($title) . AISRM_UI::error_state($r->get_error_message());
        }
        $rows = self::kw_rows($r['items'], true, static function ($k) {
            return '<strong>' . esc_html($k['position'] ?? '–') . '</strong><small>' . esc_html((string) wp_parse_url($k['url'], PHP_URL_PATH)) . '</small>';
        });
        $m = $r['metrics'];
        $sub = sprintf(/* translators: 1: number of keywords, 2: estimated traffic, 3: keywords in top 3, 4: keywords in top 10. */ __('%1$d keywords in DataForSEO index · estimated traffic %2$s · top 3: %3$d · top 10: %4$d (weekly-updated estimate, not GSC data)', 'serplio'), $r['total'], number_format_i18n((float) ($m['etv'] ?? 0)), (int) ($m['pos_1'] ?? 0) + (int) ($m['pos_2_3'] ?? 0), (int) ($m['pos_1'] ?? 0) + (int) ($m['pos_2_3'] ?? 0) + (int) ($m['pos_4_10'] ?? 0));
        return self::head($title, $sub) . AISRM_UI::table([__('Keyword', 'serplio'), __('Volume', 'serplio'), 'KD', __('Intent', 'serplio'), 'CPC', __('Trend', 'serplio'), __('Position / URL', 'serplio'), ''], $rows, __('DataForSEO has no ranking data for this domain yet.', 'serplio'));
    }

    public static function p_kw_competitors($a) {
        $title = __('Organic competitors', 'serplio');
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
        return self::head($title, __('Domains competing for the same keywords (DataForSEO Labs).', 'serplio')) . AISRM_UI::table([__('Domain', 'serplio'), __('Shared keywords', 'serplio'), __('Avg. position', 'serplio'), __('Total keywords', 'serplio'), __('Est. traffic', 'serplio')], $rows, __('No competitors found – the domain may be too new or small for the index.', 'serplio'));
    }

    public static function p_backlinks($a) {
        $target = AISRM_Settings::clean_domain($a['target'] ?? '') ?: AISRM_Settings::site_domain();
        $title  = sprintf(/* translators: %s: domain name. */ __('Backlinks – %s', 'serplio'), $target);
        $s      = AISRM_DataForSEO::backlinks_summary($target);
        if (is_wp_error($s)) {
            return self::head($title) . AISRM_UI::error_state($s->get_error_message(), __('The Backlinks API requires a separate DataForSEO subscription.', 'serplio'));
        }
        $card = static function ($label, $v) {
            return '<div class="aisrm-card aisrm-stat-card"><div class="aisrm-stat-label">' . esc_html($label) . '</div><div class="aisrm-stat-number">' . $v . '</div></div>';
        };
        $h  = self::head($title, __('Live backlink index (DataForSEO). Rank on a 0–100 scale.', 'serplio'));
        $h .= '<div class="aisrm-grid aisrm-stats">' . $card(__('DOMAIN RANK', 'serplio'), AISRM_UI::num($s['rank'] ?? null)) . $card(__('BACKLINKS', 'serplio'), AISRM_UI::num($s['backlinks'] ?? null)) . $card(__('REFERRING DOMAINS', 'serplio'), AISRM_UI::num($s['referring_domains'] ?? null)) . $card(__('BROKEN BACKLINKS', 'serplio'), AISRM_UI::num($s['broken_backlinks'] ?? null)) . '</div>';
        $list = AISRM_DataForSEO::backlinks_list($target, 100);
        if (is_wp_error($list)) {
            return $h . AISRM_UI::error_state($list->get_error_message());
        }
        $rows = [];
        foreach ($list as $b) {
            $rows[] = [AISRM_UI::ext_link($b['from'], $b['domain']), esc_html($b['anchor'] ?: '–'), esc_html((string) wp_parse_url($b['to'], PHP_URL_PATH)), $b['dofollow'] ? AISRM_UI::badge('DOFOLLOW', 'green') : AISRM_UI::badge('NOFOLLOW', 'blue'), AISRM_UI::num($b['rank']), $b['is_broken'] ? AISRM_UI::badge(__('BROKEN TARGET', 'serplio'), 'red') : '', esc_html(substr((string) $b['first_seen'], 0, 10))];
        }
        return $h . '<h3 class="aisrm-h3">' . esc_html__('Top referring domains (one link per domain)', 'serplio') . '</h3>' . AISRM_UI::table([__('From', 'serplio'), __('Anchor', 'serplio'), __('To', 'serplio'), __('Type', 'serplio'), __('Rank', 'serplio'), '', __('First seen', 'serplio')], $rows, __('No backlinks found.', 'serplio'));
    }

    /* ---------------------------------------------------------------- Technical */

    public static function p_tech_crawl($a) {
        $st  = AISRM_Crawler::state();
        $run = $st['run'] ?? '';
        $h   = self::head(__('Site crawl', 'serplio'), sprintf(/* translators: %d: maximum number of URLs. */ __('Crawls up to %d URLs of your site plus outgoing links. Runs in the background.', 'serplio'), AISRM_Settings::get('crawl_limit')), AISRM_UI::button(__('Start new crawl', 'serplio'), 'crawl_start', [], 'aisrm-primary-btn', __('Start a new crawl now?', 'serplio')));
        if (!$run) {
            return $h . AISRM_UI::empty_state(__('No crawl yet', 'serplio'), __('Start the first crawl to find broken links, redirect chains, canonical and indexability problems.', 'serplio'));
        }
        if (($st['status'] ?? '') === 'running') {
            $done  = (int) ($st['done'] ?? 0);
            $total = $done + (int) ($st['queued'] ?? 0) + (int) ($st['working'] ?? 0);
            $pct   = $total ? round($done / $total * 100) : 0;
            return $h . '<div class="aisrm-crawl-progress" data-running="1"><div class="aisrm-progress"><span style="width:' . esc_attr($pct) . '%"></span></div><p>' . esc_html(sprintf(/* translators: 1: URLs checked, 2: total URLs. */ __('Crawling… %1$d of %2$d URLs checked. You can leave this page – the crawl continues in the background.', 'serplio'), $done, $total)) . '</p></div>';
        }
        $s = get_option('aisrm_crawl_summary_' . $run);
        if (!is_array($s)) {
            return $h . AISRM_UI::error_state(__('Crawl summary missing.', 'serplio'));
        }
        $card = static function ($label, $v, $cls = '') {
            return '<div class="aisrm-card aisrm-stat-card ' . esc_attr($cls) . '"><div class="aisrm-stat-label">' . esc_html($label) . '</div><div class="aisrm-stat-number">' . $v . '</div></div>';
        };
        $h .= '<p class="aisrm-muted">' . esc_html(sprintf(/* translators: %s: date and time. */ __('Last crawl finished %s.', 'serplio'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $st['finished']))) . '</p>';
        $h .= '<div class="aisrm-grid aisrm-stats">' . $card(__('CRAWL HEALTH', 'serplio'), esc_html($s['health']) . '<small>/100</small>') . $card(__('PAGES', 'serplio'), esc_html($s['pages'])) . $card(__('ERRORS', 'serplio'), esc_html($s['by_level']['error'])) . $card(__('WARNINGS', 'serplio'), esc_html($s['by_level']['warning'])) . '</div>';
        $labels = [
            'not_found' => __('404 / 410 pages', 'serplio'), 'server_error' => __('5xx server errors', 'serplio'), 'broken_internal_links' => __('Pages linking to broken URLs', 'serplio'),
            'external_broken' => __('Broken external links', 'serplio'), 'redirect_chain' => __('Redirect chains', 'serplio'), 'redirect_loop' => __('Redirect loops', 'serplio'), 'redirect' => __('Internal URLs that redirect', 'serplio'),
            'missing_title' => __('Missing title', 'serplio'), 'duplicate_title' => __('Duplicate titles', 'serplio'), 'missing_description' => __('Missing meta description', 'serplio'), 'duplicate_description' => __('Duplicate descriptions', 'serplio'),
            'missing_h1' => __('Missing H1', 'serplio'), 'multiple_h1' => __('Multiple H1', 'serplio'), 'canonicalised' => __('Canonical to another URL', 'serplio'), 'missing_canonical' => __('Missing canonical', 'serplio'),
            'noindex' => __('noindex pages', 'serplio'), 'orphan' => __('Orphan pages', 'serplio'), 'not_in_sitemap' => __('Indexable but not in sitemap', 'serplio'), 'bad_sitemap_entry' => __('Non-indexable URLs in sitemap', 'serplio'),
            'thin_content' => __('Thin content', 'serplio'), 'slow' => __('Slow responses', 'serplio'), 'img_alt' => __('Images without ALT', 'serplio'), 'mixed_content' => __('Mixed content', 'serplio'), 'unreachable' => __('Unreachable', 'serplio'), 'external_unreachable' => __('Unreachable external links', 'serplio'), 'long_title' => __('Long titles', 'serplio'), 'short_title' => __('Short titles', 'serplio'), 'long_description' => __('Long descriptions', 'serplio'), 'client_error' => __('Other 4xx', 'serplio'),
        ];
        arsort($s['by_code']);
        $rows = [];
        foreach ($s['by_code'] as $code => $n) {
            $rows[] = ['<a href="' . esc_url(admin_url('admin.php?page=aisrm-technical&tab=issues&code=' . $code)) . '">' . esc_html($labels[$code] ?? $code) . '</a>', esc_html($n)];
        }
        return $h . AISRM_UI::table([__('Issue', 'serplio'), __('URLs', 'serplio')], $rows, __('No issues found.', 'serplio'));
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
            $rows[] = [AISRM_UI::ext_link($r->url, (string) wp_parse_url($r->url, PHP_URL_PATH) ?: $r->url) . $chain_html . ((int) $r->depth === 255 ? '<small>' . esc_html__('external link', 'serplio') . '</small>' : ''), esc_html($r->status_code ?: '–'), $msgs];
        }
        return self::head($code ? sprintf(/* translators: %s: issue name. */ __('Issues: %s', 'serplio'), $code) : __('All issues', 'serplio'), $code ? '' : __('Latest crawl', 'serplio'), $code ? '<a class="button" href="' . esc_url(admin_url('admin.php?page=aisrm-technical&tab=issues')) . '">' . esc_html__('Show all', 'serplio') . '</a>' : '')
            . AISRM_UI::table(['URL', 'HTTP', __('Issues', 'serplio')], $rows, __('No issues (or no crawl yet).', 'serplio'));
    }

    public static function p_tech_robots($a) {
        $r = AISRM_Crawler::robots_check();
        $h = self::head('robots.txt', AISRM_Crawler::robots_url());
        foreach ($r['warnings'] ?? [] as $w) {
            $h .= AISRM_UI::notice($w, 'error');
        }
        if (!$r['ok']) {
            $h .= AISRM_UI::error_state($r['msg'] ?? sprintf(/* translators: %d: HTTP status code. */ __('robots.txt returned HTTP %d', 'serplio'), $r['code'] ?? 0));
        } else {
            $h .= '<pre class="aisrm-pre">' . esc_html($r['body']) . '</pre>';
        }
        $maps = AISRM_Crawler::sitemap_urls(5000);
        $h   .= '<h3 class="aisrm-h3">' . esc_html__('XML sitemap', 'serplio') . '</h3>';
        $h   .= $maps ? '<p>' . esc_html(sprintf(/* translators: %d: number of URLs. */ __('%d URLs found in the sitemap index.', 'serplio'), count($maps))) . '</p>' : AISRM_UI::error_state(__('No XML sitemap found. Neither Rank Math nor WordPress core sitemaps report a sitemap index, or it could not be read.', 'serplio'));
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
        $field = $f ? $cat($f['lcp'], $ms) . ' ' . $cat($f['inp'], $msi) . ' ' . $cat($f['cls'], $cl) : '<span class="aisrm-muted">' . esc_html__('No field data for this URL', 'serplio') . (isset($r['field']['origin']) ? ' · ' . esc_html__('origin:', 'serplio') . ' </span>' . $cat($r['field']['origin']['lcp'], $ms) . ' ' . $cat($r['field']['origin']['inp'], $msi) . ' ' . $cat($r['field']['origin']['cls'], $cl) : '</span>');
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
        return ($q ? AISRM_UI::notice(sprintf(/* translators: %d: number of URLs. */ __('%d URL(s) waiting to be tested in the background.', 'serplio'), count($q))) : '')
            . AISRM_UI::table(['URL', __('Field LCP · INP · CLS (p75, mobile)', 'serplio'), __('Lab score', 'serplio'), __('Top opportunities', 'serplio'), __('Tested', 'serplio')], $rows, __('No tests yet.', 'serplio'));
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
                $btns .= '<div class="aisrm-sug">' . esc_html(sprintf(/* translators: 1: source page title, 2: link anchor text. */ __('From "%1$s" with anchor "%2$s"', 'serplio'), get_the_title($s['source']), $s['anchor'])) . ' ' . AISRM_UI::button(__('Propose link', 'serplio'), 'link_propose', ['source' => $s['source'], 'target' => $s['target'], 'anchor' => $s['anchor']], 'button-small') . '</div>';
            }
            $rows[] = [AISRM_UI::link_post($id), esc_html(get_post_type($id)), $btns ?: '<span class="aisrm-muted">' . esc_html__('No natural anchor found in other posts. Set a focus keyword or link it manually.', 'serplio') . '</span>'];
        }
        return self::head(__('Orphan pages', 'serplio'), sprintf(/* translators: 1: orphan pages, 2: published items, 3: date and time. */ __('%1$d of %2$d published items have no internal links from other content. Graph built %3$s.', 'serplio'), count($orphans), count($g['ids']), human_time_diff($g['built']) . ' ' . __('ago', 'serplio')))
            . AISRM_UI::table([__('Page', 'serplio'), __('Type', 'serplio'), __('Suggested inbound links', 'serplio')], $rows, __('No orphan pages. 🎉', 'serplio'));
    }

    public static function p_clusters($a) {
        $c     = get_option('aisrm_clusters');
        $right = AISRM_UI::button(is_array($c) ? __('Rebuild with AI', 'serplio') : __('Build clusters with AI', 'serplio'), 'clusters_build', [], 'aisrm-primary-btn', __('This sends your post titles (and GSC queries) to OpenAI. Continue?', 'serplio'));
        $h     = self::head(__('Topic clusters, content gaps & publishing plan', 'serplio'), __('AI groups your content using real Search Console queries; planned keywords are verified with DataForSEO.', 'serplio'), $right);
        if (!is_array($c)) {
            return $h . AISRM_UI::empty_state(__('No clusters yet', 'serplio'), __('Build clusters to see topical authority, gaps and a publication plan.', 'serplio'));
        }
        $h .= '<p class="aisrm-muted">' . esc_html(sprintf(/* translators: 1: date and time, 2 and 3: notes about the data sources used. */ __('Built %1$s. %2$s %3$s', 'serplio'), wp_date(get_option('date_format'), $c['built']), $c['used_gsc'] ? __('Search Console queries were used.', 'serplio') : __('Search Console data was NOT available.', 'serplio'), $c['metrics_note'])) . '</p><div class="aisrm-clusters">';
        foreach ($c['clusters'] as $cl) {
            $h .= '<div class="aisrm-cluster"><h3>' . esc_html($cl['name'] ?? '') . '</h3><p>' . esc_html($cl['summary'] ?? '') . '</p>';
            if (!empty($cl['pillar_post_id']) && get_post((int) $cl['pillar_post_id'])) {
                $h .= '<p><b>' . esc_html__('Pillar:', 'serplio') . '</b> ' . AISRM_UI::link_post((int) $cl['pillar_post_id']) . '</p>';
            }
            $items = [];
            foreach ((array) ($cl['post_ids'] ?? []) as $pid) {
                if (get_post((int) $pid)) {
                    $items[] = AISRM_UI::link_post((int) $pid);
                }
            }
            $h .= '<p><small>' . implode(' · ', $items) . '</small></p>';
            if (!empty($cl['gaps'])) {
                $h .= '<p><b>' . esc_html__('Gaps:', 'serplio') . '</b> ' . esc_html(implode(', ', (array) $cl['gaps'])) . '</p>';
            }
            $h .= '</div>';
        }
        $h   .= '</div><h3 class="aisrm-h3">' . esc_html__('Publishing plan', 'serplio') . '</h3>';
        $rows = [];
        foreach ($c['plan'] as $p) {
            $rows[] = [esc_html($p['priority'] ?? ''), '<strong>' . esc_html($p['title'] ?? '') . '</strong><small>' . esc_html($p['reason'] ?? '') . '</small>', esc_html($p['target_keyword'] ?? ''), array_key_exists('volume', $p) ? AISRM_UI::num($p['volume']) : '<span class="aisrm-muted">' . esc_html__('not checked', 'serplio') . '</span>', array_key_exists('difficulty', $p) ? AISRM_UI::num($p['difficulty']) : '–', esc_html($p['intent'] ?? ''), esc_html($p['cluster'] ?? ''), AISRM_UI::button(__('Brief', 'serplio'), 'brief', ['keyword' => $p['target_keyword'] ?? ''], 'button-small aisrm-to-modal')];
        }
        return $h . AISRM_UI::table(['#', __('Article', 'serplio'), __('Keyword', 'serplio'), __('Volume', 'serplio'), 'KD', __('Intent', 'serplio'), __('Cluster', 'serplio'), ''], $rows);
    }

    public static function p_languages($a) {
        $prov = AISRM_Multilang::provider();
        $h    = self::head(__('Multilingual SEO', 'serplio'), $prov ? sprintf(/* translators: %s: multilingual plugin name. */ __('Detected: %s', 'serplio'), strtoupper($prov)) : '');
        if (!$prov) {
            return $h . AISRM_UI::empty_state(__('No multilingual plugin detected', 'serplio'), __('WPML or Polylang is required for language coverage and AI translation of SEO metadata.', 'serplio'));
        }
        $rows = [];
        foreach (AISRM_Multilang::coverage() as $code => $c) {
            $rows[] = ['<strong>' . esc_html($c['name']) . '</strong> <small>' . esc_html($code) . '</small>', esc_html($c['total']), esc_html($c['title'] . '/' . $c['total']), esc_html($c['desc'] . '/' . $c['total']), esc_html($c['keyword'] . '/' . $c['total'])];
        }
        $h .= AISRM_UI::table([__('Language', 'serplio'), __('Items', 'serplio'), __('SEO title', 'serplio'), __('Description', 'serplio'), __('Focus keyword', 'serplio')], $rows);
        $h .= '<h3 class="aisrm-h3">' . esc_html__('Translate SEO metadata to linked translations', 'serplio') . '</h3><p class="aisrm-muted">' . esc_html__('Creates pending changes for translations that are missing metadata. Nothing is applied until you approve.', 'serplio') . '</p>';
        $h .= '<form class="aisrm-ajax-form aisrm-inline-form" data-action="translate" data-target="#aisrm-tr-out"><input type="number" name="post_id" placeholder="' . esc_attr__('Source post ID', 'serplio') . '" required> <label><input type="checkbox" name="overwrite" value="1"> ' . esc_html__('Overwrite existing', 'serplio') . '</label> <button class="button button-primary aisrm-primary-btn">' . esc_html__('Translate', 'serplio') . '</button></form><div id="aisrm-tr-out"></div>';
        return $h;
    }

    /* ---------------------------------------------------------------- Images */

    public static function p_images_audit($a) {
        $filter  = sanitize_key($a['filter'] ?? '');
        $page    = max(1, (int) ($a['page'] ?? 1));
        $summary = AISRM_Images::summary();
        $audit   = AISRM_Images::audit($page, 60, $filter);
        $filters = ['' => __('All', 'serplio'), 'missing_alt' => __('Missing ALT', 'serplio'), 'heavy' => __('Heavy (>300 KB)', 'serplio'), 'oversized' => __('Oversized (>2560px)', 'serplio'), 'weak_filename' => __('Weak file name', 'serplio'), 'legacy_format' => __('JPEG/PNG → WebP candidate', 'serplio')];
        $h       = self::head(__('Image audit', 'serplio'), sprintf(/* translators: 1: number of images, 2: images without ALT text. */ __('%1$d images · %2$d without ALT text', 'serplio'), $summary['total'], $summary['missing_alt']));
        $h      .= '<div class="aisrm-subtabs">';
        foreach ($filters as $k => $l) {
            $h .= '<a class="' . ($k === $filter ? 'active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aisrm-images' . ($k ? '&filter=' . $k : ''))) . '">' . esc_html($l) . '</a>';
        }
        $h     .= '</div><div class="aisrm-image-grid">';
        $labels = ['missing_alt' => __('No ALT', 'serplio'), 'heavy' => __('Heavy', 'serplio'), 'oversized' => __('Oversized', 'serplio'), 'weak_filename' => __('Weak file name', 'serplio'), 'legacy_format' => __('Consider WebP/AVIF', 'serplio')];
        foreach ($audit['items'] as $img) {
            $badges = '';
            foreach ($img['issues'] as $i) {
                $badges .= AISRM_UI::badge($labels[$i] ?? $i, $i === 'missing_alt' ? 'red' : 'amber') . ' ';
            }
            $h .= '<article class="aisrm-image-item" id="aisrm-img-' . esc_attr($img['id']) . '"><div class="aisrm-image-thumb">' . wp_get_attachment_image($img['id'], 'medium', false, ['loading' => 'lazy']) . '</div><div class="aisrm-image-info"><strong>' . esc_html($img['file']) . '</strong><small>' . esc_html($img['width'] . '×' . $img['height']) . ' · ' . AISRM_UI::bytes($img['bytes']) . '</small><div>' . $badges . '</div>';
            $h .= '<input type="text" class="aisrm-alt-input" data-image="' . esc_attr($img['id']) . '" value="' . esc_attr($img['alt']) . '" placeholder="' . esc_attr__('ALT text', 'serplio') . '"><div class="aisrm-btn-group">';
            $h .= AISRM_UI::button(__('✦ AI ALT', 'serplio'), 'alt_generate', ['image_id' => $img['id']], 'button-small') . AISRM_UI::button(__('Save ALT', 'serplio'), 'alt_save', ['image_id' => $img['id']], 'button-small');
            if (in_array('heavy', $img['issues'], true) || in_array('oversized', $img['issues'], true)) {
                $h .= AISRM_UI::button(__('Compress', 'serplio'), 'img_compress', ['image_id' => $img['id']], 'button-small', __('Re-compress this image (quality 82, max 2560px)? The original is backed up and can be restored.', 'serplio'));
            }
            if ($img['backup']) {
                $h .= AISRM_UI::button(__('Restore original', 'serplio'), 'img_restore', ['image_id' => $img['id']], 'button-small');
            }
            $h .= '</div><div class="aisrm-img-msg"></div></div></article>';
        }
        $h .= '</div>';
        if (!$audit['items']) {
            $h .= AISRM_UI::empty_state(__('Nothing to show', 'serplio'), __('No images match this filter on this page.', 'serplio'));
        }
        $pages = (int) ceil($audit['total'] / $audit['per_page']);
        if ($pages > 1) {
            $h .= '<div class="aisrm-pager">';
            for ($i = 1; $i <= min($pages, 50); $i++) {
                $h .= '<a class="' . ($i === $page ? 'active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aisrm-images&paged=' . $i . ($filter ? '&filter=' . $filter : ''))) . '">' . esc_html($i) . '</a>';
            }
            $h .= '</div>';
        }
        return $h . '<p class="aisrm-muted">' . esc_html__('File names are only recommended – renaming files changes their URLs, so it is never done automatically.', 'serplio') . '</p>';
    }

    /* ---------------------------------------------------------------- WooCommerce */

    public static function p_woo_audit($a) {
        if (!AISRM_Woo::active()) {
            return AISRM_UI::error_state(__('WooCommerce is not active.', 'serplio'));
        }
        $r      = AISRM_Woo::audit(500);
        $labels = ['no_description' => __('No description', 'serplio'), 'thin_description' => __('Thin description', 'serplio'), 'no_short_description' => __('No short description', 'serplio'), 'no_image' => __('No image', 'serplio'), 'image_no_alt' => __('Image without ALT', 'serplio'), 'no_meta_description' => __('No meta description', 'serplio'), 'no_price' => __('No price', 'serplio'), 'out_of_stock' => __('Out of stock', 'serplio'), 'duplicate_title' => __('Duplicate name', 'serplio'), 'duplicate_description' => __('Duplicate description', 'serplio'), 'thin_category' => __('< 3 products', 'serplio')];
        $rows   = [];
        foreach ($r['products'] as $p) {
            if (!$p['issues']) {
                continue;
            }
            $b = '';
            foreach (array_unique($p['issues']) as $i) {
                $b .= AISRM_UI::badge($labels[$i] ?? $i, in_array($i, ['no_description', 'no_image', 'no_price', 'duplicate_description'], true) ? 'red' : 'amber') . ' ';
            }
            $rows[] = [AISRM_UI::link_post($p['id'], $p['name']), $b, AISRM_UI::button(__('✦ AI SEO + short description', 'serplio'), 'woo_ai_product', ['product_id' => $p['id']], 'button-small')];
        }
        $crow = [];
        foreach ($r['categories'] as $c) {
            $b = '';
            foreach ($c['issues'] as $i) {
                $b .= AISRM_UI::badge($labels[$i] ?? $i, 'amber') . ' ';
            }
            $crow[] = ['<a href="' . esc_url(get_edit_term_link($c['id'], 'product_cat')) . '">' . esc_html($c['name']) . '</a>', esc_html($c['count']), $b, AISRM_UI::button(__('✦ AI category SEO', 'serplio'), 'woo_ai_category', ['term_id' => $c['id']], 'button-small')];
        }
        return self::head(__('Store audit', 'serplio'), sprintf(/* translators: %d: number of products. */ __('%d products checked. AI results become pending changes for approval.', 'serplio'), $r['checked']))
            . AISRM_UI::table([__('Product', 'serplio'), __('Issues', 'serplio'), ''], $rows, __('No product issues found.', 'serplio'))
            . '<h3 class="aisrm-h3">' . esc_html__('Categories', 'serplio') . '</h3>'
            . AISRM_UI::table([__('Category', 'serplio'), __('Products', 'serplio'), __('Issues', 'serplio'), ''], $crow, __('No category issues found.', 'serplio'));
    }

    public static function p_woo_feed($a) {
        if (!AISRM_Woo::active()) {
            return AISRM_UI::error_state(__('WooCommerce is not active.', 'serplio'));
        }
        $r   = AISRM_Woo::audit(1000);
        $f   = $r['feed'];
        $pct = $f['total'] ? round($f['complete'] / $f['total'] * 100) : 0;
        $h   = self::head(__('Google Merchant Center feed readiness', 'serplio'), __('Local check of product attributes Google requires or strongly recommends. This does not read your Merchant Center account.', 'serplio'));
        $h  .= '<div class="aisrm-grid aisrm-stats"><div class="aisrm-card aisrm-stat-card"><div class="aisrm-stat-label">' . esc_html__('COMPLETE PRODUCTS', 'serplio') . '</div><div class="aisrm-stat-number">' . esc_html($f['complete']) . '<small>/' . esc_html($f['total']) . '</small></div><div class="aisrm-progress"><span style="width:' . esc_attr($pct) . '%"></span></div></div></div>';
        $rows = [];
        arsort($f['missing']);
        foreach ($f['missing'] as $attr => $n) {
            $rows[] = ['<code>' . esc_html($attr) . '</code>', esc_html($n)];
        }
        $h  .= AISRM_UI::table([__('Missing attribute', 'serplio'), __('Products', 'serplio')], $rows, __('All checked products have the core attributes.', 'serplio'));
        return $h . '<p class="aisrm-muted">' . esc_html__('GTIN is read from WooCommerce\'s GTIN/EAN field (9.2+) or common GTIN plugin fields; brand from a brand taxonomy. Found values are also added to WooCommerce\'s Product structured data.', 'serplio') . '</p>';
    }

    public static function p_woo_ga4($a) {
        if ($n = self::need_ga4()) {
            return $n;
        }
        $r = AISRM_Woo::ga4_ecommerce(28);
        if (is_wp_error($r)) {
            return AISRM_UI::error_state($r->get_error_message(), __('E-commerce events (view_item, purchase with items) must be sent to GA4.', 'serplio'));
        }
        $h = self::head(__('E-commerce performance (GA4)', 'serplio'), sprintf('%s – %s', $r['period'][0], $r['period'][1]));
        if (!empty($r['organic']['error'])) {
            $h .= AISRM_UI::error_state($r['organic']['error']);
        } else {
            $row = $r['organic']['rows'][0] ?? [0, 0, 0];
            $h  .= '<p>' . wp_kses_post(sprintf(/* translators: 1: revenue, 2: number of purchases, 3: number of sessions. */ __('Organic search: <b>%1$s</b> revenue from <b>%2$s</b> purchases in <b>%3$s</b> sessions.', 'serplio'), esc_html(number_format_i18n((float) $row[0], 2)), esc_html(number_format_i18n((float) $row[1])), esc_html(number_format_i18n((float) $row[2])))) . '</p>';
        }
        $rows = [];
        foreach ($r['items']['rows'] as $it) {
            $rows[] = [esc_html($it[0]), AISRM_UI::num($it[1], 2), AISRM_UI::num($it[2]), AISRM_UI::num($it[3])];
        }
        return $h . AISRM_UI::table([__('Product', 'serplio'), __('Revenue', 'serplio'), __('Purchased', 'serplio'), __('Viewed', 'serplio')], $rows, __('No e-commerce item data in GA4.', 'serplio'))
            . '<p class="aisrm-muted">' . esc_html__('GA4 cannot split item-level revenue by session channel, so per-product revenue covers all channels; organic revenue is shown as a total above.', 'serplio') . '</p>';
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
                $actions = AISRM_UI::button(__('Approve & apply', 'serplio'), 'change_op', ['id' => (int) $c->id, 'op' => 'apply'], 'button-small aisrm-primary-btn') . AISRM_UI::button(__('Reject', 'serplio'), 'change_op', ['id' => (int) $c->id, 'op' => 'reject'], 'button-small');
            } elseif ($c->status === 'applied') {
                $actions = AISRM_UI::button(__('Roll back', 'serplio'), 'change_op', ['id' => (int) $c->id, 'op' => 'rollback'], 'button-small', __('Restore the previous value?', 'serplio'));
            }
            $who   = get_userdata((int) $c->created_by);
            $out[] = [
                '<strong>' . ($c->object_type === 'post' ? AISRM_UI::link_post((int) $c->object_id, AISRM_Changes::object_label($c)) : esc_html(AISRM_Changes::object_label($c))) . '</strong><small>' . esc_html(($fields[$c->field][2] ?? $c->field) . ' · ' . $c->source) . '</small>' . ($c->note ? '<small>' . esc_html($c->note) . '</small>' : ''),
                $preview,
                AISRM_UI::badge(strtoupper(str_replace('_', ' ', $c->status)), ['pending' => 'amber', 'applied' => 'green', 'rolled_back' => 'blue', 'rejected' => 'red', 'superseded' => 'blue'][$c->status] ?? 'blue'),
                '<small>' . esc_html(wp_date(get_option('date_format') . ' H:i', strtotime($c->created_at . ' UTC'))) . '</small><small>' . esc_html($who ? $who->display_name : __('system', 'serplio')) . '</small>',
                '<div class="aisrm-btn-group">' . $actions . '</div>',
            ];
        }
        $bulk = $status === 'pending' && $rows ? AISRM_UI::button(__('Approve all pending', 'serplio'), 'change_bulk', [], 'aisrm-primary-btn', __('Apply all pending changes? Each one can still be rolled back.', 'serplio')) : '';
        return self::head(__('Changes', 'serplio'), __('Before (red) and after (green). Conflicts are detected if a field was edited elsewhere in the meantime.', 'serplio'), $bulk)
            . AISRM_UI::table([__('Item', 'serplio'), __('Before → after', 'serplio'), __('Status', 'serplio'), __('Created', 'serplio'), ''], $out, __('Nothing here.', 'serplio'));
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
        return self::head(__('Activity & API log', 'serplio'), sprintf(/* translators: 1: OpenAI cost in USD, 2: note about unpriced calls, 3: DataForSEO cost in USD. */ __('This month: OpenAI $%1$s%2$s · DataForSEO $%3$s', 'serplio'), number_format_i18n($ai, 4), $unp ? sprintf(__(' (+%d calls with unknown price)', 'serplio'), $unp) : '', number_format_i18n($dfs, 4)))
            . AISRM_UI::table([__('Time', 'serplio'), __('Channel', 'serplio'), __('Action', 'serplio'), '', __('Details', 'serplio'), __('Cost', 'serplio'), __('User', 'serplio')], $rows);
    }

    public static function p_report($a) {
        return AISRM_Reports::render_html(AISRM_Reports::data((int) ($a['days'] ?? 28)));
    }

    public static function p_connection_tests($a) {
        $rows = [];
        $rows[] = [AISRM_AI::provider_label(), AISRM_AI::is_configured() ? AISRM_UI::badge(AISRM_AI::provider() === 'wordpress' ? __('CONFIGURED', 'serplio') : __('KEY SAVED', 'serplio'), 'green') : AISRM_UI::badge(__('MISSING', 'serplio'), 'amber'), AISRM_AI::is_configured() ? AISRM_UI::button(__('Test', 'serplio'), 'test_connection', ['service' => 'openai'], 'button-small') : ''];
        $rows[] = ['Google', AISRM_Google::is_connected() ? AISRM_UI::badge(__('CONNECTED', 'serplio'), 'green') : AISRM_UI::badge(__('NOT CONNECTED', 'serplio'), 'amber'), AISRM_Google::is_connected() ? AISRM_UI::button(__('Test', 'serplio'), 'test_connection', ['service' => 'google'], 'button-small') : ''];
        $rows[] = ['DataForSEO', AISRM_DataForSEO::is_configured() ? AISRM_UI::badge(__('CONFIGURED', 'serplio'), 'green') : AISRM_UI::badge(__('MISSING', 'serplio'), 'amber'), AISRM_DataForSEO::is_configured() ? AISRM_UI::button(__('Test', 'serplio'), 'test_connection', ['service' => 'dataforseo'], 'button-small') : ''];
        $rows[] = ['Rank Math', defined('RANK_MATH_VERSION') ? AISRM_UI::badge(RANK_MATH_VERSION, 'green') : AISRM_UI::badge(__('NOT ACTIVE', 'serplio'), 'amber'), ''];
        $rows[] = ['WooCommerce', AISRM_Woo::active() ? AISRM_UI::badge(__('ACTIVE', 'serplio'), 'green') : AISRM_UI::badge(__('NOT ACTIVE', 'serplio'), 'blue'), ''];
        $rows[] = [__('Background jobs', 'serplio'), AISRM_UI::badge(AISRM_Jobs::uses_action_scheduler() ? 'ACTION SCHEDULER' : 'WP-CRON', 'blue'), ''];
        return '<h3 class="aisrm-h3">' . esc_html__('Connections', 'serplio') . '</h3>' . AISRM_UI::table([__('Service', 'serplio'), __('State', 'serplio'), ''], $rows);
    }
}
