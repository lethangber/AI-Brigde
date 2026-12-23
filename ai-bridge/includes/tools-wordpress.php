<?php

if (!defined('ABSPATH')) {
    exit;
}

function ai_bridge_register_wordpress_tools()
{
    AI_Bridge_Tools::add('site_info', 'read', 'Overview of the site: versions, paths, theme, plugins, post types, and what this connection may do. Call this first.', [], [], 'ai_bridge_site_info');

    AI_Bridge_Tools::add('post_list', 'read', 'List posts, pages or any custom post type.', [
        'post_type' => ['type' => 'string', 'description' => 'Default: any.'],
        'status' => ['type' => 'string', 'description' => 'Default: any.'],
        'search' => ['type' => 'string'],
        'author' => ['type' => 'integer', 'minimum' => 1],
        'taxonomy' => ['type' => 'string', 'description' => 'Filter by taxonomy slug (pair with term).'],
        'term' => ['type' => 'string', 'description' => 'Term slug or id for the taxonomy filter.'],
        'orderby' => ['type' => 'string', 'enum' => ['modified', 'date', 'title', 'ID', 'menu_order']],
        'order' => ['type' => 'string', 'enum' => ['DESC', 'ASC']],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
        'offset' => ['type' => 'integer', 'minimum' => 0],
    ], [], 'ai_bridge_post_list');

    AI_Bridge_Tools::add('post_get', 'read', 'Get one post with its full content, meta and terms.', [
        'id' => ['type' => 'integer', 'minimum' => 1],
    ], ['id'], 'ai_bridge_post_get');

    AI_Bridge_Tools::add('post_save', 'content', 'Create a post or page, or update one when id is given. Accepts Gutenberg block markup in content. Pass null as a meta value to delete that meta key.', [
        'id' => ['type' => 'integer', 'minimum' => 1],
        'post_type' => ['type' => 'string', 'description' => 'Default: post.'],
        'title' => ['type' => 'string'],
        'content' => ['type' => 'string'],
        'excerpt' => ['type' => 'string'],
        'status' => ['type' => 'string', 'description' => 'draft (default for new posts), publish, future, pending, private...'],
        'slug' => ['type' => 'string'],
        'date' => ['type' => 'string', 'description' => 'Local publish date (Y-m-d H:i:s), useful for scheduled posts.'],
        'date_gmt' => ['type' => 'string', 'description' => 'UTC publish date (Y-m-d H:i:s).'],
        'author' => ['type' => 'integer', 'minimum' => 1],
        'parent' => ['type' => 'integer', 'minimum' => 0],
        'menu_order' => ['type' => 'integer'],
        'template' => ['type' => 'string', 'description' => 'Page template file.'],
        'featured_media' => ['type' => 'integer', 'minimum' => 0],
        'meta' => ['type' => 'object', 'description' => 'Meta key to value. Pass null to delete a key.'],
        'terms' => ['type' => 'object', 'description' => 'Taxonomy to a list of term names or ids.'],
    ], [], 'ai_bridge_post_save');

    AI_Bridge_Tools::add('post_delete', 'content', 'Move a post to the trash, or delete it permanently with force=true.', [
        'id' => ['type' => 'integer', 'minimum' => 1],
        'force' => ['type' => 'boolean'],
    ], ['id'], 'ai_bridge_post_delete', true);

    AI_Bridge_Tools::add('term_list', 'read', 'List terms in a taxonomy such as category, post_tag or a custom taxonomy.', [
        'taxonomy' => ['type' => 'string', 'minLength' => 1, 'description' => 'Taxonomy slug, e.g. category, post_tag, product_cat.'],
        'search' => ['type' => 'string'],
        'hide_empty' => ['type' => 'boolean', 'description' => 'Default false.'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
        'offset' => ['type' => 'integer', 'minimum' => 0],
    ], ['taxonomy'], 'ai_bridge_term_list');

    AI_Bridge_Tools::add('term_save', 'content', 'Create a taxonomy term, or update one when id is given.', [
        'taxonomy' => ['type' => 'string', 'minLength' => 1],
        'id' => ['type' => 'integer', 'minimum' => 1],
        'name' => ['type' => 'string', 'minLength' => 1],
        'slug' => ['type' => 'string'],
        'parent' => ['type' => 'integer', 'minimum' => 0],
        'description' => ['type' => 'string'],
    ], ['taxonomy'], 'ai_bridge_term_save');

    AI_Bridge_Tools::add('term_delete', 'content', 'Delete a taxonomy term by id.', [
        'taxonomy' => ['type' => 'string', 'minLength' => 1],
        'id' => ['type' => 'integer', 'minimum' => 1],
    ], ['taxonomy', 'id'], 'ai_bridge_term_delete', true);

    AI_Bridge_Tools::add('media_list', 'read', 'List media library attachments with URL, alt text, title and MIME type.', [
        'search' => ['type' => 'string'],
        'mime_type' => ['type' => 'string', 'description' => 'Filter by MIME type or prefix, e.g. image or application/pdf.'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
        'offset' => ['type' => 'integer', 'minimum' => 0],
    ], [], 'ai_bridge_media_list');

    AI_Bridge_Tools::add('media_update', 'content', 'Update a media attachment\'s title, alt text, caption or description.', [
        'id' => ['type' => 'integer', 'minimum' => 1],
        'title' => ['type' => 'string'],
        'alt' => ['type' => 'string'],
        'caption' => ['type' => 'string'],
        'description' => ['type' => 'string'],
    ], ['id'], 'ai_bridge_media_update');

    AI_Bridge_Tools::add('media_upload', 'content', 'Upload a base64-encoded file directly into the media library with WordPress MIME validation.', [
        'filename' => ['type' => 'string', 'minLength' => 1],
        'content_base64' => ['type' => 'string', 'minLength' => 1],
        'title' => ['type' => 'string'],
        'alt' => ['type' => 'string'],
        'caption' => ['type' => 'string'],
        'attach_to' => ['type' => 'integer', 'minimum' => 0],
    ], ['filename', 'content_base64'], 'ai_bridge_media_upload');

    AI_Bridge_Tools::add('media_sideload', 'content', 'Download a file from a URL into the media library. Returns the attachment id and URL.', [
        'url' => ['type' => 'string', 'format' => 'uri'],
        'filename' => ['type' => 'string'],
        'title' => ['type' => 'string'],
        'alt' => ['type' => 'string'],
        'attach_to' => ['type' => 'integer', 'minimum' => 0],
    ], ['url'], 'ai_bridge_media_sideload', false, false, false, true);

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
    ], [], 'ai_bridge_plugin_install', true, false, false, true);

    AI_Bridge_Tools::add('plugin_toggle', 'full', 'Activate or deactivate a plugin. plugin is its file as given by plugin_list.', [
        'plugin' => ['type' => 'string'],
        'active' => ['type' => 'boolean'],
    ], ['plugin', 'active'], 'ai_bridge_plugin_toggle', true);

    AI_Bridge_Tools::add('plugin_update', 'full', 'Update an installed plugin using WordPress\'s upgrader.', [
        'plugin' => ['type' => 'string', 'minLength' => 1, 'description' => 'Plugin file as given by plugin_list.'],
    ], ['plugin'], 'ai_bridge_plugin_update', true, false, false, true);

    AI_Bridge_Tools::add('plugin_delete', 'full', 'Delete an inactive plugin. Deactivate it first with plugin_toggle.', [
        'plugin' => ['type' => 'string', 'minLength' => 1, 'description' => 'Plugin file as given by plugin_list.'],
    ], ['plugin'], 'ai_bridge_plugin_delete', true);

    AI_Bridge_Tools::add('theme_list', 'read', 'List installed themes and the active one.', [], [], 'ai_bridge_theme_list');

    AI_Bridge_Tools::add('theme_install', 'full', 'Install a theme from wordpress.org by slug, or from a ZIP URL.', [
        'slug' => ['type' => 'string'],
        'zip_url' => ['type' => 'string', 'format' => 'uri'],
        'activate' => ['type' => 'boolean'],
    ], [], 'ai_bridge_theme_install', true, false, false, true);

    AI_Bridge_Tools::add('theme_switch', 'full', 'Activate an installed theme by its stylesheet (folder name).', [
        'stylesheet' => ['type' => 'string'],
    ], ['stylesheet'], 'ai_bridge_theme_switch', true);

    AI_Bridge_Tools::add('rewrite_flush', 'full', 'Flush WordPress permalink rewrite rules (and update .htaccess if applicable).', [
        'hard' => ['type' => 'boolean', 'description' => 'Update .htaccess too. Default true.'],
    ], [], 'ai_bridge_rewrite_flush', false, false, true);

    AI_Bridge_Tools::add('cron_list', 'read', 'List scheduled WP-Cron events, sorted by next run time.', [
        'hook' => ['type' => 'string', 'description' => 'Optional case-insensitive hook name filter.'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
    ], [], 'ai_bridge_cron_list');

    AI_Bridge_Tools::add('transient_delete', 'full', 'Delete one WordPress transient by name, or purge all expired transients with expired_only=true.', [
        'name' => ['type' => 'string', 'minLength' => 1, 'description' => 'Transient name without the _transient_ prefix.'],
        'site' => ['type' => 'boolean', 'description' => 'Delete a site/network transient. Default false.'],
        'expired_only' => ['type' => 'boolean', 'description' => 'Delete all expired transients in the database when true.'],
    ], [], 'ai_bridge_transient_delete', true, false, true);

    AI_Bridge_Tools::add('comment_list', 'read', 'List WordPress comments with status, author and post reference.', [
        'post_id' => ['type' => 'integer', 'minimum' => 1],
        'status' => ['type' => 'string', 'enum' => ['all', 'approve', 'hold', 'spam', 'trash']],
        'search' => ['type' => 'string'],
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
        'offset' => ['type' => 'integer', 'minimum' => 0],
    ], [], 'ai_bridge_comment_list');

    AI_Bridge_Tools::add('comment_update', 'content', 'Moderate or update a WordPress comment (approve, hold, spam, trash, untrash or edit content).', [
        'id' => ['type' => 'integer', 'minimum' => 1],
        'status' => ['type' => 'string', 'enum' => ['approve', 'hold', 'spam', 'trash', 'untrash']],
        'content' => ['type' => 'string'],
    ], ['id'], 'ai_bridge_comment_update', true);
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
        'abilities' => ai_bridge_external_abilities_count(),
        'connection' => ['label' => $context['label'], 'scope' => $context['scope']],
    ];
}

function ai_bridge_external_abilities_count()
{
    if (!function_exists('wp_get_abilities')) {
        return null;
    }
    $count = 0;
    foreach (wp_get_abilities() as $ability) {
        if (strpos($ability->get_name(), 'ai-bridge/') !== 0) {
            $count++;
        }
    }
    return $count;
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
            'BREEZE_VERSION' => ['Breeze', null],
            'WPHB_VERSION' => ['Hummingbird', null],
            'NGINX_HELPER_BASENAME' => ['Nginx Helper', null],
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
    if (isset($GLOBALS['wp_fastest_cache']) && method_exists($GLOBALS['wp_fastest_cache'], 'deleteCache')) {
        $found['cache'][] = ['name' => 'WP Fastest Cache', 'version' => defined('WPFC_VERSION') ? (string) WPFC_VERSION : ''];
    }
    if (function_exists('sg_cachepress_purge_cache')) {
        $found['cache'][] = ['name' => 'SiteGround Optimizer', 'version' => defined('SiteGround_Optimizer\\VERSION') ? (string) constant('SiteGround_Optimizer\\VERSION') : ''];
    }
    if (class_exists('Cache_Enabler')) {
        $found['cache'][] = ['name' => 'Cache Enabler', 'version' => defined('CACHE_ENABLER_VERSION') ? (string) CACHE_ENABLER_VERSION : ''];
    }
    if (class_exists('\\CF\\WordPress\\Hooks')) {
        $found['cache'][] = ['name' => 'Cloudflare', 'version' => defined('CLOUDFLARE_PLUGIN_VERSION') ? (string) CLOUDFLARE_PLUGIN_VERSION : ''];
    }
    if (isset($GLOBALS['kinsta_cache']) && is_object($GLOBALS['kinsta_cache'])) {
        $found['cache'][] = ['name' => 'Kinsta Cache', 'version' => defined('KINSTAMU_VERSION') ? (string) KINSTAMU_VERSION : ''];
    }
    if (class_exists('WpeCommon')) {
        $found['cache'][] = ['name' => 'WP Engine', 'version' => defined('WPE_PLUGIN_VERSION') ? (string) WPE_PLUGIN_VERSION : ''];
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
    $query_args = [
        'post_type' => $args['post_type'] ?? 'any',
        'post_status' => $args['status'] ?? 'any',
        's' => $args['search'] ?? '',
        'posts_per_page' => (int) ($args['limit'] ?? 20),
        'offset' => (int) ($args['offset'] ?? 0),
        'orderby' => $args['orderby'] ?? 'modified',
        'order' => $args['order'] ?? 'DESC',
    ];
    if (!empty($args['author'])) {
        $query_args['author'] = (int) $args['author'];
    }
    if (!empty($args['taxonomy']) && isset($args['term']) && (string) $args['term'] !== '') {
        $term = (string) $args['term'];
        $query_args['tax_query'] = [[
            'taxonomy' => (string) $args['taxonomy'],
            'field' => ctype_digit($term) ? 'term_id' : 'slug',
            'terms' => ctype_digit($term) ? (int) $term : $term,
        ]];
    }
    $query = new WP_Query($query_args);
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

/**
 * Checks whether a content-scoped token may modify a given post type.
 */
function ai_bridge_content_allows_post_type($post_type)
{
    if (AI_Bridge_Auth::has_scope('full')) {
        return true;
    }
    $default = ['post', 'page'];
    $obj = function_exists('get_post_type_object') ? get_post_type_object($post_type) : null;
    if ($obj && !empty($obj->public)) {
        $default[] = $post_type;
    }
    $allowed = (array) apply_filters('ai_bridge_content_post_types', array_values(array_unique($default)));
    return in_array($post_type, $allowed, true);
}

/**
 * Checks whether a content-scoped token may modify a given taxonomy.
 */
function ai_bridge_content_allows_taxonomy($taxonomy)
{
    if (AI_Bridge_Auth::has_scope('full')) {
        return true;
    }
    $default = ['category', 'post_tag'];
    $obj = function_exists('get_taxonomy') ? get_taxonomy($taxonomy) : null;
    if ($obj && !empty($obj->public)) {
        $default[] = $taxonomy;
    }
    $allowed = (array) apply_filters('ai_bridge_content_taxonomies', array_values(array_unique($default)));
    return in_array($taxonomy, $allowed, true);
}

/**
 * Checks whether a content-scoped token may write a protected (_-prefixed) post meta key.
 */
function ai_bridge_content_allows_meta_key($key)
{
    $trimmed = ltrim((string) $key);
    if (AI_Bridge_Auth::has_scope('full') || strpos($trimmed, '_') !== 0) {
        return true;
    }
    $allowed_prefixes = ['_yoast_wpseo_', '_seopress_', '_genesis_'];
    $allowed_exact = ['_wp_attachment_image_alt', '_thumbnail_id', '_wp_page_template'];
    $allowed_exact = (array) apply_filters('ai_bridge_content_allowed_meta', $allowed_exact, $trimmed);
    if (in_array($trimmed, $allowed_exact, true)) {
        return true;
    }
    foreach ($allowed_prefixes as $prefix) {
        if (strpos($trimmed, $prefix) === 0) {
            return true;
        }
    }
    return false;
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
        'date' => 'post_date',
        'date_gmt' => 'post_date_gmt',
        'author' => 'post_author',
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
    $existing = $is_update ? get_post((int) $args['id']) : null;
    if ($is_update && !$existing) {
        return new WP_Error('not_found', 'No post with this id.');
    }

    if ($existing && !ai_bridge_content_allows_post_type((string) $existing->post_type)) {
        return new WP_Error('post_type_forbidden', sprintf('Modifying post type "%s" requires the full scope.', (string) $existing->post_type));
    }
    $target_type = (string) ($data['post_type'] ?? ($existing ? $existing->post_type : 'post'));
    if (!ai_bridge_content_allows_post_type($target_type)) {
        return new WP_Error('post_type_forbidden', sprintf('Modifying post type "%s" requires the full scope.', $target_type));
    }
    foreach ($args['meta'] ?? [] as $key => $value) {
        if (!ai_bridge_content_allows_meta_key((string) $key)) {
            return new WP_Error('protected_meta', sprintf('Modifying protected meta key "%s" requires the full scope.', (string) $key));
        }
    }
    foreach ($args['terms'] ?? [] as $taxonomy => $terms) {
        if (!ai_bridge_content_allows_taxonomy((string) $taxonomy)) {
            return new WP_Error('taxonomy_forbidden', sprintf('Assigning terms in taxonomy "%s" requires the full scope.', (string) $taxonomy));
        }
    }

    if ($is_update) {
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
        if ($value === null) {
            delete_post_meta($id, wp_slash((string) $key));
        } else {
            update_post_meta($id, wp_slash((string) $key), wp_slash($value));
        }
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
    $post = get_post($id);
    if (!$post) {
        return new WP_Error('not_found', 'No post with this id.');
    }
    if (!ai_bridge_content_allows_post_type($post->post_type)) {
        return new WP_Error('post_type_forbidden', sprintf('Deleting post type "%s" requires the full scope.', $post->post_type));
    }
    $force = !empty($args['force']);
    $result = $force ? wp_delete_post($id, true) : wp_trash_post($id);
    if (!$result) {
        return new WP_Error('delete_failed', 'Could not delete the post.');
    }
    return ['id' => $id, 'permanently_deleted' => $force];
}

function ai_bridge_term_list($args)
{
    $taxonomy = (string) $args['taxonomy'];
    if (!taxonomy_exists($taxonomy)) {
        return new WP_Error('unknown_taxonomy', 'No such taxonomy: ' . $taxonomy);
    }
    $terms = get_terms([
        'taxonomy' => $taxonomy,
        'hide_empty' => !empty($args['hide_empty']),
        'search' => (string) ($args['search'] ?? ''),
        'number' => (int) ($args['limit'] ?? 100),
        'offset' => (int) ($args['offset'] ?? 0),
    ]);
    if (is_wp_error($terms)) {
        return $terms;
    }
    return array_map(static function ($term) {
        return [
            'id' => (int) $term->term_id,
            'name' => $term->name,
            'slug' => $term->slug,
            'parent' => (int) $term->parent,
            'count' => (int) $term->count,
            'description' => $term->description,
        ];
    }, $terms);
}

function ai_bridge_term_save($args)
{
    $taxonomy = (string) $args['taxonomy'];
    if (!taxonomy_exists($taxonomy)) {
        return new WP_Error('unknown_taxonomy', 'No such taxonomy: ' . $taxonomy);
    }
    if (!ai_bridge_content_allows_taxonomy($taxonomy)) {
        return new WP_Error('taxonomy_forbidden', sprintf('Modifying taxonomy "%s" requires the full scope.', $taxonomy));
    }
    $payload = [];
    foreach (['name', 'slug', 'description'] as $field) {
        if (array_key_exists($field, $args)) {
            $payload[$field] = (string) $args[$field];
        }
    }
    if (array_key_exists('parent', $args)) {
        $payload['parent'] = (int) $args['parent'];
    }

    $is_update = !empty($args['id']);
    if ($is_update) {
        $id = (int) $args['id'];
        if (!term_exists($id, $taxonomy)) {
            return new WP_Error('not_found', 'No term with this id in taxonomy: ' . $taxonomy);
        }
        $saved = wp_update_term($id, $taxonomy, wp_slash($payload));
    } else {
        if (empty($payload['name'])) {
            return new WP_Error('missing_name', 'name is required when creating a term.');
        }
        $name = $payload['name'];
        unset($payload['name']);
        $saved = wp_insert_term(wp_slash($name), $taxonomy, wp_slash($payload));
    }
    if (is_wp_error($saved)) {
        return $saved;
    }
    $term = get_term((int) $saved['term_id'], $taxonomy);
    return [
        'id' => (int) $term->term_id,
        'name' => $term->name,
        'slug' => $term->slug,
        'parent' => (int) $term->parent,
        'description' => $term->description,
        'created' => !$is_update,
    ];
}

function ai_bridge_term_delete($args)
{
    $taxonomy = (string) $args['taxonomy'];
    $id = (int) $args['id'];
    if (!taxonomy_exists($taxonomy)) {
        return new WP_Error('unknown_taxonomy', 'No such taxonomy: ' . $taxonomy);
    }
    if (!ai_bridge_content_allows_taxonomy($taxonomy)) {
        return new WP_Error('taxonomy_forbidden', sprintf('Deleting terms in taxonomy "%s" requires the full scope.', $taxonomy));
    }
    $deleted = wp_delete_term($id, $taxonomy);
    if (is_wp_error($deleted)) {
        return $deleted;
    }
    if (!$deleted) {
        return new WP_Error('not_found', 'No term with this id or it could not be deleted.');
    }
    return ['id' => $id, 'taxonomy' => $taxonomy, 'deleted' => true];
}

function ai_bridge_media_list($args)
{
    $query_args = [
        'post_type' => 'attachment',
        'post_status' => 'inherit',
        's' => (string) ($args['search'] ?? ''),
        'posts_per_page' => (int) ($args['limit'] ?? 30),
        'offset' => (int) ($args['offset'] ?? 0),
        'orderby' => 'date',
        'order' => 'DESC',
    ];
    if (!empty($args['mime_type'])) {
        $query_args['post_mime_type'] = (string) $args['mime_type'];
    }
    $query = new WP_Query($query_args);
    $items = array_map(static function (WP_Post $att) {
        return [
            'id' => $att->ID,
            'url' => wp_get_attachment_url($att->ID),
            'title' => $att->post_title,
            'alt' => (string) get_post_meta($att->ID, '_wp_attachment_image_alt', true),
            'caption' => $att->post_excerpt,
            'mime_type' => $att->post_mime_type,
            'attached_to' => (int) $att->post_parent,
            'date' => $att->post_date_gmt,
        ];
    }, $query->posts);
    return ['total' => (int) $query->found_posts, 'items' => $items];
}

function ai_bridge_media_update($args)
{
    $id = (int) $args['id'];
    $post = get_post($id);
    if (!$post || $post->post_type !== 'attachment') {
        return new WP_Error('not_found', 'No media attachment with this id.');
    }
    $data = ['ID' => $id];
    if (array_key_exists('title', $args)) {
        $data['post_title'] = (string) $args['title'];
    }
    if (array_key_exists('caption', $args)) {
        $data['post_excerpt'] = (string) $args['caption'];
    }
    if (array_key_exists('description', $args)) {
        $data['post_content'] = (string) $args['description'];
    }
    if (count($data) > 1) {
        $updated = wp_update_post(wp_slash($data), true);
        if (is_wp_error($updated)) {
            return $updated;
        }
    }
    if (array_key_exists('alt', $args)) {
        update_post_meta($id, '_wp_attachment_image_alt', wp_slash((string) $args['alt']));
    }
    $att = get_post($id);
    return [
        'id' => $id,
        'url' => wp_get_attachment_url($id),
        'title' => $att->post_title,
        'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
        'caption' => $att->post_excerpt,
        'description' => $att->post_content,
    ];
}

function ai_bridge_media_upload($args)
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $binary = base64_decode((string) $args['content_base64'], true);
    if ($binary === false || $binary === '') {
        return new WP_Error('invalid_base64', 'content_base64 must be non-empty valid base64.');
    }
    $max = (int) apply_filters('ai_bridge_max_upload_bytes', 20 * MB_IN_BYTES);
    if (strlen($binary) > $max) {
        return new WP_Error('file_too_large', sprintf('Upload is %d bytes; the limit is %d.', strlen($binary), $max));
    }

    $name = sanitize_file_name((string) $args['filename']);
    if ($name === '') {
        return new WP_Error('invalid_filename', 'filename is not valid.');
    }
    $temp = wp_tempnam($name);
    if (!$temp || file_put_contents($temp, $binary) === false) {
        if ($temp) {
            @unlink($temp);
        }
        return new WP_Error('write_failed', 'Could not write temporary upload file.');
    }

    $file = ['name' => $name, 'tmp_name' => $temp];
    $post_data = [];
    if (isset($args['caption'])) {
        $post_data['post_excerpt'] = wp_slash((string) $args['caption']);
    }
    $id = media_handle_sideload($file, (int) ($args['attach_to'] ?? 0), $args['title'] ?? null, $post_data);
    if (is_wp_error($id)) {
        @unlink($temp);
        return $id;
    }
    if (isset($args['alt'])) {
        update_post_meta($id, '_wp_attachment_image_alt', wp_slash((string) $args['alt']));
    }
    return ['id' => $id, 'url' => wp_get_attachment_url($id)];
}

function ai_bridge_media_sideload($args)
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $url = (string) $args['url'];
    $name = sanitize_file_name((string) ($args['filename'] ?? basename((string) wp_parse_url($url, PHP_URL_PATH))));
    if ($name === '') {
        return new WP_Error('invalid_filename', 'Supply a filename for this URL.');
    }
    $max = (int) apply_filters('ai_bridge_max_upload_bytes', 20 * MB_IN_BYTES);
    $temp = wp_tempnam($name);
    if (!$temp) {
        return new WP_Error('write_failed', 'Could not create a temporary download file.');
    }

    try {
        $request = [
            'timeout' => 120,
            'stream' => true,
            'filename' => $temp,
            'headers' => ['Accept-Encoding' => 'identity'],
        ];
        if ($max > 0 && $max < PHP_INT_MAX) {
            // A capped response can still be HTTP 200. One extra byte distinguishes it from an exact fit.
            $request['limit_response_size'] = $max + 1;
        }
        $response = wp_safe_remote_get($url, $request);
        if (is_wp_error($response)) {
            return $response;
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            return new WP_Error('download_failed', sprintf('Media download returned HTTP %d.', $status));
        }

        clearstatcache(true, $temp);
        $size = @filesize($temp);
        if ($size === false || $size === 0) {
            return new WP_Error('download_failed', 'The downloaded file is empty or unreadable.');
        }
        if ($max > 0 && $size > $max) {
            return new WP_Error('file_too_large', sprintf('The download exceeds the limit of %d bytes.', $max));
        }
        $length = wp_remote_retrieve_header($response, 'content-length');
        if ($length !== '' && (!is_scalar($length) || !preg_match('/^\d+$/D', (string) $length) || (int) $length !== $size)) {
            return new WP_Error('download_failed', 'The downloaded size does not match Content-Length.');
        }
        // Keep the optional integrity check used by WordPress download_url().
        $md5 = wp_remote_retrieve_header($response, 'content-md5');
        if ($md5) {
            if (!is_string($md5)) {
                return new WP_Error('download_failed', 'Invalid Content-MD5 header.');
            }
            $verified = verify_file_md5($temp, $md5);
            if (is_wp_error($verified)) {
                return $verified;
            }
        }
        $file = ['name' => $name, 'tmp_name' => $temp];
        $id = media_handle_sideload($file, (int) ($args['attach_to'] ?? 0), $args['title'] ?? null);
        if (is_wp_error($id)) {
            return $id;
        }
    } finally {
        if (is_file($temp)) {
            @unlink($temp);
        }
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

function ai_bridge_plugin_update($args)
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

    $plugin = (string) $args['plugin'];
    if (!isset(get_plugins()[$plugin])) {
        return new WP_Error('not_found', 'No such plugin: ' . $plugin);
    }
    // Plugin_Upgrader deactivates active plugins outside WP-Cron; preserve active state across the upgrade.
    $was_active = is_plugin_active($plugin);
    $network_wide = is_multisite() && is_plugin_active_for_network($plugin);

    wp_update_plugins();
    $skin = new WP_Ajax_Upgrader_Skin();
    $upgrader = new Plugin_Upgrader($skin);
    $result = $upgrader->upgrade($plugin);
    if (is_wp_error($result)) {
        return $result;
    }
    if (is_wp_error($skin->result)) {
        return $skin->result;
    }
    if ($skin->get_errors()->has_errors()) {
        return new WP_Error('update_failed', implode(' ', $skin->get_error_messages()));
    }
    if ($result === false) {
        return new WP_Error('update_failed', 'Plugin update failed or no update is available.');
    }
    if ($was_active && !is_plugin_active($plugin)) {
        $reactivated = activate_plugin($plugin, '', $network_wide, true);
        if (is_wp_error($reactivated)) {
            return new WP_Error($reactivated->get_error_code(), 'Updated, but reactivation failed: ' . $reactivated->get_error_message());
        }
    }
    $data = get_plugins()[$plugin] ?? [];
    return ['plugin' => $plugin, 'version' => $data['Version'] ?? '', 'updated' => true, 'active' => is_plugin_active($plugin)];
}

function ai_bridge_plugin_delete($args)
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/plugin.php';

    $plugin = (string) $args['plugin'];
    if (!isset(get_plugins()[$plugin])) {
        return new WP_Error('not_found', 'No such plugin: ' . $plugin);
    }
    if ($plugin === plugin_basename(AI_BRIDGE_DIR . 'ai-bridge.php')) {
        return new WP_Error('refused', 'Deleting AI Bridge would end this connection. An administrator can do it in wp-admin.');
    }
    if (is_plugin_active($plugin)) {
        return new WP_Error('plugin_active', 'Deactivate the plugin with plugin_toggle before deleting it.');
    }
    $deleted = delete_plugins([$plugin]);
    if (is_wp_error($deleted)) {
        return $deleted;
    }
    if (!$deleted) {
        return new WP_Error('delete_failed', 'Could not delete the plugin.');
    }
    return ['plugin' => $plugin, 'deleted' => true];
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

function ai_bridge_rewrite_flush($args)
{
    $hard = !array_key_exists('hard', $args) || !empty($args['hard']);
    if ($hard) {
        // save_mod_rewrite_rules() lives in wp-admin/includes/misc.php and is not loaded during REST requests.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
    }
    flush_rewrite_rules($hard);
    return ['flushed' => true, 'hard' => $hard, 'permalinks' => get_option('permalink_structure')];
}

function ai_bridge_cron_list($args)
{
    $crons = function_exists('_get_cron_array') ? _get_cron_array() : [];
    if (!is_array($crons)) {
        $crons = [];
    }
    $hook_filter = (string) ($args['hook'] ?? '');
    $limit = max(1, min(500, (int) ($args['limit'] ?? 100)));
    $events = [];
    ksort($crons);
    foreach ($crons as $timestamp => $hooks) {
        if (!is_array($hooks)) {
            continue;
        }
        foreach ($hooks as $hook => $instances) {
            if ($hook_filter !== '' && stripos((string) $hook, $hook_filter) === false) {
                continue;
            }
            foreach ((array) $instances as $sig => $data) {
                $events[] = [
                    'hook' => (string) $hook,
                    'timestamp' => (int) $timestamp,
                    'next_run_utc' => gmdate('c', (int) $timestamp),
                    'schedule' => (string) ($data['schedule'] ?? ''),
                    'interval' => isset($data['interval']) ? (int) $data['interval'] : null,
                    'args_count' => is_array($data['args'] ?? null) ? count($data['args']) : 0,
                ];
                if (count($events) >= $limit) {
                    return ['events' => $events, 'truncated' => true];
                }
            }
        }
    }
    return ['events' => $events, 'truncated' => false];
}

function ai_bridge_transient_delete($args)
{
    global $wpdb;

    if (!empty($args['expired_only'])) {
        $now = time();
        $deleted = 0;
        $expired = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
            $wpdb->esc_like('_transient_timeout_') . '%',
            $now,
        )) ?: [];
        foreach ($expired as $timeout_key) {
            $name = substr($timeout_key, strlen('_transient_timeout_'));
            if (delete_transient($name)) {
                $deleted++;
            }
        }
        if (is_multisite() && !empty($wpdb->sitemeta)) {
            $site_expired = $wpdb->get_col($wpdb->prepare(
                "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s AND CAST(meta_value AS UNSIGNED) < %d",
                $wpdb->esc_like('_site_transient_timeout_') . '%',
                $now,
            )) ?: [];
            foreach ($site_expired as $timeout_key) {
                $name = substr($timeout_key, strlen('_site_transient_timeout_'));
                if (delete_site_transient($name)) {
                    $deleted++;
                }
            }
        }
        return ['expired_only' => true, 'deleted' => $deleted];
    }

    $name = (string) ($args['name'] ?? '');
    if ($name === '') {
        return new WP_Error('invalid_arguments', 'Provide name or set expired_only=true.');
    }
    $site = !empty($args['site']);
    $deleted = $site ? delete_site_transient($name) : delete_transient($name);
    return ['name' => $name, 'site' => $site, 'deleted' => (bool) $deleted];
}

function ai_bridge_comment_list($args)
{
    $query = [
        'number' => max(1, min(200, (int) ($args['limit'] ?? 30))),
        'offset' => max(0, (int) ($args['offset'] ?? 0)),
        'status' => (string) ($args['status'] ?? 'all'),
        'orderby' => 'comment_date_gmt',
        'order' => 'DESC',
    ];
    if (!empty($args['post_id'])) {
        $query['post_id'] = (int) $args['post_id'];
    }
    if (!empty($args['search'])) {
        $query['search'] = (string) $args['search'];
    }
    $comments = get_comments($query);
    $total = (int) get_comments(array_merge($query, ['count' => true, 'number' => 0, 'offset' => 0]));
    $items = array_map(static function ($comment) {
        return [
            'id' => (int) $comment->comment_ID,
            'post_id' => (int) $comment->comment_post_ID,
            'author' => (string) $comment->comment_author,
            'author_email' => (string) $comment->comment_author_email,
            'date_gmt' => (string) $comment->comment_date_gmt,
            'status' => wp_get_comment_status($comment->comment_ID),
            'content' => (string) $comment->comment_content,
            'parent' => (int) $comment->comment_parent,
        ];
    }, is_array($comments) ? $comments : []);
    return ['total' => $total, 'comments' => $items];
}

function ai_bridge_comment_update($args)
{
    $id = (int) $args['id'];
    $comment = get_comment($id);
    if (!$comment) {
        return new WP_Error('not_found', 'No comment with this id.');
    }
    if (!isset($args['status']) && !array_key_exists('content', $args)) {
        return new WP_Error('invalid_arguments', 'Provide status and/or content to update.');
    }
    if (array_key_exists('content', $args)) {
        $updated = wp_update_comment(wp_slash([
            'comment_ID' => $id,
            'comment_content' => (string) $args['content'],
        ]), true);
        if (is_wp_error($updated)) {
            return $updated;
        }
    }
    if (isset($args['status'])) {
        $status = (string) $args['status'];
        if ($status === 'untrash') {
            $ok = wp_untrash_comment($id);
        } elseif ($status === 'trash') {
            $ok = wp_trash_comment($id);
        } elseif ($status === 'spam') {
            $ok = wp_spam_comment($id);
        } else {
            $ok = wp_set_comment_status($id, $status, true);
        }
        if (is_wp_error($ok)) {
            return $ok;
        }
        if (!$ok) {
            return new WP_Error('update_failed', 'Could not update comment status.');
        }
    }
    $fresh = get_comment($id);
    return [
        'id' => $id,
        'post_id' => (int) $fresh->comment_post_ID,
        'status' => wp_get_comment_status($id),
        'content' => (string) $fresh->comment_content,
    ];
}
