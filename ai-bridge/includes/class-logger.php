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

    /**
     * @return int Row id, or 0 when the row could not be written.
     */
    public static function start($tool, array $arguments)
    {
        global $wpdb;
        $context = AI_Bridge_Auth::context();
        $wpdb->insert(self::table(), [
            'created_at' => gmdate('Y-m-d H:i:s'),
            'connection' => $context ? (string) $context['label'] : '',
            'user_id' => $context ? (int) $context['user_id'] : 0,
            'ip' => isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : '',
            'tool' => $tool,
            'arguments' => wp_json_encode(self::summarize($arguments)),
            'status' => 'running',
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function finish($id, $status, $message, $duration_ms)
    {
        global $wpdb;
        if ($id > 0) {
            $wpdb->update(
                self::table(),
                ['status' => $status, 'message' => substr((string) $message, 0, 2000), 'duration_ms' => (int) $duration_ms],
                ['id' => $id],
            );
        }
    }

    public static function recent($limit = 100)
    {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit));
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

    private static function summarize(array $arguments)
    {
        foreach ($arguments as $key => $value) {
            if (is_string($key) && preg_match('/pass|secret|token|api_?key|authorization|cookie|^code$|^content$|^sql$/i', $key)) {
                $arguments[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $arguments[$key] = self::summarize($value);
            } elseif (is_string($value) && strlen($value) > self::MAX_ARG_LENGTH) {
                $arguments[$key] = substr($value, 0, self::MAX_ARG_LENGTH) . '... [' . strlen($value) . ' bytes]';
            }
        }
        return $arguments;
    }
}
