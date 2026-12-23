<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Audit log of every tool call.
 *
 * A row is written before the tool runs, so a call that kills PHP stays visible with the status "running".
 * A connection with full scope can alter this table, so treat the log as a record, not as tamper-proof evidence.
 */
class AI_Bridge_Logger
{
    const RETENTION_DAYS = 30;
    const MAX_ARG_LENGTH = 2000;

    public static function table()
    {
        global $wpdb;
        return $wpdb->prefix . 'ai_bridge_log';
    }

    public static function install()
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            connection varchar(191) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            ip varchar(45) NOT NULL DEFAULT '',
            tool varchar(64) NOT NULL DEFAULT '',
            arguments longtext NULL,
            status varchar(16) NOT NULL DEFAULT 'running',
            message text NULL,
            duration_ms int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY created_at (created_at)
        ) {$charset};");
    }

    private static function cut($text, $bytes)
    {
        $text = (string) $text;
        return function_exists('mb_strcut') ? mb_strcut($text, 0, $bytes, 'UTF-8') : substr($text, 0, $bytes);
    }

    private static function ip()
    {
        if (class_exists('AI_Bridge_Auth') && method_exists('AI_Bridge_Auth', 'client_ip')) {
            return AI_Bridge_Auth::client_ip();
        }
        return isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : '';
    }

    /**
     * @return int Row id, or 0 when the row could not be written.
     */
    public static function start($tool, array $arguments)
    {
        global $wpdb;
        $context = AI_Bridge_Auth::context();
        $wpdb->insert(self::table(), [
            'created_at' => gmdate('Y-m-d H:i:s'),
            'connection' => $context ? self::cut((string) $context['label'], 191) : '',
            'user_id' => $context ? (int) $context['user_id'] : 0,
            'ip' => self::ip(),
            'tool' => self::cut((string) $tool, 64),
            'arguments' => wp_json_encode(self::summarize($arguments, (string) $tool)),
            'status' => 'running',
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function finish($id, $status, $message, $duration_ms, $tool = '')
    {
        global $wpdb;
        if ($id > 0) {
            // Exception messages, SQL errors and command output can repeat credentials.
            if ($status === 'error' && in_array($tool, ['php_execute', 'wp_cli', 'db_query', 'db_execute'], true)) {
                $message = 'Execution failed. See the tool response for details.';
            }
            $wpdb->update(
                self::table(),
                ['status' => $status, 'message' => self::cut($message, 2000), 'duration_ms' => (int) $duration_ms],
                ['id' => $id],
            );
        }
    }

    public static function log_event($tool, $status, $message, array $arguments = [])
    {
        global $wpdb;
        $context = AI_Bridge_Auth::context();
        $wpdb->insert(self::table(), [
            'created_at' => gmdate('Y-m-d H:i:s'),
            'connection' => $context ? self::cut((string) $context['label'], 191) : 'anonymous',
            'user_id' => $context ? (int) $context['user_id'] : 0,
            'ip' => self::ip(),
            'tool' => self::cut((string) $tool, 64),
            'arguments' => wp_json_encode(self::summarize($arguments, (string) $tool)),
            'status' => substr((string) $status, 0, 16),
            'message' => self::cut($message, 2000),
            'duration_ms' => 0,
        ]);
        return (int) $wpdb->insert_id;
    }

    private static function build_where(array $filters, array &$params)
    {
        $clauses = [];
        if (!empty($filters['tool'])) {
            $clauses[] = 'tool = %s';
            $params[] = (string) $filters['tool'];
        }
        if (!empty($filters['status'])) {
            $clauses[] = 'status = %s';
            $params[] = (string) $filters['status'];
        }
        if (!empty($filters['connection'])) {
            $clauses[] = 'connection LIKE %s';
            $params[] = '%' . $GLOBALS['wpdb']->esc_like((string) $filters['connection']) . '%';
        }
        return $clauses ? ' WHERE ' . implode(' AND ', $clauses) : '';
    }

    public static function recent($limit = 100, $offset = 0, array $filters = [])
    {
        global $wpdb;
        $table = self::table();
        $params = [];
        $where = self::build_where($filters, $params);
        $params[] = max(1, (int) $limit);
        $params[] = max(0, (int) $offset);
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table}{$where} ORDER BY id DESC LIMIT %d OFFSET %d", ...$params));
    }

    public static function count_filtered(array $filters = [])
    {
        global $wpdb;
        $table = self::table();
        $params = [];
        $where = self::build_where($filters, $params);
        $sql = "SELECT COUNT(*) FROM {$table}{$where}";
        return (int) ($params ? $wpdb->get_var($wpdb->prepare($sql, ...$params)) : $wpdb->get_var($sql));
    }

    public static function distinct_tools()
    {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_col("SELECT DISTINCT tool FROM {$table} ORDER BY tool ASC") ?: [];
    }

    public static function clear()
    {
        global $wpdb;
        $table = self::table();
        return $wpdb->query("DELETE FROM {$table}") !== false;
    }

    /**
     * @return array{calls: int, errors: int, last: string|null} Counts for the last 24 hours, and the time of the latest call in UTC.
     */
    public static function stats()
    {
        global $wpdb;
        $table = self::table();
        $since = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
        $row = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS calls, SUM(status = 'error') AS errors FROM {$table} WHERE created_at >= %s", $since), ARRAY_A);
        return [
            'calls' => (int) ($row['calls'] ?? 0),
            'errors' => (int) ($row['errors'] ?? 0),
            'last' => $wpdb->get_var("SELECT MAX(created_at) FROM {$table}") ?: null,
        ];
    }

    public static function prune()
    {
        global $wpdb;
        $table = self::table();
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE created_at < %s", $cutoff));
    }

    public static function summarize(array $arguments, $tool = '')
    {
        if ($tool === 'option_set' && isset($arguments['name']) && preg_match('/pass|secret|token|key|auth|salt|nonce|cred|private/i', (string) $arguments['name'])) {
            $arguments['value'] = '[redacted]';
        }
        if ($tool === 'file_edit' && isset($arguments['path']) && class_exists('AI_Bridge_Paths') && AI_Bridge_Paths::is_secret((string) $arguments['path'])) {
            if (array_key_exists('old_text', $arguments)) {
                $arguments['old_text'] = '[redacted]';
            }
            if (array_key_exists('new_text', $arguments)) {
                $arguments['new_text'] = '[redacted]';
            }
        }
        if ($tool === 'wp_cli' && isset($arguments['args']) && is_array($arguments['args'])) {
            $arguments['args'] = self::redact_cli_args($arguments['args']);
        }
        foreach ($arguments as $key => $value) {
            if (is_string($key) && preg_match('/pass|secret|token|api_?key|authorization|cookie|^code$|^content(_base64)?$|^sql$/i', $key)) {
                $arguments[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $arguments[$key] = self::summarize($value);
            } elseif (is_string($value) && strlen($value) > self::MAX_ARG_LENGTH) {
                $arguments[$key] = self::cut($value, self::MAX_ARG_LENGTH) . '... [' . strlen($value) . ' bytes]';
            }
        }
        return $arguments;
    }

    private static function redact_cli_args(array $args)
    {
        $out = [];
        $redact_next = false;
        $is_option_update = isset($args[0], $args[1]) && strtolower((string) $args[0]) === 'option' && in_array(strtolower((string) $args[1]), ['update', 'add'], true);
        foreach ($args as $idx => $arg) {
            $str = (string) $arg;
            if ($redact_next) {
                $out[] = '[redacted]';
                $redact_next = false;
                continue;
            }
            if ($is_option_update && $idx === 3 && isset($args[2]) && preg_match('/pass|secret|token|key|auth|salt|nonce|cred|private/i', (string) $args[2])) {
                $out[] = '[redacted]';
                continue;
            }
            if (preg_match('/^(--[^=]*(?:pass|secret|token|key|auth)[^=]*)=.+$/i', $str, $m)) {
                $out[] = $m[1] . '=[redacted]';
                continue;
            }
            if (preg_match('/^--[^=]*(?:pass|secret|token|key|auth)[^=]*$/i', $str)) {
                $out[] = $str;
                $redact_next = true;
                continue;
            }
            $out[] = strlen($str) > self::MAX_ARG_LENGTH ? self::cut($str, self::MAX_ARG_LENGTH) . '... [' . strlen($str) . ' bytes]' : $str;
        }
        return $out;
    }
}
