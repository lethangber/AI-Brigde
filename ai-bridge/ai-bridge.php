<?php
/**
 * Plugin Name: AI Bridge
 * Description: MCP server that lets AI agents manage this WordPress site: files, database, PHP, WP-CLI, content, plugins and themes. Access is per token and every call is logged.
 * Version: 1.5.2
 * Requires at least: 5.7
 * Requires PHP: 7.4
 * Author: thang.me by me-toolkit.com
 * Author URI: https://me-toolkit.com
 * Update URI: https://github.com/lethangber/AI-Brigde
 * License: GPL-2.0-or-later
 * Text Domain: ai-bridge
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('AI_BRIDGE_VERSION', '1.5.2');
define('AI_BRIDGE_DB_VERSION', '2');
define('AI_BRIDGE_DIR', __DIR__ . '/');

require_once AI_BRIDGE_DIR . 'includes/class-store.php';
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
require_once AI_BRIDGE_DIR . 'includes/tools-abilities.php';
require_once AI_BRIDGE_DIR . 'includes/tools-site.php';

if (is_admin()) {
    require_once AI_BRIDGE_DIR . 'includes/class-connect.php';
    require_once AI_BRIDGE_DIR . 'includes/class-admin.php';
    AI_Bridge_Admin::init();
}

add_action('plugins_loaded', 'ai_bridge_maybe_upgrade');
add_action('init', 'ai_bridge_load_textdomain');
AI_Bridge_OAuth::init();
AI_Bridge_Updater::init();
add_action('rest_api_init', ['AI_Bridge_Server', 'register_routes']);
add_action('rest_api_init', ['AI_Bridge_OAuth', 'register_routes']);
add_action('ai_bridge_daily', ['AI_Bridge_OAuth', 'prune']);
add_action('ai_bridge_daily', ['AI_Bridge_Logger', 'prune']);
add_action('ai_bridge_daily', ['AI_Bridge_Backup', 'prune']);

register_activation_hook(__FILE__, 'ai_bridge_activate');
register_deactivation_hook(__FILE__, 'ai_bridge_deactivate');

function ai_bridge_install()
{
    AI_Bridge_Logger::install();
    // Until the tables hold every credential, the old options stay and the next request tries again.
    if (AI_Bridge_Store::install()) {
        // Autoloaded, because every request compares it.
        update_option('ai_bridge_db_version', AI_BRIDGE_DB_VERSION, true);
    }
}

/**
 * Updates do not run the activation hook, and the MCP route needs the new tables before any admin
 * screen is opened, so the check runs on every request.
 */
function ai_bridge_maybe_upgrade()
{
    if (get_option('ai_bridge_db_version') !== AI_BRIDGE_DB_VERSION) {
        ai_bridge_install();
    }
}

function ai_bridge_activate()
{
    ai_bridge_install();
    add_option('ai_bridge_enabled', '0');
    if (!wp_next_scheduled('ai_bridge_daily')) {
        wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'ai_bridge_daily');
    }
}

function ai_bridge_load_textdomain()
{
    load_plugin_textdomain('ai-bridge', false, dirname(plugin_basename(__FILE__)) . '/languages');
}

function ai_bridge_deactivate()
{
    wp_clear_scheduled_hook('ai_bridge_daily');
}
