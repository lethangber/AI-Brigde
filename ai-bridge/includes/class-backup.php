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
        if (strpos($normalized, '/ai-bridge-backups-') !== false) {
            return true;
        }
        if (defined('AI_BRIDGE_BACKUP_DIR') && AI_BRIDGE_BACKUP_DIR) {
            $custom = rtrim(wp_normalize_path((string) AI_BRIDGE_BACKUP_DIR), '/');
            return $normalized === $custom || strpos($normalized, $custom . '/') === 0;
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

        $previous = self::save($meta['path']);
        if (is_wp_error($previous)) {
            return $previous;
        }
        wp_mkdir_p(dirname($meta['path']));
        if (!copy($dir . '/' . $id . '.bak', $meta['path'])) {
            return new WP_Error('restore_failed', 'Could not restore: ' . $meta['path']);
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($meta['path'], true);
        }
        return ['restored' => $meta['path'], 'backup_of_replaced_file' => $previous];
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
