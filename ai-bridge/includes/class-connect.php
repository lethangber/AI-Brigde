<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "Connect your AI tool" wizard. Snippets are built in the browser from the catalog in connect.js,
 * so a secret created on this page is only ever rendered once and is never stored in the page's URL.
 */
class AI_Bridge_Connect
{
    public static function server_name()
    {
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        return 'ai-bridge-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($host)), '-');
    }

    public static function store_secret($method, $header, $note = '')
    {
        set_transient('ai_bridge_secret_' . get_current_user_id(), compact('method', 'header', 'note'), 2 * MINUTE_IN_SECONDS);
    }

    private static function take_secret()
    {
        $key = 'ai_bridge_secret_' . get_current_user_id();
        $secret = get_transient($key);
        delete_transient($key);
        return is_array($secret) ? $secret : null;
    }

    public static function render()
    {
        $tool = isset($_GET['tool']) ? sanitize_key(wp_unslash($_GET['tool'])) : 'claude-code';
        $method = isset($_GET['method']) ? sanitize_key(wp_unslash($_GET['method'])) : 'oauth';
        $data = [
            'url' => AI_Bridge_Server::url(),
            'name' => self::server_name(),
            'tool' => $tool,
            'method' => $method,
            'secret' => self::take_secret(),
            'enabled' => AI_Bridge_Auth::is_enabled(),
            'secure' => AI_Bridge_Auth::transport_is_secure(),
            'publicHttps' => is_ssl() && !preg_match('/(^localhost$|\.(localhost|test|local)$|^127\.)/', (string) wp_parse_url(home_url(), PHP_URL_HOST)),
        ];
        $post_url = admin_url('admin-post.php');
        $app_passwords_ok = function_exists('wp_is_application_passwords_available_for_user') && wp_is_application_passwords_available_for_user(wp_get_current_user());
        ?>
        <div class="aib-connect">
        <style>
            .aib-connect{max-width:1000px;margin:24px 0;color:#1d2327}
            .aib-connect .aib-section{margin:0;border-radius:0;border-bottom:0;padding:20px 24px}
            .aib-connect .aib-section:first-of-type{border-radius:8px 8px 0 0}
            .aib-connect .aib-section:last-of-type{border-bottom:1px solid #c3c4c7;border-radius:0 0 8px 8px}
            .aib-connect h2{margin:0 0 12px;font-size:18px}
            .aib-connect p{max-width:72ch}
            .aib-connect select#aib-tools{display:block;width:100%;max-width:440px;min-height:40px;font-size:14px}
            .aib-connect button:focus-visible{outline:2px solid #2271b1;outline-offset:3px}
            .aib-connect .aib-method:hover{border-color:#2271b1;background:#f6f7f7}
            .aib-connect .aib-method[aria-pressed=true]{background:#f0f6fc}
            .aib-connect .aib-method span{display:block;color:#50575e;line-height:1.6}
            .aib-feedback{padding:12px 16px;background:#f6f7f7;border-left:4px solid #2271b1}
            .aib-feedback[data-state=error]{border-color:#d63638}
            .aib-feedback[data-state=success]{border-color:#008a20}
            @media(max-width:600px){.aib-connect .aib-section{padding:16px}.aib-connect .form-table input.regular-text{width:100%}}
            .aib-methods{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin:12px 0}
            .aib-method{border:1px solid #c3c4c7;background:#fff;border-radius:6px;padding:12px;text-align:left;cursor:pointer}
            .aib-method[aria-pressed=true]{border-color:#2271b1;box-shadow:0 0 0 1px #2271b1}
            .aib-method[hidden]{display:none}
            .aib-method strong{display:block;margin-bottom:4px}
            .aib-code{background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:12px;white-space:pre-wrap;word-break:break-word;max-height:360px;overflow:auto;font:13px/1.5 Consolas,Monaco,monospace;margin:8px 0}
            .aib-section{background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:4px 16px 16px;margin:16px 0;max-width:1100px}
        </style>
        <div class="aib-section">
            <h2><?php esc_html_e('1. Choose your AI tool', 'ai-bridge'); ?></h2>
            <p><?php esc_html_e('Choose the app you want to connect. We will show the instructions for that app.', 'ai-bridge'); ?></p>
            <label class="screen-reader-text" for="aib-tools"><?php esc_html_e('AI application', 'ai-bridge'); ?></label>
            <select id="aib-tools"></select>
        </div>
        <div class="aib-section">
            <h2><?php esc_html_e('2. Choose how to connect', 'ai-bridge'); ?></h2>
            <p><?php esc_html_e('Recommended: OAuth opens a browser sign-in, so you do not need to copy a password. Choose an access token if your app needs manual setup.', 'ai-bridge'); ?></p>
            <div class="aib-methods">
                <button type="button" class="aib-method" data-method="oauth"><strong><?php esc_html_e('OAuth', 'ai-bridge'); ?></strong><?php esc_html_e('Sign in through the browser. No secret to copy, and access can be revoked here.', 'ai-bridge'); ?></button>
                <button type="button" class="aib-method" data-method="token"><strong><?php esc_html_e('Access token', 'ai-bridge'); ?></strong><?php esc_html_e('A secret limited to read, content or full access, with an expiry date.', 'ai-bridge'); ?></button>
                <button type="button" class="aib-method" data-method="app-password"><strong><?php esc_html_e('Application Password', 'ai-bridge'); ?></strong><?php esc_html_e('WordPress\'s built-in credential. Always has full access.', 'ai-bridge'); ?></button>
            </div>
        </div>
        <div class="aib-section">
            <h2><?php esc_html_e('3. Connect', 'ai-bridge'); ?></h2>
            <p id="aib-status" class="aib-feedback" role="status" aria-live="polite"></p>

            <form id="aib-form-token" method="post" action="<?php echo esc_url($post_url); ?>" hidden>
                <input type="hidden" name="action" value="ai_bridge_create_token">
                <input type="hidden" name="tool" value="">
                <?php wp_nonce_field('ai_bridge_create_token'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th><label for="aib-label"><?php esc_html_e('Name', 'ai-bridge'); ?></label></th>
                        <td><input id="aib-label" name="label" class="regular-text"></td>
                    </tr>
                    <tr>
                        <th><label for="aib-scope"><?php esc_html_e('Access', 'ai-bridge'); ?></label></th>
                        <td><select id="aib-scope" name="scope">
                            <option value="read"><?php esc_html_e('Read: inspect site content and non-secret files', 'ai-bridge'); ?></option>
                            <option value="content"><?php esc_html_e('Content: read, plus posts, pages and media', 'ai-bridge'); ?></option>
                            <option value="full"><?php esc_html_e('Full: everything, including files, SQL writes and PHP', 'ai-bridge'); ?></option>
                        </select>
                        <p class="description"><?php esc_html_e('SQL queries require Full access because database rows can contain password hashes and API keys. Read and Content can still see private posts and their metadata.', 'ai-bridge'); ?></p></td>
                    </tr>
                    <tr>
                        <th><label for="aib-days"><?php esc_html_e('Expires after (days)', 'ai-bridge'); ?></label></th>
                        <td><input id="aib-days" name="expires_days" type="number" min="0" value="30" class="small-text">
                        <span class="description"><?php esc_html_e('0 means never.', 'ai-bridge'); ?></span></td>
                    </tr>
                </table>
                <?php submit_button(__('Create token', 'ai-bridge'), 'primary', 'submit', false); ?>
            </form>

            <form id="aib-form-app-password" method="post" action="<?php echo esc_url($post_url); ?>" hidden>
                <input type="hidden" name="action" value="ai_bridge_create_app_password">
                <input type="hidden" name="tool" value="">
                <?php wp_nonce_field('ai_bridge_create_app_password'); ?>
                <?php if ($app_passwords_ok) : ?>
                    <p><?php esc_html_e('Creates an Application Password for your account. Revoke it under Users → Profile.', 'ai-bridge'); ?></p>
                    <?php submit_button(__('Create Application Password', 'ai-bridge'), 'primary', 'submit', false); ?>
                <?php else : ?>
                    <p><?php esc_html_e('WordPress has Application Passwords turned off on this site. They normally need HTTPS.', 'ai-bridge'); ?></p>
                <?php endif; ?>
            </form>

            <div id="aib-output">
                <p id="aib-once" hidden><strong><?php esc_html_e('Copy this now. The secret will not be shown again.', 'ai-bridge'); ?></strong></p>
                <p id="aib-intro"></p>
                <p id="aib-test-box" hidden><button type="button" class="button" id="aib-test"><?php esc_html_e('Test connection', 'ai-bridge'); ?></button> <span id="aib-test-result" role="status" aria-live="polite"></span></p>
                <div id="aib-prompt-box" hidden>
                    <h3><?php esc_html_e('Paste into your AI tool', 'ai-bridge'); ?></h3>
                    <p id="aib-prompt-warning" hidden><?php esc_html_e('This prompt shares the secret with your AI agent and its provider. To keep it private, use the manual configuration below.', 'ai-bridge'); ?></p>
                    <div class="aib-code" id="aib-prompt"></div>
                    <button type="button" class="button button-primary" data-copy="aib-prompt"><?php esc_html_e('Copy prompt', 'ai-bridge'); ?></button>
                </div>
                <div id="aib-manual-box" hidden>
                    <h3><?php esc_html_e('Manual configuration', 'ai-bridge'); ?></h3>
                    <p id="aib-where"></p>
                    <div class="aib-code" id="aib-snippet"></div>
                    <button type="button" class="button" data-copy="aib-snippet"><?php esc_html_e('Copy', 'ai-bridge'); ?></button>
                </div>
            </div>
        </div>
        </div>
        <script>window.AIB_CONNECT = <?php echo wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES); ?>;</script>
        <script src="<?php echo esc_url(plugins_url('assets/connect.js', AI_BRIDGE_DIR . 'ai-bridge.php') . '?ver=' . AI_BRIDGE_VERSION); ?>"></script>
        <?php
    }
}
