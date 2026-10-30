<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('ai_bridge_register_tools', 'ai_bridge_register_code_tools');

function ai_bridge_register_code_tools()
{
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

    if ($value !== null && wp_json_encode($value) === false) {
        $value = print_r($value, true);
    }

    return [
        'success' => $failure === null,
        'return' => $value,
        'output' => strlen($output) > MB_IN_BYTES ? substr($output, 0, MB_IN_BYTES) . '... [truncated]' : $output,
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
    $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ABSPATH);
    if (!is_resource($process)) {
        return new WP_Error('wp_cli_unavailable', 'Could not start WP-CLI. Is it installed? Define AI_BRIDGE_WP_CLI_PATH if it is not on the PATH.');
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $exit_code = null;
    $timed_out = false;
    $deadline = time() + (int) ($args['timeout'] ?? 120);
    @set_time_limit((int) ($args['timeout'] ?? 120) + 10);

    while (true) {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);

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

    $stdout .= (string) stream_get_contents($pipes[1]);
    $stderr .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    return ['exit_code' => $exit_code, 'timed_out' => $timed_out, 'stdout' => $stdout, 'stderr' => $stderr];
}
