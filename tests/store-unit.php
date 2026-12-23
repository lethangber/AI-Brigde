<?php
// Standalone regression checks for per-row credential storage, on the SQLite stand-in for $wpdb.
// install() loads dbDelta from wp-admin, which the SQLite stand-in already defines.
define('ABSPATH', sys_get_temp_dir() . '/aib-store-' . getmypid() . '/');
@mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
file_put_contents(ABSPATH . 'wp-admin/includes/upgrade.php', '<?php');
define('MINUTE_IN_SECONDS', 60);
require __DIR__ . '/wpdb-sqlite.php';
require dirname(__DIR__) . '/ai-bridge/includes/class-store.php';
function check($condition, $label) {
    if (!$condition) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
    echo 'PASS: ' . $label . PHP_EOL;
}

// Options from 1.2.0 move into the tables.
$GLOBALS['options'] = [
    'ai_bridge_tokens' => [
        'a1' => ['label' => 'Old token', 'scope' => 'full', 'user_id' => 1, 'hash' => str_repeat('a', 64), 'created' => 100, 'expires' => 0, 'last_used' => 5],
        'b2' => ['kind' => 'oauth', 'label' => 'Claude', 'scope' => 'read', 'user_id' => 1, 'client_id' => 'aib_c_x', 'hash' => str_repeat('b', 64), 'refresh_hash' => str_repeat('c', 64), 'expires' => 10, 'refresh_expires' => 20, 'created' => 200, 'last_used' => 0],
    ],
    'ai_bridge_oauth_clients' => ['aib_c_x' => ['name' => 'Claude', 'redirect_uris' => ['https://claude.ai/cb'], 'created' => 50, 'last_used' => 60]],
];
AI_Bridge_Store::install();
$all = AI_Bridge_Store::credentials();
check(array_keys($all) === ['b2', 'a1'] && $all['a1']['hash'] === str_repeat('a', 64) && $all['a1']['kind'] === 'token' && $all['a1']['last_used'] === 5, 'Old tokens are migrated, newest first');
check($all['b2']['refresh_hash'] === str_repeat('c', 64) && $all['b2']['client_id'] === 'aib_c_x', 'Old OAuth credentials keep their refresh hash and client');
check(AI_Bridge_Store::client('aib_c_x')['redirect_uris'] === ['https://claude.ai/cb'], 'Old clients are migrated');
check(!isset($GLOBALS['options']['ai_bridge_tokens']) && !isset($GLOBALS['options']['ai_bridge_oauth_clients']), 'The old options are removed');
AI_Bridge_Store::migrate_options();
check(count(AI_Bridge_Store::credentials()) === 2, 'Migrating again changes nothing');

// Lookups
check(AI_Bridge_Store::find_by_token_hash(str_repeat('a', 64))['id'] === 'a1', 'A token is found by its hash');
check(AI_Bridge_Store::find_by_token_hash(str_repeat('f', 64)) === null, 'An unknown hash finds nothing');
check(AI_Bridge_Store::find_by_refresh_hash(str_repeat('c', 64))['id'] === 'b2', 'An OAuth credential is found by its refresh hash');

// Writes touch one row and one purpose each.
$id = AI_Bridge_Store::insert_credential(['label' => 'New', 'scope' => 'read', 'user_id' => 2, 'token_hash' => str_repeat('d', 64), 'ignored' => 'x']);
check(strlen($id) === 16 && AI_Bridge_Store::credentials()[$id]['created'] > 0, 'A new credential gets an id and a creation time');
AI_Bridge_Store::touch_credential('a1', 999);
check(AI_Bridge_Store::credentials()['a1']['last_used'] === 999 && AI_Bridge_Store::credentials()['b2']['last_used'] === 0, 'Marking one credential used leaves the others alone');

$fields = ['token_hash' => str_repeat('e', 64), 'refresh_hash' => str_repeat('9', 64), 'expires' => 30, 'refresh_expires' => 40];
check(AI_Bridge_Store::credential_count() === 3, 'Connection count matches the current credentials');
try {
    AI_Bridge_Store::rotate_credential('b2', str_repeat('c', 64), $fields, static function () {
        throw new RuntimeException('fixture interrupted');
    });
    check(false, 'An interrupted publish cannot succeed');
} catch (RuntimeException $error) {
    check($error->getMessage() === 'fixture interrupted' && AI_Bridge_Store::find_by_refresh_hash(str_repeat('c', 64))['id'] === 'b2',
        'An interrupted rotation rolls back so the old credential can retry');
}
// A request that read the row before the refresh still holds the old copy; its last_used write must not undo the rotation.
check(AI_Bridge_Store::rotate_credential('b2', str_repeat('c', 64), $fields) === true, 'A refresh rotates both hashes');
AI_Bridge_Store::touch_credential('b2', 1234);
$row = AI_Bridge_Store::credentials()['b2'];
check($row['hash'] === str_repeat('e', 64) && $row['refresh_hash'] === str_repeat('9', 64) && $row['last_used'] === 1234, 'Marking a credential used keeps a concurrent rotation');
check(AI_Bridge_Store::rotate_credential('b2', str_repeat('c', 64), ['token_hash' => str_repeat('7', 64)] + $fields) === false && AI_Bridge_Store::credentials()['b2']['hash'] === str_repeat('e', 64), 'The same refresh token cannot rotate twice');

AI_Bridge_Store::delete_expired_oauth(41);
check(!isset(AI_Bridge_Store::credentials()['b2']) && isset(AI_Bridge_Store::credentials()['a1']), 'Expired OAuth credentials are pruned; tokens stay');
check(AI_Bridge_Store::delete_credential('a1') === true && AI_Bridge_Store::delete_credential('a1') === false, 'Revoking deletes exactly one row');
check(AI_Bridge_Store::delete_credential('a1', true) === true, 'An already removed row counts as success in idempotent mode');

// Clients
for ($i = 1; $i <= 4; $i++) {
    AI_Bridge_Store::insert_client('c' . $i, ['name' => 'Client ' . $i, 'redirect_uris' => ['https://x.test/' . $i], 'created' => 1000 + $i]);
}
AI_Bridge_Store::touch_client('c1', 5000);
AI_Bridge_Store::trim_clients(3);
check(AI_Bridge_Store::client('c2') === null && AI_Bridge_Store::client('aib_c_x') === null && AI_Bridge_Store::client('c1') !== null && AI_Bridge_Store::client('c4') !== null, 'Trimming drops the least recently active clients');

// A host that refuses CREATE TABLE must not lose the old credentials.
$GLOBALS['wpdb'] = new AI_Bridge_Test_WPDB();
$GLOBALS['options'] = ['ai_bridge_tokens' => ['z9' => ['label' => 'Keep', 'scope' => 'read', 'user_id' => 1, 'hash' => str_repeat('a', 64)]]];
check(AI_Bridge_Store::migrate_options() === false && isset($GLOBALS['options']['ai_bridge_tokens']), 'Without tables the old option stays and the move reports it is unfinished');
check(AI_Bridge_Store::install() === true && !isset($GLOBALS['options']['ai_bridge_tokens']) && AI_Bridge_Store::find_by_token_hash(str_repeat('a', 64))['id'] === 'z9', 'Once the tables exist, the next try moves it');
