<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('ai_bridge_register_tools', 'ai_bridge_register_site_tools');

function ai_bridge_register_site_tools()
{
    AI_Bridge_Tools::add('cache_clear', 'content', 'Clear page caches after a change: WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, FlyingPress, SiteGround Optimizer, Breeze, Hummingbird, Nginx Helper, Autoptimize, Cache Enabler, Cloudflare, Kinsta Cache and WP Engine. With post_ids or urls, plugins that can purge single pages do only those; the others clear everything.', [
        'post_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'maxItems' => 100],
        'urls' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uri'], 'maxItems' => 100],
        'object_cache' => ['type' => 'boolean', 'description' => 'Also flush the object cache (Redis, Memcached). Default false.'],
    ], [], 'ai_bridge_cache_clear', false, false, true);

    AI_Bridge_Tools::add('page_check', 'read', 'Fetch a page the way a visitor or crawler does and report the status, redirects, cache headers and SEO tags: title, description, robots, canonical, H1, hreflang, Open Graph and JSON-LD types. Use it to verify a change. Read and content connections may only check this site.', [
        'url' => ['type' => 'string', 'minLength' => 1, 'description' => 'Full URL, or a path such as /about/.'],
        'user_agent' => ['type' => 'string', 'description' => 'Default: a desktop browser. "googlebot" uses Googlebot\'s smartphone agent.'],
    ], ['url'], 'ai_bridge_page_check', false, true, true, true);

    AI_Bridge_Tools::add('skill_get', 'read', 'Read an on-demand agent skill bundled with AI Bridge ("core", "design", or "gutenberg"). Omit name to list available skills. Call "design" before designing or restyling pages/landing pages, and "gutenberg" before authoring or editing serialized Gutenberg block markup or theme.json.', [
        'name' => ['type' => 'string', 'description' => 'Skill name: "core", "design", or "gutenberg". Omit or pass "list" to list available skills.'],
    ], [], 'ai_bridge_skill_get', false, true, true, false);
}

/**
 * @return array<string, array{detect: callable, all: callable, post?: callable, url?: callable}>
 */
function ai_bridge_cache_purgers()
{
    return [
        'WP Rocket' => [
            'detect' => static function () { return function_exists('rocket_clean_domain'); },
            'all' => static function () { rocket_clean_domain(); },
            'post' => static function ($id) { rocket_clean_post($id); },
            'url' => static function ($url) { rocket_clean_files([$url]); },
        ],
        'LiteSpeed Cache' => [
            'detect' => static function () { return defined('LSCWP_V'); },
            'all' => static function () { do_action('litespeed_purge_all'); },
            'post' => static function ($id) { do_action('litespeed_purge_post', $id); },
            'url' => static function ($url) { do_action('litespeed_purge_url', $url); },
        ],
        'W3 Total Cache' => [
            'detect' => static function () { return function_exists('w3tc_flush_all'); },
            'all' => static function () { w3tc_flush_all(); },
            'post' => static function ($id) { w3tc_flush_post($id); },
            'url' => static function ($url) { w3tc_flush_url($url); },
        ],
        'WP Super Cache' => [
            'detect' => static function () { return function_exists('wp_cache_clear_cache'); },
            'all' => static function () { wp_cache_clear_cache(); },
            'post' => static function ($id) { wpsc_delete_post_cache($id); },
        ],
        'WP Fastest Cache' => [
            'detect' => static function () { return isset($GLOBALS['wp_fastest_cache']) && method_exists($GLOBALS['wp_fastest_cache'], 'deleteCache'); },
            'all' => static function () { $GLOBALS['wp_fastest_cache']->deleteCache(true); },
        ],
        'FlyingPress' => [
            'detect' => static function () { return method_exists('FlyingPress\Purge', 'purge_everything'); },
            'all' => static function () { call_user_func(['FlyingPress\Purge', 'purge_everything']); },
        ],
        'SiteGround Optimizer' => [
            'detect' => static function () { return function_exists('sg_cachepress_purge_cache'); },
            'all' => static function () { sg_cachepress_purge_cache(); },
            'url' => static function ($url) { sg_cachepress_purge_cache($url); },
        ],
        'Breeze' => [
            'detect' => static function () { return defined('BREEZE_VERSION'); },
            'all' => static function () { do_action('breeze_clear_all_cache'); },
        ],
        'Hummingbird' => [
            'detect' => static function () { return defined('WPHB_VERSION'); },
            'all' => static function () { do_action('wphb_clear_page_cache'); },
            'post' => static function ($id) { do_action('wphb_clear_page_cache', $id); },
        ],
        'Nginx Helper' => [
            'detect' => static function () { return defined('NGINX_HELPER_BASENAME'); },
            'all' => static function () { do_action('rt_nginx_helper_purge_all'); },
        ],
        'Autoptimize' => [
            'detect' => static function () { return method_exists('autoptimizeCache', 'clearall'); },
            'all' => static function () { call_user_func(['autoptimizeCache', 'clearall']); },
        ],
        'Cache Enabler' => [
            'detect' => static function () { return class_exists('Cache_Enabler') && method_exists('Cache_Enabler', 'clear_complete_cache'); },
            'all' => static function () { do_action('cache_enabler_clear_complete_cache'); },
            'post' => static function ($id) { do_action('cache_enabler_clear_page_cache_by_post_id', $id); },
            'url' => static function ($url) { do_action('cache_enabler_clear_page_cache_by_url', $url); },
        ],
        'Cloudflare' => [
            'detect' => static function () { return class_exists('\\CF\\WordPress\\Hooks'); },
            'all' => static function () {
                $hooks = new \CF\WordPress\Hooks();
                if (method_exists($hooks, 'purgeCacheEverything')) {
                    $hooks->purgeCacheEverything();
                }
            },
            'post' => static function ($id) {
                $hooks = new \CF\WordPress\Hooks();
                if (method_exists($hooks, 'purgeCacheByRelevantURLs')) {
                    $hooks->purgeCacheByRelevantURLs($id);
                }
            },
        ],
        'Kinsta Cache' => [
            'detect' => static function () { return isset($GLOBALS['kinsta_cache']) && is_object($GLOBALS['kinsta_cache']) && isset($GLOBALS['kinsta_cache']->kinsta_cache_purge); },
            'all' => static function () { $GLOBALS['kinsta_cache']->kinsta_cache_purge->purge_complete_caches(); },
        ],
        'WP Engine' => [
            'detect' => static function () { return class_exists('WpeCommon') && (method_exists('WpeCommon', 'purge_varnish_cache') || method_exists('WpeCommon', 'purge_memcached')); },
            'all' => static function () {
                if (method_exists('WpeCommon', 'purge_memcached')) {
                    \WpeCommon::purge_memcached();
                }
                if (method_exists('WpeCommon', 'purge_varnish_cache')) {
                    \WpeCommon::purge_varnish_cache();
                }
            },
            'post' => static function ($id) {
                if (method_exists('WpeCommon', 'purge_varnish_cache')) {
                    \WpeCommon::purge_varnish_cache($id);
                }
            },
        ],
    ];
}

function ai_bridge_cache_clear($args)
{
    $post_ids = array_map('intval', $args['post_ids'] ?? []);
    $urls = array_map('strval', $args['urls'] ?? []);
    $targeted = $post_ids || $urls;

    $purged = [];
    foreach (apply_filters('ai_bridge_cache_purgers', ai_bridge_cache_purgers()) as $name => $purger) {
        if (!call_user_func($purger['detect'])) {
            continue;
        }
        // A plugin that cannot purge every requested target alone clears everything instead.
        $can_target = (!$post_ids || isset($purger['post'])) && (!$urls || isset($purger['url']));
        try {
            if ($targeted && $can_target) {
                foreach ($post_ids as $id) {
                    call_user_func($purger['post'], $id);
                }
                foreach ($urls as $url) {
                    call_user_func($purger['url'], $url);
                }
                $purged[] = ['plugin' => $name, 'cleared' => 'targets'];
            } else {
                call_user_func($purger['all']);
                $purged[] = ['plugin' => $name, 'cleared' => 'everything'];
            }
        } catch (Throwable $e) {
            $purged[] = ['plugin' => $name, 'cleared' => 'nothing', 'error' => $e->getMessage()];
        }
    }

    $result = ['purged' => $purged, 'object_cache' => false];
    if (!empty($args['object_cache'])) {
        $result['object_cache'] = wp_cache_flush();
    }
    if (!$purged) {
        $result['note'] = 'No supported cache plugin is active. A host or CDN cache (Cloudflare, Varnish) may still serve old pages.';
    }
    return $result;
}

/**
 * @return string[] Lowercase hosts this site answers on.
 */
function ai_bridge_own_hosts()
{
    $hosts = [];
    foreach ([home_url(), site_url()] as $url) {
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($host !== '') {
            $hosts[] = $host;
            $hosts[] = strpos($host, 'www.') === 0 ? substr($host, 4) : 'www.' . $host;
        }
    }
    return array_values(array_unique($hosts));
}

function ai_bridge_page_check($args)
{
    $url = trim((string) $args['url']);
    if ($url !== '' && $url[0] === '/') {
        $url = home_url($url);
    }
    if (!preg_match('#^https?://#i', $url)) {
        return new WP_Error('invalid_url', 'url must be an http(s) URL or a path that starts with /.');
    }

    $agent = (string) ($args['user_agent'] ?? '');
    if ($agent === '' || strtolower($agent) === 'browser') {
        $agent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';
    } elseif (strtolower($agent) === 'googlebot') {
        $agent = 'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
    }

    // Read and content connections must not turn the server into a probe of other hosts.
    $own_only = !AI_Bridge_Auth::has_scope('full');
    $own_hosts = ai_bridge_own_hosts();
    $redirects = [];
    $started = microtime(true);

    for ($hop = 0; $hop <= 5; $hop++) {
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($own_only && !in_array($host, $own_hosts, true)) {
            if ($hop === 0) {
                return new WP_Error('foreign_host', 'This connection may only check pages on ' . implode(', ', $own_hosts) . '. Full access can check any URL.');
            }
            return ['url' => $args['url'], 'final_url' => $url, 'status' => null, 'redirects' => $redirects, 'note' => 'The page redirects to another site, which this connection may not fetch.'];
        }

        $is_local_host = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || (bool) preg_match('/\.(localhost|test|local)$/', $host);
        $response = wp_remote_get($url, [
            'timeout' => 20,
            'redirection' => 0,
            'sslverify' => !$is_local_host,
            'user-agent' => $agent,
            'limit_response_size' => 3 * MB_IN_BYTES,
            'headers' => ['Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8'],
        ]);
        if (is_wp_error($response)) {
            return new WP_Error('fetch_failed', 'Could not fetch ' . $url . ': ' . $response->get_error_message());
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $location = (string) wp_remote_retrieve_header($response, 'location');
        if ($status >= 300 && $status < 400 && $location !== '') {
            $next = WP_Http::make_absolute_url($location, $url);
            if (!preg_match('#^https?://#i', $next)) {
                return new WP_Error('invalid_redirect', 'Redirect target uses a disallowed scheme: ' . $next);
            }
            $redirects[] = ['url' => $url, 'status' => $status, 'location' => $next];
            $url = $next;
            continue;
        }

        $headers = [];
        foreach (['content-type', 'content-encoding', 'x-robots-tag', 'x-redirect-by', 'vary', 'cache-control', 'age', 'x-cache', 'cf-cache-status', 'x-litespeed-cache', 'x-cache-status', 'server', 'link'] as $name) {
            $value = wp_remote_retrieve_header($response, $name);
            if ($value !== '' && $value !== []) {
                $headers[$name] = is_array($value) ? implode(', ', $value) : $value;
            }
        }

        $result = [
            'url' => $args['url'],
            'final_url' => $url,
            'status' => $status,
            'redirects' => $redirects,
            'time_ms' => (int) round((microtime(true) - $started) * 1000),
            'headers' => $headers,
        ];
        if (stripos((string) ($headers['content-type'] ?? 'text/html'), 'html') !== false) {
            $result += ai_bridge_page_facts((string) wp_remote_retrieve_body($response), $url);
            $robots = strtolower(($result['robots'] ?? '') . ' ' . ($headers['x-robots-tag'] ?? ''));
            $result['noindex'] = strpos($robots, 'noindex') !== false;
            $result['canonical_is_self'] = $result['canonical'] === null ? null : rtrim($result['canonical'], '/') === rtrim($url, '/');
        }
        return $result;
    }

    return new WP_Error('too_many_redirects', 'More than 5 redirects: ' . wp_json_encode($redirects));
}

/**
 * The SEO-relevant facts of an HTML page.
 */
function ai_bridge_page_facts($html, $base_url)
{
    $facts = [
        'title' => null, 'description' => null, 'robots' => null, 'canonical' => null,
        'h1' => [], 'hreflang' => [], 'open_graph' => [], 'json_ld_types' => [],
        'images_total' => 0, 'images_without_alt' => 0, 'images_empty_alt' => 0, 'links' => ['internal' => 0, 'external' => 0],
    ];
    if (trim($html) === '' || !class_exists('DOMDocument')) {
        return $facts;
    }

    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    // The XML declaration makes libxml read the page as UTF-8 instead of Latin-1.
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($dom);
    $text = static function ($node) {
        return $node ? trim(preg_replace('/\s+/u', ' ', $node->textContent)) : null;
    };
    $attr = static function ($query, $name) use ($xpath) {
        $node = $xpath->query($query)->item(0);
        return $node ? trim($node->getAttribute($name)) : null;
    };
    $lower = 'translate(%s,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")';

    $facts['title'] = $text($xpath->query('//title')->item(0));
    $facts['description'] = $attr('//meta[' . sprintf($lower, '@name') . '="description"]', 'content');
    $facts['robots'] = $attr('//meta[' . sprintf($lower, '@name') . '="robots"]', 'content');
    $canonical = $attr('//link[' . sprintf($lower, '@rel') . '="canonical"]', 'href');
    $facts['canonical'] = ($canonical === null || $canonical === '') ? null : WP_Http::make_absolute_url($canonical, $base_url);

    foreach ($xpath->query('//h1') as $h1) {
        if (count($facts['h1']) < 5) {
            $h1_text = (string) $text($h1);
            $facts['h1'][] = function_exists('mb_substr') ? mb_substr($h1_text, 0, 200) : substr($h1_text, 0, 200);
        }
    }
    foreach ($xpath->query('//link[' . sprintf($lower, '@rel') . '="alternate"][@hreflang]') as $link) {
        $facts['hreflang'][] = ['lang' => $link->getAttribute('hreflang'), 'href' => $link->getAttribute('href')];
    }
    foreach ($xpath->query('//meta[starts-with(@property,"og:")]') as $meta) {
        $key = substr($meta->getAttribute('property'), 3);
        if (in_array($key, ['title', 'description', 'image', 'type', 'url'], true)) {
            $facts['open_graph'][$key] = $meta->getAttribute('content');
        }
    }

    $types = [];
    $collect_types = static function ($node) use (&$collect_types, &$types) {
        if (!is_array($node)) {
            return;
        }
        if (array_key_exists('@type', $node)) {
            foreach ((array) $node['@type'] as $type) {
                if (is_string($type) && $type !== '') {
                    $types[] = $type;
                }
            }
        }
        foreach ($node as $key => $child) {
            if ($key !== '@type' && is_array($child)) {
                $collect_types($child);
            }
        }
    };
    foreach ($xpath->query('//script[contains(' . sprintf($lower, '@type') . ',"application/ld+json")]') as $script) {
        $data = json_decode($script->textContent, true);
        if (is_array($data)) {
            $collect_types($data);
        }
    }
    $facts['json_ld_types'] = array_values(array_unique($types));

    foreach ($xpath->query('//img') as $img) {
        $facts['images_total']++;
        if (!$img->hasAttribute('alt')) {
            $facts['images_without_alt']++;
        } elseif (trim($img->getAttribute('alt')) === '') {
            $facts['images_empty_alt']++;
        }
    }
    $base_host = strtolower((string) wp_parse_url($base_url, PHP_URL_HOST));
    foreach ($xpath->query('//a[@href]') as $a) {
        $href = trim($a->getAttribute('href'));
        if ($href === '' || $href[0] === '#' || preg_match('/^(mailto|tel|javascript):/i', $href)) {
            continue;
        }
        $host = strtolower((string) wp_parse_url(WP_Http::make_absolute_url($href, $base_url), PHP_URL_HOST));
        $facts['links'][$host === $base_host ? 'internal' : 'external']++;
    }
    return $facts;
}

/**
 * Built-in on-demand agent skills shipped under skill/.
 *
 * @return array<string, array{title: string, description: string, path: string}>
 */
function ai_bridge_skill_registry()
{
    $dir = defined('AI_BRIDGE_DIR') ? AI_BRIDGE_DIR . 'skill/' : dirname(__DIR__) . '/skill/';
    $skills = [
        'core' => [
            'title' => 'AI Bridge Core Workflow',
            'description' => 'Live WordPress MCP workflow, safety rules, backups and verification.',
            'path' => $dir . 'SKILL.md',
        ],
        'design' => [
            'title' => 'WordPress Web Design & Anti-AI-Slop',
            'description' => 'Art direction, brand alignment, responsive craft and anti-AI-slop rules for designing or restyling WordPress pages.',
            'path' => $dir . 'design.md',
        ],
        'gutenberg' => [
            'title' => 'WordPress Gutenberg & theme.json',
            'description' => 'Valid serialized block markup, theme.json presets and Block Recovery prevention.',
            'path' => $dir . 'gutenberg.md',
        ],
    ];

    $filtered = apply_filters('ai_bridge_skills', $skills);
    return is_array($filtered) ? $filtered : $skills;
}

/**
 * List or read an allowlisted built-in agent skill.
 */
function ai_bridge_skill_get(array $args)
{
    $skills = ai_bridge_skill_registry();
    $raw_name = $args['name'] ?? '';
    if ($raw_name !== '' && !is_string($raw_name)) {
        return new WP_Error('invalid_skill_name', 'Skill name must be a string.');
    }
    $name = strtolower(trim($raw_name));

    if ($name === '' || $name === 'list') {
        $list = [];
        foreach ($skills as $slug => $meta) {
            if (!is_string($slug) || !is_array($meta)) {
                continue;
            }
            $path = isset($meta['path']) && is_string($meta['path']) ? $meta['path'] : '';
            $bytes = ($path !== '' && is_file($path) && is_readable($path)) ? (int) filesize($path) : 0;
            $list[] = [
                'name' => $slug,
                'title' => isset($meta['title']) && is_string($meta['title']) ? $meta['title'] : $slug,
                'description' => isset($meta['description']) && is_string($meta['description']) ? $meta['description'] : '',
                'bytes' => $bytes,
            ];
        }
        return [
            'skills' => $list,
            'usage' => 'Call skill_get with name ("core", "design", or "gutenberg") to load full instructions.',
        ];
    }

    if (!isset($skills[$name]) || !is_array($skills[$name])) {
        return new WP_Error(
            'unknown_skill',
            sprintf('Unknown skill "%s". Available skills: %s.', $name, implode(', ', array_keys($skills)))
        );
    }

    $meta = $skills[$name];
    $path = isset($meta['path']) && is_string($meta['path']) ? $meta['path'] : '';
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        return new WP_Error('skill_unreadable', sprintf('Skill "%s" file is missing or unreadable.', $name));
    }

    $content = file_get_contents($path);
    if ($content === false) {
        return new WP_Error('skill_unreadable', sprintf('Could not read skill "%s".', $name));
    }

    return [
        'name' => $name,
        'title' => isset($meta['title']) && is_string($meta['title']) ? $meta['title'] : $name,
        'description' => isset($meta['description']) && is_string($meta['description']) ? $meta['description'] : '',
        'bytes' => strlen($content),
        'content' => $content,
    ];
}
