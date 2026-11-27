<?php
// Renders the admin screen with sample data for a visual check. No WordPress, account or real credential.
// Usage: php tests/admin-fixture.php <tab> [wp-admin css URL]...
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
define('AI_BRIDGE_VERSION', '1.5.0');
define('AI_BRIDGE_DIR', dirname(__DIR__) . '/ai-bridge/');
$tab = $argv[1] ?? 'connect';
$now = time();

class AI_Bridge_Backup {
    const RETENTION_DAYS = 14;
    public static function list_all($filter = '', $limit = 50) {
        return [['id' => '20261123-091500-a1b2c3d4', 'path' => '/var/www/html/wp-content/themes/x/functions.php', 'time' => time() - 600, 'size' => 4210]];
    }
    public static function list_exports($limit = 50) {
        return [['id' => 'db-20261123-091000-deadbeef', 'file' => '/var/www/html/wp-content/ai-bridge-backups-x/db-20261123-091000-deadbeef.sql.bak', 'time' => time() - 900, 'size' => 128400]];
    }
    public static function preview($id) {
        return ['binary' => false, 'too_large' => false, 'identical' => false, 'diff' => "  <?php\n- return 2;\n+ return 1;"];
    }
}

class AI_Bridge_Server { public static function url() { return 'https://example.test/wp-json/ai-bridge/v1/mcp'; } }
class AI_Bridge_Auth {
    public static function is_enabled() { return true; }
    public static function transport_is_secure() { return true; }
    public static function user_is_allowed($id) { return true; }
    public static function all() {
        $now = time();
        return [
            'a1' => ['kind' => 'oauth', 'label' => 'Claude', 'scope' => 'full', 'last_used' => $now - 300, 'expires' => $now + 3600, 'refresh_expires' => $now + 20 * DAY_IN_SECONDS],
            'b2' => ['kind' => 'token', 'label' => 'Cursor', 'scope' => 'content', 'last_used' => $now - 2 * DAY_IN_SECONDS, 'expires' => 0, 'refresh_expires' => 0],
            'c3' => ['kind' => 'token', 'label' => 'SEO audit', 'scope' => 'read', 'last_used' => 0, 'expires' => $now - DAY_IN_SECONDS, 'refresh_expires' => 0],
        ];
    }
}
class AI_Bridge_Logger {
    const RETENTION_DAYS = 30;
    public static function stats() { return ['calls' => 128, 'errors' => 3, 'last' => gmdate('Y-m-d H:i:s', time() - 300)]; }
    public static function recent() {
        $row = static function ($ago, $tool, $status, $ms, $message, $args) {
            return (object) ['created_at' => gmdate('Y-m-d H:i:s', time() - $ago), 'tool' => $tool, 'status' => $status, 'duration_ms' => $ms,
                'connection' => 'Claude', 'ip' => '203.0.113.7', 'message' => $message, 'arguments' => $args];
        };
        return [
            $row(300, 'page_check', 'ok', 412, '', '{"url":"/kontakt/"}'),
            $row(320, 'post_save', 'ok', 88, '', '{"id":42,"meta":{"rank_math_title":"Kontakt"}}'),
            $row(900, 'file_edit', 'error', 12, 'old_text was not found in the file.', '{"path":"wp-content/themes/x/functions.php"}'),
            $row(1800, 'php_execute', 'running', 0, '', '{"code":"[redacted]"}'),
        ];
    }
}
class AI_Bridge_Updater {
    public static function latest() { return ['version' => '1.3.0']; }
    public static function auto_update_is_on() { return false; }
}
function wp_register_ability() {}
function get_current_user_id() { return 1; }
function wp_get_current_user() { return (object) ['ID' => 1]; }
// AIB_FIXTURE_QUERY holds extra query arguments; secret=1 stands in for a token created a moment ago.
parse_str((string) getenv('AIB_FIXTURE_QUERY'), $fixture_query);
function get_transient($key) {
    global $fixture_query;
    return empty($fixture_query['secret']) ? null : ['method' => 'token', 'header' => 'Bearer fixture-only'];
}
function delete_transient($key) {}
function get_option($key) { return ['ai_bridge_share_abilities' => '1', 'date_format' => 'j. F Y'][$key] ?? false; }
function wp_unslash($s) { return $s; }
function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($s)); }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function is_wp_error($thing) { return false; }
function get_userdata($id) { return (object) ['ID' => $id, 'user_login' => 'admin']; }
function size_format($bytes) { return round($bytes / 1024, 1) . ' KB'; }
function home_url() { return 'https://example.test'; }
function wp_parse_url($s, $component = -1) { return parse_url($s, $component); }
function is_ssl() { return true; }
function is_multisite() { return false; }
function admin_url($s = '') { return 'https://example.test/wp-admin/' . $s; }
function self_admin_url($s = '') { return admin_url($s); }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
// AIB_ASSET_BASE is the URL of the ai-bridge folder; it defaults to a file:// URL.
function plugins_url($s, $file) { return (getenv('AIB_ASSET_BASE') ?: 'file:///' . str_replace('\\', '/', AI_BRIDGE_DIR)) . $s; }
function wp_is_application_passwords_available_for_user($u) { return true; }
function __($s, $domain = '') { return $s; }
function esc_html__($s, $domain = '') { return htmlspecialchars($s); }
function esc_html_e($s, $domain = '') { echo htmlspecialchars($s); }
function esc_attr_e($s, $domain = '') { echo htmlspecialchars($s); }
function esc_html($s) { return htmlspecialchars((string) $s); }
function esc_attr($s) { return htmlspecialchars((string) $s); }
function esc_url($s) { return htmlspecialchars($s); }
function wp_nonce_field($s) {}
function submit_button($s, $type, $name, $wrap) {
    $class = $type === 'link-delete' ? 'button-link button-link-delete' : 'button' . ($type === 'primary' ? ' button-primary' : '');
    echo '<button type="submit" class="' . $class . '">' . htmlspecialchars($s) . '</button>';
}
function human_time_diff($from) { $d = time() - $from; return $d < 3600 ? round($d / 60) . ' mins' : round($d / 86400) . ' days'; }
function wp_date($format, $time) { return date($format === 'j. F Y' ? 'j F Y' : $format, $time); }
function wp_json_encode($s, $flags = 0) { return json_encode($s, $flags); }
$_GET = $_REQUEST = ['tab' => $tab] + $fixture_query;

require AI_BRIDGE_DIR . 'includes/class-connect.php';
require AI_BRIDGE_DIR . 'includes/class-admin.php';

echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>AI Bridge fixture</title>';
foreach (array_slice($argv, 2) as $css) {
    echo '<link rel="stylesheet" href="' . htmlspecialchars($css) . '">';
}
echo '<link rel="stylesheet" href="' . htmlspecialchars(plugins_url('assets/admin.css', '')) . '">';
echo '<style>body{background:#f0f0f1;margin:0;padding:10px 20px}</style></head><body class="wp-admin wp-core-ui"><div id="wpcontent" style="margin:0;padding:0">';
AI_Bridge_Admin::render();
echo '</div></body></html>';
