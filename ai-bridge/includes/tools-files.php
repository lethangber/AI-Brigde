<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('ai_bridge_register_tools', 'ai_bridge_register_file_tools');

function ai_bridge_register_file_tools()
{
    $path = ['type' => 'string', 'description' => 'Absolute path, or relative to the WordPress root.'];

    AI_Bridge_Tools::add('file_list', 'read', 'List a directory. Secret files appear by name but need the full scope to open.', [
        'path' => $path,
        'recursive' => ['type' => 'boolean'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5000],
    ], ['path'], 'ai_bridge_file_list');

    AI_Bridge_Tools::add('file_read', 'read', 'Read a file. Text can be read by line range; binary files come back as base64. wp-config.php, .env, keys and backups need the full scope.', [
        'path' => $path,
        'offset' => ['type' => 'integer', 'minimum' => 1, 'description' => 'First line, starting at 1.'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Number of lines.'],
    ], ['path'], 'ai_bridge_file_read');

    AI_Bridge_Tools::add('file_search', 'read', 'Search text inside files under a directory.', [
        'path' => $path,
        'query' => ['type' => 'string', 'minLength' => 1],
        'regex' => ['type' => 'boolean', 'description' => 'Treat query as a PCRE pattern body.'],
        'extensions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For example ["php","css"].'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
    ], ['path', 'query'], 'ai_bridge_file_search');

    AI_Bridge_Tools::add('file_write', 'full', 'Create or replace a file anywhere in the installation. Backs up the old version. PHP with a syntax error is refused unless skip_syntax_check is true, and PHP writes automatically probe the home page and MCP route and roll back on regression unless verify_php is false.', [
        'path' => $path,
        'content' => ['type' => 'string'],
        'encoding' => ['type' => 'string', 'enum' => ['utf8', 'base64']],
        'skip_syntax_check' => ['type' => 'boolean'],
        'verify_php' => ['type' => 'boolean', 'description' => 'Probe the home page and MCP route after writing PHP and roll back if either breaks. Default true.'],
    ], ['path', 'content'], 'ai_bridge_file_write', true);

    AI_Bridge_Tools::add('file_edit', 'full', 'Replace exact text in a file. old_text must be unique unless replace_all is true. Backs up the old version, checks PHP syntax, and probes PHP edits with automatic rollback unless verify_php is false.', [
        'path' => $path,
        'old_text' => ['type' => 'string', 'minLength' => 1],
        'new_text' => ['type' => 'string'],
        'replace_all' => ['type' => 'boolean'],
        'verify_php' => ['type' => 'boolean', 'description' => 'Probe the home page and MCP route after editing PHP and roll back if either breaks. Default true.'],
    ], ['path', 'old_text', 'new_text'], 'ai_bridge_file_edit', true);

    AI_Bridge_Tools::add('file_move', 'full', 'Move or rename a file or directory. Refuses to overwrite.', [
        'from' => $path,
        'to' => $path,
    ], ['from', 'to'], 'ai_bridge_file_move', true);

    AI_Bridge_Tools::add('file_delete', 'full', 'Delete a file (backed up first), or a directory with recursive=true (NOT backed up). Core folders such as wp-admin and wp-content are refused.', [
        'path' => $path,
        'recursive' => ['type' => 'boolean'],
    ], ['path'], 'ai_bridge_file_delete', true);

    AI_Bridge_Tools::add('backup_list', 'read', 'List the automatic file backups, newest first.', [
        'path_contains' => ['type' => 'string'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
    ], [], 'ai_bridge_backup_list');

    AI_Bridge_Tools::add('backup_restore', 'full', 'Put a backed up file back in place. The version it replaces is backed up too.', [
        'id' => ['type' => 'string'],
    ], ['id'], 'ai_bridge_backup_restore', true);

    $htaccess_path = ['type' => 'string', 'description' => 'A .htaccess file. Defaults to the one in the site home folder.'];

    AI_Bridge_Tools::add('htaccess_read', 'read', 'Read a .htaccess file, its marked blocks, and whether this server uses it.', [
        'path' => $htaccess_path,
    ], [], 'ai_bridge_htaccess_read');

    AI_Bridge_Tools::add('htaccess_write', 'full', 'Change a .htaccess file: pass content to replace the whole file, or block and rules to manage one marked block (empty rules remove it). Backs up first, then puts the old file back if the home page or the MCP route stops working. file_write and file_edit apply the same check to .htaccess.', [
        'path' => $htaccess_path,
        'content' => ['type' => 'string', 'description' => 'The whole new file.'],
        'block' => ['type' => 'string', 'description' => 'Block name, written as # BEGIN name and # END name. New blocks go above the WordPress block. The WordPress block itself is refused.'],
        'rules' => ['type' => 'string', 'description' => 'The rules inside the block.'],
    ], [], 'ai_bridge_htaccess_write', true);

    AI_Bridge_Tools::add('debug_log_read', 'read', 'Read the last N lines of WordPress debug.log without loading the whole file into memory.', [
        'lines' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'description' => 'Lines from the end of the log. Default 100.'],
        'search' => ['type' => 'string', 'description' => 'Optional case-insensitive filter applied to the returned lines.'],
    ], [], 'ai_bridge_debug_log_read');
}

/**
 * @return string|WP_Error
 */
function ai_bridge_readable_path($raw)
{
    $path = AI_Bridge_Paths::resolve($raw);
    if (is_wp_error($path)) {
        return $path;
    }
    if (AI_Bridge_Paths::is_secret($path) && !AI_Bridge_Auth::has_scope('full')) {
        return new WP_Error('secret_file', 'Reading this file needs the full scope: ' . $path);
    }
    return $path;
}

/**
 * @return string|null Syntax error message, if any.
 */
function ai_bridge_php_syntax_error($path, $content)
{
    if (!preg_match('/\.(php|phtml)$/i', $path) || !function_exists('token_get_all')) {
        return null;
    }
    try {
        token_get_all($content, TOKEN_PARSE);
    } catch (ParseError $e) {
        return sprintf('PHP syntax error on line %d: %s', $e->getLine(), $e->getMessage());
    }
    return null;
}

/**
 * Writes through a temporary file so a request never sees a half-written PHP file.
 *
 * @return true|WP_Error
 */
function ai_bridge_atomic_write($path, $content)
{
    if (!is_dir(dirname($path)) && !wp_mkdir_p(dirname($path))) {
        return new WP_Error('mkdir_failed', 'Could not create: ' . dirname($path));
    }
    $temp = $path . '.aib-' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($temp, $content, LOCK_EX) === false) {
        return new WP_Error('write_failed', 'Could not write: ' . $path);
    }
    @chmod($temp, is_file($path) ? (fileperms($path) & 0777) : 0644);
    if (!@rename($temp, $path)) {
        @unlink($temp);
        return new WP_Error('write_failed', 'Could not replace: ' . $path);
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($path, true);
    }
    return true;
}

function ai_bridge_file_list($args)
{
    $path = ai_bridge_readable_path($args['path']);
    if (is_wp_error($path)) {
        return $path;
    }
    if (!is_dir($path)) {
        return new WP_Error('not_a_directory', 'Not a directory: ' . $path);
    }

    $limit = (int) ($args['limit'] ?? 500);
    try {
        $inner = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS);
        $iterator = !empty($args['recursive'])
            ? new RecursiveIteratorIterator($inner, RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD)
            : $inner;
    } catch (UnexpectedValueException $e) {
        return new WP_Error('unreadable_directory', 'Could not open directory: ' . $path);
    }

    $entries = [];
    $truncated = false;
    foreach ($iterator as $item) {
        if (count($entries) >= $limit) {
            $truncated = true;
            break;
        }
        $item_path = wp_normalize_path($item->getPathname());
        $is_link = $item->isLink();
        if ($is_link && AI_Bridge_Paths::real_allowed($item->getPathname()) === null) {
            continue;
        }
        try {
            $size = $item->isFile() ? $item->getSize() : null;
            $mtime = $item->getMTime();
        } catch (RuntimeException $e) {
            continue;
        }
        $entries[] = [
            'path' => $item_path,
            'type' => $item->isDir() ? 'dir' : 'file',
            'size' => $size,
            'modified' => gmdate('c', $mtime),
        ];
    }
    return ['entries' => $entries, 'truncated' => $truncated];
}

function ai_bridge_file_read($args)
{
    $path = ai_bridge_readable_path($args['path']);
    if (is_wp_error($path)) {
        return $path;
    }
    if (!is_file($path)) {
        return new WP_Error('not_found', 'File not found: ' . $path);
    }

    $size = filesize($path);
    $max = (int) apply_filters('ai_bridge_max_read_bytes', 5 * MB_IN_BYTES);
    if ($size > $max) {
        return new WP_Error('file_too_large', sprintf('File is %d bytes; the limit is %d. Use file_search or php_execute.', $size, $max));
    }

    $content = file_get_contents($path);
    if ($content === false) {
        return new WP_Error('read_failed', 'Could not read: ' . $path);
    }
    if (strpos($content, "\0") !== false || preg_match('//u', $content) !== 1) {
        return ['path' => $path, 'size' => $size, 'encoding' => 'base64', 'content' => base64_encode($content)];
    }

    $result = ['path' => $path, 'size' => $size, 'encoding' => 'utf8'];
    if (isset($args['offset']) || isset($args['limit'])) {
        $lines = explode("\n", $content);
        $offset = (int) ($args['offset'] ?? 1);
        $result['total_lines'] = count($lines);
        $result['first_line'] = $offset;
        $content = implode("\n", array_slice($lines, $offset - 1, isset($args['limit']) ? (int) $args['limit'] : null));
    }
    $result['content'] = $content;
    return $result;
}

function ai_bridge_file_search($args)
{
    $root = ai_bridge_readable_path($args['path']);
    if (is_wp_error($root)) {
        return $root;
    }
    if (!is_dir($root)) {
        return new WP_Error('not_a_directory', 'Not a directory: ' . $root);
    }

    $query = (string) $args['query'];
    $pattern = !empty($args['regex']) ? '~' . str_replace('~', '\~', $query) . '~' : '~' . preg_quote($query, '~') . '~i';
    if (@preg_match($pattern, '') === false) {
        return new WP_Error('invalid_regex', 'Invalid regular expression.');
    }

    $limit = (int) ($args['limit'] ?? 100);
    $extensions = array_map('strtolower', $args['extensions'] ?? []);
    $can_read_secrets = AI_Bridge_Auth::has_scope('full');
    $deadline = microtime(true) + 20;

    $filter = new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static function ($item) {
            if ($item->isDir()) {
                $name = $item->getFilename();
                if (in_array($name, ['.git', 'node_modules', 'cache'], true)) {
                    return false;
                }
                if (AI_Bridge_Backup::is_backup_path($item->getPathname())) {
                    return false;
                }
            }
            return true;
        },
    );

    $matches = [];
    $complete = true;
    $iterator = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
    foreach ($iterator as $file) {
        if (microtime(true) > $deadline || count($matches) >= $limit) {
            $complete = false;
            break;
        }
        $raw_name = $file->getPathname();
        $real = AI_Bridge_Paths::real_allowed($raw_name);
        if ($real === null) {
            continue;
        }
        try {
            if (!$file->isFile() || $file->getSize() > 2 * MB_IN_BYTES) {
                continue;
            }
        } catch (RuntimeException $e) {
            continue;
        }
        $name = wp_normalize_path($raw_name);
        if ($extensions && !in_array(strtolower($file->getExtension()), $extensions, true)) {
            continue;
        }
        if (AI_Bridge_Backup::is_backup_path($real) || (!$can_read_secrets && (AI_Bridge_Paths::is_secret($real) || AI_Bridge_Paths::is_secret($name)))) {
            continue;
        }

        $handle = @fopen($real, 'r');
        if (!$handle) {
            continue;
        }
        $number = 0;
        while (($line = fgets($handle)) !== false && count($matches) < $limit) {
            $number++;
            if (preg_match($pattern, $line)) {
                $trimmed_line = rtrim($line);
                $snippet = function_exists('mb_strcut') ? mb_strcut($trimmed_line, 0, 500, 'UTF-8') : substr($trimmed_line, 0, 500);
                $matches[] = ['path' => $name, 'line' => $number, 'text' => $snippet];
            }
        }
        fclose($handle);
    }
    return ['matches' => $matches, 'complete' => $complete];
}

function ai_bridge_file_write($args)
{
    $path = AI_Bridge_Paths::resolve($args['path']);
    if (is_wp_error($path)) {
        return $path;
    }
    if (is_dir($path)) {
        return new WP_Error('is_directory', 'This path is a directory: ' . $path);
    }

    $content = (string) $args['content'];
    if (($args['encoding'] ?? 'utf8') === 'base64') {
        $content = base64_decode($content, true);
        if ($content === false) {
            return new WP_Error('invalid_base64', 'content is not valid base64.');
        }
    }

    if (empty($args['skip_syntax_check'])) {
        $syntax_error = ai_bridge_php_syntax_error($path, $content);
        if ($syntax_error) {
            return new WP_Error('php_syntax_error', $syntax_error . ' The file was not changed.');
        }
    }

    if (AI_Bridge_Htaccess::is_htaccess($path)) {
        return AI_Bridge_Htaccess::apply($path, $content);
    }

    $is_php = (bool) preg_match('/\.(php|phtml)$/i', $path);
    $verify_php = $is_php && (!array_key_exists('verify_php', $args) || !empty($args['verify_php']));
    if ($verify_php) {
        return ai_bridge_apply_php_with_rollback($path, $content);
    }

    $backup = AI_Bridge_Backup::save($path);
    if (is_wp_error($backup)) {
        return $backup;
    }
    $written = ai_bridge_atomic_write($path, $content);
    if (is_wp_error($written)) {
        return $written;
    }
    return ['path' => $path, 'bytes' => strlen($content), 'backup_id' => $backup];
}

/**
 * Writes a PHP file and automatically rolls back if the home page or MCP route regresses.
 *
 * @return array|WP_Error
 */
function ai_bridge_apply_php_with_rollback($path, $content)
{
    $original = is_file($path) ? file_get_contents($path) : null;
    if ($original === false) {
        return new WP_Error('read_failed', 'Could not read: ' . $path);
    }

    $can_probe = class_exists('AI_Bridge_Htaccess') && function_exists('wp_remote_get');
    $before = $can_probe ? AI_Bridge_Htaccess::probe() : [];

    $backup = AI_Bridge_Backup::save($path);
    if (is_wp_error($backup)) {
        return $backup;
    }
    $written = ai_bridge_atomic_write($path, $content);
    if (is_wp_error($written)) {
        return $written;
    }

    $result = ['path' => $path, 'bytes' => strlen($content), 'backup_id' => $backup];
    if (!$can_probe) {
        return $result;
    }

    $after = AI_Bridge_Htaccess::probe();
    $broken = AI_Bridge_Htaccess::regressions($before, $after);
    if ($broken) {
        $undone = $original === null ? @unlink($path) : ai_bridge_atomic_write($path, $original);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        if ($undone !== true) {
            return new WP_Error('php_rollback_failed', sprintf('The PHP change broke %s and could not be undone. Restore backup %s by FTP or the hosting file manager.', implode(', ', $broken), (string) $backup));
        }
        return new WP_Error('php_rolled_back', sprintf('The PHP change broke %s, so the previous file was put back. Status before: %s. After: %s.', implode(', ', $broken), wp_json_encode($before), wp_json_encode($after)));
    }

    $result['verified'] = ($before['home'] ?? 0) > 0 && ($after['home'] ?? 0) > 0;
    $result['status'] = $after;
    if (!$result['verified']) {
        $result['warning'] = 'The site could not call itself, so this PHP change was not runtime-tested. Check the site now.';
    }
    return $result;
}

function ai_bridge_file_edit($args)
{
    $path = AI_Bridge_Paths::resolve($args['path']);
    if (is_wp_error($path)) {
        return $path;
    }
    if (!is_file($path)) {
        return new WP_Error('not_found', 'File not found: ' . $path);
    }

    $size = filesize($path);
    $max = (int) apply_filters('ai_bridge_max_read_bytes', 5 * MB_IN_BYTES);
    if ($size !== false && $size > $max) {
        return new WP_Error('file_too_large', sprintf('File is %d bytes; the limit is %d.', $size, $max));
    }

    $content = file_get_contents($path);
    if ($content === false) {
        return new WP_Error('read_failed', 'Could not read: ' . $path);
    }
    $count = substr_count($content, (string) $args['old_text']);
    if ($count === 0) {
        return new WP_Error('text_not_found', 'old_text was not found in the file.');
    }
    if ($count > 1 && empty($args['replace_all'])) {
        return new WP_Error('text_not_unique', sprintf('old_text occurs %d times. Add surrounding text or set replace_all.', $count));
    }

    $updated = str_replace((string) $args['old_text'], (string) $args['new_text'], $content);
    $syntax_error = ai_bridge_php_syntax_error($path, $updated);
    if ($syntax_error) {
        return new WP_Error('php_syntax_error', $syntax_error . ' The file was not changed.');
    }

    if (AI_Bridge_Htaccess::is_htaccess($path)) {
        $applied = AI_Bridge_Htaccess::apply($path, $updated);
        return is_wp_error($applied) ? $applied : ['replacements' => $count] + $applied;
    }

    $is_php = (bool) preg_match('/\.(php|phtml)$/i', $path);
    $verify_php = $is_php && (!array_key_exists('verify_php', $args) || !empty($args['verify_php']));
    if ($verify_php) {
        $applied = ai_bridge_apply_php_with_rollback($path, $updated);
        return is_wp_error($applied) ? $applied : ['replacements' => $count] + $applied;
    }

    $backup = AI_Bridge_Backup::save($path);
    if (is_wp_error($backup)) {
        return $backup;
    }
    $written = ai_bridge_atomic_write($path, $updated);
    if (is_wp_error($written)) {
        return $written;
    }
    return ['path' => $path, 'replacements' => $count, 'backup_id' => $backup];
}

function ai_bridge_file_move($args)
{
    $from = AI_Bridge_Paths::resolve($args['from']);
    if (is_wp_error($from)) {
        return $from;
    }
    $to = AI_Bridge_Paths::resolve($args['to']);
    if (is_wp_error($to)) {
        return $to;
    }
    if (!file_exists($from)) {
        return new WP_Error('not_found', 'Not found: ' . $from);
    }
    if (file_exists($to)) {
        return new WP_Error('already_exists', 'Destination already exists: ' . $to);
    }
    if (is_dir($from) && AI_Bridge_Paths::is_protected_dir($from)) {
        return new WP_Error('protected_directory', 'This core folder cannot be moved: ' . $from);
    }
    if (!is_dir(dirname($to)) && !wp_mkdir_p(dirname($to))) {
        return new WP_Error('mkdir_failed', 'Could not create: ' . dirname($to));
    }
    if (!@rename($from, $to)) {
        return new WP_Error('move_failed', 'Could not move the path.');
    }
    return ['from' => $from, 'to' => $to];
}

function ai_bridge_file_delete($args)
{
    $path = AI_Bridge_Paths::resolve($args['path']);
    if (is_wp_error($path)) {
        return $path;
    }
    if (!file_exists($path)) {
        return new WP_Error('not_found', 'Not found: ' . $path);
    }

    if (is_dir($path)) {
        if (AI_Bridge_Paths::is_protected_dir($path)) {
            return new WP_Error('protected_directory', 'This core folder cannot be deleted: ' . $path);
        }
        if (empty($args['recursive'])) {
            return new WP_Error('is_directory', 'This is a directory. Set recursive=true to delete it; it will not be backed up.');
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            // A symlink is removed as a link; its target is left alone.
            if ($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        if (!rmdir($path)) {
            return new WP_Error('delete_failed', 'Could not delete: ' . $path);
        }
        return ['deleted' => $path, 'type' => 'dir', 'backup_id' => null];
    }

    $backup = AI_Bridge_Backup::save($path);
    if (is_wp_error($backup)) {
        return $backup;
    }
    if (!unlink($path)) {
        return new WP_Error('delete_failed', 'Could not delete: ' . $path);
    }
    return ['deleted' => $path, 'type' => 'file', 'backup_id' => $backup];
}

function ai_bridge_backup_list($args)
{
    return AI_Bridge_Backup::list_all((string) ($args['path_contains'] ?? ''), (int) ($args['limit'] ?? 50));
}

function ai_bridge_backup_restore($args)
{
    return AI_Bridge_Backup::restore((string) $args['id']);
}

/**
 * @return string|WP_Error
 */
function ai_bridge_htaccess_path($args)
{
    $raw = (string) ($args['path'] ?? '');
    $path = AI_Bridge_Paths::resolve($raw !== '' ? $raw : AI_Bridge_Htaccess::default_path());
    if (is_wp_error($path)) {
        return $path;
    }
    if (!AI_Bridge_Htaccess::is_htaccess($path)) {
        return new WP_Error('not_htaccess', 'This path is not a .htaccess file: ' . $path);
    }
    if (is_dir($path)) {
        return new WP_Error('is_directory', 'This path is a directory: ' . $path);
    }
    return $path;
}

function ai_bridge_htaccess_read($args)
{
    $path = ai_bridge_htaccess_path($args);
    if (is_wp_error($path)) {
        return $path;
    }

    $exists = is_file($path);
    $content = $exists ? file_get_contents($path) : '';
    if ($content === false) {
        return new WP_Error('read_failed', 'Could not read: ' . $path);
    }
    return [
        'path' => $path,
        'exists' => $exists,
        'writable' => $exists ? is_writable($path) : is_writable(dirname($path)),
        'server_reads_it' => AI_Bridge_Htaccess::server_reads_it(),
        'blocks' => AI_Bridge_Htaccess::block_names($content),
        'content' => $content,
    ];
}

function ai_bridge_htaccess_write($args)
{
    if (isset($args['content']) === isset($args['block'])) {
        return new WP_Error('invalid_arguments', 'Pass either content, or block and rules.');
    }
    $path = ai_bridge_htaccess_path($args);
    if (is_wp_error($path)) {
        return $path;
    }
    if (isset($args['content'])) {
        return AI_Bridge_Htaccess::apply($path, (string) $args['content']);
    }
    if (!isset($args['rules'])) {
        return new WP_Error('invalid_arguments', 'block needs rules. Empty rules remove the block.');
    }

    $current = is_file($path) ? file_get_contents($path) : '';
    if ($current === false) {
        return new WP_Error('read_failed', 'Could not read: ' . $path);
    }
    $updated = AI_Bridge_Htaccess::splice_block($current, (string) $args['block'], (string) $args['rules']);
    if (is_wp_error($updated)) {
        return $updated;
    }
    if ($updated === $current) {
        return ['path' => $path, 'changed' => false];
    }
    $applied = AI_Bridge_Htaccess::apply($path, $updated);
    return is_wp_error($applied) ? $applied : ['changed' => true] + $applied;
}

function ai_bridge_debug_log_read($args)
{
    $candidate = (defined('WP_DEBUG_LOG') && is_string(WP_DEBUG_LOG) && WP_DEBUG_LOG !== '')
        ? WP_DEBUG_LOG
        : WP_CONTENT_DIR . '/debug.log';
    $path = ai_bridge_readable_path($candidate);
    if (is_wp_error($path)) {
        return $path;
    }
    if (!is_file($path)) {
        return ['path' => $path, 'exists' => false, 'size' => 0, 'lines' => []];
    }

    $want = max(1, min(1000, (int) ($args['lines'] ?? 100)));
    $search = (string) ($args['search'] ?? '');
    $size = (int) filesize($path);
    $handle = @fopen($path, 'rb');
    if (!$handle) {
        return new WP_Error('read_failed', 'Could not open debug log: ' . $path);
    }

    // Read backwards in 16 KB chunks so huge debug.log files stay fast and low-memory.
    $chunk_size = 16384;
    $pos = $size;
    $buffer = '';
    $max_scan = 2 * MB_IN_BYTES;
    $scanned = 0;
    while ($pos > 0 && $scanned < $max_scan) {
        $read = min($chunk_size, $pos);
        $pos -= $read;
        fseek($handle, $pos);
        $data = (string) fread($handle, $read);
        $buffer = $data . $buffer;
        $scanned += $read;
        if (substr_count($buffer, "\n") >= $want + 2) {
            break;
        }
    }
    fclose($handle);

    $trimmed = rtrim($buffer, "\r\n");
    if ($trimmed === '') {
        return ['path' => $path, 'exists' => true, 'size' => $size, 'returned' => 0, 'lines' => []];
    }
    $all_lines = preg_split('/\r?\n/', $trimmed);
    if ($pos > 0 && count($all_lines) > $want) {
        // Drop the potentially partial first line from the chunk boundary.
        array_shift($all_lines);
    }
    $lines = array_slice($all_lines, -$want);
    if ($search !== '') {
        $lines = array_values(array_filter($lines, static function ($line) use ($search) {
            return stripos($line, $search) !== false;
        }));
    }
    return [
        'path' => $path,
        'exists' => true,
        'size' => $size,
        'returned' => count($lines),
        'lines' => $lines,
    ];
}
