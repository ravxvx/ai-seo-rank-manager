<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.

/**
 * Content intelligence: internal link graph, orphan pages, anchor suggestions, content decay (GSC),
 * topic clusters and content plan (AI grounded in real GSC/DataForSEO data), keyword gaps, briefs,
 * and on-page analysis for a single post.
 */
final class AISRM_Content {

    const GRAPH_KEY = 'aisrm_link_graph';

    public static function init() {
        add_action('save_post', [__CLASS__, 'invalidate'], 10, 2);
        add_action('deleted_post', [__CLASS__, 'invalidate']);
    }

    public static function invalidate($post_id = 0, $post = null) {
        if ($post && (wp_is_post_revision($post_id) || $post->post_status === 'auto-draft')) {
            return;
        }
        delete_transient(self::GRAPH_KEY);
        delete_transient('aisrm_metrics');
    }

    /** First focus keyword from Rank Math (comma-separated list). */
    public static function focus_keyword($post_id) {
        $kw = (string) get_post_meta($post_id, 'rank_math_focus_keyword', true);
        $kw = trim(explode(',', $kw)[0]);
        return $kw;
    }

    /**
     * Internal link graph built from post content. Cached until any post is saved.
     * @return array ['inbound' => [id => n], 'outbound' => [id => [target ids]], 'ids' => [...]]
     */
    public static function link_graph() {
        $cached = get_transient(self::GRAPH_KEY);
        if (is_array($cached)) {
            return $cached;
        }
        global $wpdb;
        $types = AISRM_Crawler::post_types();
        $ids   = array_map('intval', get_posts([
            'post_type'              => $types,
            'post_status'            => 'publish',
            'fields'                 => 'ids',
            'posts_per_page'         => 5000,
            'orderby'                => 'ID',
            'order'                  => 'ASC',
            'no_found_rows'          => true,
            'suppress_filters'       => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]));
        $path_to_id = [];
        foreach ($ids as $id) {
            $path = untrailingslashit((string) wp_parse_url(get_permalink($id), PHP_URL_PATH));
            $path_to_id[$path === '' ? '/' : $path] = $id;
        }
        $inbound  = array_fill_keys($ids, 0);
        $outbound = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $rows = get_posts([
                'post__in'               => $chunk,
                'post_type'              => $types,
                'post_status'            => 'publish',
                'posts_per_page'         => count($chunk),
                'orderby'                => 'post__in',
                'no_found_rows'          => true,
                'suppress_filters'       => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            ]);
            foreach ($rows as $r) {
                $targets = [];
                if (preg_match_all('#<a\s[^>]*href=["\']([^"\']+)["\']#i', $r->post_content, $m)) {
                    foreach ($m[1] as $href) {
                        $abs = WP_Http::make_absolute_url(html_entity_decode($href), home_url('/'));
                        if (!AISRM_Crawler::is_internal($abs)) {
                            continue;
                        }
                        $p = untrailingslashit((string) wp_parse_url($abs, PHP_URL_PATH));
                        $p = $p === '' ? '/' : $p;
                        if (isset($path_to_id[$p]) && $path_to_id[$p] !== (int) $r->ID) {
                            $targets[$path_to_id[$p]] = true;
                        }
                    }
                }
                $outbound[(int) $r->ID] = array_keys($targets);
                foreach ($outbound[(int) $r->ID] as $t) {
                    $inbound[$t]++;
                }
            }
        }
        $graph = ['inbound' => $inbound, 'outbound' => $outbound, 'ids' => $ids, 'built' => time()];
        set_transient(self::GRAPH_KEY, $graph, 12 * HOUR_IN_SECONDS);
        return $graph;
    }

    public static function orphans() {
        $g     = self::link_graph();
        $front = (int) get_option('page_on_front');
        $out   = [];
        foreach ($g['inbound'] as $id => $n) {
            if ($n === 0 && $id !== $front) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Insert a link around the first plain-text occurrence of $anchor (not inside an existing link,
     * heading, HTML tag, shortcode or block comment). Pure function, unit-tested.
     */
    public static function insert_link($content, $anchor, $url) {
        $anchor = trim((string) $anchor);
        if ($anchor === '') {
            return new WP_Error('aisrm_anchor', 'Empty anchor.');
        }
        $parts   = preg_split('/(<!--.*?-->|<[^>]+>|\[[^\]]+\])/s', (string) $content, -1, PREG_SPLIT_DELIM_CAPTURE);
        $in_a    = 0;
        $in_h    = 0;
        $pattern = '/(?<![\p{L}\p{N}])(' . preg_quote($anchor, '/') . ')(?![\p{L}\p{N}])/iu';
        foreach ($parts as $i => $part) {
            if ($part === '') {
                continue;
            }
            if ($part[0] === '<' || $part[0] === '[') {
                if (preg_match('#^<a[\s>]#i', $part)) {
                    $in_a++;
                } elseif (preg_match('#^</a>#i', $part)) {
                    $in_a = max(0, $in_a - 1);
                } elseif (preg_match('#^<h[1-6][\s>]#i', $part)) {
                    $in_h++;
                } elseif (preg_match('#^</h[1-6]>#i', $part)) {
                    $in_h = max(0, $in_h - 1);
                }
                continue;
            }
            if ($in_a || $in_h) {
                continue;
            }
            if (preg_match($pattern, $part)) {
                $parts[$i] = preg_replace($pattern, '<a href="' . esc_url($url) . '">$1</a>', $part, 1);
                return implode('', $parts);
            }
        }
        return new WP_Error('aisrm_anchor_missing', 'The anchor text was not found in a linkable position.');
    }

    /**
     * Outbound suggestions for a post: other posts whose focus keyword (or title) appears in this
     * post's text and that are not linked yet.
     */
    public static function link_suggestions($post_id, $max = 10) {
        $post = get_post($post_id);
        if (!$post) {
            return [];
        }
        $g      = self::link_graph();
        $linked = array_flip($g['outbound'][$post_id] ?? []);
        $text   = ' ' . mb_strtolower(wp_strip_all_tags(strip_shortcodes($post->post_content))) . ' ';
        $out    = [];
        foreach ($g['ids'] as $id) {
            if ($id === (int) $post_id || isset($linked[$id])) {
                continue;
            }
            $cands = array_filter([self::focus_keyword($id), mb_strtolower(get_the_title($id))]);
            foreach ($cands as $phrase) {
                $phrase = mb_strtolower(trim($phrase));
                if (mb_strlen($phrase) < 4 || mb_substr_count($phrase, ' ') > 6) {
                    continue;
                }
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/u', $text)) {
                    $out[] = ['target' => $id, 'anchor' => $phrase, 'target_inbound' => $g['inbound'][$id] ?? 0];
                    break;
                }
            }
        }
        // Prioritise targets that need links most (orphans first).
        usort($out, static function ($a, $b) { return $a['target_inbound'] <=> $b['target_inbound']; });
        return array_slice($out, 0, $max);
    }

    /** Inbound suggestions: posts that mention the target's keyword but do not link to it. */
    public static function inbound_suggestions($target_id, $max = 10) {
        global $wpdb;
        $phrase = mb_strtolower(self::focus_keyword($target_id) ?: get_the_title($target_id));
        if (mb_strlen($phrase) < 4) {
            return [];
        }
        $g    = self::link_graph();
        $like = '%' . $wpdb->esc_like($phrase) . '%';
        $ids  = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND ID <> %d AND post_content LIKE %s LIMIT 50", $target_id, $like));
        $out  = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if (!in_array($id, $g['ids'], true) || in_array($target_id, $g['outbound'][$id] ?? [], true)) {
                continue;
            }
            $out[] = ['source' => $id, 'target' => (int) $target_id, 'anchor' => $phrase];
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    /** Create a pending change that adds the link (approval required). */
    public static function propose_link($source_id, $target_id, $anchor) {
        $post = get_post($source_id);
        if (!$post) {
            return new WP_Error('aisrm_no_post', 'Source post not found.');
        }
        $new = self::insert_link($post->post_content, $anchor, get_permalink($target_id));
        if (is_wp_error($new)) {
            return $new;
        }
        return AISRM_Changes::propose('post', $source_id, 'post_content', $new, 'internal_link', sprintf('Link "%s" → %s', $anchor, get_the_title($target_id)));
    }

    /** Pages losing clicks/impressions in Search Console (current vs previous period). */
    public static function decay($days = 28, $min_prev_clicks = 10, $min_drop_pct = 25) {
        $cmp = AISRM_Google::gsc_compare('page', $days, 5000);
        if (is_wp_error($cmp)) {
            return $cmp;
        }
        $rows = [];
        foreach ($cmp['rows'] as $r) {
            if ($r['clicks_prev'] < $min_prev_clicks) {
                continue;
            }
            $pct = $r['clicks_pct'] ?? -100;
            if ($pct > -$min_drop_pct) {
                continue;
            }
            $r['post_id'] = url_to_postid($r['key']);
            $r['modified'] = $r['post_id'] ? get_post_modified_time('Y-m-d', true, $r['post_id']) : '';
            $rows[] = $r;
        }
        usort($rows, static function ($a, $b) { return $a['clicks_delta'] <=> $b['clicks_delta']; });
        return ['period' => $cmp['period'], 'previous' => $cmp['previous'], 'rows' => $rows];
    }

    /**
     * Topic clusters + content gaps + publication plan.
     * AI groups existing content and real GSC queries; planned keywords are then checked against
     * DataForSEO for real volume/difficulty (left empty if DataForSEO is not configured).
     */
    public static function build_clusters() {
        $posts = get_posts(['post_type' => ['post', 'page'], 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => 'modified', 'no_found_rows' => true]);
        if (!$posts) {
            return new WP_Error('aisrm_no_content', 'No published content to analyse.');
        }
        $lines = [];
        foreach ($posts as $p) {
            $lines[] = $p->ID . ' | ' . get_the_title($p) . ' | ' . self::focus_keyword($p->ID);
        }
        $queries = [];
        if (AISRM_Google::is_connected() && AISRM_Settings::get('gsc_site')) {
            list($s, $e) = AISRM_Google::range(90);
            $rows = AISRM_Google::gsc_query(['query'], $s, $e, 200);
            if (!is_wp_error($rows)) {
                foreach ($rows as $r) {
                    $queries[] = $r['keys'][0] . ' (' . (int) $r['impressions'] . ' impr, pos ' . round($r['position'], 1) . ')';
                }
            }
        }
        $system = 'You are an SEO content strategist. Output language: ' . AISRM_AI::language() . '. Group the site\'s existing content into topical clusters. JSON: {"clusters":[{"name":"","pillar_post_id":0 or null,"post_ids":[...],"summary":"","gaps":["missing subtopic", ...]}],"plan":[{"title":"","target_keyword":"","intent":"informational|commercial|transactional|navigational","cluster":"","reason":"","priority":1-3}]}. Use only post IDs from the list. Plan max 15 items, based on gaps and the real search queries given.';
        $user   = "Site: " . home_url() . "\nBrand: " . AISRM_Settings::get('brand') . "\nPosts (ID | title | focus keyword):\n" . implode("\n", $lines)
            . ($queries ? "\n\nReal Google Search Console queries (90 days):\n" . implode("\n", array_slice($queries, 0, 200)) : "\n\n(No Search Console data available.)");
        $data = AISRM_AI::json('content', $system, $user);
        if (is_wp_error($data)) {
            return $data;
        }
        $plan = isset($data['plan']) && is_array($data['plan']) ? $data['plan'] : [];
        $metrics_note = 'DataForSEO not configured – volumes not checked.';
        if ($plan && AISRM_DataForSEO::is_configured()) {
            $kw  = array_filter(array_map(static function ($p) { return $p['target_keyword'] ?? ''; }, $plan));
            $res = AISRM_DataForSEO::keyword_overview($kw);
            if (is_wp_error($res)) {
                $metrics_note = 'Volume check failed: ' . $res->get_error_message();
            } else {
                $map = [];
                foreach ($res as $r) {
                    $map[$r['keyword']] = $r;
                }
                foreach ($plan as &$p) {
                    $k = mb_strtolower(trim($p['target_keyword'] ?? ''));
                    $p['volume']     = $map[$k]['volume'] ?? null;
                    $p['difficulty'] = $map[$k]['difficulty'] ?? null;
                }
                unset($p);
                $metrics_note = 'Volumes and difficulty from DataForSEO.';
            }
        }
        $result = [
            'built'        => time(),
            'used_gsc'     => (bool) $queries,
            'clusters'     => isset($data['clusters']) && is_array($data['clusters']) ? $data['clusters'] : [],
            'plan'         => $plan,
            'metrics_note' => $metrics_note,
        ];
        update_option('aisrm_clusters', $result, false);
        AISRM_Log::add('admin', 'clusters_built', count($result['clusters']) . ' clusters');
        return $result;
    }

    /** AI article brief for a keyword, grounded in the live top-10 SERP when DataForSEO is available. */
    public static function brief($keyword) {
        $keyword = sanitize_text_field($keyword);
        $serp    = '';
        $metrics = null;
        if (AISRM_DataForSEO::is_configured()) {
            $s = AISRM_DataForSEO::serp_position($keyword);
            if (!is_wp_error($s)) {
                foreach ($s['serp_top'] as $t) {
                    $serp .= "\n" . $t['position'] . '. ' . $t['title'] . ' — ' . $t['url'];
                }
            }
            $m = AISRM_DataForSEO::keyword_overview([$keyword]);
            if (!is_wp_error($m) && $m) {
                $metrics = $m[0];
            }
        }
        $system = 'You are an SEO content strategist. Output language: ' . AISRM_AI::language() . '. JSON: {"title":"","seo_title":"","meta_description":"","search_intent":"","outline":[{"h2":"","points":[""]}],"faq":[{"q":"","a_hint":""}],"internal_link_ideas":[""],"word_count_hint":0}. Base the outline on the competing pages when given.';
        $user   = 'Keyword: ' . $keyword . ($serp ? "\nCurrent Google top 10:" . $serp : "\n(No live SERP data available.)") . "\nExisting site posts: " . implode('; ', array_map('get_the_title', array_slice(self::link_graph()['ids'], 0, 80)));
        $data   = AISRM_AI::json('content', $system, $user);
        if (is_wp_error($data)) {
            return $data;
        }
        $data['metrics'] = $metrics;
        $data['serp_used'] = $serp !== '';
        return $data;
    }

    /** Local on-page analysis (no API calls). */
    public static function analyse($post_id) {
        $post = get_post($post_id);
        if (!$post) {
            return new WP_Error('aisrm_no_post', 'Content not found.');
        }
        $kw     = mb_strtolower(self::focus_keyword($post_id));
        $title  = (string) get_post_meta($post_id, 'rank_math_title', true);
        $desc   = (string) get_post_meta($post_id, 'rank_math_description', true);
        $html   = (string) $post->post_content;
        $text   = wp_strip_all_tags(strip_shortcodes($html));
        $words  = count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY));
        $first  = mb_strtolower(mb_substr($text, 0, 600));
        $g      = self::link_graph();
        preg_match_all('#<img\s[^>]*>#i', $html, $imgs);
        $no_alt = 0;
        foreach ($imgs[0] as $img) {
            if (!preg_match('/\salt=["\'][^"\']+["\']/i', $img)) {
                $no_alt++;
            }
        }
        $checks = [];
        $add    = static function ($ok, $label, $level = 'warning') use (&$checks) {
            $checks[] = ['ok' => (bool) $ok, 'label' => $label, 'level' => $ok ? 'ok' : $level];
        };
        $add($kw !== '', 'Focus keyword is set in Rank Math', 'error');
        $add($title !== '', 'Custom SEO title is set (otherwise Rank Math template is used)', 'notice');
        $add($title === '' || mb_strlen($title) <= 60, 'SEO title is at most 60 characters', 'notice');
        $add($desc !== '', 'Meta description is set', 'warning');
        $add($desc === '' || (mb_strlen($desc) >= 70 && mb_strlen($desc) <= 160), 'Meta description length 70–160 characters', 'notice');
        if ($kw !== '') {
            $add(mb_strpos(mb_strtolower($title ?: get_the_title($post_id)), $kw) !== false, 'Focus keyword appears in the title');
            $add(mb_strpos($first, $kw) !== false, 'Focus keyword appears in the introduction');
            $add(mb_strpos(mb_strtolower($desc), $kw) !== false, 'Focus keyword appears in the meta description', 'notice');
        }
        $add($words >= 300, sprintf('Content length: %d words (300+ recommended)', $words), 'notice');
        $add(count($g['outbound'][$post_id] ?? []) > 0, sprintf('Internal links out: %d', count($g['outbound'][$post_id] ?? [])));
        $add(($g['inbound'][$post_id] ?? 0) > 0, sprintf('Internal links in: %d', $g['inbound'][$post_id] ?? 0));
        $add($no_alt === 0, sprintf('Images without ALT: %d', $no_alt), 'notice');
        $score = 0;
        foreach ($checks as $c) {
            $score += $c['ok'] ? 1 : 0;
        }
        return ['score' => (int) round($score / max(1, count($checks)) * 100), 'checks' => $checks, 'words' => $words, 'keyword' => $kw];
    }
}
