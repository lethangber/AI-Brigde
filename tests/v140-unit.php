<?php
// Standalone regression checks for v1.4.0 security, reliability and feature improvements.
$tmp_root = sys_get_temp_dir() . '/aib-v140-' . bin2hex(random_bytes(4));
$wp_root = $tmp_root . '/wp';
$outside = $tmp_root . '/outside';
mkdir($wp_root . '/wp-content', 0777, true);
mkdir($outside, 0777, true);
file_put_contents($wp_root . '/wp-config.php', "<?php define('DB_PASSWORD', 'super-secret-db');\n");
file_put_contents($outside . '/secret.txt', "TOP_SECRET_OUTSIDE_TOKEN\n");

define('ABSPATH', $wp_root . '/');
define('WP_CONTENT_DIR', $wp_root . '/wp-content');
define('WP_PLUGIN_DIR', $wp_root . '/wp-content/plugins');
define('AI_BRIDGE_VERSION', '1.4.0');
define('AI_BRIDGE_DIR', dirname(__DIR__) . '/ai-bridge/');
define('MB_IN_BYTES', 1048576);
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);

@mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
file_put_contents(ABSPATH . 'wp-admin/includes/upgrade.php', '<?php');

class WP_Error {
    public $code;
    private $message;
    public function __construct($code, $message = '', $data = null) { $this->code = $code; $this->message = $message; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
class AI_Bridge_Server { public static function url() { return 'https://example.test/wp-json/ai-bridge/v1/mcp'; } }

function add_action($hook, $cb, $p = 10, $a = 1) {}
function add_filter($hook, $cb, $p = 10, $a = 1) {}
function apply_filters($hook, $val, ...$args) { return $val; }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_normalize_path($p) { return preg_replace('#/+#', '/', str_replace('\\', '/', $p)); }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
function wp_generate_password($len = 12, $special = true) { return bin2hex(random_bytes((int) ceil($len / 2))); }
function get_home_path() { return ABSPATH; }
function home_url($path = '') { return 'https://example.test' . $path; }
function site_url($path = '') { return 'https://example.test' . $path; }
function wp_parse_url($url, $c = -1) { return parse_url($url, $c); }
function add_query_arg($k, $v, $url = '') {
    if (is_array($k)) return $v . '?' . http_build_query($k);
    return $url . '?' . $k . '=' . $v;
}
function is_ssl() { return true; }
function is_multisite() { return false; }
function user_can($id, $cap) { return $id === 1; }
function plugin_basename($f) { return 'ai-bridge/ai-bridge.php'; }
function get_site_transient($k) { return $GLOBALS['site_transients'][$k] ?? false; }
function set_site_transient($k, $v, $t = 0) { $GLOBALS['site_transients'][$k] = $v; return true; }
function delete_site_transient($k) { unset($GLOBALS['site_transients'][$k]); return true; }
function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
function set_transient($k, $v, $t = 0) { $GLOBALS['transients'][$k] = $v; return true; }
function delete_transient($k) { unset($GLOBALS['transients'][$k]); return true; }
function get_post_type_object($pt) {
    $public = ['post', 'page', 'product'];
    return (object) ['public' => in_array($pt, $public, true)];
}
function get_taxonomy($tax) {
    $public = ['category', 'post_tag', 'product_cat'];
    return (object) ['public' => in_array($tax, $public, true)];
}
function get_post($id) {
    return $GLOBALS['mock_posts'][$id] ?? null;
}
function wp_remote_get($url, $args = []) {
    if (isset($GLOBALS['http_handler'])) {
        return call_user_func($GLOBALS['http_handler'], $url, $args);
    }
    $answers = count($GLOBALS['probe_requests']) < 2 ? $GLOBALS['probe_before'] : $GLOBALS['probe_after'];
    $GLOBALS['probe_requests'][] = $url;
    $status = $answers[strpos($url, '/mcp') !== false ? 1 : 0];
    return $status === 0 ? new WP_Error('http_failed', 'failed') : ['response' => ['code' => $status], 'body' => ''];
}
function wp_remote_retrieve_response_code($r) { return is_array($r) ? (int) ($r['response']['code'] ?? 0) : 0; }
function wp_remote_retrieve_body($r) { return is_array($r) ? (string) ($r['body'] ?? '') : ''; }
function download_url($url, $timeout = 300) {
    $tmp = tempnam(sys_get_temp_dir(), 'aib-dl-');
    file_put_contents($tmp, $GLOBALS['fake_zip_bytes'] ?? 'zip-bytes');
    return $tmp;
}

require __DIR__ . '/wpdb-sqlite.php';
require AI_BRIDGE_DIR . 'includes/class-store.php';
require AI_BRIDGE_DIR . 'includes/class-auth.php';
require AI_BRIDGE_DIR . 'includes/class-logger.php';
require AI_BRIDGE_DIR . 'includes/class-backup.php';
require AI_BRIDGE_DIR . 'includes/class-paths.php';
require AI_BRIDGE_DIR . 'includes/class-htaccess.php';
require AI_BRIDGE_DIR . 'includes/class-tools.php';
require AI_BRIDGE_DIR . 'includes/class-oauth.php';
require AI_BRIDGE_DIR . 'includes/class-updater.php';
require AI_BRIDGE_DIR . 'includes/tools-files.php';
require AI_BRIDGE_DIR . 'includes/tools-wordpress.php';

function check($condition, $label) {
    if (!$condition) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
    echo 'PASS: ' . $label . PHP_EOL;
}

// 1. Store & Auth: delete_all_credentials & failed insert returns WP_Error
AI_Bridge_Store::install();
AI_Bridge_Logger::install();
$t1 = AI_Bridge_Auth::create('One', 'read', 1);
$t2 = AI_Bridge_Auth::create('Two', 'full', 1);
check(is_string($t1) && is_string($t2) && count(AI_Bridge_Auth::all()) === 2, 'Auth creates multiple tokens');
AI_Bridge_Auth::revoke_all();
check(count(AI_Bridge_Auth::all()) === 0, 'revoke_all removes every stored credential');

$saved_wpdb = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new AI_Bridge_Test_WPDB(); // Fresh empty DB without tables -> insert fails
$failed_token = AI_Bridge_Auth::create('Fail', 'read', 1);
check(is_wp_error($failed_token) && $failed_token->code === 'store_failed', 'Auth::create returns WP_Error when DB insert fails');
$GLOBALS['wpdb'] = $saved_wpdb;

// 2. Logger filtering, pagination, distinct_tools, clear
AI_Bridge_Logger::log_event('auth_failed', 'error', 'Invalid bearer token.');
AI_Bridge_Logger::log_event('page_check', 'ok', '');
AI_Bridge_Logger::log_event('file_edit', 'error', 'old_text missing');
check(AI_Bridge_Logger::count_filtered([]) === 3, 'Logger counts all records');
check(AI_Bridge_Logger::count_filtered(['status' => 'error']) === 2, 'Logger filters by status');
check(AI_Bridge_Logger::count_filtered(['tool' => 'page_check']) === 1, 'Logger filters by tool');
check(AI_Bridge_Logger::count_filtered(['connection' => 'anon']) === 3, 'Logger filters by connection via esc_like');
check(count(AI_Bridge_Logger::recent(1, 1, ['status' => 'error'])) === 1, 'Logger paginates filtered rows');
check(AI_Bridge_Logger::distinct_tools() === ['auth_failed', 'file_edit', 'page_check'], 'Logger lists distinct tools');
AI_Bridge_Logger::clear();
check(AI_Bridge_Logger::count_filtered([]) === 0, 'Logger::clear empties the log table');

// 3. Backup Apache 2.4 .htaccess, list_exports, delete
$bdir = AI_Bridge_Backup::dir();
$ht = file_get_contents($bdir . '/.htaccess');
check(strpos($ht, '<IfModule mod_authz_core.c>') !== false && strpos($ht, '<IfModule !mod_authz_core.c>') !== false, 'Backup .htaccess uses Apache 2.4-safe IfModule guards');
$sample = WP_CONTENT_DIR . '/sample.txt';
file_put_contents($sample, 'hello');
$bid = AI_Bridge_Backup::save($sample);
check(is_string($bid) && count(AI_Bridge_Backup::list_all()) === 1, 'File backup created and listed');
$export_id = 'db-20261123-101500-abcd1234';
file_put_contents($bdir . '/' . $export_id . '.sql.bak', '-- dump');
check(count(AI_Bridge_Backup::list_exports()) === 1, 'DB export listed');
check(is_wp_error(AI_Bridge_Backup::delete('../evil')), 'Backup::delete rejects path traversal id');
check(AI_Bridge_Backup::delete($bid) === true && count(AI_Bridge_Backup::list_all()) === 0, 'Backup::delete removes file backup');
check(AI_Bridge_Backup::delete($export_id) === true && count(AI_Bridge_Backup::list_exports()) === 0, 'Backup::delete removes DB export');

// 4. Symlink escape in file_search (when OS permits symlinks)
$search_dir = WP_CONTENT_DIR . '/search-test';
mkdir($search_dir);
file_put_contents($search_dir . '/safe.txt', "hello safe world\n");
$link_out = $search_dir . '/sneaky-out.txt';
$link_cfg = $search_dir . '/sneaky-cfg.txt';
$symlinks_ok = @symlink($outside . '/secret.txt', $link_out) && @symlink($wp_root . '/wp-config.php', $link_cfg);
AI_Bridge_Auth::run_as(['token_id' => 'r', 'label' => 'R', 'scope' => 'read', 'user_id' => 1], static function () use ($search_dir, $symlinks_ok) {
    $r1 = ai_bridge_file_search(['path' => $search_dir, 'query' => 'safe']);
    check(count($r1['matches']) === 1, 'file_search finds normal files');
    if ($symlinks_ok) {
        $r2 = ai_bridge_file_search(['path' => $search_dir, 'query' => 'TOP_SECRET_OUTSIDE_TOKEN']);
        check(count($r2['matches']) === 0, 'file_search blocks symlink pointing outside WordPress');
        $r3 = ai_bridge_file_search(['path' => $search_dir, 'query' => 'super-secret-db']);
        check(count($r3['matches']) === 0, 'file_search blocks read token from following symlink to wp-config.php');
    } else {
        echo "SKIP: OS denied symlink creation in temp dir; testing AI_Bridge_Paths::real_allowed directly\n";
        check(AI_Bridge_Paths::real_allowed($GLOBALS['outside'] . '/secret.txt') === null, 'real_allowed rejects path outside WP');
    }
});

// 5. PHP probe & automatic rollback in file_write and file_edit
$php_file = WP_CONTENT_DIR . '/probe-test.php';
file_put_contents($php_file, "<?php\nreturn 1;\n");
$GLOBALS['probe_requests'] = [];
$GLOBALS['probe_before'] = [200, 401];
$GLOBALS['probe_after'] = [500, 401];
$res = ai_bridge_file_write(['path' => $php_file, 'content' => "<?php\ncall_undefined_fatal();\n"]);
check(is_wp_error($res) && $res->code === 'php_rolled_back' && file_get_contents($php_file) === "<?php\nreturn 1;\n", 'file_write rolls back PHP when home page regresses to 500');

$GLOBALS['probe_requests'] = [];
$GLOBALS['probe_before'] = [200, 401];
$GLOBALS['probe_after'] = [200, 500];
$res = ai_bridge_file_edit(['path' => $php_file, 'old_text' => 'return 1;', 'new_text' => 'return 2;']);
check(is_wp_error($res) && $res->code === 'php_rolled_back' && file_get_contents($php_file) === "<?php\nreturn 1;\n", 'file_edit rolls back PHP when MCP route regresses');

$GLOBALS['probe_requests'] = [];
$GLOBALS['probe_before'] = [200, 401];
$GLOBALS['probe_after'] = [200, 401];
$res = ai_bridge_file_edit(['path' => $php_file, 'old_text' => 'return 1;', 'new_text' => 'return 2;']);
check(!is_wp_error($res) && $res['verified'] === true && file_get_contents($php_file) === "<?php\nreturn 2;\n", 'file_edit keeps verified PHP edit');

$GLOBALS['probe_requests'] = [];
$res = ai_bridge_file_write(['path' => $php_file, 'content' => "<?php\nreturn 3;\n", 'verify_php' => false]);
check(!is_wp_error($res) && $GLOBALS['probe_requests'] === [] && file_get_contents($php_file) === "<?php\nreturn 3;\n", 'verify_php=false skips live probe');

// 6. debug_log_read tail & filter
$dlog = WP_CONTENT_DIR . '/debug.log';
$log_lines = [];
for ($i = 1; $i <= 50; $i++) {
    $log_lines[] = "[2026-11-23 10:00:{$i}] " . ($i % 10 === 0 ? "PHP Fatal error #{$i}" : "PHP Notice #{$i}");
}
file_put_contents($dlog, implode("\n", $log_lines) . "\n");
$tail = ai_bridge_debug_log_read(['lines' => 5]);
check($tail['exists'] === true && $tail['returned'] === 5 && strpos($tail['lines'][4], '#50') !== false, 'debug_log_read returns last N lines');
$filtered = ai_bridge_debug_log_read(['lines' => 50, 'search' => 'fatal']);
check($filtered['returned'] === 5, 'debug_log_read filters lines case-insensitively');
file_put_contents($dlog, '');
$empty_log = ai_bridge_debug_log_read(['lines' => 10]);
check($empty_log['exists'] === true && $empty_log['returned'] === 0 && $empty_log['lines'] === [], 'debug_log_read handles 0-byte log cleanly');

// 7. Content scope post_save & taxonomy hardening (including CPT conversion bypass)
$GLOBALS['mock_posts'] = [99 => (object) ['ID' => 99, 'post_type' => 'wp_template']];
AI_Bridge_Auth::run_as(['token_id' => 'c', 'label' => 'C', 'scope' => 'content', 'user_id' => 1], static function () {
    check(ai_bridge_content_allows_post_type('post') === true && ai_bridge_content_allows_post_type('product') === true, 'Content scope allows public post types');
    check(ai_bridge_content_allows_post_type('wp_template') === false && ai_bridge_content_allows_post_type('code_snippet') === false, 'Content scope blocks internal/non-public post types');
    $bypass = ai_bridge_post_save(['id' => 99, 'post_type' => 'post', 'title' => 'hijack']);
    check(is_wp_error($bypass) && $bypass->code === 'post_type_forbidden', 'Content scope blocks converting existing internal CPT via post_save');
    check(ai_bridge_content_allows_taxonomy('category') === true && ai_bridge_content_allows_taxonomy('wp_theme') === false, 'Content scope blocks internal taxonomies');
    check(ai_bridge_content_allows_meta_key('rank_math_title') === true && ai_bridge_content_allows_meta_key('_yoast_wpseo_title') === true, 'Content scope allows SEO meta keys');
    check(ai_bridge_content_allows_meta_key('_elementor_data') === false && ai_bridge_content_allows_meta_key(' _elementor_data') === false, 'Content scope blocks protected _ meta keys including leading whitespace');
});
AI_Bridge_Auth::run_as(['token_id' => 'f', 'label' => 'F', 'scope' => 'full', 'user_id' => 1], static function () {
    check(ai_bridge_content_allows_post_type('wp_template') === true && ai_bridge_content_allows_meta_key('_elementor_data') === true, 'Full scope allows any post type and meta key');
});

// 8. OAuth redirect_uri_matches case-insensitive scheme
check(AI_Bridge_OAuth::redirect_uri_matches(['http://localhost:3000/cb'], 'HTTP://localhost:9999/cb') === true, 'OAuth loopback matching handles uppercase HTTP scheme');

// 9. Updater metadata & SHA-256 checksum verification
$pkg_url = 'https://github.com/' . AI_Bridge_Updater::REPOSITORY . '/releases/download/v2.0.0/ai-bridge.zip';
$sha_url = 'https://github.com/' . AI_Bridge_Updater::REPOSITORY . '/releases/download/v2.0.0/ai-bridge.zip.sha256';
$GLOBALS['fake_zip_bytes'] = 'fake-ai-bridge-zip-content';
$good_sha = hash('sha256', $GLOBALS['fake_zip_bytes']);
$fixture_release = [
    'tag_name' => 'v2.0.0',
    'html_url' => 'https://github.com/lethangber/AI-Brigde/releases/tag/v2.0.0',
    'body' => 'Release notes',
    'assets' => [
        ['name' => 'ai-bridge.zip', 'browser_download_url' => $pkg_url],
        ['name' => 'ai-bridge.zip.sha256', 'browser_download_url' => $sha_url],
    ],
];
$GLOBALS['http_handler'] = static function ($url) use (&$fixture_release, $sha_url, $good_sha) {
    if (strpos($url, 'api.github.com') !== false) {
        return ['response' => ['code' => 200], 'body' => json_encode($fixture_release)];
    }
    if ($url === $sha_url) {
        return ['response' => ['code' => $GLOBALS['checksum_status'] ?? 200], 'body' => $GLOBALS['checksum_body'] ?? $good_sha . "  ai-bridge.zip\n"];
    }
    return new WP_Error('unexpected_url', $url);
};
AI_Bridge_Updater::clear_cache();
$tr = AI_Bridge_Updater::inject_update(new stdClass());
$upd = $tr->response['ai-bridge/ai-bridge.php'] ?? null;
check($upd && $upd->requires === '5.7' && $upd->requires_php === '7.4' && $upd->tested === '6.9', 'Updater includes requires/requires_php/tested metadata');

$verified_tmp = AI_Bridge_Updater::verify_download(false, $pkg_url, null);
check(is_string($verified_tmp) && is_file($verified_tmp), 'Updater accepts package with matching SHA-256');
@unlink($verified_tmp);

$GLOBALS['checksum_body'] = str_repeat('0', 64) . "  ai-bridge.zip\n";
$tampered = AI_Bridge_Updater::verify_download(false, $pkg_url, null);
check(is_wp_error($tampered) && $tampered->code === 'checksum_mismatch', 'Updater refuses package with mismatched SHA-256');
foreach (['', 'not a checksum', $good_sha . "  other.zip\n", $good_sha . "\n" . $good_sha] as $body) {
    $GLOBALS['checksum_body'] = $body;
    $bad = AI_Bridge_Updater::verify_download(false, $pkg_url, null);
    check(is_wp_error($bad) && $bad->code === 'checksum_invalid', 'Malformed, ambiguous or differently named checksum file is refused');
}
unset($GLOBALS['checksum_body']);
$GLOBALS['checksum_status'] = 503;
$unavailable = AI_Bridge_Updater::verify_download(false, $pkg_url, null);
check(is_wp_error($unavailable) && $unavailable->code === 'checksum_fetch_failed', 'Unavailable checksum stops an update');
unset($GLOBALS['checksum_status']);

$existing = $tmp_root . '/previous-download.zip';
file_put_contents($existing, $GLOBALS['fake_zip_bytes']);
check(AI_Bridge_Updater::verify_download($existing, $pkg_url, null) === $existing, 'A verified pre-downloaded path is reused');
file_put_contents($existing, 'different');
$bad_path = AI_Bridge_Updater::verify_download($existing, $pkg_url, null);
check(is_wp_error($bad_path) && $bad_path->code === 'checksum_mismatch' && is_file($existing), 'Reject an invalid pre-download without deleting a file owned by another filter');
check(is_wp_error(AI_Bridge_Updater::verify_download($tmp_root . '/missing.zip', $pkg_url, null)), 'Missing pre-downloaded package is refused');
$prior_error = new WP_Error('prior_error');
check(AI_Bridge_Updater::verify_download($prior_error, $pkg_url, null) === $prior_error, 'Previous upgrader errors are preserved');

$other_url = 'https://example.test/ai-bridge.zip';
$target = ['type' => 'plugin', 'plugin' => AI_Bridge_Updater::basename()];
check(is_wp_error(AI_Bridge_Updater::verify_download(false, $other_url, null, $target)), 'Explicit AI Bridge upgrade refuses a foreign package');
check(AI_Bridge_Updater::verify_download(false, $other_url, null) === false
    && AI_Bridge_Updater::verify_download($existing, $other_url, null, ['plugin' => 'other/plugin.php']) === $existing
    && AI_Bridge_Updater::verify_download(false, $pkg_url, null, ['type' => 'translation']) === false, 'Unrelated upgrades are untouched');
check(is_wp_error(AI_Bridge_Updater::verify_download(false, str_replace('v2.0.0', 'v1.9.9', $pkg_url), null)), 'Stale package URL is refused');

$cached = get_site_transient(AI_Bridge_Updater::CACHE_KEY);
unset($cached['release']['checksum_url']);
set_site_transient(AI_Bridge_Updater::CACHE_KEY, $cached);
check(AI_Bridge_Updater::latest() === null && is_wp_error(AI_Bridge_Updater::verify_download(false, $pkg_url, null)), 'Incomplete cached metadata cannot skip verification');
$valid_release = $fixture_release;
foreach ([
    'missing checksum' => [$pkg_url, null],
    'wrong checksum tag' => [$pkg_url, str_replace('v2.0.0', 'v2.0.1', $sha_url)],
    'wrong package tag' => [str_replace('v2.0.0', 'v2.0.1', $pkg_url), $sha_url],
    'wrong repository' => [$pkg_url, str_replace('lethangber', 'other', $sha_url)],
    'wrong package filename' => [$pkg_url . '.other', $sha_url],
    'malformed tag' => [$pkg_url, $sha_url, 'v2.0.0/extra'],
] as $case => $pair) {
    $fixture_release = $valid_release;
    $fixture_release['tag_name'] = $pair[2] ?? $valid_release['tag_name'];
    $fixture_release['assets'][0]['browser_download_url'] = $pair[0];
    if ($pair[1] === null) {
        unset($fixture_release['assets'][1]);
    } else {
        $fixture_release['assets'][1]['browser_download_url'] = $pair[1];
    }
    AI_Bridge_Updater::clear_cache();
    $stale = AI_Bridge_Updater::inject_update(clone $tr);
    check(!isset($stale->response[AI_Bridge_Updater::basename()]) && is_wp_error(AI_Bridge_Updater::verify_download(false, $pkg_url, null)), 'Updater refuses release with ' . $case);
}

// 10. MCP Server protocol 2025-11-25, MCP-Protocol-Version header, notification filter cleanup, response cap
$server_test = <<<'PHP'
<?php
define('ABSPATH', __DIR__ . '/');
define('AI_BRIDGE_VERSION', '1.4.0');
define('MB_IN_BYTES', 1048576);
class WP_Error { public $code; public $msg; public function __construct($c,$m=''){ $this->code=$c; $this->msg=$m; } public function get_error_message(){ return $this->msg; } }
class WP_REST_Request {
    private $method; private $body; private $headers;
    public function __construct($method, $body, $headers = []) { $this->method = $method; $this->body = $body; $this->headers = array_change_key_case($headers, CASE_LOWER); }
    public function get_method() { return $this->method; }
    public function get_body() { return $this->body; }
    public function get_header($k) { return $this->headers[strtolower($k)] ?? ''; }
}
class WP_REST_Response { public $data; public $status; public $headers; public function __construct($d,$s=200,$h=[]){ $this->data=$d; $this->status=$s; $this->headers=$h; } }
class AI_Bridge_Auth { public static function has_scope($s){ return true; } }
class AI_Bridge_Logger { public static function start($n,$a){ return 1; } public static function finish($id,$st,$m,$d){} }
class AI_Bridge_Tools {
    public static function get($n){ return $n === 'huge' ? ['name'=>'huge','scope'=>'read','properties'=>[],'required'=>[],'callback'=>static function(){ return ['blob'=>str_repeat('Xin chào Đức! ', 4000)]; }] : null; }
    public static function schema($t){ return ['type'=>'object','properties'=>[]]; }
    public static function describe_for_connection(){ return []; }
}
$GLOBALS['filters'] = [];
function add_filter($h,$cb){ $GLOBALS['filters'][$h][] = $cb; }
function remove_filter($h,$cb){ $GLOBALS['filters'][$h] = array_values(array_filter($GLOBALS['filters'][$h] ?? [], static function($x) use ($cb){ return $x !== $cb; })); }
function apply_filters($h,$v){ return $h === 'ai_bridge_max_response_bytes' ? 4096 : $v; }
function rest_validate_value_from_schema($a,$s,$p){ return true; }
function is_wp_error($x){ return $x instanceof WP_Error; }
function home_url($p=''){ return 'https://example.test' . $p; }
function wp_json_encode($v,$f=0){ return json_encode($v,$f); }
require __SERVER_PATH__;
function assert_ok($cond, $msg){ if(!$cond){ fwrite(STDERR, "FAIL: $msg\n"); exit(1); } echo "PASS: $msg\n"; }

$r = AI_Bridge_Server::handle(new WP_REST_Request('POST', json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'initialize','params'=>['protocolVersion'=>'2025-11-25']])));
assert_ok($r->status === 200 && $r->data['result']['protocolVersion'] === '2025-11-25', 'Server negotiates MCP 2025-11-25');

$r = AI_Bridge_Server::handle(new WP_REST_Request('POST', json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'ping']), ['mcp_protocol_version'=>'1999-01-01']));
assert_ok($r->status === 400, 'Server rejects unsupported MCP-Protocol-Version header');

$r = AI_Bridge_Server::handle(new WP_REST_Request('POST', json_encode(['jsonrpc'=>'2.0','method'=>'notifications/initialized']), ['mcp_protocol_version'=>'2025-11-25']));
assert_ok($r->status === 202 && ($r->headers['Cache-Control'] ?? '') === 'no-store' && ($r->headers['MCP-Protocol-Version'] ?? '') === '2025-11-25', 'Notification 202 includes no-store and protocol header');
$cb = $GLOBALS['filters']['rest_pre_serve_request'][0] ?? null;
assert_ok(is_callable($cb) && $cb(false) === true && empty($GLOBALS['filters']['rest_pre_serve_request']), 'Notification rest_pre_serve_request filter removes itself after serving');

$r = AI_Bridge_Server::handle(new WP_REST_Request('POST', json_encode(['jsonrpc'=>'2.0','id'=>2,'method'=>'tools/call','params'=>['name'=>'huge','arguments'=>[]]])));
$payload = json_decode($r->data['result']['content'][0]['text'], true);
assert_ok($r->status === 200 && is_array($payload) && !empty($payload['truncated']) && $payload['original_bytes'] > 4096 && is_string($payload['preview']) && $payload['preview'] !== '', 'Server truncates oversized UTF-8 tool responses into valid JSON');
PHP;
$server_test_file = $tmp_root . '/server-test.php';
file_put_contents($server_test_file, str_replace('__SERVER_PATH__', var_export(AI_BRIDGE_DIR . 'includes/class-server.php', true), $server_test));
$server_out = [];
$server_code = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($server_test_file), $server_out, $server_code);
echo implode(PHP_EOL, $server_out) . PHP_EOL;
check($server_code === 0, 'MCP server isolated tests passed');

// Cleanup temp files
$clean = static function ($dir) use (&$clean) {
    if (!is_dir($dir)) return;
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
        $p = $dir . '/' . $entry;
        if (is_link($p) || is_file($p)) @unlink($p);
        elseif (is_dir($p)) $clean($p);
    }
    @rmdir($dir);
};
$clean($tmp_root);
