<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * AJAX endpoints. Every action checks the nonce and a capability; post-level actions also check
 * edit_post for the specific object. Responses: {html} to render, {message} to show, {reload} to refresh.
 */
final class AISRM_Ajax {

    /** action => capability */
    private static function actions() {
        $m = AISRM_Roles::MANAGE;
        return [
            'panel' => 'read', 'optimizer_view' => $m, 'generate' => $m, 'apply_meta' => $m,
            'alt_generate' => $m, 'alt_save' => $m, 'img_compress' => $m, 'img_restore' => $m,
            'change_op' => $m, 'change_bulk' => $m,
            'kw_add' => $m, 'kw_remove' => $m, 'kw_metrics' => $m, 'kw_check' => $m, 'kw_research' => $m, 'kw_gap' => $m,
            'crawl_start' => $m, 'crawl_step' => $m, 'cwv_test' => $m, 'cwv_queue' => $m,
            'links_suggest' => $m, 'link_propose' => $m, 'clusters_build' => $m, 'brief' => $m,
            'schema_view' => $m, 'schema_generate' => $m, 'schema_save' => $m, 'translate' => $m,
            'woo_ai_product' => $m, 'woo_ai_category' => $m,
            'report_email' => $m, 'cache_flush' => AISRM_Roles::VIEW, 'inspect_url' => AISRM_Roles::VIEW,
            'google_disconnect' => AISRM_CAP, 'test_connection' => AISRM_CAP,
        ];
    }

    public static function init() {
        foreach (array_keys(self::actions()) as $a) {
            add_action('wp_ajax_aisrm_' . $a, [__CLASS__, 'dispatch']);
        }
    }

    public static function dispatch() {
        $action = isset($_REQUEST['action']) ? substr(sanitize_key(wp_unslash($_REQUEST['action'])), 6) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- verified below.
        $caps   = self::actions();
        check_ajax_referer('aisrm_nonce', 'nonce');
        if (!isset($caps[$action]) || (!current_user_can($caps[$action]) && !current_user_can(AISRM_CAP))) {
            wp_send_json_error(['message' => __('Permission denied.', 'ai-seo-rank-manager')], 403);
        }
        // The JSON string itself is only decoded here; every decoded value is sanitised by sanitize_args().
        $raw  = isset($_POST['args']) ? sanitize_textarea_field(wp_unslash($_POST['args'])) : '';
        $args = $raw !== '' ? json_decode($raw, true) : [];
        $args = is_array($args) ? self::sanitize_args($args) : [];
        // Form fields are merged into args.
        foreach (array_keys($_POST) as $k) {
            $key = sanitize_key($k);
            if (in_array($key, ['action', 'nonce', 'args'], true) || !isset($_POST[$k]) || !is_scalar($_POST[$k])) {
                continue;
            }
            $args[$key] = self::sanitize_value($key, sanitize_textarea_field(wp_unslash($_POST[$k])));
        }
        $r = call_user_func([__CLASS__, 'a_' . $action], $args);
        if (is_wp_error($r)) {
            wp_send_json_error(['message' => $r->get_error_message()], 400);
        }
        wp_send_json_success($r);
    }

    /** Recursively sanitise decoded request data (keys and values). */
    private static function sanitize_args(array $data, $depth = 0) {
        $out = [];
        foreach ($data as $k => $v) {
            $key = is_int($k) ? $k : sanitize_key($k);
            if (is_array($v)) {
                $out[$key] = $depth < 5 ? self::sanitize_args($v, $depth + 1) : [];
            } elseif (is_bool($v) || is_int($v) || is_float($v) || $v === null) {
                $out[$key] = $v;
            } else {
                $out[$key] = self::sanitize_value((string) $key, (string) $v);
            }
        }
        return $out;
    }

    /** Most restrictive sanitiser for a value, chosen by its key. */
    private static function sanitize_value($key, $v) {
        if ($key === 'schema') {
            // JSON text: kept as a string here, decoded and sanitised field by field in a_schema_save().
            return sanitize_textarea_field($v);
        }
        if ($key === 'url' || $key === 'target_url' || substr($key, -4) === '_url') {
            return esc_url_raw($v);
        }
        if (in_array($key, ['meta_description', 'description', 'short_description'], true)) {
            return sanitize_textarea_field($v);
        }
        return sanitize_text_field($v);
    }

    private static function post_id($args, $key = 'post_id') {
        $id = absint($args[$key] ?? 0);
        if (!$id || !get_post($id)) {
            return new WP_Error('aisrm_no_post', __('Content not found.', 'ai-seo-rank-manager'));
        }
        if (!current_user_can('edit_post', $id)) {
            return new WP_Error('aisrm_perm', __('You cannot edit this item.', 'ai-seo-rank-manager'));
        }
        return $id;
    }

    /* ---- panels ---- */

    public static function a_panel($args) {
        $name = sanitize_key($args['panel'] ?? '');
        $pa   = isset($args['panel_args']) && is_array($args['panel_args']) ? $args['panel_args'] : [];
        return ['html' => AISRM_Panels::render($name, $pa)];
    }

    public static function a_cache_flush() {
        AISRM_Http::flush_cache();
        delete_transient('aisrm_metrics');
        delete_transient(AISRM_Content::GRAPH_KEY);
        return ['reload' => true];
    }

    /* ---- optimizer ---- */

    public static function a_optimizer_view($args) {
        $id = self::post_id($args);
        if (is_wp_error($id)) {
            return $id;
        }
        $an = AISRM_Content::analyse($id);
        $h  = '<div class="aisrm-result-box"><h3>' . esc_html(sprintf(/* translators: %d: score from 0 to 100. */ __('On-page score: %d/100', 'ai-seo-rank-manager'), $an['score'])) . '</h3><ul class="aisrm-checks">';
        foreach ($an['checks'] as $c) {
            $h .= '<li class="is-' . esc_attr($c['level']) . '">' . esc_html($c['label']) . '</li>';
        }
        $h .= '</ul>';
        if (AISRM_Google::is_connected() && AISRM_Settings::get('gsc_site')) {
            list($s, $e) = AISRM_Google::range(28);
            $rows = AISRM_Google::gsc_query(['query'], $s, $e, 10, [['dimension' => 'page', 'operator' => 'equals', 'expression' => get_permalink($id)]]);
            if (is_wp_error($rows)) {
                $h .= AISRM_UI::error_state($rows->get_error_message());
            } else {
                $tr = [];
                foreach ($rows as $r) {
                    $tr[] = [esc_html($r['keys'][0]), AISRM_UI::num($r['clicks']), AISRM_UI::num($r['impressions']), AISRM_UI::num($r['position'], 1)];
                }
                $h .= '<h3>' . esc_html__('Real Google queries for this URL (28 days)', 'ai-seo-rank-manager') . '</h3>' . AISRM_UI::table([__('Query', 'ai-seo-rank-manager'), __('Clicks', 'ai-seo-rank-manager'), __('Impr.', 'ai-seo-rank-manager'), __('Pos.', 'ai-seo-rank-manager')], $tr, __('No Search Console data for this URL yet.', 'ai-seo-rank-manager'));
            }
        }
        $h .= '</div><div class="aisrm-button-row">' . AISRM_UI::button(__('✦ Generate SEO recommendations', 'ai-seo-rank-manager'), 'generate', ['post_id' => $id], 'aisrm-primary-btn aisrm-to-results') . '</div>';
        return ['html' => $h];
    }

    public static function a_generate($args) {
        $id = self::post_id($args);
        if (is_wp_error($id)) {
            return $id;
        }
        $d = AISRM_AI::suggest_meta($id);
        if (is_wp_error($d)) {
            return $d;
        }
        $cur = [
            't' => (string) get_post_meta($id, 'rank_math_title', true),
            'd' => (string) get_post_meta($id, 'rank_math_description', true),
            'k' => (string) get_post_meta($id, 'rank_math_focus_keyword', true),
        ];
        $field = static function ($key, $label, $value, $current, $max, $area = false) {
            $input = $area ? '<textarea name="' . esc_attr($key) . '" maxlength="' . (int) $max . '" class="aisrm-count">' . esc_textarea($value) . '</textarea>' : '<input type="text" name="' . esc_attr($key) . '" maxlength="' . (int) $max . '" value="' . esc_attr($value) . '" class="aisrm-count">';
            return '<div class="aisrm-result-field"><label>' . esc_html($label) . ' <span class="aisrm-counter"></span></label><div class="aisrm-before"><small>' . esc_html__('Current:', 'ai-seo-rank-manager') . '</small> ' . esc_html($current !== '' ? $current : '∅') . '</div>' . $input . '</div>';
        };
        $h  = '<form class="aisrm-result-box aisrm-ajax-form" data-action="apply_meta" data-target="#aisrm-apply-msg"><input type="hidden" name="post_id" value="' . esc_attr($id) . '"><h3>✦ ' . esc_html__('AI SEO recommendations', 'ai-seo-rank-manager') . '</h3>';
        $h .= $field('seo_title', __('SEO TITLE', 'ai-seo-rank-manager'), (string) ($d['seo_title'] ?? ''), $cur['t'], 70);
        $h .= $field('meta_description', __('META DESCRIPTION', 'ai-seo-rank-manager'), (string) ($d['meta_description'] ?? ''), $cur['d'], 170, true);
        $h .= $field('focus_keyword', __('FOCUS KEYWORD', 'ai-seo-rank-manager'), (string) ($d['focus_keyword'] ?? ''), $cur['k'], 100);
        $h .= '<div class="aisrm-result-field"><label>' . esc_html__('SECONDARY KEYWORDS', 'ai-seo-rank-manager') . '</label><p>' . esc_html(implode(', ', (array) ($d['secondary_keywords'] ?? []))) . '</p></div>';
        $h .= '<div class="aisrm-result-field"><label>' . esc_html__('SEARCH INTENT', 'ai-seo-rank-manager') . '</label><p>' . esc_html($d['search_intent'] ?? '–') . '</p></div>';
        $h .= '<div class="aisrm-result-field"><label>' . esc_html__('AI RATIONALE', 'ai-seo-rank-manager') . '</label><p>' . esc_html($d['rationale'] ?? '') . '</p></div>';
        $h .= '<div class="aisrm-result-actions"><label><input type="checkbox" name="queue" value="1"> ' . esc_html__('Send to approval queue instead of applying now', 'ai-seo-rank-manager') . '</label><button class="button button-primary aisrm-primary-btn">' . esc_html__('Approve & save to Rank Math', 'ai-seo-rank-manager') . '</button></div><div id="aisrm-apply-msg"></div></form>';
        return ['html' => $h];
    }

    public static function a_apply_meta($args) {
        $id = self::post_id($args);
        if (is_wp_error($id)) {
            return $id;
        }
        $map   = ['seo_title' => 'rank_math_title', 'meta_description' => 'rank_math_description', 'focus_keyword' => 'rank_math_focus_keyword'];
        $queue = !empty($args['queue']);
        $n     = 0;
        foreach ($map as $k => $field) {
            if (!isset($args[$k]) || trim((string) $args[$k]) === '') {
                continue; // Never wipe an existing value with an empty suggestion.
            }
            $r = $queue ? AISRM_Changes::propose('post', $id, $field, (string) $args[$k], 'ai', 'AI optimiser') : AISRM_Changes::apply_now('post', $id, $field, (string) $args[$k], 'ai', 'AI optimiser – approved by user');
            if (is_wp_error($r) && $r->get_error_code() !== 'aisrm_same') {
                return $r;
            }
            $n++;
        }
        delete_transient('aisrm_metrics');
        return ['message' => $queue ? sprintf(/* translators: %d: number of changes. */ __('%d change(s) sent to the approval queue.', 'ai-seo-rank-manager'), $n) : __('✓ Saved to Rank Math. You can roll it back in Changes & History.', 'ai-seo-rank-manager')];
    }

    /* ---- images ---- */

    public static function a_alt_generate($args) {
        $id = absint($args['image_id'] ?? 0);
        if (!$id || !wp_attachment_is_image($id) || !current_user_can('edit_post', $id)) {
            return new WP_Error('aisrm_img', __('Image not found or permission denied.', 'ai-seo-rank-manager'));
        }
        $d = AISRM_AI::suggest_alt($id);
        if (is_wp_error($d)) {
            return $d;
        }
        $alt  = sanitize_text_field($d['alt_text'] ?? '');
        $file = sanitize_title($d['file_name'] ?? '');
        if ($alt === '') {
            return new WP_Error('aisrm_img', __('No ALT text was returned.', 'ai-seo-rank-manager'));
        }
        return ['alt' => $alt, 'message' => $file ? sprintf(/* translators: %s: file name. */ __('Suggested file name: %s', 'ai-seo-rank-manager'), $file) : ''];
    }

    public static function a_alt_save($args) {
        $id  = absint($args['image_id'] ?? 0);
        $alt = sanitize_text_field($args['alt'] ?? '');
        if (!$id || !wp_attachment_is_image($id)) {
            return new WP_Error('aisrm_img', __('Image not found.', 'ai-seo-rank-manager'));
        }
        if ($alt === '') {
            return new WP_Error('aisrm_img', __('ALT text cannot be empty.', 'ai-seo-rank-manager'));
        }
        $r = AISRM_Changes::apply_now('post', $id, '_wp_attachment_image_alt', $alt, 'alt', 'ALT text');
        if (is_wp_error($r)) {
            return $r;
        }
        delete_transient('aisrm_img_summary');
        return ['message' => __('✓ ALT saved (can be rolled back).', 'ai-seo-rank-manager')];
    }

    public static function a_img_compress($args) {
        $r = AISRM_Images::compress(absint($args['image_id'] ?? 0));
        if (is_wp_error($r)) {
            return $r;
        }
        return ['message' => $r['message'] . ($r['saved'] ? ' ' . sprintf(/* translators: 1: old value, 2: new value. */ __('%1$s → %2$s', 'ai-seo-rank-manager'), size_format($r['before'], 1), size_format($r['after'], 1)) : '')];
    }

    public static function a_img_restore($args) {
        $r = AISRM_Images::restore(absint($args['image_id'] ?? 0));
        return is_wp_error($r) ? $r : ['message' => __('Original restored.', 'ai-seo-rank-manager')];
    }

    /* ---- changes ---- */

    public static function a_change_op($args) {
        $id    = absint($args['id'] ?? 0);
        $op    = sanitize_key($args['op'] ?? '');
        $force = !empty($args['force']);
        switch ($op) {
            case 'apply':
                $r = AISRM_Changes::apply($id, $force);
                break;
            case 'reject':
                $r = AISRM_Changes::reject($id);
                break;
            case 'rollback':
                $r = AISRM_Changes::rollback($id, $force);
                break;
            default:
                $r = new WP_Error('aisrm_op', 'Unknown operation.');
        }
        if (is_wp_error($r) && $r->get_error_code() === 'aisrm_conflict') {
            return ['message' => $r->get_error_message(), 'force' => ['id' => $id, 'op' => $op, 'force' => 1]];
        }
        delete_transient('aisrm_metrics');
        return is_wp_error($r) ? $r : ['reload_panels' => true, 'message' => __('Done.', 'ai-seo-rank-manager')];
    }

    public static function a_change_bulk() {
        $ok  = 0;
        $err = 0;
        foreach (AISRM_Changes::query('pending', 200) as $c) {
            is_wp_error(AISRM_Changes::apply((int) $c->id)) ? $err++ : $ok++;
        }
        delete_transient('aisrm_metrics');
        return ['reload_panels' => true, 'message' => sprintf(/* translators: 1: applied changes, 2: skipped changes. */ __('%1$d applied, %2$d skipped (conflicts or permissions).', 'ai-seo-rank-manager'), $ok, $err)];
    }

    /* ---- keywords ---- */

    public static function a_kw_add($args) {
        $r = AISRM_Keywords::add((string) ($args['keyword'] ?? ''), (string) ($args['target_url'] ?? ''));
        return is_wp_error($r) ? $r : ['reload_panels' => true, 'message' => __('Keyword added. Its position is checked in the next run (or click "Check positions now").', 'ai-seo-rank-manager')];
    }

    public static function a_kw_remove($args) {
        AISRM_Keywords::remove(absint($args['id'] ?? 0));
        return ['reload_panels' => true];
    }

    public static function a_kw_metrics() {
        $r = AISRM_Keywords::refresh_metrics();
        return is_wp_error($r) ? $r : ['reload_panels' => true, 'message' => sprintf(/* translators: %d: number of keywords. */ __('Metrics updated for %d keywords.', 'ai-seo-rank-manager'), $r)];
    }

    public static function a_kw_check() {
        AISRM_Keywords::reset_cycle();
        AISRM_Jobs::enqueue('aisrm_job_ranks');
        // Run the first batch immediately so the user sees results.
        $more = AISRM_Keywords::check_batch(5);
        if ($more) {
            AISRM_Jobs::enqueue('aisrm_job_ranks', 5);
        }
        $err = get_option('aisrm_rank_last_error');
        return $err ? new WP_Error('aisrm_rank', $err) : ['reload_panels' => true, 'message' => $more ? __('First keywords checked; the rest continue in the background.', 'ai-seo-rank-manager') : __('All positions checked.', 'ai-seo-rank-manager')];
    }

    public static function a_kw_research($args) {
        $seed = sanitize_text_field($args['seed'] ?? '');
        $data = ($args['mode'] ?? '') === 'overview' ? AISRM_DataForSEO::keyword_overview(explode(',', $seed)) : AISRM_DataForSEO::keyword_ideas($seed, 150);
        if (is_wp_error($data)) {
            return $data;
        }
        return ['html' => AISRM_UI::table([__('Keyword', 'ai-seo-rank-manager'), __('Volume', 'ai-seo-rank-manager'), 'KD', __('Intent', 'ai-seo-rank-manager'), 'CPC', __('12-month trend', 'ai-seo-rank-manager'), ''], AISRM_Panels::kw_rows($data), __('DataForSEO returned no keywords for this input and location.', 'ai-seo-rank-manager'))];
    }

    public static function a_kw_gap($args) {
        $comp = AISRM_Settings::clean_domain($args['competitor'] ?? '');
        if (!$comp) {
            return new WP_Error('aisrm_dom', __('Enter a valid domain.', 'ai-seo-rank-manager'));
        }
        $data = AISRM_DataForSEO::keyword_gap($comp, AISRM_Settings::site_domain(), 200);
        if (is_wp_error($data)) {
            return $data;
        }
        $rows = AISRM_Panels::kw_rows($data, true, static function ($k) {
            return esc_html($k['competitor_position'] ?? '–') . '<small>' . esc_html((string) wp_parse_url($k['competitor_url'], PHP_URL_PATH)) . '</small>';
        });
        return ['html' => AISRM_UI::table([__('Keyword', 'ai-seo-rank-manager'), __('Volume', 'ai-seo-rank-manager'), 'KD', __('Intent', 'ai-seo-rank-manager'), 'CPC', __('Trend', 'ai-seo-rank-manager'), __('Competitor position', 'ai-seo-rank-manager'), ''], $rows, __('No gap keywords found.', 'ai-seo-rank-manager'))];
    }

    /* ---- technical ---- */

    public static function a_crawl_start() {
        AISRM_Crawler::start();
        return ['reload_panels' => true];
    }

    /** Called repeatedly by the open Technical SEO page to speed up the crawl. */
    public static function a_crawl_step() {
        AISRM_Crawler::process_batch(5);
        $st = AISRM_Crawler::state();
        return ['status' => $st['status'] ?? '', 'done' => (int) ($st['done'] ?? 0), 'queued' => (int) ($st['queued'] ?? 0)];
    }

    public static function a_cwv_test($args) {
        $url = esc_url_raw($args['url'] ?? '');
        if (!$url || !AISRM_Crawler::is_internal($url)) {
            return new WP_Error('aisrm_url', __('Enter a URL of this site.', 'ai-seo-rank-manager'));
        }
        $pid = url_to_postid($url);
        $r   = $pid ? AISRM_CWV::test_post($pid) : AISRM_CWV::test($url);
        if (is_wp_error($r)) {
            return $r;
        }
        return ['html' => AISRM_UI::table(['URL', __('Field LCP · INP · CLS', 'ai-seo-rank-manager'), __('Lab score', 'ai-seo-rank-manager'), __('Opportunities', 'ai-seo-rank-manager'), __('Tested', 'ai-seo-rank-manager')], [AISRM_Panels::cwv_html($r)])];
    }

    public static function a_cwv_queue() {
        $n = AISRM_CWV::queue_top(20);
        return ['reload_panels' => true, 'message' => sprintf(/* translators: %d: number of URLs. */ __('%d URLs queued for testing in the background.', 'ai-seo-rank-manager'), $n)];
    }

    public static function a_inspect_url($args) {
        $url = esc_url_raw($args['url'] ?? '');
        if (!$url) {
            return new WP_Error('aisrm_url', __('Enter a URL.', 'ai-seo-rank-manager'));
        }
        $r = AISRM_Google::inspect_url($url);
        if (is_wp_error($r)) {
            return $r;
        }
        $i    = $r['indexStatusResult'] ?? [];
        $rows = [];
        foreach (['verdict' => __('Verdict', 'ai-seo-rank-manager'), 'coverageState' => __('Coverage', 'ai-seo-rank-manager'), 'robotsTxtState' => 'robots.txt', 'indexingState' => __('Indexing', 'ai-seo-rank-manager'), 'pageFetchState' => __('Fetch', 'ai-seo-rank-manager'), 'lastCrawlTime' => __('Last crawl', 'ai-seo-rank-manager'), 'googleCanonical' => __('Google canonical', 'ai-seo-rank-manager'), 'userCanonical' => __('Declared canonical', 'ai-seo-rank-manager'), 'crawledAs' => __('Crawled as', 'ai-seo-rank-manager')] as $k => $label) {
            $rows[] = [esc_html($label), esc_html(is_scalar($i[$k] ?? null) ? (string) $i[$k] : '–')];
        }
        if (isset($r['mobileUsabilityResult']['verdict'])) {
            $rows[] = [esc_html__('Mobile usability', 'ai-seo-rank-manager'), esc_html($r['mobileUsabilityResult']['verdict'])];
        }
        if (isset($r['richResultsResult']['verdict'])) {
            $rows[] = [esc_html__('Rich results', 'ai-seo-rank-manager'), esc_html($r['richResultsResult']['verdict'])];
        }
        return ['html' => AISRM_UI::table([__('Field', 'ai-seo-rank-manager'), __('Value', 'ai-seo-rank-manager')], $rows)];
    }

    /* ---- content ---- */

    public static function a_links_suggest($args) {
        $id = self::post_id($args);
        if (is_wp_error($id)) {
            return $id;
        }
        $rows = [];
        foreach (AISRM_Content::link_suggestions($id, 15) as $s) {
            $rows[] = ['"' . esc_html($s['anchor']) . '"', AISRM_UI::link_post($s['target']), esc_html($s['target_inbound']), AISRM_UI::button(__('Propose link', 'ai-seo-rank-manager'), 'link_propose', ['source' => $id, 'target' => $s['target'], 'anchor' => $s['anchor']], 'button-small')];
        }
        $in = [];
        foreach (AISRM_Content::inbound_suggestions($id, 10) as $s) {
            $in[] = [AISRM_UI::link_post($s['source']), '"' . esc_html($s['anchor']) . '"', AISRM_UI::button(__('Propose link', 'ai-seo-rank-manager'), 'link_propose', $s, 'button-small')];
        }
        return ['html' => '<h3 class="aisrm-h3">' . esc_html__('Links to add in this post', 'ai-seo-rank-manager') . '</h3>' . AISRM_UI::table([__('Anchor', 'ai-seo-rank-manager'), __('Target', 'ai-seo-rank-manager'), __('Target inbound links', 'ai-seo-rank-manager'), ''], $rows, __('No natural anchors found.', 'ai-seo-rank-manager'))
            . '<h3 class="aisrm-h3">' . esc_html__('Posts that could link here', 'ai-seo-rank-manager') . '</h3>' . AISRM_UI::table([__('Source', 'ai-seo-rank-manager'), __('Anchor', 'ai-seo-rank-manager'), ''], $in, __('No posts mention this page\'s focus keyword.', 'ai-seo-rank-manager'))];
    }

    public static function a_link_propose($args) {
        $src = self::post_id($args, 'source');
        if (is_wp_error($src)) {
            return $src;
        }
        $r = AISRM_Content::propose_link($src, absint($args['target'] ?? 0), sanitize_text_field($args['anchor'] ?? ''));
        return is_wp_error($r) ? $r : ['message' => __('Link proposed – approve it in Changes & History.', 'ai-seo-rank-manager')];
    }

    public static function a_clusters_build() {
        $r = AISRM_Content::build_clusters();
        return is_wp_error($r) ? $r : ['reload_panels' => true];
    }

    public static function a_brief($args) {
        $kw = sanitize_text_field($args['keyword'] ?? '');
        if ($kw === '') {
            return new WP_Error('aisrm_kw', __('Enter a keyword.', 'ai-seo-rank-manager'));
        }
        $b = AISRM_Content::brief($kw);
        if (is_wp_error($b)) {
            return $b;
        }
        $h = '<div class="aisrm-result-box"><h3>' . esc_html($b['title'] ?? $kw) . '</h3>';
        if ($b['metrics']) {
            $h .= '<p>' . esc_html(sprintf(/* translators: 1: monthly search volume, 2: keyword difficulty, 3: search intent. */ __('Volume %1$s · KD %2$s · intent %3$s (DataForSEO)', 'ai-seo-rank-manager'), $b['metrics']['volume'] ?? '–', $b['metrics']['difficulty'] ?? '–', $b['metrics']['intent'] ?? '–')) . '</p>';
        } else {
            $h .= '<p class="aisrm-muted">' . esc_html__('Keyword metrics not available (DataForSEO not configured or no data).', 'ai-seo-rank-manager') . '</p>';
        }
        $h .= '<p><b>SEO title:</b> ' . esc_html($b['seo_title'] ?? '') . '<br><b>Meta:</b> ' . esc_html($b['meta_description'] ?? '') . '<br><b>' . esc_html__('Intent', 'ai-seo-rank-manager') . ':</b> ' . esc_html($b['search_intent'] ?? '') . '<br><b>' . esc_html__('Length', 'ai-seo-rank-manager') . ':</b> ~' . esc_html((int) ($b['word_count_hint'] ?? 0)) . '</p><ol>';
        foreach ((array) ($b['outline'] ?? []) as $o) {
            $h .= '<li><b>' . esc_html($o['h2'] ?? '') . '</b><ul>';
            foreach ((array) ($o['points'] ?? []) as $p) {
                $h .= '<li>' . esc_html($p) . '</li>';
            }
            $h .= '</ul></li>';
        }
        $h .= '</ol>';
        if (!empty($b['faq'])) {
            $h .= '<p><b>FAQ</b></p><ul>';
            foreach ((array) $b['faq'] as $f) {
                $h .= '<li>' . esc_html($f['q'] ?? '') . '</li>';
            }
            $h .= '</ul>';
        }
        $h .= '<p class="aisrm-muted">' . esc_html($b['serp_used'] ? __('Based on the live Google top 10.', 'ai-seo-rank-manager') : __('Live SERP data was not available; outline is AI-only.', 'ai-seo-rank-manager')) . '</p></div>';
        return ['html' => $h];
    }

    public static function a_schema_view($args) {
        $id = self::post_id($args);
        if (is_wp_error($id)) {
            return $id;
        }
        $rm  = AISRM_Schema::rank_math_types($id);
        $cur = AISRM_Schema::stored($id);
        $h   = '<div class="aisrm-result-box"><p><b>' . esc_html__('Rank Math schema on this page:', 'ai-seo-rank-manager') . '</b> ' . esc_html($rm ? implode(', ', $rm) : __('none detected', 'ai-seo-rank-manager')) . '</p>';
        $h  .= '<div class="aisrm-btn-group">';
        foreach (array_keys(AISRM_Schema::types()) as $t) {
            $h .= AISRM_UI::button($t, 'schema_generate', ['post_id' => $id, 'type' => $t], 'button-small');
        }
        $h .= '</div><div id="aisrm-schema-editor">';
        if ($cur) {
            $h .= self::schema_editor($id, $cur);
        }
        return ['html' => $h . '</div></div>'];
    }

    private static function schema_editor($id, $schema) {
        $v = AISRM_Schema::validate($schema, $id);
        $h = '';
        foreach ($v['errors'] as $e) {
            $h .= AISRM_UI::notice($e, 'error');
        }
        foreach ($v['warnings'] as $w) {
            $h .= AISRM_UI::notice($w, 'warning');
        }
        if (!$v['errors'] && !$v['warnings']) {
            $h .= AISRM_UI::notice(__('Valid – no conflicts with Rank Math.', 'ai-seo-rank-manager'), 'success');
        }
        return $h . '<form class="aisrm-ajax-form" data-action="schema_save" data-target="#aisrm-schema-msg"><input type="hidden" name="post_id" value="' . esc_attr($id) . '"><textarea name="schema" rows="14" class="aisrm-code">' . esc_textarea(wp_json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</textarea><p><button class="button button-primary aisrm-primary-btn">' . esc_html__('Validate & send to approval queue', 'ai-seo-rank-manager') . '</button></p><div id="aisrm-schema-msg"></div></form><p><a href="' . esc_url('https://search.google.com/test/rich-results?url=' . rawurlencode(get_permalink($id))) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Test the live page in Google Rich Results Test ↗', 'ai-seo-rank-manager') . '</a></p>';
    }

    public static function a_schema_generate($args) {
        $id = self::post_id($args);
        if (is_wp_error($id)) {
            return $id;
        }
        $r = AISRM_Schema::generate($id, sanitize_text_field($args['type'] ?? ''));
        if (is_wp_error($r)) {
            return $r;
        }
        return ['html' => self::schema_editor($id, $r['schema']), 'target' => '#aisrm-schema-editor'];
    }

    public static function a_schema_save($args) {
        $id = self::post_id($args);
        if (is_wp_error($id)) {
            return $id;
        }
        $json = json_decode((string) ($args['schema'] ?? ''), true);
        $json = is_array($json) ? AISRM_Schema::sanitize($json) : null;
        if (!is_array($json)) {
            return new WP_Error('aisrm_schema', __('Invalid JSON.', 'ai-seo-rank-manager'));
        }
        $v = AISRM_Schema::validate($json, $id);
        if ($v['errors']) {
            return new WP_Error('aisrm_schema', implode(' ', $v['errors']));
        }
        $r = AISRM_Changes::propose('post', $id, '_aisrm_schema', wp_json_encode($json), 'schema', 'Schema ' . ($json['@type'] ?? ''));
        return is_wp_error($r) ? $r : ['message' => __('Sent to the approval queue.', 'ai-seo-rank-manager') . ($v['warnings'] ? ' ' . implode(' ', $v['warnings']) : '')];
    }

    public static function a_translate($args) {
        $id = self::post_id($args);
        if (is_wp_error($id)) {
            return $id;
        }
        $r = AISRM_Multilang::translate_meta($id, !empty($args['overwrite']));
        if (is_wp_error($r)) {
            return $r;
        }
        return ['message' => sprintf(/* translators: %d: number of fields. */ __('%d translated field(s) sent to the approval queue.', 'ai-seo-rank-manager'), $r['created']) . ($r['errors'] ? ' ' . implode(' ', $r['errors']) : '')];
    }

    /* ---- woo ---- */

    public static function a_woo_ai_product($args) {
        $id = self::post_id($args, 'product_id');
        if (is_wp_error($id)) {
            return $id;
        }
        $r = AISRM_Woo::ai_product($id);
        return is_wp_error($r) ? $r : ['message' => sprintf(/* translators: %d: number of suggestions. */ __('%d suggestion(s) sent to the approval queue.', 'ai-seo-rank-manager'), $r['created'])];
    }

    public static function a_woo_ai_category($args) {
        $id = absint($args['term_id'] ?? 0);
        if (!current_user_can('edit_term', $id)) {
            return new WP_Error('aisrm_perm', __('Permission denied.', 'ai-seo-rank-manager'));
        }
        $r = AISRM_Woo::ai_category($id);
        return is_wp_error($r) ? $r : ['message' => sprintf(/* translators: %d: number of suggestions. */ __('%d suggestion(s) sent to the approval queue.', 'ai-seo-rank-manager'), $r['created'])];
    }

    /* ---- misc ---- */

    public static function a_report_email($args) {
        $r = AISRM_Reports::send_email((int) ($args['days'] ?? 7));
        return is_wp_error($r) ? $r : ['message' => __('Report sent.', 'ai-seo-rank-manager')];
    }

    public static function a_google_disconnect() {
        AISRM_Google::disconnect();
        return ['reload' => true];
    }

    public static function a_test_connection($args) {
        switch ($args['service'] ?? '') {
            case 'openai':
                $r = AISRM_AI::json('meta', 'Return {"ok":true}.', 'ping');
                break;
            case 'google':
                $r = AISRM_Google::gsc_sites();
                break;
            case 'dataforseo':
                $r = AISRM_DataForSEO::keyword_overview(['seo']);
                break;
            default:
                $r = new WP_Error('aisrm', 'Unknown service.');
        }
        return is_wp_error($r) ? $r : ['message' => __('✓ Connection works.', 'ai-seo-rank-manager')];
    }
}
