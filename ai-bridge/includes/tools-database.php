<?php

if (!defined('ABSPATH')) {
    exit;
}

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

    AI_Bridge_Tools::add('db_export', 'full', 'Dump tables to a .sql.bak file in the private backup folder. Returns its path and warns about tables outside the InnoDB snapshot.', [
        'tables' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
    ], ['tables'], 'ai_bridge_db_export');

    AI_Bridge_Tools::add('db_search_replace', 'full', 'Serialized-safe search and replace across database tables (handles PHP serialized arrays and nested structures safely without WP-CLI). Defaults to dry_run=true; call db_export before running with dry_run=false.', [
        'tables' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
        'search' => ['type' => 'string', 'minLength' => 1],
        'replace' => ['type' => 'string'],
        'dry_run' => ['type' => 'boolean', 'description' => 'Preview counts and sample changes without writing. Default true.'],
        'case_insensitive' => ['type' => 'boolean', 'description' => 'Match case-insensitively. Default false.'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50000, 'description' => 'Maximum rows to scan per table. Default 10000.'],
    ], ['tables', 'search', 'replace'], 'ai_bridge_db_search_replace', true);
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
    if (preg_match('/^(DROP|TRUNCATE|RENAME)\b/i', $skeleton)) {
        return true;
    }
    if (preg_match('/^ALTER\s+TABLE\b.*\bDROP\b/is', $skeleton)) {
        return true;
    }
    if (preg_match('/^WITH\b.*\b(DELETE|UPDATE)\b/is', $skeleton) && !preg_match('/\bWHERE\b/i', $skeleton)) {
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

    $rows = [];
    $truncated = false;
    $total_rows = 0;
    $error = '';

    // Always ROLLBACK and restore error suppression even when mysqli throws (MYSQLI_REPORT_STRICT).
    try {
        // Stream unbuffered on mysqli so an unconstrained SELECT on a huge table cannot exhaust PHP memory.
        $dbh = isset($wpdb->dbh) ? $wpdb->dbh : null;
        if ($dbh instanceof mysqli) {
            $result = @$dbh->query($sql, MYSQLI_USE_RESULT);
            if ($result === false) {
                $error = $dbh->error;
            } elseif ($result instanceof mysqli_result) {
                try {
                    while (($row = $result->fetch_assoc()) !== null) {
                        if (count($rows) < $limit) {
                            $rows[] = $row;
                        } else {
                            $truncated = true;
                            break;
                        }
                    }
                } finally {
                    $result->free();
                }
                $total_rows = count($rows);
            }
        } else {
            $all = $wpdb->get_results($sql, ARRAY_A) ?: [];
            $error = $wpdb->last_error;
            $total_rows = count($all);
            $truncated = $total_rows > $limit;
            $rows = array_slice($all, 0, $limit);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    } finally {
        if ($in_transaction) {
            $wpdb->query('ROLLBACK');
        }
        $wpdb->suppress_errors($suppress);
    }

    if ($error !== '') {
        return new WP_Error('sql_error', $error);
    }
    return ['total_rows' => $total_rows, 'truncated' => $truncated, 'rows' => $rows];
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

    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }

    $file = $dir . '/db-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.sql.bak';
    $temp = $file . '.tmp';
    $handle = null;
    $suppress = $wpdb->suppress_errors(true);
    try {
        // Check the whole selection once. A transaction cannot protect MyISAM tables.
        $names = array_values(array_unique(array_map('strval', $args['tables'])));
        if (!$names) {
            return new WP_Error('unknown_table', 'Select at least one table.');
        }
        $placeholders = implode(', ', array_fill(0, count($names), '%s'));
        $metadata = $wpdb->get_results($wpdb->prepare(
            "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})",
            ...$names
        ), ARRAY_A);
        if (!is_array($metadata) || $wpdb->last_error !== '') {
            throw new RuntimeException($wpdb->last_error ?: 'Could not inspect the selected tables.');
        }
        $engines = array_column($metadata, 'ENGINE', 'TABLE_NAME');
        $quoted = [];
        $outside_snapshot = [];
        foreach ($names as $name) {
            if (!array_key_exists($name, $engines)) {
                return new WP_Error('unknown_table', 'No such table: ' . $name);
            }
            if (empty($engines[$name])) {
                return new WP_Error('export_failed', 'Cannot export a view as a table: ' . $name);
            }
            if (strcasecmp($engines[$name], 'InnoDB') !== 0) {
                $outside_snapshot[] = $name;
            }
            $quoted[] = '`' . str_replace('`', '``', $name) . '`';
        }

        $handle = @fopen($temp, 'xb');
        if (!$handle) {
            return new WP_Error('export_failed', 'Could not create the temporary export file.');
        }
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false
            || $wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY') === false) {
            throw new RuntimeException('Could not start a consistent read-only snapshot.');
        }
        try {
            $stats = ai_bridge_db_write_export($handle, $quoted, $outside_snapshot);
        } finally {
            if ($wpdb->query('ROLLBACK') === false) {
                throw new RuntimeException('Could not end the database snapshot.');
            }
        }
        if (!@fflush($handle) || !@fclose($handle) || @filesize($temp) !== $stats['bytes']) {
            throw new RuntimeException('Could not verify the completed export file.');
        }
        if (!@rename($temp, $file)) {
            throw new RuntimeException('Could not publish the completed export file.');
        }
        return ['file' => wp_normalize_path($file), 'tables' => count($quoted)] + $stats;
    } catch (Throwable $e) {
        if (is_resource($handle)) {
            @fclose($handle);
        }
        if ($handle !== null && $handle !== false) {
            @unlink($temp);
        }
        return new WP_Error('export_failed', 'Database export failed: ' . $e->getMessage());
    } finally {
        $wpdb->suppress_errors($suppress);
    }
}

/**
 * Write a snapshot to a temporary file. The caller owns the transaction and the stream.
 */
function ai_bridge_db_write_export($handle, array $quoted, array $outside_snapshot)
{
    global $wpdb;

    $total = 0;
    $bytes = 0;
    $write_line = static function ($line) use ($handle, &$bytes) {
        $size = strlen($line);
        if (@fwrite($handle, $line) !== $size) {
            throw new RuntimeException('Incomplete write to the export file.');
        }
        $bytes += $size;
    };

    $format_row = static function (array $row, array $binary_flags) use ($wpdb) {
        $values = [];
        foreach (array_values($row) as $idx => $value) {
            if ($value === null) {
                $values[] = 'NULL';
            } elseif (!empty($binary_flags[$idx]) && $value !== '') {
                $values[] = '0x' . bin2hex((string) $value);
            } else {
                $values[] = "'" . $wpdb->remove_placeholder_escape($wpdb->_real_escape($value)) . "'";
            }
        }
        return '(' . implode(',', $values) . ')';
    };

    $stats = [];
    if ($outside_snapshot) {
        $warning = 'Non-InnoDB tables may change during export. Pause writes to these tables for a consistent backup.';
        $write_line("-- WARNING: " . $warning . "\n");
        $stats['warnings'] = [$warning];
        $stats['non_innodb_tables'] = $outside_snapshot;
    }
    $write_line("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
    foreach ($quoted as $table) {
        $create = $wpdb->get_row("SHOW CREATE TABLE {$table}", ARRAY_N);
        if ($wpdb->last_error !== '' || empty($create[1])) {
            throw new RuntimeException($wpdb->last_error ?: 'SHOW CREATE TABLE failed for ' . $table);
        }
        $write_line("\nDROP TABLE IF EXISTS {$table};\n" . $create[1] . ";\n");

        $cols = $wpdb->get_results("SHOW COLUMNS FROM {$table}", ARRAY_A);
        if ($wpdb->last_error !== '' || !$cols) {
            throw new RuntimeException($wpdb->last_error ?: 'SHOW COLUMNS failed for ' . $table);
        }
        $binary_flags = array_map(static function ($col) {
            return (bool) preg_match('/\b(binary|varbinary|tinyblob|blob|mediumblob|longblob|bit)\b/i', (string) ($col['Type'] ?? ''));
        }, $cols);

        // SHOW COLUMNS also identifies a single integer key. No extra metadata round trips.
        $primary = array_values(array_filter($cols, static function ($col) {
            return ($col['Key'] ?? '') === 'PRI';
        }));
        $pk_col = count($primary) === 1 && preg_match('/^(tiny|small|medium|big)?int\b/i', $primary[0]['Type'])
            ? $primary[0]['Field'] : null;
        $pk_quoted = $pk_col !== null ? '`' . str_replace('`', '``', $pk_col) . '`' : '';
        $last_pk = null;
        $offset = 0;
        $batch = [];
        do {
            if ($pk_col !== null) {
                // Keep BIGINT UNSIGNED cursors as validated strings even above PHP_INT_MAX.
                $where = $last_pk === null ? '' : " WHERE {$pk_quoted} > {$last_pk}";
                $sql = "SELECT * FROM {$table}{$where} ORDER BY {$pk_quoted} ASC LIMIT 500";
            } else {
                $sql = "SELECT * FROM {$table} LIMIT 500 OFFSET {$offset}";
            }
            $rows = $wpdb->get_results($sql, ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) {
                throw new RuntimeException($wpdb->last_error ?: 'Could not read rows from ' . $table);
            }
            foreach ($rows as $row) {
                if ($pk_col !== null) {
                    $last_pk = (string) ($row[$pk_col] ?? '');
                    if (!preg_match('/^-?\d+$/D', $last_pk)) {
                        throw new RuntimeException('Non-integer primary key value encountered in ' . $table);
                    }
                }
                $batch[] = $format_row($row, $binary_flags);
                $total++;
                if (count($batch) === 100) {
                    $write_line("INSERT INTO {$table} VALUES " . implode(',', $batch) . ";\n");
                    $batch = [];
                }
            }
            $offset += count($rows);
        } while (count($rows) === 500);
        if ($batch) {
            $write_line("INSERT INTO {$table} VALUES " . implode(',', $batch) . ";\n");
        }
    }
    $write_line("\nSET FOREIGN_KEY_CHECKS=1;\n");
    return ['bytes' => $bytes, 'rows' => $total] + $stats;
}

/**
 * Serialized-safe recursive string replacement without instantiating PHP classes.
 */
function ai_bridge_recursive_replace($value, $search, $replace, $case_insensitive, &$replacements, &$skipped_objects)
{
    if (is_string($value)) {
        if (function_exists('is_serialized') ? is_serialized($value) : (bool) preg_match('/^[aOsibdN]:/', $value)) {
            $unserialized = @unserialize($value, ['allowed_classes' => [stdClass::class]]);
            if ($unserialized !== false || $value === 'b:0;') {
                $inner_count = 0;
                $inner_skipped = 0;
                $updated = ai_bridge_recursive_replace($unserialized, $search, $replace, $case_insensitive, $inner_count, $inner_skipped);
                $skipped_objects += $inner_skipped;
                if ($inner_skipped > 0) {
                    // Never re-serialize incomplete PHP classes; leave the original serialized blob untouched.
                    return $value;
                }
                if ($inner_count > 0) {
                    $replacements += $inner_count;
                    return serialize($updated);
                }
                return $value;
            }
        }
        $count = 0;
        $updated = $case_insensitive
            ? str_ireplace($search, $replace, $value, $count)
            : str_replace($search, $replace, $value, $count);
        $replacements += $count;
        return $updated;
    }

    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $new_k = is_string($k)
                ? ai_bridge_recursive_replace($k, $search, $replace, $case_insensitive, $replacements, $skipped_objects)
                : $k;
            $out[$new_k] = ai_bridge_recursive_replace($v, $search, $replace, $case_insensitive, $replacements, $skipped_objects);
        }
        return $out;
    }

    if (is_object($value)) {
        if ($value instanceof __PHP_Incomplete_Class) {
            $skipped_objects++;
            return $value;
        }
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $prop => $val) {
                $value->$prop = ai_bridge_recursive_replace($val, $search, $replace, $case_insensitive, $replacements, $skipped_objects);
            }
            return $value;
        }
        $skipped_objects++;
        return $value;
    }

    return $value;
}

function ai_bridge_db_single_pk($quoted_table)
{
    global $wpdb;
    $indexes = $wpdb->get_results("SHOW INDEX FROM {$quoted_table} WHERE Key_name = 'PRIMARY'", ARRAY_A);
    if (!is_array($indexes) || count($indexes) !== 1) {
        return null;
    }
    $col_name = (string) ($indexes[0]['Column_name'] ?? '');
    return $col_name !== '' ? $col_name : null;
}

function ai_bridge_db_search_replace($args)
{
    global $wpdb;

    $search = (string) $args['search'];
    $replace = (string) $args['replace'];
    $dry_run = !array_key_exists('dry_run', $args) || !empty($args['dry_run']);
    $case_insensitive = !empty($args['case_insensitive']);
    $max_rows = max(1, min(50000, (int) ($args['limit'] ?? 10000)));

    if ($search === $replace) {
        return new WP_Error('noop_replace', 'search and replace are identical.');
    }

    $table_map = [];
    foreach ($args['tables'] as $raw_table) {
        $name = (string) $raw_table;
        $quoted = ai_bridge_db_known_table($name);
        if (is_wp_error($quoted)) {
            return $quoted;
        }
        $table_map[$name] = $quoted;
    }

    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }

    $summary = [];
    $samples = [];
    $total_rows_changed = 0;
    $total_replacements = 0;
    $total_skipped_objects = 0;

    foreach ($table_map as $table_name => $quoted) {
        $pk_col = ai_bridge_db_single_pk($quoted);
        if ($pk_col === null) {
            $summary[] = ['table' => $table_name, 'skipped' => true, 'reason' => 'Table does not have a single-column PRIMARY KEY.'];
            continue;
        }
        $cols = $wpdb->get_results("SHOW COLUMNS FROM {$quoted}", ARRAY_A) ?: [];
        $text_cols = [];
        foreach ($cols as $col) {
            $field = (string) ($col['Field'] ?? '');
            $type = strtolower((string) ($col['Type'] ?? ''));
            if ($field !== '' && $field !== $pk_col && preg_match('/\b(char|varchar|tinytext|text|mediumtext|longtext|json)\b/', $type)) {
                $text_cols[] = $field;
            }
        }
        if (!$text_cols) {
            $summary[] = ['table' => $table_name, 'rows_scanned' => 0, 'rows_changed' => 0, 'replacements' => 0];
            continue;
        }

        $select_cols = array_merge([$pk_col], $text_cols);
        $select_sql = implode(', ', array_map(static function ($c) {
            return '`' . str_replace('`', '``', $c) . '`';
        }, $select_cols));
        $pk_quoted = '`' . str_replace('`', '``', $pk_col) . '`';
        $is_int_pk = ai_bridge_db_single_int_pk($quoted) === $pk_col;

        $scanned = 0;
        $changed = 0;
        $replacements = 0;
        $skipped_objects = 0;
        $truncated = false;
        $last_pk = null;
        $offset = 0;

        while ($scanned < $max_rows) {
            $batch_limit = min(500, $max_rows - $scanned);
            if ($is_int_pk) {
                $sql = $last_pk === null
                    ? $wpdb->prepare("SELECT {$select_sql} FROM {$quoted} ORDER BY {$pk_quoted} ASC LIMIT %d", $batch_limit)
                    : $wpdb->prepare("SELECT {$select_sql} FROM {$quoted} WHERE {$pk_quoted} > {$last_pk} ORDER BY {$pk_quoted} ASC LIMIT %d", $batch_limit);
            } else {
                $sql = $wpdb->prepare("SELECT {$select_sql} FROM {$quoted} ORDER BY {$pk_quoted} ASC LIMIT %d OFFSET %d", $batch_limit, $offset);
            }
            $rows = $wpdb->get_results($sql, ARRAY_A);
            if ($wpdb->last_error !== '') {
                return new WP_Error('sql_error', $wpdb->last_error);
            }
            if (!$rows) {
                break;
            }

            foreach ($rows as $row) {
                $scanned++;
                $pk_val = $row[$pk_col];
                if ($is_int_pk) {
                    $pk_str = (string) $pk_val;
                    if (!preg_match('/^-?\d+$/', $pk_str)) {
                        return new WP_Error('sql_error', 'Non-integer primary key value encountered in ' . $table_name);
                    }
                    $last_pk = $pk_str;
                }
                $updates = [];
                foreach ($text_cols as $col) {
                    $orig = $row[$col];
                    if (!is_string($orig) || $orig === '') {
                        continue;
                    }
                    $hit = $case_insensitive ? stripos($orig, $search) !== false : strpos($orig, $search) !== false;
                    if (!$hit) {
                        continue;
                    }
                    $col_count = 0;
                    $col_skipped = 0;
                    $next = ai_bridge_recursive_replace($orig, $search, $replace, $case_insensitive, $col_count, $col_skipped);
                    $skipped_objects += $col_skipped;
                    if ($col_count > 0 && $next !== $orig) {
                        $updates[$col] = $next;
                        $replacements += $col_count;
                        if (count($samples) < 20) {
                            $cut = static function ($s) {
                                return function_exists('mb_strcut') ? mb_strcut($s, 0, 160, 'UTF-8') : substr($s, 0, 160);
                            };
                            $samples[] = [
                                'table' => $table_name,
                                'pk' => $pk_val,
                                'column' => $col,
                                'replacements' => $col_count,
                                'before' => $cut($orig),
                                'after' => $cut($next),
                            ];
                        }
                    }
                }
                if ($updates) {
                    $changed++;
                    if (!$dry_run) {
                        $ok = $wpdb->update($table_name, $updates, [$pk_col => $pk_val]);
                        if ($ok === false) {
                            return new WP_Error('sql_error', $wpdb->last_error ?: 'Failed updating row in ' . $table_name);
                        }
                    }
                }
            }
            $offset += count($rows);
            if (count($rows) < $batch_limit) {
                break;
            }
            if ($scanned >= $max_rows) {
                $truncated = true;
            }
        }

        $total_rows_changed += $changed;
        $total_replacements += $replacements;
        $total_skipped_objects += $skipped_objects;
        $summary[] = [
            'table' => $table_name,
            'rows_scanned' => $scanned,
            'rows_changed' => $changed,
            'replacements' => $replacements,
            'skipped_objects' => $skipped_objects,
            'truncated' => $truncated,
        ];
    }

    if (!$dry_run && $total_rows_changed > 0 && function_exists('wp_cache_flush')) {
        wp_cache_flush();
    }

    return [
        'dry_run' => $dry_run,
        'rows_changed' => $total_rows_changed,
        'replacements' => $total_replacements,
        'skipped_objects' => $total_skipped_objects,
        'tables' => $summary,
        'samples' => $samples,
    ];
}

/**
 * Returns the column name if the table has a single-column integer PRIMARY KEY, otherwise null.
 */
function ai_bridge_db_single_int_pk($quoted_table)
{
    global $wpdb;
    $indexes = $wpdb->get_results("SHOW INDEX FROM {$quoted_table} WHERE Key_name = 'PRIMARY'", ARRAY_A);
    if (!is_array($indexes) || count($indexes) !== 1) {
        return null;
    }
    $col_name = (string) ($indexes[0]['Column_name'] ?? '');
    if ($col_name === '') {
        return null;
    }
    $col = $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM {$quoted_table} WHERE Field = %s", $col_name), ARRAY_A);
    if (!is_array($col) || ($col['Field'] ?? '') !== $col_name || !preg_match('/^(tiny|small|medium|big)?int\b/i', (string) ($col['Type'] ?? ''))) {
        return null;
    }
    return $col_name;
}
