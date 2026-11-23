<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

$ai_bridge_key = get_option('ai_bridge_backup_key');
if ($ai_bridge_key) {
    // Backups can hold wp-config.php and database dumps, so they must not outlive the plugin.
    $ai_bridge_dir = WP_CONTENT_DIR . '/ai-bridge-backups-' . $ai_bridge_key;
    if (is_dir($ai_bridge_dir)) {
        foreach (array_diff(scandir($ai_bridge_dir), ['.', '..']) as $ai_bridge_file) {
            @unlink($ai_bridge_dir . '/' . $ai_bridge_file);
        }
        @rmdir($ai_bridge_dir);
    }
}

foreach (['ai_bridge_enabled', 'ai_bridge_tokens', 'ai_bridge_oauth_clients', 'ai_bridge_backup_key', 'ai_bridge_db_version', 'ai_bridge_share_abilities'] as $ai_bridge_option) {
    delete_option($ai_bridge_option);
}

foreach (['ai_bridge_log', 'ai_bridge_credentials', 'ai_bridge_clients'] as $ai_bridge_table) {
    $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $ai_bridge_table);
}
wp_clear_scheduled_hook('ai_bridge_daily');
