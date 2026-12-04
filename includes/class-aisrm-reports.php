<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IN() placeholders are built dynamically.

/**
 * Reports: period comparison (GSC, GA4, rankings, changes, technical health), printable/PDF view,
 * scheduled e-mail and daily snapshots for long-term history (beyond GSC's 16-month window).
 * Each section states its own source and shows an explicit "not available" message on failure.
 */
final class AISRM_Reports {

    public static function data($days = 28) {
        $days = in_array((int) $days, [7, 28, 90], true) ? (int) $days : 28;
        $out  = ['days' => $days, 'generated' => time(), 'site' => home_url('/'), 'brand' => AISRM_Settings::get('brand')];

        // Search Console.
        if (AISRM_Google::is_connected() && AISRM_Settings::get('gsc_site')) {
            list($s1, $e1) = AISRM_Google::range($days);
            list($s0, $e0) = AISRM_Google::range($days, $days);
            $cur  = AISRM_Google::gsc_totals($s1, $e1);
            $prev = AISRM_Google::gsc_totals($s0, $e0);
            if (is_wp_error($cur) || is_wp_error($prev)) {
                $out['gsc'] = ['error' => is_wp_error($cur) ? $cur->get_error_message() : $prev->get_error_message()];
            } else {
                $q = AISRM_Google::gsc_compare('query', $days, 500);
                $p = AISRM_Google::gsc_compare('page', $days, 500);
                $sort = static function ($rows) {
                    usort($rows, static function ($a, $b) { return $b['clicks'] <=> $a['clicks']; });
                    return array_slice($rows, 0, 10);
                };
                $out['gsc'] = [
                    'period'   => [$s1, $e1],
                    'previous' => [$s0, $e0],
                    'cur'      => $cur,
                    'prev'     => $prev,
                    'queries'  => is_wp_error($q) ? [] : $sort($q['rows']),
                    'pages'    => is_wp_error($p) ? [] : $sort($p['rows']),
                ];
            }
        } else {
            $out['gsc'] = ['error' => 'Google Search Console is not connected.'];
        }

        // GA4 (organic).
        if (AISRM_Google::is_connected() && AISRM_Settings::get('ga4_property')) {
            $end    = gmdate('Y-m-d', strtotime('-1 day', current_time('timestamp')));
            $start  = gmdate('Y-m-d', strtotime('-' . $days . ' days', current_time('timestamp')));
            $pend   = gmdate('Y-m-d', strtotime('-' . ($days + 1) . ' days', current_time('timestamp')));
            $pstart = gmdate('Y-m-d', strtotime('-' . (2 * $days) . ' days', current_time('timestamp')));
            $m      = ['sessions', 'engagedSessions', 'keyEvents'];
            $cur    = AISRM_Google::ga4_report([], $m, $start, $end, 1, AISRM_Google::organic_filter());
            $prev   = AISRM_Google::ga4_report([], $m, $pstart, $pend, 1, AISRM_Google::organic_filter());
            if (is_wp_error($cur) || is_wp_error($prev)) {
                $out['ga4'] = ['error' => is_wp_error($cur) ? $cur->get_error_message() : $prev->get_error_message()];
            } else {
                $out['ga4'] = ['period' => [$start, $end], 'cur' => self::first_row($cur, $m), 'prev' => self::first_row($prev, $m)];
            }
        } else {
            $out['ga4'] = ['error' => 'GA4 is not connected.'];
        }

        // Rankings.
        $kws = AISRM_Keywords::all();
        if ($kws) {
            $top3 = 0; $top10 = 0; $up = 0; $down = 0; $sum = 0; $n = 0;
            foreach ($kws as $k) {
                if ($k->last_position !== null) {
                    $pos = (int) $k->last_position;
                    $sum += $pos; $n++;
                    $top3  += $pos <= 3 ? 1 : 0;
                    $top10 += $pos <= 10 ? 1 : 0;
                    if ($k->prev_position !== null) {
                        $up   += $pos < (int) $k->prev_position ? 1 : 0;
                        $down += $pos > (int) $k->prev_position ? 1 : 0;
                    }
                }
            }
            $out['ranks'] = ['tracked' => count($kws), 'ranking' => $n, 'avg' => $n ? round($sum / $n, 1) : null, 'top3' => $top3, 'top10' => $top10, 'up' => $up, 'down' => $down, 'drops' => AISRM_Keywords::drops()];
        } else {
            $out['ranks'] = ['error' => 'No tracked keywords.'];
        }

        // Changes in the period.
        global $wpdb;
        $since = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        $out['changes'] = [
            'applied'     => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i' . " WHERE status IN ('applied','rolled_back') AND applied_at >= %s", AISRM_Install::table('changes'), $since)),
            'rolled_back' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i' . " WHERE status = 'rolled_back' AND rolled_back_at >= %s", AISRM_Install::table('changes'), $since)),
            'pending'     => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i' . " WHERE status = 'pending'", AISRM_Install::table('changes'))),
        ];

        // Technical.
        $run = AISRM_Crawler::current_run();
        $sum = $run ? get_option('aisrm_crawl_summary_' . $run) : null;
        $out['tech'] = is_array($sum) ? array_merge($sum, ['run' => $run]) : ['error' => 'No completed crawl yet.'];
        return $out;
    }

    private static function first_row($r, $metrics) {
        $row = $r['rows'][0] ?? [];
        $out = [];
        foreach ($metrics as $i => $m) {
            $out[$m] = isset($row[$i]) ? $row[$i] : 0;
        }
        return $out;
    }

    public static function pct($cur, $prev) {
        if (!$prev) {
            return null;
        }
        return round(($cur - $prev) / $prev * 100, 1);
    }

    private static function delta_html($cur, $prev, $invert = false) {
        $p = self::pct($cur, $prev);
        if ($p === null) {
            return '<span style="color:#888">–</span>';
        }
        $good = $invert ? $p < 0 : $p > 0;
        $col  = $p == 0 ? '#888' : ($good ? '#16a34a' : '#dc2626');
        return '<span style="color:' . $col . '">' . ($p > 0 ? '+' : '') . esc_html(number_format_i18n($p, 1)) . '%</span>';
    }

    /** Self-contained HTML (inline styles) used for the e-mail, the print/PDF view and the admin preview. */
    public static function render_html(array $d) {
        $kpi = static function ($label, $value, $delta = '') {
            return '<td style="padding:12px;border:1px solid #e5e7eb;border-radius:8px;vertical-align:top"><div style="font-size:11px;color:#6b7280;text-transform:uppercase;letter-spacing:.5px">' . esc_html($label) . '</div><div style="font-size:22px;font-weight:700;color:#111827;margin-top:4px">' . $value . '</div><div style="font-size:12px;margin-top:2px">' . $delta . '</div></td>';
        };
        $na = static function ($msg) {
            return '<p style="color:#92400e;background:#fffbeb;border:1px solid #fde68a;padding:10px;border-radius:6px;font-size:13px">' . esc_html__('Data not available:', 'ai-seo-rank-manager') . ' ' . esc_html($msg) . '</p>';
        };
        $h = '<div style="font-family:-apple-system,Segoe UI,Arial,sans-serif;max-width:860px;margin:0 auto;color:#111827">';
        $h .= '<h1 style="font-size:22px;margin:0 0 4px">' . esc_html(sprintf(/* translators: %s: site name. */ __('SEO report – %s', 'ai-seo-rank-manager'), $d['brand'])) . '</h1>';
        $h .= '<p style="color:#6b7280;margin:0 0 18px;font-size:13px">' . esc_html(sprintf(/* translators: 1: number of days, 2: date and time. */ __('Last %1$d days compared with the previous %1$d days · generated %2$s', 'ai-seo-rank-manager'), $d['days'], wp_date(get_option('date_format') . ' ' . get_option('time_format'), $d['generated']))) . '</p>';

        $h .= '<h2 style="font-size:16px;margin:22px 0 8px">' . esc_html__('Google Search Console', 'ai-seo-rank-manager') . '</h2>';
        if (!empty($d['gsc']['error'])) {
            $h .= $na($d['gsc']['error']);
        } else {
            $c = $d['gsc']['cur'];
            $p = $d['gsc']['prev'];
            $h .= '<p style="font-size:12px;color:#6b7280">' . esc_html($d['gsc']['period'][0] . ' – ' . $d['gsc']['period'][1]) . '</p><table style="width:100%;border-spacing:8px"><tr>'
                . $kpi(__('Clicks', 'ai-seo-rank-manager'), esc_html(number_format_i18n($c['clicks'])), self::delta_html($c['clicks'], $p['clicks']))
                . $kpi(__('Impressions', 'ai-seo-rank-manager'), esc_html(number_format_i18n($c['impressions'])), self::delta_html($c['impressions'], $p['impressions']))
                . $kpi(__('CTR', 'ai-seo-rank-manager'), esc_html(number_format_i18n($c['ctr'] * 100, 2)) . '%', self::delta_html($c['ctr'], $p['ctr']))
                . $kpi(__('Avg. position', 'ai-seo-rank-manager'), $c['position'] === null ? '–' : esc_html(number_format_i18n($c['position'], 1)), $c['position'] === null ? '' : self::delta_html($c['position'], $p['position'], true))
                . '</tr></table>';
            foreach (['queries' => __('Top queries', 'ai-seo-rank-manager'), 'pages' => __('Top pages', 'ai-seo-rank-manager')] as $k => $title) {
                if (empty($d['gsc'][$k])) {
                    continue;
                }
                $h .= '<h3 style="font-size:14px;margin:14px 0 6px">' . esc_html($title) . '</h3><table style="width:100%;border-collapse:collapse;font-size:12px"><tr style="background:#f3f4f6"><th style="text-align:left;padding:6px">' . esc_html($title) . '</th><th style="padding:6px">' . esc_html__('Clicks', 'ai-seo-rank-manager') . '</th><th style="padding:6px">' . esc_html__('Change', 'ai-seo-rank-manager') . '</th><th style="padding:6px">' . esc_html__('Position', 'ai-seo-rank-manager') . '</th></tr>';
                foreach ($d['gsc'][$k] as $r) {
                    $h .= '<tr><td style="padding:6px;border-bottom:1px solid #eee;word-break:break-all">' . esc_html($r['key']) . '</td><td style="padding:6px;border-bottom:1px solid #eee;text-align:center">' . esc_html(number_format_i18n($r['clicks'])) . '</td><td style="padding:6px;border-bottom:1px solid #eee;text-align:center">' . self::delta_html($r['clicks'], $r['clicks_prev']) . '</td><td style="padding:6px;border-bottom:1px solid #eee;text-align:center">' . esc_html($r['position'] === null ? '–' : $r['position']) . '</td></tr>';
                }
                $h .= '</table>';
            }
        }

        $h .= '<h2 style="font-size:16px;margin:22px 0 8px">' . esc_html__('Google Analytics 4 – organic search', 'ai-seo-rank-manager') . '</h2>';
        if (!empty($d['ga4']['error'])) {
            $h .= $na($d['ga4']['error']);
        } else {
            $c = $d['ga4']['cur'];
            $p = $d['ga4']['prev'];
            $h .= '<table style="width:100%;border-spacing:8px"><tr>'
                . $kpi(__('Organic sessions', 'ai-seo-rank-manager'), esc_html(number_format_i18n($c['sessions'])), self::delta_html($c['sessions'], $p['sessions']))
                . $kpi(__('Engaged sessions', 'ai-seo-rank-manager'), esc_html(number_format_i18n($c['engagedSessions'])), self::delta_html($c['engagedSessions'], $p['engagedSessions']))
                . $kpi(__('Key events', 'ai-seo-rank-manager'), esc_html(number_format_i18n($c['keyEvents'])), self::delta_html($c['keyEvents'], $p['keyEvents']))
                . '</tr></table>';
        }

        $h .= '<h2 style="font-size:16px;margin:22px 0 8px">' . esc_html__('Keyword rankings (DataForSEO)', 'ai-seo-rank-manager') . '</h2>';
        if (!empty($d['ranks']['error'])) {
            $h .= $na($d['ranks']['error']);
        } else {
            $r  = $d['ranks'];
            $h .= '<table style="width:100%;border-spacing:8px"><tr>'
                . $kpi(__('Tracked', 'ai-seo-rank-manager'), esc_html($r['tracked']), esc_html(sprintf(/* translators: %d: number of keywords. */ __('%d in top 100', 'ai-seo-rank-manager'), $r['ranking'])))
                . $kpi(__('Top 3', 'ai-seo-rank-manager'), esc_html($r['top3']))
                . $kpi(__('Top 10', 'ai-seo-rank-manager'), esc_html($r['top10']))
                . $kpi(__('Moved up / down', 'ai-seo-rank-manager'), esc_html($r['up'] . ' / ' . $r['down']))
                . '</tr></table>';
            if ($r['drops']) {
                $h .= '<p style="font-size:13px"><strong>' . esc_html__('Significant drops:', 'ai-seo-rank-manager') . '</strong> ';
                $parts = [];
                foreach ($r['drops'] as $dr) {
                    $parts[] = esc_html($dr['keyword'] . ' (' . $dr['from'] . ' → ' . ($dr['to'] === null ? '>100' : $dr['to']) . ')');
                }
                $h .= implode(', ', $parts) . '</p>';
            }
        }

        $h .= '<h2 style="font-size:16px;margin:22px 0 8px">' . esc_html__('Technical health & changes', 'ai-seo-rank-manager') . '</h2>';
        if (!empty($d['tech']['error'])) {
            $h .= $na($d['tech']['error']);
        } else {
            $t  = $d['tech'];
            $h .= '<table style="width:100%;border-spacing:8px"><tr>'
                . $kpi(__('Crawl health', 'ai-seo-rank-manager'), esc_html($t['health']) . '/100')
                . $kpi(__('Pages crawled', 'ai-seo-rank-manager'), esc_html($t['pages']))
                . $kpi(__('Errors / warnings', 'ai-seo-rank-manager'), esc_html($t['by_level']['error'] . ' / ' . $t['by_level']['warning']))
                . $kpi(__('4xx / 5xx', 'ai-seo-rank-manager'), esc_html($t['status']['4xx'] . ' / ' . $t['status']['5xx']))
                . '</tr></table>';
        }
        $c  = $d['changes'];
        $h .= '<p style="font-size:13px">' . esc_html(sprintf(/* translators: 1: applied changes, 2: rolled back changes, 3: pending changes. */ __('SEO changes applied in this period: %1$d (rolled back: %2$d). Pending approval: %3$d.', 'ai-seo-rank-manager'), $c['applied'], $c['rolled_back'], $c['pending'])) . '</p>';
        $h .= '<p style="font-size:11px;color:#9ca3af;margin-top:24px">' . esc_html__('Sources: Google Search Console API, Google Analytics Data API, DataForSEO, on-site crawler. Search Console data lags 2–3 days. Missing sections were not available and are not estimated.', 'ai-seo-rank-manager') . '</p></div>';
        return $h;
    }

    public static function send_email($days = 7, $to = '') {
        $to = $to ?: (string) AISRM_Settings::get('report_email');
        if (!$to) {
            return new WP_Error('aisrm_report', 'No report e-mail address set.');
        }
        $html = self::render_html(self::data($days));
        $ok   = wp_mail(
            array_map('trim', explode(',', $to)),
            sprintf(/* translators: 1: site name, 2: number of days. */ __('[%1$s] SEO report – last %2$d days', 'ai-seo-rank-manager'), wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), $days),
            '<html><body style="background:#f9fafb;padding:20px">' . $html . '</body></html>',
            ['Content-Type: text/html; charset=UTF-8']
        );
        AISRM_Log::add('admin', 'report_emailed', $to, $ok ? 'ok' : 'error');
        return $ok ? true : new WP_Error('aisrm_mail', 'wp_mail() failed. Check the site\'s e-mail configuration (SMTP).');
    }

    /** Daily snapshots so history survives beyond the 16 months kept by Search Console. */
    public static function store_snapshots() {
        global $wpdb;
        $t = AISRM_Install::table('snapshots');
        if (AISRM_Google::is_connected() && AISRM_Settings::get('gsc_site')) {
            list($s, $e) = AISRM_Google::range(1);
            $tot = AISRM_Google::gsc_totals($s, $e);
            if (!is_wp_error($tot) && $tot['has_data']) {
                $wpdb->replace($t, ['source' => 'gsc', 'snap_date' => $e, 'data' => wp_json_encode($tot), 'created_at' => current_time('mysql', true)]);
            }
        }
        if (AISRM_Google::is_connected() && AISRM_Settings::get('ga4_property')) {
            $y = gmdate('Y-m-d', strtotime('-1 day', current_time('timestamp')));
            $r = AISRM_Google::ga4_report([], ['sessions', 'keyEvents'], $y, $y, 1, AISRM_Google::organic_filter());
            if (!is_wp_error($r)) {
                $wpdb->replace($t, ['source' => 'ga4', 'snap_date' => $y, 'data' => wp_json_encode(self::first_row($r, ['sessions', 'keyEvents'])), 'created_at' => current_time('mysql', true)]);
            }
        }
    }

    public static function snapshots($source, $days = 400) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT snap_date, data FROM %i WHERE source = %s AND snap_date >= %s ORDER BY snap_date ASC', AISRM_Install::table('snapshots'), $source, gmdate('Y-m-d', time() - $days * DAY_IN_SECONDS)));
        $out  = [];
        foreach ($rows as $r) {
            $out[$r->snap_date] = json_decode($r->data, true);
        }
        return $out;
    }
}
