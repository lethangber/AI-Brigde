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
        $tool = isset($_GET['tool']) ? sanitize_key(wp_unslash($_GET['tool'])) : 'any';
        $method = isset($_GET['method']) ? sanitize_key(wp_unslash($_GET['method'])) : 'oauth';
        $data = [
            'url' => AI_Bridge_Server::url(),
            'name' => self::server_name(),
            'tool' => $tool,
            'method' => $method,
            'secret' => self::take_secret(),
            'skillUrl' => plugins_url('skill/SKILL.md', AI_BRIDGE_DIR . 'ai-bridge.php'),
            'enabled' => AI_Bridge_Auth::is_enabled(),
            'secure' => AI_Bridge_Auth::transport_is_secure(),
            'publicHttps' => is_ssl() && !preg_match('/(^localhost$|\.(localhost|test|local)$|^127\.)/', (string) wp_parse_url(home_url(), PHP_URL_HOST)),
            'i18n' => [
                'universalLabel' => __('Any AI app (one prompt for all)', 'ai-bridge'),
                'checking' => __('Checking…', 'ai-bridge'),
                'connected' => __('Connected. The server accepted your credential.', 'ai-bridge'),
                'connectedAlt' => __('Connected via X-AI-Bridge-Token. Your host strips the Authorization header — configuration below has been switched to X-AI-Bridge-Token.', 'ai-bridge'),
                'copied' => __('Copied', 'ai-bridge'),
                'selected' => __('Text selected — press Ctrl+C / Cmd+C', 'ai-bridge'),
                'statusOff' => __('The server is off. Turn it on in Status above before connecting.', 'ai-bridge'),
                'statusHttps' => __('HTTPS is required. Enable HTTPS before connecting.', 'ai-bridge'),
                'statusReadySecret' => __('Your credential is ready. Test it, then copy the configuration into your app.', 'ai-bridge'),
                'statusOauth' => __('Follow the instructions below. Your app will open WordPress so you can sign in and approve access.', 'ai-bridge'),
                'statusCreate' => __('Create a credential below. Then we will show your app’s configuration.', 'ai-bridge'),
                'universalIntro' => __('Paste this prompt into any AI app that can use MCP. The app finds its own section and configures itself; apps in a browser tell you the steps instead.', 'ai-bridge'),
                'publicHttpsNote' => __(' This tool connects from the internet, so it cannot reach this site until the site is on public HTTPS.', 'ai-bridge'),
                'serverUrlLabel' => __('Server URL:', 'ai-bridge'),
                'refusedPrefix' => __('Connection refused (HTTP %s). ', 'ai-bridge'),
                'refused401' => __('The credential may be invalid, expired, or the host may be stripping the Authorization header.', 'ai-bridge'),
                'refused403' => __('Check HTTPS, account permissions and security plugins.', 'ai-bridge'),
                'refused503' => __('Turn on the AI Bridge server.', 'ai-bridge'),
                'refusedOther' => __('Check the endpoint and server logs.', 'ai-bridge'),
                'timeout' => __('The server took too long. Check hosting and firewall settings.', 'ai-bridge'),
                'networkError' => __('Could not read the server response. Check the endpoint, firewall and server logs.', 'ai-bridge'),
            ],
        ];
        $post_url = admin_url('admin-post.php');
        $network_context = class_exists('AI_Bridge_Admin') && method_exists('AI_Bridge_Admin', 'is_network_context') && AI_Bridge_Admin::is_network_context();
        $app_passwords_ok = function_exists('wp_is_application_passwords_available_for_user') && wp_is_application_passwords_available_for_user(wp_get_current_user());
        ?>
        <div class="aib-connect">
        <div class="aib-connect-top">
        <div class="aib-card">
            <h2><span class="aib-step">1</span><?php esc_html_e('Choose your AI app', 'ai-bridge'); ?></h2>
            <p><?php esc_html_e('Keep "Any AI app" to get one prompt that works in every app, or pick an app for its exact configuration.', 'ai-bridge'); ?></p>
            <label class="screen-reader-text" for="aib-tools"><?php esc_html_e('AI application', 'ai-bridge'); ?></label>
            <select id="aib-tools"></select>
        </div>
        <div class="aib-card">
            <h2><span class="aib-step">2</span><?php esc_html_e('Choose how to sign in', 'ai-bridge'); ?></h2>
            <p><?php esc_html_e('Recommended: OAuth opens a browser sign-in, so you do not need to copy a password. Choose an access token if your app needs manual setup.', 'ai-bridge'); ?></p>
            <div class="aib-methods">
                <button type="button" class="aib-method" data-method="oauth"><strong><?php esc_html_e('OAuth', 'ai-bridge'); ?></strong><?php esc_html_e('Sign in through the browser. No secret to copy, and access can be revoked here.', 'ai-bridge'); ?></button>
                <button type="button" class="aib-method" data-method="token"><strong><?php esc_html_e('Access token', 'ai-bridge'); ?></strong><?php esc_html_e('A secret limited to read, content or full access, with an expiry date.', 'ai-bridge'); ?></button>
                <button type="button" class="aib-method" data-method="app-password"><strong><?php esc_html_e('Application Password', 'ai-bridge'); ?></strong><?php esc_html_e('WordPress\'s built-in credential. Always has full access.', 'ai-bridge'); ?></button>
            </div>
        </div>
        </div>
        <div class="aib-card">
            <h2><span class="aib-step">3</span><?php esc_html_e('Connect', 'ai-bridge'); ?></h2>
            <p id="aib-status" class="aib-feedback" role="status" aria-live="polite"></p>

            <form id="aib-form-token" method="post" action="<?php echo esc_url($post_url); ?>" hidden>
                <input type="hidden" name="action" value="ai_bridge_create_token">
                <input type="hidden" name="tool" value="">
                <?php if ($network_context) : ?><input type="hidden" name="network" value="1"><?php endif; ?>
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
                <?php if ($network_context) : ?><input type="hidden" name="network" value="1"><?php endif; ?>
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
                <p id="aib-alt-header-box" hidden><label><input type="checkbox" id="aib-alt-header"> <?php esc_html_e('Use X-AI-Bridge-Token header (for hosts that strip Authorization)', 'ai-bridge'); ?></label></p>
                <div id="aib-prompt-box" hidden>
                    <h3><?php esc_html_e('Paste into your AI app', 'ai-bridge'); ?></h3>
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
        <?php
        $inline = 'window.AIB_CONNECT = ' . wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';';
        if (function_exists('wp_enqueue_script') && function_exists('wp_add_inline_script') && function_exists('wp_script_is') && wp_script_is('ai-bridge-connect', 'registered')) {
            wp_add_inline_script('ai-bridge-connect', $inline, 'before');
            wp_enqueue_script('ai-bridge-connect');
        } else {
            ?>
            <script><?php echo $inline; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON encoded with HEX flags for isolated fixture rendering. ?></script>
            <script src="<?php echo esc_url(plugins_url('assets/connect.js', AI_BRIDGE_DIR . 'ai-bridge.php') . '?ver=' . AI_BRIDGE_VERSION); ?>"></script>
            <?php
        }
    }
}
