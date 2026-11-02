<?php
// Isolated rendering fixture. No WordPress account or real credentials are used.
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
define('AI_BRIDGE_VERSION', '1.2.0');
define('AI_BRIDGE_DIR', dirname(__DIR__) . '/ai-bridge/');
class AI_Bridge_Server { public static function url() { return 'https://example.test/wp-json/ai-bridge/v1/mcp'; } }
class AI_Bridge_Auth {
    public static function is_enabled() { return true; }
    public static function transport_is_secure() { return true; }
}
function get_current_user_id() { return 1; }
function wp_get_current_user() { return (object) ['ID' => 1]; }
function get_transient($key) { return ['method' => 'token', 'header' => 'Bearer fixture-only']; }
function delete_transient($key) {}
function wp_unslash($s) { return $s; }
function sanitize_key($s) { return $s; }
function home_url() { return 'https://example.test'; }
function wp_parse_url($s, $component = -1) { return parse_url($s, $component); }
function is_ssl() { return true; }
function admin_url($s) { return 'https://example.test/wp-admin/' . $s; }
function wp_is_application_passwords_available_for_user($u) { return true; }
function esc_html_e($s, $domain) { echo htmlspecialchars($s); }
function __($s, $domain) { return $s; }
function esc_url($s) { return htmlspecialchars($s); }
function wp_nonce_field($s) {}
function submit_button($s, $type, $name, $wrap) { echo '<button type="submit" class="button">' . htmlspecialchars($s) . '</button>'; }
function plugins_url($s, $file) { return $s; }
function wp_json_encode($s, $flags = 0) { return json_encode($s, $flags); }
$_GET = ['method' => 'token', 'tool' => 'cursor'];
require AI_BRIDGE_DIR . 'includes/class-connect.php';
echo '<style>body{font:13px/1.5 -apple-system,"Segoe UI",sans-serif;background:#f0f0f1;padding:20px;color:#1d2327}.button{font:inherit;padding:5px 12px;background:#f6f7f7;color:#2271b1;border:1px solid #2271b1;border-radius:3px;cursor:pointer}.screen-reader-text{position:absolute;clip-path:inset(50%);width:1px;height:1px;overflow:hidden}h3{font-size:14px}</style>';
AI_Bridge_Connect::render();
