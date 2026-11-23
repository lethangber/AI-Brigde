<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Registry of MCP tools. Other plugins can add theirs on the ai_bridge_register_tools action.
 */
class AI_Bridge_Tools
{
    /** @var array<string, array> */
    private static $tools = [];
    private static $loaded = false;

    /**
     * @param string   $name        Tool name.
     * @param string   $scope       Lowest scope that may call it: read, content or full.
     * @param string   $description What the agent is told about the tool.
     * @param array    $properties  JSON Schema properties of the arguments.
     * @param array    $required    Required argument names.
     * @param callable $callback    Receives the arguments; returns data or a WP_Error.
     * @param bool     $destructive Whether the tool can destroy data.
     * @param bool     $read_only   Whether it changes nothing. Defaults to true for read-scope tools only.
     */
    public static function add($name, $scope, $description, array $properties, array $required, callable $callback, $destructive = false, $read_only = null)
    {
        $read_only = $read_only === null ? $scope === 'read' : (bool) $read_only;
        self::$tools[$name] = compact('name', 'scope', 'description', 'properties', 'required', 'callback', 'destructive', 'read_only');
    }

    public static function all()
    {
        if (!self::$loaded) {
            self::$loaded = true;
            do_action('ai_bridge_register_tools');
        }
        return self::$tools;
    }

    public static function get($name)
    {
        $tools = self::all();
        return $tools[$name] ?? null;
    }

    public static function schema(array $tool)
    {
        $schema = ['type' => 'object', 'properties' => $tool['properties']];
        if ($tool['required']) {
            $schema['required'] = $tool['required'];
        }
        return $schema;
    }

    /**
     * The tools the current connection may call, in MCP's tools/list format.
     */
    public static function describe_for_connection()
    {
        $out = [];
        foreach (self::all() as $tool) {
            if (!AI_Bridge_Auth::has_scope($tool['scope'])) {
                continue;
            }
            $schema = self::schema($tool);
            // An empty PHP array would encode as [], but MCP requires a JSON object here.
            $schema['properties'] = (object) $schema['properties'];
            $out[] = [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'inputSchema' => $schema,
                'annotations' => [
                    'readOnlyHint' => $tool['read_only'],
                    'destructiveHint' => (bool) $tool['destructive'],
                ],
            ];
        }
        return $out;
    }
}
