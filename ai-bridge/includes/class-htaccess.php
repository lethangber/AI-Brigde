<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Changes .htaccess and undoes the change if the site stops answering.
 *
 * A bad rule takes down every request, MCP included, so the agent could not repair it afterwards.
 * Apache reads the file on each request, so PHP can test a change while it is still running.
 */
class AI_Bridge_Htaccess
{
    const WORDPRESS_BLOCK = 'WordPress';

    public static function default_path()
    {
        if (!function_exists('get_home_path')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $home = realpath(get_home_path());
        return $home === false ? '' : rtrim(wp_normalize_path($home), '/') . '/.htaccess';
    }

    public static function is_htaccess($path)
    {
        return strtolower(basename($path)) === '.htaccess';
    }

    public static function server_reads_it()
    {
        // WordPress sets this for Apache and LiteSpeed. Probing on anything else would test nothing.
        return !empty($GLOBALS['is_apache']);
    }

    public static function block_names($content)
    {
        preg_match_all('/^# BEGIN (.+?)[ \t]*\r?$/m', $content, $found);
        return $found[1];
    }

    /**
     * @return string|null Why Apache would refuse this content, if a static check can tell.
     */
    public static function syntax_error($content)
    {
        if (strpos($content, "\0") !== false) {
            return 'The content has a NUL byte.';
        }

        $open = [];
        foreach (preg_split('/\R/', $content) as $index => $line) {
            if (!preg_match('~^\s*<(/?)([A-Za-z][\w-]*)~', $line, $tag)) {
                continue;
            }
            $name = strtolower($tag[2]);
            if ($tag[1] === '') {
                $open[] = [$name, $index + 1];
            } elseif (!$open || array_pop($open)[0] !== $name) {
                return sprintf('Line %d closes <%s>, which is not the open section.', $index + 1, $tag[2]);
            }
        }
        if ($open) {
            $last = end($open);
            return sprintf('The <%s> section on line %d is never closed.', $last[0], $last[1]);
        }
        return null;
    }

    /**
     * Sets, replaces or removes (empty rules) a marked block. A new block goes above WordPress's,
     * because the rewrite rules there end with [L] and later rules would never run.
     *
     * @return string|WP_Error The whole new file.
     */
    public static function splice_block($content, $name, $rules)
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 _-]{0,63}$/', $name)) {
            return new WP_Error('invalid_block', 'block may use letters, digits, spaces, _ and -, up to 64 characters.');
        }
        if (strcasecmp($name, self::WORDPRESS_BLOCK) === 0) {
            return new WP_Error('reserved_block', 'WordPress rewrites this block itself. Change it through the permalink settings.');
        }

        $quoted = preg_quote($name, '/');
        if (preg_match('/^# (BEGIN|END) ' . $quoted . '[ \t]*\r?$/m', $rules)) {
            return new WP_Error('invalid_rules', 'rules cannot contain the markers of their own block.');
        }

        $rules = trim($rules);
        $block = $rules === '' ? '' : "# BEGIN {$name}\n{$rules}\n# END {$name}\n";

        $begins = preg_match_all('/^# BEGIN ' . $quoted . '[ \t]*\r?$/m', $content);
        $ends = preg_match_all('/^# END ' . $quoted . '[ \t]*\r?$/m', $content);
        if ($begins !== $ends || $begins > 1) {
            return new WP_Error('broken_block', sprintf('Found %d BEGIN and %d END markers for "%s". Fix them with the content argument.', $begins, $ends, $name));
        }

        if ($begins === 1) {
            $pattern = '/^# BEGIN ' . $quoted . '[ \t]*\r?$.*?^# END ' . $quoted . '[ \t]*(?:\r?\n|\r|\z)/ms';
            return preg_replace_callback($pattern, static function () use ($block) {
                return $block;
            }, $content, 1);
        }
        if ($block === '') {
            return $content;
        }

        if (preg_match('/^# BEGIN ' . self::WORDPRESS_BLOCK . '[ \t]*\r?$/m', $content, $wordpress, PREG_OFFSET_CAPTURE)) {
            $at = $wordpress[0][1];
            return substr($content, 0, $at) . $block . "\n" . substr($content, $at);
        }
        if ($content !== '' && substr($content, -1) !== "\n") {
            $content .= "\n";
        }
        return $content . $block;
    }

    /**
     * Writes the file, then undoes the write if the home page or the MCP route got worse.
     *
     * @return array|WP_Error
     */
    public static function apply($path, $content)
    {
        $error = self::syntax_error($content);
        if ($error) {
            return new WP_Error('htaccess_syntax_error', $error . ' The file was not changed.');
        }

        $original = is_file($path) ? file_get_contents($path) : null;
        if ($original === false) {
            return new WP_Error('read_failed', 'Could not read: ' . $path);
        }

        $reads = self::server_reads_it();
        $before = $reads ? self::probe() : [];

        $backup = AI_Bridge_Backup::save($path);
        if (is_wp_error($backup)) {
            return $backup;
        }
        require_once __DIR__ . '/file-io.php';
        $written = ai_bridge_atomic_write($path, $content);
        if (is_wp_error($written)) {
            return $written;
        }

        $result = ['path' => $path, 'bytes' => strlen($content), 'backup_id' => $backup];
        if (!$reads) {
            $result['verified'] = false;
            $result['warning'] = 'This server does not read .htaccess, so the rules have no effect here. Nginx and similar servers need the rules in their own configuration.';
            return $result;
        }

        $after = self::probe();
        $broken = self::regressions($before, $after);
        if ($broken) {
            $undone = $original === null ? @unlink($path) : ai_bridge_atomic_write($path, $original);
            if ($undone !== true) {
                return new WP_Error('htaccess_rollback_failed', sprintf('The change broke %s and could not be undone. Restore backup %s by FTP or the hosting file manager.', implode(', ', $broken), (string) $backup));
            }
            return new WP_Error('htaccess_rolled_back', sprintf('The change broke %s, so the previous file was put back. Status before: %s. After: %s.', implode(', ', $broken), wp_json_encode($before), wp_json_encode($after)));
        }

        $result['verified'] = $before['home'] > 0 && $after['home'] > 0;
        $result['status'] = $after;
        if (!$result['verified']) {
            $result['warning'] = 'The site could not call itself, so this change was not tested. Check the site now.';
        }
        return $result;
    }

    /**
     * @return string[] Names of the checks that got worse. A check that was already failing cannot get worse.
     */
    public static function regressions($before, $after)
    {
        $broken = [];
        if ($before['home'] > 0 && $before['home'] < 400 && ($after['home'] === 0 || $after['home'] >= 400)) {
            $broken[] = 'the home page';
        }
        if ($before['mcp'] > 0 && $before['mcp'] < 500 && $after['mcp'] !== $before['mcp']) {
            $broken[] = 'the MCP route';
        }
        return $broken;
    }

    /**
     * @return array HTTP status per check; 0 means no answer, which includes a redirect loop.
     */
    public static function probe()
    {
        $marker = bin2hex(random_bytes(4));
        $mcp_headers = ['Cache-Control' => 'no-cache'];
        if (class_exists('AI_Bridge_Auth') && method_exists('AI_Bridge_Auth', 'issue_probe_token')) {
            $mcp_headers['X-AI-Bridge-Probe'] = AI_Bridge_Auth::issue_probe_token();
        }
        return [
            'home' => self::status(add_query_arg('aib-probe', $marker, home_url('/'))),
            'mcp' => self::status(add_query_arg('aib-probe', $marker, AI_Bridge_Server::url()), $mcp_headers),
        ];
    }

    private static function status($url, array $headers = ['Cache-Control' => 'no-cache'])
    {
        // Self-signed certificates are common here, and only the status code is used.
        $response = wp_remote_get($url, [
            'timeout' => 8,
            'sslverify' => false,
            'limit_response_size' => 1024,
            'headers' => $headers,
        ]);
        return is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    }
}
