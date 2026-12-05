<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema intelligence: generator (templates + AI extraction for FAQ/HowTo), validation of required
 * properties, conflict detection with Rank Math schema, and safe output merged into Rank Math's graph.
 */
final class AISRM_Schema {

    const META = '_aisrm_schema';

    public static function types() {
        return [
            'Article'       => ['headline', 'datePublished', 'author'],
            'BlogPosting'   => ['headline', 'datePublished', 'author'],
            'FAQPage'       => ['mainEntity'],
            'HowTo'         => ['name', 'step'],
            'Service'       => ['name', 'provider'],
            'LocalBusiness' => ['name', 'address'],
            'Product'       => ['name', 'offers'],
            'Event'         => ['name', 'startDate', 'location'],
        ];
    }

    public static function init() {
        if (!AISRM_Settings::get('schema_output')) {
            return;
        }
        if (defined('RANK_MATH_VERSION')) {
            add_filter('rank_math/json_ld', [__CLASS__, 'merge_into_rank_math'], 99, 2);
        } else {
            add_action('wp_head', [__CLASS__, 'print_standalone'], 30);
        }
    }

    /** Rank Math schema types stored on a post (rank_math_schema_* meta). */
    public static function rank_math_types($post_id) {
        $types = [];
        foreach (get_post_meta($post_id) as $key => $vals) {
            if (strpos($key, 'rank_math_schema_') !== 0) {
                continue;
            }
            $v = maybe_unserialize($vals[0]);
            if (is_array($v) && !empty($v['@type'])) {
                foreach ((array) $v['@type'] as $t) {
                    $types[] = $t;
                }
            } else {
                $types[] = substr($key, strlen('rank_math_schema_'));
            }
        }
        // Rank Math adds Article automatically for posts when its default rich snippet is enabled.
        if (!$types && defined('RANK_MATH_VERSION') && get_post_type($post_id) === 'post') {
            $types[] = 'Article (Rank Math default)';
        }
        return array_values(array_unique($types));
    }

    public static function stored($post_id) {
        $raw = (string) get_post_meta($post_id, self::META, true);
        $d   = $raw ? json_decode($raw, true) : null;
        return is_array($d) ? $d : null;
    }

    /** Validate a JSON-LD node (or list of nodes). Returns ['errors' => [], 'warnings' => []]. */
    public static function validate($json, $post_id = 0) {
        $errors   = [];
        $warnings = [];
        $data     = is_array($json) ? $json : json_decode((string) $json, true);
        if (!is_array($data)) {
            return ['errors' => ['Invalid JSON.'], 'warnings' => []];
        }
        $nodes = isset($data['@graph']) ? $data['@graph'] : (isset($data['@type']) ? [$data] : $data);
        $req   = self::types();
        $rm    = $post_id ? array_map('strtolower', self::rank_math_types($post_id)) : [];
        foreach ($nodes as $i => $n) {
            if (!is_array($n) || empty($n['@type'])) {
                $errors[] = sprintf('Node %d has no @type.', $i + 1);
                continue;
            }
            $type = is_array($n['@type']) ? $n['@type'][0] : $n['@type'];
            foreach ($req[$type] ?? [] as $prop) {
                if (empty($n[$prop])) {
                    $errors[] = sprintf('%s: required property "%s" is missing.', $type, $prop);
                }
            }
            if ($type === 'FAQPage') {
                foreach ((array) ($n['mainEntity'] ?? []) as $q) {
                    if (empty($q['name']) || empty($q['acceptedAnswer']['text'])) {
                        $errors[] = 'FAQPage: every question needs "name" and "acceptedAnswer.text".';
                        break;
                    }
                }
            }
            foreach ($rm as $t) {
                if (strpos($t, strtolower($type)) === 0 || ($type === 'BlogPosting' && strpos($t, 'article') === 0) || ($type === 'Article' && strpos($t, 'blogposting') === 0)) {
                    $warnings[] = sprintf('Conflict: Rank Math already outputs %s schema for this page. This node will not be printed.', $type);
                }
            }
            if (!isset($req[$type])) {
                $warnings[] = sprintf('%s is not validated by this plugin; check it with Google\'s Rich Results Test.', $type);
            }
        }
        return ['errors' => array_values(array_unique($errors)), 'warnings' => array_values(array_unique($warnings))];
    }

    /** Build a schema draft for a post. FAQ/HowTo are extracted by AI from the content (never invented). */
    public static function generate($post_id, $type) {
        $post = get_post($post_id);
        if (!$post || !isset(self::types()[$type])) {
            return new WP_Error('aisrm_schema', 'Unknown post or schema type.');
        }
        $url = get_permalink($post_id);
        switch ($type) {
            case 'Article':
            case 'BlogPosting':
                $node = [
                    '@type'         => $type,
                    'headline'      => mb_substr(get_the_title($post_id), 0, 110),
                    'datePublished' => get_post_time('c', true, $post_id),
                    'dateModified'  => get_post_modified_time('c', true, $post_id),
                    'author'        => ['@type' => 'Person', 'name' => get_the_author_meta('display_name', $post->post_author)],
                    'mainEntityOfPage' => $url,
                ];
                if (has_post_thumbnail($post_id)) {
                    $node['image'] = get_the_post_thumbnail_url($post_id, 'full');
                }
                break;
            case 'FAQPage':
            case 'HowTo':
                $system = 'Extract structured data from the page text. Only use questions/steps that literally exist in the text; if none exist return an empty list. JSON: ' . ($type === 'FAQPage' ? '{"items":[{"q":"","a":""}]}' : '{"name":"","steps":[{"name":"","text":""}]}');
                $data   = AISRM_AI::json('content', $system, wp_trim_words(wp_strip_all_tags($post->post_content), 2500, ''), $post_id);
                if (is_wp_error($data)) {
                    return $data;
                }
                if ($type === 'FAQPage') {
                    $items = [];
                    foreach ((array) ($data['items'] ?? []) as $it) {
                        if (!empty($it['q']) && !empty($it['a'])) {
                            $items[] = ['@type' => 'Question', 'name' => sanitize_text_field($it['q']), 'acceptedAnswer' => ['@type' => 'Answer', 'text' => sanitize_text_field($it['a'])]];
                        }
                    }
                    if (!$items) {
                        return new WP_Error('aisrm_schema_empty', 'No question/answer pairs were found in the content. FAQ schema must reflect visible content, so nothing was generated.');
                    }
                    $node = ['@type' => 'FAQPage', 'mainEntity' => $items];
                } else {
                    $steps = [];
                    foreach ((array) ($data['steps'] ?? []) as $st) {
                        if (!empty($st['text'])) {
                            $steps[] = ['@type' => 'HowToStep', 'name' => sanitize_text_field($st['name'] ?? ''), 'text' => sanitize_text_field($st['text'])];
                        }
                    }
                    if (!$steps) {
                        return new WP_Error('aisrm_schema_empty', 'No steps were found in the content.');
                    }
                    $node = ['@type' => 'HowTo', 'name' => sanitize_text_field($data['name'] ?? get_the_title($post_id)), 'step' => $steps];
                }
                break;
            case 'Service':
                $node = ['@type' => 'Service', 'name' => get_the_title($post_id), 'description' => (string) get_post_meta($post_id, 'rank_math_description', true), 'provider' => ['@type' => 'Organization', 'name' => AISRM_Settings::get('brand'), 'url' => home_url('/')], 'url' => $url];
                break;
            case 'LocalBusiness':
                $node = ['@type' => 'LocalBusiness', 'name' => AISRM_Settings::get('brand'), 'url' => home_url('/'), 'address' => ['@type' => 'PostalAddress', 'streetAddress' => '', 'addressLocality' => '', 'postalCode' => '', 'addressCountry' => '']];
                break;
            case 'Product':
                $node = ['@type' => 'Product', 'name' => get_the_title($post_id), 'offers' => ['@type' => 'Offer', 'price' => '', 'priceCurrency' => '', 'availability' => 'https://schema.org/InStock', 'url' => $url]];
                break;
            case 'Event':
                $node = ['@type' => 'Event', 'name' => get_the_title($post_id), 'startDate' => '', 'location' => ['@type' => 'Place', 'name' => '', 'address' => '']];
                break;
            default:
                $node = ['@type' => $type];
        }
        $node = array_merge(['@context' => 'https://schema.org'], $node);
        return ['schema' => $node, 'validation' => self::validate($node, $post_id)];
    }

    /** Nodes that are valid and do not conflict with Rank Math. */
    /**
     * Sanitise schema.org JSON (decoded array) value by value.
     * Keys keep only schema.org-safe characters; URLs go through esc_url_raw(); text through sanitize_text_field()
     * or sanitize_textarea_field() for long text properties.
     */
    public static function sanitize($data, $depth = 0) {
        if (!is_array($data) || $depth > 8) {
            return [];
        }
        $url_keys  = ['@id', 'url', 'image', 'logo', 'sameAs', 'item', 'contentUrl', 'thumbnailUrl', 'embedUrl', 'mainEntityOfPage', 'hasMap'];
        $long_keys = ['description', 'text', 'articleBody', 'reviewBody', 'acceptedAnswer'];
        $out       = [];
        foreach ($data as $k => $v) {
            $key = is_int($k) ? $k : preg_replace('/[^A-Za-z0-9@:_-]/', '', (string) $k);
            if ($key === '') {
                continue;
            }
            if (is_array($v)) {
                $out[$key] = self::sanitize($v, $depth + 1);
            } elseif (is_bool($v) || is_int($v) || is_float($v) || $v === null) {
                $out[$key] = $v;
            } elseif (is_string($key) && in_array($key, $url_keys, true) && strpos($v, '#') !== 0) {
                // Only http(s) URLs survive; anything else (javascript:, data:) becomes empty.
                $out[$key] = esc_url_raw($v, ['http', 'https']);
            } elseif (is_string($key) && in_array($key, $long_keys, true)) {
                $out[$key] = sanitize_textarea_field($v);
            } else {
                $out[$key] = sanitize_text_field($v);
            }
        }
        return $out;
    }

    private static function printable_nodes($post_id) {
        $d = self::sanitize(self::stored($post_id));
        if (!$d) {
            return [];
        }
        $nodes = isset($d['@graph']) ? $d['@graph'] : (isset($d['@type']) ? [$d] : $d);
        $out   = [];
        foreach ($nodes as $n) {
            $v = self::validate($n, $post_id);
            $conflict = false;
            foreach ($v['warnings'] as $w) {
                if (strpos($w, 'Conflict:') === 0) {
                    $conflict = true;
                }
            }
            if (!$v['errors'] && !$conflict) {
                unset($n['@context']);
                $out[] = $n;
            }
        }
        return $out;
    }

    public static function merge_into_rank_math($data, $jsonld) {
        if (!is_singular()) {
            return $data;
        }
        foreach (self::printable_nodes(get_queried_object_id()) as $i => $n) {
            $data['aisrm_' . $i] = $n;
        }
        return $data;
    }

    public static function print_standalone() {
        if (!is_singular()) {
            return;
        }
        $nodes = self::printable_nodes(get_queried_object_id());
        if ($nodes) {
            // wp_json_encode() with default flags escapes "/" so the data cannot close the script tag.
            wp_print_inline_script_tag(
                wp_json_encode(['@context' => 'https://schema.org', '@graph' => $nodes]),
                ['type' => 'application/ld+json', 'class' => 'aisrm-schema']
            );
        }
    }
}
