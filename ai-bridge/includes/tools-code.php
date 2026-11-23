<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('ai_bridge_register_tools', 'ai_bridge_register_code_tools');

function ai_bridge_register_code_tools()
{
    AI_Bridge_Tools::add('runtime_info', 'full', 'Inspect PHP process restrictions and WP-CLI availability without modifying the site. Reports the actual startup error when WP-CLI cannot run.', [], [], 'ai_bridge_runtime_info', false, true);
    AI_Bridge_Tools::add('elementor_flush_css', 'full', 'Clear Elementor generated CSS and regenerate CSS for selected Elementor documents using the native API. Does not require WP-CLI. Omit post_ids to only clear the generated CSS cache.', [
        'post_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'maxItems' => 100],
    ], [], 'ai_bridge_elementor_flush_css');
    AI_Bridge_Tools::add('php_execute', 'full', 'Run PHP inside WordPress with every API and plugin loaded. No <?php tag. Use "return $value;" to get data back; echo output is captured. Never call exit or die. A fatal error ends the request and the caller only sees an HTTP 500.', [
        'code' => ['type' => 'string', 'minLength' => 1],
        'time_limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 300, 'description' => 'Seconds. Default 60.'],
    ], ['code'], 'ai_bridge_php_execute', true);

    AI_Bridge_Tools::add('wp_cli', 'full', 'Run a WP-CLI command if the server has WP-CLI and allows proc_open. Pass arguments as a list without the leading "wp", for example ["search-replace","old.test","new.test","--dry-run"].', [
        'args' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
        'timeout' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 600, 'description' => 'Seconds. Default 120.'],
    ], ['args'], 'ai_bridge_wp_cli', true);
}

function ai_bridge_php_execute($args)
{
    $errors = [];
    $time_limit = (int) ($args['time_limit'] ?? 60);
    if (function_exists('set_time_limit')) {
        @set_time_limit($time_limit);
    }

    set_error_handler(static function ($number, $message, $file, $line) use (&$errors) {
        $errors[] = ['level' => $number, 'message' => $message, 'file' => $file, 'line' => $line];
        return true;
    });

    $buffer_level = ob_get_level();
    ob_start();

    $value = null;
    $failure = null;
    try {
        $value = eval((string) $args['code']);
    } catch (Throwable $e) {
        $failure = ['class' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()];
    }

    // The evaluated code may have left buffers of its own open.
    $output = '';
    while (ob_get_level() > $buffer_level) {
        $output = ob_get_clean() . $output;
    }
    restore_error_handler();

    $utf8_cut = static function ($text, $bytes) {
        return function_exists('mb_strcut') ? mb_strcut($text, 0, $bytes, 'UTF-8') : substr($text, 0, $bytes);
    };
    $encoded_return = $value !== null ? wp_json_encode($value) : null;
    if ($value !== null && $encoded_return === false) {
        $value = print_r($value, true);
        $encoded_return = wp_json_encode($value);
    }
    if (is_string($encoded_return) && strlen($encoded_return) > MB_IN_BYTES) {
        $value = $utf8_cut(is_string($value) ? $value : $encoded_return, MB_IN_BYTES) . '... [truncated]';
    }

    return [
        'success' => $failure === null,
        'return' => $value,
        'output' => strlen($output) > MB_IN_BYTES ? $utf8_cut($output, MB_IN_BYTES) . '... [truncated]' : $output,
        'errors' => $errors,
        'exception' => $failure,
    ];
}

function ai_bridge_wp_cli($args)
{
    if (!function_exists('proc_open') || in_array('proc_open', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
        return new WP_Error('wp_cli_unavailable', 'proc_open is disabled on this server. Use php_execute instead.');
    }

    $binary = defined('AI_BRIDGE_WP_CLI_PATH') ? AI_BRIDGE_WP_CLI_PATH : 'wp';
    // An argument list goes straight to the program, so nothing here passes through a shell.
    $command = array_merge([$binary], array_map('strval', $args['args']), ['--path=' . ABSPATH, '--no-color']);
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $command[] = '--allow-root';
    }

    $pipes = [];
    $startup_error = '';
    set_error_handler(static function ($number, $message) use (&$startup_error) {
        $startup_error = $message;
        return true;
    });
    try {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ABSPATH);
    } catch (Throwable $e) {
        $process = false;
        $startup_error = $e->getMessage();
    } finally {
        restore_error_handler();
    }
    if (!is_resource($process)) {
        return new WP_Error('wp_cli_unavailable', 'Could not start WP-CLI (' . $binary . '). ' . ($startup_error ?: 'No process was created.') . ' Check installation, executable permissions and hosting restrictions. Define AI_BRIDGE_WP_CLI_PATH for an executable outside PATH. Use runtime_info for diagnostics; Elementor CSS can use elementor_flush_css instead.');
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $stdout_truncated = false;
    $stderr_truncated = false;
    $max_stream = MB_IN_BYTES;
    $append_capped = static function (&$buffer, $chunk, &$truncated) use ($max_stream) {
        if ($chunk === '' || $truncated) {
            return;
        }
        $remaining = $max_stream - strlen($buffer);
        if (strlen($chunk) > $remaining) {
            $take = max(0, $remaining);
            $cut = $take > 0 ? (function_exists('mb_strcut') ? mb_strcut($chunk, 0, $take, 'UTF-8') : substr($chunk, 0, $take)) : '';
            $buffer .= $cut . '... [truncated]';
            $truncated = true;
        } else {
            $buffer .= $chunk;
        }
    };
    $exit_code = null;
    $timed_out = false;
    $deadline = time() + (int) ($args['timeout'] ?? 120);
    if (function_exists('set_time_limit')) {
        @set_time_limit((int) ($args['timeout'] ?? 120) + 10);
    }

    while (true) {
        $append_capped($stdout, (string) stream_get_contents($pipes[1]), $stdout_truncated);
        $append_capped($stderr, (string) stream_get_contents($pipes[2]), $stderr_truncated);

        $status = proc_get_status($process);
        if (!$status['running']) {
            $exit_code = $status['exitcode'];
            break;
        }
        if (time() > $deadline) {
            $timed_out = true;
            proc_terminate($process);
            break;
        }
        usleep(50000);
    }

    $append_capped($stdout, (string) stream_get_contents($pipes[1]), $stdout_truncated);
    $append_capped($stderr, (string) stream_get_contents($pipes[2]), $stderr_truncated);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    return ['exit_code' => $exit_code, 'timed_out' => $timed_out, 'stdout' => $stdout, 'stderr' => $stderr];
}

/** Full-scope diagnostics: do not expose hosting details to restricted tokens. */
function ai_bridge_runtime_info()
{
    $probe = ai_bridge_wp_cli(['args' => ['--info'], 'timeout' => 5]);
    return [
        'php_sapi' => PHP_SAPI,
        'proc_open' => function_exists('proc_open'),
        'open_basedir' => (string) ini_get('open_basedir'),
        'disabled_functions' => (string) ini_get('disable_functions'),
        'wp_cli_command' => defined('AI_BRIDGE_WP_CLI_PATH') ? AI_BRIDGE_WP_CLI_PATH : 'wp',
        'wp_cli_available' => !is_wp_error($probe) && !$probe['timed_out'] && $probe['exit_code'] === 0,
        'wp_cli' => is_wp_error($probe) ? ['error' => $probe->get_error_message()] : $probe,
        'elementor_available' => class_exists('\\Elementor\\Plugin'),
    ];
}

function ai_bridge_elementor_flush_css($args)
{
    if (!class_exists('\\Elementor\\Plugin') || !class_exists('\\Elementor\\Core\\Files\\CSS\\Post')) {
        return new WP_Error('elementor_unavailable', 'Elementor is not active or its CSS API is unavailable.');
    }
    $ids = array_values(array_unique(array_map('intval', $args['post_ids'] ?? [])));
    // Validate the complete request before invalidating any generated files.
    foreach ($ids as $id) {
        if (!get_post($id) || get_post_meta($id, '_elementor_edit_mode', true) !== 'builder') {
            return new WP_Error('invalid_elementor_document', 'Not an Elementor document: ' . $id);
        }
    }
    \Elementor\Plugin::$instance->files_manager->clear_cache();
    foreach ($ids as $id) {
        \Elementor\Core\Files\CSS\Post::create($id)->update();
    }
    return ['success' => true, 'cache_cleared' => true, 'regenerated' => $ids];
}
