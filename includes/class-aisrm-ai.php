<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IN() placeholders are built dynamically.

/**
 * OpenAI client with per-task models, cost tracking, monthly budget and analysis history.
 */
final class AISRM_AI {

    const ENDPOINT = 'https://api.openai.com/v1/chat/completions';

    public static function is_configured() {
        return AISRM_Settings::secret_state('openai_key') === 'set';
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
        $key = AISRM_Settings::get_secret('openai_key');
        if (!$key) {
            return new WP_Error('aisrm_ai_key', 'Add your OpenAI API key in Settings → AI first.');
        }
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

        $content = $res['choices'][0]['message']['content'] ?? '';
        $data    = json_decode((string) $content, true);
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
