<?php
// Regression checks for connection stability fixes:
// - OAuth refresh grace window (concurrent workers / dropped responses), encrypted at rest, instant revocation
// - In-flight access token grace window + instant revocation
// - Refresh with omitted client_id or Basic Auth client_id, rejecting mismatched client_id
// - Active OAuth clients protected from trim_clients() and touched on refresh
// - Unauthenticated discovery probes & known expired tokens do not poison IP rate limit
// - Fixed-window rate limiting + Apache/FastCGI Authorization header fallbacks
// - Forward-compatible MCP-Protocol-Version negotiation

$tmp_root = sys_get_temp_dir() . '/aib-v151-' . bin2hex(random_bytes(4));
mkdir($tmp_root . '/wp-admin/includes', 0777, true);
file_put_contents($tmp_root . '/wp-admin/includes/upgrade.php', '<?php');

define('ABSPATH', $tmp_root . '/');
define('AI_BRIDGE_VERSION', '1.5.1');
define('AI_BRIDGE_DIR', dirname(__DIR__) . '/ai-bridge/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('AUTH_KEY', 'unit-test-auth-key-32bytes-minimum');

class WP_Error {
    public $code;
    private $message;
    public $data;
    public function __construct($code, $message = '', $data = null) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
class WP_REST_Request {
    private $method;
    private $headers;
    private $params;
    private $body;
    public function __construct($method = 'POST', $headers = [], $params = [], $body = '') {
        $this->method = $method;
        $this->headers = array_change_key_case($headers, CASE_LOWER);
        $this->params = $params;
        $this->body = $body;
    }
    public function get_method() { return $this->method; }
    public function get_header($k) { return $this->headers[strtolower($k)] ?? ''; }
    public function get_param($k) { return $this->params[$k] ?? null; }
    public function get_body() { return $this->body; }
}
class WP_REST_Response {
    public $data;
    public $status;
    public $headers;
    public function __construct($d, $s = 200, $h = []) { $this->data = $d; $this->status = $s; $this->headers = $h; }
}
class Fake_Rest_Server {
    public $headers = [];
    public function send_header($k, $v) { $this->headers[$k] = $v; }
}

$GLOBALS['rest_server'] = new Fake_Rest_Server();
$GLOBALS['options'] = ['ai_bridge_enabled' => '1'];
$GLOBALS['transients'] = [];
$GLOBALS['filters_map'] = [];
$GLOBALS['current_user_id'] = 0;
$GLOBALS['mock_screen'] = null;
$GLOBALS['removed_action_hooks'] = [];

function get_current_screen() { return $GLOBALS['mock_screen']; }
function remove_all_actions($hook) { $GLOBALS['removed_action_hooks'][] = $hook; return true; }

function rest_get_server() { return $GLOBALS['rest_server']; }
function apply_filters($h, $v, ...$args) {
    return isset($GLOBALS['filters_map'][$h]) ? call_user_func($GLOBALS['filters_map'][$h], $v, ...$args) : $v;
}
function add_filter($h, $cb, $p = 10, $a = 1) {}
function remove_filter($h, $cb) {}
function is_wp_error($x) { return $x instanceof WP_Error; }
function is_ssl() { return true; }
function is_multisite() { return false; }
function user_can($id, $cap) { return (int) $id === 1; }
function wp_set_current_user($id) { $GLOBALS['current_user_id'] = (int) $id; }
function home_url($p = '') { return 'https://example.test' . $p; }
function site_url($p = '') { return 'https://example.test' . $p; }
function rest_url($p = '') { return 'https://example.test/wp-json/' . ltrim($p, '/'); }
function untrailingslashit($s) { return rtrim((string) $s, '/'); }
function wp_parse_url($url, $c = -1) { return parse_url($url, $c); }
function wp_salt($scheme = 'auth') { return 'wp-salt-' . $scheme . '-unit-test'; }
function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
function set_transient($k, $v, $t = 0) { $GLOBALS['transients'][$k] = $v; return true; }
function delete_transient($k) { unset($GLOBALS['transients'][$k]); return true; }

require __DIR__ . '/wpdb-sqlite.php';
require AI_BRIDGE_DIR . 'includes/class-store.php';
require AI_BRIDGE_DIR . 'includes/class-auth.php';
require AI_BRIDGE_DIR . 'includes/class-logger.php';
require AI_BRIDGE_DIR . 'includes/class-tools.php';
require AI_BRIDGE_DIR . 'includes/class-server.php';
require AI_BRIDGE_DIR . 'includes/class-oauth.php';
require AI_BRIDGE_DIR . 'includes/class-admin.php';

function check($cond, $label) {
    if (!$cond) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
    echo 'PASS: ' . $label . PHP_EOL;
}

AI_Bridge_Store::install();
AI_Bridge_Logger::install();
$_SERVER['REMOTE_ADDR'] = '198.51.100.10';

// 1. OAuth TTLs and concurrent refresh grace window
AI_Bridge_Auth::run_as(['scope' => 'full'], static function () {
    check(!AI_Bridge_Auth::has_scope('unknown'), 'Unknown scope requirements fail closed even for Full');
});
AI_Bridge_Auth::run_as(['scope' => 'unknown'], static function () {
    check(!AI_Bridge_Auth::has_scope('read'), 'Invalid credential scopes do not grant access');
});
check(AI_Bridge_OAuth::access_ttl() === DAY_IN_SECONDS, 'Default OAuth access token TTL is 24 hours');
check(AI_Bridge_OAuth::refresh_ttl() === 90 * DAY_IN_SECONDS, 'Default OAuth refresh token TTL is 90 days');

AI_Bridge_Store::insert_client('c_active', ['name' => 'Muse', 'redirect_uris' => ['https://agent.meta.ai/cb'], 'created' => 100, 'last_used' => 100]);
AI_Bridge_Store::insert_credential([
    'id' => 'cred1',
    'kind' => 'oauth',
    'label' => 'Muse',
    'scope' => 'full',
    'user_id' => 1,
    'client_id' => 'c_active',
    'token_hash' => AI_Bridge_Auth::hash('aib_access_1'),
    'refresh_hash' => AI_Bridge_Auth::hash('aib_refresh_1'),
    'expires' => time() - 10,
    'refresh_expires' => time() + DAY_IN_SECONDS,
]);

// Expired known bearer token returns 401 without incrementing auth failure rate limit
$exp_auth = AI_Bridge_Auth::authenticate(new WP_REST_Request('POST', ['authorization' => 'Bearer aib_access_1']));
check(is_wp_error($exp_auth) && $exp_auth->code === 'ai_bridge_unauthorized', 'Expired known bearer token returns 401');
check((int) get_transient('ai_bridge_auth_fail_' . md5('198.51.100.10')) === 0, 'Expired known bearer token does NOT increment IP rate-limit counter');
check(AI_Bridge_Logger::count_filtered(['tool' => 'auth_failed']) === 0, 'Expired known bearer token does NOT spam auth_failed log');

// Unauthenticated OAuth discovery probe returns 401 without tripping rate limit
for ($i = 0; $i < 8; $i++) {
    $disc = AI_Bridge_Auth::authenticate(new WP_REST_Request('POST', []));
    check(is_wp_error($disc) && $disc->code === 'ai_bridge_unauthorized', 'Discovery probe ' . $i . ' returns 401');
}
check((int) get_transient('ai_bridge_auth_fail_' . md5('198.51.100.10')) === 0, 'Unauthenticated discovery probes do NOT increment IP rate-limit counter');
check(AI_Bridge_Logger::count_filtered(['tool' => 'auth_failed']) === 0, 'Unauthenticated discovery probes do NOT spam auth_failed log');

// Unknown/wrong bearer token DOES increment rate limit and log
$wrong = AI_Bridge_Auth::authenticate(new WP_REST_Request('POST', ['authorization' => 'Bearer aib_totally_wrong']));
check(is_wp_error($wrong) && $wrong->code === 'ai_bridge_unauthorized', 'Wrong bearer token returns 401');
check((int) get_transient('ai_bridge_auth_fail_' . md5('198.51.100.10')) === 1, 'Wrong bearer token DOES increment IP rate-limit counter');
check(AI_Bridge_Logger::count_filtered(['tool' => 'auth_failed']) === 1, 'Wrong bearer token IS logged in auth_failed');

// 2. Refresh with omitted client_id & concurrent retry idempotency + encrypted transient
$r1 = AI_Bridge_OAuth::handle_token(new WP_REST_Request('POST', [], ['grant_type' => 'refresh_token', 'refresh_token' => 'aib_refresh_1']));
check($r1->status === 200 && !empty($r1->data['access_token']) && !empty($r1->data['refresh_token']), 'Refresh succeeds when public client omits client_id');
check(AI_Bridge_Store::client('c_active')['last_used'] >= time() - 5, 'Refresh updates client last_used timestamp');
check(!get_transient('ai_bridge_grace_access_' . AI_Bridge_Auth::hash('aib_access_1')), 'Rotation never reactivates an expired access token');

// Verify grace transient contains NO plaintext access or refresh token
$grace_key = 'ai_bridge_grace_refresh_' . AI_Bridge_Auth::hash('aib_refresh_1');
$grace_blob = json_encode($GLOBALS['transients'][$grace_key] ?? null);
check(strpos($grace_blob, $r1->data['access_token']) === false && strpos($grace_blob, $r1->data['refresh_token']) === false, 'Refresh grace transient never stores plaintext tokens');

// Concurrent worker 2 retries aib_refresh_1 -> gets exact same pair
$r1_dup = AI_Bridge_OAuth::handle_token(new WP_REST_Request('POST', [], ['grant_type' => 'refresh_token', 'refresh_token' => 'aib_refresh_1', 'client_id' => 'c_active']));
check($r1_dup->status === 200 && $r1_dup->data['access_token'] === $r1->data['access_token'] && $r1_dup->data['refresh_token'] === $r1->data['refresh_token'], 'Concurrent worker retry returns identical rotated pair');

// Mismatched client_id is still rejected even during grace window
$r1_bad_client = AI_Bridge_OAuth::handle_token(new WP_REST_Request('POST', [], ['grant_type' => 'refresh_token', 'refresh_token' => 'aib_refresh_1', 'client_id' => 'c_evil']));
check($r1_bad_client->status === 400 && $r1_bad_client->data['error'] === 'invalid_grant', 'Grace retry rejects mismatched client_id');

// Basic Auth client_id works on refresh
$basic = 'Basic ' . base64_encode('c_active:');
$r2 = AI_Bridge_OAuth::handle_token(new WP_REST_Request('POST', ['authorization' => $basic], ['grant_type' => 'refresh_token', 'refresh_token' => $r1->data['refresh_token']]));
check($r2->status === 200 && $r2->data['refresh_token'] !== $r1->data['refresh_token'], 'Refresh accepts client_id from Authorization Basic header');

// Once r1->refresh rotated to r2->refresh, aib_refresh_1 is immediately rejected
$r1_stale = AI_Bridge_OAuth::handle_token(new WP_REST_Request('POST', [], ['grant_type' => 'refresh_token', 'refresh_token' => 'aib_refresh_1', 'client_id' => 'c_active']));
check($r1_stale->status === 400 && $r1_stale->data['error'] === 'invalid_grant', 'Superseded refresh token is rejected immediately after next rotation');

// 3. In-flight access token grace window + instant revocation
$grace_access_ok = AI_Bridge_Auth::authenticate(new WP_REST_Request('POST', ['authorization' => 'Bearer ' . $r1->data['access_token']]));
check($grace_access_ok === true, 'Previous access token stays valid briefly during grace window for in-flight requests');
$access_key = 'ai_bridge_grace_access_' . AI_Bridge_Auth::hash($r1->data['access_token']);
$saved = $GLOBALS['transients'][$access_key];
$GLOBALS['transients'][$access_key]['new_refresh_hash'] = 'superseded';
$stale_access = AI_Bridge_Auth::authenticate(new WP_REST_Request('POST', ['authorization' => 'Bearer ' . $r1->data['access_token']]));
check(is_wp_error($stale_access), 'An obsolete grace record cannot authenticate after a later rotation');
$GLOBALS['transients'][$access_key] = $saved;

// Revoking via the OLD grace refresh token still revokes the live credential and kills both tokens immediately
$rev = AI_Bridge_OAuth::handle_revoke(new WP_REST_Request('POST', [], ['token' => $r1->data['refresh_token']]));
check($rev->status === 200, 'Revoke accepts grace refresh token');
$after_rev_new = AI_Bridge_Auth::authenticate(new WP_REST_Request('POST', ['authorization' => 'Bearer ' . $r2->data['access_token']]));
$after_rev_old = AI_Bridge_Auth::authenticate(new WP_REST_Request('POST', ['authorization' => 'Bearer ' . $r1->data['access_token']]));
check(is_wp_error($after_rev_new) && is_wp_error($after_rev_old), 'Revocation immediately invalidates both current and grace access tokens');

// 4. trim_clients() never evicts clients with active credentials
AI_Bridge_Store::insert_credential([
    'id' => 'cred2',
    'kind' => 'oauth',
    'label' => 'Muse',
    'scope' => 'read',
    'user_id' => 1,
    'client_id' => 'c_active',
    'token_hash' => AI_Bridge_Auth::hash('aib_keep_me'),
    'refresh_hash' => AI_Bridge_Auth::hash('aib_r_keep_me'),
    'expires' => time() + DAY_IN_SECONDS,
    'refresh_expires' => time() + DAY_IN_SECONDS,
]);
AI_Bridge_Store::touch_client('c_active', 1); // oldest timestamp on purpose
for ($i = 1; $i <= 4; $i++) {
    AI_Bridge_Store::insert_client('c_idle_' . $i, ['name' => 'Idle ' . $i, 'redirect_uris' => ['https://idle.test/' . $i], 'created' => 9000 + $i, 'last_used' => 9000 + $i]);
}
AI_Bridge_Store::trim_clients(2);
check(AI_Bridge_Store::client('c_active') !== null, 'trim_clients never evicts a client with an active credential');

// 5. REDIRECT_REDIRECT_HTTP_AUTHORIZATION fallback
$_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer aib_keep_me';
$redir_auth = AI_Bridge_Auth::authenticate(new WP_REST_Request('POST', []));
unset($_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION']);
check($redir_auth === true, 'read_bearer_token falls back to REDIRECT_REDIRECT_HTTP_AUTHORIZATION');

// 6. Forward-compatible MCP-Protocol-Version handling
$ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
$GLOBALS['filters_map']['ai_bridge_max_batch_size'] = static function () { return 2; };
$batch = AI_Bridge_Server::handle(new WP_REST_Request('POST', [], [], json_encode([$ping, $ping])));
check($batch->status === 200 && count($batch->data) === 2, 'A batch exactly at the configured limit works');
$batch = AI_Bridge_Server::handle(new WP_REST_Request('POST', [], [], json_encode([$ping, $ping, $ping])));
check($batch->status === 413 && $batch->data['error']['code'] === -32600, 'An oversized batch is rejected as a whole');
unset($GLOBALS['filters_map']['ai_bridge_max_batch_size']);
$r_future = AI_Bridge_Server::handle(new WP_REST_Request('POST', ['mcp_protocol_version' => '2026-06-01'], [], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])));
check($r_future->status === 200 && ($r_future->headers['MCP-Protocol-Version'] ?? '') === AI_Bridge_Server::PROTOCOL_VERSIONS[0], 'Future MCP-Protocol-Version date negotiates down to latest supported version');
$r_old = AI_Bridge_Server::handle(new WP_REST_Request('POST', ['mcp_protocol_version' => '1999-01-01'], [], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])));
check($r_old->status === 400, 'Old unsupported MCP-Protocol-Version is still rejected with 400');
$r_bad = AI_Bridge_Server::handle(new WP_REST_Request('POST', ['mcp_protocol_version' => 'invalid'], [], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])));
check($r_bad->status === 400, 'Malformed MCP-Protocol-Version is still rejected with 400');

// 7. Admin screen suppresses all foreign/core admin notices ONLY on AI Bridge screens
$GLOBALS['mock_screen'] = (object) ['id' => 'dashboard'];
$GLOBALS['removed_action_hooks'] = [];
AI_Bridge_Admin::suppress_foreign_notices();
check($GLOBALS['removed_action_hooks'] === [], 'Foreign notice suppression does nothing on non-AI Bridge screens');

foreach (['toplevel_page_ai-bridge', 'toplevel_page_ai-bridge-network'] as $sid) {
    $GLOBALS['mock_screen'] = (object) ['id' => $sid];
    $GLOBALS['removed_action_hooks'] = [];
    AI_Bridge_Admin::suppress_foreign_notices();
    check(
        $GLOBALS['removed_action_hooks'] === ['admin_notices', 'all_admin_notices', 'network_admin_notices', 'user_admin_notices'],
        'Foreign notice suppression strips all notice hooks on ' . $sid
    );
}
$admin_css = file_get_contents(AI_BRIDGE_DIR . 'assets/admin.css');
check(strpos($admin_css, 'body.toplevel_page_ai-bridge .wrap.aib .notice') !== false, 'admin.css hides any late-injected foreign notices');

// Cleanup
@unlink($tmp_root . '/wp-admin/includes/upgrade.php');
@rmdir($tmp_root . '/wp-admin/includes');
@rmdir($tmp_root . '/wp-admin');
@rmdir($tmp_root);
