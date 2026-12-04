<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * WPML / Polylang integration: detects languages and translations, shows SEO coverage per language
 * and creates AI translations of Rank Math metadata as pending changes (never applied automatically).
 */
final class AISRM_Multilang {

    public static function provider() {
        if (function_exists('pll_get_post_translations') && function_exists('pll_languages_list')) {
            return 'polylang';
        }
        if (defined('ICL_SITEPRESS_VERSION') || has_filter('wpml_active_languages')) {
            return 'wpml';
        }
        return '';
    }

    /** code => name */
    public static function languages() {
        $p = self::provider();
        if ($p === 'polylang') {
            $codes = pll_languages_list(['fields' => 'slug']);
            $names = pll_languages_list(['fields' => 'name']);
            return array_combine($codes, $names) ?: [];
        }
        if ($p === 'wpml') {
            $out = [];
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML public API filter.
            foreach ((array) apply_filters('wpml_active_languages', null, ['skip_missing' => 0]) as $code => $l) {
                $out[$code] = $l['translated_name'] ?? $l['native_name'] ?? $code;
            }
            return $out;
        }
        return [];
    }

    public static function post_language($post_id) {
        $p = self::provider();
        if ($p === 'polylang') {
            return (string) pll_get_post_language($post_id, 'slug');
        }
        if ($p === 'wpml') {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML public API filter.
            $d = apply_filters('wpml_post_language_details', null, $post_id);
            return is_array($d) ? (string) ($d['language_code'] ?? '') : '';
        }
        return '';
    }

    /** lang => post_id (including the post itself). */
    public static function translations($post_id) {
        $p = self::provider();
        if ($p === 'polylang') {
            return array_map('intval', (array) pll_get_post_translations($post_id));
        }
        if ($p === 'wpml') {
            $type = 'post_' . get_post_type($post_id);
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML public API filter.
            $trid = apply_filters('wpml_element_trid', null, $post_id, $type);
            $out  = [];
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML public API filter.
            foreach ((array) apply_filters('wpml_get_element_translations', null, $trid, $type) as $code => $t) {
                $out[$code] = (int) $t->element_id;
            }
            return $out;
        }
        return [];
    }

    /** SEO metadata coverage per language. */
    public static function coverage() {
        $langs = self::languages();
        if (!$langs) {
            return [];
        }
        $posts = get_posts(['post_type' => ['post', 'page'], 'post_status' => 'publish', 'numberposts' => 1000, 'fields' => 'ids', 'no_found_rows' => true, 'suppress_filters' => false, 'lang' => '']);
        $out   = [];
        foreach ($langs as $code => $name) {
            $out[$code] = ['name' => $name, 'total' => 0, 'title' => 0, 'desc' => 0, 'keyword' => 0];
        }
        foreach ($posts as $id) {
            $l = self::post_language($id);
            if (!isset($out[$l])) {
                continue;
            }
            $out[$l]['total']++;
            $out[$l]['title']   += get_post_meta($id, 'rank_math_title', true) !== '' ? 1 : 0;
            $out[$l]['desc']    += get_post_meta($id, 'rank_math_description', true) !== '' ? 1 : 0;
            $out[$l]['keyword'] += get_post_meta($id, 'rank_math_focus_keyword', true) !== '' ? 1 : 0;
        }
        return $out;
    }

    /**
     * Translate the source post's SEO title/description/focus keyword into every linked translation
     * that lacks them (or all, with $overwrite). Creates pending changes.
     */
    public static function translate_meta($source_id, $overwrite = false) {
        $tr = self::translations($source_id);
        if (count($tr) < 2) {
            return new WP_Error('aisrm_ml', 'This post has no linked translations.');
        }
        $src_lang = self::post_language($source_id);
        $langs    = self::languages();
        $src      = [
            'seo_title'        => (string) get_post_meta($source_id, 'rank_math_title', true),
            'meta_description' => (string) get_post_meta($source_id, 'rank_math_description', true),
            'focus_keyword'    => AISRM_Content::focus_keyword($source_id),
        ];
        if (!array_filter($src)) {
            return new WP_Error('aisrm_ml', 'The source post has no SEO metadata to translate.');
        }
        $created = 0;
        $errors  = [];
        foreach ($tr as $lang => $tid) {
            if ($tid === (int) $source_id) {
                continue;
            }
            $target_name = $langs[$lang] ?? $lang;
            $system = 'You localise SEO metadata. Translate naturally into ' . $target_name . ' (language code ' . $lang . '), adapting the keyword to how people actually search in that language. Keep {brand} and Rank Math variables like %title% unchanged. JSON keys: seo_title (max 60 chars), meta_description (max 155 chars), focus_keyword.';
            $user   = 'Source language: ' . ($langs[$src_lang] ?? $src_lang) . "\nTarget page title: " . get_the_title($tid) . "\nSource metadata: " . wp_json_encode($src, JSON_UNESCAPED_UNICODE);
            $data   = AISRM_AI::json('translation', $system, $user, $tid);
            if (is_wp_error($data)) {
                $errors[] = $lang . ': ' . $data->get_error_message();
                continue;
            }
            $map = ['seo_title' => 'rank_math_title', 'meta_description' => 'rank_math_description', 'focus_keyword' => 'rank_math_focus_keyword'];
            foreach ($map as $k => $field) {
                if (empty($data[$k]) || $src[$k] === '') {
                    continue;
                }
                if (!$overwrite && (string) get_post_meta($tid, $field, true) !== '') {
                    continue;
                }
                $r = AISRM_Changes::propose('post', $tid, $field, $data[$k], 'translation', 'Translated from #' . $source_id . ' (' . $src_lang . ' → ' . $lang . ')');
                if (!is_wp_error($r)) {
                    $created++;
                }
            }
        }
        return ['created' => $created, 'errors' => $errors];
    }
}
