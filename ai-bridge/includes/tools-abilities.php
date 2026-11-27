<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('ai_bridge_register_tools', 'ai_bridge_register_ability_tools');
add_action('wp_abilities_api_categories_init', 'ai_bridge_register_ability_category');
add_action('wp_abilities_api_init', 'ai_bridge_register_tool_abilities');

const AI_BRIDGE_ABILITY_PREFIX = 'ai-bridge/';

/**
 * Gateway to the WordPress Abilities API (core since 6.9), so abilities that other plugins register,
 * such as Rank Math or WooCommerce, are reachable without one MCP tool per ability.
 */
function ai_bridge_register_ability_tools()
{
    if (!function_exists('wp_get_abilities') || !function_exists('wp_get_ability')) {
        return;
    }

    $name = ['type' => 'string', 'minLength' => 1, 'description' => 'Ability name, for example rank-math/get-seo-scores.'];

    AI_Bridge_Tools::add('ability_list', 'read', 'List the WordPress abilities other plugins register, and whether this connection may run each one. Use ability_get for the input schema, then ability_run.', [
        'category' => ['type' => 'string'],
        'search' => ['type' => 'string', 'description' => 'Matches the name, label or description.'],
    ], [], 'ai_bridge_ability_list', false, true);

    AI_Bridge_Tools::add('ability_get', 'read', 'Describe one ability: its input and output schema and annotations.', [
        'name' => $name,
    ], ['name'], 'ai_bridge_ability_get', false, true);

    AI_Bridge_Tools::add('ability_run', 'read', 'Run a WordPress ability with its permission check and input validation. Read and content connections may run only read-only abilities that their plugin publishes for REST or MCP.', [
        'name' => $name,
        'input' => ['type' => ['object', 'array', 'string', 'number', 'integer', 'boolean', 'null'], 'description' => 'Matches the ability input schema. Omit when it takes none.'],
    ], ['name'], 'ai_bridge_ability_run', true);
}

/**
 * Lowest scope that may run an ability. A read-only annotation is the plugin's own claim, so it only
 * counts when the plugin also published the ability for REST or MCP clients.
 *
 * @param array $meta The ability's meta.
 */
function ai_bridge_ability_scope($name, array $meta)
{
    $readonly = !empty($meta['annotations']['readonly']);
    $published = !empty($meta['show_in_rest']) || !empty($meta['mcp']['public']);
    $scope = $readonly && $published ? 'read' : 'full';
    return (string) apply_filters('ai_bridge_ability_scope', $scope, $name, $meta);
}

function ai_bridge_ability_summary($ability)
{
    $meta = (array) $ability->get_meta();
    $scope = ai_bridge_ability_scope($ability->get_name(), $meta);
    return [
        'name' => $ability->get_name(),
        'label' => $ability->get_label(),
        'description' => $ability->get_description(),
        'category' => method_exists($ability, 'get_category') ? $ability->get_category() : null,
        'readonly' => !empty($meta['annotations']['readonly']),
        'destructive' => !empty($meta['annotations']['destructive']),
        'scope' => $scope,
        'allowed' => AI_Bridge_Auth::has_scope($scope),
    ];
}

function ai_bridge_ability_list($args)
{
    $category = (string) ($args['category'] ?? '');
    $search = (string) ($args['search'] ?? '');

    $out = [];
    foreach (wp_get_abilities() as $ability) {
        if (strpos($ability->get_name(), AI_BRIDGE_ABILITY_PREFIX) === 0) {
            continue;
        }
        $row = ai_bridge_ability_summary($ability);
        if ($category !== '' && $row['category'] !== $category) {
            continue;
        }
        if ($search !== '' && stripos($row['name'] . ' ' . $row['label'] . ' ' . $row['description'], $search) === false) {
            continue;
        }
        $out[] = $row;
    }
    return ['abilities' => $out];
}

/**
 * @return WP_Ability|WP_Error
 */
function ai_bridge_find_ability($name)
{
    $ability = wp_get_ability((string) $name);
    return $ability ?: new WP_Error('ability_not_found', 'No ability with this name. ability_list shows the registered ones.');
}

function ai_bridge_ability_get($args)
{
    $ability = ai_bridge_find_ability($args['name']);
    if (is_wp_error($ability)) {
        return $ability;
    }
    return ai_bridge_ability_summary($ability) + [
        'input_schema' => $ability->get_input_schema() ?: null,
        'output_schema' => $ability->get_output_schema() ?: null,
        'meta' => $ability->get_meta(),
    ];
}

function ai_bridge_ability_run($args)
{
    if (strpos((string) $args['name'], AI_BRIDGE_ABILITY_PREFIX) === 0) {
        // These run with full access for the signed-in administrator, so a token must call the tool itself.
        return new WP_Error('own_ability', 'Call the AI Bridge tool directly instead, for example ' . str_replace('-', '_', substr((string) $args['name'], strlen(AI_BRIDGE_ABILITY_PREFIX))) . '.');
    }
    $ability = ai_bridge_find_ability($args['name']);
    if (is_wp_error($ability)) {
        return $ability;
    }
    $scope = ai_bridge_ability_scope($ability->get_name(), (array) $ability->get_meta());
    if (!AI_Bridge_Auth::has_scope($scope)) {
        return new WP_Error('ability_scope', sprintf('This connection cannot run %s: it needs the "%s" scope.', $ability->get_name(), $scope));
    }
    // execute() checks the ability's own permission callback for the token's user and validates the input.
    return $ability->execute($args['input'] ?? null);
}

function ai_bridge_shares_abilities()
{
    return get_option('ai_bridge_share_abilities') === '1' && AI_Bridge_Auth::is_enabled();
}

function ai_bridge_register_ability_category()
{
    if (ai_bridge_shares_abilities()) {
        wp_register_ability_category('ai-bridge', [
            'label' => 'AI Bridge',
            'description' => 'Files, database, PHP, WP-CLI, content, cache and page checks from the AI Bridge plugin.',
        ]);
    }
}

/**
 * Offers every AI Bridge tool as an ability, so MCP servers built on the Abilities API, such as the
 * WordPress MCP Adapter, can call them. Off unless an administrator turns it on.
 */
function ai_bridge_register_tool_abilities()
{
    if (!ai_bridge_shares_abilities()) {
        return;
    }
    foreach (AI_Bridge_Tools::all() as $tool) {
        if (strpos($tool['name'], 'ability_') === 0) {
            continue;
        }
        if (method_exists('AI_Bridge_Auth', 'is_tool_disabled') && AI_Bridge_Auth::is_tool_disabled($tool['name'])) {
            continue;
        }
        $schema = AI_Bridge_Tools::schema($tool);
        $schema['default'] = [];
        $name = $tool['name'];
        wp_register_ability(AI_BRIDGE_ABILITY_PREFIX . str_replace('_', '-', $name), [
            'label' => ucfirst(str_replace('_', ' ', $name)),
            'description' => $tool['description'],
            'category' => 'ai-bridge',
            'input_schema' => $schema,
            'execute_callback' => static function ($input = null) use ($name) {
                return ai_bridge_run_tool_as_ability($name, (array) $input);
            },
            'permission_callback' => static function () {
                return AI_Bridge_Auth::is_enabled() && AI_Bridge_Auth::user_is_allowed(get_current_user_id());
            },
            'meta' => [
                'annotations' => ['readonly' => $tool['read_only'], 'destructive' => (bool) $tool['destructive'], 'idempotent' => false],
                'show_in_rest' => false,
                'mcp' => ['public' => true],
            ],
        ]);
    }
}

/**
 * Only administrators pass the permission check, and they can already do anything on the site,
 * so the call runs with full scope and is logged like an MCP call.
 */
function ai_bridge_run_tool_as_ability($name, array $input)
{
    $tool = AI_Bridge_Tools::get($name);
    if ($tool === null) {
        return new WP_Error('unknown_tool', 'Unknown tool: ' . $name);
    }
    if (method_exists('AI_Bridge_Auth', 'is_tool_disabled') && AI_Bridge_Auth::is_tool_disabled($name)) {
        return new WP_Error('tool_disabled', sprintf('The %s tool is disabled on this site.', $name));
    }
    $user = wp_get_current_user();
    $context = ['token_id' => 'abilities', 'label' => 'Abilities API: ' . $user->user_login, 'scope' => 'full', 'user_id' => (int) $user->ID];

    return AI_Bridge_Auth::run_as($context, static function () use ($tool, $name, $input) {
        $log_id = AI_Bridge_Logger::start($name, $input);
        $started = microtime(true);
        try {
            $outcome = call_user_func($tool['callback'], $input);
        } catch (Throwable $e) {
            $outcome = new WP_Error('tool_exception', get_class($e) . ': ' . $e->getMessage());
        }
        $duration = (int) round((microtime(true) - $started) * 1000);
        if (is_wp_error($outcome)) {
            AI_Bridge_Logger::finish($log_id, 'error', $outcome->get_error_message(), $duration);
            return $outcome;
        }
        $failed = ($name === 'php_execute' && is_array($outcome) && ($outcome['success'] ?? true) === false)
            || ($name === 'wp_cli' && is_array($outcome) && (!empty($outcome['timed_out']) || ($outcome['exit_code'] ?? -1) !== 0));
        $failure_message = $failed ? (string) ($outcome['exception']['message'] ?? ($outcome['timed_out'] ?? false ? 'WP-CLI timed out.' : ($outcome['stderr'] ?? 'Execution failed.'))) : '';
        AI_Bridge_Logger::finish($log_id, $failed ? 'error' : 'ok', $failure_message, $duration);
        return $outcome;
    });
}
