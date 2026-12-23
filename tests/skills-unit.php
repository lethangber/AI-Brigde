<?php
// Standalone regression checks for on-demand bundled skills and skill_get MCP tool.
define('ABSPATH', __DIR__ . '/');
define('AI_BRIDGE_DIR', dirname(__DIR__) . '/ai-bridge/');
define('MB_IN_BYTES', 1048576);

class WP_Error {
    public $code;
    private $message;
    public function __construct($code, $message = '') {
        $this->code = $code;
        $this->message = $message;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}

class AI_Bridge_Auth {
    public static $scope = 'read';
    public static function has_scope($required) {
        $levels = ['read' => 1, 'content' => 2, 'full' => 3];
        return ($levels[self::$scope] ?? 0) >= ($levels[$required] ?? 99);
    }
}

$GLOBALS['actions_hooks'] = [];
$GLOBALS['filters_map'] = [];
function add_action($hook, $callback, $priority = 10, $args = 1) {
    $GLOBALS['actions_hooks'][$hook][] = $callback;
}
function do_action($hook, ...$args) {
    foreach ($GLOBALS['actions_hooks'][$hook] ?? [] as $cb) {
        call_user_func_array($cb, $args);
    }
}
function apply_filters($hook, $value, ...$args) {
    if (isset($GLOBALS['filters_map'][$hook])) {
        return call_user_func($GLOBALS['filters_map'][$hook], $value, ...$args);
    }
    return $value;
}
function is_wp_error($thing) { return $thing instanceof WP_Error; }

require AI_BRIDGE_DIR . 'includes/class-tools.php';
require AI_BRIDGE_DIR . 'includes/tools-site.php';
add_action('ai_bridge_register_tools', 'ai_bridge_register_site_tools');

function check($condition, $label) {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
        exit(1);
    }
    echo 'PASS: ' . $label . PHP_EOL;
}

// 1. Tool registration & MCP annotations
$tool = AI_Bridge_Tools::get('skill_get');
check(is_array($tool), 'skill_get is registered in AI_Bridge_Tools');
check($tool['scope'] === 'read', 'skill_get requires only read scope');
check($tool['read_only'] === true && $tool['destructive'] === false && $tool['idempotent'] === true && $tool['open_world'] === false, 'skill_get annotations are read-only, non-destructive, idempotent, closed-world');

// 2. Listing skills when name is omitted or "list"
$listed = ai_bridge_skill_get([]);
check(is_array($listed) && isset($listed['skills']) && count($listed['skills']) === 3, 'Omitting name lists all 3 built-in skills');
$names = array_column($listed['skills'], 'name');
check($names === ['core', 'design', 'gutenberg'], 'Built-in skills are core, design and gutenberg');
foreach ($listed['skills'] as $item) {
    check($item['bytes'] > 500, 'Skill "' . $item['name'] . '" has non-trivial content (' . $item['bytes'] . ' bytes)');
}

$listed_explicit = ai_bridge_skill_get(['name' => 'LIST']);
check(isset($listed_explicit['skills']) && count($listed_explicit['skills']) === 3, 'Passing "LIST" (case-insensitive) lists built-in skills');

// 3. Reading each skill
$core = ai_bridge_skill_get(['name' => 'core']);
check(!is_wp_error($core) && strpos($core['content'], 'skill_get') !== false, 'core skill documents skill_get');

$design = ai_bridge_skill_get(['name' => ' Design ']);
check(!is_wp_error($design) && $design['name'] === 'design' && stripos($design['content'], 'anti-slop') !== false && stripos($design['content'], 'responsive') !== false, 'design skill loads trimmed/case-insensitively and contains anti-slop & responsive rules');

$gutenberg = ai_bridge_skill_get(['name' => 'gutenberg']);
check(!is_wp_error($gutenberg) && stripos($gutenberg['content'], 'theme.json') !== false && stripos($gutenberg['content'], 'Block Recovery') !== false, 'gutenberg skill loads and contains theme.json & Block Recovery rules');

// 4. Security: path traversal, unknown names, and invalid types rejected
$traversal = ai_bridge_skill_get(['name' => '../wp-config.php']);
check(is_wp_error($traversal) && $traversal->get_error_code() === 'unknown_skill', 'Path traversal attempt "../wp-config.php" is rejected with unknown_skill');

$traversal2 = ai_bridge_skill_get(['name' => '..\\..\\etc\\passwd']);
check(is_wp_error($traversal2) && $traversal2->get_error_code() === 'unknown_skill', 'Backslash traversal attempt is rejected with unknown_skill');

$bad_type = ai_bridge_skill_get(['name' => ['design']]);
check(is_wp_error($bad_type) && $bad_type->get_error_code() === 'invalid_skill_name', 'Non-string skill name is rejected with invalid_skill_name');

// 5. Filter extensibility & unreadable file handling
$GLOBALS['filters_map']['ai_bridge_skills'] = static function ($skills) {
    $skills['broken'] = ['title' => 'Broken', 'description' => 'Missing file', 'path' => AI_BRIDGE_DIR . 'skill/does-not-exist.md'];
    return $skills;
};
$missing = ai_bridge_skill_get(['name' => 'broken']);
check(is_wp_error($missing) && $missing->get_error_code() === 'skill_unreadable', 'Missing registered skill file returns skill_unreadable');
unset($GLOBALS['filters_map']['ai_bridge_skills']);

// 6. Initialize instructions mention skill_get
$server_src = file_get_contents(AI_BRIDGE_DIR . 'includes/class-server.php');
check(strpos($server_src, 'skill_get') !== false, 'AI_Bridge_Server initialize instructions mention skill_get');

// 7. Admin Settings UI exposes download links for all 3 skill files
$admin_src = file_get_contents(AI_BRIDGE_DIR . 'includes/class-admin.php');
check(strpos($admin_src, 'skill/design.md') !== false && strpos($admin_src, 'skill/gutenberg.md') !== false, 'Admin Settings page links to design.md and gutenberg.md');

echo "ALL SKILLS UNIT TESTS PASSED\n";
