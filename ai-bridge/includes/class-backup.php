<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Copies of files taken before they change, and database exports.
 *
 * The folder name holds a random key because .htaccess does nothing on nginx, and these copies can include wp-config.php.
 */
class AI_Bridge_Backup
{
    const RETENTION_DAYS = 14;
    const MAX_FILE_BYTES = 52428800;
    private const ID_PATTERN = '\d{8}-\d{6}-[0-9a-f]{8}';
    private const MAX_METADATA_BYTES = 65536;

    /**
     * @return string|WP_Error
     */
    public static function dir($create = true)
    {
        if (defined('AI_BRIDGE_BACKUP_DIR') && AI_BRIDGE_BACKUP_DIR) {
            $dir = rtrim(wp_normalize_path((string) AI_BRIDGE_BACKUP_DIR), '/');
            if ($dir === '' || preg_match('/^[a-z]:$/iD', $dir)) {
                return new WP_Error('backup_dir_failed', 'Choose a dedicated backup folder.');
            }
        } else {
            $key = get_option('ai_bridge_backup_key');
            if (!$key) {
                if (!$create) {
                    return '';
                }
                $key = strtolower(wp_generate_password(24, false));
                if (!add_option('ai_bridge_backup_key', $key, '', false)) {
                    // A concurrent first backup may have created the option. Never use an unsaved key.
                    $key = get_option('ai_bridge_backup_key');
                }
            }
            if (!is_string($key) || !preg_match('/^[a-z0-9]+$/iD', $key)) {
                return new WP_Error('backup_dir_failed', 'Invalid backup directory key.');
            }
            $dir = WP_CONTENT_DIR . '/ai-bridge-backups-' . $key;
            if (is_link($dir)) {
                return new WP_Error('backup_dir_failed', 'The backup directory cannot be a symbolic link.');
            }
        }
        if ($create && !is_dir($dir)) {
            if (!wp_mkdir_p($dir)) {
                return new WP_Error('backup_dir_failed', 'Could not create the backup folder: ' . $dir);
            }
            file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
            file_put_contents(
                $dir . '/.htaccess',
                "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
            );
        }
        return $dir;
    }

    public static function is_backup_path($path)
    {
        $normalized = wp_normalize_path($path);
        if (stripos($normalized, '/ai-bridge-backups-') !== false) {
            return true;
        }
        if (defined('AI_BRIDGE_BACKUP_DIR') && AI_BRIDGE_BACKUP_DIR) {
            $custom = rtrim(wp_normalize_path((string) AI_BRIDGE_BACKUP_DIR), '/');
            return strcasecmp($normalized, $custom) === 0 || stripos($normalized, $custom . '/') === 0;
        }
        return false;
    }

    /**
     * @return string|null|WP_Error Backup id, or null when the file is missing and there is nothing to keep.
     */
    public static function save($path)
    {
        if (!is_file($path)) {
            return null;
        }
        clearstatcache(true, $path);
        $size = @filesize($path);
        if ($size === false) {
            return new WP_Error('backup_failed', 'Could not determine file size: ' . $path);
        }
        if ($size > self::MAX_FILE_BYTES) {
            return new WP_Error('backup_too_large', 'File is too large to back up automatically: ' . $path);
        }

        $dir = self::dir();
        if (is_wp_error($dir)) {
            return $dir;
        }

        $meta = wp_json_encode(['path' => $path, 'time' => time(), 'size' => $size]);
        if (!is_string($meta) || $meta === '' || strlen($meta) > self::MAX_METADATA_BYTES) {
            return new WP_Error('backup_failed', 'Could not encode backup metadata: ' . $path);
        }
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $base = $dir . '/' . $id;
        $source = @fopen($path, 'rb');
        if (!$source) {
            return new WP_Error('backup_failed', 'Could not read: ' . $path);
        }
        $archive = @fopen($base . '.bak', 'xb');
        if (!$archive) {
            fclose($source);
            return new WP_Error('backup_failed', 'Could not create backup: ' . $path);
        }
        $complete = @stream_copy_to_stream($source, $archive, $size + 1) === $size && @fflush($archive);
        fclose($source);
        if (!@fclose($archive) || !$complete) {
            @unlink($base . '.bak');
            return new WP_Error('backup_failed', 'Could not finish backup: ' . $path);
        }
        // Publish the metadata last. Callers must never change the original after a partial backup.
        $index = @fopen($base . '.json', 'xb');
        if ($index) {
            $complete = @fwrite($index, $meta) === strlen($meta) && @fflush($index);
            if (@fclose($index) && $complete) {
                return $id;
            }
            @unlink($base . '.json');
        }
        @unlink($base . '.bak');
        return new WP_Error('backup_failed', 'Could not save backup metadata: ' . $path);
    }

    private static function regular_file($path)
    {
        return !is_link($path) && is_file($path);
    }

    private static function metadata($base)
    {
        if (!self::regular_file($base . '.json') || !self::regular_file($base . '.bak')) {
            return null;
        }
        $raw = @file_get_contents($base . '.json', false, null, 0, self::MAX_METADATA_BYTES + 1);
        if ($raw === false || strlen($raw) > self::MAX_METADATA_BYTES) {
            return null;
        }
        $meta = json_decode($raw, true);
        if (!is_string($meta['path'] ?? null) || $meta['path'] === '' || !is_int($meta['time'] ?? null)
            || !is_int($meta['size'] ?? null) || $meta['size'] < 0 || $meta['size'] > self::MAX_FILE_BYTES) {
            return null;
        }
        return $meta;
    }

    public static function list_all($path_filter = '', $limit = 50)
    {
        $dir = self::dir(false);
        if (is_wp_error($dir)) {
            return $dir;
        }
        if ($dir === '' || !is_dir($dir)) {
            return [];
        }

        $rows = [];
        foreach (scandir($dir, SCANDIR_SORT_DESCENDING) ?: [] as $file) {
            if (!preg_match('/^(' . self::ID_PATTERN . ')\.json$/D', $file, $match)) {
                continue;
            }
            $meta = self::metadata($dir . '/' . $match[1]);
            if (!$meta || ($path_filter !== '' && stripos($meta['path'], $path_filter) === false)) {
                continue;
            }
            $rows[] = ['id' => $match[1]] + $meta;
            if (count($rows) >= $limit) {
                break;
            }
        }
        return $rows;
    }

    /**
     * @return array|WP_Error
     */
    private static function lookup($id)
    {
        if (!is_string($id) || !preg_match('/^' . self::ID_PATTERN . '$/D', $id)) {
            return new WP_Error('invalid_backup_id', 'Invalid backup id.');
        }
        $dir = self::dir();
        if (is_wp_error($dir)) {
            return $dir;
        }

        $meta = self::metadata($dir . '/' . $id);
        if (!$meta) {
            return new WP_Error('backup_not_found', 'Backup not found: ' . $id);
        }

        $target = AI_Bridge_Paths::resolve($meta['path']);
        if (is_wp_error($target) || self::is_backup_path($target) || (file_exists($target) && !is_file($target))) {
            return new WP_Error('path_not_allowed', 'Backup target path is not allowed: ' . $meta['path']);
        }
        return ['path' => $target, 'archive' => $dir . '/' . $id . '.bak', 'size' => $meta['size']];
    }

    /**
     * @return array|WP_Error
     */
    public static function restore($id)
    {
        $entry = self::lookup($id);
        if (is_wp_error($entry)) {
            return $entry;
        }

        $backup_bytes = @file_get_contents($entry['archive'], false, null, 0, $entry['size'] + 1);
        if ($backup_bytes === false || strlen($backup_bytes) !== $entry['size']) {
            return new WP_Error('restore_failed', 'Incomplete or invalid backup archive: ' . $id);
        }
        $target_path = $entry['path'];
        $previous = self::save($target_path);
        if (is_wp_error($previous)) {
            return $previous;
        }
        require_once __DIR__ . '/file-io.php';
        $written = ai_bridge_atomic_write($target_path, $backup_bytes);
        if (is_wp_error($written)) {
            return new WP_Error('restore_failed', 'Could not restore: ' . $target_path . ' (' . $written->get_error_message() . ')');
        }
        return ['restored' => $target_path, 'backup_of_replaced_file' => $previous];
    }

    /**
     * Returns a compact line-by-line preview/diff comparing a text backup with the current file on disk.
     *
     * @return array|WP_Error
     */
    public static function preview($id, $max_bytes = 65536)
    {
        $entry = self::lookup($id);
        if (is_wp_error($entry)) {
            return $entry;
        }
        $max_bytes = max(0, min((int) $max_bytes, self::MAX_FILE_BYTES));
        $size = $entry['size'];
        if ($size > $max_bytes) {
            return ['binary' => false, 'too_large' => true, 'size' => $size, 'diff' => ''];
        }
        $backup_content = @file_get_contents($entry['archive'], false, null, 0, $size + 1);
        $exists_now = is_file($entry['path']);
        $current_content = $exists_now ? @file_get_contents($entry['path'], false, null, 0, $max_bytes + 1) : '';
        if ($backup_content === false || strlen($backup_content) !== $size || $current_content === false) {
            return new WP_Error('preview_failed', 'Could not read files for backup preview: ' . $id);
        }
        if (strlen($current_content) > $max_bytes) {
            return ['binary' => false, 'too_large' => true, 'size' => $size, 'diff' => ''];
        }
        if (strpos($backup_content, "\0") !== false || preg_match('//u', $backup_content) !== 1
            || strpos($current_content, "\0") !== false || preg_match('//u', $current_content) !== 1) {
            return ['binary' => true, 'too_large' => false, 'size' => $size, 'diff' => ''];
        }
        if ($exists_now && $current_content === $backup_content) {
            return ['binary' => false, 'too_large' => false, 'identical' => true, 'size' => $size, 'diff' => ''];
        }

        $old_lines = $exists_now ? preg_split('/\r?\n/', $current_content) : [];
        $new_lines = preg_split('/\r?\n/', $backup_content);
        $diff_lines = self::simple_diff($old_lines, $new_lines, 120);
        return [
            'binary' => false,
            'too_large' => false,
            'identical' => false,
            'exists_now' => $exists_now,
            'size' => $size,
            'diff' => implode("\n", $diff_lines),
        ];
    }

    /**
     * Minimal unified-style diff (current -> backup) capped at $max_output lines.
     */
    private static function simple_diff(array $current, array $backup, $max_output = 120)
    {
        $m = count($current);
        $n = count($backup);
        $start = 0;
        while ($start < $m && $start < $n && $current[$start] === $backup[$start]) {
            $start++;
        }
        $end_c = $m - 1;
        $end_b = $n - 1;
        while ($end_c >= $start && $end_b >= $start && $current[$end_c] === $backup[$end_b]) {
            $end_c--;
            $end_b--;
        }

        $out = [];
        $ctx_start = max(0, $start - 2);
        if ($ctx_start > 0) {
            $out[] = sprintf('@@ -%d +%d @@', $ctx_start + 1, $ctx_start + 1);
        }
        for ($i = $ctx_start; $i < $start; $i++) {
            $out[] = '  ' . $current[$i];
        }
        for ($i = $start; $i <= $end_c; $i++) {
            $out[] = '- ' . $current[$i];
            if (count($out) >= $max_output) {
                $out[] = '... [diff truncated]';
                return $out;
            }
        }
        for ($i = $start; $i <= $end_b; $i++) {
            $out[] = '+ ' . $backup[$i];
            if (count($out) >= $max_output) {
                $out[] = '... [diff truncated]';
                return $out;
            }
        }
        $ctx_end = min($m - 1, $end_c + 2);
        for ($i = $end_c + 1; $i <= $ctx_end; $i++) {
            $out[] = '  ' . $current[$i];
        }
        return $out;
    }

    /**
     * Resolves a validated database export file path for download.
     *
     * @return string|WP_Error
     */
    public static function export_file_path($id)
    {
        if (!is_string($id) || !preg_match('/^db-' . self::ID_PATTERN . '$/D', $id)) {
            return new WP_Error('invalid_backup_id', 'Invalid database export id.');
        }
        $dir = self::dir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        $target = $dir . '/' . $id . '.sql.bak';
        if (!self::regular_file($target)) {
            return new WP_Error('backup_not_found', 'Database export not found: ' . $id);
        }
        return $target;
    }

    public static function list_exports($limit = 50)
    {
        $dir = self::dir(false);
        if (is_wp_error($dir)) {
            return $dir;
        }
        if ($dir === '' || !is_dir($dir)) {
            return [];
        }
        $rows = [];
        foreach (scandir($dir, SCANDIR_SORT_DESCENDING) ?: [] as $name) {
            $file = $dir . '/' . $name;
            if (!preg_match('/^(db-' . self::ID_PATTERN . ')\.sql\.bak$/D', $name, $match) || !self::regular_file($file)) {
                continue;
            }
            $rows[] = [
                'id' => $match[1],
                'file' => wp_normalize_path($file),
                'time' => (int) filemtime($file),
                'size' => (int) filesize($file),
            ];
            if (count($rows) >= $limit) {
                break;
            }
        }
        return $rows;
    }

    /**
     * @return true|WP_Error
     */
    public static function delete($id)
    {
        $dir = self::dir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        if (is_string($id) && preg_match('/^' . self::ID_PATTERN . '$/D', $id)) {
            $removed = false;
            foreach (['.bak', '.json'] as $ext) {
                $target = $dir . '/' . $id . $ext;
                if (self::regular_file($target) && @unlink($target)) {
                    $removed = true;
                }
            }
            return $removed ? true : new WP_Error('backup_not_found', 'Backup not found: ' . $id);
        }
        if (is_string($id) && preg_match('/^db-' . self::ID_PATTERN . '$/D', $id)) {
            $target = $dir . '/' . $id . '.sql.bak';
            if (self::regular_file($target) && @unlink($target)) {
                return true;
            }
            return new WP_Error('backup_not_found', 'Database export not found: ' . $id);
        }
        return new WP_Error('invalid_backup_id', 'Invalid backup id.');
    }

    public static function prune()
    {
        self::remove_archives(time() - self::RETENTION_DAYS * DAY_IN_SECONDS);
    }

    /**
     * Uninstall also removes recent archives. A configured directory can contain unrelated files.
     */
    public static function remove_archives($cutoff)
    {
        $dir = self::dir(false);
        if (is_wp_error($dir) || $dir === '' || !is_dir($dir)) {
            return;
        }
        $pattern = '/^(?:' . self::ID_PATTERN . '\.(?:bak|json)|db-' . self::ID_PATTERN . '\.sql\.bak(?:\.tmp)?)$/D';
        foreach (scandir($dir, SCANDIR_SORT_NONE) ?: [] as $name) {
            $path = $dir . '/' . $name;
            if (!preg_match($pattern, $name) || !self::regular_file($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if ($cutoff === null || ($mtime !== false && $mtime < $cutoff)) {
                @unlink($path);
            }
        }
    }
}
