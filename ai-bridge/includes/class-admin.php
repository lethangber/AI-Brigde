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
    const TABS = ['connect', 'connections', 'activity', 'settings'];

    public static function init()
    {
        add_action(is_multisite() ? 'network_admin_menu' : 'admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_ai_bridge_toggle', [self::class, 'handle_toggle']);
        add_action('admin_post_ai_bridge_create_token', [self::class, 'handle_create_token']);
        add_action('admin_post_ai_bridge_create_app_password', [self::class, 'handle_create_app_password']);
        add_action('admin_post_ai_bridge_revoke_token', [self::class, 'handle_revoke_token']);
        add_action('admin_post_ai_bridge_check_update', [self::class, 'handle_check_update']);
        add_action('admin_post_ai_bridge_auto_update', [self::class, 'handle_auto_update']);
        add_action('admin_post_ai_bridge_share_abilities', [self::class, 'handle_share_abilities']);
    }

    private static function capability()
    {
        return is_multisite() ? 'manage_network_options' : 'manage_options';
    }

    private static function page_url($tab = 'connect')
    {
        $base = is_multisite() ? network_admin_url('admin.php') : admin_url('admin.php');
        return add_query_arg(['page' => self::PAGE, 'tab' => $tab], $base);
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

    public static function menu()
    {
        add_menu_page('AI Bridge', 'AI Bridge', self::capability(), self::PAGE, [self::class, 'render'], 'dashicons-rest-api');
    }

    public static function enqueue($hook)
    {
        if ($hook !== 'toplevel_page_' . self::PAGE) {
            return;
        }
        wp_enqueue_style('ai-bridge-admin', plugins_url('assets/admin.css', AI_BRIDGE_DIR . 'ai-bridge.php'), [], AI_BRIDGE_VERSION);
    }

    public static function handle_toggle()
    {
        self::guard('ai_bridge_toggle');
        update_option('ai_bridge_enabled', !empty($_POST['enabled']) ? '1' : '0');
        wp_safe_redirect(self::page_url(self::current_tab()));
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
        wp_safe_redirect(add_query_arg(['tool' => $tool, 'method' => $method], self::page_url('connect')));
        exit;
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

    public static function handle_revoke_token()
    {
        self::guard('ai_bridge_revoke_token');
        AI_Bridge_Auth::revoke(sanitize_key(wp_unslash($_POST['id'] ?? '')));
        wp_safe_redirect(self::page_url('connections'));
        exit;
    }

    /**
     * A small form that posts one admin action.
     */
    private static function action_form($action, $label, $type = 'secondary', array $fields = [])
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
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
        $connections = AI_Bridge_Auth::all();
        $tabs = [
            'connect' => __('Connect an AI app', 'ai-bridge'),
            'connections' => __('Connections', 'ai-bridge'),
            'activity' => __('Activity', 'ai-bridge'),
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
                        <?php self::action_form('ai_bridge_toggle', $enabled ? __('Turn off', 'ai-bridge') : __('Turn on', 'ai-bridge'), $enabled ? 'secondary' : 'primary', ['enabled' => $enabled ? '' : '1', 'tab' => $tab]); ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($forced_off) : ?>
                <div class="aib-notice is-error"><p><?php esc_html_e('Turned off by the AI_BRIDGE_DISABLE constant in wp-config.php.', 'ai-bridge'); ?></p></div>
            <?php elseif (!$enabled) : ?>
                <div class="aib-notice"><p><?php esc_html_e('No AI app can connect until you turn the server on.', 'ai-bridge'); ?></p></div>
            <?php endif; ?>
            <?php if (!AI_Bridge_Auth::transport_is_secure()) : ?>
                <div class="aib-notice is-error"><p><?php esc_html_e('This site is not on HTTPS, so connections will be refused.', 'ai-bridge'); ?></p></div>
            <?php endif; ?>

            <?php self::render_stats($connections); ?>

            <nav class="nav-tab-wrapper aib-tabs" aria-label="<?php esc_attr_e('AI Bridge sections', 'ai-bridge'); ?>">
                <?php foreach ($tabs as $key => $label) : ?>
                    <a href="<?php echo esc_url(self::page_url($key)); ?>" class="nav-tab<?php echo $tab === $key ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $key ? ' aria-current="page"' : ''; ?>>
                        <?php echo esc_html($label); ?>
                        <?php if ($key === 'connections') : ?><span class="count"><?php echo (int) count($connections); ?></span><?php endif; ?>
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
                case 'settings':
                    self::render_settings();
                    break;
                default:
                    ?>
                    <div class="aib-card aib-endpoint">
                        <label for="aib-endpoint"><strong><?php esc_html_e('MCP endpoint', 'ai-bridge'); ?></strong></label>
                        <input id="aib-endpoint" type="text" readonly value="<?php echo esc_attr(AI_Bridge_Server::url()); ?>" onfocus="this.select()">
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

    private static function render_stats(array $connections)
    {
        $stats = AI_Bridge_Logger::stats();
        ?>
        <dl class="aib-stats">
            <div class="aib-stat"><dt><?php esc_html_e('Connections', 'ai-bridge'); ?></dt><dd><?php echo (int) count($connections); ?></dd></div>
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
        <p class="description"><?php esc_html_e('Application Passwords are managed under Users → Profile.', 'ai-bridge'); ?></p>
        <table class="widefat striped">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Name', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Access', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Last used', 'ai-bridge'); ?></th>
                <th scope="col"><?php esc_html_e('Expires', 'ai-bridge'); ?></th>
                <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'ai-bridge'); ?></span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($tokens as $id => $row) : ?>
                <?php $expires = (int) (($row['kind'] ?? '') === 'oauth' ? $row['refresh_expires'] : $row['expires']); ?>
                <tr>
                    <td><strong><?php echo esc_html($row['label']); ?></strong><br><small><?php echo ($row['kind'] ?? '') === 'oauth' ? esc_html__('OAuth sign-in', 'ai-bridge') : esc_html__('Access token', 'ai-bridge'); ?></small></td>
                    <td><?php echo self::scope_badge($row['scope']); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in scope_badge. ?></td>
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
                    <td><?php self::action_form('ai_bridge_revoke_token', __('Revoke', 'ai-bridge'), 'link-delete', ['id' => $id]); ?></td>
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
            echo '<div class="aib-card aib-empty"><p>' . esc_html__('No activity yet. Every tool call will appear here.', 'ai-bridge') . '</p></div>';
            return;
        }
        $badges = ['ok' => 'is-ok', 'error' => 'is-error', 'running' => 'is-warn'];
        ?>
        <p class="description"><?php printf(esc_html__('The latest 100 calls. Records are kept for %d days.', 'ai-bridge'), (int) AI_Bridge_Logger::RETENTION_DAYS); ?></p>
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
        <?php
    }

    private static function render_settings()
    {
        $release = AI_Bridge_Updater::latest();
        $auto = AI_Bridge_Updater::auto_update_is_on();
        $sharing = get_option('ai_bridge_share_abilities') === '1';
        $abilities_api = function_exists('wp_register_ability');
        $skill_url = plugins_url('skill/SKILL.md', AI_BRIDGE_DIR . 'ai-bridge.php');
        ?>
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
            <h2><?php esc_html_e('Agent skill', 'ai-bridge'); ?></h2>
            <p><?php esc_html_e('Instructions that teach an AI app to work safely on this site: where SEO and builder settings live, how to undo changes, and how to check the result. The setup prompt asks apps that support Agent Skills to install it.', 'ai-bridge'); ?></p>
            <div class="aib-row">
                <a class="button" href="<?php echo esc_url($skill_url); ?>" download="SKILL.md"><?php esc_html_e('Download SKILL.md', 'ai-bridge'); ?></a>
                <span class="description"><?php esc_html_e('Save it as ~/.claude/skills/ai-bridge/SKILL.md (Claude Code) or ~/.codex/skills/ai-bridge/SKILL.md (Codex).', 'ai-bridge'); ?></span>
            </div>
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
        <?php
    }
}
