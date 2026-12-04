<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Thin JSON HTTP client with transient caching and normalised errors.
 */
final class AISRM_Http {

    /**
     * @param string $method GET|POST
     * @param string $url
     * @param array  $args   headers, body (array → JSON), timeout, cache (seconds), cache_key
     * @return array|WP_Error Decoded JSON body.
     */
    public static function json($method, $url, array $args = []) {
        $cache_ttl = isset($args['cache']) ? (int) $args['cache'] : 0;
        $cache_key = '';
        if ($cache_ttl > 0) {
            $cache_key = 'aisrm_h_' . md5($method . $url . wp_json_encode($args['body'] ?? null) . ($args['cache_key'] ?? '') . '|' . (int) get_option('aisrm_cache_gen', 1));
            $hit       = get_transient($cache_key);
            if (is_array($hit)) {
                $hit['_cached'] = true;
                return $hit;
            }
        }

        $headers = array_merge(['Accept' => 'application/json'], $args['headers'] ?? []);
        $req     = [
            'method'  => $method,
            'timeout' => $args['timeout'] ?? 30,
            'headers' => $headers,
        ];
        if (isset($args['body'])) {
            if (is_array($args['body']) && empty($args['form'])) {
                $req['headers']['Content-Type'] = 'application/json';
                $req['body']                    = wp_json_encode($args['body']);
            } else {
                $req['body'] = $args['body'];
            }
        }

        $res = wp_remote_request($url, $req);
        if (is_wp_error($res)) {
            return new WP_Error('aisrm_http', sprintf('Connection failed: %s', $res->get_error_message()));
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        $raw  = wp_remote_retrieve_body($res);
        $data = json_decode($raw, true);

        if ($code < 200 || $code >= 300) {
            $msg = '';
            if (is_array($data)) {
                if (isset($data['error']['message'])) {
                    $msg = $data['error']['message'];
                } elseif (isset($data['error_description'])) {
                    $msg = $data['error_description'];
                } elseif (isset($data['error']) && is_string($data['error'])) {
                    $msg = $data['error'];
                } elseif (isset($data['status_message'])) {
                    $msg = $data['status_message'];
                }
            }
            return new WP_Error('aisrm_http_' . $code, sprintf('HTTP %d: %s', $code, $msg ?: 'request rejected by the API'), ['status' => $code, 'body' => $data]);
        }
        if (!is_array($data)) {
            return new WP_Error('aisrm_http_json', 'The API returned a response that is not valid JSON.');
        }
        if ($cache_ttl > 0) {
            set_transient($cache_key, $data, $cache_ttl);
        }
        return $data;
    }

    /** Remove every cached API response (used by the "Refresh data" buttons). */
    public static function flush_cache() {
        // Bumping the generation invalidates every key (works with persistent object caches too); old transients expire on their own.
        update_option('aisrm_cache_gen', (int) get_option('aisrm_cache_gen', 1) + 1, false);
    }
}
