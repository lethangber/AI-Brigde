<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function ai_bridge_uninstall_site()
{
    global $wpdb;

    $backup_dir = '';
    $custom_dir = defined('AI_BRIDGE_BACKUP_DIR') && AI_BRIDGE_BACKUP_DIR;
    if ($custom_dir) {
        $backup_dir = rtrim((string) AI_BRIDGE_BACKUP_DIR, '/\\');
    } else {
        $key = get_option('ai_bridge_backup_key');
        if ($key) {
            // Backups can hold wp-config.php and database dumps, so they must not outlive the plugin.
            $backup_dir = WP_CONTENT_DIR . '/ai-bridge-backups-' . $key;
        }
    }
    if ($backup_dir !== '' && is_dir($backup_dir)) {
        foreach (array_diff(scandir($backup_dir) ?: [], ['.', '..']) as $file) {
            // When using a custom folder, remove only AI Bridge backup files to avoid deleting unrelated files.
            if ($custom_dir && !preg_match('/^(\d{8}-\d{6}-[0-9a-f]{8}\.(bak|json)|db-\d{8}-\d{6}-[0-9a-f]{8}\.sql\.bak(\.tmp)?|\.htaccess|index\.php)$/', $file)) {
                continue;
            }
            @unlink($backup_dir . '/' . $file);
        }
        @rmdir($backup_dir);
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
