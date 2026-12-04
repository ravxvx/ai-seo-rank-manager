<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * WooCommerce SEO (loaded only when WooCommerce is active):
 * store audit, AI product/category metadata (pending changes), Product structured data completion
 * (merged into WooCommerce's own schema – no duplicate Product nodes), out-of-stock and deleted
 * product rules, GA4 e-commerce revenue, Merchant Center feed completeness (local check).
 */
final class AISRM_Woo {

    public static function active() {
        return class_exists('WooCommerce') && function_exists('wc_get_product');
    }

    public static function init() {
        if (!self::active()) {
            return;
        }
        add_filter('woocommerce_structured_data_product', [__CLASS__, 'complete_schema'], 20, 2);
        if (AISRM_Settings::get('woo_oos_rule') === 'noindex') {
            add_filter('rank_math/frontend/robots', [__CLASS__, 'rank_math_robots']);
            add_filter('wp_robots', [__CLASS__, 'wp_robots']);
        }
        if (AISRM_Settings::get('woo_deleted_rule') === 'redirect_category') {
            add_action('wp_trash_post', [__CLASS__, 'remember_trashed']);
            add_action('before_delete_post', [__CLASS__, 'remember_trashed']);
            add_action('template_redirect', [__CLASS__, 'redirect_deleted'], 1);
        }
    }

    /* ---------- Rules ---------- */

    private static function is_oos_product() {
        if (!is_singular('product')) {
            return false;
        }
        $p = wc_get_product(get_queried_object_id());
        return $p && !$p->is_in_stock();
    }

    public static function rank_math_robots($robots) {
        if (self::is_oos_product()) {
            $robots['index'] = 'noindex';
        }
        return $robots;
    }

    public static function wp_robots($robots) {
        if (!defined('RANK_MATH_VERSION') && self::is_oos_product()) {
            $robots['noindex'] = true;
        }
        return $robots;
    }

    public static function remember_trashed($post_id) {
        if (get_post_type($post_id) !== 'product') {
            return;
        }
        $path  = untrailingslashit((string) wp_parse_url(get_permalink($post_id), PHP_URL_PATH));
        $terms = get_the_terms($post_id, 'product_cat');
        $dest  = ($terms && !is_wp_error($terms)) ? get_term_link($terms[0]) : wc_get_page_permalink('shop');
        if (!$path || is_wp_error($dest)) {
            return;
        }
        $map          = (array) get_option('aisrm_woo_redirects', []);
        $path         = preg_replace('#__trashed$#', '', $path);
        $map[$path]   = $dest;
        update_option('aisrm_woo_redirects', array_slice($map, -2000, null, true), false);
    }

    public static function redirect_deleted() {
        if (!is_404()) {
            return;
        }
        $path = untrailingslashit((string) wp_parse_url(isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '', PHP_URL_PATH));
        $map  = (array) get_option('aisrm_woo_redirects', []);
        if ($path && isset($map[$path])) {
            wp_safe_redirect($map[$path], 301);
            exit;
        }
    }

    /* ---------- Structured data ---------- */

    public static function gtin($product) {
        if (method_exists($product, 'get_global_unique_id') && $product->get_global_unique_id()) {
            return (string) $product->get_global_unique_id();
        }
        foreach (['_gtin', '_ean', '_wpm_gtin_code', 'hwp_product_gtin', '_alg_ean', '_global_unique_id'] as $k) {
            $v = get_post_meta($product->get_id(), $k, true);
            if ($v) {
                return (string) $v;
            }
        }
        return '';
    }

    public static function brand($product) {
        foreach (['product_brand', 'pwb-brand', 'yith_product_brand', 'pa_brand'] as $tax) {
            if (taxonomy_exists($tax)) {
                $t = get_the_terms($product->get_id(), $tax);
                if ($t && !is_wp_error($t)) {
                    return $t[0]->name;
                }
            }
        }
        return '';
    }

    /** Add GTIN/brand/MPN to WooCommerce's own Product node when they exist in product data. */
    public static function complete_schema($markup, $product) {
        $gtin = self::gtin($product);
        if ($gtin && empty($markup['gtin']) && empty($markup['gtin13']) && empty($markup['gtin12']) && empty($markup['gtin8']) && empty($markup['gtin14'])) {
            $markup['gtin'] = $gtin;
        }
        $brand = self::brand($product);
        if ($brand && empty($markup['brand'])) {
            $markup['brand'] = ['@type' => 'Brand', 'name' => $brand];
        }
        if (empty($markup['mpn']) && $product->get_sku()) {
            $markup['mpn'] = $product->get_sku();
        }
        return $markup;
    }

    /* ---------- Audit ---------- */

    public static function audit($limit = 500) {
        $ids   = wc_get_products(['status' => 'publish', 'limit' => $limit, 'return' => 'ids', 'orderby' => 'date', 'order' => 'DESC']);
        $titles = [];
        $descs  = [];
        $rows   = [];
        $feed   = ['total' => 0, 'complete' => 0, 'missing' => []];
        foreach ($ids as $id) {
            $p = wc_get_product($id);
            if (!$p) {
                continue;
            }
            $issues = [];
            $desc   = trim(wp_strip_all_tags($p->get_description()));
            $short  = trim(wp_strip_all_tags($p->get_short_description()));
            if ($desc === '') {
                $issues[] = 'no_description';
            } elseif (str_word_count($desc) < 50 && mb_strlen($desc) < 300) {
                $issues[] = 'thin_description';
            }
            if ($short === '') {
                $issues[] = 'no_short_description';
            }
            if (!$p->get_image_id()) {
                $issues[] = 'no_image';
            } elseif (!get_post_meta($p->get_image_id(), '_wp_attachment_image_alt', true)) {
                $issues[] = 'image_no_alt';
            }
            if (!get_post_meta($id, 'rank_math_description', true)) {
                $issues[] = 'no_meta_description';
            }
            if ($p->get_price() === '') {
                $issues[] = 'no_price';
            }
            if (!$p->is_in_stock()) {
                $issues[] = 'out_of_stock';
            }
            $titles[mb_strtolower($p->get_name())][] = $id;
            if ($desc !== '') {
                $descs[md5($desc)][] = $id;
            }
            // Google Merchant Center required/strongly recommended attributes.
            $miss = [];
            if ($desc === '' && $short === '') {
                $miss[] = 'description';
            }
            if (!$p->get_image_id()) {
                $miss[] = 'image_link';
            }
            if ($p->get_price() === '') {
                $miss[] = 'price';
            }
            if (!self::gtin($p) && !$p->get_sku()) {
                $miss[] = 'gtin/mpn';
            }
            if (!self::brand($p)) {
                $miss[] = 'brand';
            }
            $feed['total']++;
            if (!$miss) {
                $feed['complete']++;
            }
            foreach ($miss as $m) {
                $feed['missing'][$m] = ($feed['missing'][$m] ?? 0) + 1;
            }
            $rows[$id] = ['id' => $id, 'name' => $p->get_name(), 'issues' => $issues, 'feed_missing' => $miss];
        }
        foreach ($titles as $group) {
            if (count($group) > 1) {
                foreach ($group as $id) {
                    $rows[$id]['issues'][] = 'duplicate_title';
                }
            }
        }
        foreach ($descs as $group) {
            if (count($group) > 1) {
                foreach ($group as $id) {
                    $rows[$id]['issues'][] = 'duplicate_description';
                }
            }
        }
        $cats = [];
        foreach (get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]) as $t) {
            $ci = [];
            if ((int) $t->count < 3) {
                $ci[] = 'thin_category';
            }
            if (trim(wp_strip_all_tags($t->description)) === '') {
                $ci[] = 'no_description';
            }
            if (!get_term_meta($t->term_id, 'rank_math_description', true)) {
                $ci[] = 'no_meta_description';
            }
            if ($ci) {
                $cats[] = ['id' => $t->term_id, 'name' => $t->name, 'count' => (int) $t->count, 'issues' => $ci];
            }
        }
        return ['products' => array_values($rows), 'categories' => $cats, 'feed' => $feed, 'checked' => count($ids)];
    }

    /* ---------- AI ---------- */

    public static function ai_product($product_id) {
        $p = wc_get_product($product_id);
        if (!$p) {
            return new WP_Error('aisrm_woo', 'Product not found.');
        }
        $attrs = [];
        foreach ($p->get_attributes() as $a) {
            $attrs[] = wc_attribute_label($a->get_name()) . ': ' . implode(', ', $a->is_taxonomy() ? wc_get_product_terms($product_id, $a->get_name(), ['fields' => 'names']) : $a->get_options());
        }
        $cats   = wp_list_pluck((array) get_the_terms($product_id, 'product_cat'), 'name');
        $system = 'You are an e-commerce SEO copywriter. Output language: ' . AISRM_AI::language() . '. Use only facts present in the product data – never invent specifications, materials, certifications or prices. JSON keys: seo_title (max 60), meta_description (max 155), focus_keyword, short_description (HTML <p>/<ul> allowed, max 60 words).';
        $user   = 'Brand/store: ' . AISRM_Settings::get('brand') . "\nProduct: " . $p->get_name() . "\nCategories: " . implode(', ', array_filter($cats)) . "\nPrice: " . wp_strip_all_tags(wc_price($p->get_price())) . "\nAttributes: " . implode('; ', $attrs) . "\nDescription: " . wp_trim_words(wp_strip_all_tags($p->get_description()), 600, '') . "\nCurrent short description: " . wp_strip_all_tags($p->get_short_description());
        $data   = AISRM_AI::json('content', $system, $user, $product_id);
        if (is_wp_error($data)) {
            return $data;
        }
        $made = 0;
        $map  = ['seo_title' => 'rank_math_title', 'meta_description' => 'rank_math_description', 'focus_keyword' => 'rank_math_focus_keyword', 'short_description' => 'post_excerpt'];
        foreach ($map as $k => $field) {
            if (!empty($data[$k]) && !is_wp_error(AISRM_Changes::propose('post', $product_id, $field, $data[$k], 'woo_ai', 'AI product SEO'))) {
                $made++;
            }
        }
        return ['created' => $made, 'data' => $data];
    }

    public static function ai_category($term_id) {
        $t = get_term($term_id, 'product_cat');
        if (!$t || is_wp_error($t)) {
            return new WP_Error('aisrm_woo', 'Category not found.');
        }
        $names  = wp_list_pluck(wc_get_products(['category' => [$t->slug], 'limit' => 20, 'status' => 'publish']), 'name');
        $system = 'You are an e-commerce SEO copywriter. Output language: ' . AISRM_AI::language() . '. Write a helpful category intro based only on the given products. JSON keys: seo_title (max 60), meta_description (max 155), description (HTML, 80-150 words, <p> only).';
        $user   = 'Store: ' . AISRM_Settings::get('brand') . "\nCategory: " . $t->name . "\nProducts in category: " . implode(', ', $names) . "\nCurrent description: " . wp_strip_all_tags($t->description);
        $data   = AISRM_AI::json('content', $system, $user, $term_id);
        if (is_wp_error($data)) {
            return $data;
        }
        $made = 0;
        foreach (['seo_title' => 'term:rank_math_title', 'meta_description' => 'term:rank_math_description', 'description' => 'term:description'] as $k => $field) {
            if (!empty($data[$k]) && !is_wp_error(AISRM_Changes::propose('term', $term_id, $field, $data[$k], 'woo_ai', 'AI category SEO'))) {
                $made++;
            }
        }
        return ['created' => $made, 'data' => $data];
    }

    /** Products in the same category that are not cross-linked (upsell/cross-sell or content links). */
    public static function related_suggestions($product_id, $max = 6) {
        $p = wc_get_product($product_id);
        if (!$p) {
            return [];
        }
        $linked = array_merge($p->get_upsell_ids(), $p->get_cross_sell_ids(), AISRM_Content::link_graph()['outbound'][$product_id] ?? []);
        $cats   = $p->get_category_ids();
        if (!$cats) {
            return [];
        }
        $slugs = [];
        foreach ($cats as $cid) {
            $term = get_term($cid, 'product_cat');
            if ($term && !is_wp_error($term)) {
                $slugs[] = $term->slug;
            }
        }
        $ids = wc_get_products(['status' => 'publish', 'limit' => 30, 'return' => 'ids', 'exclude' => array_merge([$product_id], $linked), 'category' => $slugs]);
        return array_slice($ids, 0, $max);
    }

    /**
     * GA4 e-commerce. Item-scoped metrics (itemRevenue) cannot be combined with session-scoped channel
     * dimensions in GA4, so per-product revenue covers all channels; organic revenue is reported as a total.
     */
    public static function ga4_ecommerce($days = 28) {
        $end   = gmdate('Y-m-d', strtotime('-1 day', current_time('timestamp')));
        $start = gmdate('Y-m-d', strtotime('-' . $days . ' days', current_time('timestamp')));
        $items = AISRM_Google::ga4_report(['itemName'], ['itemRevenue', 'itemsPurchased', 'itemsViewed'], $start, $end, 50, null, 'itemRevenue');
        if (is_wp_error($items)) {
            return $items;
        }
        $organic = AISRM_Google::ga4_report([], ['purchaseRevenue', 'ecommercePurchases', 'sessions'], $start, $end, 1, AISRM_Google::organic_filter());
        return ['period' => [$start, $end], 'items' => $items, 'organic' => is_wp_error($organic) ? ['error' => $organic->get_error_message()] : $organic];
    }
}
