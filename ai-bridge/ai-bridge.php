<?php
/**
 * Plugin Name: AI Bridge
 * Description: MCP server that lets AI agents manage this WordPress site: files, database, PHP, WP-CLI, content, plugins and themes. Access is per token and every call is logged.
 * Version: 1.5.4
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

define('AI_BRIDGE_VERSION', '1.5.4');
define('AI_BRIDGE_DB_VERSION', '2');
define('AI_BRIDGE_DIR', __DIR__ . '/');

// Keep ordinary page views small. WordPress resolves class callbacks when their hooks run.
spl_autoload_register(static function ($class) {
    if (stripos($class, 'AI_Bridge_') !== 0) {
        return;
    }
    $name = strtolower(substr($class, strlen('AI_Bridge_')));
    if (in_array($name, ['admin', 'auth', 'backup', 'connect', 'htaccess', 'logger', 'oauth', 'paths', 'server', 'store', 'tools', 'updater'], true)) {
        require_once AI_BRIDGE_DIR . 'includes/class-' . $name . '.php';
    }
});

// Keep the Abilities API hooks available even when no MCP client is connected.
add_action('ai_bridge_register_tools', 'ai_bridge_register_builtin_tools');
require_once AI_BRIDGE_DIR . 'includes/tools-abilities.php';

function ai_bridge_register_builtin_tools()
{
    require_once AI_BRIDGE_DIR . 'includes/tools-files.php';
    require_once AI_BRIDGE_DIR . 'includes/tools-database.php';
    require_once AI_BRIDGE_DIR . 'includes/tools-code.php';
    require_once AI_BRIDGE_DIR . 'includes/tools-wordpress.php';
    require_once AI_BRIDGE_DIR . 'includes/tools-site.php';
    ai_bridge_register_file_tools();
    ai_bridge_register_database_tools();
    ai_bridge_register_code_tools();
    ai_bridge_register_wordpress_tools();
    ai_bridge_register_site_tools();
}

if (is_admin()) {
    AI_Bridge_Admin::init();
    if (is_multisite()) {
        // Existing network-activated subsites may never have received an activation hook.
        add_action('admin_init', 'ai_bridge_schedule_cleanup');
    }
}

add_action('plugins_loaded', 'ai_bridge_maybe_upgrade');
add_action('init', 'ai_bridge_load_textdomain');
if (isset($_GET['ai_bridge_oauth']) || strpos((string) ($_SERVER['REQUEST_URI'] ?? ''), '/.well-known/') !== false) {
    AI_Bridge_OAuth::init();
}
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
        ai_bridge_schedule_cleanup();
    }
}

function ai_bridge_activate()
{
    ai_bridge_install();
    add_option('ai_bridge_enabled', '0');
    ai_bridge_schedule_cleanup();
}

function ai_bridge_schedule_cleanup()
{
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
