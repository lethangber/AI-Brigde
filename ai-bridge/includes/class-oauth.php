<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * OAuth 2.1 authorization server for MCP clients: authorization code with PKCE, dynamic client
 * registration (RFC 7591), server metadata (RFC 8414) and protected resource metadata (RFC 9728).
 *
 * All clients are public, so PKCE is what binds a code to the client that asked for it.
 */
class AI_Bridge_OAuth
{
    const MAX_CLIENTS = 200;
    const REGISTRATIONS_PER_HOUR = 30;
    const TOKEN_REQUESTS_PER_WINDOW = 60;
    const TOKEN_WINDOW_SECONDS = 600;
    const CODE_TTL = 600;
    const ACCESS_TTL = DAY_IN_SECONDS;
    const REFRESH_TTL = 90 * DAY_IN_SECONDS;
    const REFRESH_GRACE_SECONDS = 120;
    const ACCESS_GRACE_SECONDS = 60;

    public static function access_ttl()
    {
        $ttl = self::ACCESS_TTL;
        if (function_exists('apply_filters')) {
            $ttl = (int) apply_filters('ai_bridge_oauth_access_ttl', $ttl);
        }
        return max(300, $ttl);
    }

    public static function refresh_ttl()
    {
        $ttl = self::REFRESH_TTL;
        if (function_exists('apply_filters')) {
            $ttl = (int) apply_filters('ai_bridge_oauth_refresh_ttl', $ttl);
        }
        return max(DAY_IN_SECONDS, $ttl);
    }

    public static function refresh_grace_seconds()
    {
        $grace = self::REFRESH_GRACE_SECONDS;
        if (function_exists('apply_filters')) {
            $grace = (int) apply_filters('ai_bridge_oauth_refresh_grace', $grace);
        }
        return max(0, min(600, $grace));
    }

    public static function access_grace_seconds()
    {
        $grace = self::ACCESS_GRACE_SECONDS;
        if (function_exists('apply_filters')) {
            $grace = (int) apply_filters('ai_bridge_oauth_access_grace', $grace);
        }
        return max(0, min(300, $grace));
    }

    public static function init()
    {
        add_action('init', [self::class, 'handle_front_requests'], 1);
    }

    public static function register_routes()
    {
        $public = [
            'register' => 'handle_register',
            'token' => 'handle_token',
            'revoke' => 'handle_revoke',
        ];
        foreach ($public as $route => $method) {
            register_rest_route(AI_Bridge_Server::NAMESPACE, '/oauth/' . $route, [
                'methods' => 'POST',
                'callback' => [self::class, $method],
                'permission_callback' => '__return_true',
            ]);
        }
        register_rest_route(AI_Bridge_Server::NAMESPACE, '/oauth/resource', [
            'methods' => 'GET',
            'callback' => static function () {
                return new WP_REST_Response(self::resource_metadata());
            },
            'permission_callback' => '__return_true',
        ]);
    }

    public static function issuer()
    {
        return untrailingslashit(home_url());
    }

    public static function resource_metadata_url()
    {
        return rest_url(AI_Bridge_Server::NAMESPACE . '/oauth/resource');
    }

    public static function authorize_url()
    {
        return add_query_arg('ai_bridge_oauth', 'authorize', home_url('/'));
    }

    public static function server_metadata()
    {
        return [
            'issuer' => self::issuer(),
            'authorization_endpoint' => self::authorize_url(),
            'token_endpoint' => rest_url(AI_Bridge_Server::NAMESPACE . '/oauth/token'),
            'registration_endpoint' => rest_url(AI_Bridge_Server::NAMESPACE . '/oauth/register'),
            'revocation_endpoint' => rest_url(AI_Bridge_Server::NAMESPACE . '/oauth/revoke'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => array_keys(AI_Bridge_Auth::SCOPES),
        ];
    }

    public static function resource_metadata()
    {
        return [
            'resource' => AI_Bridge_Server::url(),
            'authorization_servers' => [self::issuer()],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => array_keys(AI_Bridge_Auth::SCOPES),
        ];
    }

    private static function is_available()
    {
        return AI_Bridge_Auth::is_enabled() && AI_Bridge_Auth::transport_is_secure();
    }

    public static function handle_front_requests()
    {
        if (isset($_GET['ai_bridge_oauth']) && $_GET['ai_bridge_oauth'] === 'authorize') {
            self::handle_authorize();
            exit;
        }

        $path = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $base = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        $prefix = $base !== '' ? '(?:' . preg_quote($base, '#') . ')?' : '';
        if (preg_match('#^' . $prefix . '/\.well-known/oauth-authorization-server(?:/.*)?$#', $path)) {
            self::send_well_known(self::server_metadata());
        }
        if (preg_match('#^' . $prefix . '/\.well-known/oauth-protected-resource(?:/.*)?$#', $path)) {
            self::send_well_known(self::resource_metadata());
        }
    }

    private static function send_well_known(array $document)
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'OPTIONS') {
            status_header(204);
            header('Access-Control-Allow-Origin: *');
            header('Access-Control-Allow-Methods: GET, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, Authorization, MCP-Protocol-Version');
            header('Cache-Control: no-store');
            exit;
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            status_header(405);
            header('Allow: GET, OPTIONS');
            exit;
        }
        if (!self::is_available()) {
            status_header(404);
            exit;
        }
        status_header(200);
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: *');
        header('Cache-Control: no-store');
        if ($method !== 'HEAD') {
            echo wp_json_encode($document, JSON_UNESCAPED_SLASHES);
        }
        exit;
    }

    /* Dynamic client registration */

    public static function handle_register(WP_REST_Request $request)
    {
        if (!self::is_available()) {
            return self::token_error('temporarily_unavailable', 'AI Bridge is turned off.', 503);
        }

        // Registration is open by design, so it must not let anyone grow the options table without limit.
        $ip_key = 'ai_bridge_reg_' . md5(AI_Bridge_Auth::client_ip());
        $count = (int) get_transient($ip_key);
        if ($count >= self::REGISTRATIONS_PER_HOUR) {
            return self::token_error('too_many_requests', 'Too many registrations. Try again later.', 429);
        }
        set_transient($ip_key, $count + 1, HOUR_IN_SECONDS);

        $uris = $request->get_param('redirect_uris');
        if (!is_array($uris) || !$uris || count($uris) > 10) {
            return self::token_error('invalid_redirect_uri', 'redirect_uris is required.');
        }
        foreach ($uris as $uri) {
            if (!is_string($uri) || !self::redirect_uri_is_valid($uri)) {
                return self::token_error('invalid_redirect_uri', 'A redirect URI is not allowed.');
            }
        }

        $name = $request->get_param('client_name');
        $name = is_string($name) && $name !== ''
            ? (function_exists('mb_strcut') ? mb_strcut(sanitize_text_field($name), 0, 100, 'UTF-8') : substr(sanitize_text_field($name), 0, 100))
            : 'MCP client';
        $id = 'aib_c_' . bin2hex(random_bytes(16));

        $saved = AI_Bridge_Store::insert_client($id, ['name' => $name, 'redirect_uris' => $uris, 'created' => time()]);
        if (!$saved) {
            return self::token_error('server_error', 'Could not store the OAuth client.', 500);
        }
        AI_Bridge_Store::trim_clients(self::MAX_CLIENTS);

        return new WP_REST_Response([
            'client_id' => $id,
            'client_id_issued_at' => time(),
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], 201, ['Cache-Control' => 'no-store']);
    }

    /**
     * HTTPS, plain HTTP on loopback only, or an app's own scheme such as cursor:// or vscode://.
     */
    public static function redirect_uri_is_valid($uri)
    {
        $parts = wp_parse_url($uri);
        if (!is_array($parts) || empty($parts['scheme']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\x7f]/', $uri)) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme === 'https') {
            return !empty($parts['host']);
        }
        if ($scheme === 'http') {
            return self::is_loopback($parts['host'] ?? '');
        }
        if (in_array($scheme, ['javascript', 'data', 'file', 'vbscript', 'about', 'blob', 'ftp'], true)) {
            return false;
        }
        return (bool) preg_match('/^[a-z][a-z0-9+.\-]*$/', $scheme);
    }

    private static function is_loopback($host)
    {
        return in_array(strtolower(trim((string) $host, '[]')), ['localhost', '127.0.0.1', '::1'], true);
    }

    /**
     * Exact match, except that a loopback port may differ (RFC 8252): native apps pick a free port at run time.
     */
    public static function redirect_uri_matches(array $registered, $uri)
    {
        if (in_array($uri, $registered, true)) {
            return true;
        }
        $parts = wp_parse_url($uri);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'http' || !self::is_loopback($parts['host'] ?? '')) {
            return false;
        }
        $strip = static function ($candidate) {
            return preg_replace_callback('#^(http://[^/:?]+|http://\[[^\]]+\])(?::\d+)?#i', static function ($match) {
                return strtolower($match[1]);
            }, $candidate);
        };
        return in_array($strip($uri), array_map($strip, $registered), true);
    }

    /* Authorization endpoint */

    private static function handle_authorize()
    {
        nocache_headers();
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: frame-ancestors 'none'");
        header('Referrer-Policy: no-referrer');

        if (!self::is_available()) {
            wp_die(esc_html__('AI Bridge is turned off on this site.', 'ai-bridge'), 'AI Bridge', ['response' => 503]);
        }

        $source = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
        $param = static function ($key) use ($source) {
            return isset($source[$key]) && is_string($source[$key]) ? wp_unslash($source[$key]) : '';
        };

        $client_id = $param('client_id');
        $redirect_uri = $param('redirect_uri');
        $client = $client_id !== '' ? AI_Bridge_Store::client($client_id) : null;

        // Until both are verified the redirect URI cannot be trusted, so errors stay on this page.
        if (!$client || !self::redirect_uri_matches($client['redirect_uris'], $redirect_uri)) {
            wp_die(esc_html__('Unknown client or redirect URI. Reconnect from your AI tool.', 'ai-bridge'), 'AI Bridge', ['response' => 400]);
        }

        $state = $param('state');
        $resource = $param('resource');
        $challenge = $param('code_challenge');
        if ($param('response_type') !== 'code') {
            self::redirect_back($redirect_uri, ['error' => 'unsupported_response_type', 'state' => $state]);
        }
        if ($param('code_challenge_method') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge)) {
            self::redirect_back($redirect_uri, ['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required.', 'state' => $state]);
        }
        if ($resource !== '' && !self::is_this_resource($resource)) {
            self::redirect_back($redirect_uri, ['error' => 'invalid_target', 'state' => $state]);
        }

        if (!is_user_logged_in()) {
            // Rebuild from the configured site URL, preserving the OAuth request across login.
            $args = [];
            foreach (['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'resource', 'scope'] as $key) {
                $args[$key] = rawurlencode($param($key));
            }
            $here = add_query_arg($args, self::authorize_url());
            wp_safe_redirect(wp_login_url($here));
            exit;
        }
        if (!AI_Bridge_Auth::user_is_allowed(get_current_user_id())) {
            wp_die(esc_html__('Only an administrator can connect an AI tool.', 'ai-bridge'), 'AI Bridge', ['response' => 403]);
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            self::render_consent($client, $client_id, $redirect_uri, $source);
            return;
        }

        check_admin_referer('ai_bridge_oauth_' . $client_id);
        if ($param('decision') !== 'approve') {
            self::redirect_back($redirect_uri, ['error' => 'access_denied', 'state' => $state]);
        }

        $scope = $param('granted_scope');
        if (!isset(AI_Bridge_Auth::SCOPES[$scope])) {
            $scope = 'read';
        }

        $code = 'aib_code_' . bin2hex(random_bytes(32));
        set_transient('ai_bridge_code_' . AI_Bridge_Auth::hash($code), [
            'client_id' => $client_id,
            'redirect_uri' => $redirect_uri,
            'challenge' => $challenge,
            'scope' => $scope,
            'user_id' => get_current_user_id(),
            'resource' => $resource,
        ], self::CODE_TTL);

        AI_Bridge_Store::touch_client($client_id, time());

        self::redirect_back($redirect_uri, ['code' => $code, 'state' => $state, 'iss' => self::issuer()]);
    }

    private static function is_this_resource($resource)
    {
        return untrailingslashit($resource) === untrailingslashit(AI_Bridge_Server::url());
    }

    private static function redirect_back($uri, array $params)
    {
        $params = array_filter($params, static function ($value) {
            return $value !== '';
        });
        // wp_safe_redirect would refuse the client's host; this URI was checked against the client's registration.
        header('Location: ' . $uri . (strpos($uri, '?') === false ? '?' : '&') . http_build_query($params, '', '&', PHP_QUERY_RFC3986), true, 302);
        exit;
    }

    private static function render_consent(array $client, $client_id, $redirect_uri, array $source)
    {
        $requested = 'read';
        foreach (preg_split('/\s+/', (string) ($source['scope'] ?? '')) as $word) {
            if (isset(AI_Bridge_Auth::SCOPES[$word]) && AI_Bridge_Auth::SCOPES[$word] > AI_Bridge_Auth::SCOPES[$requested]) {
                $requested = $word;
            }
        }
        $target = wp_parse_url($redirect_uri);
        $destination = $target['host'] ?? (($target['scheme'] ?? '') . '://');
        $scopes = [
            'read' => __('Read: inspect content including private posts, metadata, email addresses and non-secret files', 'ai-bridge'),
            'content' => __('Content: Read access plus editing posts, pages, media and terms, moderating comments and clearing caches', 'ai-bridge'),
            'full' => __('Full: everything, including files, SQL writes and PHP', 'ai-bridge'),
        ];
        $keep = ['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'resource'];
        $action = add_query_arg('ai_bridge_oauth', 'authorize', home_url('/'));
        ?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php esc_html_e('Connect AI tool', 'ai-bridge'); ?></title>
<style>
body{font:16px/1.5 -apple-system,"Segoe UI",Roboto,sans-serif;background:#f0f0f1;color:#1d2327;margin:0;padding:32px 16px}
main{max-width:480px;margin:auto;background:#fff;border:1px solid #c3c4c7;border-radius:8px;padding:24px}
h1{font-size:20px;margin:0 0 12px}label{display:block;margin:8px 0}.warn{background:#fcf0f1;border-left:4px solid #d63638;padding:8px 12px;margin:16px 0}
button{font:inherit;padding:8px 16px;border-radius:4px;border:1px solid #2271b1;cursor:pointer}.go{background:#2271b1;color:#fff}.no{background:#fff;color:#2271b1}
code{word-break:break-all}
</style>
</head>
<body><main>
    <h1><?php
        /* translators: %s: client name given by the client itself. */
        echo esc_html(sprintf(__('Allow "%s" to access this site?', 'ai-bridge'), $client['name']));
    ?></h1>
    <p><?php esc_html_e('Site:', 'ai-bridge'); ?> <code><?php echo esc_html(self::issuer()); ?></code><br>
    <?php esc_html_e('Signed in as:', 'ai-bridge'); ?> <strong><?php echo esc_html(wp_get_current_user()->user_login); ?></strong><br>
    <?php esc_html_e('Access is sent to:', 'ai-bridge'); ?> <code><?php echo esc_html($destination); ?></code></p>
    <p><?php esc_html_e('The name above is chosen by the client and is not verified. Continue only if you started this connection yourself.', 'ai-bridge'); ?></p>
    <form method="post" action="<?php echo esc_url($action); ?>">
        <?php wp_nonce_field('ai_bridge_oauth_' . $client_id); ?>
        <?php foreach ($keep as $key) : ?>
            <input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr(isset($source[$key]) && is_string($source[$key]) ? wp_unslash($source[$key]) : ''); ?>">
        <?php endforeach; ?>
        <?php foreach ($scopes as $value => $label) : ?>
            <label><input type="radio" name="granted_scope" value="<?php echo esc_attr($value); ?>" <?php checked($requested, $value); ?>> <?php echo esc_html($label); ?></label>
        <?php endforeach; ?>
        <div class="warn"><?php esc_html_e('Full access lets this tool read every secret, change any file and run any code on the site.', 'ai-bridge'); ?></div>
        <button class="go" name="decision" value="approve"><?php esc_html_e('Allow', 'ai-bridge'); ?></button>
        <button class="no" name="decision" value="deny"><?php esc_html_e('Deny', 'ai-bridge'); ?></button>
    </form>
</main></body></html>
        <?php
    }

    /* Token endpoint */

    public static function handle_token(WP_REST_Request $request)
    {
        if (!self::is_available()) {
            return self::token_error('temporarily_unavailable', 'AI Bridge is turned off.', 503);
        }
        if (function_exists('get_transient') && function_exists('set_transient')) {
            $limit = function_exists('apply_filters') ? (int) apply_filters('ai_bridge_token_rate_limit', self::TOKEN_REQUESTS_PER_WINDOW) : self::TOKEN_REQUESTS_PER_WINDOW;
            if ($limit > 0) {
                $ip_hash = md5(AI_Bridge_Auth::client_ip());
                $ip_key = 'ai_bridge_tok_' . $ip_hash;
                $exp_key = 'ai_bridge_tok_exp_' . $ip_hash;
                $now = time();
                $exp = (int) get_transient($exp_key);
                if ($exp <= $now) {
                    $exp = $now + self::TOKEN_WINDOW_SECONDS;
                    set_transient($exp_key, $exp, self::TOKEN_WINDOW_SECONDS);
                    $count = 0;
                } else {
                    $count = (int) get_transient($ip_key);
                }
                if ($count >= $limit) {
                    return self::token_error('too_many_requests', 'Too many token requests. Try again later.', 429);
                }
                set_transient($ip_key, $count + 1, max(1, $exp - $now));
            }
        }
        switch ($request->get_param('grant_type')) {
            case 'authorization_code':
                return self::exchange_code($request);
            case 'refresh_token':
                return self::exchange_refresh($request);
            default:
                return self::token_error('unsupported_grant_type', 'Unsupported grant_type.');
        }
    }

    private static function exchange_code(WP_REST_Request $request)
    {
        $code = (string) $request->get_param('code');
        $key = 'ai_bridge_code_' . AI_Bridge_Auth::hash($code);
        $stored = get_transient($key);
        // Two workers can read the same code. Only the one that removes it may continue.
        if (!is_array($stored) || !delete_transient($key)) {
            return self::token_error('invalid_grant', 'The code is invalid or has expired.');
        }

        if (!hash_equals($stored['client_id'], (string) $request->get_param('client_id'))
            || !hash_equals($stored['redirect_uri'], (string) $request->get_param('redirect_uri'))) {
            return self::token_error('invalid_grant', 'The code was issued to another client.');
        }

        $verifier = (string) $request->get_param('code_verifier');
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (!preg_match('/^[A-Za-z0-9._~\-]{43,128}$/', $verifier) || !hash_equals($stored['challenge'], $computed)) {
            return self::token_error('invalid_grant', 'PKCE verification failed.');
        }

        $resource = (string) $request->get_param('resource');
        if ($resource !== '' && !self::is_this_resource($resource)) {
            return self::token_error('invalid_target', 'Unknown resource.');
        }
        if (!AI_Bridge_Auth::user_is_allowed((int) $stored['user_id'])) {
            return self::token_error('invalid_grant', 'The approving user is no longer an administrator.');
        }

        $client = AI_Bridge_Store::client($stored['client_id']);
        $tokens = self::new_token_pair();
        $access_ttl = self::access_ttl();
        $refresh_ttl = self::refresh_ttl();

        $saved = AI_Bridge_Store::insert_credential([
            'kind' => 'oauth',
            'label' => $client['name'] ?? 'MCP client',
            'scope' => $stored['scope'],
            'user_id' => (int) $stored['user_id'],
            'client_id' => $stored['client_id'],
            'token_hash' => AI_Bridge_Auth::hash($tokens['access']),
            'refresh_hash' => AI_Bridge_Auth::hash($tokens['refresh']),
            'expires' => time() + $access_ttl,
            'refresh_expires' => time() + $refresh_ttl,
        ]);
        if ($saved === false) {
            return self::token_error('server_error', 'Could not store the OAuth credential.', 500);
        }

        return self::token_response($tokens, $stored['scope'], $access_ttl);
    }

    private static function extract_client_id(WP_REST_Request $request)
    {
        $client_id = (string) $request->get_param('client_id');
        if ($client_id !== '') {
            return $client_id;
        }
        $auth = method_exists($request, 'get_header') ? (string) $request->get_header('authorization') : '';
        if ($auth === '') {
            foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] as $key) {
                if (!empty($_SERVER[$key]) && is_string($_SERVER[$key])) {
                    $auth = $_SERVER[$key];
                    break;
                }
            }
        }
        if (preg_match('/^Basic\s+(\S+)$/i', trim($auth), $m)) {
            $decoded = base64_decode($m[1], true);
            if (is_string($decoded) && strpos($decoded, ':') !== false) {
                $parts = explode(':', $decoded, 2);
                return rawurldecode($parts[0]);
            }
        }
        return '';
    }

    private static function exchange_refresh(WP_REST_Request $request)
    {
        $resource = $request->get_param('resource');
        if ($resource !== null && (!is_string($resource) || ($resource !== '' && !self::is_this_resource($resource)))) {
            return self::token_error('invalid_target', 'Unknown resource.');
        }
        $raw_refresh = (string) $request->get_param('refresh_token');
        if ($raw_refresh === '') {
            return self::token_error('invalid_grant', 'The refresh token is not valid.');
        }
        $hash = AI_Bridge_Auth::hash($raw_refresh);
        $client_id = self::extract_client_id($request);
        $row = AI_Bridge_Store::find_by_refresh_hash($hash);

        if (!$row) {
            $grace_response = self::try_refresh_grace($raw_refresh, $hash, $client_id);
            if ($grace_response !== null) {
                return $grace_response;
            }
            return self::token_error('invalid_grant', 'The refresh token is not valid.');
        }

        if ($row['kind'] !== 'oauth'
            || ($client_id !== '' && !hash_equals($row['client_id'], $client_id))
            || $row['refresh_expires'] < time()
            || !AI_Bridge_Auth::user_is_allowed($row['user_id'])) {
            return self::token_error('invalid_grant', 'The refresh token is not valid.');
        }

        // Rotated on every use, with a short idempotent grace window so concurrent workers or a
        // dropped refresh response can recover the rotated pair instead of breaking the connection.
        $old_access_hash = (string) $row['token_hash'];
        $tokens = self::new_token_pair();
        $now = time();
        $access_ttl = self::access_ttl();
        $refresh_ttl = self::refresh_ttl();
        $new_refresh_hash = AI_Bridge_Auth::hash($tokens['refresh']);
        $rotated = AI_Bridge_Store::rotate_credential($row['id'], $hash, [
            'token_hash' => AI_Bridge_Auth::hash($tokens['access']),
            'refresh_hash' => $new_refresh_hash,
            'expires' => $now + $access_ttl,
            'refresh_expires' => $now + $refresh_ttl,
        ], static function () use ($row, $raw_refresh, $hash, $old_access_hash, $tokens, $new_refresh_hash, $now) {
            self::store_rotation_grace($row, $raw_refresh, $hash, $old_access_hash, $tokens, $new_refresh_hash, $now);
        });
        if ($rotated === null) {
            return self::token_error('temporarily_unavailable', 'Could not save the refreshed credential. Try again later.', 503);
        }
        if (!$rotated) {
            // Another concurrent request rotated this refresh token between our SELECT and UPDATE.
            $grace_response = self::try_refresh_grace($raw_refresh, $hash, $client_id);
            if ($grace_response !== null) {
                return $grace_response;
            }
            return self::token_error('invalid_grant', 'The refresh token is not valid.');
        }

        AI_Bridge_Store::touch_client($row['client_id'], $now);

        return self::token_response($tokens, $row['scope'], $access_ttl);
    }

    private static function store_rotation_grace(array $row, $raw_refresh, $old_refresh_hash, $old_access_hash, array $new_tokens, $new_refresh_hash, $now)
    {
        if (!function_exists('set_transient')) {
            return;
        }
        self::clear_grace_for_credential($row['id']);

        $refresh_grace = self::refresh_grace_seconds();
        $access_grace = self::access_grace_seconds();
        $tracked = [];

        if ($refresh_grace > 0) {
            $sealed = self::seal_grace_pair($new_tokens, $raw_refresh);
            if ($sealed !== null) {
                $rkey = 'ai_bridge_grace_refresh_' . $old_refresh_hash;
                set_transient($rkey, [
                    'credential_id' => $row['id'],
                    'new_refresh_hash' => $new_refresh_hash,
                    'expires' => $now + $refresh_grace,
                    'sealed' => $sealed,
                ], $refresh_grace);
                $tracked[] = $rkey;
            }
        }

        // Rotation can keep in-flight requests alive, but cannot revive an expired access token.
        if (!empty($row['expires'])) {
            $access_grace = min($access_grace, (int) $row['expires'] - $now);
        }
        if ($access_grace > 0 && $old_access_hash !== '') {
            $akey = 'ai_bridge_grace_access_' . $old_access_hash;
            set_transient($akey, [
                'credential_id' => $row['id'],
                'new_refresh_hash' => $new_refresh_hash,
                'expires' => $now + $access_grace,
            ], $access_grace);
            $tracked[] = $akey;
        }

        if ($tracked) {
            set_transient('ai_bridge_grace_cred_' . $row['id'], $tracked, max($refresh_grace, $access_grace) + 60);
        }
    }

    private static function try_refresh_grace($raw_refresh, $old_refresh_hash, $client_id)
    {
        if (self::refresh_grace_seconds() <= 0 || !function_exists('get_transient')) {
            return null;
        }
        $grace = get_transient('ai_bridge_grace_refresh_' . $old_refresh_hash);
        if (!is_array($grace) || empty($grace['credential_id']) || empty($grace['sealed']) || (int) ($grace['expires'] ?? 0) < time()) {
            return null;
        }
        $live = AI_Bridge_Store::find_by_id($grace['credential_id']);
        if (!$live
            || $live['kind'] !== 'oauth'
            || ($client_id !== '' && !hash_equals($live['client_id'], $client_id))
            || $live['refresh_expires'] < time()
            || !AI_Bridge_Auth::user_is_allowed($live['user_id'])
            || !hash_equals((string) $live['refresh_hash'], (string) ($grace['new_refresh_hash'] ?? ''))) {
            return null;
        }
        $pair = self::unseal_grace_pair((string) $grace['sealed'], $raw_refresh);
        if (!is_array($pair) || empty($pair['access']) || empty($pair['refresh'])) {
            return null;
        }
        $remaining = max(60, (int) $live['expires'] - time());
        return self::token_response($pair, $live['scope'], $remaining);
    }

    public static function clear_grace_for_credential($credential_id)
    {
        if (!function_exists('get_transient') || !function_exists('delete_transient')) {
            return;
        }
        $index_key = 'ai_bridge_grace_cred_' . (string) $credential_id;
        $keys = get_transient($index_key);
        if (is_array($keys)) {
            foreach ($keys as $key) {
                if (is_string($key) && $key !== '') {
                    delete_transient($key);
                }
            }
        }
        delete_transient($index_key);
    }

    private static function grace_key($raw_refresh)
    {
        $salt = function_exists('wp_salt') ? wp_salt('auth') : (defined('AUTH_KEY') ? AUTH_KEY : 'ai-bridge-grace-salt');
        return hash('sha256', 'ai_bridge_grace_v1|' . (string) $raw_refresh . '|' . (string) $salt, true);
    }

    private static function seal_grace_pair(array $tokens, $raw_refresh)
    {
        $plaintext = wp_json_encode(['access' => $tokens['access'], 'refresh' => $tokens['refresh']]);
        if (!is_string($plaintext) || $plaintext === '') {
            return null;
        }
        $key = self::grace_key($raw_refresh);
        if (function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($cipher !== false && strlen($tag) === 16) {
                return 'gcm:' . base64_encode($iv . $tag . $cipher);
            }
        }
        // Authenticated stream fallback when OpenSSL AES-GCM is unavailable.
        $nonce = random_bytes(16);
        $stream = '';
        for ($i = 0; strlen($stream) < strlen($plaintext); $i++) {
            $stream .= hash_hmac('sha256', $nonce . pack('N', $i), $key, true);
        }
        $cipher = $plaintext ^ substr($stream, 0, strlen($plaintext));
        $mac = hash_hmac('sha256', $nonce . $cipher, $key, true);
        return 'hmac:' . base64_encode($nonce . $mac . $cipher);
    }

    private static function unseal_grace_pair($sealed, $raw_refresh)
    {
        $key = self::grace_key($raw_refresh);
        if (strpos($sealed, 'gcm:') === 0 && function_exists('openssl_decrypt')) {
            $raw = base64_decode(substr($sealed, 4), true);
            if (!is_string($raw) || strlen($raw) <= 28) {
                return null;
            }
            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $cipher = substr($raw, 28);
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            return is_string($plain) ? json_decode($plain, true) : null;
        }
        if (strpos($sealed, 'hmac:') === 0) {
            $raw = base64_decode(substr($sealed, 5), true);
            if (!is_string($raw) || strlen($raw) <= 48) {
                return null;
            }
            $nonce = substr($raw, 0, 16);
            $mac = substr($raw, 16, 32);
            $cipher = substr($raw, 48);
            $expected = hash_hmac('sha256', $nonce . $cipher, $key, true);
            if (!hash_equals($expected, $mac)) {
                return null;
            }
            $stream = '';
            for ($i = 0; strlen($stream) < strlen($cipher); $i++) {
                $stream .= hash_hmac('sha256', $nonce . pack('N', $i), $key, true);
            }
            $plain = $cipher ^ substr($stream, 0, strlen($cipher));
            return json_decode($plain, true);
        }
        return null;
    }

    public static function handle_revoke(WP_REST_Request $request)
    {
        $hash = AI_Bridge_Auth::hash((string) $request->get_param('token'));
        $id = AI_Bridge_Store::oauth_id_for_revocation($hash);
        if ($id === null && function_exists('get_transient')) {
            $grace = get_transient('ai_bridge_grace_refresh_' . $hash);
            if (!is_array($grace)) {
                $grace = get_transient('ai_bridge_grace_access_' . $hash);
            }
            if (is_array($grace) && !empty($grace['credential_id'])) {
                $id = AI_Bridge_Store::oauth_id_for_revocation($hash, $grace['credential_id']);
            }
        }
        if ($id === false || ($id !== null && !AI_Bridge_Auth::revoke($id))) {
            return self::token_error('temporarily_unavailable', 'Could not revoke the credential. Try again later.', 503);
        }
        // RFC 7009: the answer is the same for tokens that do not exist.
        return new WP_REST_Response(null, 200);
    }

    public static function prune()
    {
        AI_Bridge_Store::delete_expired_oauth(time());
    }

    private static function new_token_pair()
    {
        return ['access' => 'aib_' . bin2hex(random_bytes(32)), 'refresh' => 'aib_r_' . bin2hex(random_bytes(32))];
    }

    private static function token_response(array $tokens, $scope, $expires_in = null)
    {
        return new WP_REST_Response([
            'access_token' => $tokens['access'],
            'token_type' => 'Bearer',
            'expires_in' => $expires_in !== null ? (int) $expires_in : self::access_ttl(),
            'refresh_token' => $tokens['refresh'],
            'scope' => $scope,
        ], 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private static function token_error($error, $description, $status = 400)
    {
        return new WP_REST_Response(['error' => $error, 'error_description' => $description], $status, ['Cache-Control' => 'no-store']);
    }
}
