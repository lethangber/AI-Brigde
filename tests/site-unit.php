<?php
// Standalone regression checks for cache_clear and page_check.
define('ABSPATH', __DIR__ . '/');
define('MB_IN_BYTES', 1048576);
class WP_Error {
    public $code;
    private $message;
    public function __construct($code, $message = '') { $this->code = $code; $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
class WP_Http {
    public static function make_absolute_url($url, $base) {
        if (preg_match('#^https?://#', $url)) return $url;
        $p = parse_url($base);
        return $p['scheme'] . '://' . $p['host'] . ($url[0] === '/' ? $url : '/' . $url);
    }
}
class AI_Bridge_Auth {
    public static $scope = 'read';
    public static function has_scope($required) { return $required !== 'full' || self::$scope === 'full'; }
}
class AI_Bridge_Tools { public static function add(...$args) {} }
function add_action($hook, $callback) {}
function do_action($hook, ...$args) { $GLOBALS['actions'][] = [$hook, $args]; }
function apply_filters($hook, $value) { return $value; }
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function wp_json_encode($data) { return json_encode($data); }
function wp_cache_flush() { return true; }
function home_url($path = '') { return 'https://example.test' . $path; }
function site_url() { return 'https://example.test'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
// Scripted responses, keyed by URL.
function wp_remote_get($url, $args) {
    $GLOBALS['fetched'][] = [$url, $args['user-agent']];
    return $GLOBALS['pages'][$url] ?? new WP_Error('http', 'unreachable');
}
function wp_remote_retrieve_response_code($r) { return $r['status']; }
function wp_remote_retrieve_header($r, $name) { return $r['headers'][$name] ?? ''; }
function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
require dirname(__DIR__) . '/ai-bridge/includes/tools-site.php';
function check($condition, $label) {
    if (!$condition) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
    echo 'PASS: ' . $label . PHP_EOL;
}

// cache_clear
$GLOBALS['actions'] = [];
$result = ai_bridge_cache_clear([]);
check($result['purged'] === [] && isset($result['note']) && $result['object_cache'] === false, 'Without a cache plugin nothing is cleared and the result says why');

define('LSCWP_V', '7.0');
define('BREEZE_VERSION', '2.0');
$result = ai_bridge_cache_clear(['post_ids' => [5], 'object_cache' => true]);
check($result['purged'] === [['plugin' => 'LiteSpeed Cache', 'cleared' => 'targets'], ['plugin' => 'Breeze', 'cleared' => 'everything']], 'A plugin that can purge one post does only that; the others clear everything');
check($GLOBALS['actions'] === [['litespeed_purge_post', [5]], ['breeze_clear_all_cache', []]] && $result['object_cache'] === true, 'The purge hooks run with the post id, and the object cache is flushed on request');

$GLOBALS['actions'] = [];
ai_bridge_cache_clear(['urls' => ['https://example.test/a/']]);
check($GLOBALS['actions'][0] === ['litespeed_purge_url', ['https://example.test/a/']], 'URLs are purged one by one');

// page_check
$html = '<!doctype html><html><head><title> Xin chào  Đức </title>'
    . '<meta name="Description" content="Mô tả"><meta name="robots" content="index,follow">'
    . '<link rel="canonical" href="/b/"><link rel="alternate" hreflang="de" href="https://example.test/de/b/">'
    . '<meta property="og:title" content="OG"><script type="application/ld+json; charset=UTF-8">{"@graph":[{"@type":["Article","NewsArticle"]},{"@type":"BreadcrumbList"}]}</script>'
    . '</head><body><h1>Tiêu đề</h1><img src="a.png"><img src="b.png" alt=""><a href="/x">x</a><a href="https://other.test/">o</a><a href="#top">t</a><a href="mailto:a@b.c">m</a></body></html>';
$GLOBALS['pages'] = [
    'https://example.test/a' => ['status' => 301, 'headers' => ['location' => '/b/']],
    'https://example.test/b/' => ['status' => 200, 'headers' => ['content-type' => 'text/html; charset=UTF-8', 'x-litespeed-cache' => 'hit'], 'body' => $html],
    'https://example.test/old' => ['status' => 302, 'headers' => ['location' => 'https://other.test/']],
    'https://example.test/noindex' => ['status' => 200, 'headers' => ['x-robots-tag' => 'noindex'], 'body' => '<title>n</title>'],
];
$GLOBALS['fetched'] = [];
$page = ai_bridge_page_check(['url' => '/a']);
check($page['status'] === 200 && $page['final_url'] === 'https://example.test/b/' && $page['redirects'] === [['url' => 'https://example.test/a', 'status' => 301, 'location' => 'https://example.test/b/']], 'Redirects are followed and recorded');
check($page['title'] === 'Xin chào Đức' && $page['description'] === 'Mô tả' && $page['h1'] === ['Tiêu đề'], 'UTF-8 title, description and H1 are read');
check($page['canonical'] === 'https://example.test/b/' && $page['canonical_is_self'] === true && $page['noindex'] === false, 'A relative canonical is resolved and matches the page');
check($page['hreflang'] === [['lang' => 'de', 'href' => 'https://example.test/de/b/']] && $page['open_graph'] === ['title' => 'OG'] && $page['json_ld_types'] === ['Article', 'NewsArticle', 'BreadcrumbList'], 'hreflang, Open Graph and multi-type JSON-LD types are read');
check($page['images_without_alt'] === 1 && $page['links'] === ['internal' => 1, 'external' => 1] && $page['headers']['x-litespeed-cache'] === 'hit', 'Images, links and cache headers are counted');
check(strpos($GLOBALS['fetched'][0][1], 'Chrome') !== false, 'A browser user agent is the default');

ai_bridge_page_check(['url' => 'https://example.test/noindex', 'user_agent' => 'googlebot']);
check(strpos(end($GLOBALS['fetched'])[1], 'Googlebot') !== false, 'googlebot picks Googlebot\'s agent');
check(ai_bridge_page_check(['url' => 'https://example.test/noindex'])['noindex'] === true, 'X-Robots-Tag noindex is reported');

check(ai_bridge_page_check(['url' => 'https://other.test/'])->code === 'foreign_host', 'Read cannot check another site');
$GLOBALS['fetched'] = [];
$away = ai_bridge_page_check(['url' => '/old']);
check($away['status'] === null && count($GLOBALS['fetched']) === 1 && $away['final_url'] === 'https://other.test/', 'Read stops at a redirect to another site without fetching it');
check(ai_bridge_page_check(['url' => 'www.example.test/x'])->code === 'invalid_url', 'A URL without a scheme is refused');
AI_Bridge_Auth::$scope = 'full';
check(ai_bridge_page_check(['url' => 'https://other.test/'])->code === 'fetch_failed', 'Full may check another site');
