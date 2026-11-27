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

    /**
     * @return string|WP_Error
     */
    public static function dir()
    {
        if (defined('AI_BRIDGE_BACKUP_DIR') && AI_BRIDGE_BACKUP_DIR) {
            $dir = rtrim(wp_normalize_path((string) AI_BRIDGE_BACKUP_DIR), '/');
        } else {
            $key = get_option('ai_bridge_backup_key');
            if (!$key) {
                $key = strtolower(wp_generate_password(24, false));
                update_option('ai_bridge_backup_key', $key, false);
            }
            $dir = WP_CONTENT_DIR . '/ai-bridge-backups-' . $key;
        }
        if (!is_dir($dir)) {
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
        if (filesize($path) > self::MAX_FILE_BYTES) {
            return new WP_Error('backup_too_large', 'File is too large to back up automatically: ' . $path);
        }

        $dir = self::dir();
        if (is_wp_error($dir)) {
            return $dir;
        }

        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        if (!copy($path, $dir . '/' . $id . '.bak')) {
            return new WP_Error('backup_failed', 'Could not back up: ' . $path);
        }
        file_put_contents($dir . '/' . $id . '.json', wp_json_encode(['path' => $path, 'time' => time(), 'size' => filesize($path)]));
        return $id;
    }

    public static function list_all($path_filter = '', $limit = 50)
    {
        $dir = self::dir();
        if (is_wp_error($dir)) {
            return $dir;
        }

        $rows = [];
        $files = glob($dir . '/*.json') ?: [];
        rsort($files);
        foreach ($files as $file) {
            $meta = json_decode((string) file_get_contents($file), true);
            if (!is_array($meta) || ($path_filter !== '' && stripos((string) $meta['path'], $path_filter) === false)) {
                continue;
            }
            $rows[] = ['id' => basename($file, '.json')] + $meta;
            if (count($rows) >= $limit) {
                break;
            }
        }
        return $rows;
    }

    /**
     * @return array|WP_Error
     */
    public static function restore($id)
    {
        if (!preg_match('/^\d{8}-\d{6}-[0-9a-f]{8}$/', $id)) {
            return new WP_Error('invalid_backup_id', 'Invalid backup id.');
        }
        $dir = self::dir();
        if (is_wp_error($dir)) {
            return $dir;
        }

        $meta = json_decode((string) @file_get_contents($dir . '/' . $id . '.json'), true);
        if (!is_array($meta) || empty($meta['path']) || !is_string($meta['path']) || !is_file($dir . '/' . $id . '.bak')) {
            return new WP_Error('backup_not_found', 'Backup not found: ' . $id);
        }

        $target_path = $meta['path'];
        if (class_exists('AI_Bridge_Paths')) {
            $resolved = AI_Bridge_Paths::resolve($target_path);
            if (is_wp_error($resolved)) {
                return new WP_Error('path_not_allowed', 'Backup target path is not allowed: ' . $target_path);
            }
            $target_path = $resolved;
        }

        $previous = self::save($target_path);
        if (is_wp_error($previous)) {
            return $previous;
        }
        $backup_bytes = file_get_contents($dir . '/' . $id . '.bak');
        if ($backup_bytes === false) {
            return new WP_Error('restore_failed', 'Could not read backup archive: ' . $id);
        }
        if (function_exists('ai_bridge_atomic_write')) {
            $written = ai_bridge_atomic_write($target_path, $backup_bytes);
            if (is_wp_error($written)) {
                return new WP_Error('restore_failed', 'Could not restore: ' . $target_path . ' (' . $written->get_error_message() . ')');
            }
        } else {
            wp_mkdir_p(dirname($target_path));
            if (!copy($dir . '/' . $id . '.bak', $target_path)) {
                return new WP_Error('restore_failed', 'Could not restore: ' . $target_path);
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($target_path, true);
            }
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
        if (!preg_match('/^\d{8}-\d{6}-[0-9a-f]{8}$/', $id)) {
            return new WP_Error('invalid_backup_id', 'Invalid backup id.');
        }
        $dir = self::dir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        $bak_file = $dir . '/' . $id . '.bak';
        $meta = json_decode((string) @file_get_contents($dir . '/' . $id . '.json'), true);
        if (!is_array($meta) || empty($meta['path']) || !is_file($bak_file)) {
            return new WP_Error('backup_not_found', 'Backup not found: ' . $id);
        }
        $size = (int) filesize($bak_file);
        if ($size > $max_bytes) {
            return ['binary' => false, 'too_large' => true, 'size' => $size, 'diff' => ''];
        }
        $backup_content = (string) @file_get_contents($bak_file);
        if (strpos($backup_content, "\0") !== false || preg_match('//u', $backup_content) !== 1) {
            return ['binary' => true, 'too_large' => false, 'size' => $size, 'diff' => ''];
        }
        $current_path = (string) $meta['path'];
        $exists_now = is_file($current_path);
        $current_content = $exists_now ? (string) @file_get_contents($current_path) : '';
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
        if (!preg_match('/^db-\d{8}-\d{6}-[0-9a-f]{8}$/', (string) $id)) {
            return new WP_Error('invalid_backup_id', 'Invalid database export id.');
        }
        $dir = self::dir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        $target = $dir . '/' . $id . '.sql.bak';
        if (!is_file($target)) {
            return new WP_Error('backup_not_found', 'Database export not found: ' . $id);
        }
        return $target;
    }

    public static function list_exports($limit = 50)
    {
        $dir = self::dir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        $rows = [];
        $files = glob($dir . '/db-*.sql.bak') ?: [];
        rsort($files);
        foreach ($files as $file) {
            $rows[] = [
                'id' => basename($file, '.sql.bak'),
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
        if (preg_match('/^\d{8}-\d{6}-[0-9a-f]{8}$/', $id)) {
            $removed = false;
            foreach (['.bak', '.json'] as $ext) {
                $target = $dir . '/' . $id . $ext;
                if (is_file($target) && @unlink($target)) {
                    $removed = true;
                }
            }
            return $removed ? true : new WP_Error('backup_not_found', 'Backup not found: ' . $id);
        }
        if (preg_match('/^db-\d{8}-\d{6}-[0-9a-f]{8}$/', $id)) {
            $target = $dir . '/' . $id . '.sql.bak';
            if (is_file($target) && @unlink($target)) {
                return true;
            }
            return new WP_Error('backup_not_found', 'Database export not found: ' . $id);
        }
        return new WP_Error('invalid_backup_id', 'Invalid backup id.');
    }

    public static function prune()
    {
        $dir = self::dir();
        if (is_wp_error($dir)) {
            return;
        }
        $cutoff = time() - self::RETENTION_DAYS * DAY_IN_SECONDS;
        foreach (array_merge(glob($dir . '/*.bak') ?: [], glob($dir . '/*.json') ?: []) as $file) {
            if (filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }
}
