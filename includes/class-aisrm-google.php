<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Google OAuth 2.0 + Search Console API + GA4 Data/Admin API.
 *
 * One OAuth client (Web application) from Google Cloud is used for both products.
 * Required APIs in Google Cloud: "Google Search Console API", "Google Analytics Data API",
 * "Google Analytics Admin API".
 */
final class AISRM_Google {

    const AUTH_URL   = 'https://accounts.google.com/o/oauth2/v2/auth';
    const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
    const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
    const SCOPES     = 'https://www.googleapis.com/auth/webmasters.readonly https://www.googleapis.com/auth/analytics.readonly';
    const CACHE      = 6 * HOUR_IN_SECONDS;

    public static function redirect_uri() {
        return admin_url('admin-post.php?action=aisrm_google_callback');
    }

    public static function is_configured() {
        return AISRM_Settings::get('google_client_id') !== '' && AISRM_Settings::secret_state('google_client_secret') === 'set';
    }

    public static function is_connected() {
        return AISRM_Settings::secret_state('google_refresh_token') === 'set';
    }

    /* ---------------- OAuth ---------------- */

    public static function handle_connect() {
        if (!current_user_can(AISRM_CAP)) {
            wp_die('Permission denied.', 403);
        }
        check_admin_referer('aisrm_google_connect');
        if (!self::is_configured()) {
            wp_safe_redirect(admin_url('admin.php?page=aisrm-settings&tab=google&aisrm_notice=google_not_configured'));
            exit;
        }
        $state = wp_generate_password(32, false);
        set_transient('aisrm_g_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS);
        $url = add_query_arg([
            'client_id'              => rawurlencode(AISRM_Settings::get('google_client_id')),
            'redirect_uri'           => rawurlencode(self::redirect_uri()),
            'response_type'          => 'code',
            'scope'                  => rawurlencode(self::SCOPES),
            'access_type'            => 'offline',
            'prompt'                 => 'consent',
            'include_granted_scopes' => 'true',
            'state'                  => $state,
        ], self::AUTH_URL);
        wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect -- external Google URL by design.
        exit;
    }

    public static function handle_callback() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth redirect from Google; protected by the one-time `state` value checked below with hash_equals().
        if (!current_user_can(AISRM_CAP)) {
            wp_die('Permission denied.', 403);
        }
        $back     = admin_url('admin.php?page=aisrm-settings&tab=google');
        $expected = get_transient('aisrm_g_state_' . get_current_user_id());
        delete_transient('aisrm_g_state_' . get_current_user_id());
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        if (!$expected || !hash_equals($expected, $state)) {
            AISRM_Log::add('google', 'oauth_callback', 'Invalid or expired OAuth state.', 'error');
            wp_safe_redirect(add_query_arg('aisrm_notice', 'google_state', $back));
            exit;
        }
        if (!empty($_GET['error'])) {
            AISRM_Log::add('google', 'oauth_callback', 'Google returned: ' . sanitize_text_field(wp_unslash($_GET['error'])), 'error');
            wp_safe_redirect(add_query_arg('aisrm_notice', 'google_denied', $back));
            exit;
        }
        $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $res  = AISRM_Http::json('POST', self::TOKEN_URL, [
            'form' => true,
            'body' => [
                'code'          => $code,
                'client_id'     => AISRM_Settings::get('google_client_id'),
                'client_secret' => AISRM_Settings::get_secret('google_client_secret'),
                'redirect_uri'  => self::redirect_uri(),
                'grant_type'    => 'authorization_code',
            ],
        ]);
        if (is_wp_error($res) || empty($res['refresh_token'])) {
            $msg = is_wp_error($res) ? $res->get_error_message() : 'Google did not return a refresh token.';
            AISRM_Log::add('google', 'oauth_callback', $msg, 'error');
            set_transient('aisrm_g_last_error', $msg, HOUR_IN_SECONDS);
            wp_safe_redirect(add_query_arg('aisrm_notice', 'google_token', $back));
            exit;
        }
        AISRM_Settings::set_secret('google_refresh_token', $res['refresh_token']);
        self::store_access_token($res);
        AISRM_Log::add('admin', 'google_connected', 'Google account connected (Search Console + GA4 read-only).');
        wp_safe_redirect(add_query_arg('aisrm_notice', 'google_ok', $back));
        exit;
    }

    public static function disconnect() {
        $token = AISRM_Settings::get_secret('google_refresh_token');
        if ($token) {
            wp_remote_post(self::REVOKE_URL, ['timeout' => 15, 'body' => ['token' => $token]]);
        }
        AISRM_Settings::set_secret('google_refresh_token', '');
        AISRM_Settings::set_secret('google_access_token', '');
        delete_option('aisrm_g_access_exp');
        AISRM_Http::flush_cache();
        AISRM_Log::add('admin', 'google_disconnected', 'Google account disconnected and token revoked.');
    }

    private static function store_access_token(array $res) {
        if (!empty($res['access_token'])) {
            AISRM_Settings::set_secret('google_access_token', $res['access_token']);
            update_option('aisrm_g_access_exp', time() + (int) ($res['expires_in'] ?? 3600) - 120, false);
        }
    }

    private static function access_token() {
        if (!self::is_connected()) {
            return new WP_Error('aisrm_google_not_connected', 'Google account is not connected. Open Settings → Google.');
        }
        $exp = (int) get_option('aisrm_g_access_exp', 0);
        $tok = AISRM_Settings::get_secret('google_access_token');
        if ($tok && $exp > time()) {
            return $tok;
        }
        $res = AISRM_Http::json('POST', self::TOKEN_URL, [
            'form' => true,
            'body' => [
                'client_id'     => AISRM_Settings::get('google_client_id'),
                'client_secret' => AISRM_Settings::get_secret('google_client_secret'),
                'refresh_token' => AISRM_Settings::get_secret('google_refresh_token'),
                'grant_type'    => 'refresh_token',
            ],
        ]);
        if (is_wp_error($res)) {
            AISRM_Log::add('google', 'token_refresh', $res->get_error_message(), 'error');
            return new WP_Error('aisrm_google_token', 'Could not refresh the Google token (' . $res->get_error_message() . '). Reconnect Google in Settings.');
        }
        self::store_access_token($res);
        return $res['access_token'];
    }

    private static function api($method, $url, $body = null, $cache = self::CACHE) {
        $token = self::access_token();
        if (is_wp_error($token)) {
            return $token;
        }
        $args = ['headers' => ['Authorization' => 'Bearer ' . $token], 'cache' => $cache, 'timeout' => 40];
        if (null !== $body) {
            $args['body'] = $body;
        }
        $res = AISRM_Http::json($method, $url, $args);
        if (is_wp_error($res)) {
            AISRM_Log::add('google', wp_parse_url($url, PHP_URL_HOST), $res->get_error_message(), 'error');
        }
        return $res;
    }

    /* ---------------- Search Console ---------------- */

    public static function gsc_sites() {
        $res = self::api('GET', 'https://www.googleapis.com/webmasters/v3/sites', null, HOUR_IN_SECONDS);
        if (is_wp_error($res)) {
            return $res;
        }
        $out = [];
        foreach ($res['siteEntry'] ?? [] as $s) {
            if (($s['permissionLevel'] ?? '') !== 'siteUnverifiedUser') {
                $out[] = $s['siteUrl'];
            }
        }
        return $out;
    }

    private static function gsc_site() {
        $site = AISRM_Settings::get('gsc_site');
        return $site ? $site : new WP_Error('aisrm_gsc_site', 'Choose a Search Console property in Settings → Google.');
    }

    /** Search Console data is usually 2–3 days behind; ranges end 3 days ago to avoid partial days. */
    public static function range($days, $offset_days = 0) {
        $end   = strtotime('-' . (3 + $offset_days) . ' days', current_time('timestamp'));
        $start = strtotime('-' . ($days - 1) . ' days', $end);
        return [gmdate('Y-m-d', $start), gmdate('Y-m-d', $end)];
    }

    /**
     * @param array $dims  e.g. ['query'], ['page'], ['date'], ['query','page']
     * @return array|WP_Error rows: keys[], clicks, impressions, ctr, position
     */
    public static function gsc_query(array $dims, $start, $end, $limit = 1000, array $filters = []) {
        $site = self::gsc_site();
        if (is_wp_error($site)) {
            return $site;
        }
        $body = [
            'startDate'  => $start,
            'endDate'    => $end,
            'dimensions' => $dims,
            'rowLimit'   => min(25000, (int) $limit),
            'dataState'  => 'final',
        ];
        if ($filters) {
            $body['dimensionFilterGroups'] = [['filters' => $filters]];
        }
        $res = self::api('POST', 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($site) . '/searchAnalytics/query', $body);
        if (is_wp_error($res)) {
            return $res;
        }
        return $res['rows'] ?? [];
    }

    public static function gsc_totals($start, $end) {
        $rows = self::gsc_query([], $start, $end, 1);
        if (is_wp_error($rows)) {
            return $rows;
        }
        $r = $rows[0] ?? null;
        return [
            'clicks'      => $r ? (int) $r['clicks'] : 0,
            'impressions' => $r ? (int) $r['impressions'] : 0,
            'ctr'         => $r ? (float) $r['ctr'] : 0,
            'position'    => $r ? (float) $r['position'] : null,
            'has_data'    => (bool) $r,
        ];
    }

    /**
     * Compare two equal-length periods by a dimension (page or query) and return rows with deltas.
     */
    public static function gsc_compare($dim, $days = 28, $limit = 1000) {
        list($s1, $e1) = self::range($days);
        list($s0, $e0) = self::range($days, $days);
        $cur = self::gsc_query([$dim], $s1, $e1, $limit);
        if (is_wp_error($cur)) {
            return $cur;
        }
        $prev = self::gsc_query([$dim], $s0, $e0, $limit);
        if (is_wp_error($prev)) {
            return $prev;
        }
        $map = [];
        foreach ($prev as $r) {
            $map[$r['keys'][0]] = $r;
        }
        $out  = [];
        $seen = [];
        foreach ($cur as $r) {
            $k      = $r['keys'][0];
            $p      = $map[$k] ?? null;
            $seen[$k] = true;
            $out[]  = self::delta_row($k, $r, $p);
        }
        foreach ($map as $k => $p) {
            if (!isset($seen[$k])) {
                $out[] = self::delta_row($k, null, $p);
            }
        }
        return ['period' => [$s1, $e1], 'previous' => [$s0, $e0], 'rows' => $out];
    }

    private static function delta_row($key, $cur, $prev) {
        $c = $cur ? (int) $cur['clicks'] : 0;
        $p = $prev ? (int) $prev['clicks'] : 0;
        return [
            'key'           => $key,
            'clicks'        => $c,
            'clicks_prev'   => $p,
            'clicks_delta'  => $c - $p,
            'clicks_pct'    => $p > 0 ? round(($c - $p) / $p * 100, 1) : null,
            'impr'          => $cur ? (int) $cur['impressions'] : 0,
            'impr_prev'     => $prev ? (int) $prev['impressions'] : 0,
            'position'      => $cur ? round((float) $cur['position'], 1) : null,
            'position_prev' => $prev ? round((float) $prev['position'], 1) : null,
            'ctr'           => $cur ? round((float) $cur['ctr'] * 100, 2) : null,
        ];
    }

    public static function gsc_sitemaps() {
        $site = self::gsc_site();
        if (is_wp_error($site)) {
            return $site;
        }
        $res = self::api('GET', 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($site) . '/sitemaps', null, HOUR_IN_SECONDS);
        return is_wp_error($res) ? $res : ($res['sitemap'] ?? []);
    }

    /** URL Inspection API (quota: 2,000/day per property). */
    public static function inspect_url($url) {
        $site = self::gsc_site();
        if (is_wp_error($site)) {
            return $site;
        }
        $res = self::api('POST', 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', ['inspectionUrl' => $url, 'siteUrl' => $site], DAY_IN_SECONDS);
        return is_wp_error($res) ? $res : ($res['inspectionResult'] ?? []);
    }

    /* ---------------- GA4 ---------------- */

    public static function ga4_properties() {
        $res = self::api('GET', 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200', null, HOUR_IN_SECONDS);
        if (is_wp_error($res)) {
            return $res;
        }
        $out = [];
        foreach ($res['accountSummaries'] ?? [] as $acc) {
            foreach ($acc['propertySummaries'] ?? [] as $p) {
                $out[$p['property']] = ($acc['displayName'] ?? '') . ' → ' . ($p['displayName'] ?? $p['property']);
            }
        }
        return $out;
    }

    /**
     * @return array|WP_Error ['rows' => [[dim1,..., metric1,...]], 'headers' => [...], 'totals' => [...]]
     */
    public static function ga4_report(array $dims, array $metrics, $start, $end, $limit = 100, $filter = null, $order_metric = null) {
        $prop = AISRM_Settings::get('ga4_property');
        if (!$prop) {
            return new WP_Error('aisrm_ga4_prop', 'Choose a GA4 property in Settings → Google.');
        }
        $body = [
            'dateRanges' => [['startDate' => $start, 'endDate' => $end]],
            'dimensions' => array_map(static function ($d) { return ['name' => $d]; }, $dims),
            'metrics'    => array_map(static function ($m) { return ['name' => $m]; }, $metrics),
            'limit'      => (int) $limit,
            'metricAggregations' => ['TOTAL'],
        ];
        if ($filter) {
            $body['dimensionFilter'] = $filter;
        }
        if ($order_metric) {
            $body['orderBys'] = [['metric' => ['metricName' => $order_metric], 'desc' => true]];
        } elseif (in_array('date', $dims, true)) {
            $body['orderBys'] = [['dimension' => ['dimensionName' => 'date']]];
        }
        $res = self::api('POST', 'https://analyticsdata.googleapis.com/v1beta/' . rawurlencode($prop) . ':runReport', $body);
        if (is_wp_error($res)) {
            return $res;
        }
        $rows = [];
        foreach ($res['rows'] ?? [] as $r) {
            $row = [];
            foreach ($r['dimensionValues'] ?? [] as $v) {
                $row[] = $v['value'];
            }
            foreach ($r['metricValues'] ?? [] as $v) {
                $row[] = is_numeric($v['value']) ? $v['value'] + 0 : $v['value'];
            }
            $rows[] = $row;
        }
        $totals = [];
        foreach ($res['totals'][0]['metricValues'] ?? [] as $i => $v) {
            $totals[$metrics[$i]] = is_numeric($v['value']) ? $v['value'] + 0 : null;
        }
        return ['rows' => $rows, 'totals' => $totals, 'dims' => $dims, 'metrics' => $metrics];
    }

    public static function organic_filter() {
        return ['filter' => ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['value' => 'Organic Search']]];
    }

    /** GA4 data for the last N days (ending yesterday) + the previous period, for comparison. */
    public static function ga4_overview($days = 28) {
        $end   = gmdate('Y-m-d', strtotime('-1 day', current_time('timestamp')));
        $start = gmdate('Y-m-d', strtotime('-' . $days . ' days', current_time('timestamp')));
        $pend  = gmdate('Y-m-d', strtotime('-' . ($days + 1) . ' days', current_time('timestamp')));
        $pstart = gmdate('Y-m-d', strtotime('-' . (2 * $days) . ' days', current_time('timestamp')));
        $metrics = ['sessions', 'totalUsers', 'engagedSessions', 'keyEvents'];

        $channels = self::ga4_report(['sessionDefaultChannelGroup'], $metrics, $start, $end, 20, null, 'sessions');
        if (is_wp_error($channels)) {
            return $channels;
        }
        $prev_channels = self::ga4_report(['sessionDefaultChannelGroup'], $metrics, $pstart, $pend, 20, null, 'sessions');
        $trend         = self::ga4_report(['date'], ['sessions'], $start, $end, 400, self::organic_filter());
        $landing       = self::ga4_report(['landingPagePlusQueryString'], ['sessions', 'engagedSessions', 'keyEvents'], $start, $end, 25, self::organic_filter(), 'sessions');
        $sources       = self::ga4_report(['sessionSource', 'sessionMedium'], ['sessions', 'keyEvents'], $start, $end, 15, null, 'sessions');
        $events        = self::ga4_report(['eventName'], ['keyEvents'], $start, $end, 15, null, 'keyEvents');

        return [
            'period'        => [$start, $end],
            'previous'      => [$pstart, $pend],
            'channels'      => $channels,
            'prev_channels' => $prev_channels,
            'trend'         => $trend,
            'landing'       => $landing,
            'sources'       => $sources,
            'events'        => $events,
        ];
    }
}
