<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.

/**
 * AI requests. Uses the WordPress AI Client (WordPress 7.0+) when the site owner has configured a provider,
 * and the site owner's own OpenAI API key as a fallback (or when chosen in Settings → AI).
 * Logs usage, enforces the monthly budget for OpenAI and keeps an analysis history.
 */
final class AISRM_AI {

    const ENDPOINT = 'https://api.openai.com/v1/chat/completions';

    public static function is_configured() {
        return self::provider() !== '';
    }

    /** Whether the WordPress core AI Client can generate text on this site. */
    public static function core_available() {
        if (!function_exists('wp_ai_client_prompt') || !function_exists('wp_supports_ai') || !wp_supports_ai()) {
            return false;
        }
        try {
            return (bool) wp_ai_client_prompt('ping')->is_supported_for_text_generation();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 'wordpress', 'openai' or '' (nothing usable), according to the AI provider setting. */
    public static function provider() {
        $pref   = (string) AISRM_Settings::get('ai_provider', 'auto');
        $openai = AISRM_Settings::secret_state('openai_key') === 'set';
        if ($pref !== 'openai' && self::core_available()) {
            return 'wordpress';
        }
        return ($pref !== 'wordpress' && $openai) ? 'openai' : '';
    }

    /** Human-readable provider label for status screens. */
    public static function provider_label() {
        $p = self::provider();
        return $p === 'wordpress' ? 'WordPress AI Client' : ($p === 'openai' ? 'OpenAI' : 'AI');
    }

    /** Run a JSON task through the WordPress AI Client. */
    private static function json_core($task, $system, $user, $image_url) {
        try {
            $b = wp_ai_client_prompt($user)
                ->using_system_instruction($system . ' Respond with a single valid JSON object only. Never invent facts, statistics, prices or data that are not in the input.')
                ->as_json_response();
            if ($image_url) {
                $b = $b->with_file($image_url);
            }
            $text = $b->generate_text();
        } catch (\Throwable $e) {
            $text = new WP_Error('aisrm_ai_core', $e->getMessage());
        }
        if (is_wp_error($text) && $image_url) {
            return self::json_core($task, $system, $user . "\n(Image could not be analysed; use the text context only.)", '');
        }
        if (is_wp_error($text)) {
            AISRM_Log::add('ai', $task . ':wp-ai-client', $text->get_error_message(), 'error');
            return new WP_Error('aisrm_ai_api', 'WordPress AI Client: ' . $text->get_error_message());
        }
        AISRM_Log::add('ai', $task . ':wp-ai-client', 'ok (billed by the provider configured in WordPress)');
        return (string) $text;
    }

    /**
     * Run a JSON task.
     *
     * @param string $task      meta|alt|content|translation|clusters|brief|links|schema
     * @param string $system
     * @param string $user
     * @param int    $object_id Post/attachment the analysis refers to (for history).
     * @return array|WP_Error Decoded JSON from the model.
     */
    public static function json($task, $system, $user, $object_id = 0, $image_url = '') {
        $provider = self::provider();
        if ($provider === '') {
            return new WP_Error('aisrm_ai_key', 'Set up an AI provider in WordPress (Settings → AI, WordPress 7.0+) or add your OpenAI API key in AI SEO settings first.');
        }
        if ($provider === 'wordpress') {
            $content = self::json_core($task, $system, $user, $image_url);
            if (is_wp_error($content)) {
                return $content;
            }
            return self::finish($task, 'wp-ai-client', $content, $object_id, 0);
        }
        $key = AISRM_Settings::get_secret('openai_key');
        $budget = (float) AISRM_Settings::get('ai_budget', 0);
        if ($budget > 0 && AISRM_Log::month_cost('ai') >= $budget) {
            return new WP_Error('aisrm_ai_budget', sprintf('Monthly AI budget of $%.2f has been reached. Raise it in Settings → AI.', $budget));
        }
        $model = AISRM_Settings::model_for(in_array($task, ['meta', 'alt', 'translation'], true) ? $task : 'content');
        $body  = [
            'model'           => $model,
            'response_format' => ['type' => 'json_object'],
            'messages'        => [
                ['role' => 'system', 'content' => $system . ' Respond with a single valid JSON object only. Never invent facts, statistics, prices or data that are not in the input.'],
                ['role' => 'user', 'content' => $image_url
                    ? [['type' => 'text', 'text' => $user], ['type' => 'image_url', 'image_url' => ['url' => $image_url]]]
                    : $user],
            ],
        ];
        $res = AISRM_Http::json('POST', self::ENDPOINT, [
            'headers' => ['Authorization' => 'Bearer ' . $key],
            'body'    => $body,
            'timeout' => 90,
        ]);
        if (is_wp_error($res) && $image_url) {
            // Image not reachable by OpenAI (e.g. local/staging site) or model without vision: retry text-only.
            return self::json($task, $system, $user . "\n(Image could not be analysed; use the text context only.)", $object_id, '');
        }
        if (is_wp_error($res)) {
            AISRM_Log::add('ai', $task . ':' . $model, $res->get_error_message(), 'error');
            return new WP_Error('aisrm_ai_api', 'OpenAI: ' . $res->get_error_message());
        }
        $in   = (int) ($res['usage']['prompt_tokens'] ?? 0);
        $out  = (int) ($res['usage']['completion_tokens'] ?? 0);
        $p    = AISRM_Settings::price_for($model);
        $cost = $p ? ($in * $p['in'] + $out * $p['out']) / 1000000 : 0;
        AISRM_Log::add('ai', $task . ':' . $model, $p ? 'ok' : 'ok (no price set for this model – cost unknown)', 'ok', $cost, $in, $out);

        return self::finish($task, $model, (string) ($res['choices'][0]['message']['content'] ?? ''), $object_id, $cost);
    }

    /** Decode the model's JSON answer and store it in the analysis history. */
    private static function finish($task, $model, $content, $object_id, $cost) {
        $content = trim((string) $content);
        if (strpos($content, '```') === 0) {
            $content = trim(preg_replace('/^```[a-z]*\s*|\s*```$/i', '', $content));
        }
        $data = json_decode($content, true);
        if (!is_array($data)) {
            return new WP_Error('aisrm_ai_parse', 'The AI response could not be read as JSON. Try again or choose another model.');
        }
        global $wpdb;
        $wpdb->insert(AISRM_Install::table('ai_history'), [
            'created_at' => current_time('mysql', true),
            'user_id'    => get_current_user_id(),
            'task'       => $task,
            'model'      => $model,
            'object_id'  => (int) $object_id,
            'response'   => wp_json_encode($data),
            'cost'       => $cost,
        ]);
        return $data;
    }

    public static function language() {
        return (string) AISRM_Settings::get('language', 'English');
    }

    /** SEO metadata suggestions for one post, optionally grounded with real GSC queries. */
    public static function suggest_meta($post_id) {
        $post = get_post($post_id);
        if (!$post) {
            return new WP_Error('aisrm_no_post', 'Content not found.');
        }
        $existing = [
            'title'       => get_post_meta($post_id, 'rank_math_title', true),
            'description' => get_post_meta($post_id, 'rank_math_description', true),
            'keyword'     => get_post_meta($post_id, 'rank_math_focus_keyword', true),
        ];
        $queries = '';
        if (AISRM_Google::is_connected() && AISRM_Settings::get('gsc_site')) {
            list($s, $e) = AISRM_Google::range(90);
            $rows = AISRM_Google::gsc_query(['query'], $s, $e, 15, [[
                'dimension' => 'page', 'operator' => 'equals', 'expression' => get_permalink($post_id),
            ]]);
            if (!is_wp_error($rows) && $rows) {
                $lines = [];
                foreach ($rows as $r) {
                    $lines[] = $r['keys'][0] . ' (clicks ' . (int) $r['clicks'] . ', impressions ' . (int) $r['impressions'] . ', pos ' . round($r['position'], 1) . ')';
                }
                $queries = "\nReal Google Search Console queries for this URL (last 90 days):\n- " . implode("\n- ", $lines);
            }
        }
        $system = 'You are a senior technical SEO specialist. Output language: ' . self::language() . '. JSON keys: seo_title (max 60 chars), meta_description (max 155 chars), focus_keyword, secondary_keywords (array), search_intent (informational|commercial|transactional|navigational), rationale (short), checklist (array of short strings).';
        $user   = 'Brand: ' . AISRM_Settings::get('brand') . "\nPage title: " . get_the_title($post_id) . "\nURL: " . get_permalink($post_id)
            . "\nExisting Rank Math metadata: " . wp_json_encode($existing) . $queries
            . "\nContent excerpt: " . wp_trim_words(wp_strip_all_tags(strip_shortcodes($post->post_content)), 1500, '');
        return self::json('meta', $system, $user, $post_id);
    }

    public static function suggest_alt($attachment_id) {
        $parent  = (int) wp_get_post_parent_id($attachment_id);
        $context = $parent ? get_the_title($parent) : '';
        $file    = basename((string) get_attached_file($attachment_id));
        $system  = 'You write concise, accessible image alternative text and SEO-friendly file names. Do not start with "image of". Output language: ' . self::language() . '. JSON keys: alt_text (max 125 chars), file_name (lowercase-hyphenated, no extension).';
        $user    = 'Title: ' . get_the_title($attachment_id) . '; caption: ' . wp_get_attachment_caption($attachment_id) . '; current file: ' . $file . '; used on page: ' . $context . '; website: ' . AISRM_Settings::get('brand');
        $img = wp_get_attachment_image_url($attachment_id, 'medium');
        $public = $img && !preg_match('#^https?://(localhost|127\.|10\.|192\.168\.)#', $img);
        return self::json('alt', $system, $user, $attachment_id, $public ? $img : '');
    }
}
