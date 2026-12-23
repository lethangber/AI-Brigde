<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Connection tokens and request authentication.
 *
 * Tokens only authenticate the MCP route. They never log anyone in to wp-admin or the rest of the REST API.
 */
class AI_Bridge_Auth
{
    const SCOPES = ['read' => 1, 'content' => 2, 'full' => 3];
    const AUTH_FAILURES_PER_WINDOW = 60;
    const AUTH_WINDOW_SECONDS = 600;
    const AUTH_LOG_PER_HOUR = 20;

    /** @var array|null The connection handling the current request. */
    private static $context = null;

    public static function context()
    {
        return self::$context;
    }

    public static function has_scope($required)
    {
        $granted = self::$context['scope'] ?? null;
        if (!is_string($granted) || !is_string($required) || !isset(self::SCOPES[$granted], self::SCOPES[$required])) {
            return false;
        }
        return self::SCOPES[$granted] >= self::SCOPES[$required];
    }

    public static function user_is_allowed($user_id)
    {
        if (is_multisite()) {
            return is_super_admin($user_id);
        }
        return user_can($user_id, 'manage_options');
    }

    public static function is_enabled()
    {
        if (defined('AI_BRIDGE_DISABLE') && AI_BRIDGE_DISABLE) {
            return false;
        }
        return get_option('ai_bridge_enabled') === '1';
    }

    /**
     * Whether credentials may travel over this connection.
     */
    public static function transport_is_secure()
    {
        if (is_ssl() || wp_get_environment_type() === 'local') {
            return true;
        }
        $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || preg_match('/\.(localhost|test|local)$/', $host)) {
            return true;
        }
        // For sites behind a proxy that terminates TLS without telling WordPress.
        return (bool) apply_filters('ai_bridge_allow_insecure_transport', false);
    }

    public static function client_ip()
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        if (function_exists('apply_filters')) {
            $ip = (string) apply_filters('ai_bridge_client_ip', $ip);
        }
        return substr(trim($ip), 0, 45);
    }

    public static function is_tool_disabled($name)
    {
        $disabled = false;
        if ($name === 'php_execute') {
            $disabled = (defined('AI_BRIDGE_DISABLE_PHP_EXEC') && AI_BRIDGE_DISABLE_PHP_EXEC)
                || (function_exists('get_option') && get_option('ai_bridge_disable_php_exec') === '1');
        } elseif ($name === 'wp_cli') {
            $disabled = (defined('AI_BRIDGE_DISABLE_WP_CLI') && AI_BRIDGE_DISABLE_WP_CLI)
                || (function_exists('get_option') && get_option('ai_bridge_disable_wp_cli') === '1');
        }
        if (function_exists('apply_filters')) {
            $disabled = (bool) apply_filters('ai_bridge_tool_disabled', $disabled, $name);
        }
        return $disabled;
    }

    public static function issue_probe_token()
    {
        $token = bin2hex(random_bytes(12));
        if (function_exists('set_transient')) {
            set_transient('ai_bridge_probe_' . self::hash($token), '1', 30);
        }
        return $token;
    }

    public static function is_valid_probe(WP_REST_Request $request)
    {
        $token = trim((string) $request->get_header('x_ai_bridge_probe'));
        if ($token === '' || !function_exists('get_transient')) {
            return false;
        }
        $key = 'ai_bridge_probe_' . self::hash($token);
        if (get_transient($key) === '1') {
            if (function_exists('delete_transient')) {
                delete_transient($key);
            }
            return true;
        }
        return false;
    }

    /**
     * @return true|WP_Error
     */
    public static function authenticate(WP_REST_Request $request)
    {
        self::$context = null;
        if (!self::is_enabled()) {
            return new WP_Error('ai_bridge_disabled', 'AI Bridge is turned off on this site.', ['status' => 503]);
        }
        if (!self::transport_is_secure()) {
            return new WP_Error('ai_bridge_https_required', 'AI Bridge requires HTTPS.', ['status' => 403]);
        }

        // Internal loopback health probe from PHP/.htaccess verification: return 401 without polluting logs or rate limits.
        if (self::is_valid_probe($request)) {
            return self::unauthorized();
        }

        $origin_error = self::check_origin($request);
        if ($origin_error) {
            self::record_auth_failure('Rejected origin: ' . (string) $request->get_header('origin'));
            return $origin_error;
        }

        if (self::is_rate_limited()) {
            return new WP_Error('ai_bridge_rate_limited', 'Too many failed authentication attempts. Try again later.', ['status' => 429]);
        }

        $token = self::read_bearer_token($request);
        if ($token !== '') {
            return self::authenticate_token($token);
        }

        // Application Passwords only. A browser session is deliberately not accepted here.
        if (function_exists('rest_get_authenticated_app_password') && rest_get_authenticated_app_password() && self::user_is_allowed(get_current_user_id())) {
            $user = wp_get_current_user();
            self::$context = [
                'token_id' => 'app-password',
                'label' => 'Application Password: ' . $user->user_login,
                'scope' => 'full',
                'user_id' => $user->ID,
            ];
            return true;
        }

        // Unauthenticated OAuth discovery probes carry no credentials; answer 401 without tripping
        // brute-force rate limits or spamming the activity log.
        if (self::has_credential_attempt($request)) {
            self::record_auth_failure('Missing or invalid credentials.');
        }
        return self::unauthorized();
    }

    private static function has_credential_attempt(WP_REST_Request $request)
    {
        if (trim((string) $request->get_header('authorization')) !== ''
            || trim((string) $request->get_header('x_ai_bridge_token')) !== ''
            || trim((string) $request->get_header('x_ai_bridge_probe')) !== '') {
            return true;
        }
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER'] as $key) {
            if (!empty($_SERVER[$key])) {
                return true;
            }
        }
        return false;
    }

    private static function authenticate_token($token)
    {
        $hash = self::hash($token);
        $row = AI_Bridge_Store::find_by_token_hash($hash);
        if ($row) {
            if (!empty($row['expires']) && $row['expires'] < time()) {
                // Known credential whose access token naturally expired: let the client refresh
                // cleanly without penalizing the IP's brute-force rate limit.
                return self::unauthorized();
            }
        } else {
            $row = self::find_grace_access_credential($hash);
            if (!$row) {
                self::record_auth_failure('Invalid or expired bearer token.');
                return self::unauthorized();
            }
        }
        if (!self::user_is_allowed($row['user_id'])) {
            self::record_auth_failure('Token owner is no longer an administrator.');
            return new WP_Error('ai_bridge_forbidden', 'The owner of this token is no longer an administrator.', ['status' => 403]);
        }

        wp_set_current_user($row['user_id']);
        self::$context = [
            'token_id' => $row['id'],
            'label' => $row['label'],
            'scope' => $row['scope'],
            'user_id' => $row['user_id'],
        ];

        if (time() - $row['last_used'] > MINUTE_IN_SECONDS) {
            AI_Bridge_Store::touch_credential($row['id'], time());
        }
        return true;
    }

    private static function find_grace_access_credential($hash)
    {
        if (!function_exists('get_transient')) {
            return null;
        }
        if (class_exists('AI_Bridge_OAuth') && AI_Bridge_OAuth::access_grace_seconds() <= 0) {
            return null;
        }
        $grace = get_transient('ai_bridge_grace_access_' . $hash);
        if (!is_array($grace) || empty($grace['credential_id']) || (int) ($grace['expires'] ?? 0) < time()) {
            return null;
        }
        $live = AI_Bridge_Store::find_by_id($grace['credential_id']);
        if (!$live || $live['kind'] !== 'oauth' || (!empty($live['refresh_expires']) && $live['refresh_expires'] < time())
            || !hash_equals((string) $live['refresh_hash'], (string) ($grace['new_refresh_hash'] ?? ''))) {
            return null;
        }
        return $live;
    }

    /**
     * Runs a callback as a connection that is not an MCP request, such as an ability run by a signed-in
     * administrator, then restores the previous context.
     */
    public static function run_as(array $context, callable $callback)
    {
        $previous = self::$context;
        self::$context = $context;
        try {
            return $callback();
        } finally {
            self::$context = $previous;
        }
    }

    private static function unauthorized()
    {
        rest_get_server()->send_header('WWW-Authenticate', sprintf('Bearer realm="ai-bridge", resource_metadata="%s"', AI_Bridge_OAuth::resource_metadata_url()));
        return new WP_Error('ai_bridge_unauthorized', 'Missing, invalid or expired credentials.', ['status' => 401]);
    }

    /**
     * Reject browser pages on other origins, as the MCP transport specification requires.
     */
    private static function check_origin(WP_REST_Request $request)
    {
        $origin = (string) $request->get_header('origin');
        if ($origin === '') {
            return null;
        }
        $allowed = apply_filters('ai_bridge_allowed_origins', [home_url(), site_url()]);
        foreach ($allowed as $candidate) {
            if (self::normalized_origin($origin) !== null && self::normalized_origin($candidate) === self::normalized_origin($origin)) {
                return null;
            }
        }
        return new WP_Error('ai_bridge_bad_origin', 'This Origin is not allowed.', ['status' => 403]);
    }

    private static function normalized_origin($url)
    {
        $p = wp_parse_url($url);
        if (!is_array($p) || empty($p['host']) || empty($p['scheme']) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        return $scheme . '://' . strtolower($p['host']) . ':' . ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    /**
     * Some Apache and FastCGI setups strip or rename the Authorization header, so X-AI-Bridge-Token
     * and common server/Apache fallbacks are checked as well.
     */
    private static function read_bearer_token(WP_REST_Request $request)
    {
        $custom = (string) $request->get_header('x_ai_bridge_token');
        if ($custom !== '') {
            return trim($custom);
        }

        $header = (string) $request->get_header('authorization');
        if ($header === '') {
            foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] as $key) {
                if (!empty($_SERVER[$key]) && is_string($_SERVER[$key])) {
                    $header = $_SERVER[$key];
                    break;
                }
            }
        }
        if ($header === '' && (function_exists('apache_request_headers') || function_exists('getallheaders'))) {
            $raw_headers = function_exists('apache_request_headers') ? apache_request_headers() : getallheaders();
            if (is_array($raw_headers)) {
                foreach ($raw_headers as $name => $value) {
                    $lower = strtolower((string) $name);
                    if ($lower === 'x-ai-bridge-token' && is_string($value) && trim($value) !== '') {
                        return trim($value);
                    }
                    if ($lower === 'authorization' && is_string($value) && trim($value) !== '') {
                        $header = $value;
                    }
                }
            }
        }
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $matches)) {
            return $matches[1];
        }
        return '';
    }

    public static function all()
    {
        return AI_Bridge_Store::credentials();
    }

    /**
     * @return string|WP_Error The plain token, or WP_Error if saving failed.
     */
    public static function create($label, $scope, $user_id, $expires_at = 0)
    {
        $token = 'aib_' . bin2hex(random_bytes(32));
        $trimmed_label = function_exists('mb_strcut') ? mb_strcut((string) $label, 0, 191, 'UTF-8') : substr((string) $label, 0, 191);
        $id = AI_Bridge_Store::insert_credential([
            'kind' => 'token',
            'label' => $trimmed_label,
            'scope' => isset(self::SCOPES[$scope]) ? $scope : 'read',
            'user_id' => (int) $user_id,
            'token_hash' => self::hash($token),
            'expires' => (int) $expires_at,
        ]);
        if ($id === false) {
            return new WP_Error('store_failed', 'Could not save the access token to the database.');
        }
        return $token;
    }

    public static function revoke($id)
    {
        // A concurrent revocation can have already removed the row. Only a failed DELETE needs a retry.
        if ((string) $id === '' || !AI_Bridge_Store::delete_credential($id, true)) {
            return false;
        }
        if (class_exists('AI_Bridge_OAuth')) {
            AI_Bridge_OAuth::clear_grace_for_credential($id);
        }
        return true;
    }

    public static function revoke_all()
    {
        $oauth_ids = class_exists('AI_Bridge_OAuth') ? AI_Bridge_Store::oauth_credential_ids() : [];
        if (!AI_Bridge_Store::delete_all_credentials()) {
            return false;
        }
        foreach ($oauth_ids as $id) {
            AI_Bridge_OAuth::clear_grace_for_credential($id);
        }
        return true;
    }

    private static function is_rate_limited()
    {
        if (!function_exists('get_transient')) {
            return false;
        }
        $limit = (int) apply_filters('ai_bridge_auth_rate_limit', self::AUTH_FAILURES_PER_WINDOW);
        if ($limit <= 0) {
            return false;
        }
        $ip_hash = md5(self::client_ip());
        $exp = (int) get_transient('ai_bridge_auth_fail_exp_' . $ip_hash);
        if ($exp > 0 && $exp <= time()) {
            return false;
        }
        $key = 'ai_bridge_auth_fail_' . $ip_hash;
        return (int) get_transient($key) >= $limit;
    }

    private static function record_auth_failure($reason)
    {
        if (function_exists('get_transient') && function_exists('set_transient')) {
            $ip_hash = md5(self::client_ip());
            $fail_key = 'ai_bridge_auth_fail_' . $ip_hash;
            $exp_key = 'ai_bridge_auth_fail_exp_' . $ip_hash;
            $now = time();
            $exp = (int) get_transient($exp_key);
            if ($exp <= $now) {
                $exp = $now + self::AUTH_WINDOW_SECONDS;
                set_transient($exp_key, $exp, self::AUTH_WINDOW_SECONDS);
                $count = 0;
            } else {
                $count = (int) get_transient($fail_key);
            }
            set_transient($fail_key, $count + 1, max(1, $exp - $now));

            $log_key = 'ai_bridge_auth_log_' . $ip_hash;
            $logged = (int) get_transient($log_key);
            if ($logged >= self::AUTH_LOG_PER_HOUR) {
                return;
            }
            set_transient($log_key, $logged + 1, HOUR_IN_SECONDS);
        }
        if (class_exists('AI_Bridge_Logger')) {
            AI_Bridge_Logger::log_event('auth_failed', 'error', $reason);
        }
    }

    public static function hash($token)
    {
        return hash('sha256', $token);
    }
}
