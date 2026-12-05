<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin menu, page shells and settings. Pages render instantly; data-heavy panels are loaded
 * asynchronously (AJAX) so slow APIs never block the admin screen.
 */
final class AISRM_Admin {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        add_filter('admin_body_class', [__CLASS__, 'body_class']);
        add_action('admin_post_aisrm_save_settings', [__CLASS__, 'save_settings']);
        add_filter('plugin_action_links_' . plugin_basename(AISRM_FILE), [__CLASS__, 'action_links']);
    }

    public static function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=aisrm-settings')) . '">' . esc_html__('Settings', 'ai-seo-rank-manager') . '</a>');
        return $links;
    }

    public static function pages() {
        $p = [
            'aisrm-dashboard'   => [__('Dashboard', 'ai-seo-rank-manager'), AISRM_Roles::VIEW, 'page_dashboard'],
            'aisrm-performance' => [__('Search Performance', 'ai-seo-rank-manager'), AISRM_Roles::VIEW, 'page_performance'],
            'aisrm-keywords'    => [__('Keywords', 'ai-seo-rank-manager'), AISRM_Roles::MANAGE, 'page_keywords'],
            'aisrm-technical'   => [__('Technical SEO', 'ai-seo-rank-manager'), AISRM_Roles::MANAGE, 'page_technical'],
            'aisrm-content'     => [__('Content', 'ai-seo-rank-manager'), AISRM_Roles::MANAGE, 'page_content'],
            'aisrm-images'      => [__('Images', 'ai-seo-rank-manager'), AISRM_Roles::MANAGE, 'page_images'],
        ];
        if (AISRM_Woo::active()) {
            $p['aisrm-woo'] = [__('WooCommerce SEO', 'ai-seo-rank-manager'), AISRM_Roles::MANAGE, 'page_woo'];
        }
        $p['aisrm-changes']  = [__('Changes & History', 'ai-seo-rank-manager'), AISRM_Roles::MANAGE, 'page_changes'];
        $p['aisrm-reports']  = [__('Reports', 'ai-seo-rank-manager'), AISRM_Roles::VIEW, 'page_reports'];
        $p['aisrm-log']      = [__('Activity Log', 'ai-seo-rank-manager'), AISRM_CAP, 'page_log'];
        $p['aisrm-settings'] = [__('Settings', 'ai-seo-rank-manager'), AISRM_CAP, 'page_settings'];
        return $p;
    }

    public static function menu() {
        $pending = AISRM_Roles::can_manage() ? (int) (AISRM_Changes::counts()['pending'] ?? 0) : 0;
        $bubble  = $pending ? ' <span class="awaiting-mod">' . (int) $pending . '</span>' : '';
        add_menu_page(__('AI SEO Rank Manager', 'ai-seo-rank-manager'), __('AI SEO Rank Manager', 'ai-seo-rank-manager') . $bubble, AISRM_Roles::VIEW, 'aisrm-dashboard', [__CLASS__, 'page_dashboard'], 'dashicons-chart-area', 58);
        foreach (self::pages() as $slug => $p) {
            $label = $slug === 'aisrm-changes' ? $p[0] . $bubble : $p[0];
            add_submenu_page('aisrm-dashboard', $p[0], $label, $p[1], $slug, [__CLASS__, $p[2]]);
        }
    }

    /** Printable report view: hides the admin chrome via admin.css. */
    public static function body_class($classes) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch.
        if (isset($_GET['page'], $_GET['print']) && sanitize_key(wp_unslash($_GET['page'])) === 'aisrm-reports') {
            $classes .= ' aisrm-print-mode';
        }
        return $classes;
    }

    public static function assets($hook) {
        if (strpos((string) $hook, 'aisrm') === false) {
            return;
        }
        wp_enqueue_style('aisrm-admin', AISRM_URL . 'assets/admin.css', [], AISRM_VERSION);
        wp_enqueue_script('aisrm-admin', AISRM_URL . 'assets/admin.js', ['jquery'], AISRM_VERSION, true);
        wp_localize_script('aisrm-admin', 'AISRM', [
            'ajax'    => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('aisrm_nonce'),
            'strings' => [
                'working' => __('Working…', 'ai-seo-rank-manager'),
                'error'   => __('Something went wrong. Please try again.', 'ai-seo-rank-manager'),
                'saved'   => __('Saved.', 'ai-seo-rank-manager'),
                'confirm' => __('Are you sure?', 'ai-seo-rank-manager'),
            ],
        ]);
    }

    private static function guard($cap) {
        if (!current_user_can($cap) && !current_user_can(AISRM_CAP)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'ai-seo-rank-manager'), 403);
        }
    }

    private static function tab() {
        return isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
    }

    public static function header($slug, $subtitle = '', array $tabs = []) {
        $pages  = self::pages();
        $title  = $pages[$slug][0] ?? __('Dashboard', 'ai-seo-rank-manager');
        $google = AISRM_Google::is_connected();
        // The empty h1 + wp-header-end keep other plugins' admin notices above our workspace instead of inside the heading.
        echo '<div class="wrap aisrm-wrap"><h1 class="screen-reader-text">' . esc_html($title) . '</h1><hr class="wp-header-end"><div class="aisrm-topbar"><div class="aisrm-brand"><span class="aisrm-logo">✦</span><div><strong>AI SEO <span>Rank Manager</span></strong><small>SMARTSITE WORKSPACE</small></div></div><div class="aisrm-top-actions">';
        echo '<span class="aisrm-live"><i class="' . ($google ? 'is-on' : 'is-off') . '"></i>' . esc_html($google ? __('Google connected', 'ai-seo-rank-manager') : __('Google not connected', 'ai-seo-rank-manager')) . '</span>';
        echo '<span class="aisrm-live"><i class="' . (AISRM_DataForSEO::is_configured() ? 'is-on' : 'is-off') . '"></i>DataForSEO</span>';
        echo '<span class="aisrm-live"><i class="' . (AISRM_AI::is_configured() ? 'is-on' : 'is-off') . '"></i>AI</span>';
        if (current_user_can(AISRM_CAP)) {
            echo '<a href="' . esc_url(admin_url('admin.php?page=aisrm-settings')) . '" class="aisrm-icon-btn" aria-label="' . esc_attr__('Settings', 'ai-seo-rank-manager') . '">⚙</a>';
        }
        echo '</div></div>';
        echo '<div class="aisrm-heading"><div><div class="aisrm-eyebrow">SMARTSITE / ' . esc_html(strtoupper($title)) . '</div><h2 class="aisrm-title">' . esc_html($title) . '</h2><p>' . esc_html($subtitle ?: __('AI-powered search optimisation, with you in control.', 'ai-seo-rank-manager')) . '</p></div><div class="aisrm-date">' . esc_html(wp_date(get_option('date_format'))) . '</div></div>';
        echo '<nav class="aisrm-tabs">';
        foreach ($pages as $s => $p) {
            if (!current_user_can($p[1]) && !current_user_can(AISRM_CAP)) {
                continue;
            }
            echo '<a class="' . ($s === $slug ? 'active' : '') . '" href="' . esc_url(admin_url('admin.php?page=' . $s)) . '">' . esc_html($p[0]) . '</a>';
        }
        echo '</nav>';
        self::notices();
        if ($tabs) {
            $cur = self::tab() ?: array_key_first($tabs);
            echo '<div class="aisrm-subtabs">';
            foreach ($tabs as $k => $label) {
                echo '<a class="' . ($k === $cur ? 'active' : '') . '" href="' . esc_url(admin_url('admin.php?page=' . $slug . '&tab=' . $k)) . '">' . esc_html($label) . '</a>';
            }
            echo '</div>';
        }
    }

    private static function notices() {
        $n = isset($_GET['aisrm_notice']) ? sanitize_key(wp_unslash($_GET['aisrm_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!$n) {
            return;
        }
        $map = [
            'saved'                 => ['success', __('Settings saved.', 'ai-seo-rank-manager')],
            'google_ok'             => ['success', __('Google account connected. Choose your Search Console property and GA4 property below.', 'ai-seo-rank-manager')],
            'google_state'          => ['error', __('Google connection failed: the security token expired. Please try again.', 'ai-seo-rank-manager')],
            'google_denied'         => ['error', __('Google connection was cancelled or denied.', 'ai-seo-rank-manager')],
            'google_token'          => ['error', __('Google connection failed: ', 'ai-seo-rank-manager') . (string) get_transient('aisrm_g_last_error')],
            'google_not_configured' => ['error', __('Enter the Google OAuth Client ID and Client secret first.', 'ai-seo-rank-manager')],
            'secret_error'          => ['error', __('A key could not be stored securely: libsodium/OpenSSL is unavailable on this server.', 'ai-seo-rank-manager')],
        ];
        if (isset($map[$n])) {
            echo '<div class="notice notice-' . esc_attr($map[$n][0]) . '"><p>' . esc_html($map[$n][1]) . '</p></div>';
        }
    }

    public static function footer() {
        echo '<div class="aisrm-footnote">AI SEO Rank Manager <b>v' . esc_html(AISRM_VERSION) . '</b> · ' . esc_html__('Suggestions are drafts until you approve them. Data that could not be fetched is shown as unavailable, never estimated.', 'ai-seo-rank-manager') . '</div></div>';
    }

    /* ------------------------------------------------------------------ Pages */

    public static function page_dashboard() {
        self::guard(AISRM_Roles::VIEW);
        self::header('aisrm-dashboard');
        echo wp_kses(AISRM_UI::panel('dash_kpis'), AISRM_UI::allowed_html());
        echo wp_kses('<div class="aisrm-grid aisrm-main-grid"><section class="aisrm-card">' . AISRM_UI::panel('gsc_trend', ['days' => 90]) . '</section><aside class="aisrm-card">' . AISRM_UI::panel('dash_status') . '</aside></div>', AISRM_UI::allowed_html());
        echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('metadata_coverage') . '</section>', AISRM_UI::allowed_html());
        self::footer();
    }

    public static function page_performance() {
        self::guard(AISRM_Roles::VIEW);
        $tabs = ['gsc' => __('Search Console', 'ai-seo-rank-manager'), 'opportunities' => __('Opportunities', 'ai-seo-rank-manager'), 'ga4' => __('Google Analytics 4', 'ai-seo-rank-manager'), 'history' => __('Long-term history', 'ai-seo-rank-manager'), 'index' => __('Indexing & sitemaps', 'ai-seo-rank-manager')];
        self::header('aisrm-performance', __('Real data from Google Search Console and GA4.', 'ai-seo-rank-manager'), $tabs);
        $tab  = self::tab() ?: 'gsc';
        $days = isset($_GET['days']) ? absint($_GET['days']) : 28; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $days = in_array($days, [7, 28, 90], true) ? $days : 28;
        if (in_array($tab, ['gsc', 'ga4', 'opportunities'], true)) {
            echo '<div class="aisrm-period-switch">';
            foreach ([7, 28, 90] as $d) {
                echo '<a class="' . ($d === $days ? 'active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aisrm-performance&tab=' . $tab . '&days=' . $d)) . '">' . esc_html(sprintf(/* translators: %d: number of days. */ __('%d days', 'ai-seo-rank-manager'), $d)) . '</a>';
            }
            echo wp_kses(AISRM_UI::button(__('Refresh data', 'ai-seo-rank-manager'), 'cache_flush', [], 'aisrm-reload'), AISRM_UI::allowed_html());
            echo '</div>';
        }
        switch ($tab) {
            case 'ga4':
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('ga4_overview', ['days' => $days]) . '</section>', AISRM_UI::allowed_html());
                break;
            case 'opportunities':
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('gsc_opportunities', ['days' => $days]) . '</section>', AISRM_UI::allowed_html());
                break;
            case 'history':
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('history') . '</section>', AISRM_UI::allowed_html());
                break;
            case 'index':
                echo '<section class="aisrm-card"><div class="aisrm-card-head"><div><h2>' . esc_html__('URL Inspection', 'ai-seo-rank-manager') . '</h2><p>' . esc_html__('Live index status from Google (URL Inspection API, 2,000 checks/day).', 'ai-seo-rank-manager') . '</p></div></div>';
                echo '<form class="aisrm-ajax-form aisrm-inline-form" data-action="inspect_url" data-target="#aisrm-inspect-out"><input type="url" name="url" class="regular-text" placeholder="' . esc_attr(home_url('/')) . '" required> <button class="button button-primary aisrm-primary-btn">' . esc_html__('Inspect', 'ai-seo-rank-manager') . '</button></form><div id="aisrm-inspect-out"></div></section>';
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('gsc_sitemaps') . '</section>', AISRM_UI::allowed_html());
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('index_checks') . '</section>', AISRM_UI::allowed_html());
                break;
            default:
                echo wp_kses(AISRM_UI::panel('gsc_overview', ['days' => $days]), AISRM_UI::allowed_html());
                echo wp_kses('<div class="aisrm-grid aisrm-two">' . '<section class="aisrm-card">' . AISRM_UI::panel('gsc_table', ['dim' => 'query', 'days' => $days]) . '</section><section class="aisrm-card">' . AISRM_UI::panel('gsc_table', ['dim' => 'page', 'days' => $days]) . '</section></div>', AISRM_UI::allowed_html());
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('gsc_decay', ['days' => $days]) . '</section>', AISRM_UI::allowed_html());
        }
        self::footer();
    }

    public static function page_keywords() {
        self::guard(AISRM_Roles::MANAGE);
        $tabs = ['tracking' => __('Rank tracking', 'ai-seo-rank-manager'), 'research' => __('Keyword research', 'ai-seo-rank-manager'), 'ranked' => __('Ranked keywords', 'ai-seo-rank-manager'), 'competitors' => __('Competitors & gaps', 'ai-seo-rank-manager'), 'backlinks' => __('Backlinks', 'ai-seo-rank-manager')];
        self::header('aisrm-keywords', __('Keyword data from DataForSEO. API costs are logged and capped by your monthly budget.', 'ai-seo-rank-manager'), $tabs);
        if (!AISRM_DataForSEO::is_configured()) {
            echo wp_kses(AISRM_UI::empty_state(__('DataForSEO is not configured', 'ai-seo-rank-manager'), __('Keyword volume, difficulty, rankings and backlinks require a DataForSEO account (pay-as-you-go).', 'ai-seo-rank-manager'), admin_url('admin.php?page=aisrm-settings&tab=dataforseo'), __('Configure DataForSEO', 'ai-seo-rank-manager')), AISRM_UI::allowed_html());
            self::footer();
            return;
        }
        $tab = self::tab() ?: 'tracking';
        switch ($tab) {
            case 'research':
                echo '<section class="aisrm-card"><div class="aisrm-card-head"><div><h2>' . esc_html__('Keyword research', 'ai-seo-rank-manager') . '</h2><p>' . esc_html__('Ideas with search volume, difficulty, intent and 12-month trend.', 'ai-seo-rank-manager') . '</p></div></div>';
                echo '<form class="aisrm-ajax-form aisrm-inline-form" data-action="kw_research" data-target="#aisrm-kw-out"><input type="text" name="seed" class="regular-text" placeholder="' . esc_attr__('Seed keyword, e.g. web design dublin', 'ai-seo-rank-manager') . '" required> <select name="mode"><option value="ideas">' . esc_html__('Keyword ideas', 'ai-seo-rank-manager') . '</option><option value="overview">' . esc_html__('Exact keywords (comma-separated)', 'ai-seo-rank-manager') . '</option></select> <button class="button button-primary aisrm-primary-btn">' . esc_html__('Research', 'ai-seo-rank-manager') . '</button></form><div id="aisrm-kw-out"></div></section>';
                break;
            case 'ranked':
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('kw_ranked', ['target' => AISRM_Settings::site_domain()]) . '</section>', AISRM_UI::allowed_html());
                break;
            case 'competitors':
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('kw_competitors') . '</section>', AISRM_UI::allowed_html());
                echo '<section class="aisrm-card"><div class="aisrm-card-head"><div><h2>' . esc_html__('Keyword gap', 'ai-seo-rank-manager') . '</h2><p>' . esc_html__('Keywords a competitor ranks for and your site does not.', 'ai-seo-rank-manager') . '</p></div></div>';
                echo '<form class="aisrm-ajax-form aisrm-inline-form" data-action="kw_gap" data-target="#aisrm-gap-out"><input type="text" name="competitor" class="regular-text" list="aisrm-comp-list" placeholder="competitor.com" required><datalist id="aisrm-comp-list">';
                foreach (AISRM_Settings::competitors() as $c) {
                    echo '<option value="' . esc_attr($c) . '">';
                }
                echo '</datalist> <button class="button button-primary aisrm-primary-btn">' . esc_html__('Find gaps', 'ai-seo-rank-manager') . '</button></form><div id="aisrm-gap-out"></div></section>';
                break;
            case 'backlinks':
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('backlinks', ['target' => AISRM_Settings::site_domain()]) . '</section>', AISRM_UI::allowed_html());
                break;
            default:
                echo '<section class="aisrm-card"><div class="aisrm-card-head"><div><h2>' . esc_html__('Track a keyword', 'ai-seo-rank-manager') . '</h2><p>' . esc_html(sprintf(/* translators: 1: DataForSEO location code, 2: language code, 3: check frequency. */ __('Positions are checked in the live Google top 100 (location %1$d, language %2$s). Frequency: %3$s.', 'ai-seo-rank-manager'), AISRM_Settings::get('dfs_location_code'), AISRM_Settings::get('dfs_language_code'), AISRM_Settings::get('rank_frequency'))) . '</p></div></div>';
                echo '<form class="aisrm-ajax-form aisrm-inline-form" data-action="kw_add" data-reload="1"><input type="text" name="keyword" class="regular-text" placeholder="' . esc_attr__('keyword', 'ai-seo-rank-manager') . '" required> <input type="url" name="target_url" class="regular-text" placeholder="' . esc_attr__('Target URL (optional)', 'ai-seo-rank-manager') . '"> <button class="button button-primary aisrm-primary-btn">' . esc_html__('Add keyword', 'ai-seo-rank-manager') . '</button></form></section>';
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('kw_tracked') . '</section>', AISRM_UI::allowed_html());
        }
        self::footer();
    }

    public static function page_technical() {
        self::guard(AISRM_Roles::MANAGE);
        $tabs = ['crawl' => __('Site crawl', 'ai-seo-rank-manager'), 'issues' => __('All issues', 'ai-seo-rank-manager'), 'cwv' => __('Core Web Vitals', 'ai-seo-rank-manager'), 'robots' => __('robots.txt & sitemap', 'ai-seo-rank-manager')];
        self::header('aisrm-technical', __('Crawler, broken links, redirects, canonicals, indexability and performance.', 'ai-seo-rank-manager'), $tabs);
        $tab = self::tab() ?: 'crawl';
        switch ($tab) {
            case 'issues':
                $code = isset($_GET['code']) ? sanitize_key(wp_unslash($_GET['code'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('tech_issues', ['code' => $code]) . '</section>', AISRM_UI::allowed_html());
                break;
            case 'cwv':
                echo wp_kses('<section class="aisrm-card"><div class="aisrm-card-head"><div><h2>' . esc_html__('Core Web Vitals (PageSpeed Insights / CrUX)', 'ai-seo-rank-manager') . '</h2><p>' . esc_html__('Field data comes from real Chrome users (28 days) and exists only for URLs with enough traffic. Lab score comes from Lighthouse.', 'ai-seo-rank-manager') . '</p></div>' . AISRM_UI::button(__('Test 20 key pages in background', 'ai-seo-rank-manager'), 'cwv_queue', [], 'aisrm-primary-btn') . '</div>', AISRM_UI::allowed_html());
                echo wp_kses('<form class="aisrm-ajax-form aisrm-inline-form" data-action="cwv_test" data-target="#aisrm-cwv-out"><input type="url" name="url" class="regular-text" placeholder="' . esc_attr(home_url('/')) . '" required> <button class="button">' . esc_html__('Test URL now', 'ai-seo-rank-manager') . '</button></form><div id="aisrm-cwv-out"></div>' . AISRM_UI::panel('cwv_results') . '</section>', AISRM_UI::allowed_html());
                break;
            case 'robots':
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('tech_robots') . '</section>', AISRM_UI::allowed_html());
                break;
            default:
                echo wp_kses('<section class="aisrm-card" id="aisrm-crawl-card">' . AISRM_UI::panel('tech_crawl') . '</section>', AISRM_UI::allowed_html());
        }
        self::footer();
    }

    public static function page_content() {
        self::guard(AISRM_Roles::MANAGE);
        $tabs = [
            'optimizer' => __('AI optimizer', 'ai-seo-rank-manager'),
            'links'     => __('Internal links', 'ai-seo-rank-manager'),
            'clusters'  => __('Topic clusters & plan', 'ai-seo-rank-manager'),
            'brief'     => __('Article brief', 'ai-seo-rank-manager'),
            'schema'    => __('Schema', 'ai-seo-rank-manager'),
            'languages' => __('Languages', 'ai-seo-rank-manager'),
        ];
        self::header('aisrm-content', __('Content intelligence grounded in your real search data.', 'ai-seo-rank-manager'), $tabs);
        $tab      = self::tab() ?: 'optimizer';
        $selected = isset($_GET['post_id']) ? absint($_GET['post_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        switch ($tab) {
            case 'links':
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('links_orphans') . '</section>', AISRM_UI::allowed_html());
                echo '<section class="aisrm-card"><div class="aisrm-card-head"><div><h2>' . esc_html__('Link suggestions for a post', 'ai-seo-rank-manager') . '</h2><p>' . esc_html__('Anchors are phrases that already appear in the text. Each link becomes a pending change you approve.', 'ai-seo-rank-manager') . '</p></div></div>';
                self::post_select('aisrm-links-post', $selected, 'links_suggest', '#aisrm-links-out');
                echo '<div id="aisrm-links-out"></div></section>';
                break;
            case 'clusters':
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('clusters') . '</section>', AISRM_UI::allowed_html());
                break;
            case 'brief':
                echo '<section class="aisrm-card"><div class="aisrm-card-head"><div><h2>' . esc_html__('AI article brief', 'ai-seo-rank-manager') . '</h2><p>' . esc_html__('Outline based on the live Google top 10 (DataForSEO) when available.', 'ai-seo-rank-manager') . '</p></div></div><form class="aisrm-ajax-form aisrm-inline-form" data-action="brief" data-target="#aisrm-brief-out"><input type="text" name="keyword" class="regular-text" required placeholder="' . esc_attr__('Target keyword', 'ai-seo-rank-manager') . '"> <button class="button button-primary aisrm-primary-btn">' . esc_html__('Create brief', 'ai-seo-rank-manager') . '</button></form><div id="aisrm-brief-out"></div></section>';
                break;
            case 'schema':
                echo wp_kses('<section class="aisrm-card"><div class="aisrm-card-head"><div><h2>' . esc_html__('Schema intelligence', 'ai-seo-rank-manager') . '</h2><p>' . esc_html__('Generate, validate and check conflicts with Rank Math. Output is merged into the Rank Math graph and skipped for types Rank Math already outputs.', 'ai-seo-rank-manager') . '</p></div>' . AISRM_UI::badge(AISRM_Settings::get('schema_output') ? __('OUTPUT ON', 'ai-seo-rank-manager') : __('OUTPUT OFF', 'ai-seo-rank-manager'), AISRM_Settings::get('schema_output') ? 'green' : 'amber') . '</div>', AISRM_UI::allowed_html());
                self::post_select('aisrm-schema-post', $selected, 'schema_view', '#aisrm-schema-out');
                echo '<div id="aisrm-schema-out"></div></section>';
                break;
            case 'languages':
                echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('languages') . '</section>', AISRM_UI::allowed_html());
                break;
            default:
                echo '<div class="aisrm-grid aisrm-optimizer-grid"><section class="aisrm-card aisrm-editor-card"><div class="aisrm-card-head"><div><h2>' . esc_html__('AI content optimiser', 'ai-seo-rank-manager') . '</h2><p>' . esc_html__('On-page checks, real Search Console queries and AI metadata suggestions.', 'ai-seo-rank-manager') . '</p></div><span class="aisrm-pill pill-purple">AI</span></div>';
                self::post_select('aisrm-post', $selected, 'optimizer_view', '#aisrm-results');
                echo '<div id="aisrm-results" class="aisrm-results" aria-live="polite"></div></section>';
                echo wp_kses('<aside class="aisrm-card aisrm-guidance">' . AISRM_UI::panel('decay_short') . '</aside></div>', AISRM_UI::allowed_html());
        }
        self::footer();
    }

    private static function post_select($id, $selected, $action, $target) {
        $posts = get_posts(['post_type' => AISRM_Crawler::post_types(), 'post_status' => 'publish', 'numberposts' => 300, 'orderby' => 'modified', 'order' => 'DESC', 'no_found_rows' => true]);
        echo '<label class="aisrm-field-label" for="' . esc_attr($id) . '">' . esc_html__('SELECT CONTENT', 'ai-seo-rank-manager') . '</label><select id="' . esc_attr($id) . '" class="aisrm-select aisrm-post-select" data-action="' . esc_attr($action) . '" data-target="' . esc_attr($target) . '"><option value="">' . esc_html__('Choose a post or page…', 'ai-seo-rank-manager') . '</option>';
        foreach ($posts as $p) {
            echo '<option value="' . esc_attr($p->ID) . '" ' . selected($selected, $p->ID, false) . '>' . esc_html(get_the_title($p) ?: '#' . $p->ID) . ' (' . esc_html($p->post_type) . ')</option>';
        }
        echo '</select>';
    }

    public static function page_images() {
        self::guard(AISRM_Roles::MANAGE);
        self::header('aisrm-images', __('Audit every image: ALT text, weight, dimensions, file names and formats.', 'ai-seo-rank-manager'));
        $filter = isset($_GET['filter']) ? sanitize_key(wp_unslash($_GET['filter'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $paged  = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('images_audit', ['filter' => $filter, 'page' => $paged]) . '</section>', AISRM_UI::allowed_html());
        self::footer();
    }

    public static function page_woo() {
        self::guard(AISRM_Roles::MANAGE);
        $tabs = ['audit' => __('Store audit', 'ai-seo-rank-manager'), 'feed' => __('Merchant feed readiness', 'ai-seo-rank-manager'), 'ga4' => __('E-commerce analytics', 'ai-seo-rank-manager'), 'rules' => __('Stock & deletion rules', 'ai-seo-rank-manager')];
        self::header('aisrm-woo', __('SEO for products and categories.', 'ai-seo-rank-manager'), $tabs);
        $tab = self::tab() ?: 'audit';
        if ($tab === 'rules') {
            echo '<section class="aisrm-card"><p>' . esc_html(sprintf(/* translators: 1: setting for out-of-stock products, 2: setting for deleted products. */ __('Out-of-stock products: %1$s. Deleted products: %2$s.', 'ai-seo-rank-manager'), AISRM_Settings::get('woo_oos_rule') === 'noindex' ? __('noindex while out of stock', 'ai-seo-rank-manager') : __('no change', 'ai-seo-rank-manager'), AISRM_Settings::get('woo_deleted_rule') === 'redirect_category' ? __('301 redirect to the main category', 'ai-seo-rank-manager') : __('no change (404)', 'ai-seo-rank-manager'))) . '</p><a class="button" href="' . esc_url(admin_url('admin.php?page=aisrm-settings&tab=woo')) . '">' . esc_html__('Change rules', 'ai-seo-rank-manager') . '</a></section>';
        } else {
            echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('woo_' . $tab) . '</section>', AISRM_UI::allowed_html());
        }
        self::footer();
    }

    public static function page_changes() {
        self::guard(AISRM_Roles::MANAGE);
        $tabs = ['pending' => __('Pending approval', 'ai-seo-rank-manager'), 'applied' => __('Applied', 'ai-seo-rank-manager'), 'rolled_back' => __('Rolled back', 'ai-seo-rank-manager'), 'rejected' => __('Rejected', 'ai-seo-rank-manager'), 'all' => __('All', 'ai-seo-rank-manager')];
        self::header('aisrm-changes', __('Every SEO change with before/after preview, approval and one-click rollback.', 'ai-seo-rank-manager'), $tabs);
        echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('changes', ['status' => self::tab() ?: 'pending']) . '</section>', AISRM_UI::allowed_html());
        self::footer();
    }

    public static function page_reports() {
        self::guard(AISRM_Roles::VIEW);
        $days = isset($_GET['days']) ? absint($_GET['days']) : 28; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $days = in_array($days, [7, 28, 90], true) ? $days : 28;
        if (!empty($_GET['print'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            // Clean, printable report: use the browser's "Save as PDF".
            echo '<div class="aisrm-print-wrap"><p class="aisrm-noprint"><button type="button" class="button button-primary aisrm-print-btn">' . esc_html__('Print / Save as PDF', 'ai-seo-rank-manager') . '</button></p>';
            echo wp_kses(AISRM_Reports::render_html(AISRM_Reports::data($days)), AISRM_UI::allowed_html());
            echo '</div>';
            return;
        }
        self::header('aisrm-reports', __('Period comparison, PDF export and scheduled e-mail reports.', 'ai-seo-rank-manager'));
        echo '<div class="aisrm-period-switch">';
        foreach ([7, 28, 90] as $d) {
            echo '<a class="' . ($d === $days ? 'active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aisrm-reports&days=' . $d)) . '">' . esc_html(sprintf(/* translators: %d: number of days. */ __('%d days', 'ai-seo-rank-manager'), $d)) . '</a>';
        }
        echo '<a class="button" target="_blank" href="' . esc_url(admin_url('admin.php?page=aisrm-reports&print=1&days=' . $days)) . '">' . esc_html__('Open printable / PDF', 'ai-seo-rank-manager') . '</a> ';
        if (AISRM_Roles::can_manage()) {
            echo wp_kses(AISRM_UI::button(__('E-mail this report now', 'ai-seo-rank-manager'), 'report_email', ['days' => $days]), AISRM_UI::allowed_html());
        }
        echo wp_kses('</div><section class="aisrm-card aisrm-report-preview">' . AISRM_UI::panel('report', ['days' => $days]) . '</section>', AISRM_UI::allowed_html());
        self::footer();
    }

    public static function page_log() {
        self::guard(AISRM_CAP);
        self::header('aisrm-log', __('Administrator actions, API calls, errors and costs.', 'ai-seo-rank-manager'));
        echo wp_kses('<section class="aisrm-card">' . AISRM_UI::panel('log') . '</section>', AISRM_UI::allowed_html());
        self::footer();
    }

    /* ------------------------------------------------------------------ Settings */

    public static function page_settings() {
        self::guard(AISRM_CAP);
        $tabs = ['general' => __('General', 'ai-seo-rank-manager'), 'ai' => __('AI', 'ai-seo-rank-manager'), 'google' => __('Google', 'ai-seo-rank-manager'), 'dataforseo' => 'DataForSEO', 'automation' => __('Automation & alerts', 'ai-seo-rank-manager')];
        if (AISRM_Woo::active()) {
            $tabs['woo'] = 'WooCommerce';
        }
        $tabs['advanced'] = __('Advanced', 'ai-seo-rank-manager');
        self::header('aisrm-settings', __('Connections, models, budgets and automation.', 'ai-seo-rank-manager'), $tabs);
        $tab = self::tab() ?: 'general';
        $s   = AISRM_Settings::all();
        echo '<section class="aisrm-card aisrm-settings-card"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('aisrm_save_settings');
        echo '<input type="hidden" name="action" value="aisrm_save_settings"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
        $checkboxes = [];
        $f = static function ($name, $label, $html, $help = '') {
            echo wp_kses('<div class="aisrm-form-row"><label for="aisrm-' . esc_attr($name) . '">' . esc_html($label) . '</label>' . $html . ($help ? '<small>' . esc_html($help) . '</small>' : '') . '</div>', AISRM_UI::allowed_html());
        };
        $text = static function ($name, $value, $type = 'text', $ph = '') {
            return '<input id="aisrm-' . esc_attr($name) . '" type="' . esc_attr($type) . '" name="s[' . esc_attr($name) . ']" value="' . esc_attr($value) . '" placeholder="' . esc_attr($ph) . '"' . ($type === 'number' ? ' step="any" min="0"' : '') . '>';
        };
        $secret = static function ($name, $ph = '') {
            $state = AISRM_Settings::secret_state($name);
            $hint  = $state === 'set' ? __('Saved (hidden). Leave unchanged to keep it.', 'ai-seo-rank-manager') : ($state === 'unreadable' ? __('Stored key can no longer be decrypted (salts changed). Enter it again.', 'ai-seo-rank-manager') : '');
            return '<input id="aisrm-' . esc_attr($name) . '" type="password" autocomplete="new-password" name="secret[' . esc_attr($name) . ']" value="' . ($state === 'set' ? esc_attr(AISRM_Settings::MASK) : '') . '" placeholder="' . esc_attr($ph) . '"><label class="aisrm-check-inline"><input type="checkbox" name="secret_clear[' . esc_attr($name) . ']" value="1"> ' . esc_html__('Remove', 'ai-seo-rank-manager') . '</label>' . ($hint ? '<small>' . esc_html($hint) . '</small>' : '');
        };
        $select = static function ($name, $value, array $opts) {
            $h = '<select id="aisrm-' . esc_attr($name) . '" name="s[' . esc_attr($name) . ']">';
            foreach ($opts as $k => $l) {
                $h .= '<option value="' . esc_attr($k) . '" ' . selected((string) $value, (string) $k, false) . '>' . esc_html($l) . '</option>';
            }
            return $h . '</select>';
        };
        $check = static function ($name, $value, $label) use (&$checkboxes) {
            $checkboxes[] = $name;
            return '<label class="aisrm-check-inline"><input type="checkbox" name="s[' . esc_attr($name) . ']" value="1" ' . checked((int) $value, 1, false) . '> ' . esc_html($label) . '</label>';
        };

        switch ($tab) {
            case 'ai':
                $f('ai_provider', __('AI provider', 'ai-seo-rank-manager'), $select('ai_provider', $s['ai_provider'], [
                    'auto'      => __('Automatic: WordPress AI Client if a provider is set up, otherwise OpenAI', 'ai-seo-rank-manager'),
                    'wordpress' => __('WordPress AI Client only (Settings → AI in WordPress 7.0+)', 'ai-seo-rank-manager'),
                    'openai'    => __('OpenAI API key below', 'ai-seo-rank-manager'),
                ]), AISRM_AI::core_available() ? __('WordPress AI Client: a provider is configured on this site.', 'ai-seo-rank-manager') : __('WordPress AI Client: not available (WordPress 7.0+ with a configured AI provider is required).', 'ai-seo-rank-manager'));
                $f('openai_key', __('OpenAI API key', 'ai-seo-rank-manager'), $secret('openai_key', 'sk-…'), __('Stored encrypted. Content you analyse is sent to OpenAI.', 'ai-seo-rank-manager'));
                $models = '<datalist id="aisrm-models"><option value="gpt-6-luna"><option value="gpt-6.2-sol"><option value="gpt-6.2-astra"></datalist>';
                $f('model_default', __('Default model', 'ai-seo-rank-manager'), str_replace('<input ', '<input list="aisrm-models" ', $text('model_default', $s['model_default'])) . $models, __('gpt-4o / gpt-4o-mini / gpt-4.1-mini are shut down by OpenAI on 14 Jan 2027 – use a current model.', 'ai-seo-rank-manager'));
                foreach (['meta' => __('Model for SEO titles & descriptions', 'ai-seo-rank-manager'), 'alt' => __('Model for image ALT', 'ai-seo-rank-manager'), 'content' => __('Model for clusters, briefs, schema, products', 'ai-seo-rank-manager'), 'translation' => __('Model for translations', 'ai-seo-rank-manager')] as $k => $label) {
                    $f('model_' . $k, $label, str_replace('<input ', '<input list="aisrm-models" ', $text('model_' . $k, $s['model_' . $k], 'text', __('(default model)', 'ai-seo-rank-manager'))));
                }
                $f('ai_prices', __('Model prices (USD per 1M tokens)', 'ai-seo-rank-manager'), '<textarea id="aisrm-ai_prices" name="s[ai_prices]" rows="4">' . esc_textarea($s['ai_prices']) . '</textarea>', __('One per line: model,input,output. Costs of models without a price are shown as unknown and the budget cannot cap them.', 'ai-seo-rank-manager'));
                $f('ai_budget', __('Monthly AI budget (USD, 0 = no limit)', 'ai-seo-rank-manager'), $text('ai_budget', $s['ai_budget'], 'number'));
                $f('language', __('Output language', 'ai-seo-rank-manager'), $select('language', $s['language'], array_combine($l = ['English', 'Polish', 'Irish English', 'German', 'French', 'Spanish', 'Italian', 'Dutch', 'Portuguese', 'Czech', 'Ukrainian'], $l)));
                break;
            case 'google':
                $f('google_client_id', __('OAuth Client ID', 'ai-seo-rank-manager'), $text('google_client_id', $s['google_client_id'], 'text', '….apps.googleusercontent.com'));
                $f('google_client_secret', __('OAuth Client secret', 'ai-seo-rank-manager'), $secret('google_client_secret'));
                echo '<div class="aisrm-note"><b>' . esc_html__('Google Cloud setup', 'ai-seo-rank-manager') . '</b><ol><li>' . esc_html__('Create a project at console.cloud.google.com and enable: Google Search Console API, Google Analytics Data API, Google Analytics Admin API.', 'ai-seo-rank-manager') . '</li><li>' . esc_html__('OAuth consent screen: add your Google account as a test user (or publish the app).', 'ai-seo-rank-manager') . '</li><li>' . esc_html__('Credentials → Create OAuth client ID → Web application. Authorised redirect URI:', 'ai-seo-rank-manager') . ' <code>' . esc_html(AISRM_Google::redirect_uri()) . '</code></li></ol></div>';
                if (AISRM_Google::is_configured()) {
                    if (AISRM_Google::is_connected()) {
                        echo wp_kses('<p>' . AISRM_UI::badge(__('CONNECTED', 'ai-seo-rank-manager'), 'green') . ' ' . AISRM_UI::button(__('Disconnect Google', 'ai-seo-rank-manager'), 'google_disconnect', [], '', __('Disconnect and revoke access?', 'ai-seo-rank-manager')) . '</p>', AISRM_UI::allowed_html());
                        $sites = AISRM_Google::gsc_sites();
                        if (is_wp_error($sites)) {
                            echo wp_kses(AISRM_UI::error_state($sites->get_error_message()), AISRM_UI::allowed_html());
                        } else {
                            $f('gsc_site', __('Search Console property', 'ai-seo-rank-manager'), $select('gsc_site', $s['gsc_site'], ['' => '—'] + array_combine($sites, $sites)));
                        }
                        $props = AISRM_Google::ga4_properties();
                        if (is_wp_error($props)) {
                            echo wp_kses(AISRM_UI::error_state($props->get_error_message(), __('Enable the Google Analytics Admin API in Google Cloud.', 'ai-seo-rank-manager')), AISRM_UI::allowed_html());
                        } else {
                            $f('ga4_property', __('GA4 property', 'ai-seo-rank-manager'), $select('ga4_property', $s['ga4_property'], ['' => '—'] + $props));
                        }
                    } else {
                        echo '<p><a class="button button-primary aisrm-primary-btn" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=aisrm_google_connect'), 'aisrm_google_connect')) . '">' . esc_html__('Connect Google account', 'ai-seo-rank-manager') . '</a></p>';
                    }
                }
                $f('psi_key', __('PageSpeed Insights API key (optional)', 'ai-seo-rank-manager'), $secret('psi_key'), __('Without a key Google applies a low shared quota.', 'ai-seo-rank-manager'));
                break;
            case 'dataforseo':
                $f('dfs_login', __('API login', 'ai-seo-rank-manager'), $secret('dfs_login', 'you@example.com'));
                $f('dfs_password', __('API password', 'ai-seo-rank-manager'), $secret('dfs_password'), __('Found in the DataForSEO dashboard → API Access (not your account password).', 'ai-seo-rank-manager'));
                $f('dfs_location_code', __('Location code', 'ai-seo-rank-manager'), $text('dfs_location_code', $s['dfs_location_code'], 'number'), __('e.g. 2372 Ireland, 2616 Poland, 2826 United Kingdom, 2840 United States.', 'ai-seo-rank-manager'));
                $f('dfs_language_code', __('Language code', 'ai-seo-rank-manager'), $text('dfs_language_code', $s['dfs_language_code']), __('e.g. en, pl, de.', 'ai-seo-rank-manager'));
                $f('competitors', __('Competitor domains', 'ai-seo-rank-manager'), '<textarea id="aisrm-competitors" name="s[competitors]" rows="4">' . esc_textarea($s['competitors']) . '</textarea>', __('One per line, max 10.', 'ai-seo-rank-manager'));
                $f('dfs_budget', __('Monthly DataForSEO budget (USD, 0 = no limit)', 'ai-seo-rank-manager'), $text('dfs_budget', $s['dfs_budget'], 'number'), sprintf(/* translators: %s: amount in US dollars. */ __('Spent this month: $%s (real cost reported by DataForSEO).', 'ai-seo-rank-manager'), number_format_i18n(AISRM_Log::month_cost('dataforseo'), 4)));
                $f('max_tracked', __('Max tracked keywords', 'ai-seo-rank-manager'), $text('max_tracked', $s['max_tracked'], 'number'));
                break;
            case 'automation':
                $f('rank_frequency', __('Rank checks', 'ai-seo-rank-manager'), $select('rank_frequency', $s['rank_frequency'], ['off' => __('Off', 'ai-seo-rank-manager'), 'weekly' => __('Weekly', 'ai-seo-rank-manager'), 'daily' => __('Daily', 'ai-seo-rank-manager')]));
                $f('crawl_frequency', __('Automatic site crawl', 'ai-seo-rank-manager'), $select('crawl_frequency', $s['crawl_frequency'], ['off' => __('Off', 'ai-seo-rank-manager'), 'weekly' => __('Weekly', 'ai-seo-rank-manager'), 'monthly' => __('Monthly', 'ai-seo-rank-manager')]));
                $f('crawl_limit', __('Crawl limit (URLs)', 'ai-seo-rank-manager'), $text('crawl_limit', $s['crawl_limit'], 'number'));
                $f('snapshot_daily', __('Daily snapshots', 'ai-seo-rank-manager'), $check('snapshot_daily', $s['snapshot_daily'], __('Store daily GSC/GA4 totals for long-term history', 'ai-seo-rank-manager')));
                $f('report_frequency', __('E-mail report', 'ai-seo-rank-manager'), $select('report_frequency', $s['report_frequency'], ['off' => __('Off', 'ai-seo-rank-manager'), 'weekly' => __('Weekly', 'ai-seo-rank-manager'), 'monthly' => __('Monthly', 'ai-seo-rank-manager')]));
                $f('report_email', __('Report & alert recipients', 'ai-seo-rank-manager'), $text('report_email', $s['report_email']), __('Comma-separated e-mail addresses.', 'ai-seo-rank-manager'));
                $f('alerts_enabled', __('Alerts', 'ai-seo-rank-manager'), $check('alerts_enabled', $s['alerts_enabled'], __('Daily alerts for ranking drops, new 404s, traffic drops and indexing problems', 'ai-seo-rank-manager')) . $check('alerts_email', $s['alerts_email'], __('Send alerts by e-mail', 'ai-seo-rank-manager')));
                $f('alert_rank_drop', __('Ranking drop threshold (positions)', 'ai-seo-rank-manager'), $text('alert_rank_drop', $s['alert_rank_drop'], 'number'));
                $f('alert_traffic_drop', __('Traffic drop threshold (% week over week)', 'ai-seo-rank-manager'), $text('alert_traffic_drop', $s['alert_traffic_drop'], 'number'));
                $f('slack_webhook', __('Slack incoming webhook URL (optional)', 'ai-seo-rank-manager'), $secret('slack_webhook', __('Paste the Slack incoming webhook URL', 'ai-seo-rank-manager')));
                echo '<p class="aisrm-muted">' . esc_html(AISRM_Jobs::uses_action_scheduler() ? __('Background jobs run via Action Scheduler.', 'ai-seo-rank-manager') : __('Background jobs run via WP-Cron. For reliable timing on low-traffic sites, trigger wp-cron.php from a real server cron.', 'ai-seo-rank-manager')) . '</p>';
                break;
            case 'woo':
                $f('woo_oos_rule', __('Out-of-stock products', 'ai-seo-rank-manager'), $select('woo_oos_rule', $s['woo_oos_rule'], ['none' => __('Keep indexable', 'ai-seo-rank-manager'), 'noindex' => __('noindex while out of stock', 'ai-seo-rank-manager')]));
                $f('woo_deleted_rule', __('Deleted / trashed products', 'ai-seo-rank-manager'), $select('woo_deleted_rule', $s['woo_deleted_rule'], ['none' => __('Do nothing (404)', 'ai-seo-rank-manager'), 'redirect_category' => __('301 redirect to the main category', 'ai-seo-rank-manager')]));
                break;
            case 'advanced':
                $f('schema_output', __('Schema output', 'ai-seo-rank-manager'), $check('schema_output', $s['schema_output'], __('Print approved AI schema (skipped when Rank Math already outputs the same type)', 'ai-seo-rank-manager')));
                $f('log_retention_days', __('Keep logs and AI history (days)', 'ai-seo-rank-manager'), $text('log_retention_days', $s['log_retention_days'], 'number'));
                $f('delete_on_uninstall', __('Uninstall', 'ai-seo-rank-manager'), $check('delete_on_uninstall', $s['delete_on_uninstall'], __('Delete all plugin data and tables when the plugin is deleted', 'ai-seo-rank-manager')));
                echo '<p class="aisrm-muted">' . esc_html__('Tip: define AISRM_ENCRYPTION_KEY in wp-config.php to keep stored keys readable if WordPress salts are rotated.', 'ai-seo-rank-manager') . '</p>';
                break;
            default:
                $f('brand', __('Brand / website name', 'ai-seo-rank-manager'), $text('brand', $s['brand']));
                echo '<div class="aisrm-note">' . esc_html__('Integrations: Google (Search Console, GA4, PageSpeed), DataForSEO (keywords, rankings, backlinks) and OpenAI (AI suggestions) are optional. Each module shows clearly when its data source is not connected.', 'ai-seo-rank-manager') . '</div>';
                echo wp_kses(AISRM_UI::panel('connection_tests'), AISRM_UI::allowed_html());
        }
        echo '<input type="hidden" name="s[__checkboxes]" value="' . esc_attr(implode(',', $checkboxes)) . '">';
        submit_button(__('Save settings', 'ai-seo-rank-manager'), 'primary aisrm-primary-btn');
        echo '</form></section>';
        self::footer();
    }

    public static function save_settings() {
        if (!current_user_can(AISRM_CAP)) {
            wp_die(esc_html__('Permission denied.', 'ai-seo-rank-manager'), 403);
        }
        check_admin_referer('aisrm_save_settings');
        $tab   = isset($_POST['tab']) ? sanitize_key(wp_unslash($_POST['tab'])) : 'general';
        // Generic text sanitising first (keeps line breaks for list fields); AISRM_Settings::sanitize() then validates each field strictly.
        $input = isset($_POST['s']) && is_array($_POST['s']) ? map_deep(wp_unslash($_POST['s']), 'sanitize_textarea_field') : [];
        AISRM_Settings::update(AISRM_Settings::sanitize($input));
        $notice  = 'saved';
        $allowed = ['openai_key', 'google_client_secret', 'psi_key', 'dfs_login', 'dfs_password', 'slack_webhook'];
        $secrets = isset($_POST['secret']) && is_array($_POST['secret']) ? map_deep(wp_unslash($_POST['secret']), 'sanitize_text_field') : [];
        $clear   = isset($_POST['secret_clear']) && is_array($_POST['secret_clear']) ? array_map('sanitize_key', array_keys(map_deep(wp_unslash($_POST['secret_clear']), 'sanitize_key'))) : [];
        foreach ($allowed as $name) {
            if (in_array($name, $clear, true)) {
                AISRM_Settings::set_secret($name, '');
                AISRM_Log::add('admin', 'secret_removed', $name);
                continue;
            }
            if (!isset($secrets[$name])) {
                continue;
            }
            $v = trim((string) $secrets[$name]);
            if ($name === 'slack_webhook') {
                $v = esc_url_raw($v);
            }
            if ($v === '' || $v === AISRM_Settings::MASK) {
                continue;
            }
            if ($name === 'slack_webhook' && strpos($v, 'https://hooks.slack.com/') !== 0) {
                continue;
            }
            $r = AISRM_Settings::set_secret($name, $v);
            if (is_wp_error($r)) {
                $notice = 'secret_error';
            } else {
                AISRM_Log::add('admin', 'secret_updated', $name);
            }
        }
        AISRM_Log::add('admin', 'settings_saved', 'Tab: ' . $tab);
        AISRM_Http::flush_cache();
        wp_safe_redirect(admin_url('admin.php?page=aisrm-settings&tab=' . $tab . '&aisrm_notice=' . $notice));
        exit;
    }
}
