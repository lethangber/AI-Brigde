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
    const OPTION = 'ai_bridge_tokens';
    const SCOPES = ['read' => 1, 'content' => 2, 'full' => 3];

    /** @var array|null The connection handling the current request. */
    private static $context = null;

    public static function context()
    {
        return self::$context;
    }

    public static function has_scope($required)
    {
        if (self::$context === null) {
            return false;
        }
        return self::SCOPES[self::$context['scope']] >= self::SCOPES[$required];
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

        $origin_error = self::check_origin($request);
        if ($origin_error) {
            return $origin_error;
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

        return self::unauthorized();
    }

    private static function authenticate_token($token)
    {
        $hash = self::hash($token);
        $tokens = self::all();

        foreach ($tokens as $id => $row) {
            if (!hash_equals($row['hash'], $hash)) {
                continue;
            }
            if (!empty($row['expires']) && (int) $row['expires'] < time()) {
                return self::unauthorized();
            }
            if (!self::user_is_allowed((int) $row['user_id'])) {
                return new WP_Error('ai_bridge_forbidden', 'The owner of this token is no longer an administrator.', ['status' => 403]);
            }

            wp_set_current_user((int) $row['user_id']);
            self::$context = [
                'token_id' => $id,
                'label' => $row['label'],
                'scope' => $row['scope'],
                'user_id' => (int) $row['user_id'],
            ];

            if (time() - (int) ($row['last_used'] ?? 0) > MINUTE_IN_SECONDS) {
                $tokens[$id]['last_used'] = time();
                update_option(self::OPTION, $tokens, false);
            }
            return true;
        }

        return self::unauthorized();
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
     * Some Apache and FastCGI setups strip the Authorization header, so X-AI-Bridge-Token is accepted as well.
     */
    private static function read_bearer_token(WP_REST_Request $request)
    {
        $custom = (string) $request->get_header('x_ai_bridge_token');
        if ($custom !== '') {
            return trim($custom);
        }

        $header = (string) $request->get_header('authorization');
        if ($header === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $header = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $matches)) {
            return $matches[1];
        }
        return '';
    }

    public static function all()
    {
        $tokens = get_option(self::OPTION, []);
        return is_array($tokens) ? $tokens : [];
    }

    /**
     * @return string The plain token. It is only ever available here; just its hash is stored.
     */
    public static function create($label, $scope, $user_id, $expires_at = 0)
    {
        $token = 'aib_' . bin2hex(random_bytes(32));
        $tokens = self::all();
        $tokens[bin2hex(random_bytes(8))] = [
            'label' => $label,
            'scope' => isset(self::SCOPES[$scope]) ? $scope : 'read',
            'user_id' => (int) $user_id,
            'hash' => self::hash($token),
            'created' => time(),
            'expires' => (int) $expires_at,
            'last_used' => 0,
        ];
        update_option(self::OPTION, $tokens, false);
        return $token;
    }

    public static function revoke($id)
    {
        $tokens = self::all();
        unset($tokens[$id]);
        update_option(self::OPTION, $tokens, false);
    }

    public static function save(array $tokens)
    {
        update_option(self::OPTION, $tokens, false);
    }

    public static function hash($token)
    {
        return hash('sha256', $token);
    }
}
