<?php
// Standalone regression checks for the Abilities API gateway and integration detection.
define('ABSPATH', __DIR__ . '/');
class WP_Error {
    public $code;
    public function __construct($code, $message = '') { $this->code = $code; }
}
class AI_Bridge_Auth {
    const SCOPES = ['read' => 1, 'content' => 2, 'full' => 3];
    public static $scope = 'read';
    public static function has_scope($required) { return self::SCOPES[self::$scope] >= self::SCOPES[$required]; }
    public static function is_enabled() { return true; }
    public static function user_is_allowed($id) { return $id === 1; }
    public static function run_as(array $context, callable $callback) {
        $previous = self::$scope;
        self::$scope = $context['scope'];
        try { return $callback(); } finally { self::$scope = $previous; }
    }
}
class AI_Bridge_Logger {
    public static $calls = [];
    public static function start($tool, $args) { self::$calls[] = $tool; return 1; }
    public static function finish($id, $status, $message, $ms) { self::$calls[] = $status; }
}
class AI_Bridge_Tools {
    public static $added = [];
    public static $tools = [];
    public static function add($name, ...$rest) { self::$added[$name] = $rest; }
    public static function all() { return self::$tools; }
    public static function get($name) { return self::$tools[$name] ?? null; }
    public static function schema($tool) { return ['type' => 'object', 'properties' => $tool['properties']]; }
}
class WP_Ability {
    public $ran = [];
    private $name;
    private $meta;
    public function __construct($name, $meta) { $this->name = $name; $this->meta = $meta; }
    public function get_name() { return $this->name; }
    public function get_label() { return ucfirst($this->name); }
    public function get_description() { return 'Does ' . $this->name; }
    public function get_category() { return explode('/', $this->name)[0]; }
    public function get_meta() { return $this->meta; }
    public function get_input_schema() { return ['type' => 'object']; }
    public function get_output_schema() { return []; }
    public function execute($input = null) { $this->ran[] = $input; return ['ok' => $this->name]; }
}
function add_action($hook, $callback) {}
function apply_filters($hook, $value) { return $value; }
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function wp_get_abilities() { return $GLOBALS['abilities']; }
function wp_get_ability($name) { return $GLOBALS['abilities'][$name] ?? null; }
function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
function get_current_user_id() { return 1; }
function wp_get_current_user() { return (object) ['ID' => 1, 'user_login' => 'admin']; }
function wp_register_ability_category($slug, $args) { $GLOBALS['categories'][] = $slug; }
function wp_register_ability($name, $args) { $GLOBALS['registered'][$name] = $args; }
require dirname(__DIR__) . '/ai-bridge/includes/tools-abilities.php';
require dirname(__DIR__) . '/ai-bridge/includes/tools-wordpress.php';
function check($condition, $label) {
    if (!$condition) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
    echo 'PASS: ' . $label . PHP_EOL;
}

$readonly = ['annotations' => ['readonly' => true]];
$GLOBALS['abilities'] = [
    'seo/get-scores' => new WP_Ability('seo/get-scores', $readonly + ['show_in_rest' => true]),
    'seo/mcp-scores' => new WP_Ability('seo/mcp-scores', $readonly + ['mcp' => ['public' => true]]),
    'seo/private-read' => new WP_Ability('seo/private-read', $readonly),
    'shop/delete-order' => new WP_Ability('shop/delete-order', ['annotations' => ['destructive' => true], 'show_in_rest' => true]),
];

ai_bridge_register_ability_tools();
check(array_keys(AI_Bridge_Tools::$added) === ['ability_list', 'ability_get', 'ability_run'], 'Gateway tools are registered when the Abilities API exists');

// Scope
check(ai_bridge_ability_scope('a', $readonly + ['show_in_rest' => true]) === 'read', 'A published read-only ability needs read');
check(ai_bridge_ability_scope('a', $readonly + ['mcp' => ['public' => true]]) === 'read', 'An MCP-public read-only ability needs read');
check(ai_bridge_ability_scope('a', $readonly) === 'full', 'An unpublished read-only ability needs full');
check(ai_bridge_ability_scope('a', ['show_in_rest' => true]) === 'full', 'A published ability that writes needs full');
check(ai_bridge_ability_scope('a', []) === 'full', 'An ability without annotations needs full');

// List
$list = ai_bridge_ability_list([])['abilities'];
check(count($list) === 4 && $list[0]['allowed'] === true && $list[2]['allowed'] === false && $list[3]['destructive'] === true, 'The list shows what a read connection may run');
check(count(ai_bridge_ability_list(['category' => 'shop'])['abilities']) === 1, 'The list filters by category');
check(count(ai_bridge_ability_list(['search' => 'SCORES'])['abilities']) === 2, 'The list searches without case');

// Get and run
check(ai_bridge_ability_get(['name' => 'nope'])->code === 'ability_not_found', 'An unknown ability is an error');
check(ai_bridge_ability_get(['name' => 'seo/get-scores'])['input_schema'] === ['type' => 'object'] && ai_bridge_ability_get(['name' => 'seo/get-scores'])['output_schema'] === null, 'Get returns the schemas');
check(ai_bridge_ability_run(['name' => 'seo/get-scores', 'input' => ['id' => 5]]) === ['ok' => 'seo/get-scores'] && $GLOBALS['abilities']['seo/get-scores']->ran === [['id' => 5]], 'Read runs a published read-only ability with its input');
check(ai_bridge_ability_run(['name' => 'seo/private-read'])->code === 'ability_scope' && $GLOBALS['abilities']['seo/private-read']->ran === [], 'Read cannot run an unpublished ability');
check(ai_bridge_ability_run(['name' => 'shop/delete-order'])->code === 'ability_scope', 'Read cannot run an ability that writes');
AI_Bridge_Auth::$scope = 'content';
check(ai_bridge_ability_run(['name' => 'shop/delete-order'])->code === 'ability_scope', 'Content cannot run an ability that writes');
AI_Bridge_Auth::$scope = 'full';
ai_bridge_ability_run(['name' => 'shop/delete-order']);
check($GLOBALS['abilities']['shop/delete-order']->ran === [null], 'Full runs any ability; a missing input is passed as null');

// Integrations
check(ai_bridge_integrations() === [], 'Nothing is reported on a bare site');
define('RANK_MATH_VERSION', '1.0.250');
define('ELEMENTOR_VERSION', '3.30.0');
define('AIOSEO_VERSION', '4.8.0');
define('LSCWP_V', '7.0');
$found = ai_bridge_integrations();
check($found['seo'][0]['name'] === 'Rank Math' && $found['seo'][0]['post_meta']['focus_keyword'] === 'rank_math_focus_keyword', 'Rank Math is found with its meta keys');
check($found['seo'][1]['name'] === 'All in One SEO' && $found['seo'][1]['post_meta'] === null, 'All in One SEO has no post meta keys');
check($found['builder'] === [['name' => 'Elementor', 'version' => '3.30.0']] && $found['cache'][0]['name'] === 'LiteSpeed Cache' && !isset($found['shop']), 'Builder and cache are found; absent kinds are left out');

// Sharing AI Bridge tools as abilities
AI_Bridge_Auth::$scope = 'read';
$GLOBALS['registered'] = [];
AI_Bridge_Tools::$tools = [
    'file_read' => ['name' => 'file_read', 'description' => 'Read', 'properties' => ['path' => ['type' => 'string']], 'read_only' => true, 'destructive' => false,
        'callback' => static function ($args) { return ['scope_inside' => AI_Bridge_Auth::$scope, 'args' => $args]; }],
    'ability_run' => ['name' => 'ability_run', 'description' => 'x', 'properties' => [], 'read_only' => false, 'destructive' => true, 'callback' => 'strval'],
];
ai_bridge_register_ability_category();
ai_bridge_register_tool_abilities();
check(empty($GLOBALS['registered']) && empty($GLOBALS['categories']), 'Tools are not shared as abilities until an administrator turns it on');
$GLOBALS['options']['ai_bridge_share_abilities'] = '1';
ai_bridge_register_ability_category();
ai_bridge_register_tool_abilities();
$shared = $GLOBALS['registered'];
check(array_keys($shared) === ['ai-bridge/file-read'] && $GLOBALS['categories'] === ['ai-bridge'], 'Tools are shared under ai-bridge/, without the gateway tools');
check($shared['ai-bridge/file-read']['meta']['annotations']['readonly'] === true && $shared['ai-bridge/file-read']['meta']['mcp']['public'] === true && $shared['ai-bridge/file-read']['input_schema']['default'] === [], 'Shared abilities carry annotations, MCP visibility and an empty default input');
check(call_user_func($shared['ai-bridge/file-read']['permission_callback']) === true, 'An administrator may run them');
$out = call_user_func($shared['ai-bridge/file-read']['execute_callback'], ['path' => 'wp-config.php']);
check($out === ['scope_inside' => 'full', 'args' => ['path' => 'wp-config.php']] && AI_Bridge_Auth::$scope === 'read' && AI_Bridge_Logger::$calls === ['file_read', 'ok'], 'They run with full scope for the administrator, are logged, and restore the scope');

$GLOBALS['abilities']['ai-bridge/file-read'] = new WP_Ability('ai-bridge/file-read', $readonly + ['mcp' => ['public' => true]]);
check(!in_array('ai-bridge/file-read', array_column(ai_bridge_ability_list([])['abilities'], 'name'), true), 'The gateway does not list the abilities AI Bridge shares');
check(ai_bridge_ability_run(['name' => 'ai-bridge/file-read'])->code === 'own_ability' && $GLOBALS['abilities']['ai-bridge/file-read']->ran === [], 'A token cannot reach full scope through an AI Bridge ability');
