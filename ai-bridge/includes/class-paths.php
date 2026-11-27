<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Resolves tool paths and keeps them inside the WordPress installation, symlinks included.
 */
class AI_Bridge_Paths
{
    /**
     * @return string|WP_Error Absolute path with forward slashes. The final segments may not exist yet.
     */
    public static function resolve($path)
    {
        $path = str_replace('\\', '/', (string) $path);
        if ($path === '' || strpos($path, "\0") !== false) {
            return new WP_Error('invalid_path', 'Invalid path.');
        }
        if ($path[0] !== '/' && !preg_match('#^[A-Za-z]:/#', $path)) {
            $path = wp_normalize_path(ABSPATH) . $path;
        }

        $path = self::collapse($path);
        $tail = [];
        $probe = $path;
        while (!file_exists($probe) && !is_link($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            array_unshift($tail, basename($probe));
            $probe = $parent;
        }

        $real = realpath($probe);
        if ($real === false) {
            return new WP_Error('invalid_path', 'Path cannot be resolved: ' . $path);
        }
        $resolved = rtrim(wp_normalize_path($real), '/');
        if ($tail) {
            $resolved .= '/' . implode('/', $tail);
        }

        if (!self::is_allowed($resolved)) {
            return new WP_Error('path_not_allowed', 'Path is outside the WordPress installation: ' . $resolved);
        }
        return $resolved;
    }

    public static function is_secret($path)
    {
        $name = strtolower(basename($path));
        if (AI_Bridge_Backup::is_backup_path($path)) {
            return true;
        }
        if (in_array($name, ['wp-config.php', 'local-config.php', '.htpasswd', 'auth.json', 'id_rsa', 'id_ed25519', 'id_ecdsa', 'id_dsa', '.netrc', '.npmrc', '.pgpass', '.my.cnf'], true)) {
            return true;
        }
        if (strpos($name, '.env') === 0 || (strpos($name, 'wp-config') === 0 && $name !== 'wp-config-sample.php')) {
            return true;
        }
        if (preg_match('/^(credentials|service[-_]?account).*\.json$/', $name)) {
            return true;
        }
        return (bool) preg_match('/\.(pem|key|p12|pfx|kdbx|jks|sql|sql\.gz)$/', $name);
    }

    public static function is_protected_dir($path)
    {
        $path = rtrim($path, '/');
        $critical = [ABSPATH, ABSPATH . 'wp-admin', ABSPATH . 'wp-includes', WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root(), wp_upload_dir(null, false)['basedir']];
        foreach ($critical as $dir) {
            $real = realpath($dir);
            if ($real !== false && self::same($path, rtrim(wp_normalize_path($real), '/'))) {
                return true;
            }
        }
        return false;
    }

    public static function is_allowed($path)
    {
        // wp-config.php may sit one level above the WordPress root.
        $config = realpath(dirname(ABSPATH) . '/wp-config.php');
        if ($config !== false && self::same($path, wp_normalize_path($config))) {
            return true;
        }
        // With WordPress in a subfolder, the rewrite rules sit in the home folder above it.
        if (class_exists('AI_Bridge_Htaccess') && self::same($path, AI_Bridge_Htaccess::default_path())) {
            return true;
        }

        $roots = apply_filters('ai_bridge_allowed_roots', [ABSPATH, WP_CONTENT_DIR]);
        foreach ($roots as $root) {
            $real = realpath($root);
            if ($real === false) {
                continue;
            }
            $real = rtrim(wp_normalize_path($real), '/');
            if (self::same($path, $real) || self::starts_with($path, $real . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolves an existing path (following symlinks) and confirms it stays within allowed roots.
     *
     * @return string|null Normalized real path, or null when broken or outside allowed roots.
     */
    public static function real_allowed($path)
    {
        $real = realpath($path);
        if ($real === false) {
            return null;
        }
        $normalized = rtrim(wp_normalize_path($real), '/');
        return self::is_allowed($normalized) ? $normalized : null;
    }

    private static function collapse($path)
    {
        $prefix = '';
        if (preg_match('#^[A-Za-z]:#', $path)) {
            $prefix = substr($path, 0, 2);
            $path = substr($path, 2);
        }

        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }
        return $prefix . '/' . implode('/', $parts);
    }

    private static function same($a, $b)
    {
        return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($a, $b) === 0 : $a === $b;
    }

    private static function starts_with($path, $prefix)
    {
        return self::same(substr($path, 0, strlen($prefix)), $prefix);
    }
}
