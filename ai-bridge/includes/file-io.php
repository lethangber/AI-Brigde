<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Replace only after writing every byte. Used by both MCP tools and admin restores.
 *
 * @return true|WP_Error
 */
function ai_bridge_atomic_write($path, $content)
{
    if (!is_dir(dirname($path)) && !wp_mkdir_p(dirname($path))) {
        return new WP_Error('mkdir_failed', 'Could not create: ' . dirname($path));
    }
    $temp = $path . '.aib-' . bin2hex(random_bytes(8)) . '.tmp';
    if (@file_put_contents($temp, $content, LOCK_EX) !== strlen($content)) {
        @unlink($temp);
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
