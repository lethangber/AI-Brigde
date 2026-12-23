<?php
// db_export regression tests with a scripted wpdb and a failing filesystem stream.
define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
define('ARRAY_N', 'ARRAY_N');

class WP_Error {
    public $code;
    public $message;
    public function __construct($code, $message) { $this->code = $code; $this->message = $message; }
}
class AI_Bridge_Backup {
    public static $dir;
    public static function dir() { return self::$dir; }
}
function add_action($hook, $callback) {}
function is_wp_error($item) { return $item instanceof WP_Error; }
function wp_normalize_path($path) { return str_replace('\\', '/', $path); }
function check($ok, $label) {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . PHP_EOL;
}

class ExportTestDB {
    public $last_error = '';
    public $suppressed = false;
    public $fail = '';
    public $queries = [];
    public $metadata_reads = 0;
    public $selected = [];

    public function suppress_errors($flag) {
        $old = $this->suppressed;
        $this->suppressed = $flag;
        return $old;
    }
    public function prepare($sql, ...$args) {
        if (substr_count($sql, '%s') !== count($args)) {
            throw new RuntimeException('Bad metadata placeholders.');
        }
        $this->selected = $args;
        return $sql;
    }
    public function query($sql) {
        $this->queries[] = $sql;
        return $sql === $this->fail ? false : 0;
    }
    public function get_row($sql, $format) {
        return ['table', str_replace('SHOW CREATE TABLE ', 'CREATE TABLE ', $sql) . ' (id BIGINT, value BLOB)'];
    }
    public function get_results($sql, $format) {
        if (strpos($sql, 'information_schema.TABLES') !== false) {
            $this->metadata_reads++;
            return [
                ['TABLE_NAME' => 'wp_one', 'ENGINE' => 'InnoDB'],
                ['TABLE_NAME' => 'wp_two', 'ENGINE' => 'MyISAM'],
                ['TABLE_NAME' => 'wp_view', 'ENGINE' => null],
            ];
        }
        if (strpos($sql, 'SHOW COLUMNS ') === 0) {
            if ($this->fail === 'columns') {
                $this->last_error = 'Column lookup failed.';
                return [];
            }
            return [
                ['Field' => 'id', 'Type' => 'bigint unsigned', 'Key' => strpos($sql, 'wp_one') !== false ? 'PRI' : ''],
                ['Field' => 'value', 'Type' => 'blob'],
            ];
        }
        if ($this->fail === 'rows') {
            throw new RuntimeException('Read failed.');
        }
        if ($sql === 'SELECT * FROM `wp_one` ORDER BY `id` ASC LIMIT 500') {
            $rows = [];
            for ($n = 1; $n < 500; ++$n) {
                $rows[] = ['id' => (string) $n, 'value' => null];
            }
            $rows[] = ['id' => '18446744073709551614', 'value' => "\0\xff"];
            return $rows;
        }
        if ($sql === 'SELECT * FROM `wp_one` WHERE `id` > 18446744073709551614 ORDER BY `id` ASC LIMIT 500') {
            return [['id' => '18446744073709551615', 'value' => '']];
        }
        if ($sql === 'SELECT * FROM `wp_two` LIMIT 500 OFFSET 0') {
            return [['id' => '7', 'value' => null]];
        }
        throw new RuntimeException('Unexpected SQL: ' . $sql);
    }
    public function _real_escape($value) { return addslashes($value); }
    public function remove_placeholder_escape($value) { return $value; }
}

// Simulate a disk filling up without depending on the host OS or filling a real disk.
class ExportFailureStream {
    public $context;
    public static $failure;
    public static $removed;
    public static $bytes;
    public static $renamed;
    public function stream_open($path, $mode, $options, &$opened_path) {
        self::$bytes = 0;
        self::$removed = self::$renamed = false;
        return true;
    }
    public function stream_write($data) {
        $written = self::$failure === 'short' ? min(strlen($data), 3 - self::$bytes) : strlen($data);
        self::$bytes += $written;
        return $written;
    }
    public function stream_flush() { return self::$failure !== 'flush'; }
    public function stream_close() {}
    public function unlink($path) { self::$removed = true; return true; }
    public function url_stat($path, $flags) {
        return ['size' => self::$bytes - (self::$failure === 'size' ? 1 : 0)];
    }
    public function rename($from, $to) { self::$renamed = true; return false; }
}

require dirname(__DIR__) . '/ai-bridge/includes/tools-database.php';
$dir = sys_get_temp_dir() . '/ai-bridge-export-' . bin2hex(random_bytes(6));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Could not create fixture directory.');
}
AI_Bridge_Backup::$dir = $dir;
try {
    $wpdb = new ExportTestDB();
    $result = ai_bridge_db_export(['tables' => ['wp_one', 'wp_two', 'wp_one']]);
    check(!is_wp_error($result) && $result['rows'] === 502 && $result['tables'] === 2, 'Exports distinct tables, including the second BIGINT page and the table without a key');
    check($wpdb->metadata_reads === 1 && $wpdb->selected === ['wp_one', 'wp_two'], 'Checks table names and engines once per export');
    check($wpdb->queries === ['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY', 'ROLLBACK'] && !$wpdb->suppressed, 'Uses one snapshot and restores wpdb settings');
    $sql = file_get_contents($result['file']);
    check(strlen($sql) === $result['bytes'] && substr_count($sql, 'INSERT INTO `wp_one`') === 6 && strpos($sql, '0x00ff') !== false, 'Published file has the expected size, insert batches and binary values');
    check($result['non_innodb_tables'] === ['wp_two'] && !empty($result['warnings']) && strpos($sql, '-- WARNING:') === 0, 'Non-InnoDB warning in both the SQL file and the tool result');
    unlink($result['file']);

    foreach (['missing', 'wp_view'] as $name) {
        $wpdb = new ExportTestDB();
        $result = ai_bridge_db_export(['tables' => [$name]]);
        check(is_wp_error($result) && !$wpdb->queries && !$wpdb->suppressed, 'Rejects unsupported selection before starting a transaction: ' . $name);
    }
    foreach (['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY', 'columns', 'rows', 'ROLLBACK'] as $fail) {
        $wpdb = new ExportTestDB();
        $wpdb->fail = $fail;
        $result = ai_bridge_db_export(['tables' => ['wp_one']]);
        $started = in_array($fail, ['columns', 'rows', 'ROLLBACK'], true);
        check(is_wp_error($result) && !$wpdb->suppressed && !glob($dir . '/*') && in_array('ROLLBACK', $wpdb->queries, true) === $started, 'No partial dump or transaction fallback on failure: ' . $fail);
    }

    stream_wrapper_register('aibexport', ExportFailureStream::class);
    AI_Bridge_Backup::$dir = 'aibexport://scratch';
    foreach (['short', 'flush', 'size', 'rename'] as $failure) {
        $wpdb = new ExportTestDB();
        ExportFailureStream::$failure = $failure;
        $result = ai_bridge_db_export(['tables' => ['wp_one']]);
        check(is_wp_error($result) && ExportFailureStream::$removed && ExportFailureStream::$renamed === ($failure === 'rename')
            && !$wpdb->suppressed && end($wpdb->queries) === 'ROLLBACK', 'Refuses to publish incomplete output and removes temporary file: ' . $failure);
    }
    stream_wrapper_unregister('aibexport');
} finally {
    foreach (glob($dir . '/db-*') ?: [] as $path) {
        unlink($path);
    }
    rmdir($dir);
}
