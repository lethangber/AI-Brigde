<?php
// Simulate the plugin hooks on an ordinary page, then request the MCP registry.
define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MB_IN_BYTES', 1048576);
$_SERVER['REQUEST_URI'] = '/example/';
function add_action($name, $callback, $priority = 10, $args = 1) {
    $GLOBALS['hooks'][$name][$priority][] = $callback;
}
function add_filter(...$args) { add_action(...$args); }
function do_action($name) {
    $schedule = $GLOBALS['hooks'][$name] ?? [];
    ksort($schedule);
    foreach ($schedule as $callbacks) {
        foreach ($callbacks as $callback) {
            $callback();
        }
    }
}
function register_activation_hook($file, $callback) {}
function register_deactivation_hook($file, $callback) {}
function is_admin() { return false; }
function home_url($path = '') { return 'https://example.test' . $path; }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function get_option($key) { return $key === 'ai_bridge_db_version' ? AI_BRIDGE_DB_VERSION : '0'; }
function load_plugin_textdomain(...$args) {}
function plugin_basename($file) { return 'ai-bridge/ai-bridge.php'; }
function register_rest_route($namespace, $path, $route) {
    $GLOBALS['routes'][$path] = $route;
}
function check($ok, $test) {
    if (!$ok) {
        fwrite(STDERR, "FAIL: $test\n");
        exit(1);
    }
    echo "PASS: $test\n";
}

$before = memory_get_usage();
$start = hrtime(true);
require dirname(__DIR__) . '/ai-bridge/ai-bridge.php';
do_action('plugins_loaded');
do_action('init');
do_action('wp_abilities_api_categories_init');
do_action('wp_abilities_api_init');
$elapsed = hrtime(true) - $start;
$heap = memory_get_usage() - $before;
if (($argv[1] ?? '') === '--measure') {
    // CLI bootstrap only. Database, theme and WordPress core costs are excluded.
    $files = array_diff(get_included_files(), [__FILE__]);
    echo json_encode(['files' => count($files), 'source_bytes' => array_sum(array_map('filesize', $files)), 'heap_bytes' => $heap, 'ns' => $elapsed]), "\n";
    exit;
}

check(!class_exists('AI_Bridge_OAuth', false) && !class_exists('AI_Bridge_Server', false), 'Normal views skip OAuth and REST handlers');
check(!function_exists('ai_bridge_file_read') && !class_exists('AI_Bridge_Store', false), 'Normal views skip file tools and credential storage');
check(!class_exists('AI_Bridge_Admin', false) && !class_exists('AI_Bridge_Connect', false), 'Normal views skip admin code');
do_action('rest_api_init');
check(isset($GLOBALS['routes']['/mcp'], $GLOBALS['routes']['/oauth/token']), 'REST hooks resolve the deferred classes');
check(!function_exists('ai_bridge_db_export'), 'Registering routes does not build the tool registry');
add_action('ai_bridge_register_tools', static function () {
    $GLOBALS['registration_count'] = ($GLOBALS['registration_count'] ?? 0) + 1;
    AI_Bridge_Tools::add('extension', 'read', 'Test', [], [], static function () {});
});
$all = AI_Bridge_Tools::all();
foreach (['file_read', 'db_export', 'php_execute', 'site_info', 'skill_get', 'extension'] as $name) {
    check(isset($all[$name]) && is_callable($all[$name]['callback']), "Loaded $name on first registry access");
}
check(AI_Bridge_Tools::all() === $all && $GLOBALS['registration_count'] === 1, 'The registry and extension hooks run only once');
