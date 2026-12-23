<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Updates through WordPress's own updater, using the latest GitHub release of this plugin.
 *
 * Whoever can publish a release on the repository can run code on every site with auto-updates on,
 * so packages are only accepted from that repository's release downloads.
 */
class AI_Bridge_Updater
{
    const REPOSITORY = 'lethangber/AI-Brigde';
    const RELEASE_PREFIX = 'https://github.com/' . self::REPOSITORY . '/releases/download/';
    const ASSET = 'ai-bridge.zip';
    const CHECKSUM_ASSET = 'ai-bridge.zip.sha256';
    const REQUIRES_WP = '5.7';
    const REQUIRES_PHP = '7.4';
    const TESTED_WP = '6.9';
    const CACHE_KEY = 'ai_bridge_latest_release_v2';
    const CACHE_TTL = 6 * HOUR_IN_SECONDS;
    const FAILURE_TTL = HOUR_IN_SECONDS;

    public static function init()
    {
        add_filter('pre_set_site_transient_update_plugins', [self::class, 'inject_update']);
        add_filter('plugins_api', [self::class, 'plugin_information'], 10, 3);
        add_filter('upgrader_pre_download', [self::class, 'verify_download'], PHP_INT_MAX, 4);
        add_action('upgrader_process_complete', [self::class, 'clear_cache']);
    }

    public static function basename()
    {
        return plugin_basename(AI_BRIDGE_DIR . 'ai-bridge.php');
    }

    public static function clear_cache()
    {
        delete_site_transient(self::CACHE_KEY);
    }

    /**
     * @return array|null Version, package URL, page URL and notes of the latest usable release.
     */
    public static function latest()
    {
        $cached = get_site_transient(self::CACHE_KEY);
        if (is_array($cached)) {
            $release = $cached['release'] ?? null;
            return self::valid_release($release) ? $release : null;
        }

        $release = self::fetch();
        set_site_transient(self::CACHE_KEY, ['release' => $release], $release ? self::CACHE_TTL : self::FAILURE_TTL);
        return $release;
    }

    private static function valid_release($release)
    {
        if (!is_array($release) || !is_string($release['tag'] ?? null)
            || !preg_match('/\A[vV]?(\d+\.\d+\.\d+)\z/', $release['tag'], $match)) {
            return false;
        }
        $base = self::RELEASE_PREFIX . $release['tag'] . '/';
        return ($release['version'] ?? null) === $match[1]
            && ($release['package'] ?? null) === $base . self::ASSET
            && ($release['checksum_url'] ?? null) === $base . self::CHECKSUM_ASSET
            && is_string($release['url'] ?? null) && is_string($release['notes'] ?? null);
    }

    private static function fetch()
    {
        $response = wp_remote_get('https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest', [
            'timeout' => 10,
            'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'AI-Bridge/' . AI_BRIDGE_VERSION],
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !is_string($body['tag_name'] ?? null) || !is_array($body['assets'] ?? null)) {
            return null;
        }

        $release = [
            'tag' => $body['tag_name'],
            'version' => ltrim($body['tag_name'], 'vV'),
            'url' => 'https://github.com/' . self::REPOSITORY . '/releases/tag/' . $body['tag_name'],
            'notes' => is_string($body['body'] ?? null) ? $body['body'] : '',
        ];
        foreach ($body['assets'] as $asset) {
            if (($asset['name'] ?? '') === self::ASSET) {
                $release['package'] = $asset['browser_download_url'] ?? null;
            } elseif (($asset['name'] ?? '') === self::CHECKSUM_ASSET) {
                $release['checksum_url'] = $asset['browser_download_url'] ?? null;
            }
        }
        return self::valid_release($release) ? $release : null;
    }

    /**
     * Verify our release even if another upgrader filter has already downloaded the ZIP.
     */
    public static function verify_download($reply, $package, $upgrader, $hook_extra = [])
    {
        if (is_wp_error($reply) || ($hook_extra['type'] ?? 'plugin') !== 'plugin') {
            return $reply;
        }
        if (isset($hook_extra['plugin'])) {
            if ($hook_extra['plugin'] !== self::basename()) {
                return $reply;
            }
        } elseif (!is_string($package) || strpos($package, self::RELEASE_PREFIX) !== 0
            || basename((string) wp_parse_url($package, PHP_URL_PATH)) !== self::ASSET) {
            return $reply;
        }
        $release = self::latest();
        if (!$release || $release['package'] !== $package) {
            return new WP_Error('checksum_unavailable', 'No matching verified release metadata for this AI Bridge package. Check for updates again.');
        }

        $checksum_response = wp_remote_get($release['checksum_url'], [
            'timeout' => 15,
            'limit_response_size' => 1024,
            'headers' => ['User-Agent' => 'AI-Bridge/' . AI_BRIDGE_VERSION],
        ]);
        if (is_wp_error($checksum_response) || wp_remote_retrieve_response_code($checksum_response) !== 200) {
            return new WP_Error('checksum_fetch_failed', 'Could not download the SHA-256 checksum for AI Bridge.');
        }
        $pattern = '/\A([a-fA-F0-9]{64})(?:[ \t]{1,2}\*?' . preg_quote(self::ASSET, '/') . ')?(?:\r?\n)?\z/';
        if (!preg_match($pattern, (string) wp_remote_retrieve_body($checksum_response), $match)) {
            return new WP_Error('checksum_invalid', 'The published SHA-256 checksum file is malformed.');
        }
        $expected = strtolower($match[1]);

        $tmp = $reply === false ? download_url($package, 300) : $reply;
        if (is_wp_error($tmp)) {
            return $tmp;
        }
        if (!is_string($tmp) || strpos($tmp, '://') !== false || !is_file($tmp) || !is_readable($tmp)) {
            return new WP_Error('package_unreadable', 'Could not read the downloaded AI Bridge package.');
        }
        if (!hash_equals($expected, (string) @hash_file('sha256', $tmp))) {
            if ($reply === false) {
                @unlink($tmp);
            }
            return new WP_Error('checksum_mismatch', 'AI Bridge package SHA-256 checksum verification failed.');
        }
        return $tmp;
    }

    public static function inject_update($transient)
    {
        if (!is_object($transient)) {
            $transient = new stdClass();
        }

        $release = self::latest();
        if (!$release) {
            unset($transient->response[self::basename()], $transient->no_update[self::basename()]);
            return $transient;
        }

        $item = (object) [
            'id' => 'github.com/' . self::REPOSITORY,
            'slug' => 'ai-bridge',
            'plugin' => self::basename(),
            'new_version' => $release['version'],
            'url' => $release['url'],
            'package' => $release['package'],
            'requires' => self::REQUIRES_WP,
            'requires_php' => self::REQUIRES_PHP,
            'tested' => self::TESTED_WP,
        ];
        // An entry in no_update is what makes WordPress offer the auto-update toggle for this plugin.
        if (version_compare($release['version'], AI_BRIDGE_VERSION, '>')) {
            $transient->response[self::basename()] = $item;
            if (isset($transient->no_update[self::basename()])) {
                unset($transient->no_update[self::basename()]);
            }
        } else {
            $transient->no_update[self::basename()] = $item;
            if (isset($transient->response[self::basename()])) {
                unset($transient->response[self::basename()]);
            }
        }
        return $transient;
    }

    public static function plugin_information($result, $action, $args)
    {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'ai-bridge') {
            return $result;
        }
        $release = self::latest();
        if (!$release) {
            return $result;
        }
        return (object) [
            'name' => 'AI Bridge',
            'slug' => 'ai-bridge',
            'version' => $release['version'],
            'requires' => self::REQUIRES_WP,
            'requires_php' => self::REQUIRES_PHP,
            'tested' => self::TESTED_WP,
            'homepage' => $release['url'],
            'download_link' => $release['package'],
            'sections' => ['changelog' => nl2br(esc_html($release['notes']))],
        ];
    }

    public static function auto_update_is_on()
    {
        return in_array(self::basename(), (array) get_site_option('auto_update_plugins', []), true);
    }

    /**
     * Uses WordPress's own setting, so the toggle on the Plugins screen stays in sync with this one.
     */
    public static function set_auto_update($on)
    {
        $plugins = array_diff((array) get_site_option('auto_update_plugins', []), [self::basename()]);
        if ($on) {
            $plugins[] = self::basename();
        }
        update_site_option('auto_update_plugins', array_values($plugins));
    }
}
