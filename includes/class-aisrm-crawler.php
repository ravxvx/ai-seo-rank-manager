<?php
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads/writes the plugin's own custom tables; results are cached where reused.

/**
 * Site crawler: status codes, redirect chains, canonicals, robots/noindex, titles, descriptions,
 * H1s, thin content, broken internal and external links, orphan pages, sitemap coverage.
 * Runs in small batches in the background (and while the Technical SEO page is open).
 */
final class AISRM_Crawler {

    const EXTERNAL_DEPTH = 255;
    const MAX_EXTERNAL   = 300;

    private static function t() {
        return AISRM_Install::table('crawl');
    }

    public static function current_run() {
        return (string) get_option('aisrm_crawl_run', '');
    }

    public static function start() {
        global $wpdb;
        $run   = gmdate('YmdHis');
        $prev  = self::current_run();
        $limit = (int) AISRM_Settings::get('crawl_limit', 500);
        update_option('aisrm_crawl_prev_run', $prev, false);
        update_option('aisrm_crawl_run', $run, false);
        update_option('aisrm_crawl_state', ['run' => $run, 'status' => 'running', 'started' => time(), 'finished' => 0], false);

        $seeds = [home_url('/')];
        $sitemap = self::sitemap_urls($limit);
        update_option('aisrm_crawl_sitemap_' . $run, array_map('md5', array_map([__CLASS__, 'normalise'], $sitemap)), false);
        $seeds = array_merge($seeds, $sitemap);

        // Also seed every published post/page (cheap ID-only query) so pages missing from the sitemap are found.
        $ids = get_posts(['post_type' => self::post_types(), 'post_status' => 'publish', 'numberposts' => $limit, 'fields' => 'ids', 'no_found_rows' => true, 'orderby' => 'ID']);
        foreach ($ids as $id) {
            $seeds[] = get_permalink($id);
        }
        $n = 0;
        foreach (array_unique(array_map([__CLASS__, 'normalise'], $seeds)) as $url) {
            if ($n >= $limit) {
                break;
            }
            if (self::queue($run, $url, 0)) {
                $n++;
            }
        }
        // Keep only the last 3 runs.
        $runs = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT run_id FROM %i ORDER BY run_id DESC', self::t()));
        foreach (array_slice($runs, 3) as $old) {
            $wpdb->delete(self::t(), ['run_id' => $old]);
            delete_option('aisrm_crawl_sitemap_' . $old);
            delete_option('aisrm_crawl_summary_' . $old);
        }
        AISRM_Log::add('admin', 'crawl_started', sprintf('Run %s, %d URLs queued', $run, $n));
        AISRM_Jobs::enqueue('aisrm_job_crawl');
        return $run;
    }

    public static function post_types() {
        $types = get_post_types(['public' => true], 'names');
        unset($types['attachment']);
        return array_values($types);
    }

    public static function normalise($url) {
        $url = preg_replace('/#.*$/', '', trim((string) $url));
        return $url;
    }

    public static function is_internal($url) {
        $h1 = preg_replace('/^www\./', '', (string) wp_parse_url($url, PHP_URL_HOST));
        $h2 = preg_replace('/^www\./', '', (string) wp_parse_url(home_url(), PHP_URL_HOST));
        return $h1 !== '' && strcasecmp($h1, $h2) === 0;
    }

    private static function queue($run, $url, $depth) {
        global $wpdb;
        if (strlen($url) > 255) {
            return false;
        }
        return (bool) $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (run_id, url, url_hash, state, depth) VALUES (%s, %s, %s, %s, %d)', self::t(),
            $run, $url, md5($url), 'queued', $depth
        ));
    }

    /**
     * Sitemap index URLs, asked from the plugins that generate them (never guessed paths):
     * Rank Math's sitemap router when Rank Math sitemaps are active, then the WordPress core sitemaps API.
     */
    public static function sitemap_index_urls() {
        $out = [];
        if (class_exists('\\RankMath\\Sitemap\\Router') && method_exists('\\RankMath\\Sitemap\\Router', 'get_base_url')) {
            $out[] = \RankMath\Sitemap\Router::get_base_url('sitemap_index.xml');
        }
        if (function_exists('wp_sitemaps_get_server')) {
            $server = wp_sitemaps_get_server();
            if ($server && method_exists($server, 'sitemaps_enabled') && $server->sitemaps_enabled() && isset($server->index)) {
                $out[] = $server->index->get_index_url();
            }
        }
        return array_values(array_unique(array_filter(array_map('esc_url_raw', $out))));
    }

    /** robots.txt always lives at the root of the host, even when WordPress is installed in a sub-directory. */
    public static function robots_url() {
        $p    = wp_parse_url(home_url());
        $port = isset($p['port']) ? ':' . (int) $p['port'] : '';
        return esc_url_raw(($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . $port . '/robots.txt');
    }

    /** URLs listed in the sitemap index (see sitemap_index_urls()). */
    public static function sitemap_urls($limit = 1000) {
        $candidates = self::sitemap_index_urls();
        $urls       = [];
        foreach ($candidates as $c) {
            $urls = self::parse_sitemap($c, $limit, 0);
            if ($urls) {
                break;
            }
        }
        return array_slice(array_unique($urls), 0, $limit);
    }

    private static function parse_sitemap($url, $limit, $level) {
        if ($level > 2) {
            return [];
        }
        $res = wp_remote_get($url, ['timeout' => 20, 'redirection' => 3]);
        if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) {
            return [];
        }
        $body = wp_remote_retrieve_body($res);
        if (!preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?\s*</loc>#i', $body, $m)) {
            return [];
        }
        $out = [];
        $is_index = stripos($body, '<sitemapindex') !== false;
        foreach ($m[1] as $loc) {
            $loc = html_entity_decode(trim($loc));
            if ($is_index) {
                $out = array_merge($out, self::parse_sitemap($loc, $limit - count($out), $level + 1));
            } else {
                $out[] = $loc;
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Fetch with manual redirect following so the full chain is recorded.
     * @return array status, final_url, chain[], headers, body, ms, error
     */
    public static function fetch($url, $method = 'GET') {
        $chain = [];
        $cur   = $url;
        $t0    = microtime(true);
        for ($i = 0; $i < 6; $i++) {
            $res = wp_remote_request($cur, [
                'method'      => $method,
                'timeout'     => 20,
                'redirection' => 0,
                'user-agent'  => 'Mozilla/5.0 (compatible; AISRM-Crawler/' . AISRM_VERSION . '; +' . home_url('/') . ')',
                'limit_response_size' => 2 * MB_IN_BYTES,
            ]);
            if (is_wp_error($res)) {
                return ['status' => 0, 'final_url' => $cur, 'chain' => $chain, 'headers' => [], 'body' => '', 'ms' => (int) ((microtime(true) - $t0) * 1000), 'error' => $res->get_error_message()];
            }
            $code = (int) wp_remote_retrieve_response_code($res);
            if ($method === 'HEAD' && in_array($code, [403, 405, 501], true)) {
                return self::fetch($cur, 'GET');
            }
            if ($code >= 300 && $code < 400) {
                $loc = wp_remote_retrieve_header($res, 'location');
                if (!$loc) {
                    break;
                }
                $next    = WP_Http::make_absolute_url($loc, $cur);
                $chain[] = ['url' => $cur, 'status' => $code];
                if (in_array($next, array_column($chain, 'url'), true)) {
                    return ['status' => $code, 'final_url' => $next, 'chain' => $chain, 'headers' => [], 'body' => '', 'ms' => (int) ((microtime(true) - $t0) * 1000), 'error' => 'Redirect loop'];
                }
                $cur = $next;
                continue;
            }
            return [
                'status'    => $code,
                'final_url' => $cur,
                'chain'     => $chain,
                'headers'   => wp_remote_retrieve_headers($res),
                'body'      => $method === 'GET' ? wp_remote_retrieve_body($res) : '',
                'ms'        => (int) ((microtime(true) - $t0) * 1000),
                'error'     => '',
            ];
        }
        return ['status' => 0, 'final_url' => $cur, 'chain' => $chain, 'headers' => [], 'body' => '', 'ms' => (int) ((microtime(true) - $t0) * 1000), 'error' => 'Too many redirects'];
    }

    /** Parse an HTML document into SEO facts. Pure function (unit-tested). */
    public static function parse_html($html, $base_url) {
        $out = ['title' => '', 'description' => '', 'canonical' => '', 'robots' => '', 'h1' => 0, 'words' => 0, 'links' => [], 'external' => [], 'images_no_alt' => 0, 'mixed' => 0];
        if (trim($html) === '') {
            return $out;
        }
        $prev = libxml_use_internal_errors(true);
        $doc  = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $xp = new DOMXPath($doc);

        $t = $xp->query('//title');
        if ($t && $t->length) {
            $out['title'] = trim(preg_replace('/\s+/u', ' ', $t->item(0)->textContent));
        }
        foreach ($xp->query('//meta[@name]') as $m) {
            $name = strtolower($m->getAttribute('name'));
            if ($name === 'description') {
                $out['description'] = trim($m->getAttribute('content'));
            } elseif ($name === 'robots') {
                $out['robots'] = strtolower(trim($m->getAttribute('content')));
            }
        }
        foreach ($xp->query('//link[@rel]') as $l) {
            if (strtolower($l->getAttribute('rel')) === 'canonical') {
                $out['canonical'] = WP_Http::make_absolute_url($l->getAttribute('href'), $base_url);
            }
        }
        $out['h1'] = $xp->query('//h1')->length;
        foreach ($xp->query('//script|//style|//noscript') as $n) {
            $n->parentNode->removeChild($n);
        }
        $body = $xp->query('//body');
        $text = $body && $body->length ? $body->item(0)->textContent : '';
        $out['words'] = count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY));

        $https = stripos($base_url, 'https://') === 0;
        foreach ($xp->query('//a[@href]') as $a) {
            $href = trim($a->getAttribute('href'));
            if ($href === '' || preg_match('#^(mailto:|tel:|javascript:|\#|data:)#i', $href)) {
                continue;
            }
            $abs = self::normalise(WP_Http::make_absolute_url($href, $base_url));
            if (!preg_match('#^https?://#i', $abs)) {
                continue;
            }
            if (self::is_internal($abs)) {
                $out['links'][$abs] = trim(preg_replace('/\s+/u', ' ', $a->textContent));
            } else {
                $out['external'][$abs] = true;
            }
        }
        foreach ($xp->query('//img') as $img) {
            if (!$img->hasAttribute('alt')) {
                $out['images_no_alt']++;
            }
            if ($https && stripos($img->getAttribute('src'), 'http://') === 0) {
                $out['mixed']++;
            }
        }
        $out['external'] = array_keys($out['external']);
        return $out;
    }

    /**
     * Process $n queued URLs of the current run.
     * @return bool true if work remains.
     */
    public static function process_batch($n = 5) {
        global $wpdb;
        $run = self::current_run();
        if (!$run) {
            return false;
        }
        // One batch at a time (background job and the open admin page may both call this).
        if (get_transient('aisrm_crawl_lock')) {
            return true;
        }
        set_transient('aisrm_crawl_lock', 1, 60);
        $limit = (int) AISRM_Settings::get('crawl_limit', 500);
        $rows  = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i' . " WHERE run_id = %s AND state = 'queued' ORDER BY depth ASC, id ASC LIMIT %d", self::t(), $run, $n));
        if (!$rows) {
            // Rows left in "working" belong to a batch that died (timeout); retry them once more.
            $stale = (int) $wpdb->query($wpdb->prepare('UPDATE %i' . " SET state = 'queued' WHERE run_id = %s AND state = 'working'", self::t(), $run));
            delete_transient('aisrm_crawl_lock');
            if ($stale > 0 && !get_option('aisrm_crawl_retry_' . $run)) {
                update_option('aisrm_crawl_retry_' . $run, 1, false);
                return true;
            }
            $wpdb->query($wpdb->prepare('UPDATE %i' . " SET state = 'done', status_code = 0, issues = %s WHERE run_id = %s AND state = 'queued'", self::t(), wp_json_encode([['code' => 'unreachable', 'level' => 'error', 'msg' => 'Timed out twice while crawling']]), $run));
            delete_option('aisrm_crawl_retry_' . $run);
            self::finalize($run);
            return false;
        }
        $deadline = time() + 20;
        foreach ($rows as $r) {
            if (time() > $deadline) {
                break;
            }
            $wpdb->update(self::t(), ['state' => 'working'], ['id' => $r->id]);
            if ((int) $r->depth === self::EXTERNAL_DEPTH) {
                $f = self::fetch($r->url, 'HEAD');
                $wpdb->update(self::t(), [
                    'state'       => 'done',
                    'status_code' => $f['status'],
                    'final_url'   => substr($f['final_url'], 0, 255),
                    'issues'      => wp_json_encode(self::external_issues($f)),
                    'crawled_at'  => current_time('mysql', true),
                ], ['id' => $r->id]);
                continue;
            }
            $f      = self::fetch($r->url);
            $p      = ($f['status'] >= 200 && $f['status'] < 300 && stripos((string) ($f['headers']['content-type'] ?? 'text/html'), 'html') !== false) ? self::parse_html($f['body'], $f['final_url']) : self::parse_html('', $r->url);
            $xrobot = is_object($f['headers']) || is_array($f['headers']) ? strtolower((string) ($f['headers']['x-robots-tag'] ?? '')) : '';
            $robots = trim($p['robots'] . ($xrobot ? ' ' . $xrobot : ''));
            $issues = self::issues($r->url, $f, $p, $robots);

            $wpdb->update(self::t(), [
                'state'            => 'done',
                'status_code'      => $f['status'],
                'final_url'        => substr($f['final_url'], 0, 255),
                'redirect_chain'   => $f['chain'] ? wp_json_encode($f['chain']) : null,
                'canonical'        => substr($p['canonical'], 0, 255),
                'robots'           => substr($robots, 0, 100),
                'title'            => mb_substr($p['title'], 0, 255),
                'meta_description' => $p['description'],
                'h1_count'         => min(255, $p['h1']),
                'word_count'       => $p['words'],
                'load_ms'          => $f['ms'],
                'internal_links'   => wp_json_encode(array_slice(array_keys($p['links']), 0, 400)),
                'issues'           => wp_json_encode($issues),
                'crawled_at'       => current_time('mysql', true),
            ], ['id' => $r->id]);

            // Discover new internal URLs (same host, no query-string explosions).
            $count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE run_id = %s AND depth < %d', self::t(), $run, self::EXTERNAL_DEPTH));
            foreach (array_keys($p['links']) as $link) {
                if ($count >= $limit) {
                    break;
                }
                if (strpos($link, '?') !== false || preg_match('#/(wp-admin|wp-login\.php|wp-json|feed)(/|$)#', $link) || preg_match('#\.(jpe?g|png|gif|webp|avif|svg|pdf|zip|mp4|css|js)$#i', $link)) {
                    continue;
                }
                if (self::queue($run, $link, (int) $r->depth + 1)) {
                    $count++;
                }
            }
            $ext = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE run_id = %s AND depth = %d', self::t(), $run, self::EXTERNAL_DEPTH));
            foreach ($p['external'] as $link) {
                if ($ext >= self::MAX_EXTERNAL) {
                    break;
                }
                if (self::queue($run, $link, self::EXTERNAL_DEPTH)) {
                    $ext++;
                }
            }
        }
        delete_transient('aisrm_crawl_lock');
        return true;
    }

    private static function external_issues($f) {
        if ($f['status'] === 0) {
            return [['code' => 'external_unreachable', 'level' => 'warning', 'msg' => 'External link unreachable: ' . $f['error']]];
        }
        if ($f['status'] >= 400) {
            return [['code' => 'external_broken', 'level' => 'error', 'msg' => 'External link returns HTTP ' . $f['status']]];
        }
        return [];
    }

    private static function issues($url, $f, $p, $robots) {
        $i   = [];
        $add = static function ($code, $level, $msg) use (&$i) {
            $i[] = ['code' => $code, 'level' => $level, 'msg' => $msg];
        };
        if ($f['status'] === 0) {
            $add('unreachable', 'error', 'Could not fetch: ' . $f['error']);
            return $i;
        }
        if ($f['status'] >= 500) {
            $add('server_error', 'error', 'Server error HTTP ' . $f['status']);
        } elseif ($f['status'] === 404 || $f['status'] === 410) {
            $add('not_found', 'error', 'Page not found (HTTP ' . $f['status'] . ')');
        } elseif ($f['status'] >= 400) {
            $add('client_error', 'error', 'HTTP ' . $f['status']);
        }
        if (count($f['chain']) > 1) {
            $add('redirect_chain', 'warning', sprintf('Redirect chain with %d hops', count($f['chain'])));
        } elseif (count($f['chain']) === 1) {
            $add('redirect', 'notice', 'Redirects (' . $f['chain'][0]['status'] . ') to ' . $f['final_url']);
        }
        if ($f['error'] === 'Redirect loop') {
            $add('redirect_loop', 'error', 'Redirect loop');
        }
        if ($f['status'] < 200 || $f['status'] >= 300) {
            return $i;
        }
        if ($p['title'] === '') {
            $add('missing_title', 'error', 'Missing <title>');
        } elseif (mb_strlen($p['title']) > 65) {
            $add('long_title', 'notice', 'Title longer than 65 characters (' . mb_strlen($p['title']) . ')');
        } elseif (mb_strlen($p['title']) < 15) {
            $add('short_title', 'notice', 'Very short title');
        }
        if ($p['description'] === '') {
            $add('missing_description', 'warning', 'Missing meta description');
        } elseif (mb_strlen($p['description']) > 165) {
            $add('long_description', 'notice', 'Meta description longer than 165 characters');
        }
        if ($p['h1'] === 0) {
            $add('missing_h1', 'warning', 'No H1 heading');
        } elseif ($p['h1'] > 1) {
            $add('multiple_h1', 'notice', $p['h1'] . ' H1 headings');
        }
        if ($p['canonical'] === '') {
            $add('missing_canonical', 'notice', 'No canonical tag');
        } elseif (untrailingslashit($p['canonical']) !== untrailingslashit($f['final_url'])) {
            $add('canonicalised', 'notice', 'Canonical points to another URL: ' . $p['canonical']);
        }
        if (strpos($robots, 'noindex') !== false) {
            $add('noindex', 'warning', 'Page is noindex');
        }
        if ($p['words'] < 250) {
            $add('thin_content', 'notice', 'Thin content (' . $p['words'] . ' words)');
        }
        if ($f['ms'] > 2500) {
            $add('slow', 'warning', 'Slow server response (' . $f['ms'] . ' ms)');
        }
        if ($p['images_no_alt'] > 0) {
            $add('img_alt', 'notice', $p['images_no_alt'] . ' image(s) without ALT attribute');
        }
        if ($p['mixed'] > 0) {
            $add('mixed_content', 'warning', $p['mixed'] . ' image(s) loaded over http:// on an https page');
        }
        return $i;
    }

    /** Post-crawl analysis: broken internal links, orphans, duplicates, sitemap coverage. */
    public static function finalize($run) {
        global $wpdb;
        $state = get_option('aisrm_crawl_state', []);
        if (($state['status'] ?? '') === 'done' && ($state['run'] ?? '') === $run) {
            return;
        }
        $rows   = $wpdb->get_results($wpdb->prepare('SELECT id, url, status_code, final_url, title, meta_description, robots, internal_links, issues FROM %i WHERE run_id = %s AND depth < %d', self::t(), $run, self::EXTERNAL_DEPTH));
        $status = [];
        $inlinks = [];
        $titles = [];
        $descs  = [];
        foreach ($rows as $r) {
            $status[$r->url] = (int) $r->status_code;
        }
        $broken_refs = [];
        foreach ($rows as $r) {
            foreach ((array) json_decode((string) $r->internal_links, true) as $l) {
                if ($l === $r->url) {
                    continue;
                }
                $inlinks[$l] = ($inlinks[$l] ?? 0) + 1;
                if (isset($status[$l]) && ($status[$l] >= 400 || $status[$l] === 0)) {
                    $broken_refs[$r->id][] = $l;
                }
            }
            if ((int) $r->status_code === 200 && strpos((string) $r->robots, 'noindex') === false) {
                if ($r->title !== '') {
                    $titles[$r->title][] = $r->id;
                }
                if ($r->meta_description !== '' && $r->meta_description !== null) {
                    $descs[md5($r->meta_description)][] = $r->id;
                }
            }
        }
        $sitemap = array_flip((array) get_option('aisrm_crawl_sitemap_' . $run, []));
        foreach ($rows as $r) {
            $issues = (array) json_decode((string) $r->issues, true);
            if (!empty($broken_refs[$r->id])) {
                $issues[] = ['code' => 'broken_internal_links', 'level' => 'error', 'msg' => 'Links to broken internal URL(s): ' . implode(', ', array_slice($broken_refs[$r->id], 0, 5))];
            }
            if ((int) $r->status_code === 200 && empty($inlinks[$r->url]) && untrailingslashit($r->url) !== untrailingslashit(home_url())) {
                $issues[] = ['code' => 'orphan', 'level' => 'warning', 'msg' => 'Orphan page: no internal links point here'];
            }
            if ($r->title !== '' && isset($titles[$r->title]) && count($titles[$r->title]) > 1) {
                $issues[] = ['code' => 'duplicate_title', 'level' => 'warning', 'msg' => 'Duplicate title shared with ' . (count($titles[$r->title]) - 1) . ' other page(s)'];
            }
            if ($r->meta_description && isset($descs[md5($r->meta_description)]) && count($descs[md5($r->meta_description)]) > 1) {
                $issues[] = ['code' => 'duplicate_description', 'level' => 'notice', 'msg' => 'Duplicate meta description'];
            }
            $in_sitemap = isset($sitemap[md5($r->url)]);
            if ($sitemap && (int) $r->status_code === 200 && !$in_sitemap && strpos((string) $r->robots, 'noindex') === false) {
                $issues[] = ['code' => 'not_in_sitemap', 'level' => 'notice', 'msg' => 'Indexable page missing from the XML sitemap'];
            }
            if ($in_sitemap && ((int) $r->status_code !== 200 || strpos((string) $r->robots, 'noindex') !== false)) {
                $issues[] = ['code' => 'bad_sitemap_entry', 'level' => 'warning', 'msg' => 'In sitemap but not indexable (redirect, error or noindex)'];
            }
            $wpdb->update(self::t(), ['issues' => wp_json_encode($issues)], ['id' => $r->id]);
        }
        update_option('aisrm_crawl_summary_' . $run, self::summarise($run), false);
        update_option('aisrm_crawl_state', array_merge($state, ['run' => $run, 'status' => 'done', 'finished' => time()]), false);
        AISRM_Log::add('admin', 'crawl_finished', sprintf('Run %s, %d URLs', $run, count($rows)));
    }

    public static function summarise($run) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT status_code, depth, issues FROM %i' . " WHERE run_id = %s AND state = 'done'", self::t(), $run));
        $s    = ['pages' => 0, 'external' => 0, 'by_code' => [], 'by_level' => ['error' => 0, 'warning' => 0, 'notice' => 0], 'status' => ['2xx' => 0, '3xx' => 0, '4xx' => 0, '5xx' => 0, 'fail' => 0]];
        foreach ($rows as $r) {
            if ((int) $r->depth === self::EXTERNAL_DEPTH) {
                $s['external']++;
            } else {
                $s['pages']++;
                $c = (int) $r->status_code;
                $k = $c === 0 ? 'fail' : (floor($c / 100) . 'xx');
                if (isset($s['status'][$k])) {
                    $s['status'][$k]++;
                }
            }
            foreach ((array) json_decode((string) $r->issues, true) as $i) {
                $s['by_code'][$i['code']] = ($s['by_code'][$i['code']] ?? 0) + 1;
                $s['by_level'][$i['level']] = ($s['by_level'][$i['level']] ?? 0) + 1;
            }
        }
        $total = max(1, $s['pages']);
        $s['health'] = (int) max(0, round(100 - ($s['by_level']['error'] * 4 + $s['by_level']['warning'] * 1.5 + $s['by_level']['notice'] * 0.3) / $total * 10));
        return $s;
    }

    public static function state() {
        global $wpdb;
        $state = get_option('aisrm_crawl_state', []);
        if (!empty($state['run'])) {
            $counts = $wpdb->get_results($wpdb->prepare('SELECT state, COUNT(*) n FROM %i WHERE run_id = %s GROUP BY state', self::t(), $state['run']), OBJECT_K);
            $state['queued'] = isset($counts['queued']) ? (int) $counts['queued']->n : 0;
            $state['done']   = isset($counts['done']) ? (int) $counts['done']->n : 0;
            $state['working'] = isset($counts['working']) ? (int) $counts['working']->n : 0;
        }
        return $state;
    }

    /** Pages of the current run with issues, optionally filtered by issue code. */
    public static function issues_list($code = '', $limit = 200) {
        global $wpdb;
        $run  = self::current_run();
        $rows = $wpdb->get_results($wpdb->prepare('SELECT url, status_code, depth, title, word_count, load_ms, redirect_chain, canonical, issues FROM %i' . " WHERE run_id = %s AND state = 'done' AND issues IS NOT NULL AND issues <> '[]' ORDER BY status_code DESC, id ASC", self::t(), $run));
        $out  = [];
        foreach ($rows as $r) {
            $iss = (array) json_decode((string) $r->issues, true);
            if ($code) {
                $iss = array_values(array_filter($iss, static function ($i) use ($code) { return $i['code'] === $code; }));
            }
            if ($iss) {
                $r->issues = $iss;
                $out[]     = $r;
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** robots.txt checks. */
    public static function robots_check() {
        $res = wp_remote_get(self::robots_url(), ['timeout' => 15]);
        if (is_wp_error($res)) {
            return ['ok' => false, 'msg' => 'robots.txt could not be fetched: ' . $res->get_error_message()];
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        $body = wp_remote_retrieve_body($res);
        $out  = ['ok' => $code === 200, 'code' => $code, 'body' => mb_substr($body, 0, 3000), 'warnings' => []];
        if (preg_match('#^\s*Disallow:\s*/\s*$#mi', $body) && preg_match('#User-agent:\s*\*#i', $body)) {
            $out['warnings'][] = 'robots.txt blocks the whole site for all crawlers (Disallow: /).';
        }
        if (stripos($body, 'sitemap:') === false) {
            $out['warnings'][] = 'robots.txt does not reference an XML sitemap.';
        }
        if ((int) get_option('blog_public') === 0) {
            $out['warnings'][] = 'WordPress "Discourage search engines" is enabled (Settings → Reading).';
        }
        return $out;
    }
}
