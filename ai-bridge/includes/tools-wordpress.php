<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('ai_bridge_register_tools', 'ai_bridge_register_wordpress_tools');

function ai_bridge_register_wordpress_tools()
{
    AI_Bridge_Tools::add('site_info', 'read', 'Overview of the site: versions, paths, theme, plugins, post types, and what this connection may do. Call this first.', [], [], 'ai_bridge_site_info');

    AI_Bridge_Tools::add('post_list', 'read', 'List posts, pages or any custom post type.', [
        'post_type' => ['type' => 'string', 'description' => 'Default: any.'],
        'status' => ['type' => 'string', 'description' => 'Default: any.'],
        'search' => ['type' => 'string'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
        'offset' => ['type' => 'integer', 'minimum' => 0],
    ], [], 'ai_bridge_post_list');

    AI_Bridge_Tools::add('post_get', 'read', 'Get one post with its full content, meta and terms.', [
        'id' => ['type' => 'integer', 'minimum' => 1],
    ], ['id'], 'ai_bridge_post_get');

    AI_Bridge_Tools::add('post_save', 'content', 'Create a post or page, or update one when id is given. Accepts Gutenberg block markup in content.', [
        'id' => ['type' => 'integer', 'minimum' => 1],
        'post_type' => ['type' => 'string', 'description' => 'Default: post.'],
        'title' => ['type' => 'string'],
        'content' => ['type' => 'string'],
        'excerpt' => ['type' => 'string'],
        'status' => ['type' => 'string', 'description' => 'draft (default for new posts), publish, pending, private...'],
        'slug' => ['type' => 'string'],
        'parent' => ['type' => 'integer', 'minimum' => 0],
        'menu_order' => ['type' => 'integer'],
        'template' => ['type' => 'string', 'description' => 'Page template file.'],
        'featured_media' => ['type' => 'integer', 'minimum' => 0],
        'meta' => ['type' => 'object', 'description' => 'Meta key to value.'],
        'terms' => ['type' => 'object', 'description' => 'Taxonomy to a list of term names or ids.'],
    ], [], 'ai_bridge_post_save');

    AI_Bridge_Tools::add('post_delete', 'content', 'Move a post to the trash, or delete it permanently with force=true.', [
        'id' => ['type' => 'integer', 'minimum' => 1],
        'force' => ['type' => 'boolean'],
    ], ['id'], 'ai_bridge_post_delete', true);

    AI_Bridge_Tools::add('media_sideload', 'content', 'Download a file from a URL into the media library. Returns the attachment id and URL.', [
        'url' => ['type' => 'string', 'format' => 'uri'],
        'filename' => ['type' => 'string'],
        'title' => ['type' => 'string'],
        'alt' => ['type' => 'string'],
        'attach_to' => ['type' => 'integer', 'minimum' => 0],
    ], ['url'], 'ai_bridge_media_sideload');

    AI_Bridge_Tools::add('user_list', 'read', 'List users with their roles. Password hashes are not returned.', [
        'role' => ['type' => 'string'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
    ], [], 'ai_bridge_user_list');

    AI_Bridge_Tools::add('option_get', 'full', 'Read a WordPress option. Options can hold API keys, so this needs the full scope.', [
        'name' => ['type' => 'string', 'minLength' => 1],
    ], ['name'], 'ai_bridge_option_get', false, true);

    AI_Bridge_Tools::add('option_set', 'full', 'Create or update a WordPress option.', [
        'name' => ['type' => 'string', 'minLength' => 1],
        'value' => ['type' => ['string', 'number', 'integer', 'boolean', 'array', 'object', 'null'], 'description' => 'Any JSON value.'],
    ], ['name', 'value'], 'ai_bridge_option_set', true);

    AI_Bridge_Tools::add('plugin_list', 'read', 'List installed plugins and whether they are active.', [], [], 'ai_bridge_plugin_list');

    AI_Bridge_Tools::add('plugin_install', 'full', 'Install a plugin from wordpress.org by slug, or from a ZIP URL.', [
        'slug' => ['type' => 'string'],
        'zip_url' => ['type' => 'string', 'format' => 'uri'],
        'activate' => ['type' => 'boolean'],
    ], [], 'ai_bridge_plugin_install', true);

    AI_Bridge_Tools::add('plugin_toggle', 'full', 'Activate or deactivate a plugin. plugin is its file as given by plugin_list.', [
        'plugin' => ['type' => 'string'],
        'active' => ['type' => 'boolean'],
    ], ['plugin', 'active'], 'ai_bridge_plugin_toggle', true);

    AI_Bridge_Tools::add('theme_list', 'read', 'List installed themes and the active one.', [], [], 'ai_bridge_theme_list');

    AI_Bridge_Tools::add('theme_install', 'full', 'Install a theme from wordpress.org by slug, or from a ZIP URL.', [
        'slug' => ['type' => 'string'],
        'zip_url' => ['type' => 'string', 'format' => 'uri'],
        'activate' => ['type' => 'boolean'],
    ], [], 'ai_bridge_theme_install', true);

    AI_Bridge_Tools::add('theme_switch', 'full', 'Activate an installed theme by its stylesheet (folder name).', [
        'stylesheet' => ['type' => 'string'],
    ], ['stylesheet'], 'ai_bridge_theme_switch', true);
}

function ai_bridge_site_info()
{
    global $wpdb, $wp_version;
    require_once ABSPATH . 'wp-admin/includes/plugin.php';

    $theme = wp_get_theme();
    $context = AI_Bridge_Auth::context();
    return [
        'home_url' => home_url(),
        'admin_url' => admin_url(),
        'environment' => wp_get_environment_type(),
        'wordpress' => $wp_version,
        'php' => PHP_VERSION,
        'database' => $wpdb->db_server_info(),
        'table_prefix' => $wpdb->prefix,
        'abspath' => wp_normalize_path(ABSPATH),
        'content_dir' => wp_normalize_path(WP_CONTENT_DIR),
        'multisite' => is_multisite(),
        'permalinks' => get_option('permalink_structure'),
        'language' => get_locale(),
        'block_theme' => function_exists('wp_is_block_theme') ? wp_is_block_theme() : false,
        'theme' => ['name' => $theme->get('Name'), 'stylesheet' => $theme->get_stylesheet(), 'template' => $theme->get_template(), 'version' => $theme->get('Version')],
        'active_plugins' => get_option('active_plugins', []),
        'post_types' => array_values(get_post_types(['show_ui' => true])),
        'server' => ['software' => (string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 'reads_htaccess' => AI_Bridge_Htaccess::server_reads_it()],
        'integrations' => ai_bridge_integrations(),
        'abilities' => function_exists('wp_get_abilities') ? count(wp_get_abilities()) : null,
        'connection' => ['label' => $context['label'], 'scope' => $context['scope']],
    ];
}

/**
 * The plugins that own SEO, page building, shop, cache and translations, so an agent edits settings
 * where they live instead of guessing. Detected by the version constant each plugin defines.
 */
function ai_bridge_integrations()
{
    $known = [
        'seo' => [
            'RANK_MATH_VERSION' => ['Rank Math', ['title' => 'rank_math_title', 'description' => 'rank_math_description', 'focus_keyword' => 'rank_math_focus_keyword', 'robots' => 'rank_math_robots', 'canonical' => 'rank_math_canonical_url']],
            'WPSEO_VERSION' => ['Yoast SEO', ['title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc', 'focus_keyword' => '_yoast_wpseo_focuskw', 'canonical' => '_yoast_wpseo_canonical']],
            'SEOPRESS_VERSION' => ['SEOPress', ['title' => '_seopress_titles_title', 'description' => '_seopress_titles_desc', 'focus_keyword' => '_seopress_analysis_target_kw', 'canonical' => '_seopress_robots_canonical']],
            'AIOSEO_VERSION' => ['All in One SEO', null],
            'THE_SEO_FRAMEWORK_VERSION' => ['The SEO Framework', ['title' => '_genesis_title', 'description' => '_genesis_description', 'canonical' => '_genesis_canonical_uri']],
        ],
        'builder' => [
            'ELEMENTOR_VERSION' => ['Elementor', null],
            'ELEMENTOR_PRO_VERSION' => ['Elementor Pro', null],
            'ET_BUILDER_VERSION' => ['Divi', null],
            'BRICKS_VERSION' => ['Bricks', null],
            'FL_BUILDER_VERSION' => ['Beaver Builder', null],
            'WPB_VC_VERSION' => ['WPBakery', null],
        ],
        'shop' => [
            'WC_VERSION' => ['WooCommerce', null],
        ],
        'cache' => [
            'WP_ROCKET_VERSION' => ['WP Rocket', null],
            'LSCWP_V' => ['LiteSpeed Cache', null],
            'W3TC_VERSION' => ['W3 Total Cache', null],
            'WPCACHEHOME' => ['WP Super Cache', null],
            'FLYING_PRESS_VERSION' => ['FlyingPress', null],
            'AUTOPTIMIZE_PLUGIN_VERSION' => ['Autoptimize', null],
        ],
        'translation' => [
            'ICL_SITEPRESS_VERSION' => ['WPML', null],
            'POLYLANG_VERSION' => ['Polylang', null],
            'TRP_PLUGIN_VERSION' => ['TranslatePress', null],
        ],
    ];

    $found = [];
    foreach ($known as $kind => $plugins) {
        foreach ($plugins as $constant => [$name, $meta_keys]) {
            if (!defined($constant)) {
                continue;
            }
            $row = ['name' => $name, 'version' => (string) constant($constant)];
            if ($kind === 'seo') {
                // All in One SEO keeps its fields in its own table, so post meta would be ignored.
                $row['post_meta'] = $meta_keys;
            }
            $found[$kind][] = $row;
        }
    }
    return $found;
}

function ai_bridge_post_summary(WP_Post $post)
{
    return [
        'id' => $post->ID,
        'type' => $post->post_type,
        'status' => $post->post_status,
        'title' => $post->post_title,
        'slug' => $post->post_name,
        'parent' => $post->post_parent,
        'url' => get_permalink($post),
        'modified' => $post->post_modified_gmt,
    ];
}

function ai_bridge_post_list($args)
{
    $query = new WP_Query([
        'post_type' => $args['post_type'] ?? 'any',
        'post_status' => $args['status'] ?? 'any',
        's' => $args['search'] ?? '',
        'posts_per_page' => (int) ($args['limit'] ?? 20),
        'offset' => (int) ($args['offset'] ?? 0),
        'orderby' => 'modified',
    ]);
    return ['total' => (int) $query->found_posts, 'posts' => array_map('ai_bridge_post_summary', $query->posts)];
}

function ai_bridge_post_get($args)
{
    $post = get_post((int) $args['id']);
    if (!$post) {
        return new WP_Error('not_found', 'No post with this id.');
    }

    $terms = [];
    foreach (get_object_taxonomies($post->post_type) as $taxonomy) {
        $names = wp_get_object_terms($post->ID, $taxonomy, ['fields' => 'names']);
        if (!is_wp_error($names) && $names) {
            $terms[$taxonomy] = $names;
        }
    }

    $meta = array_map(static function ($values) {
        $values = array_map('maybe_unserialize', $values);
        return count($values) === 1 ? $values[0] : $values;
    }, get_post_meta($post->ID));

    return ai_bridge_post_summary($post) + [
        'content' => $post->post_content,
        'excerpt' => $post->post_excerpt,
        'template' => get_page_template_slug($post),
        'meta' => $meta,
        'terms' => $terms,
    ];
}

function ai_bridge_post_save($args)
{
    $map = [
        'post_type' => 'post_type',
        'title' => 'post_title',
        'content' => 'post_content',
        'excerpt' => 'post_excerpt',
        'status' => 'post_status',
        'slug' => 'post_name',
        'parent' => 'post_parent',
        'menu_order' => 'menu_order',
        'template' => 'page_template',
    ];
    $data = [];
    foreach ($map as $key => $field) {
        if (array_key_exists($key, $args)) {
            $data[$field] = $args[$key];
        }
    }

    $is_update = !empty($args['id']);
    if ($is_update) {
        if (!get_post((int) $args['id'])) {
            return new WP_Error('not_found', 'No post with this id.');
        }
        $data['ID'] = (int) $args['id'];
        // wp_insert_post expects slashed input.
        $id = wp_update_post(wp_slash($data), true);
    } else {
        $id = wp_insert_post(wp_slash($data), true);
    }
    if (is_wp_error($id)) {
        return $id;
    }

    foreach ($args['meta'] ?? [] as $key => $value) {
        update_post_meta($id, wp_slash((string) $key), wp_slash($value));
    }
    foreach ($args['terms'] ?? [] as $taxonomy => $terms) {
        $set = wp_set_object_terms($id, (array) $terms, (string) $taxonomy);
        if (is_wp_error($set)) {
            return new WP_Error($set->get_error_code(), sprintf('Post %d was saved, but setting %s failed: %s', $id, $taxonomy, $set->get_error_message()));
        }
    }
    if (isset($args['featured_media'])) {
        if ((int) $args['featured_media'] > 0) {
            set_post_thumbnail($id, (int) $args['featured_media']);
        } else {
            delete_post_thumbnail($id);
        }
    }

    return ai_bridge_post_summary(get_post($id)) + ['created' => !$is_update];
}

function ai_bridge_post_delete($args)
{
    $id = (int) $args['id'];
    if (!get_post($id)) {
        return new WP_Error('not_found', 'No post with this id.');
    }
    $force = !empty($args['force']);
    $result = $force ? wp_delete_post($id, true) : wp_trash_post($id);
    if (!$result) {
        return new WP_Error('delete_failed', 'Could not delete the post.');
    }
    return ['id' => $id, 'permanently_deleted' => $force];
}

function ai_bridge_media_sideload($args)
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $url = (string) $args['url'];
    $temp = download_url($url, 120);
    if (is_wp_error($temp)) {
        return $temp;
    }

    $name = (string) ($args['filename'] ?? basename((string) wp_parse_url($url, PHP_URL_PATH)));
    $file = ['name' => sanitize_file_name($name), 'tmp_name' => $temp];
    $id = media_handle_sideload($file, (int) ($args['attach_to'] ?? 0), $args['title'] ?? null);
    if (is_wp_error($id)) {
        @unlink($temp);
        return $id;
    }

    if (isset($args['alt'])) {
        update_post_meta($id, '_wp_attachment_image_alt', wp_slash((string) $args['alt']));
    }
    return ['id' => $id, 'url' => wp_get_attachment_url($id)];
}

function ai_bridge_user_list($args)
{
    $query = ['number' => (int) ($args['limit'] ?? 100)];
    if (!empty($args['role'])) {
        $query['role'] = (string) $args['role'];
    }
    return array_map(static function ($user) {
        return ['id' => $user->ID, 'login' => $user->user_login, 'email' => $user->user_email, 'name' => $user->display_name, 'roles' => array_values($user->roles)];
    }, get_users($query));
}

function ai_bridge_option_get($args)
{
    $marker = new stdClass();
    $value = get_option((string) $args['name'], $marker);
    if ($value === $marker) {
        return ['exists' => false, 'value' => null];
    }
    return ['exists' => true, 'value' => $value];
}

function ai_bridge_option_set($args)
{
    $name = (string) $args['name'];
    update_option($name, $args['value']);
    return ['name' => $name, 'value' => get_option($name)];
}

function ai_bridge_plugin_list()
{
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $out = [];
    foreach (get_plugins() as $file => $data) {
        $out[] = ['plugin' => $file, 'name' => $data['Name'], 'version' => $data['Version'], 'active' => is_plugin_active($file)];
    }
    return $out;
}

/**
 * Installs a package with WordPress's own upgrader.
 *
 * @param string $kind "plugin" or "theme".
 * @return WP_Upgrader|WP_Error
 */
function ai_bridge_install_package($kind, array $args)
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_once ABSPATH . 'wp-admin/includes/theme.php';
    require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
    require_once ABSPATH . 'wp-admin/includes/theme-install.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

    $package = (string) ($args['zip_url'] ?? '');
    if ($package === '') {
        $slug = sanitize_key((string) ($args['slug'] ?? ''));
        if ($slug === '') {
            return new WP_Error('missing_package', 'Provide slug or zip_url.');
        }
        $info = $kind === 'plugin'
            ? plugins_api('plugin_information', ['slug' => $slug, 'fields' => ['sections' => false]])
            : themes_api('theme_information', ['slug' => $slug, 'fields' => ['sections' => false]]);
        if (is_wp_error($info)) {
            return $info;
        }
        $package = $info->download_link;
    }

    $skin = new WP_Ajax_Upgrader_Skin();
    $upgrader = $kind === 'plugin' ? new Plugin_Upgrader($skin) : new Theme_Upgrader($skin);
    $result = $upgrader->install($package);

    if (is_wp_error($result)) {
        return $result;
    }
    if (is_wp_error($skin->result)) {
        return $skin->result;
    }
    if ($skin->get_errors()->has_errors()) {
        return new WP_Error('install_failed', $skin->get_error_messages());
    }
    if (!$result) {
        return new WP_Error('install_failed', 'Installation failed. WordPress may not have direct write access to the filesystem.');
    }
    return $upgrader;
}

function ai_bridge_plugin_install($args)
{
    $upgrader = ai_bridge_install_package('plugin', $args);
    if (is_wp_error($upgrader)) {
        return $upgrader;
    }

    $plugin = $upgrader->plugin_info();
    $out = ['plugin' => $plugin, 'active' => false];
    if (!empty($args['activate'])) {
        $activated = activate_plugin($plugin);
        if (is_wp_error($activated)) {
            return new WP_Error($activated->get_error_code(), 'Installed, but activation failed: ' . $activated->get_error_message());
        }
        $out['active'] = true;
    }
    return $out;
}

function ai_bridge_plugin_toggle($args)
{
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $plugin = (string) $args['plugin'];
    if (!isset(get_plugins()[$plugin])) {
        return new WP_Error('not_found', 'No such plugin: ' . $plugin);
    }

    if (empty($args['active'])) {
        if ($plugin === plugin_basename(AI_BRIDGE_DIR . 'ai-bridge.php')) {
            return new WP_Error('refused', 'Deactivating AI Bridge would end this connection. An administrator can do it in wp-admin.');
        }
        deactivate_plugins($plugin);
        return ['plugin' => $plugin, 'active' => false];
    }

    $activated = activate_plugin($plugin);
    if (is_wp_error($activated)) {
        return $activated;
    }
    return ['plugin' => $plugin, 'active' => true];
}

function ai_bridge_theme_list()
{
    $active = get_stylesheet();
    $out = [];
    foreach (wp_get_themes() as $stylesheet => $theme) {
        $out[] = ['stylesheet' => $stylesheet, 'name' => $theme->get('Name'), 'version' => $theme->get('Version'), 'active' => $stylesheet === $active];
    }
    return $out;
}

function ai_bridge_theme_install($args)
{
    $upgrader = ai_bridge_install_package('theme', $args);
    if (is_wp_error($upgrader)) {
        return $upgrader;
    }

    $theme = $upgrader->theme_info();
    if (!$theme) {
        return new WP_Error('install_failed', 'The theme was installed but could not be identified.');
    }
    $stylesheet = $theme->get_stylesheet();
    if (!empty($args['activate'])) {
        switch_theme($stylesheet);
    }
    return ['stylesheet' => $stylesheet, 'active' => !empty($args['activate'])];
}

function ai_bridge_theme_switch($args)
{
    $stylesheet = (string) $args['stylesheet'];
    $theme = wp_get_theme($stylesheet);
    if (!$theme->exists()) {
        return new WP_Error('not_found', 'No such theme: ' . $stylesheet);
    }
    if (!$theme->is_allowed()) {
        return new WP_Error('not_allowed', 'This theme is not enabled for this network.');
    }
    switch_theme($stylesheet);
    return ['stylesheet' => get_stylesheet()];
}
