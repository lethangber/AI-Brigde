<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin screen: on/off switch, connection tokens and the audit log.
 */
class AI_Bridge_Admin
{
    const PAGE = 'ai-bridge';

    public static function init()
    {
        add_action(is_multisite() ? 'network_admin_menu' : 'admin_menu', [self::class, 'menu']);
        add_action('admin_post_ai_bridge_toggle', [self::class, 'handle_toggle']);
        add_action('admin_post_ai_bridge_create_token', [self::class, 'handle_create_token']);
        add_action('admin_post_ai_bridge_create_app_password', [self::class, 'handle_create_app_password']);
        add_action('admin_post_ai_bridge_revoke_token', [self::class, 'handle_revoke_token']);
        add_action('admin_post_ai_bridge_check_update', [self::class, 'handle_check_update']);
        add_action('admin_post_ai_bridge_auto_update', [self::class, 'handle_auto_update']);
        add_action('admin_init', [self::class, 'maybe_upgrade']);
    }

    public static function maybe_upgrade()
    {
        if (get_option('ai_bridge_db_version') !== AI_BRIDGE_DB_VERSION) {
            AI_Bridge_Logger::install();
        }
    }

    private static function capability()
    {
        return is_multisite() ? 'manage_network_options' : 'manage_options';
    }

    private static function page_url()
    {
        $base = is_multisite() ? network_admin_url('admin.php') : admin_url('admin.php');
        return add_query_arg('page', self::PAGE, $base);
    }

    private static function guard($action)
    {
        if (!AI_Bridge_Auth::user_is_allowed(get_current_user_id())) {
            wp_die(esc_html__('You are not allowed to do this.', 'ai-bridge'), 403);
        }
        check_admin_referer($action);
    }

    public static function menu()
    {
        add_menu_page('AI Bridge', 'AI Bridge', self::capability(), self::PAGE, [self::class, 'render'], 'dashicons-rest-api');
    }

    public static function handle_toggle()
    {
        self::guard('ai_bridge_toggle');
        update_option('ai_bridge_enabled', !empty($_POST['enabled']) ? '1' : '0');
        wp_safe_redirect(self::page_url());
        exit;
    }

    public static function handle_create_token()
    {
        self::guard('ai_bridge_create_token');

        $label = sanitize_text_field(wp_unslash($_POST['label'] ?? ''));
        $scope = sanitize_key(wp_unslash($_POST['scope'] ?? 'read'));
        $days = absint($_POST['expires_days'] ?? 0);
        $token = AI_Bridge_Auth::create(
            $label !== '' ? $label : 'Connection',
            $scope,
            get_current_user_id(),
            $days > 0 ? time() + $days * DAY_IN_SECONDS : 0,
        );

        // Shown once, on the next page load, to the person who created it.
        AI_Bridge_Connect::store_secret('token', 'Bearer ' . $token);
        self::redirect_to_tool('token');
    }

    public static function handle_create_app_password()
    {
        self::guard('ai_bridge_create_app_password');

        $user = wp_get_current_user();
        if (!function_exists('wp_is_application_passwords_available_for_user') || !wp_is_application_passwords_available_for_user($user)) {
            wp_die(esc_html__('Application Passwords are disabled for this account. Choose OAuth or an access token instead.', 'ai-bridge'), 'AI Bridge', ['response' => 403]);
        }
        $created = WP_Application_Passwords::create_new_application_password($user->ID, ['name' => 'AI Bridge ' . gmdate('Y-m-d H:i')]);
        if (is_wp_error($created)) {
            wp_die(esc_html($created->get_error_message()));
        }

        AI_Bridge_Connect::store_secret('app-password', 'Basic ' . base64_encode($user->user_login . ':' . $created[0]));
        self::redirect_to_tool('app-password');
    }

    private static function redirect_to_tool($method)
    {
        $tool = sanitize_key(wp_unslash($_POST['tool'] ?? ''));
        wp_safe_redirect(add_query_arg(['tool' => $tool, 'method' => $method], self::page_url()));
        exit;
    }

    public static function handle_check_update()
    {
        self::guard('ai_bridge_check_update');
        AI_Bridge_Updater::clear_cache();
        delete_site_transient('update_plugins');
        wp_update_plugins();
        wp_safe_redirect(self::page_url());
        exit;
    }

    public static function handle_auto_update()
    {
        self::guard('ai_bridge_auto_update');
        AI_Bridge_Updater::set_auto_update(!empty($_POST['enabled']));
        wp_safe_redirect(self::page_url());
        exit;
    }

    private static function render_updates()
    {
        $release = AI_Bridge_Updater::latest();
        $auto = AI_Bridge_Updater::auto_update_is_on();
        $post_url = admin_url('admin-post.php');
        ?>
        <h2><?php esc_html_e('Updates', 'ai-bridge'); ?></h2>
        <p>
            <?php esc_html_e('Installed:', 'ai-bridge'); ?> <strong><?php echo esc_html(AI_BRIDGE_VERSION); ?></strong> &middot;
            <?php esc_html_e('Latest on GitHub:', 'ai-bridge'); ?>
            <strong><?php echo $release ? esc_html($release['version']) : esc_html__('no release found', 'ai-bridge'); ?></strong>
            <?php if ($release && version_compare($release['version'], AI_BRIDGE_VERSION, '>')) : ?>
                &middot; <a href="<?php echo esc_url(self_admin_url('update-core.php')); ?>"><?php esc_html_e('Update now', 'ai-bridge'); ?></a>
            <?php endif; ?>
        </p>
        <form method="post" action="<?php echo esc_url($post_url); ?>" style="display:inline-block;margin-right:8px">
            <input type="hidden" name="action" value="ai_bridge_check_update">
            <?php wp_nonce_field('ai_bridge_check_update'); ?>
            <?php submit_button(__('Check now', 'ai-bridge'), 'secondary', 'submit', false); ?>
        </form>
        <form method="post" action="<?php echo esc_url($post_url); ?>" style="display:inline-block">
            <input type="hidden" name="action" value="ai_bridge_auto_update">
            <input type="hidden" name="enabled" value="<?php echo $auto ? '' : '1'; ?>">
            <?php wp_nonce_field('ai_bridge_auto_update'); ?>
            <?php submit_button($auto ? __('Turn off automatic updates', 'ai-bridge') : __('Turn on automatic updates', 'ai-bridge'), 'secondary', 'submit', false); ?>
        </form>
        <p class="description"><?php esc_html_e('Automatic updates install each new GitHub release on this site without review, about twice a day. Anyone who can publish a release on that repository can run code here.', 'ai-bridge'); ?></p>
        <?php
    }

    public static function handle_revoke_token()
    {
        self::guard('ai_bridge_revoke_token');
        AI_Bridge_Auth::revoke(sanitize_key(wp_unslash($_POST['id'] ?? '')));
        wp_safe_redirect(self::page_url());
        exit;
    }

    public static function render()
    {
        if (!AI_Bridge_Auth::user_is_allowed(get_current_user_id())) {
            wp_die(esc_html__('You are not allowed to do this.', 'ai-bridge'), 403);
        }

        $enabled = AI_Bridge_Auth::is_enabled();
        $endpoint = AI_Bridge_Server::url();
        ?>
        <div class="wrap">
            <h1>AI Bridge</h1>

            <div class="notice notice-warning inline"><p>
                <?php esc_html_e('A connection with the full scope controls this site completely: it can read every secret, change any file and run any code. Back up the site first, and prefer staging.', 'ai-bridge'); ?>
            </p></div>

            <h2><?php esc_html_e('Status', 'ai-bridge'); ?></h2>
            <?php if (defined('AI_BRIDGE_DISABLE') && AI_BRIDGE_DISABLE) : ?>
                <p><?php esc_html_e('Turned off by the AI_BRIDGE_DISABLE constant in wp-config.php.', 'ai-bridge'); ?></p>
            <?php else : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="ai_bridge_toggle">
                    <?php wp_nonce_field('ai_bridge_toggle'); ?>
                    <input type="hidden" name="enabled" value="<?php echo $enabled ? '' : '1'; ?>">
                    <p>
                        <strong><?php echo $enabled ? esc_html__('MCP server is ON.', 'ai-bridge') : esc_html__('MCP server is OFF. No client can connect.', 'ai-bridge'); ?></strong>
                        <?php submit_button($enabled ? __('Turn off', 'ai-bridge') : __('Turn on', 'ai-bridge'), $enabled ? 'secondary' : 'primary', 'submit', false); ?>
                    </p>
                </form>
            <?php endif; ?>
            <?php if (!AI_Bridge_Auth::transport_is_secure()) : ?>
                <div class="notice notice-error inline"><p><?php esc_html_e('This site is not on HTTPS, so connections will be refused.', 'ai-bridge'); ?></p></div>
            <?php endif; ?>
            <p><?php esc_html_e('Endpoint:', 'ai-bridge'); ?> <code><?php echo esc_html($endpoint); ?></code></p>

            <?php AI_Bridge_Connect::render(); ?>

            <h2><?php esc_html_e('Connections', 'ai-bridge'); ?></h2>
            <?php self::render_tokens(); ?>

            <?php self::render_updates(); ?>

            <h2><?php esc_html_e('Activity (latest 100 calls)', 'ai-bridge'); ?></h2>
            <?php self::render_log(); ?>
        </div>
        <?php
    }

    private static function render_tokens()
    {
        $tokens = AI_Bridge_Auth::all();
        if (!$tokens) {
            echo '<p>' . esc_html__('No connections yet.', 'ai-bridge') . '</p>';
            return;
        }
        ?>
        <table class="widefat striped">
            <thead><tr>
                <th><?php esc_html_e('Name', 'ai-bridge'); ?></th>
                <th><?php esc_html_e('Access', 'ai-bridge'); ?></th>
                <th><?php esc_html_e('Last used', 'ai-bridge'); ?></th>
                <th><?php esc_html_e('Expires', 'ai-bridge'); ?></th>
                <th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($tokens as $id => $row) : ?>
                <tr>
                    <td><?php echo esc_html($row['label']); ?><?php echo ($row['kind'] ?? '') === 'oauth' ? ' <small>(OAuth)</small>' : ''; ?></td>
                    <td><?php echo esc_html($row['scope']); ?></td>
                    <td><?php echo $row['last_used'] ? esc_html(wp_date('Y-m-d H:i', $row['last_used'])) : '&mdash;'; ?></td>
                    <?php $expires = (int) ($row['refresh_expires'] ?? $row['expires']); ?>
                    <td><?php echo $expires ? esc_html(wp_date('Y-m-d H:i', $expires)) : esc_html__('Never', 'ai-bridge'); ?></td>
                    <td>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <input type="hidden" name="action" value="ai_bridge_revoke_token">
                            <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
                            <?php wp_nonce_field('ai_bridge_revoke_token'); ?>
                            <?php submit_button(__('Revoke', 'ai-bridge'), 'link-delete', 'submit', false); ?>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    private static function render_log()
    {
        $rows = AI_Bridge_Logger::recent();
        if (!$rows) {
            echo '<p>' . esc_html__('No activity yet.', 'ai-bridge') . '</p>';
            return;
        }
        ?>
        <table class="widefat striped">
            <thead><tr>
                <th><?php esc_html_e('Time (UTC)', 'ai-bridge'); ?></th>
                <th><?php esc_html_e('Connection', 'ai-bridge'); ?></th>
                <th><?php esc_html_e('Tool', 'ai-bridge'); ?></th>
                <th><?php esc_html_e('Status', 'ai-bridge'); ?></th>
                <th><?php esc_html_e('Details', 'ai-bridge'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row) : ?>
                <tr>
                    <td><?php echo esc_html($row->created_at); ?></td>
                    <td><?php echo esc_html($row->connection); ?><br><small><?php echo esc_html($row->ip); ?></small></td>
                    <td><code><?php echo esc_html($row->tool); ?></code></td>
                    <td><?php echo esc_html($row->status); ?><br><small><?php echo esc_html($row->duration_ms); ?> ms</small></td>
                    <td><details>
                        <summary><?php echo esc_html($row->message !== '' ? (string) $row->message : __('Arguments', 'ai-bridge')); ?></summary>
                        <pre style="white-space:pre-wrap;word-break:break-all"><?php echo esc_html((string) $row->arguments); ?></pre>
                    </details></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}
