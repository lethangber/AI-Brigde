<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('ai_bridge_register_tools', 'ai_bridge_register_database_tools');

function ai_bridge_register_database_tools()
{
    AI_Bridge_Tools::add('db_tables', 'read', 'List database tables with engine, row estimate and size.', [], [], 'ai_bridge_db_tables');

    AI_Bridge_Tools::add('db_describe', 'read', 'Show the columns, indexes and CREATE statement of a table.', [
        'table' => ['type' => 'string'],
    ], ['table'], 'ai_bridge_db_describe');

    AI_Bridge_Tools::add('db_query', 'full', 'Run one read-only SQL statement (SELECT, SHOW, DESCRIBE, EXPLAIN) inside a read-only transaction. Use the table prefix from site_info.', [
        'sql' => ['type' => 'string', 'minLength' => 1],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5000, 'description' => 'Most rows to return. Default 200.'],
    ], ['sql'], 'ai_bridge_db_query', false, true);

    AI_Bridge_Tools::add('db_execute', 'full', 'Run one SQL statement that changes data or schema. Not backed up: call db_export first. DROP, TRUNCATE, and DELETE or UPDATE without WHERE need allow_destructive=true.', [
        'sql' => ['type' => 'string', 'minLength' => 1],
        'allow_destructive' => ['type' => 'boolean'],
    ], ['sql'], 'ai_bridge_db_execute', true);

    AI_Bridge_Tools::add('db_export', 'full', 'Dump tables to a .sql file in the private backup folder. Returns its path.', [
        'tables' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
    ], ['tables'], 'ai_bridge_db_export');
}

/**
 * The statement with comments and string contents removed, for keyword checks only.
 */
function ai_bridge_sql_skeleton($sql)
{
    // One left-to-right pass: a quote inside a comment, or a comment marker inside a string, must not hide real SQL.
    $skeleton = preg_replace_callback(
        '~\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`]|``)*`|/\*.*?\*/|(?:--\s|\#)[^\n]*~s',
        static function ($match) {
            $first = $match[0][0];
            return $first === '\'' || $first === '"' ? "''" : ($first === '`' ? '``' : ' ');
        },
        $sql,
    );
    return trim((string) $skeleton);
}

/**
 * @return WP_Error|null
 */
function ai_bridge_sql_check_single_statement($sql)
{
    // MySQL runs the contents of these "comments", so stripping them would hide real SQL from the checks below.
    if (preg_match('#/\*M?!#', $sql)) {
        return new WP_Error('sql_refused', 'Executable comments are not allowed.');
    }
    if (strpos(rtrim(ai_bridge_sql_skeleton($sql), "; \t\r\n"), ';') !== false) {
        return new WP_Error('sql_refused', 'Send one statement at a time.');
    }
    return null;
}

function ai_bridge_sql_is_read_only($sql)
{
    $skeleton = rtrim(ai_bridge_sql_skeleton($sql), "; \t\r\n");
    if (!preg_match('/^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH)\b/i', $skeleton)) {
        return false;
    }
    if (preg_match('/\bINTO\s+(OUTFILE|DUMPFILE|@)/i', $skeleton)) {
        return false;
    }
    if (preg_match('/\b(LOAD_FILE|SLEEP|BENCHMARK|GET_LOCK)\s*\(/i', $skeleton)) {
        return false;
    }
    // SHOW and DESCRIBE cannot write, and SHOW CREATE TABLE would trip the keyword list.
    if (preg_match('/^(SHOW|DESCRIBE|DESC)\b/i', $skeleton)) {
        return true;
    }
    // MySQL allows WITH ... DELETE and EXPLAIN ANALYZE runs its statement. INSERT() and REPLACE() are also string functions.
    return !preg_match('/\b(UPDATE|DELETE|DROP|ALTER|CREATE|TRUNCATE|GRANT|REVOKE|ANALYZE|LOCK)\b|\b(INSERT|REPLACE)\b(?!\s*\()/i', $skeleton);
}

function ai_bridge_sql_is_destructive($sql)
{
    $skeleton = ai_bridge_sql_skeleton($sql);
    if (preg_match('/^(DROP|TRUNCATE)\b/i', $skeleton)) {
        return true;
    }
    return preg_match('/^(DELETE|UPDATE)\b/i', $skeleton) && !preg_match('/\bWHERE\b/i', $skeleton);
}

/**
 * @return string|WP_Error
 */
function ai_bridge_db_known_table($table)
{
    global $wpdb;
    $tables = $wpdb->get_col('SHOW TABLES');
    if (!in_array($table, $tables, true)) {
        return new WP_Error('unknown_table', 'No such table: ' . $table);
    }
    return '`' . str_replace('`', '``', $table) . '`';
}

function ai_bridge_db_tables()
{
    global $wpdb;
    $rows = $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A);
    return array_map(static function ($row) {
        return [
            'name' => $row['Name'],
            'engine' => $row['Engine'],
            'rows' => (int) $row['Rows'],
            'bytes' => (int) $row['Data_length'] + (int) $row['Index_length'],
        ];
    }, $rows ?: []);
}

function ai_bridge_db_describe($args)
{
    global $wpdb;
    $table = ai_bridge_db_known_table((string) $args['table']);
    if (is_wp_error($table)) {
        return $table;
    }
    $create = $wpdb->get_row("SHOW CREATE TABLE {$table}", ARRAY_N);
    return [
        'columns' => $wpdb->get_results("SHOW FULL COLUMNS FROM {$table}", ARRAY_A),
        'indexes' => $wpdb->get_results("SHOW INDEX FROM {$table}", ARRAY_A),
        'create' => $create[1] ?? '',
    ];
}

function ai_bridge_db_query($args)
{
    global $wpdb;
    $sql = (string) $args['sql'];

    $refused = ai_bridge_sql_check_single_statement($sql);
    if ($refused) {
        return $refused;
    }
    if (!ai_bridge_sql_is_read_only($sql)) {
        return new WP_Error('sql_not_read_only', 'db_query only runs read-only statements. Use db_execute to change data.');
    }

    $limit = (int) ($args['limit'] ?? 200);
    $suppress = $wpdb->suppress_errors(true);
    // The keyword checks are a first filter; this makes the server itself refuse any write they miss.
    $in_transaction = $wpdb->query('START TRANSACTION READ ONLY') !== false;
    if (!$in_transaction) {
        $wpdb->suppress_errors($suppress);
        return new WP_Error('sql_transaction_failed', 'Cannot start a read-only transaction; query was not executed.');
    }
    $rows = $wpdb->get_results($sql, ARRAY_A);
    $error = $wpdb->last_error;
    if ($in_transaction) {
        $wpdb->query('ROLLBACK');
    }
    $wpdb->suppress_errors($suppress);

    if ($error !== '') {
        return new WP_Error('sql_error', $error);
    }
    $rows = $rows ?: [];
    return ['total_rows' => count($rows), 'truncated' => count($rows) > $limit, 'rows' => array_slice($rows, 0, $limit)];
}

function ai_bridge_db_execute($args)
{
    global $wpdb;
    $sql = (string) $args['sql'];

    $refused = ai_bridge_sql_check_single_statement($sql);
    if ($refused) {
        return $refused;
    }
    if (ai_bridge_sql_is_destructive($sql) && empty($args['allow_destructive'])) {
        return new WP_Error('sql_destructive', 'This statement can destroy data. Export the table with db_export, then set allow_destructive=true.');
    }

    $suppress = $wpdb->suppress_errors(true);
    $affected = $wpdb->query($sql);
    $error = $wpdb->last_error;
    $insert_id = $wpdb->insert_id;
    $wpdb->suppress_errors($suppress);

    if ($affected === false || $error !== '') {
        return new WP_Error('sql_error', $error !== '' ? $error : 'The query failed.');
    }
    wp_cache_flush();
    return ['affected_rows' => (int) $affected, 'insert_id' => (int) $insert_id];
}

function ai_bridge_db_export($args)
{
    global $wpdb;

    $dir = AI_Bridge_Backup::dir();
    if (is_wp_error($dir)) {
        return $dir;
    }

    $quoted = [];
    foreach ($args['tables'] as $table) {
        $known = ai_bridge_db_known_table((string) $table);
        if (is_wp_error($known)) {
            return $known;
        }
        $quoted[] = $known;
    }

    $file = $dir . '/db-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.sql.bak';
    $handle = fopen($file, 'w');
    if (!$handle) {
        return new WP_Error('export_failed', 'Could not create: ' . $file);
    }
    fwrite($handle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");

    $total = 0;
    foreach ($quoted as $table) {
        $create = $wpdb->get_row("SHOW CREATE TABLE {$table}", ARRAY_N);
        fwrite($handle, "\nDROP TABLE IF EXISTS {$table};\n" . $create[1] . ";\n");

        $offset = 0;
        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} LIMIT %d OFFSET %d", 500, $offset), ARRAY_N);
            foreach ($rows ?: [] as $row) {
                $values = array_map(static function ($value) use ($wpdb) {
                    return $value === null ? 'NULL' : "'" . $wpdb->remove_placeholder_escape($wpdb->_real_escape($value)) . "'";
                }, $row);
                fwrite($handle, "INSERT INTO {$table} VALUES (" . implode(',', $values) . ");\n");
                $total++;
            }
            $offset += 500;
        } while ($rows && count($rows) === 500);
    }
    fclose($handle);

    return ['file' => wp_normalize_path($file), 'bytes' => filesize($file), 'rows' => $total, 'tables' => count($quoted)];
}
