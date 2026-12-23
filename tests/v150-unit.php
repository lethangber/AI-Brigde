<?php
// Standalone regression checks for v1.5.0 bugfixes, security hardening, new tools and full-width UI.
$tmp_root = sys_get_temp_dir() . '/aib-v150-' . bin2hex(random_bytes(4));
$wp_root = $tmp_root . '/wp';
$outside = $tmp_root . '/outside';
mkdir($wp_root . '/wp-content/cache', 0777, true);
mkdir($outside, 0777, true);
file_put_contents($wp_root . '/wp-config.php', "<?php define('DB_PASSWORD', 'secret');\n");
file_put_contents($wp_root . '/wp-config-sample.php', "<?php // sample\n");
file_put_contents($wp_root . '/wp-content/cache/cached.txt', "findme_in_cache\n");
file_put_contents($wp_root . '/wp-content/real.txt', "findme_in_real\n");

define('ABSPATH', $wp_root . '/');
define('WP_CONTENT_DIR', $wp_root . '/wp-content');
define('WP_PLUGIN_DIR', $wp_root . '/wp-content/plugins');
define('AI_BRIDGE_VERSION', '1.5.0');
define('AI_BRIDGE_DIR', dirname(__DIR__) . '/ai-bridge/');
define('MB_IN_BYTES', 1048576);
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);

@mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
foreach (['upgrade.php', 'file.php', 'media.php', 'image.php', 'misc.php', 'plugin.php'] as $inc) {
    file_put_contents(ABSPATH . 'wp-admin/includes/' . $inc, '<?php');
}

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
    public function __construct($method = 'GET', $headers = [], $params = []) {
        $this->method = $method;
        $this->headers = array_change_key_case($headers, CASE_LOWER);
        $this->params = $params;
    }
    public function get_method() { return $this->method; }
    public function get_header($k) { return $this->headers[strtolower($k)] ?? ''; }
    public function get_param($k) { return $this->params[$k] ?? null; }
}
class WP_REST_Response {
    public $data;
    public $status;
    public $headers;
    public function __construct($d, $s = 200, $h = []) { $this->data = $d; $this->status = $s; $this->headers = $h; }
}
class WP_Http {
    public static function make_absolute_url($url, $base) {
        if ($url === '') return $base;
        if (preg_match('#^[a-z]+:#i', $url)) return $url;
        $p = parse_url($base);
        return $p['scheme'] . '://' . $p['host'] . ($url[0] === '/' ? $url : '/' . $url);
    }
}
class AI_Bridge_Server {
    const NAMESPACE = 'ai-bridge/v1';
    public static function url() { return 'https://example.test/wp-json/ai-bridge/v1/mcp'; }
}
class Fake_Rest_Server {
    public $headers = [];
    public function send_header($k, $v) { $this->headers[$k] = $v; }
}

$GLOBALS['rest_server'] = new Fake_Rest_Server();
$GLOBALS['filters_map'] = [];
$GLOBALS['options'] = ['ai_bridge_enabled' => '1'];
$GLOBALS['transients'] = [];
$GLOBALS['site_transients'] = [];
$GLOBALS['mock_crons'] = [
    time() + 120 => ['ai_bridge_daily' => ['sig1' => ['schedule' => 'daily', 'interval' => 86400, 'args' => []]]],
    time() + 60 => ['wp_scheduled_delete' => ['sig2' => ['schedule' => 'hourly', 'interval' => 3600, 'args' => ['a']]]],
];
$GLOBALS['mock_comments'] = [
    10 => (object) ['comment_ID' => 10, 'comment_post_ID' => 5, 'comment_author' => 'Alice', 'comment_author_email' => 'a@example.test', 'comment_date_gmt' => '2026-11-27 10:00:00', 'comment_content' => 'Hello', 'comment_parent' => 0, 'status' => 'hold'],
];

function rest_get_server() { return $GLOBALS['rest_server']; }
function add_action($h, $cb, $p = 10, $a = 1) {}
function do_action($h, ...$args) { $GLOBALS['actions'][] = [$h, $args]; }
function add_filter($h, $cb, $p = 10, $a = 1) {}
function apply_filters($h, $v, ...$args) {
    if (isset($GLOBALS['filters_map'][$h])) {
        return call_user_func($GLOBALS['filters_map'][$h], $v, ...$args);
    }
    return $v;
}
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_normalize_path($p) { return preg_replace('#/+#', '/', str_replace('\\', '/', $p)); }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
function wp_generate_password($len = 12, $special = true) { return bin2hex(random_bytes((int) ceil($len / 2))); }
function get_home_path() { return ABSPATH; }
function home_url($path = '') { return 'https://example.test' . $path; }
function site_url($path = '') { return 'https://example.test' . $path; }
function rest_url($path = '') { return 'https://example.test/wp-json/' . ltrim($path, '/'); }
function untrailingslashit($s) { return rtrim((string) $s, '/'); }
function wp_parse_url($url, $c = -1) { return parse_url($url, $c); }
function add_query_arg($k, $v, $url = '') {
    if (is_array($k)) return $v . '?' . http_build_query($k);
    return $url . '?' . $k . '=' . $v;
}
function is_ssl() { return true; }
function is_multisite() { return (bool) ($GLOBALS['mock_multisite'] ?? false); }
function is_super_admin($id = false) { return true; }
function user_can($id, $cap) { return $id === 1; }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function sanitize_file_name($s) { return preg_replace('/[^A-Za-z0-9._-]/', '-', (string) $s); }
function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
function set_transient($k, $v, $t = 0) { $GLOBALS['transients'][$k] = $v; return true; }
function delete_transient($k) { $had = array_key_exists($k, $GLOBALS['transients']); unset($GLOBALS['transients'][$k]); return $had; }
function delete_site_transient($k) { $had = array_key_exists($k, $GLOBALS['site_transients']); unset($GLOBALS['site_transients'][$k]); return $had; }
function get_post_type_object($pt) { return (object) ['public' => in_array($pt, ['post', 'page'], true)]; }
function get_taxonomy($tax) { return (object) ['public' => in_array($tax, ['category', 'post_tag'], true)]; }
function get_post($id) { return $GLOBALS['mock_posts'][$id] ?? null; }
function wp_cache_flush() { $GLOBALS['cache_flushed'] = true; return true; }
function is_serialized($data) {
    if (!is_string($data)) return false;
    $data = trim($data);
    if ($data === 'N;') return true;
    return (bool) preg_match('/^[aOsibd]:/', $data);
}
function wp_slash($v) { return $v; }
function _get_cron_array() { return $GLOBALS['mock_crons']; }
function get_comments($q) {
    if (!empty($q['count'])) return count($GLOBALS['mock_comments']);
    return array_values($GLOBALS['mock_comments']);
}
function get_comment($id) { return $GLOBALS['mock_comments'][$id] ?? null; }
function wp_get_comment_status($id) { return $GLOBALS['mock_comments'][$id]->status ?? false; }
function wp_update_comment($data, $wp_error = false) {
    $id = (int) $data['comment_ID'];
    $GLOBALS['mock_comments'][$id]->comment_content = $data['comment_content'];
    return 1;
}
function wp_set_comment_status($id, $status, $wp_error = false) {
    $GLOBALS['mock_comments'][$id]->status = $status === 'approve' ? 'approved' : 'unapproved';
    return true;
}
function wp_spam_comment($id) { $GLOBALS['mock_comments'][$id]->status = 'spam'; return true; }
function wp_trash_comment($id) { $GLOBALS['mock_comments'][$id]->status = 'trash'; return true; }
function wp_untrash_comment($id) { $GLOBALS['mock_comments'][$id]->status = 'approved'; return true; }
function wp_tempnam($name) {
    return tempnam($GLOBALS['tmp_root'], 'aib-side-');
}
function wp_safe_remote_get($url, $args) {
    $GLOBALS['side_request'] = $args;
    $bytes = min($GLOBALS['mock_download_bytes'], $args['limit_response_size'] ?? PHP_INT_MAX);
    file_put_contents($args['filename'], str_repeat('X', $bytes));
    return $GLOBALS['mock_side_response'] ?? ['status' => 200, 'headers' => []];
}
function verify_file_md5($file, $digest) {
    return md5_file($file) === $digest ? true : new WP_Error('md5_mismatch');
}
function media_handle_sideload($file, $post_id, $title) {
    $GLOBALS['side_imports'][] = [$file['name'], filesize($file['tmp_name']), $post_id, $title];
    return $GLOBALS['mock_side_id'] ?? 42;
}
function wp_get_attachment_url($id) { return 'https://example.test/media/' . $id; }
function update_post_meta($id, $key, $value) {
    $GLOBALS['side_meta'][$id][$key] = $value;
    return true;
}
function wp_remote_get($url, $args = []) {
    $GLOBALS['last_remote_args'] = $args;
    if (isset($GLOBALS['pages'][$url])) return $GLOBALS['pages'][$url];
    return ['status' => 401, 'headers' => [], 'body' => ''];
}
function wp_remote_retrieve_response_code($r) { return (int) ($r['status'] ?? 0); }
function wp_remote_retrieve_header($r, $name) { return $r['headers'][$name] ?? ''; }
function wp_remote_retrieve_body($r) { return (string) ($r['body'] ?? ''); }
function wp_get_abilities() {
    $mk = static function ($n) {
        return new class($n) {
            private $n;
            public function __construct($n) { $this->n = $n; }
            public function get_name() { return $this->n; }
        };
    };
    return [$mk('ai-bridge/file-read'), $mk('ai-bridge/site-info'), $mk('rank-math/get-scores')];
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
require AI_BRIDGE_DIR . 'includes/tools-files.php';
require AI_BRIDGE_DIR . 'includes/tools-database.php';
require AI_BRIDGE_DIR . 'includes/tools-site.php';
require AI_BRIDGE_DIR . 'includes/tools-wordpress.php';
require AI_BRIDGE_DIR . 'includes/class-admin.php';

function check($cond, $label) {
    if (!$cond) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
    echo 'PASS: ' . $label . PHP_EOL;
}

AI_Bridge_Store::install();
AI_Bridge_Logger::install();

// 1. Self-probe skips auth failure logging & rate-limiting, and is single-use
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$probe_res = AI_Bridge_Htaccess::probe();
$probe_token = $GLOBALS['last_remote_args']['headers']['X-AI-Bridge-Probe'] ?? '';
check($probe_token !== '', 'Htaccess::probe sends signed X-AI-Bridge-Probe header');
$auth1 = AI_Bridge_Auth::authenticate(new WP_REST_Request('GET', ['x_ai_bridge_probe' => $probe_token]));
check(is_wp_error($auth1) && $auth1->code === 'ai_bridge_unauthorized', 'Valid self-probe returns 401');
check(AI_Bridge_Logger::count_filtered(['tool' => 'auth_failed']) === 0, 'Valid self-probe does NOT pollute auth_failed log');
check((int) get_transient('ai_bridge_auth_fail_' . md5('127.0.0.1')) === 0, 'Valid self-probe does NOT increment auth rate-limit counter');
$auth2 = AI_Bridge_Auth::authenticate(new WP_REST_Request('GET', ['x_ai_bridge_probe' => $probe_token]));
check(AI_Bridge_Logger::count_filtered(['tool' => 'auth_failed']) === 1, 'Replayed probe token IS treated as normal auth failure');

// 2. client_ip filter
$GLOBALS['filters_map']['ai_bridge_client_ip'] = static function () { return '203.0.113.42'; };
check(AI_Bridge_Auth::client_ip() === '203.0.113.42', 'AI_Bridge_Auth::client_ip honors ai_bridge_client_ip filter');
unset($GLOBALS['filters_map']['ai_bridge_client_ip']);

// 3. post_save taxonomy scope check
AI_Bridge_Auth::run_as(['token_id' => 'c', 'label' => 'C', 'scope' => 'content', 'user_id' => 1], static function () {
    $res = ai_bridge_post_save(['title' => 'Test', 'terms' => ['wp_theme' => ['twentytwentyfive']]]);
    check(is_wp_error($res) && $res->code === 'taxonomy_forbidden', 'post_save blocks content token from assigning internal taxonomy');
});

// 4. Strict schema + MCP annotations + disabled tools
AI_Bridge_Tools::add('php_execute', 'full', 'Run PHP', ['code' => ['type' => 'string']], ['code'], 'strval', true);
AI_Bridge_Tools::add('ability_run', 'read', 'Run ability', ['name' => ['type' => 'string']], ['name'], 'strval', true);
AI_Bridge_Tools::add('page_check', 'read', 'Check page', ['url' => ['type' => 'string']], ['url'], 'strval', false, true, true, true);
$schema = AI_Bridge_Tools::schema(AI_Bridge_Tools::get('page_check'));
check(($schema['additionalProperties'] ?? null) === false, 'Tool schema sets additionalProperties=false');
$GLOBALS['options']['ai_bridge_disable_php_exec'] = '1';
check(AI_Bridge_Auth::is_tool_disabled('php_execute') === true && AI_Bridge_Auth::is_tool_disabled('wp_cli') === false, 'Execution restriction disables php_execute via option');
AI_Bridge_Auth::run_as(['token_id' => 'f', 'label' => 'F', 'scope' => 'full', 'user_id' => 1], static function () {
    $names = array_column(AI_Bridge_Tools::describe_for_connection(), 'name');
    check(!in_array('php_execute', $names, true), 'Disabled php_execute is omitted from tools/list');
});
AI_Bridge_Auth::run_as(['token_id' => 'r', 'label' => 'R', 'scope' => 'read', 'user_id' => 1], static function () {
    $listed = [];
    foreach (AI_Bridge_Tools::describe_for_connection() as $t) $listed[$t['name']] = $t;
    check($listed['ability_run']['annotations']['readOnlyHint'] === true && $listed['ability_run']['annotations']['destructiveHint'] === false, 'ability_run is annotated read-only for read scope');
    check($listed['page_check']['annotations']['idempotentHint'] === true && $listed['page_check']['annotations']['openWorldHint'] === true, 'Tools carry idempotentHint and openWorldHint annotations');
});
unset($GLOBALS['options']['ai_bridge_disable_php_exec']);

// 5. Context-aware log redaction
$s1 = AI_Bridge_Logger::summarize(['name' => 'stripe_secret_key', 'value' => 'sk_live_123'], 'option_set');
$s2 = AI_Bridge_Logger::summarize(['name' => 'blogname', 'value' => 'My Blog'], 'option_set');
check($s1['value'] === '[redacted]' && $s2['value'] === 'My Blog', 'Logger redacts sensitive option_set values while keeping normal options');
$s3 = AI_Bridge_Logger::summarize(['path' => 'wp-config.php', 'old_text' => 'secret1', 'new_text' => 'secret2'], 'file_edit');
check($s3['old_text'] === '[redacted]' && $s3['new_text'] === '[redacted]', 'Logger redacts file_edit payloads on secret files');
$s4 = AI_Bridge_Logger::summarize(['args' => ['user', 'create', 'bob', '--user_pass=topsecret', '--api-key', 'k999']], 'wp_cli');
check($s4['args'][3] === '--user_pass=[redacted]' && $s4['args'][5] === '[redacted]', 'Logger redacts sensitive WP-CLI flags');
$s5 = AI_Bridge_Logger::summarize(['filename' => 'a.png', 'content_base64' => 'AAAA'], 'media_upload');
check($s5['content_base64'] === '[redacted]', 'Logger redacts content_base64 in media_upload');

// 6. Expanded is_secret & case-insensitive is_backup_path & file_search skips cache
check(AI_Bridge_Paths::is_secret($wp_root . '/wp-config-local.php') === true, 'wp-config-local.php is secret');
check(AI_Bridge_Paths::is_secret($wp_root . '/wp-config-sample.php') === false, 'wp-config-sample.php is not secret');
check(AI_Bridge_Paths::is_secret($wp_root . '/id_ed25519') === true && AI_Bridge_Paths::is_secret($wp_root . '/dump.sql') === true, 'SSH keys and SQL dumps are secret');
check(AI_Bridge_Backup::is_backup_path('/WP-CONTENT/AI-BRIDGE-BACKUPS-abc123/x.bak') === true, 'is_backup_path is case-insensitive');
AI_Bridge_Auth::run_as(['token_id' => 'r', 'label' => 'R', 'scope' => 'read', 'user_id' => 1], static function () {
    $sr = ai_bridge_file_search(['path' => WP_CONTENT_DIR, 'query' => 'findme_in_']);
    check(count($sr['matches']) === 1 && strpos($sr['matches'][0]['path'], 'real.txt') !== false, 'file_search prunes cache folder');
});

// 7. Backup restore validation, preview diff & export download path
$bfile = WP_CONTENT_DIR . '/diff-me.txt';
file_put_contents($bfile, "line1\nold line\nline3\n");
$bid = AI_Bridge_Backup::save($bfile);
$prev_same = AI_Bridge_Backup::preview($bid);
check(!is_wp_error($prev_same) && $prev_same['identical'] === true, 'Backup preview detects identical file');
file_put_contents($bfile, "line1\nnew line\nline3\n");
$prev_diff = AI_Bridge_Backup::preview($bid);
check(!is_wp_error($prev_diff) && $prev_diff['identical'] === false && strpos($prev_diff['diff'], '- new line') !== false && strpos($prev_diff['diff'], '+ old line') !== false, 'Backup preview generates readable diff');
$restored = AI_Bridge_Backup::restore($bid);
check(!is_wp_error($restored) && file_get_contents($bfile) === "line1\nold line\nline3\n", 'Backup restore restores file atomically');
$tampered_id = '20261127-120000-deadbeef';
file_put_contents(AI_Bridge_Backup::dir() . '/' . $tampered_id . '.bak', 'pwn');
file_put_contents(AI_Bridge_Backup::dir() . '/' . $tampered_id . '.json', json_encode(['path' => $outside . '/evil.php', 'time' => time(), 'size' => 3]));
$bad_restore = AI_Bridge_Backup::restore($tampered_id);
check(is_wp_error($bad_restore) && $bad_restore->code === 'path_not_allowed', 'Backup restore refuses target path outside WordPress');
$exp_id = 'db-20261127-120000-cafebabe';
file_put_contents(AI_Bridge_Backup::dir() . '/' . $exp_id . '.sql.bak', "-- sql\n");
check(is_string(AI_Bridge_Backup::export_file_path($exp_id)) && is_wp_error(AI_Bridge_Backup::export_file_path('../bad')), 'export_file_path validates DB export id');

// 8. OAuth register checks DB insert failure
$saved_wpdb = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new AI_Bridge_Test_WPDB();
$reg_fail = AI_Bridge_OAuth::handle_register(new WP_REST_Request('POST', [], ['redirect_uris' => ['https://app.example/cb'], 'client_name' => 'App']));
check($reg_fail->status === 500 && $reg_fail->data['error'] === 'server_error', 'OAuth register returns 500 when DB insert fails');
$GLOBALS['wpdb'] = $saved_wpdb;

// 9. Database destructive checks & serialized-safe recursive replace
check(ai_bridge_sql_is_destructive('ALTER TABLE wp_posts DROP COLUMN foo') === true, 'ALTER TABLE DROP is flagged destructive');
check(ai_bridge_sql_is_destructive('RENAME TABLE wp_a TO wp_b') === true, 'RENAME TABLE is flagged destructive');
check(ai_bridge_sql_is_destructive('WITH c AS (SELECT 1) DELETE FROM wp_posts') === true, 'WITH ... DELETE without WHERE is flagged destructive');

$nested = serialize(['url' => 'https://old.example/page', 'deep' => ['link' => 'https://old.example/a']]);
$cnt = 0; $skp = 0;
$replaced = ai_bridge_recursive_replace($nested, 'https://old.example', 'https://much-longer-new.example', false, $cnt, $skp);
$unser = unserialize($replaced);
check($cnt === 2 && $skp === 0 && is_array($unser) && $unser['url'] === 'https://much-longer-new.example/page' && $unser['deep']['link'] === 'https://much-longer-new.example/a', 'Serialized-safe replace updates nested PHP serialized strings with valid byte lengths');

$serialized_std = serialize((object) ['url' => 'https://old.example/std']);
$cnt_std = 0; $skp_std = 0;
$replaced_std = ai_bridge_recursive_replace($serialized_std, 'https://old.example', 'https://new.example', false, $cnt_std, $skp_std);
$unser_std = unserialize($replaced_std);
check($cnt_std === 1 && $skp_std === 0 && $unser_std instanceof stdClass && $unser_std->url === 'https://new.example/std', 'Serialized-safe replace updates stdClass properties cleanly');

$serialized_obj = 'O:11:"CustomClass":1:{s:3:"url";s:19:"https://old.example";}';
$cnt2 = 0; $skp2 = 0;
$untouched = ai_bridge_recursive_replace($serialized_obj, 'https://old.example', 'https://new.example', false, $cnt2, $skp2);
check($untouched === $serialized_obj && $skp2 === 1 && $cnt2 === 0, 'Serialized-safe replace skips custom class objects safely without corrupting them');

// 10. page_check empty canonical & non-http redirect & external abilities count & media_sideload limit
$GLOBALS['pages'] = [
    'https://example.test/empty-canon' => ['status' => 200, 'headers' => ['content-type' => 'text/html', 'x-redirect-by' => 'WordPress'], 'body' => '<html><head><link rel="canonical" href=""></head><body><img src="a.jpg"><img src="b.jpg" alt=""><img src="c.jpg" alt="ok"></body></html>'],
    'https://example.test/bad-redir' => ['status' => 302, 'headers' => ['location' => 'javascript:alert(1)']],
];
AI_Bridge_Auth::run_as(['token_id' => 'r', 'label' => 'R', 'scope' => 'read', 'user_id' => 1], static function () {
    $p = ai_bridge_page_check(['url' => '/empty-canon']);
    check($p['canonical'] === null && $p['canonical_is_self'] === null, 'Empty canonical href resolves to null instead of false self-match');
    check($p['images_total'] === 3 && $p['images_without_alt'] === 1 && $p['images_empty_alt'] === 1, 'page_check counts total, missing-alt and empty-alt images');
    check(($p['headers']['x-redirect-by'] ?? '') === 'WordPress', 'page_check captures x-redirect-by header');
    $bad = ai_bridge_page_check(['url' => '/bad-redir']);
    check(is_wp_error($bad) && $bad->code === 'invalid_redirect', 'page_check refuses non-HTTP redirect scheme');
});
check(ai_bridge_external_abilities_count() === 1, 'site_info abilities count excludes ai-bridge/* abilities');

$GLOBALS['mock_download_bytes'] = 1024;
$GLOBALS['side_imports'] = [];
$GLOBALS['filters_map']['ai_bridge_max_upload_bytes'] = static function () { return 512; };
$side_err = ai_bridge_media_sideload(['url' => 'https://example.test/big.png']);
check(is_wp_error($side_err) && $side_err->code === 'file_too_large', 'media_sideload enforces ai_bridge_max_upload_bytes');
$request = $GLOBALS['side_request'];
check($request['stream'] === true && $request['limit_response_size'] === 513 && !file_exists($request['filename']),
    'Sideload streams at most the configured limit plus a sentinel byte and removes oversized data without Content-Length');
$GLOBALS['mock_download_bytes'] = 512;
foreach ([
    new WP_Error('http_request_failed'),
    ['status' => 404],
    ['status' => 206],
    ['status' => 200, 'headers' => ['content-length' => '513']],
    ['status' => 200, 'headers' => ['content-md5' => str_repeat('0', 32)]],
] as $response) {
    $GLOBALS['mock_side_response'] = $response;
    $side_err = ai_bridge_media_sideload(['url' => 'https://example.test/bad.png']);
    check(is_wp_error($side_err) && !$GLOBALS['side_imports'] && !file_exists($GLOBALS['side_request']['filename']),
        'Sideload refuses failed, partial or corrupt media before import and cleans up: ' . $side_err->code);
}
$GLOBALS['mock_side_response'] = ['status' => 200, 'headers' => ['content-length' => '512']];
$side = ai_bridge_media_sideload(['url' => 'https://example.test/image.png?size=512', 'title' => 'Image', 'attach_to' => 8, 'alt' => 'Caption']);
check(!is_wp_error($side) && $side['id'] === 42 && $GLOBALS['side_imports'] === [['image.png', 512, 8, 'Image']]
    && $GLOBALS['side_meta'][42]['_wp_attachment_image_alt'] === 'Caption' && !file_exists($GLOBALS['side_request']['filename']),
    'Sideload accepts exact-limit media and retains filename, title, parent and alt text');
$GLOBALS['mock_side_id'] = new WP_Error('import_failed');
$side_err = ai_bridge_media_sideload(['url' => 'https://example.test/other.png']);
check(is_wp_error($side_err) && $side_err->code === 'import_failed' && !file_exists($GLOBALS['side_request']['filename']),
    'Failed media import leaves no temporary file');
unset($GLOBALS['mock_side_id'], $GLOBALS['mock_side_response']);
unset($GLOBALS['filters_map']['ai_bridge_max_upload_bytes']);

// 11. New WP ops tools: cron_list, transient_delete, comment_list, comment_update
$crons = ai_bridge_cron_list([]);
check(count($crons['events']) === 2 && $crons['events'][0]['hook'] === 'wp_scheduled_delete', 'cron_list returns events sorted by next run time');
$crons_filtered = ai_bridge_cron_list(['hook' => 'ai_bridge']);
check(count($crons_filtered['events']) === 1, 'cron_list filters by hook');
$GLOBALS['transients']['demo_key'] = 'abc';
$td = ai_bridge_transient_delete(['name' => 'demo_key']);
check($td['deleted'] === true && !isset($GLOBALS['transients']['demo_key']), 'transient_delete deletes named transient');
$cl = ai_bridge_comment_list([]);
check($cl['total'] === 1 && $cl['comments'][0]['author'] === 'Alice', 'comment_list returns comments');
$cu = ai_bridge_comment_update(['id' => 10, 'status' => 'approve', 'content' => 'Updated']);
check($cu['status'] === 'approved' && $cu['content'] === 'Updated', 'comment_update approves and updates comment content');

// 12. Full-width CSS & Multisite Network context
$css = file_get_contents(AI_BRIDGE_DIR . 'assets/admin.css');
check(strpos($css, 'max-width: none') !== false && strpos($css, '.aib-grid-2') !== false && strpos($css, '.aib-connect-top') !== false, 'admin.css implements full-width fluid backend layout');
$GLOBALS['mock_multisite'] = true;
$_REQUEST['network'] = '1';
check(AI_Bridge_Admin::is_network_context() === true, 'AI_Bridge_Admin preserves network admin context across form POST');
unset($_REQUEST['network']);
$GLOBALS['mock_multisite'] = false;

// Cleanup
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
