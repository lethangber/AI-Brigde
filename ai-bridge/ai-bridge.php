<?php
/**
 * Plugin Name: AI Bridge
 * Description: MCP server that lets AI agents manage this WordPress site: files, database, PHP, WP-CLI, content, plugins and themes. Access is per token and every call is logged.
 * Version: 1.2.0
 * Requires at least: 5.7
 * Requires PHP: 7.4
 * Author: thang.me by me-toolkit.com
 * Author URI: https://me-toolkit.com
 * Update URI: https://github.com/lethangber/AI-Brigde
 * License: GPL-2.0-or-later
 * Text Domain: ai-bridge
 */

if (!defined('ABSPATH')) {
    exit;
}

define('AI_BRIDGE_VERSION', '1.2.0');
define('AI_BRIDGE_DB_VERSION', '1');
define('AI_BRIDGE_DIR', __DIR__ . '/');

require_once AI_BRIDGE_DIR . 'includes/class-auth.php';
require_once AI_BRIDGE_DIR . 'includes/class-logger.php';
require_once AI_BRIDGE_DIR . 'includes/class-backup.php';
require_once AI_BRIDGE_DIR . 'includes/class-paths.php';
require_once AI_BRIDGE_DIR . 'includes/class-htaccess.php';
require_once AI_BRIDGE_DIR . 'includes/class-tools.php';
require_once AI_BRIDGE_DIR . 'includes/class-server.php';
require_once AI_BRIDGE_DIR . 'includes/class-oauth.php';
require_once AI_BRIDGE_DIR . 'includes/class-updater.php';
require_once AI_BRIDGE_DIR . 'includes/tools-files.php';
require_once AI_BRIDGE_DIR . 'includes/tools-database.php';
require_once AI_BRIDGE_DIR . 'includes/tools-code.php';
require_once AI_BRIDGE_DIR . 'includes/tools-wordpress.php';

if (is_admin()) {
    require_once AI_BRIDGE_DIR . 'includes/class-connect.php';
    require_once AI_BRIDGE_DIR . 'includes/class-admin.php';
    AI_Bridge_Admin::init();
}

AI_Bridge_OAuth::init();
AI_Bridge_Updater::init();
add_action('rest_api_init', ['AI_Bridge_Server', 'register_routes']);
add_action('rest_api_init', ['AI_Bridge_OAuth', 'register_routes']);
add_action('ai_bridge_daily', ['AI_Bridge_OAuth', 'prune']);
add_action('ai_bridge_daily', ['AI_Bridge_Logger', 'prune']);
add_action('ai_bridge_daily', ['AI_Bridge_Backup', 'prune']);

register_activation_hook(__FILE__, 'ai_bridge_activate');
register_deactivation_hook(__FILE__, 'ai_bridge_deactivate');

function ai_bridge_activate()
{
    AI_Bridge_Logger::install();
    add_option('ai_bridge_enabled', '0');
    if (!wp_next_scheduled('ai_bridge_daily')) {
        wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'ai_bridge_daily');
    }
}

function ai_bridge_deactivate()
{
    wp_clear_scheduled_hook('ai_bridge_daily');
}
