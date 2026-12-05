<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Settings and encrypted secret storage.
 *
 * Secrets (API keys, OAuth tokens) are kept in a separate, non-autoloaded option and encrypted with
 * libsodium (secretbox). The key comes from the AISRM_ENCRYPTION_KEY constant when defined in
 * wp-config.php, otherwise from the site's AUTH/SECURE_AUTH salts. If the salts change, saved
 * secrets cannot be decrypted and must be entered again; the UI reports this instead of failing silently.
 */
final class AISRM_Settings {

    const OPTION  = 'aisrm_settings';
    const SECRETS = 'aisrm_secrets';
    const MASK    = '••••••••';

    private static $cache = null;

    public static function defaults() {
        return [
            'brand'               => get_bloginfo('name'),
            'language'            => 'English',
            'ai_provider'         => 'auto',
            'dfs_location_code'   => 2372,
            'dfs_language_code'   => 'en',
            'competitors'         => '',
            'model_default'       => 'gpt-6-luna',
            'model_meta'          => '',
            'model_alt'           => '',
            'model_content'       => '',
            'model_translation'   => '',
            'ai_prices'           => "gpt-6-luna,0.10,0.50",
            'ai_budget'           => 10,
            'dfs_budget'          => 20,
            'google_client_id'    => '',
            'gsc_site'            => '',
            'ga4_property'        => '',
            'rank_frequency'      => 'weekly',
            'max_tracked'         => 50,
            'snapshot_daily'      => 1,
            'crawl_limit'         => 500,
            'crawl_frequency'     => 'off',
            'report_email'        => get_option('admin_email'),
            'report_frequency'    => 'off',
            'schema_output'       => 0,
            'delete_on_uninstall' => 0,
            'log_retention_days'  => 180,
            'alerts_enabled'      => 0,
            'alerts_email'        => 1,
            'alert_rank_drop'     => 5,
            'alert_traffic_drop'  => 30,
            'woo_oos_rule'        => 'none',
            'woo_deleted_rule'    => 'none',
        ];
    }

    public static function all() {
        if (null === self::$cache) {
            $saved = get_option(self::OPTION, []);
            self::$cache = wp_parse_args(is_array($saved) ? $saved : [], self::defaults());
        }
        return self::$cache;
    }

    public static function get($key, $fallback = null) {
        $all = self::all();
        return array_key_exists($key, $all) ? $all[$key] : $fallback;
    }

    public static function update(array $values) {
        $all = array_merge(self::all(), $values);
        update_option(self::OPTION, $all, false);
        self::$cache = null;
    }

    /** Model used for a task, falling back to the default model. */
    public static function model_for($task) {
        $m = trim((string) self::get('model_' . $task, ''));
        return $m !== '' ? $m : (string) self::get('model_default', 'gpt-6-luna');
    }

    /**
     * Price table (USD per 1M tokens) parsed from "model,input,output" lines.
     * Returns null for an unknown model: cost is then reported as unknown, never guessed.
     */
    public static function price_for($model) {
        $lines = preg_split('/\r\n|\r|\n/', (string) self::get('ai_prices', ''));
        foreach ($lines as $line) {
            $p = array_map('trim', explode(',', $line));
            if (count($p) === 3 && strcasecmp($p[0], $model) === 0 && is_numeric($p[1]) && is_numeric($p[2])) {
                return ['in' => (float) $p[1], 'out' => (float) $p[2]];
            }
        }
        return null;
    }

    public static function sanitize(array $in) {
        $d   = self::defaults();
        $out = [];
        $text = ['brand', 'language', 'dfs_language_code', 'model_default', 'model_meta', 'model_alt', 'model_content', 'model_translation', 'google_client_id', 'gsc_site', 'ga4_property'];
        foreach ($text as $k) {
            if (isset($in[$k])) {
                $out[$k] = sanitize_text_field(wp_unslash($in[$k]));
            }
        }
        $ints = ['dfs_location_code' => [0, 99999999], 'max_tracked' => [1, 1000], 'crawl_limit' => [10, 20000], 'log_retention_days' => [7, 3650], 'alert_rank_drop' => [1, 50], 'alert_traffic_drop' => [5, 90]];
        foreach ($ints as $k => $range) {
            if (isset($in[$k])) {
                $out[$k] = max($range[0], min($range[1], absint($in[$k])));
            }
        }
        foreach (['ai_budget', 'dfs_budget'] as $k) {
            if (isset($in[$k])) {
                $out[$k] = max(0, round((float) $in[$k], 2));
            }
        }
        $enums = [
            'ai_provider'      => ['auto', 'wordpress', 'openai'],
            'rank_frequency'   => ['off', 'weekly', 'daily'],
            'crawl_frequency'  => ['off', 'weekly', 'monthly'],
            'report_frequency' => ['off', 'weekly', 'monthly'],
            'woo_oos_rule'     => ['none', 'noindex'],
            'woo_deleted_rule' => ['none', 'redirect_category'],
        ];
        foreach ($enums as $k => $allowed) {
            if (isset($in[$k]) && in_array($in[$k], $allowed, true)) {
                $out[$k] = $in[$k];
            }
        }
        // Each settings tab lists its own checkboxes in "__checkboxes" so unchecked boxes save as 0
        // without resetting checkboxes that live on other tabs.
        $present = isset($in['__checkboxes']) ? explode(',', sanitize_text_field(wp_unslash($in['__checkboxes']))) : [];
        foreach (['schema_output', 'delete_on_uninstall', 'snapshot_daily', 'alerts_enabled', 'alerts_email'] as $k) {
            if (in_array($k, $present, true)) {
                $out[$k] = empty($in[$k]) ? 0 : 1;
            }
        }
        if (isset($in['report_email'])) {
            $emails = array_filter(array_map('sanitize_email', explode(',', wp_unslash($in['report_email']))));
            $out['report_email'] = implode(',', $emails);
        }
        if (isset($in['competitors'])) {
            $domains = [];
            foreach (preg_split('/[\s,]+/', (string) wp_unslash($in['competitors'])) as $dom) {
                $dom = self::clean_domain($dom);
                if ($dom) {
                    $domains[] = $dom;
                }
            }
            $out['competitors'] = implode("\n", array_slice(array_unique($domains), 0, 10));
        }
        if (isset($in['ai_prices'])) {
            $lines = [];
            foreach (preg_split('/\r\n|\r|\n/', (string) wp_unslash($in['ai_prices'])) as $line) {
                $p = array_map('trim', explode(',', sanitize_text_field($line)));
                if (count($p) === 3 && $p[0] !== '' && is_numeric($p[1]) && is_numeric($p[2])) {
                    $lines[] = $p[0] . ',' . (float) $p[1] . ',' . (float) $p[2];
                }
            }
            $out['ai_prices'] = implode("\n", $lines);
        }
        return array_intersect_key($out, $d);
    }

    public static function clean_domain($value) {
        $value = strtolower(trim((string) $value));
        if ($value === '') {
            return '';
        }
        if (strpos($value, '://') === false) {
            $value = 'https://' . $value;
        }
        $host = wp_parse_url($value, PHP_URL_HOST);
        if (!$host) {
            return '';
        }
        $host = preg_replace('/^www\./', '', $host);
        return preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host) ? $host : '';
    }

    public static function site_domain() {
        return self::clean_domain(home_url());
    }

    public static function competitors() {
        $c = trim((string) self::get('competitors', ''));
        return $c === '' ? [] : array_values(array_filter(explode("\n", $c)));
    }

    /* ---------------------------------------------------------------------
     * Secrets
     * ------------------------------------------------------------------- */

    private static function crypto_key() {
        $material = defined('AISRM_ENCRYPTION_KEY') && AISRM_ENCRYPTION_KEY ? AISRM_ENCRYPTION_KEY : wp_salt('auth') . wp_salt('secure_auth');
        return hash('sha256', 'aisrm|' . $material, true);
    }

    private static function encrypt($plain) {
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encoding encrypted binary data for storage.
            return 's1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::crypto_key()));
        }
        if (function_exists('openssl_encrypt')) {
            $iv  = random_bytes(16);
            $enc = openssl_encrypt($plain, 'aes-256-cbc', self::crypto_key(), OPENSSL_RAW_DATA, $iv);
            $mac = hash_hmac('sha256', $iv . $enc, self::crypto_key(), true);
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encoding encrypted binary data for storage.
            return 'o1:' . base64_encode($iv . $mac . $enc);
        }
        return new WP_Error('aisrm_no_crypto', 'Neither libsodium nor OpenSSL is available; secrets cannot be stored securely.');
    }

    private static function decrypt($stored) {
        if (!is_string($stored) || strlen($stored) < 4) {
            return null;
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding our own encrypted value.
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false) {
            return null;
        }
        if (strpos($stored, 's1:') === 0 && function_exists('sodium_crypto_secretbox_open')) {
            $n     = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
            $plain = sodium_crypto_secretbox_open(substr($raw, $n), substr($raw, 0, $n), self::crypto_key());
            return $plain === false ? null : $plain;
        }
        if (strpos($stored, 'o1:') === 0 && function_exists('openssl_decrypt')) {
            $iv  = substr($raw, 0, 16);
            $mac = substr($raw, 16, 32);
            $enc = substr($raw, 48);
            if (!hash_equals(hash_hmac('sha256', $iv . $enc, self::crypto_key(), true), $mac)) {
                return null;
            }
            $plain = openssl_decrypt($enc, 'aes-256-cbc', self::crypto_key(), OPENSSL_RAW_DATA, $iv);
            return $plain === false ? null : $plain;
        }
        return null;
    }

    public static function get_secret($name) {
        $all = get_option(self::SECRETS, []);
        if (empty($all[$name])) {
            return '';
        }
        $plain = self::decrypt($all[$name]);
        return $plain === null ? '' : $plain;
    }

    /** 'set' | 'empty' | 'unreadable' (stored but cannot be decrypted, e.g. salts changed). */
    public static function secret_state($name) {
        $all = get_option(self::SECRETS, []);
        if (empty($all[$name])) {
            return 'empty';
        }
        return self::decrypt($all[$name]) === null ? 'unreadable' : 'set';
    }

    public static function set_secret($name, $value) {
        $all = get_option(self::SECRETS, []);
        $all = is_array($all) ? $all : [];
        if ($value === '' || $value === null) {
            unset($all[$name]);
        } else {
            $enc = self::encrypt((string) $value);
            if (is_wp_error($enc)) {
                return $enc;
            }
            $all[$name] = $enc;
        }
        update_option(self::SECRETS, $all, false);
        return true;
    }
}
