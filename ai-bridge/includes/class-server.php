<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * MCP over Streamable HTTP, with plain JSON responses and no sessions.
 */
class AI_Bridge_Server
{
    const NAMESPACE = 'ai-bridge/v1';
    const ROUTE = '/mcp';
    const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public static function url()
    {
        return rest_url(self::NAMESPACE . self::ROUTE);
    }

    public static function register_routes()
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            'methods' => 'GET, POST, DELETE',
            'callback' => [self::class, 'handle'],
            'permission_callback' => [AI_Bridge_Auth::class, 'authenticate'],
        ]);
    }

    public static function handle(WP_REST_Request $request)
    {
        if ($request->get_method() !== 'POST') {
            // This server opens no SSE stream and keeps no session to delete.
            return new WP_REST_Response(null, 405, ['Allow' => 'POST', 'Cache-Control' => 'no-store']);
        }

        $body = json_decode($request->get_body(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return self::respond(self::error(null, -32700, 'Parse error'), 400);
        }
        if (!is_array($body) || $body === []) {
            return self::respond(self::error(null, -32600, 'Invalid Request'), 400);
        }

        $is_batch = array_keys($body) === range(0, count($body) - 1);
        $responses = [];
        foreach ($is_batch ? $body : [$body] as $message) {
            $response = self::dispatch($message);
            if ($response !== null) {
                $responses[] = $response;
            }
        }

        if (!$responses) {
            // Notifications only: 202 with an empty body.
            add_filter('rest_pre_serve_request', '__return_true');
            return new WP_REST_Response(null, 202);
        }
        return self::respond($is_batch ? $responses : $responses[0]);
    }

    /**
     * @return array|null JSON-RPC response, or null for a notification.
     */
    private static function dispatch($message)
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? '') !== '2.0' || !is_string($message['method'] ?? null)) {
            return self::error($message['id'] ?? null, -32600, 'Invalid Request');
        }
        if (!array_key_exists('id', $message)) {
            return null;
        }

        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        switch ($message['method']) {
            case 'initialize':
                return self::result($id, self::initialize($params));
            case 'ping':
                return self::result($id, new stdClass());
            case 'tools/list':
                return self::result($id, ['tools' => AI_Bridge_Tools::describe_for_connection()]);
            case 'tools/call':
                return self::call_tool($id, $params);
            default:
                return self::error($id, -32601, 'Method not found: ' . $message['method']);
        }
    }

    private static function initialize(array $params)
    {
        $requested = (string) ($params['protocolVersion'] ?? '');
        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'ai-bridge', 'title' => 'AI Bridge', 'version' => AI_BRIDGE_VERSION],
            'instructions' => implode("\n", [
                'You are connected to a live WordPress site: ' . home_url() . '.',
                'Start with site_info. Prefer the dedicated tools; use php_execute when none fits.',
                'site_info.integrations names the SEO plugin, page builder, shop, cache and translation plugins. Change settings where those plugins keep them; for SEO fields, pass the listed post_meta keys to post_save.',
                'Abilities that plugins register with the WordPress Abilities API (for example rank-math/... or woocommerce/...) run through ability_list, ability_get and ability_run.',
                'After changing a page built with Elementor, call elementor_flush_css for it. After any visible change, call cache_clear, then page_check on the URL to confirm what visitors get.',
                'File tools back up every file they change or delete; backup_list and backup_restore undo those changes.',
                'Database writes are not backed up automatically, so call db_export on the affected tables first.',
                'Editing PHP that runs on every request can take the whole site down, including this connection. Keep such edits small and check the site after each one.',
            ]),
        ];
    }

    private static function call_tool($id, array $params)
    {
        $name = (string) ($params['name'] ?? '');
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        $tool = AI_Bridge_Tools::get($name);
        if ($tool === null) {
            return self::error($id, -32602, 'Unknown tool: ' . $name);
        }
        if (!AI_Bridge_Auth::has_scope($tool['scope'])) {
            return self::result($id, self::tool_failure(sprintf('This connection cannot call %s: it needs the "%s" scope.', $name, $tool['scope'])));
        }

        $valid = rest_validate_value_from_schema($arguments, AI_Bridge_Tools::schema($tool), 'arguments');
        if (is_wp_error($valid)) {
            return self::result($id, self::tool_failure($valid->get_error_message()));
        }

        $log_id = AI_Bridge_Logger::start($name, $arguments);
        $started = microtime(true);
        try {
            $outcome = call_user_func($tool['callback'], $arguments);
        } catch (Throwable $e) {
            $outcome = new WP_Error('tool_exception', get_class($e) . ': ' . $e->getMessage());
        }
        $duration = (int) round((microtime(true) - $started) * 1000);

        if (is_wp_error($outcome)) {
            AI_Bridge_Logger::finish($log_id, 'error', $outcome->get_error_message(), $duration);
            return self::result($id, self::tool_failure($outcome->get_error_message()));
        }

        $failed = ($name === 'php_execute' && is_array($outcome) && ($outcome['success'] ?? true) === false)
            || ($name === 'wp_cli' && is_array($outcome) && (!empty($outcome['timed_out']) || ($outcome['exit_code'] ?? -1) !== 0));
        $failure_message = $failed ? (string) ($outcome['exception']['message'] ?? ($outcome['timed_out'] ?? false ? 'WP-CLI timed out.' : ($outcome['stderr'] ?? 'Execution failed.'))) : '';
        AI_Bridge_Logger::finish($log_id, $failed ? 'error' : 'ok', $failure_message, $duration);
        $text = wp_json_encode($outcome, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return self::result($id, ['content' => [['type' => 'text', 'text' => (string) $text]], 'isError' => $failed]);
    }

    private static function tool_failure($message)
    {
        return ['content' => [['type' => 'text', 'text' => (string) $message]], 'isError' => true];
    }

    private static function result($id, $result)
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private static function error($id, $code, $message)
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private static function respond($payload, $status = 200)
    {
        return new WP_REST_Response($payload, $status, ['Cache-Control' => 'no-store']);
    }
}
