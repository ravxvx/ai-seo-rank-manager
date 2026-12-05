<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * REST API (namespace aisrm/v1). Authenticated via the usual WordPress methods
 * (cookie + nonce in the admin/editor, or Application Passwords for automation).
 */
final class AISRM_REST {

    const NS = 'aisrm/v1';

    public static function init() {
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    public static function routes() {
        $view   = static function () { return AISRM_Roles::can_view(); };
        $manage = static function () { return AISRM_Roles::can_manage(); };
        // Post endpoints need both the plugin's SEO capability and edit rights on that post.
        $post   = static function (WP_REST_Request $r) { return AISRM_Roles::can_manage() && current_user_can('edit_post', (int) $r['id']); };

        register_rest_route(self::NS, '/report', ['methods' => 'GET', 'permission_callback' => $view, 'callback' => static function (WP_REST_Request $r) {
            return rest_ensure_response(AISRM_Reports::data((int) ($r['days'] ?: 28)));
        }, 'args' => ['days' => ['type' => 'integer', 'enum' => [7, 28, 90], 'default' => 28]]]);

        register_rest_route(self::NS, '/keywords', [
            ['methods' => 'GET', 'permission_callback' => $manage, 'callback' => static function () {
                return rest_ensure_response(AISRM_Keywords::all());
            }],
            ['methods' => 'POST', 'permission_callback' => $manage, 'callback' => static function (WP_REST_Request $r) {
                return self::result(AISRM_Keywords::add((string) $r['keyword'], (string) $r['target_url']));
            }, 'args' => ['keyword' => ['type' => 'string', 'required' => true], 'target_url' => ['type' => 'string', 'default' => '']]],
        ]);

        register_rest_route(self::NS, '/crawl', [
            ['methods' => 'GET', 'permission_callback' => $manage, 'callback' => static function () {
                $st = AISRM_Crawler::state();
                $st['summary'] = !empty($st['run']) ? get_option('aisrm_crawl_summary_' . $st['run']) : null;
                return rest_ensure_response($st);
            }],
            ['methods' => 'POST', 'permission_callback' => $manage, 'callback' => static function () {
                return rest_ensure_response(['run' => AISRM_Crawler::start()]);
            }],
        ]);

        register_rest_route(self::NS, '/changes', ['methods' => 'GET', 'permission_callback' => $manage, 'callback' => static function (WP_REST_Request $r) {
            return rest_ensure_response(AISRM_Changes::visible(AISRM_Changes::query(sanitize_key($r['status'] ?: 'pending'), 100)));
        }]);
        register_rest_route(self::NS, '/changes/(?P<id>\d+)/(?P<op>apply|reject|rollback)', ['methods' => 'POST', 'permission_callback' => $manage, 'callback' => static function (WP_REST_Request $r) {
            $id    = (int) $r['id'];
            $force = (bool) $r['force'];
            switch ($r['op']) {
                case 'apply':
                    return self::result(AISRM_Changes::apply($id, $force));
                case 'reject':
                    return self::result(AISRM_Changes::reject($id));
                default:
                    return self::result(AISRM_Changes::rollback($id, $force));
            }
        }]);

        // Editor (Gutenberg sidebar) endpoints.
        register_rest_route(self::NS, '/post/(?P<id>\d+)/analysis', ['methods' => 'GET', 'permission_callback' => $post, 'callback' => static function (WP_REST_Request $r) {
            $id  = (int) $r['id'];
            $out = AISRM_Content::analyse($id);
            if (is_wp_error($out)) {
                return $out;
            }
            $out['gsc'] = null;
            if (AISRM_Google::is_connected() && AISRM_Settings::get('gsc_site') && get_post_status($id) === 'publish') {
                list($s, $e) = AISRM_Google::range(28);
                $rows = AISRM_Google::gsc_query(['query'], $s, $e, 10, [['dimension' => 'page', 'operator' => 'equals', 'expression' => get_permalink($id)]]);
                $out['gsc'] = is_wp_error($rows) ? ['error' => $rows->get_error_message()] : ['rows' => array_map(static function ($x) {
                    return ['query' => $x['keys'][0], 'clicks' => (int) $x['clicks'], 'impressions' => (int) $x['impressions'], 'position' => round($x['position'], 1)];
                }, $rows)];
            }
            $out['links'] = array_map(static function ($s) {
                return ['target' => $s['target'], 'title' => get_the_title($s['target']), 'anchor' => $s['anchor']];
            }, AISRM_Content::link_suggestions($id, 5));
            $out['ai_ready'] = AISRM_AI::is_configured();
            return rest_ensure_response($out);
        }]);
        register_rest_route(self::NS, '/post/(?P<id>\d+)/suggest', ['methods' => 'POST', 'permission_callback' => $post, 'callback' => static function (WP_REST_Request $r) {
            return self::result(AISRM_AI::suggest_meta((int) $r['id']));
        }]);
        register_rest_route(self::NS, '/post/(?P<id>\d+)/apply', ['methods' => 'POST', 'permission_callback' => $post, 'callback' => static function (WP_REST_Request $r) {
            $id  = (int) $r['id'];
            $map = ['seo_title' => 'rank_math_title', 'meta_description' => 'rank_math_description', 'focus_keyword' => 'rank_math_focus_keyword'];
            $done = [];
            foreach ($map as $k => $field) {
                if ($r->has_param($k) && (string) $r[$k] !== '') {
                    $res = AISRM_Changes::apply_now('post', $id, $field, (string) $r[$k], 'editor', 'Approved in block editor');
                    if (is_wp_error($res)) {
                        return $res;
                    }
                    $done[] = $k;
                }
            }
            return rest_ensure_response(['saved' => $done]);
        }]);
    }

    private static function result($r) {
        if (is_wp_error($r)) {
            $r->add_data(['status' => 400]);
            return $r;
        }
        return rest_ensure_response($r === true ? ['ok' => true] : $r);
    }
}
