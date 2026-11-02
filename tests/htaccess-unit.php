<?php
// Standalone regression checks for .htaccess changes; real Apache behaviour is tested in e2e.mjs.
define('ABSPATH', sys_get_temp_dir() . '/aib-htaccess-' . bin2hex(random_bytes(4)) . '/');
mkdir(ABSPATH);
class WP_Error {
    public $code;
    public function __construct($code, $message = '') { $this->code = $code; }
}
class AI_Bridge_Server { public static function url() { return 'https://example.test/mcp'; } }
class AI_Bridge_Backup {
    public static function save($path) { return is_file($path) ? 'backup-id' : null; }
}
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function wp_json_encode($data) { return json_encode($data); }
function home_url($path) { return 'https://example.test' . $path; }
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . $value; }
// Each answer is [home, mcp]. The last pair answers everything after the first probe.
function wp_remote_get($url, $args) {
    $answers = count($GLOBALS['requests']) < 2 ? $GLOBALS['before'] : $GLOBALS['after'];
    $GLOBALS['requests'][] = $url;
    $status = $answers[strpos($url, '/mcp') !== false ? 1 : 0];
    return $status === 0 ? new WP_Error('http_failed') : $status;
}
function wp_remote_retrieve_response_code($response) { return $response; }
function ai_bridge_atomic_write($path, $content) { file_put_contents($path, $content); return true; }
require dirname(__DIR__) . '/ai-bridge/includes/class-htaccess.php';
function check($condition, $label) {
    if (!$condition) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
    echo 'PASS: ' . $label . PHP_EOL;
}
function apply_with($before, $after, $content) {
    $GLOBALS['requests'] = [];
    $GLOBALS['before'] = $before;
    $GLOBALS['after'] = $after;
    return AI_Bridge_Htaccess::apply($GLOBALS['file'], $content);
}

$wordpress = "# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n";

// Blocks
$one = AI_Bridge_Htaccess::splice_block($wordpress, 'Cache', 'Header set X-A 1');
check(strpos($one, '# BEGIN Cache') < strpos($one, '# BEGIN WordPress') && strpos($one, $wordpress) !== false, 'A new block goes above the WordPress block');
$two = AI_Bridge_Htaccess::splice_block($one, 'Cache', 'Header set X-A 2');
check(strpos($two, 'X-A 2') !== false && strpos($two, 'X-A 1') === false && substr_count($two, '# BEGIN Cache') === 1, 'A block is replaced in place');
$crlf = str_replace("\n", "\r\n", $one);
$three = AI_Bridge_Htaccess::splice_block($crlf, 'Cache', 'Header set X-A 3');
check(!is_wp_error($three) && substr_count($three, '# BEGIN Cache') === 1 && strpos($three, 'X-A 1') === false, 'Windows line endings are understood');
check(trim(AI_Bridge_Htaccess::splice_block($one, 'Cache', '')) === trim($wordpress), 'Empty rules remove the block');
check(AI_Bridge_Htaccess::splice_block($wordpress, 'Cache', '') === $wordpress, 'Removing a missing block changes nothing');
check(strpos(AI_Bridge_Htaccess::splice_block("Options -Indexes", 'Cache', 'A b'), "Options -Indexes\n# BEGIN Cache") === 0, 'Without a WordPress block, the new one goes last');
check(strpos(AI_Bridge_Htaccess::splice_block($wordpress, 'Cost', 'Header set X-Cost $1\\0'), 'X-Cost $1\\0') !== false, 'Rules are inserted literally');
check(strpos(AI_Bridge_Htaccess::splice_block(AI_Bridge_Htaccess::splice_block($wordpress, 'Cost', 'A'), 'Cost', 'B $1\\0'), 'B $1\\0') !== false, 'Replacement rules are inserted literally');
check(AI_Bridge_Htaccess::splice_block($wordpress, 'wordpress', 'x')->code === 'reserved_block', 'The WordPress block is refused');
check(AI_Bridge_Htaccess::splice_block('', "a\nb", 'x')->code === 'invalid_block', 'A block name cannot hold a new line');
check(AI_Bridge_Htaccess::splice_block('', 'Cache', "# END Cache\nx")->code === 'invalid_rules', 'Rules cannot close their own block');
check(AI_Bridge_Htaccess::splice_block("# BEGIN Cache\nx\n", 'Cache', 'y')->code === 'broken_block', 'An unmatched marker is refused');
check(AI_Bridge_Htaccess::block_names($crlf) === ['Cache', 'WordPress'], 'Block names are listed');

// Static check
check(AI_Bridge_Htaccess::syntax_error("<IfModule a>\n<Files b>\n</Files>\n</IfModule>\n") === null, 'Nested sections pass');
check(AI_Bridge_Htaccess::syntax_error("<ifmodule a>\n</IfModule>") === null, 'Section names ignore case');
check(AI_Bridge_Htaccess::syntax_error("<IfModule a>\n") !== null, 'An unclosed section fails');
check(AI_Bridge_Htaccess::syntax_error("</IfModule>\n") !== null, 'A stray close fails');
check(AI_Bridge_Htaccess::syntax_error("# <IfModule a>\nRewriteRule a b\n") === null, 'Comments are ignored');

// Apply and undo
$GLOBALS['is_apache'] = true;
$GLOBALS['file'] = ABSPATH . '.htaccess';
file_put_contents($GLOBALS['file'], 'old');

$result = apply_with([200, 401], [200, 401], 'new');
check($result['verified'] === true && $result['backup_id'] === 'backup-id' && file_get_contents($GLOBALS['file']) === 'new', 'A working change stays');

file_put_contents($GLOBALS['file'], 'old');
foreach ([[500, 401], [403, 401], [0, 401], [200, 404]] as $after) {
    $result = apply_with([200, 401], $after, 'bad');
    check(is_wp_error($result) && $result->code === 'htaccess_rolled_back' && file_get_contents($GLOBALS['file']) === 'old', 'Undone after ' . implode('/', $after));
}

unlink($GLOBALS['file']);
$result = apply_with([200, 401], [500, 500], 'bad');
check(is_wp_error($result) && !file_exists($GLOBALS['file']), 'A file that did not exist before is removed again');

file_put_contents($GLOBALS['file'], 'old');
$result = apply_with([0, 0], [0, 0], 'new');
check($result['verified'] === false && isset($result['warning']) && file_get_contents($GLOBALS['file']) === 'new', 'A site that cannot call itself is reported as not tested');

$result = apply_with([500, 500], [500, 401], 'fix');
check($result['verified'] === true && file_get_contents($GLOBALS['file']) === 'fix', 'A repair on a broken site is kept');

file_put_contents($GLOBALS['file'], 'old');
$result = apply_with([200, 401], [200, 401], "<IfModule a>\n");
check(is_wp_error($result) && $result->code === 'htaccess_syntax_error' && $GLOBALS['requests'] === [] && file_get_contents($GLOBALS['file']) === 'old', 'Bad syntax is refused before any write');

$GLOBALS['is_apache'] = false;
$result = apply_with([200, 401], [500, 500], 'nginx');
check($result['verified'] === false && $GLOBALS['requests'] === [] && file_get_contents($GLOBALS['file']) === 'nginx', 'Other servers are not probed and get a warning');

unlink($GLOBALS['file']);
rmdir(ABSPATH);
