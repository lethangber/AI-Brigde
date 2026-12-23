<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin screen: on/off switch, connection setup, connections, the audit log and settings, one tab each.
 */
class AI_Bridge_Admin
{
    const PAGE = 'ai-bridge';
    const TABS = ['connect', 'connections', 'activity', 'backups', 'settings'];
    const LOG_PER_PAGE = 50;

    public static function init()
    {
        // Register on admin_menu for single sites and every multisite subsite so each site's
        // credentials, endpoint and logs can be managed directly by a super admin.
        add_action('admin_menu', [self::class, 'menu']);
        if (is_multisite()) {
            add_action('network_admin_menu', [self::class, 'menu']);
        }
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('in_admin_header', [self::class, 'suppress_foreign_notices'], PHP_INT_MAX);
        add_action('admin_post_ai_bridge_toggle', [self::class, 'handle_toggle']);
        add_action('admin_post_ai_bridge_create_token', [self::class, 'handle_create_token']);
        add_action('admin_post_ai_bridge_create_app_password', [self::class, 'handle_create_app_password']);
        add_action('admin_post_ai_bridge_revoke_token', [self::class, 'handle_revoke_token']);
        add_action('admin_post_ai_bridge_revoke_all', [self::class, 'handle_revoke_all']);
        add_action('admin_post_ai_bridge_clear_log', [self::class, 'handle_clear_log']);
        add_action('admin_post_ai_bridge_export_log', [self::class, 'handle_export_log']);
        add_action('admin_post_ai_bridge_restore_backup', [self::class, 'handle_restore_backup']);
        add_action('admin_post_ai_bridge_preview_backup', [self::class, 'handle_preview_backup']);
        add_action('admin_post_ai_bridge_delete_backup', [self::class, 'handle_delete_backup']);
        add_action('admin_post_ai_bridge_download_backup', [self::class, 'handle_download_backup']);
        add_action('admin_post_ai_bridge_check_update', [self::class, 'handle_check_update']);
        add_action('admin_post_ai_bridge_auto_update', [self::class, 'handle_auto_update']);
        add_action('admin_post_ai_bridge_share_abilities', [self::class, 'handle_share_abilities']);
        add_action('admin_post_ai_bridge_execution_restrictions', [self::class, 'handle_execution_restrictions']);
    }

    private static function capability()
    {
        return is_multisite() ? 'manage_network_options' : 'manage_options';
    }

    public static function is_network_context()
    {
        if (!is_multisite()) {
            return false;
        }
        if (function_exists('is_network_admin') && is_network_admin()) {
            return true;
        }
        return !empty($_REQUEST['network']) && (!function_exists('is_super_admin') || is_super_admin());
    }

    private static function page_url($tab = 'connect')
    {
        $base = (self::is_network_context() && function_exists('network_admin_url')) ? network_admin_url('admin.php') : admin_url('admin.php');
        return add_query_arg(['page' => self::PAGE, 'tab' => $tab], $base);
    }

    private static function set_flash($type, $message)
    {
        if (function_exists('set_transient')) {
            set_transient('ai_bridge_flash_' . get_current_user_id(), ['type' => $type, 'message' => (string) $message], MINUTE_IN_SECONDS);
        }
    }

    private static function take_flash()
    {
        if (!function_exists('get_transient')) {
            return null;
        }
        $key = 'ai_bridge_flash_' . get_current_user_id();
        $flash = get_transient($key);
        if ($flash !== false) {
            delete_transient($key);
        }
        return is_array($flash) && isset($flash['type'], $flash['message']) ? $flash : null;
    }

    private static function current_tab()
    {
        $tab = isset($_REQUEST['tab']) ? sanitize_key(wp_unslash($_REQUEST['tab'])) : 'connect';
        return in_array($tab, self::TABS, true) ? $tab : 'connect';
    }

    private static function guard($action)
    {
        if (!AI_Bridge_Auth::user_is_allowed(get_current_user_id())) {
            wp_die(esc_html__('You are not allowed to do this.', 'ai-bridge'), 403);
        }
        check_admin_referer($action);
    }

    public static function is_plugin_screen()
    {
        if (!function_exists('get_current_screen')) {
            return false;
        }
        $screen = get_current_screen();
        if (!$screen || !isset($screen->id)) {
            return false;
        }
        $base = 'toplevel_page_' . self::PAGE;
        return $screen->id === $base || $screen->id === $base . '-network';
    }

    /**
     * Prevents WordPress core and third-party plugins from injecting notices into AI Bridge's UI.
     */
    public static function suppress_foreign_notices()
    {
        if (!self::is_plugin_screen()) {
            return;
        }
        if (function_exists('remove_all_actions')) {
            remove_all_actions('admin_notices');
            remove_all_actions('all_admin_notices');
            remove_all_actions('network_admin_notices');
            remove_all_actions('user_admin_notices');
        }
    }

    public static function menu()
    {
        add_menu_page('AI Bridge', 'AI Bridge', self::capability(), self::PAGE, [self::class, 'render'], 'dashicons-rest-api');
    }

    public static function enqueue($hook)
    {
        if ($hook !== 'toplevel_page_' . self::PAGE) {
            return;
        }
        $main = AI_BRIDGE_DIR . 'ai-bridge.php';
        wp_enqueue_style('ai-bridge-admin', plugins_url('assets/admin.css', $main), [], AI_BRIDGE_VERSION);
        wp_enqueue_script('ai-bridge-admin', plugins_url('assets/admin.js', $main), [], AI_BRIDGE_VERSION, true);
        wp_register_script('ai-bridge-connect', plugins_url('assets/connect.js', $main), [], AI_BRIDGE_VERSION, true);
    }

    public static function handle_toggle()
    {
        self::guard('ai_bridge_toggle');
        update_option('ai_bridge_enabled', !empty($_POST['enabled']) ? '1' : '0');
        wp_safe_redirect(self::page_url(self::current_tab()));
        exit;
    }

    private static function guard_credential_creation($action)
    {
        self::guard($action);
        nocache_headers();
        header('Cache-Control: private, no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !AI_Bridge_Auth::transport_is_secure()) {
            wp_send_json_error(__('Create credentials with a secure POST request.', 'ai-bridge'), 403);
        }
    }

    public static function handle_create_token()
    {
        self::guard_credential_creation('ai_bridge_create_token');

        $label = sanitize_text_field(wp_unslash($_POST['label'] ?? ''));
        $scope = sanitize_key(wp_unslash($_POST['scope'] ?? 'read'));
        $days = absint($_POST['expires_days'] ?? 0);
        $token = AI_Bridge_Auth::create(
            $label !== '' ? $label : 'Connection',
            $scope,
            get_current_user_id(),
            $days > 0 ? time() + $days * DAY_IN_SECONDS : 0,
        );
        if (is_wp_error($token)) {
            wp_send_json_error($token->get_error_message(), 500);
        }

        // Only the creating tab receives the plaintext, never a transient or a redirect.
        wp_send_json_success(['method' => 'token', 'header' => 'Bearer ' . $token, 'count' => AI_Bridge_Store::credential_count()]);
    }

    public static function handle_create_app_password()
    {
        self::guard_credential_creation('ai_bridge_create_app_password');

        $user = wp_get_current_user();
        if (!function_exists('wp_is_application_passwords_available_for_user') || !wp_is_application_passwords_available_for_user($user)) {
            wp_send_json_error(__('Application Passwords are disabled for this account. Choose OAuth or an access token instead.', 'ai-bridge'), 403);
        }
        $created = WP_Application_Passwords::create_new_application_password($user->ID, ['name' => 'AI Bridge ' . gmdate('Y-m-d H:i')]);
        if (is_wp_error($created)) {
            wp_send_json_error($created->get_error_message(), 400);
        }

        wp_send_json_success(['method' => 'app-password', 'header' => 'Basic ' . base64_encode($user->user_login . ':' . $created[0])]);
    }

    public static function handle_check_update()
    {
        self::guard('ai_bridge_check_update');
        AI_Bridge_Updater::clear_cache();
        delete_site_transient('update_plugins');
        wp_update_plugins();
        wp_safe_redirect(self::page_url('settings'));
        exit;
    }

    public static function handle_auto_update()
    {
        self::guard('ai_bridge_auto_update');
        AI_Bridge_Updater::set_auto_update(!empty($_POST['enabled']));
        wp_safe_redirect(self::page_url('settings'));
        exit;
    }

    public static function handle_share_abilities()
    {
        self::guard('ai_bridge_share_abilities');
        update_option('ai_bridge_share_abilities', !empty($_POST['enabled']) ? '1' : '0');
        wp_safe_redirect(self::page_url('settings'));
        exit;
    }

    public static function handle_execution_restrictions()
    {
        self::guard('ai_bridge_execution_restrictions');
        if (!(defined('AI_BRIDGE_DISABLE_PHP_EXEC') && AI_BRIDGE_DISABLE_PHP_EXEC)) {
            update_option('ai_bridge_disable_php_exec', !empty($_POST['disable_php_exec']) ? '1' : '0');
        }
        if (!(defined('AI_BRIDGE_DISABLE_WP_CLI') && AI_BRIDGE_DISABLE_WP_CLI)) {
            update_option('ai_bridge_disable_wp_cli', !empty($_POST['disable_wp_cli']) ? '1' : '0');
        }
        self::set_flash('ok', __('Execution restrictions updated.', 'ai-bridge'));
        wp_safe_redirect(self::page_url('settings'));
        exit;
    }

    public static function handle_revoke_token()
    {
        self::guard('ai_bridge_revoke_token');
        if (!AI_Bridge_Auth::revoke(sanitize_key(wp_unslash($_POST['id'] ?? '')))) {
            self::set_flash('error', __('Could not confirm revocation. Check the connection and try again.', 'ai-bridge'));
        }
        wp_safe_redirect(self::page_url('connections'));
        exit;
    }

    public static function handle_revoke_all()
    {
        self::guard('ai_bridge_revoke_all');
        if (AI_Bridge_Auth::revoke_all()) {
            self::set_flash('ok', __('All tokens and OAuth connections were revoked.', 'ai-bridge'));
        } else {
            self::set_flash('error', __('Could not revoke all connections. Tokens may still work. Check the database and try again.', 'ai-bridge'));
        }
        wp_safe_redirect(self::page_url('connections'));
        exit;
    }

    public static function handle_clear_log()
    {
        self::guard('ai_bridge_clear_log');
        AI_Bridge_Logger::clear();
        self::set_flash('ok', __('Activity log cleared.', 'ai-bridge'));
        wp_safe_redirect(self::page_url('activity'));
        exit;
    }

    public static function handle_export_log()
    {
        self::guard('ai_bridge_export_log');
        $filters = self::read_log_filters($_POST);
        $rows = AI_Bridge_Logger::recent(1000, 0, $filters);
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="ai-bridge-log-' . gmdate('Y-m-d') . '.json"');
        echo wp_json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function handle_preview_backup()
    {
        self::guard('ai_bridge_preview_backup');
        nocache_headers();
        header('Cache-Control: private, no-store');
        $preview = AI_Bridge_Backup::preview(sanitize_text_field(wp_unslash($_POST['id'] ?? '')));
        if (is_wp_error($preview)) {
            wp_send_json_error($preview->get_error_message(), 400);
        }
        if (!empty($preview['binary'])) {
            wp_send_json_success(['message' => __('Binary file — diff preview unavailable.', 'ai-bridge')]);
        }
        if (!empty($preview['too_large'])) {
            wp_send_json_success(['message' => __('File is larger than 64 KB — diff preview omitted.', 'ai-bridge')]);
        }
        if (!empty($preview['identical'])) {
            wp_send_json_success(['message' => __('Identical to the current file on disk.', 'ai-bridge')]);
        }
        wp_send_json_success(['diff' => $preview['diff']]);
    }

    public static function handle_restore_backup()
    {
        self::guard('ai_bridge_restore_backup');
        $id = sanitize_text_field(wp_unslash($_POST['id'] ?? ''));
        $result = AI_Bridge_Backup::restore($id);
        if (is_wp_error($result)) {
            self::set_flash('error', $result->get_error_message());
        } else {
            self::set_flash('ok', sprintf(__('Restored %s.', 'ai-bridge'), $result['restored']));
        }
        wp_safe_redirect(self::page_url('backups'));
        exit;
    }

    public static function handle_delete_backup()
    {
        self::guard('ai_bridge_delete_backup');
        $id = sanitize_text_field(wp_unslash($_POST['id'] ?? ''));
        $result = AI_Bridge_Backup::delete($id);
        if (is_wp_error($result)) {
            self::set_flash('error', $result->get_error_message());
        } else {
            self::set_flash('ok', sprintf(__('Deleted backup %s.', 'ai-bridge'), $id));
        }
        wp_safe_redirect(self::page_url('backups'));
        exit;
    }

    public static function handle_download_backup()
    {
        self::guard('ai_bridge_download_backup');
        $id = sanitize_text_field(wp_unslash($_POST['id'] ?? ''));
        $path = AI_Bridge_Backup::export_file_path($id);
        if (is_wp_error($path)) {
            self::set_flash('error', $path->get_error_message());
            wp_safe_redirect(self::page_url('backups'));
            exit;
        }
        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . basename($id) . '.sql"');
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
        exit;
    }

    private static function read_log_filters(array $source)
    {
        $tool = isset($source['log_tool']) ? sanitize_text_field(wp_unslash($source['log_tool'])) : '';
        $status = isset($source['log_status']) ? sanitize_key(wp_unslash($source['log_status'])) : '';
        if (!in_array($status, ['ok', 'error', 'running'], true)) {
            $status = '';
        }
        $connection = isset($source['log_connection']) ? sanitize_text_field(wp_unslash($source['log_connection'])) : '';
        return array_filter(['tool' => $tool, 'status' => $status, 'connection' => $connection]);
    }

    /**
     * A small form that posts one admin action.
     */
    private static function action_form($action, $label, $type = 'secondary', array $fields = [], $confirm = '')
    {
        if (self::is_network_context() && !isset($fields['network'])) {
            $fields['network'] = '1';
        }
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"<?php echo $confirm !== '' ? ' data-confirm="' . esc_attr($confirm) . '"' : ''; ?>>
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <?php foreach ($fields as $name => $value) : ?>
                <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>">
            <?php endforeach; ?>
            <?php wp_nonce_field($action); ?>
            <?php submit_button($label, $type, 'submit', false); ?>
        </form>
        <?php
    }

    public static function render()
    {
        if (!AI_Bridge_Auth::user_is_allowed(get_current_user_id())) {
            wp_die(esc_html__('You are not allowed to do this.', 'ai-bridge'), 403);
        }

        $tab = self::current_tab();
        $enabled = AI_Bridge_Auth::is_enabled();
        $forced_off = defined('AI_BRIDGE_DISABLE') && AI_BRIDGE_DISABLE;
        $connections = $tab === 'connections' ? AI_Bridge_Auth::all() : null;
        $connection_count = $connections === null ? AI_Bridge_Store::credential_count() : count($connections);
        $flash = self::take_flash();
        $tabs = [
            'connect' => __('Connect an AI app', 'ai-bridge'),
            'connections' => __('Connections', 'ai-bridge'),
            'activity' => __('Activity', 'ai-bridge'),
            'backups' => __('Backups', 'ai-bridge'),
            'settings' => __('Settings', 'ai-bridge'),
        ];
        ?>
        <div class="wrap aib">
            <div class="aib-header">
                <div>
                    <h1><span class="dashicons dashicons-rest-api" aria-hidden="true"></span>AI Bridge <span class="aib-version"><?php echo esc_html(AI_BRIDGE_VERSION); ?></span></h1>
                    <p><?php esc_html_e('Lets AI apps such as Claude, ChatGPT, Codex and Cursor work on this site through MCP.', 'ai-bridge'); ?></p>
                </div>
                <div class="aib-power">
                    <span class="aib-pill <?php echo $enabled ? 'is-on' : 'is-off'; ?>" role="status"><?php echo $enabled ? esc_html__('Server on', 'ai-bridge') : esc_html__('Server off', 'ai-bridge'); ?></span>
                    <?php if (!$forced_off) : ?>
                        <?php self::action_form(
                            'ai_bridge_toggle',
                            $enabled ? __('Turn off', 'ai-bridge') : __('Turn on', 'ai-bridge'),
                            $enabled ? 'secondary' : 'primary',
                            ['enabled' => $enabled ? '' : '1', 'tab' => $tab],
                            $enabled ? __('Turn off the AI Bridge server? Connected AI apps will stop working until you turn it back on.', 'ai-bridge') : '',
                        ); ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($flash) : ?>
                <div class="aib-notice <?php echo $flash['type'] === 'error' ? 'is-error' : 'is-ok'; ?>" role="status"><p><?php echo esc_html($flash['message']); ?></p></div>
            <?php endif; ?>
            <?php if ($forced_off) : ?>
                <div class="aib-notice is-error"><p><?php esc_html_e('Turned off by the AI_BRIDGE_DISABLE constant in wp-config.php.', 'ai-bridge'); ?></p></div>
            <?php elseif (!$enabled) : ?>
                <div class="aib-notice"><p><?php esc_html_e('No AI app can connect until you turn the server on.', 'ai-bridge'); ?></p></div>
            <?php endif; ?>
            <?php if (!AI_Bridge_Auth::transport_is_secure()) : ?>
                <div class="aib-notice is-error"><p><?php esc_html_e('This site is not on HTTPS, so connections will be refused.', 'ai-bridge'); ?></p></div>
            <?php endif; ?>

            <?php self::render_stats($connection_count); ?>

            <nav class="nav-tab-wrapper aib-tabs" aria-label="<?php esc_attr_e('AI Bridge sections', 'ai-bridge'); ?>">
                <?php foreach ($tabs as $key => $label) : ?>
                    <a href="<?php echo esc_url(self::page_url($key)); ?>" class="nav-tab<?php echo $tab === $key ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $key ? ' aria-current="page"' : ''; ?>>
                        <?php echo esc_html($label); ?>
                        <?php if ($key === 'connections') : ?><span class="count" data-aib-connections><?php echo (int) $connection_count; ?></span><?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php
            switch ($tab) {
                case 'connections':
                    self::render_tokens($connections);
                    break;
                case 'activity':
                    self::render_log();
                    break;
                case 'backups':
                    self::render_backups();
                    break;
                case 'settings':
                    self::render_settings();
                    break;
                default:
                    ?>
                    <div class="aib-card aib-endpoint">
                        <label for="aib-endpoint"><strong><?php esc_html_e('MCP endpoint', 'ai-bridge'); ?></strong></label>
                        <input id="aib-endpoint" type="text" readonly value="<?php echo esc_attr(AI_Bridge_Server::url()); ?>">
                    </div>
                    <?php
                    AI_Bridge_Connect::render();
                    ?>
                    <p class="description"><?php esc_html_e('A Full connection controls the site completely: it can read every secret, change any file and run any code. Back up the site first, and prefer staging.', 'ai-bridge'); ?></p>
                    <?php
            }
            ?>
        </div>
        <?php
    }

    private static function render_stats($connection_count)
    {
        $stats = AI_Bridge_Logger::stats();
        ?>
        <dl class="aib-stats">
            <div class="aib-stat"><dt><?php esc_html_e('Connections', 'ai-bridge'); ?></dt><dd data-aib-connections><?php echo (int) $connection_count; ?></dd></div>
            <div class="aib-stat"><dt><?php esc_html_e('Calls in 24 hours', 'ai-bridge'); ?></dt><dd><?php echo (int) $stats['calls']; ?></dd></div>
            <div class="aib-stat"><dt><?php esc_html_e('Errors in 24 hours', 'ai-bridge'); ?></dt><dd><?php echo (int) $stats['errors']; ?></dd></div>
            <div class="aib-stat"><dt><?php esc_html_e('Last call', 'ai-bridge'); ?></dt><dd>
                <?php if ($stats['last']) : ?>
                    <?php echo esc_html(sprintf(__('%s ago', 'ai-bridge'), human_time_diff(strtotime($stats['last'] . ' UTC')))); ?>
                <?php else : ?>
                    <small><?php esc_html_e('No calls yet', 'ai-bridge'); ?></small>
                <?php endif; ?>
            </dd></div>
        </dl>
        <?php
    }

    private static function scope_badge($scope)
    {
        $labels = ['read' => __('Read', 'ai-bridge'), 'content' => __('Content', 'ai-bridge'), 'full' => __('Full', 'ai-bridge')];
        return '<span class="aib-badge is-' . esc_attr($scope) . '">' . esc_html($labels[$scope] ?? $scope) . '</span>';
    }

    private static function render_tokens(array $tokens)
    {
        if (!$tokens) {
            ?>
            <div class="aib-card aib-empty">
                <p><?php esc_html_e('No AI app is connected yet.', 'ai-bridge'); ?></p>
                <a class="button button-primary" href="<?php echo esc_url(self::page_url('connect')); ?>"><?php esc_html_e('Connect an AI app', 'ai-bridge'); ?></a>
            </div>
            <?php
            return;
        }
        ?>
        <div class="aib-toolbar">
            <p class="description"><?php esc_html_e('Application Passwords are managed under Users → Profile.', 'ai-bridge'); ?></p>
            <?php self::action_form(
                'ai_bridge_revoke_all',
                __('Revoke all', 'ai-bridge'),
                'secondary',
                [],
                __('Revoke every access token and OAuth connection? Application Passwords will still work.', 'ai-bridge'),
            ); ?>
        </div>
        <table class="widefat striped">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Name', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Access', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Owner', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Last used', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Expires', 'ai-bridge'); ?></th>
                <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'ai-bridge'); ?></span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($tokens as $id => $row) : ?>
                <?php
                $expires = (int) (($row['kind'] ?? '') === 'oauth' ? $row['refresh_expires'] : $row['expires']);
                $owner_id = (int) ($row['user_id'] ?? 0);
                $owner = ($owner_id > 0 && function_exists('get_userdata')) ? get_userdata($owner_id) : false;
                $owner_name = $owner ? $owner->user_login : ($owner_id > 0 ? '#' . $owner_id : '—');
                ?>
                <tr>
                    <td><strong><?php echo esc_html($row['label']); ?></strong><br><small><?php echo ($row['kind'] ?? '') === 'oauth' ? esc_html__('OAuth sign-in', 'ai-bridge') : esc_html__('Access token', 'ai-bridge'); ?></small></td>
                    <td><?php echo self::scope_badge($row['scope']); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in scope_badge. ?></td>
                    <td><?php echo esc_html($owner_name); ?></td>
                    <td><?php echo $row['last_used'] ? esc_html(sprintf(__('%s ago', 'ai-bridge'), human_time_diff($row['last_used']))) : '&mdash;'; ?></td>
                    <td>
                        <?php if (!$expires) : ?>
                            <?php esc_html_e('Never', 'ai-bridge'); ?>
                        <?php elseif ($expires < time()) : ?>
                            <span class="aib-badge is-error"><?php esc_html_e('Expired', 'ai-bridge'); ?></span>
                        <?php else : ?>
                            <?php echo esc_html(wp_date(get_option('date_format'), $expires)); ?>
                        <?php endif; ?>
                    </td>
                    <td><?php self::action_form('ai_bridge_revoke_token', __('Revoke', 'ai-bridge'), 'link-delete', ['id' => $id], __('Revoke this connection?', 'ai-bridge')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    private static function render_log()
    {
        $filters = self::read_log_filters($_GET);
        $paged = max(1, isset($_GET['paged']) ? (int) $_GET['paged'] : 1);
        $offset = ($paged - 1) * self::LOG_PER_PAGE;
        $has_filter_api = method_exists('AI_Bridge_Logger', 'count_filtered');
        $total = $has_filter_api ? AI_Bridge_Logger::count_filtered($filters) : 0;
        $rows = $has_filter_api ? AI_Bridge_Logger::recent(self::LOG_PER_PAGE, $offset, $filters) : AI_Bridge_Logger::recent();
        $tools = method_exists('AI_Bridge_Logger', 'distinct_tools') ? AI_Bridge_Logger::distinct_tools() : [];
        if (!$has_filter_api) {
            $total = count($rows);
        }
        $total_pages = max(1, (int) ceil($total / self::LOG_PER_PAGE));

        $export_fields = [];
        foreach (['tool' => 'log_tool', 'status' => 'log_status', 'connection' => 'log_connection'] as $key => $field) {
            if (!empty($filters[$key])) {
                $export_fields[$field] = $filters[$key];
            }
        }
        $filter_action = (self::is_network_context() && function_exists('network_admin_url')) ? network_admin_url('admin.php') : admin_url('admin.php');
        ?>
        <div class="aib-toolbar">
            <form method="get" action="<?php echo esc_url($filter_action); ?>" class="aib-filters">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
                <input type="hidden" name="tab" value="activity">
                <label class="screen-reader-text" for="aib-log-tool"><?php esc_html_e('Tool', 'ai-bridge'); ?></label>
                <select id="aib-log-tool" name="log_tool">
                    <option value=""><?php esc_html_e('All tools', 'ai-bridge'); ?></option>
                    <?php foreach ($tools as $tool_name) : ?>
                        <option value="<?php echo esc_attr($tool_name); ?>"<?php echo ($filters['tool'] ?? '') === $tool_name ? ' selected' : ''; ?>><?php echo esc_html($tool_name); ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="screen-reader-text" for="aib-log-status"><?php esc_html_e('Status', 'ai-bridge'); ?></label>
                <select id="aib-log-status" name="log_status">
                    <option value=""><?php esc_html_e('All results', 'ai-bridge'); ?></option>
                    <?php foreach (['ok' => __('ok', 'ai-bridge'), 'error' => __('error', 'ai-bridge'), 'running' => __('running', 'ai-bridge')] as $val => $label) : ?>
                        <option value="<?php echo esc_attr($val); ?>"<?php echo ($filters['status'] ?? '') === $val ? ' selected' : ''; ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="screen-reader-text" for="aib-log-conn"><?php esc_html_e('Connection', 'ai-bridge'); ?></label>
                <input id="aib-log-conn" type="search" name="log_connection" value="<?php echo esc_attr($filters['connection'] ?? ''); ?>" placeholder="<?php esc_attr_e('Filter connection…', 'ai-bridge'); ?>">
                <button type="submit" class="button"><?php esc_html_e('Filter', 'ai-bridge'); ?></button>
                <?php if ($filters) : ?>
                    <a class="button-link" href="<?php echo esc_url(self::page_url('activity')); ?>"><?php esc_html_e('Reset', 'ai-bridge'); ?></a>
                <?php endif; ?>
            </form>
            <div class="aib-row">
                <?php self::action_form('ai_bridge_export_log', __('Export JSON', 'ai-bridge'), 'secondary', $export_fields); ?>
                <?php self::action_form(
                    'ai_bridge_clear_log',
                    __('Clear log', 'ai-bridge'),
                    'secondary',
                    [],
                    __('Delete all activity log records permanently?', 'ai-bridge'),
                ); ?>
            </div>
        </div>
        <?php
        if (!$rows) {
            echo '<div class="aib-card aib-empty"><p>' . esc_html($filters ? __('No matching activity records.', 'ai-bridge') : __('No activity yet. Every tool call will appear here.', 'ai-bridge')) . '</p></div>';
            return;
        }
        $badges = ['ok' => 'is-ok', 'error' => 'is-error', 'running' => 'is-warn'];
        ?>
        <p class="description"><?php printf(esc_html__('Showing %1$d of %2$d calls. Records are kept for %3$d days.', 'ai-bridge'), count($rows), (int) $total, (int) AI_Bridge_Logger::RETENTION_DAYS); ?></p>
        <table class="widefat striped aib-log">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Time', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Tool', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Result', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Connection', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Details', 'ai-bridge'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row) : ?>
                <?php $time = strtotime($row->created_at . ' UTC'); ?>
                <tr>
                    <td><span title="<?php echo esc_attr($row->created_at . ' UTC'); ?>"><?php echo esc_html(wp_date('Y-m-d H:i:s', $time)); ?></span></td>
                    <td><code><?php echo esc_html($row->tool); ?></code></td>
                    <td><span class="aib-badge <?php echo esc_attr($badges[$row->status] ?? ''); ?>"><?php echo esc_html($row->status); ?></span><br><small><?php echo esc_html($row->duration_ms); ?> ms</small></td>
                    <td><?php echo esc_html($row->connection); ?><br><small><?php echo esc_html($row->ip); ?></small></td>
                    <td><details>
                        <summary><?php echo esc_html($row->message !== '' && $row->message !== null ? (string) $row->message : __('Arguments', 'ai-bridge')); ?></summary>
                        <pre><?php echo esc_html((string) $row->arguments); ?></pre>
                    </details></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($total_pages > 1) : ?>
            <?php $encoded_filters = array_map('rawurlencode', $export_fields); ?>
            <div class="aib-pagination">
                <?php if ($paged > 1) : ?>
                    <a class="button" href="<?php echo esc_url(add_query_arg($encoded_filters + ['paged' => $paged - 1], self::page_url('activity'))); ?>">&larr; <?php esc_html_e('Newer', 'ai-bridge'); ?></a>
                <?php endif; ?>
                <span class="description"><?php printf(esc_html__('Page %1$d of %2$d', 'ai-bridge'), $paged, $total_pages); ?></span>
                <?php if ($paged < $total_pages) : ?>
                    <a class="button" href="<?php echo esc_url(add_query_arg($encoded_filters + ['paged' => $paged + 1], self::page_url('activity'))); ?>"><?php esc_html_e('Older', 'ai-bridge'); ?> &rarr;</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php
    }

    private static function render_backups()
    {
        $file_backups = class_exists('AI_Bridge_Backup') ? AI_Bridge_Backup::list_all('', 100) : [];
        $db_exports = (class_exists('AI_Bridge_Backup') && method_exists('AI_Bridge_Backup', 'list_exports')) ? AI_Bridge_Backup::list_exports(100) : [];
        if (is_wp_error($file_backups)) {
            echo '<div class="aib-notice is-error"><p>' . esc_html($file_backups->get_error_message()) . '</p></div>';
            return;
        }
        if (is_wp_error($db_exports)) {
            $db_exports = [];
        }
        if (!$file_backups && !$db_exports) {
            ?>
            <div class="aib-card aib-empty">
                <p><?php esc_html_e('No automatic backups yet. File edits and database exports are saved here for 14 days.', 'ai-bridge'); ?></p>
            </div>
            <?php
            return;
        }
        $format_bytes = static function ($bytes) {
            return function_exists('size_format') ? size_format((int) $bytes) : ((int) $bytes . ' B');
        };
        ?>
        <p class="description"><?php printf(esc_html__('Automatic backups before file writes/deletes and database exports. Kept for %d days.', 'ai-bridge'), class_exists('AI_Bridge_Backup') ? (int) AI_Bridge_Backup::RETENTION_DAYS : 14); ?></p>
        <?php if ($file_backups) : ?>
            <h2><?php esc_html_e('File backups', 'ai-bridge'); ?></h2>
            <table class="widefat striped" id="aib-file-backups"
                   data-url="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                   data-nonce="<?php echo esc_attr(wp_create_nonce('ai_bridge_preview_backup')); ?>"
                   data-loading="<?php echo esc_attr(__('Loading preview…', 'ai-bridge')); ?>"
                   data-error="<?php echo esc_attr(__('Preview failed. Close and reopen to retry.', 'ai-bridge')); ?>">
                <thead><tr>
                    <th scope="col"><?php esc_html_e('File', 'ai-bridge'); ?></th>
                    <th scope="col"><?php esc_html_e('Created', 'ai-bridge'); ?></th>
                    <th scope="col"><?php esc_html_e('Size', 'ai-bridge'); ?></th>
                    <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'ai-bridge'); ?></span></th>
                </tr></thead>
                <tbody>
                <?php foreach ($file_backups as $row) : ?>
                    <tr>
                        <td>
                            <code><?php echo esc_html((string) ($row['path'] ?? '')); ?></code><br>
                            <small><?php echo esc_html((string) $row['id']); ?></small>
                            <details class="aib-diff-details" data-id="<?php echo esc_attr($row['id']); ?>">
                                <summary><?php esc_html_e('Preview diff vs current file', 'ai-bridge'); ?></summary>
                                <div role="status" aria-live="polite"></div>
                            </details>
                        </td>
                        <td><?php echo esc_html(wp_date('Y-m-d H:i:s', (int) ($row['time'] ?? 0))); ?></td>
                        <td><?php echo esc_html($format_bytes($row['size'] ?? 0)); ?></td>
                        <td class="aib-actions-inline">
                            <?php self::action_form(
                                'ai_bridge_restore_backup',
                                __('Restore', 'ai-bridge'),
                                'secondary',
                                ['id' => $row['id']],
                                sprintf(__('Restore this backup over %s? The current version will be backed up first.', 'ai-bridge'), (string) ($row['path'] ?? '')),
                            ); ?>
                            <?php self::action_form(
                                'ai_bridge_delete_backup',
                                __('Delete', 'ai-bridge'),
                                'link-delete',
                                ['id' => $row['id']],
                                __('Delete this backup permanently?', 'ai-bridge'),
                            ); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <?php if ($db_exports) : ?>
            <h2><?php esc_html_e('Database exports', 'ai-bridge'); ?></h2>
            <table class="widefat striped">
                <thead><tr>
                    <th scope="col"><?php esc_html_e('Export', 'ai-bridge'); ?></th>
                    <th scope="col"><?php esc_html_e('Created', 'ai-bridge'); ?></th>
                    <th scope="col"><?php esc_html_e('Size', 'ai-bridge'); ?></th>
                    <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'ai-bridge'); ?></span></th>
                </tr></thead>
                <tbody>
                <?php foreach ($db_exports as $row) : ?>
                    <tr>
                        <td><code><?php echo esc_html((string) $row['id']); ?>.sql.bak</code></td>
                        <td><?php echo esc_html(wp_date('Y-m-d H:i:s', (int) ($row['time'] ?? 0))); ?></td>
                        <td><?php echo esc_html($format_bytes($row['size'] ?? 0)); ?></td>
                        <td class="aib-actions-inline">
                            <?php self::action_form('ai_bridge_download_backup', __('Download', 'ai-bridge'), 'secondary', ['id' => $row['id']]); ?>
                            <?php self::action_form(
                                'ai_bridge_delete_backup',
                                __('Delete', 'ai-bridge'),
                                'link-delete',
                                ['id' => $row['id']],
                                __('Delete this database export permanently?', 'ai-bridge'),
                            ); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <?php
    }

    private static function render_settings()
    {
        $release = AI_Bridge_Updater::latest();
        $auto = AI_Bridge_Updater::auto_update_is_on();
        $sharing = get_option('ai_bridge_share_abilities') === '1';
        $abilities_api = function_exists('wp_register_ability');
        $skill_url = plugins_url('skill/SKILL.md', AI_BRIDGE_DIR . 'ai-bridge.php');
        $php_forced_off = defined('AI_BRIDGE_DISABLE_PHP_EXEC') && AI_BRIDGE_DISABLE_PHP_EXEC;
        $cli_forced_off = defined('AI_BRIDGE_DISABLE_WP_CLI') && AI_BRIDGE_DISABLE_WP_CLI;
        $php_disabled = $php_forced_off || get_option('ai_bridge_disable_php_exec') === '1';
        $cli_disabled = $cli_forced_off || get_option('ai_bridge_disable_wp_cli') === '1';
        ?>
        <div class="aib-grid-2">
        <div class="aib-card">
            <h2><?php esc_html_e('Execution restrictions', 'ai-bridge'); ?></h2>
            <p><?php esc_html_e('Disable arbitrary code execution tools site-wide, even for Full-access connections. You can also lock these in wp-config.php with AI_BRIDGE_DISABLE_PHP_EXEC and AI_BRIDGE_DISABLE_WP_CLI.', 'ai-bridge'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ai_bridge_execution_restrictions">
                <?php if (self::is_network_context()) : ?><input type="hidden" name="network" value="1"><?php endif; ?>
                <?php wp_nonce_field('ai_bridge_execution_restrictions'); ?>
                <div class="aib-stack">
                    <label class="aib-check">
                        <input type="checkbox" name="disable_php_exec" value="1"<?php echo $php_disabled ? ' checked' : ''; ?><?php echo $php_forced_off ? ' disabled' : ''; ?>>
                        <span><strong><?php esc_html_e('Disable php_execute', 'ai-bridge'); ?></strong> &mdash; <?php esc_html_e('Block arbitrary PHP eval calls.', 'ai-bridge'); ?><?php if ($php_forced_off) : ?> <em>(<?php esc_html_e('Locked by wp-config.php', 'ai-bridge'); ?>)</em><?php endif; ?></span>
                    </label>
                    <label class="aib-check">
                        <input type="checkbox" name="disable_wp_cli" value="1"<?php echo $cli_disabled ? ' checked' : ''; ?><?php echo $cli_forced_off ? ' disabled' : ''; ?>>
                        <span><strong><?php esc_html_e('Disable wp_cli', 'ai-bridge'); ?></strong> &mdash; <?php esc_html_e('Block WP-CLI subprocess execution.', 'ai-bridge'); ?><?php if ($cli_forced_off) : ?> <em>(<?php esc_html_e('Locked by wp-config.php', 'ai-bridge'); ?>)</em><?php endif; ?></span>
                    </label>
                </div>
                <?php submit_button(__('Save restrictions', 'ai-bridge'), 'primary', 'submit', false); ?>
            </form>
        </div>

        <div class="aib-card">
            <h2><?php esc_html_e('Updates', 'ai-bridge'); ?></h2>
            <p>
                <?php esc_html_e('Installed:', 'ai-bridge'); ?> <strong><?php echo esc_html(AI_BRIDGE_VERSION); ?></strong> &middot;
                <?php esc_html_e('Latest on GitHub:', 'ai-bridge'); ?>
                <strong><?php echo $release ? esc_html($release['version']) : esc_html__('no release found', 'ai-bridge'); ?></strong>
                <?php if ($release && version_compare($release['version'], AI_BRIDGE_VERSION, '>')) : ?>
                    &middot; <a href="<?php echo esc_url(self_admin_url('update-core.php')); ?>"><?php esc_html_e('Update now', 'ai-bridge'); ?></a>
                <?php endif; ?>
            </p>
            <div class="aib-row">
                <span class="aib-badge <?php echo $auto ? 'is-ok' : ''; ?>"><?php echo $auto ? esc_html__('Automatic updates on', 'ai-bridge') : esc_html__('Automatic updates off', 'ai-bridge'); ?></span>
                <?php self::action_form('ai_bridge_auto_update', $auto ? __('Turn off automatic updates', 'ai-bridge') : __('Turn on automatic updates', 'ai-bridge'), 'secondary', ['enabled' => $auto ? '' : '1']); ?>
                <?php self::action_form('ai_bridge_check_update', __('Check now', 'ai-bridge')); ?>
            </div>
            <p class="description"><?php esc_html_e('Automatic updates install each new GitHub release on this site without review, about twice a day. Anyone who can publish a release on that repository can run code here.', 'ai-bridge'); ?></p>
        </div>

        <div class="aib-card">
            <h2><?php esc_html_e('Agent skills', 'ai-bridge'); ?></h2>
            <p><?php esc_html_e('Focused guides that teach AI apps to operate safely, design cleanly and write valid Gutenberg blocks. Connected apps (including cloud clients) can load them automatically via the skill_get MCP tool, or you can download them below.', 'ai-bridge'); ?></p>
            <div class="aib-row">
                <a class="button" href="<?php echo esc_url($skill_url); ?>" download="SKILL.md"><?php esc_html_e('SKILL.md (Core)', 'ai-bridge'); ?></a>
                <a class="button" href="<?php echo esc_url(plugins_url('skill/design.md', AI_BRIDGE_DIR . 'ai-bridge.php')); ?>" download="design.md"><?php esc_html_e('design.md (Web Design)', 'ai-bridge'); ?></a>
                <a class="button" href="<?php echo esc_url(plugins_url('skill/gutenberg.md', AI_BRIDGE_DIR . 'ai-bridge.php')); ?>" download="gutenberg.md"><?php esc_html_e('gutenberg.md (Gutenberg)', 'ai-bridge'); ?></a>
            </div>
            <p class="description"><?php esc_html_e('Optional full packs for local IDEs: npx skills add WordPress/agent-skills · npx skills add Leonxlnx/taste-skill --skill design-taste-frontend', 'ai-bridge'); ?></p>
        </div>

        <div class="aib-card">
            <h2><?php esc_html_e('Share tools with other MCP plugins', 'ai-bridge'); ?></h2>
            <p><?php esc_html_e('Registers every AI Bridge tool with the WordPress Abilities API as ai-bridge/…, so MCP servers built on it, such as the WordPress MCP Adapter, can call them. Only administrators can run them, with full access, and each call is logged here.', 'ai-bridge'); ?></p>
            <?php if (!$abilities_api) : ?>
                <p class="description"><?php esc_html_e('Needs WordPress 6.9 or later.', 'ai-bridge'); ?></p>
            <?php else : ?>
                <div class="aib-row">
                    <span class="aib-badge <?php echo $sharing ? 'is-ok' : ''; ?>"><?php echo $sharing ? esc_html__('Shared', 'ai-bridge') : esc_html__('Not shared', 'ai-bridge'); ?></span>
                    <?php self::action_form('ai_bridge_share_abilities', $sharing ? __('Stop sharing', 'ai-bridge') : __('Share tools', 'ai-bridge'), 'secondary', ['enabled' => $sharing ? '' : '1']); ?>
                </div>
            <?php endif; ?>
        </div>
        </div>
        <?php
    }
}
