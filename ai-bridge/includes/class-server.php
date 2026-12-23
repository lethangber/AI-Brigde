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
    const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
    const DEFAULT_MAX_RESPONSE_BYTES = 2097152;
    const DEFAULT_MAX_BATCH_SIZE = 16;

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

        $protocol_header = trim((string) $request->get_header('mcp_protocol_version'));
        $resolved_protocol = self::resolve_protocol_version($protocol_header);
        if ($resolved_protocol === null) {
            return self::respond(self::error(null, -32600, 'Unsupported MCP-Protocol-Version: ' . $protocol_header), 400);
        }

        $body = json_decode($request->get_body(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return self::respond(self::error(null, -32700, 'Parse error'), 400);
        }
        if (!is_array($body) || $body === []) {
            return self::respond(self::error(null, -32600, 'Invalid Request'), 400);
        }

        // Check before dispatch: an oversized batch must never perform a partial set of writes.
        $is_batch = array_key_exists(0, $body);
        if ($is_batch) {
            $limit = max(1, (int) apply_filters('ai_bridge_max_batch_size', self::DEFAULT_MAX_BATCH_SIZE));
            if (count($body) > $limit) {
                return self::respond(self::error(null, -32600, "Send at most {$limit} messages per batch."), 413);
            }
            $is_batch = array_keys($body) === range(0, count($body) - 1);
        }
        $responses = [];
        foreach ($is_batch ? $body : [$body] as $message) {
            $response = self::dispatch($message);
            if ($response !== null) {
                $responses[] = $response;
            }
        }

        $headers = ['Cache-Control' => 'no-store'];
        if ($resolved_protocol !== '') {
            $headers['MCP-Protocol-Version'] = $resolved_protocol;
        }

        if (!$responses) {
            // Notifications only: 202 with an empty body. Self-removing filter avoids leaking across internal requests.
            $empty_body = static function ($served) use (&$empty_body) {
                remove_filter('rest_pre_serve_request', $empty_body);
                return true;
            };
            add_filter('rest_pre_serve_request', $empty_body);
            return new WP_REST_Response(null, 202, $headers);
        }
        return self::respond($is_batch ? $responses : $responses[0], 200, $headers);
    }

    /**
     * Accepts all known protocol versions and negotiates newer YYYY-MM-DD client versions back to
     * our latest supported version instead of breaking upgraded clients with HTTP 400.
     *
     * @return string|null Resolved version ('' when omitted), or null when unsupported/malformed.
     */
    private static function resolve_protocol_version($header)
    {
        if ($header === '') {
            return '';
        }
        if (in_array($header, self::PROTOCOL_VERSIONS, true)) {
            return $header;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $header) && strcmp($header, self::PROTOCOL_VERSIONS[0]) > 0) {
            return self::PROTOCOL_VERSIONS[0];
        }
        return null;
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
                'Start with site_info. Prefer the dedicated tools (post_*, term_*, media_*, file_*, debug_log_read, rewrite_flush); use php_execute when none fits.',
                'Before designing/restyling pages or authoring Gutenberg block content, call skill_get with name "design" or "gutenberg".',
                'site_info.integrations names the SEO plugin, page builder, shop, cache and translation plugins. Change settings where those plugins keep them; for SEO fields, pass the listed post_meta keys to post_save.',
                'Abilities that plugins register with the WordPress Abilities API (for example rank-math/... or woocommerce/...) run through ability_list, ability_get and ability_run.',
                'After changing a page built with Elementor, call elementor_flush_css for it. After any visible change, call cache_clear, then page_check on the URL to confirm what visitors get.',
                'File tools back up every file they change or delete; backup_list and backup_restore undo those changes. PHP writes probe the home page and MCP route and automatically roll back on regression.',
                'Database writes are not backed up automatically, so call db_export on the affected tables first.',
                'Editing PHP that runs on every request can still break non-probed routes. Keep such edits small and check the site after each one.',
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
        if (method_exists('AI_Bridge_Auth', 'is_tool_disabled') && AI_Bridge_Auth::is_tool_disabled($name)) {
            return self::result($id, self::tool_failure(sprintf('The %s tool is disabled on this site.', $name)));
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
            AI_Bridge_Logger::finish($log_id, 'error', $outcome->get_error_message(), $duration, $name);
            return self::result($id, self::tool_failure($outcome->get_error_message()));
        }

        $failed = ($name === 'php_execute' && is_array($outcome) && ($outcome['success'] ?? true) === false)
            || ($name === 'wp_cli' && is_array($outcome) && (!empty($outcome['timed_out']) || ($outcome['exit_code'] ?? -1) !== 0));
        AI_Bridge_Logger::finish($log_id, $failed ? 'error' : 'ok', '', $duration, $name);
        $json_flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE;
        $text = (string) wp_json_encode($outcome, $json_flags);
        $max_bytes = (int) apply_filters('ai_bridge_max_response_bytes', self::DEFAULT_MAX_RESPONSE_BYTES);
        if ($max_bytes > 0 && strlen($text) > $max_bytes) {
            $preview_len = max(0, min($max_bytes - 512, 32768));
            $preview = $preview_len > 0
                ? (function_exists('mb_strcut') ? mb_strcut($text, 0, $preview_len, 'UTF-8') : substr($text, 0, $preview_len))
                : '';
            $text = (string) wp_json_encode([
                'truncated' => true,
                'original_bytes' => strlen($text),
                'max_bytes' => $max_bytes,
                'note' => 'Tool output exceeded the response size limit. Narrow the query, use offset/limit, or filter the result.',
                'preview' => $preview,
            ], $json_flags);
        }
        return self::result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $failed]);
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

    private static function respond($payload, $status = 200, array $headers = ['Cache-Control' => 'no-store'])
    {
        return new WP_REST_Response($payload, $status, $headers);
    }
}
