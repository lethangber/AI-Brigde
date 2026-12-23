<?php
// Standalone filesystem checks, including uninstall against a disposable custom directory.
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/aib-backup-' . bin2hex(random_bytes(6));
define('ABSPATH', $root . '/wp/');
define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
define('DAY_IN_SECONDS', 86400);
define('WP_UNINSTALL_PLUGIN', 'ai-bridge/ai-bridge.php');

class WP_Error {
    public $code;
    private $message;
    public function __construct($code, $message) { $this->code = $code; $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($item) { return $item instanceof WP_Error; }
function wp_normalize_path($path) { return str_replace('\\', '/', $path); }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0700, true); }
function apply_filters($hook, $value) { return $value; }
function get_option($key) { return false; }
function wp_generate_password($length, $special) { return str_repeat('x', $length); }
function add_option($key, $value, $unused, $autoload) { return false; }
function delete_option($key) {}
function wp_clear_scheduled_hook($hook) {}
function is_multisite() { return false; }
function wp_json_encode($value) {
    if (!empty($GLOBALS['fail_encode'])) {
        return false;
    }
    if (!empty($GLOBALS['truncate_source'])) {
        // Simulate the original changing between the size check and the copy.
        file_put_contents($value['path'], 'x');
    }
    return json_encode($value);
}
$wpdb = new class {
    public $prefix = 'fixture_';
    public function query($sql) {}
};

function check($ok, $description) {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $description);
    }
    echo 'PASS: ' . $description . PHP_EOL;
}

require dirname(__DIR__) . '/ai-bridge/includes/class-paths.php';
require dirname(__DIR__) . '/ai-bridge/includes/class-backup.php';

try {
    wp_mkdir_p(WP_CONTENT_DIR);
    AI_Bridge_Backup::prune();
    check(!AI_Bridge_Backup::list_all() && !AI_Bridge_Backup::list_exports(), 'Empty backup lists create no directory');
    check(is_wp_error(AI_Bridge_Backup::dir()), 'An unsaved directory key cannot orphan new backups');
    check(count(scandir(WP_CONTENT_DIR)) === 2, 'Pruning before the first backup creates no directory');

    $dir = $root . '/shared';
    define('AI_BRIDGE_BACKUP_DIR', $dir);
    wp_mkdir_p($dir);
    $original = ABSPATH . 'source.txt';
    file_put_contents($original, 'initial');
    $unrelated = ['index.php', '.htaccess', 'settings.json', 'other.bak', 'db-other.sql.bak', '20250101-000000-ffffffff.json.bak'];
    $old = time() - 20 * DAY_IN_SECONDS;
    foreach ($unrelated as $name) {
        file_put_contents($dir . '/' . $name, '{"path":"untouched"}');
        touch($dir . '/' . $name, $old);
    }
    $before = scandir($dir);
    $fail_encode = true;
    check(is_wp_error(AI_Bridge_Backup::save($original)) && scandir($dir) === $before, 'Invalid metadata prevents an orphaned archive');
    $fail_encode = false;
    $truncate_source = true;
    check(is_wp_error(AI_Bridge_Backup::save($original)) && scandir($dir) === $before, 'A short copy fails and removes the partial archive');
    $truncate_source = false;

    file_put_contents($original, 'initial');
    $id = AI_Bridge_Backup::save($original);
    check(is_string($id) && array_column(AI_Bridge_Backup::list_all(), 'id') === [$id], 'Only owned backup pairs are listed');
    check(AI_Bridge_Backup::preview($id, 6)['too_large'], 'Preview limits the archived file');
    file_put_contents($original, str_repeat('x', 65537));
    check(AI_Bridge_Backup::preview($id)['too_large'], 'Preview limits the current file');
    file_put_contents($original, "a\0b");
    check(AI_Bridge_Backup::preview($id)['binary'], 'Binary current content stays out of the preview');
    file_put_contents($original, 'current');
    $base = $dir . '/' . $id;
    file_put_contents($base . '.bak', 'bad');
    check(is_wp_error(AI_Bridge_Backup::restore($id)) && file_get_contents($original) === 'current', 'Truncated backup cannot overwrite a valid file');
    file_put_contents($base . '.bak', 'initial');
    $meta = file_get_contents($base . '.json');
    file_put_contents($base . '.json', json_encode(['path' => $root . '/outside', 'size' => 7, 'time' => time()]));
    check(is_wp_error(AI_Bridge_Backup::preview($id)) && is_wp_error(AI_Bridge_Backup::restore($id)), 'Preview and restore reject a path outside the allowed roots');
    file_put_contents($base . '.json', $meta);
    $restored = AI_Bridge_Backup::restore($id);
    check(!is_wp_error($restored) && file_get_contents($original) === 'initial' && $restored['backup_of_replaced_file'], 'Valid backups still restore and back up the replaced file');
    file_put_contents($original, '');
    $empty_id = AI_Bridge_Backup::save($original);
    file_put_contents($original, 'changed');
    check(!is_wp_error(AI_Bridge_Backup::restore($empty_id)) && file_get_contents($original) === '', 'Empty files round-trip');

    $export = 'db-20250101-000000-abcdef00';
    $sql = $dir . '/' . $export . '.sql.bak';
    file_put_contents($sql, 'dump');
    file_put_contents($sql . '.tmp', 'partial dump');
    if (function_exists('symlink') && @symlink($original, $dir . '/db-20250101-000000-abcdef01.sql.bak')) {
        check(is_wp_error(AI_Bridge_Backup::export_file_path('db-20250101-000000-abcdef01')), 'Download rejects symlinks');
    }
    check(array_column(AI_Bridge_Backup::list_exports(), 'id') === [$export], 'Only completed database exports are listed');
    foreach ([$base . '.json', $base . '.bak', $sql, $sql . '.tmp'] as $file) {
        touch($file, $old);
    }
    AI_Bridge_Backup::prune();
    check(!file_exists($base . '.json') && !file_exists($base . '.bak') && !file_exists($sql) && !file_exists($sql . '.tmp')
        && is_file($dir . '/' . $empty_id . '.bak'), 'Pruning removes expired backups and abandoned exports, keeping recent files');
    check(!array_diff($unrelated, scandir($dir)), 'Pruning leaves unrelated old files alone');
    file_put_contents($sql, 'recent dump');
    require dirname(__DIR__) . '/ai-bridge/uninstall.php';
    check(!file_exists($dir . '/' . $empty_id . '.bak') && !file_exists($sql), 'Uninstall removes recent backups and exports');
    foreach ($unrelated as $name) {
        check(file_get_contents($dir . '/' . $name) === '{"path":"untouched"}', 'Uninstall preserves ' . $name);
    }
} finally {
    if (is_dir($root)) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $item) {
            $item->isLink() || !$item->isDir() ? unlink($item->getPathname()) : rmdir($item->getPathname());
        }
        rmdir($root);
    }
}
