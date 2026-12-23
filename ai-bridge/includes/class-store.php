<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Credentials and OAuth clients, one database row each.
 *
 * They used to share one option per kind, so two requests that changed different credentials at the
 * same time could each write back a stale copy and undo the other. Every write here touches only its
 * own row and only the columns it changes.
 */
class AI_Bridge_Store
{
    const CREDENTIAL_COLUMNS = ['id', 'kind', 'label', 'scope', 'user_id', 'client_id', 'token_hash', 'refresh_hash', 'expires', 'refresh_expires', 'created', 'last_used'];

    public static function credentials_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'ai_bridge_credentials';
    }

    public static function clients_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'ai_bridge_clients';
    }

    /**
     * @return bool Whether the tables hold everything the old options held.
     */
    public static function install()
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $credentials = self::credentials_table();
        $clients = self::clients_table();
        dbDelta("CREATE TABLE {$credentials} (
            id varchar(32) NOT NULL,
            kind varchar(16) NOT NULL DEFAULT 'token',
            label varchar(191) NOT NULL DEFAULT '',
            scope varchar(16) NOT NULL DEFAULT 'read',
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            client_id varchar(64) NOT NULL DEFAULT '',
            token_hash char(64) NOT NULL,
            refresh_hash char(64) NULL,
            expires bigint(20) unsigned NOT NULL DEFAULT 0,
            refresh_expires bigint(20) unsigned NOT NULL DEFAULT 0,
            created bigint(20) unsigned NOT NULL DEFAULT 0,
            last_used bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            KEY refresh_hash (refresh_hash)
        ) {$charset};");
        dbDelta("CREATE TABLE {$clients} (
            id varchar(64) NOT NULL,
            name varchar(100) NOT NULL DEFAULT '',
            redirect_uris text NOT NULL,
            created bigint(20) unsigned NOT NULL DEFAULT 0,
            last_used bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY activity (last_used, created)
        ) {$charset};");

        return self::migrate_options();
    }

    /**
     * Moves rows from the options used before 1.3.0. An option is deleted only once every row from it
     * is in its table, so a host that refuses CREATE TABLE loses nothing and the move is retried.
     *
     * @return bool Whether nothing is left to move.
     */
    public static function migrate_options()
    {
        $done = true;

        $tokens = get_option('ai_bridge_tokens');
        if (is_array($tokens)) {
            foreach ($tokens as $id => $row) {
                if (!self::find_by_token_hash((string) ($row['hash'] ?? ''))) {
                    self::insert_credential(['id' => (string) $id, 'token_hash' => (string) ($row['hash'] ?? '')] + $row);
                }
            }
            $moved = array_filter($tokens, static function ($row) {
                return self::find_by_token_hash((string) ($row['hash'] ?? '')) !== null;
            });
            if (count($moved) === count($tokens)) {
                delete_option('ai_bridge_tokens');
            } else {
                $done = false;
            }
        }

        $clients = get_option('ai_bridge_oauth_clients');
        if (is_array($clients)) {
            foreach ($clients as $id => $client) {
                if (!self::client((string) $id)) {
                    self::insert_client((string) $id, $client);
                }
            }
            $moved = array_filter(array_keys($clients), static function ($id) {
                return self::client((string) $id) !== null;
            });
            if (count($moved) === count($clients)) {
                delete_option('ai_bridge_oauth_clients');
            } else {
                $done = false;
            }
        }
        return $done;
    }

    /* Credentials */

    public static function credential_count()
    {
        global $wpdb;
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::credentials_table());
    }

    /**
     * @return array<string, array> Rows keyed by id.
     */
    public static function credentials()
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT * FROM ' . self::credentials_table() . ' ORDER BY created DESC', ARRAY_A) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[$row['id']] = self::typed($row);
        }
        return $out;
    }

    public static function find_by_id($id)
    {
        return self::find_credential('id', $id);
    }

    public static function find_by_token_hash($hash)
    {
        return self::find_credential('token_hash', $hash);
    }

    public static function find_by_refresh_hash($hash)
    {
        return self::find_credential('refresh_hash', $hash);
    }

    /**
     * Revocation must distinguish a missing token from an unavailable credential store.
     *
     * @return string|null|false OAuth credential id, null if absent, or false on a database error.
     */
    public static function oauth_id_for_revocation($hash, $grace_id = null)
    {
        global $wpdb;
        if ($grace_id !== null) {
            $row = self::find_by_id($grace_id);
        } else {
            $row = self::find_by_token_hash($hash);
            if (!$row && !$wpdb->last_error) {
                $row = self::find_by_refresh_hash($hash);
            }
        }
        if ($wpdb->last_error) {
            return false;
        }
        return $row && $row['kind'] === 'oauth' ? $row['id'] : null;
    }

    private static function find_credential($column, $hash)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::credentials_table() . " WHERE {$column} = %s", (string) $hash), ARRAY_A);
        // The index finds the row; a constant-time comparison confirms it.
        return $row && hash_equals((string) $row[$column], (string) $hash) ? self::typed($row) : null;
    }

    /**
     * @return string|false The id, or false when the insert failed.
     */
    public static function insert_credential(array $row)
    {
        global $wpdb;
        $row += ['id' => bin2hex(random_bytes(8)), 'created' => time()];
        $data = array_intersect_key($row, array_flip(self::CREDENTIAL_COLUMNS));
        $inserted = $wpdb->insert(self::credentials_table(), $data);
        return $inserted === false ? false : $row['id'];
    }

    public static function delete_all_credentials()
    {
        global $wpdb;
        return $wpdb->query('DELETE FROM ' . self::credentials_table()) !== false;
    }

    public static function oauth_credential_ids()
    {
        global $wpdb;
        return $wpdb->get_col('SELECT id FROM ' . self::credentials_table() . " WHERE kind = 'oauth'") ?: [];
    }

    public static function touch_credential($id, $time)
    {
        global $wpdb;
        $wpdb->update(self::credentials_table(), ['last_used' => (int) $time], ['id' => (string) $id]);
    }

    /**
     * Replaces both hashes only if the refresh token is still the one presented, so a refresh token
     * used twice at once yields one new pair, not two. When publishing retry data, keep the
     * winning update uncommitted until the retry can see that data. An overlapping UPDATE
     * on InnoDB waits for the winner, then matches zero rows.
     *
     * @return bool|null True for the winner, false for a stale token, null on a database error.
     */
    public static function rotate_credential($id, $old_refresh_hash, array $fields, ?callable $publish = null)
    {
        global $wpdb;
        $set = array_intersect_key($fields, array_flip(['token_hash', 'refresh_hash', 'expires', 'refresh_expires']));
        $where = ['id' => (string) $id, 'refresh_hash' => (string) $old_refresh_hash];
        if ($publish === null) {
            return $wpdb->update(self::credentials_table(), $set, $where) === 1;
        }
        if ($wpdb->query('BEGIN') === false) {
            return null;
        }
        $committed = false;
        try {
            $changed = $wpdb->update(self::credentials_table(), $set, $where);
            if ($changed !== 1) {
                return $changed === false ? null : false;
            }
            $publish();
            $committed = $wpdb->query('COMMIT') !== false;
            return $committed ? true : null;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK');
            }
        }
    }

    public static function delete_credential($id, $allow_missing = false)
    {
        global $wpdb;
        $deleted = $wpdb->delete(self::credentials_table(), ['id' => (string) $id]);
        return $deleted !== false && ($deleted > 0 || $allow_missing);
    }

    public static function delete_expired_oauth($now)
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::credentials_table() . " WHERE kind = 'oauth' AND refresh_expires < %d", (int) $now));
    }

    private static function typed(array $row)
    {
        foreach (['user_id', 'expires', 'refresh_expires', 'created', 'last_used'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        // The old option rows called the access token hash "hash".
        $row['hash'] = $row['token_hash'];
        return $row;
    }

    /* OAuth clients */

    public static function client($id)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::clients_table() . ' WHERE id = %s', (string) $id), ARRAY_A);
        if (!$row) {
            return null;
        }
        $row['redirect_uris'] = json_decode((string) $row['redirect_uris'], true) ?: [];
        $row['created'] = (int) $row['created'];
        $row['last_used'] = (int) $row['last_used'];
        return $row;
    }

    /**
     * @return bool Whether the client row was inserted.
     */
    public static function insert_client($id, array $client)
    {
        global $wpdb;
        $inserted = $wpdb->insert(self::clients_table(), [
            'id' => (string) $id,
            'name' => (string) ($client['name'] ?? ''),
            'redirect_uris' => wp_json_encode(array_values((array) ($client['redirect_uris'] ?? []))),
            'created' => (int) ($client['created'] ?? time()),
            'last_used' => (int) ($client['last_used'] ?? 0),
        ]);
        return $inserted !== false;
    }

    public static function touch_client($id, $time)
    {
        global $wpdb;
        $wpdb->update(self::clients_table(), ['last_used' => (int) $time], ['id' => (string) $id]);
    }

    /**
     * Drops the least recently active idle clients above the limit, never evicting clients that
     * still own an active credential.
     */
    public static function trim_clients($max)
    {
        global $wpdb;
        $table = self::clients_table();
        $cred_table = self::credentials_table();
        $excess = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}") - (int) $max;
        if ($excess <= 0) {
            return;
        }
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$table} WHERE id NOT IN (SELECT DISTINCT client_id FROM {$cred_table} WHERE client_id != '') ORDER BY GREATEST(last_used, created) ASC LIMIT %d",
            $excess
        ));
        foreach ($ids as $id) {
            $wpdb->delete($table, ['id' => $id]);
        }
    }
}
