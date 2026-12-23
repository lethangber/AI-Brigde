<?php
// Standalone regression checks for token exchange; integration tests remain in e2e.mjs.
define('ABSPATH', sys_get_temp_dir() . '/aib-oauth-' . getmypid() . '/');
@mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
file_put_contents(ABSPATH . 'wp-admin/includes/upgrade.php', '<?php');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
class WP_REST_Request {
    private $params;
    public function __construct($params) { $this->params = $params; }
    public function get_param($key) { return $this->params[$key] ?? null; }
}
class WP_REST_Response {
    public $data;
    public $status;
    public function __construct($data, $status = 200, $headers = []) { $this->data = $data; $this->status = $status; }
}
class AI_Bridge_Server { public static function url() { return 'https://example.test/wp-json/ai-bridge/v1/mcp'; } }
function is_ssl() { return true; }
function is_multisite() { return false; }
function user_can($id, $cap) { return $id === 1; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $val, $ttl = 0) { $GLOBALS['transients'][$key] = $val; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); }
function untrailingslashit($s) { return rtrim($s, '/'); }
function wp_parse_url($s) { return parse_url($s); }
require __DIR__ . '/wpdb-sqlite.php';
require dirname(__DIR__) . '/ai-bridge/includes/class-store.php';
require dirname(__DIR__) . '/ai-bridge/includes/class-auth.php';
require dirname(__DIR__) . '/ai-bridge/includes/class-oauth.php';
function check($condition, $label) {
    if (!$condition) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
    echo 'PASS: ' . $label . PHP_EOL;
}
$GLOBALS['options'] = ['ai_bridge_enabled' => '1'];
AI_Bridge_Store::install();
AI_Bridge_Store::insert_client('client', ['name' => 'Test client', 'redirect_uris' => ['http://localhost/cb']]);
AI_Bridge_Store::insert_credential(['id' => 'connection', 'kind' => 'oauth', 'client_id' => 'client', 'token_hash' => AI_Bridge_Auth::hash('access'), 'refresh_hash' => AI_Bridge_Auth::hash('refresh'), 'refresh_expires' => time() + 3600, 'user_id' => 1, 'scope' => 'read']);
$row = AI_Bridge_Auth::all()['connection'];
$params = ['grant_type' => 'refresh_token', 'refresh_token' => 'refresh', 'client_id' => 'client'];
foreach (['https://other.test/mcp', ['unexpected']] as $resource) {
    $response = AI_Bridge_OAuth::handle_token(new WP_REST_Request($params + ['resource' => $resource]));
    check($response->status === 400 && $response->data['error'] === 'invalid_target', 'Reject incorrect/malformed refresh resource');
    check(AI_Bridge_Auth::all()['connection'] === $row, 'Rejected request preserves refresh token');
}
$response = AI_Bridge_OAuth::handle_token(new WP_REST_Request($params + ['resource' => AI_Bridge_Server::url()]));
check($response->status === 200 && $response->data['scope'] === 'read', 'Refresh succeeds for correct resource and preserves scope');
$retry = AI_Bridge_OAuth::handle_token(new WP_REST_Request($params));
check($retry->status === 200 && $retry->data['access_token'] === $response->data['access_token'] && $retry->data['refresh_token'] === $response->data['refresh_token'], 'Concurrent retry within grace window returns the same rotated pair');
$next = AI_Bridge_OAuth::handle_token(new WP_REST_Request(['grant_type' => 'refresh_token', 'refresh_token' => $response->data['refresh_token'], 'client_id' => 'client']));
check($next->status === 200 && $next->data['refresh_token'] !== $response->data['refresh_token'], 'New refresh token rotates again cleanly');
$again = AI_Bridge_OAuth::handle_token(new WP_REST_Request($params));
check($again->status === 400, 'Old refresh token is rejected immediately once superseded by a newer rotation');
$fresh = AI_Bridge_Store::find_by_refresh_hash(AI_Bridge_Auth::hash($next->data['refresh_token']));
check($fresh && $fresh['id'] === 'connection' && $fresh['hash'] === AI_Bridge_Auth::hash($next->data['access_token']), 'The rotated pair is stored on the same connection');
foreach (['short', str_repeat('a', 43), str_repeat('a', 129), str_repeat('!', 43)] as $verifier) {
    $code = 'test-code';
    $key = 'ai_bridge_code_' . AI_Bridge_Auth::hash($code);
    $GLOBALS['transients'][$key] = ['client_id' => 'client', 'redirect_uri' => 'http://localhost/cb', 'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'user_id' => 1, 'scope' => 'read'];
    $response = AI_Bridge_OAuth::handle_token(new WP_REST_Request(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => 'client', 'redirect_uri' => 'http://localhost/cb', 'code_verifier' => $verifier]));
    check($response->status === (strlen($verifier) === 43 && $verifier[0] === 'a' ? 200 : 400), 'PKCE verifier syntax and length: ' . strlen($verifier) . ' characters');
}
$connections = array_filter(AI_Bridge_Auth::all(), static function ($c) { return $c['label'] === 'Test client'; });
check(count($connections) === 1 && reset($connections)['scope'] === 'read', 'A valid code exchange stores one OAuth connection named after the client');
