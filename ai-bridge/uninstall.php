<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/class-backup.php';

function ai_bridge_uninstall_site()
{
    global $wpdb;

    // Keep access controls in place if any archives survived deletion. Never own a custom folder.
    AI_Bridge_Backup::remove_archives(null);
    if (!defined('AI_BRIDGE_BACKUP_DIR') || !AI_BRIDGE_BACKUP_DIR) {
        $backup_dir = AI_Bridge_Backup::dir(false);
        $files = is_string($backup_dir) && $backup_dir !== '' && is_dir($backup_dir) ? scandir($backup_dir) : false;
        if ($files !== false && !array_diff($files, ['.', '..', '.htaccess', 'index.php'])) {
            @unlink($backup_dir . '/.htaccess');
            @unlink($backup_dir . '/index.php');
            @rmdir($backup_dir);
        }
    }

    foreach (['ai_bridge_enabled', 'ai_bridge_tokens', 'ai_bridge_oauth_clients', 'ai_bridge_backup_key', 'ai_bridge_db_version', 'ai_bridge_share_abilities', 'ai_bridge_disable_php_exec', 'ai_bridge_disable_wp_cli'] as $option) {
        delete_option($option);
    }

    foreach (['ai_bridge_log', 'ai_bridge_credentials', 'ai_bridge_clients'] as $table) {
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $table);
    }
    wp_clear_scheduled_hook('ai_bridge_daily');
}

if (is_multisite() && function_exists('get_sites')) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $ai_bridge_blog_id) {
        switch_to_blog((int) $ai_bridge_blog_id);
        ai_bridge_uninstall_site();
        restore_current_blog();
    }
} else {
    ai_bridge_uninstall_site();
}
