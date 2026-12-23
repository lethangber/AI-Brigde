<?php
// A small $wpdb on in-memory SQLite, so unit tests run the plugin's real SQL without a MySQL server.
// It covers only the wpdb methods AI Bridge uses.
define('ARRAY_A', 'ARRAY_A');

class AI_Bridge_Test_WPDB
{
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $last_error = '';
    private $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $this->pdo->sqliteCreateFunction('GREATEST', 'max', -1);
    }

    public function get_charset_collate() { return ''; }

    public function esc_like($text)
    {
        return addcslashes((string) $text, '_%\\');
    }

    public function prepare($sql, ...$args)
    {
        $pdo = $this->pdo;
        $i = 0;
        return preg_replace_callback('/%[sd]/', static function ($m) use (&$i, $args, $pdo) {
            $value = $args[$i++];
            return $m[0] === '%d' ? (string) (int) $value : $pdo->quote((string) $value);
        }, $sql);
    }

    // MySQL DDL from dbDelta, reduced to what SQLite understands.
    public function create($sql)
    {
        $lines = [];
        foreach (preg_split('/\R/', $sql) as $line) {
            $line = trim($line);
            if (preg_match('/^KEY /', $line)) {
                continue;
            }
            $line = preg_replace('/^UNIQUE KEY \w+ /', 'UNIQUE ', $line);
            $line = preg_replace('/\b(bigint|int)\(\d+\) unsigned\b/', 'INTEGER', $line);
            $lines[] = str_replace('AUTO_INCREMENT', '', $line);
        }
        $sql = preg_replace('/,\s*\)/', "\n)", implode("\n", $lines));
        if (!$this->run($sql)) {
            throw new RuntimeException('DDL failed: ' . $this->last_error . "\n" . $sql);
        }
    }

    public function query($sql) { $statement = $this->run($sql); return $statement ? $statement->rowCount() : false; }
    public function get_results($sql, $output = null) { $statement = $this->run($sql); return $statement ? $statement->fetchAll(PDO::FETCH_ASSOC) : []; }
    public function get_row($sql, $output = null) { $rows = $this->get_results($sql); return $rows[0] ?? null; }
    public function get_var($sql) { $row = $this->get_row($sql); return $row ? reset($row) : null; }
    public function get_col($sql) { $statement = $this->run($sql); return $statement ? $statement->fetchAll(PDO::FETCH_COLUMN) : []; }

    public function insert($table, array $data)
    {
        $columns = implode(', ', array_keys($data));
        $values = implode(', ', array_map([$this->pdo, 'quote'], array_map('strval', $data)));
        $ok = $this->query("INSERT INTO {$table} ({$columns}) VALUES ({$values})");
        $this->insert_id = (int) $this->pdo->lastInsertId();
        return $ok;
    }

    public function update($table, array $data, array $where)
    {
        $set = implode(', ', array_map(function ($k, $v) { return $k . ' = ' . $this->pdo->quote((string) $v); }, array_keys($data), $data));
        return $this->query("UPDATE {$table} SET {$set} WHERE " . $this->where($where));
    }

    public function delete($table, array $where)
    {
        return $this->query("DELETE FROM {$table} WHERE " . $this->where($where));
    }

    private function where(array $where)
    {
        return implode(' AND ', array_map(function ($k, $v) { return $k . ' = ' . $this->pdo->quote((string) $v); }, array_keys($where), $where));
    }

    private function run($sql)
    {
        $statement = $this->pdo->query($sql);
        $this->last_error = $statement ? '' : implode(' ', $this->pdo->errorInfo());
        return $statement;
    }
}

$GLOBALS['wpdb'] = new AI_Bridge_Test_WPDB();
function dbDelta($sql) { $GLOBALS['wpdb']->create($sql); }
function wp_json_encode($data, $flags = 0) { return json_encode($data, $flags); }
if (!function_exists('get_option')) {
    function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
    function add_option($key, $value, $unused = '', $autoload = null) {
        return !isset($GLOBALS['options'][$key]) && update_option($key, $value, $autoload);
    }
    function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; return true; }
    function delete_option($key) { unset($GLOBALS['options'][$key]); return true; }
}
