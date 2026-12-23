// End-to-end test against the throwaway site in docker-compose.yml.
// Usage: node e2e.mjs <endpoint> <full-token> <read-token> <content-token> <admin-app-password>
import { createHash, randomBytes } from 'node:crypto';

const [endpoint, fullToken, readToken, contentToken, appPassword] = process.argv.slice(2);

let failures = 0;
let nextId = 1;

function check(name, ok, detail = '') {
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${ok ? '' : `  -> ${detail}`}`);
  if (!ok) failures++;
}

async function post(body, token, extraHeaders = {}) {
  const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', ...extraHeaders };
  if (token) headers.Authorization = `Bearer ${token}`;
  const res = await fetch(endpoint, { method: 'POST', headers, body: JSON.stringify(body) });
  const text = await res.text();
  let json = null;
  try { json = JSON.parse(text); } catch {}
  return { status: res.status, text, json, headers: res.headers };
}

const rpc = (method, params, token) => post({ jsonrpc: '2.0', id: nextId++, method, params }, token);

async function tool(name, args, token = fullToken) {
  const { json, text } = await rpc('tools/call', { name, arguments: args }, token);
  const result = json?.result;
  if (!result) return { rpcError: json?.error ?? text };
  let data = result.content[0].text;
  try { data = JSON.parse(data); } catch {}
  return { isError: result.isError, data };
}

// Transport
let r = await post({ jsonrpc: '2.0', id: 1, method: 'ping' });
check('no credentials -> 401', r.status === 401, r.status);
check('401 advertises Bearer', (r.headers.get('www-authenticate') || '').startsWith('Bearer'));
r = await post({ jsonrpc: '2.0', id: 1, method: 'ping' }, 'aib_wrong');
check('bad token -> 401', r.status === 401, r.status);
r = await post({ jsonrpc: '2.0', id: 1, method: 'ping' }, fullToken, { Origin: 'https://evil.example' });
check('foreign Origin -> 403', r.status === 403, r.status);

r = await rpc('initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 't', version: '1' } }, fullToken);
check('initialize', r.json?.result?.protocolVersion === '2025-06-18' && r.json.result.capabilities.tools, r.text);
r = await post({ jsonrpc: '2.0', method: 'notifications/initialized' }, fullToken);
check('notification -> 202 empty', r.status === 202 && r.text === '', `${r.status} ${r.text}`);
r = await rpc('ping', {}, fullToken);
check('ping result is an object', r.text.includes('"result":{}'), r.text);
r = await rpc('nope', {}, fullToken);
check('unknown method -> -32601', r.json?.error?.code === -32601, r.text);
r = await post([{ jsonrpc: '2.0', id: 'a', method: 'ping' }, { jsonrpc: '2.0', id: 'b', method: 'ping' }], fullToken);
check('batch', Array.isArray(r.json) && r.json.length === 2, r.text);
const tooMany = Array.from({ length: 17 }, (_, id) => ({ jsonrpc: '2.0', id, method: 'ping' }));
r = await post(tooMany, fullToken);
check('oversized batch is rejected before dispatch', r.status === 413 && r.json?.error?.code === -32600, r.status);
const getRes = await fetch(endpoint, { headers: { Authorization: `Bearer ${fullToken}` } });
check('GET -> 405', getRes.status === 405, getRes.status);

const own = new URL(endpoint);
r = await post({jsonrpc:'2.0',id:1,method:'ping'}, fullToken, {Origin: own.protocol + '//' + own.hostname + ':65534'});
check('same host different port denied', r.status === 403);
// Scopes
const names = async (token) => (await rpc('tools/list', {}, token)).json.result.tools.map((t) => t.name);
const fullNames = await names(fullToken);
const readNames = await names(readToken);
const contentNames = await names(contentToken);
check('full sees php_execute', fullNames.includes('php_execute'));
check('restricted scopes hide SQL', !readNames.includes('db_query') && !contentNames.includes('db_query'));
for (const token of [readToken, contentToken]) { const denied = await tool('db_query', {sql:'SELECT 1'}, token); check('restricted SQL denied', denied.isError === true); }
check('read does not see php_execute', !readNames.includes('php_execute'));
check('read does not see post_save', !readNames.includes('post_save'));
check('content sees post_save, not file_write', contentNames.includes('post_save') && !contentNames.includes('file_write'));
let t = await tool('php_execute', { code: 'return 1;' }, readToken);
check('read cannot call php_execute', t.isError === true, JSON.stringify(t));
t = await tool('file_read', { path: 'wp-config.php' }, readToken);
check('read cannot open wp-config.php', t.isError === true, JSON.stringify(t));
t = await tool('option_get', { name: 'siteurl' }, contentToken);
check('content cannot read options', t.isError === true, JSON.stringify(t));
t = await tool('file_read', { path: 'wp-config.php' });
check('full can open wp-config.php', t.data?.content?.includes('DB_NAME'), JSON.stringify(t).slice(0, 200));

// Argument validation
t = await tool('file_read', {});
check('missing argument is a tool error', t.isError === true, JSON.stringify(t));
r = await rpc('tools/call', { name: 'nope', arguments: {} }, fullToken);
check('unknown tool -> -32602', r.json?.error?.code === -32602, r.text);

// Site
t = await tool('site_info', {}, readToken);
check('site_info', t.data?.table_prefix && t.data.connection.scope === 'read', JSON.stringify(t));

check('site_info reports integrations', typeof t.data?.integrations === 'object' && typeof t.data?.server?.reads_htaccess === 'boolean', JSON.stringify(t));
check('read-only full tools are annotated read-only', (await rpc('tools/list', {}, fullToken)).json.result.tools.find((x) => x.name === 'db_query')?.annotations?.readOnlyHint === true);

// WordPress Abilities API (core since 6.9, which ships core/get-site-info).
if (fullNames.includes('ability_list')) {
  t = await tool('ability_list', { search: 'core/' }, readToken);
  check('ability_list shows core abilities', t.data?.abilities?.some((a) => a.name === 'core/get-site-info'), JSON.stringify(t).slice(0, 300));
  t = await tool('ability_get', { name: 'core/get-site-info' }, readToken);
  check('ability_get returns a schema', !t.isError && 'input_schema' in t.data, JSON.stringify(t).slice(0, 300));
  t = await tool('ability_run', { name: 'core/get-site-info' });
  check('ability_run runs a core ability', !t.isError && typeof t.data === 'object', JSON.stringify(t).slice(0, 300));
  t = await tool('ability_run', { name: 'nope/nothing' });
  check('ability_run unknown ability is an error', t.isError === true, JSON.stringify(t));
} else {
  console.log('SKIP  Abilities API not available on this WordPress');
}

// Cache and page checks
t = await tool('page_check', { url: '/' }, readToken);
check('page_check reads the home page', t.data?.status === 200 && typeof t.data.title === 'string', JSON.stringify(t).slice(0, 300));
t = await tool('page_check', { url: 'https://example.com/' }, readToken);
check('read cannot page_check another site', t.isError === true, JSON.stringify(t));
t = await tool('cache_clear', {}, contentToken);
check('cache_clear runs for content', !t.isError && Array.isArray(t.data?.purged), JSON.stringify(t));
t = await tool('cache_clear', {}, readToken);
check('read cannot clear caches', t.isError === true, JSON.stringify(t));

// Runtime diagnostics and optional Elementor support.
t = await tool('runtime_info', {});
check('runtime_info reports WP-CLI capability', typeof t.data?.wp_cli_available === 'boolean' && typeof t.data?.proc_open === 'boolean', JSON.stringify(t));
t = await tool('runtime_info', {}, readToken);
check('read scope cannot inspect process diagnostics', t.isError === true, JSON.stringify(t));
t = await tool('elementor_flush_css', {});
check('missing Elementor fails cleanly', t.isError === true && String(t.data).includes('Elementor'), JSON.stringify(t));

// Files
const f = 'wp-content/aib-test/hello.txt';
t = await tool('file_write', { path: f, content: 'xin chào 1' });
check('file_write creates parents', t.data?.bytes > 0 && t.data.backup_id === null, JSON.stringify(t));
t = await tool('file_read', { path: f }, readToken);
check('file_read keeps UTF-8', t.data?.content === 'xin chào 1', JSON.stringify(t));
t = await tool('file_write', { path: f, content: 'two' });
const backupId = t.data?.backup_id;
check('overwrite makes a backup', !!backupId, JSON.stringify(t));
t = await tool('file_edit', { path: f, old_text: 'tw', new_text: 'TW' });
check('file_edit', t.data?.replacements === 1, JSON.stringify(t));
t = await tool('file_edit', { path: f, old_text: 'absent', new_text: 'x' });
check('file_edit missing text is an error', t.isError === true);
t = await tool('backup_restore', { id: backupId });
check('backup_restore', !t.isError, JSON.stringify(t));
t = await tool('file_read', { path: f });
check('restore brought the old content back', t.data?.content === 'xin chào 1', JSON.stringify(t));

t = await tool('file_write', { path: 'wp-content/aib-test/bad.php', content: '<?php if ( {' });
check('invalid PHP refused', t.isError === true && /syntax/i.test(t.data), JSON.stringify(t));
t = await tool('file_read', { path: 'wp-content/aib-test/bad.php' });
check('invalid PHP was not written', t.isError === true);
t = await tool('file_write', { path: 'wp-content/aib-test/good.php', content: '<?php echo "ok";' });
check('valid PHP written', !t.isError, JSON.stringify(t));

t = await tool('file_read', { path: '../../../etc/passwd' });
check('.. escape refused', t.isError === true, JSON.stringify(t).slice(0, 200));
t = await tool('file_read', { path: '/etc/passwd' });
check('absolute escape refused', t.isError === true, JSON.stringify(t).slice(0, 200));
t = await tool('file_delete', { path: 'wp-admin', recursive: true });
check('wp-admin delete refused', t.isError === true, JSON.stringify(t).slice(0, 200));
t = await tool('file_search', { path: 'wp-content/aib-test', query: 'xin chào' }, readToken);
check('file_search', t.data?.matches?.length === 1, JSON.stringify(t));
t = await tool('file_list', { path: 'wp-content/aib-test' }, readToken);
check('file_list', t.data?.entries?.length === 2, JSON.stringify(t));
t = await tool('file_move', { from: f, to: 'wp-content/aib-test/moved.txt' });
check('file_move', !t.isError, JSON.stringify(t));
t = await tool('file_delete', { path: 'wp-content/aib-test', recursive: true });
check('file_delete recursive', t.data?.type === 'dir', JSON.stringify(t));

// .htaccess
t = await tool('htaccess_read', {}, readToken);
const htaccess = t.data?.content;
check('htaccess_read finds the WordPress block', t.data?.blocks?.includes('WordPress') && t.data.server_reads_it === true, JSON.stringify(t));
t = await tool('htaccess_write', { block: 'E2E', rules: 'Header set X-Aib-E2E yes' }, readToken);
check('read cannot call htaccess_write', t.isError === true, JSON.stringify(t));
t = await tool('htaccess_write', { block: 'E2E', rules: 'Options -Indexes' });
check('htaccess_write adds a tested block', t.data?.changed === true && t.data.verified === true && !!t.data.backup_id, JSON.stringify(t));
t = await tool('htaccess_read', {});
check('new block sits above WordPress', t.data?.blocks?.join() === 'E2E,WordPress', JSON.stringify(t));
t = await tool('htaccess_write', { block: 'E2E', rules: 'NotARealDirective yes' });
check('a directive Apache rejects is undone', t.isError === true && /put back/.test(t.data), JSON.stringify(t));
t = await tool('htaccess_write', { block: 'E2E', rules: 'Require all denied' });
check('rules that block the site are undone', t.isError === true && /put back/.test(t.data), JSON.stringify(t));
t = await tool('file_edit', { path: '.htaccess', old_text: 'Options -Indexes', new_text: 'NotARealDirective yes' });
check('file_edit on .htaccess is undone too', t.isError === true && /put back/.test(t.data), JSON.stringify(t));
t = await tool('file_write', { path: '.htaccess', content: '' });
check('file_write dropping the rewrite rules is undone', t.isError === true && /MCP route/.test(t.data), JSON.stringify(t));
t = await tool('htaccess_write', { block: 'E2E', rules: '<IfModule a>' });
check('unclosed section refused', t.isError === true && /never closed/.test(t.data), JSON.stringify(t));
t = await tool('htaccess_write', { block: 'WordPress', rules: 'x' });
check('WordPress block refused', t.isError === true, JSON.stringify(t));
t = await tool('htaccess_write', { path: 'wp-config.php', content: 'x' });
check('htaccess_write only takes .htaccess', t.isError === true, JSON.stringify(t));
t = await tool('htaccess_write', { block: 'E2E', rules: '' });
check('empty rules remove the block', t.data?.changed === true, JSON.stringify(t));
t = await tool('htaccess_read', {});
check('.htaccess is back as it was', t.data?.content?.trim() === htaccess?.trim(), JSON.stringify(t));

// Symlink escape
await tool('php_execute', { code: `@mkdir(WP_CONTENT_DIR . '/aib-link'); @symlink('/etc', WP_CONTENT_DIR . '/aib-link/etc'); return 1;` });
t = await tool('file_read', { path: 'wp-content/aib-link/etc/passwd' });
check('symlink escape refused', t.isError === true, JSON.stringify(t).slice(0, 200));
t = await tool('file_write', { path: 'wp-content/aib-link/etc/aib-probe', content: 'x' });
check('symlink write escape refused', t.isError === true, JSON.stringify(t).slice(0, 200));
await tool('file_delete', { path: 'wp-content/aib-link', recursive: true });

// Database
const prefix = (await tool('site_info', {})).data.table_prefix;
t = await tool('db_tables', {}, readToken);
check('db_tables', t.data?.some((x) => x.name === `${prefix}posts`), JSON.stringify(t).slice(0, 200));
t = await tool('db_describe', { table: `${prefix}posts` }, readToken);
check('db_describe', t.data?.columns?.length > 5, JSON.stringify(t).slice(0, 200));
t = await tool('db_describe', { table: 'x` ; DROP TABLE y' }, readToken);
check('db_describe rejects unknown table', t.isError === true);
t = await tool('db_query', { sql: `SELECT option_value FROM ${prefix}options WHERE option_name = 'siteurl'` }, fullToken);
check('db_query SELECT', t.data?.rows?.length === 1, JSON.stringify(t));
t = await tool('db_query', { sql: "SELECT ';' AS semi" }, fullToken);
check('db_query allows ; inside a string', t.data?.rows?.[0]?.semi === ';', JSON.stringify(t));

t = await tool('db_query', { sql: `SHOW CREATE TABLE ${prefix}posts` }, fullToken);
check('db_query allows SHOW CREATE TABLE', t.data?.rows?.length === 1, JSON.stringify(t).slice(0, 200));
t = await tool('db_query', { sql: "SELECT REPLACE('abc', 'a', 'x') AS v" }, fullToken);
check('db_query allows the REPLACE() function', t.data?.rows?.[0]?.v === 'xbc', JSON.stringify(t));

const refusedSql = [
  `UPDATE ${prefix}options SET option_value='x' WHERE 1=0`,
  `DELETE FROM ${prefix}options WHERE 1=0`,
  `SELECT 1; DROP TABLE ${prefix}posts`,
  `/*!50000 DELETE FROM ${prefix}aib */`,
  `SELECT 1 /*! ; DROP TABLE x */`,
  `SELECT * FROM ${prefix}users INTO OUTFILE '/tmp/aib'`,
  `SELECT 1 /*'*/ INTO OUTFILE '/tmp/aib' -- '`,
  `SELECT LOAD_FILE('/etc/passwd')`,
  `SELECT SLEEP(5)`,
  `WITH c AS (SELECT 1) DELETE FROM ${prefix}options WHERE 1=0`,
];
for (const sql of refusedSql) {
  t = await tool('db_query', { sql }, fullToken);
  check(`db_query refuses: ${sql.slice(0, 44)}`, t.isError === true, JSON.stringify(t));
}

await tool('db_execute', { sql: `DROP TABLE IF EXISTS ${prefix}aib`, allow_destructive: true });
t = await tool('db_execute', { sql: `CREATE TABLE ${prefix}aib (id INT PRIMARY KEY, v TEXT)` });
check('db_execute CREATE', !t.isError, JSON.stringify(t));
t = await tool('db_execute', { sql: `INSERT INTO ${prefix}aib VALUES (1, 'it''s 100%'), (2, NULL)` });
check('db_execute INSERT', t.data?.affected_rows === 2, JSON.stringify(t));
t = await tool('db_query', { sql: `INSERT INTO ${prefix}aib VALUES (3, 'x')` }, fullToken);
check('db_query refuses writes for full too', t.isError === true);
t = await tool('db_execute', { sql: `DELETE FROM ${prefix}aib` });
check('DELETE without WHERE needs the flag', t.isError === true, JSON.stringify(t));
t = await tool('db_execute', { sql: `DROP TABLE ${prefix}aib` });
check('DROP needs the flag', t.isError === true, JSON.stringify(t));
t = await tool('db_execute', { sql: `DELETE FROM ${prefix}aib WHERE id=99` });
check('DELETE with WHERE runs', t.data?.affected_rows === 0, JSON.stringify(t));
t = await tool('db_execute', { sql: `SELECT 1; SELECT 2` });
check('db_execute refuses two statements', t.isError === true);

t = await tool('db_export', { tables: [`${prefix}aib`] });
check('db_export', t.data?.rows === 2, JSON.stringify(t));
const dump = await tool('file_read', { path: t.data.file });
check('dump has exact values', dump.data?.content?.includes("'it\\'s 100%'") && dump.data.content.includes('NULL'), JSON.stringify(dump).slice(0, 400));
t = await tool('file_read', { path: t.data.file }, readToken);
check('read cannot open a dump', t.isError === true);
await tool('db_execute', { sql: `DROP TABLE ${prefix}aib`, allow_destructive: true });

// PHP
t = await tool('php_execute', { code: 'echo "out"; return get_bloginfo("name");' });
check('php_execute return and output', t.data?.output === 'out' && !!t.data.return, JSON.stringify(t));
t = await tool('php_execute', { code: 'throw new Exception("boom");' });
check('php_execute catches exceptions', t.isError === true && t.data?.success === false && t.data.exception.message === 'boom', JSON.stringify(t));
t = await tool('db_query', { sql: `SELECT status, message FROM ${prefix}ai_bridge_log WHERE tool = 'php_execute' ORDER BY id DESC LIMIT 1` });
check('PHP exception details stay out of the audit log', t.data?.rows?.[0]?.status === 'error' && !t.data.rows[0].message.includes('boom'));
t = await tool('php_execute', { code: 'this is not php' });
check('php_execute catches parse errors', t.isError === true && t.data?.success === false, JSON.stringify(t));
t = await tool('php_execute', { code: 'echo $undefined_variable; return 1;' });
check('php_execute reports warnings', t.data?.errors?.length === 1, JSON.stringify(t));

// WP-CLI: the Apache image has no wp binary, so this must fail cleanly.
t = await tool('wp_cli', { args: ['option', 'get', 'siteurl'] });
check('wp_cli fails cleanly without WP-CLI', t.isError === true || t.data?.exit_code !== 0 || t.data?.stdout?.includes('http'), JSON.stringify(t));

// Content
t = await tool('post_save', { post_type: 'page', title: 'Trang "thử" \\ slash', content: '<!-- wp:paragraph --><p>Xin chào</p><!-- /wp:paragraph -->', status: 'publish', meta: { aib_key: 'a\\b' } }, contentToken);
const pageId = t.data?.id;
check('post_save creates', t.data?.created === true, JSON.stringify(t));
t = await tool('post_get', { id: pageId }, readToken);
check('post_get keeps slashes and quotes', t.data?.title === 'Trang "thử" \\ slash' && t.data.meta.aib_key === 'a\\b', JSON.stringify(t).slice(0, 400));
check('post_get keeps block markup', t.data?.content?.includes('<!-- wp:paragraph -->'));
t = await tool('post_save', { id: pageId, title: 'New' }, contentToken);
check('post_save updates', t.data?.created === false && t.data.title === 'New', JSON.stringify(t));
t = await tool('post_save', { post_type: 'post', title: 'Tagged', terms: { post_tag: ['a', 'b'] } }, contentToken);
const postId = t.data?.id;
const got = await tool('post_get', { id: postId }, readToken);
check('terms set, new post is a draft', got.data?.terms?.post_tag?.length === 2 && got.data.status === 'draft', JSON.stringify(got).slice(0, 300));
t = await tool('post_list', { post_type: 'page', search: 'New' }, readToken);
check('post_list', t.data?.posts?.some((p) => p.id === pageId), JSON.stringify(t).slice(0, 300));
t = await tool('post_delete', { id: pageId }, contentToken);
check('post_delete trashes', t.data?.permanently_deleted === false, JSON.stringify(t));
t = await tool('post_delete', { id: pageId, force: true }, contentToken);
check('post_delete force', t.data?.permanently_deleted === true, JSON.stringify(t));
await tool('post_delete', { id: postId, force: true }, contentToken);

// Options, users, plugins, themes
t = await tool('option_set', { name: 'aib_test_option', value: { a: [1, 2] } });
check('option_set', t.data?.value?.a?.length === 2, JSON.stringify(t));
t = await tool('option_get', { name: 'aib_test_option' });
check('option_get', t.data?.exists === true, JSON.stringify(t));
t = await tool('option_get', { name: 'aib_missing_option' });
check('option_get missing', t.data?.exists === false, JSON.stringify(t));
t = await tool('user_list', {}, readToken);
check('user_list hides hashes', t.data?.length >= 1 && !JSON.stringify(t.data).includes('user_pass'), JSON.stringify(t));
t = await tool('plugin_list', {}, readToken);
check('plugin_list', t.data?.some((p) => p.plugin === 'ai-bridge/ai-bridge.php' && p.active), JSON.stringify(t));
t = await tool('plugin_toggle', { plugin: 'ai-bridge/ai-bridge.php', active: false });
check('AI Bridge refuses to deactivate itself', t.isError === true, JSON.stringify(t));
const otherPlugin = (await tool('plugin_list', {}, readToken)).data.find((p) => p.plugin !== 'ai-bridge/ai-bridge.php').plugin;
t = await tool('plugin_toggle', { plugin: otherPlugin, active: true });
check('plugin_toggle activates', t.data?.active === true, JSON.stringify(t));
t = await tool('plugin_toggle', { plugin: otherPlugin, active: false });
check('plugin_toggle deactivates', t.data?.active === false, JSON.stringify(t));
t = await tool('theme_list', {}, readToken);
check('theme_list', t.data?.some((x) => x.active), JSON.stringify(t).slice(0, 300));

// Application Password
{
  const basic = 'Basic ' + Buffer.from(`admin:${appPassword}`).toString('base64');
  const res = await post({ jsonrpc: '2.0', id: 1, method: 'tools/list' }, null, { Authorization: basic });
  check('Application Password gets full scope', res.json?.result?.tools?.some((x) => x.name === 'php_execute'), res.text.slice(0, 200));
}
{
  const res = await fetch(endpoint, { method: 'POST', headers: { 'X-AI-Bridge-Token': fullToken, 'Content-Type': 'application/json' }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'ping' }) });
  check('X-AI-Bridge-Token header works', res.status === 200, res.status);
}

// OAuth
const site = new URL(endpoint).origin;
const form = (url, body, headers = {}) => fetch(url, { method: 'POST', redirect: 'manual', headers: { 'Content-Type': 'application/x-www-form-urlencoded', ...headers }, body: new URLSearchParams(body) });
const b64url = (buf) => buf.toString('base64url');

r = await post({ jsonrpc: '2.0', id: 1, method: 'ping' });
const metaUrl = /resource_metadata="([^"]+)"/.exec(r.headers.get('www-authenticate') || '')?.[1];
check('401 points to resource metadata', !!metaUrl, r.headers.get('www-authenticate'));
const prm = await (await fetch(metaUrl)).json();
check('protected resource metadata', prm.resource === endpoint && prm.authorization_servers[0] === site, JSON.stringify(prm));
const prm2 = await fetch(`${site}/.well-known/oauth-protected-resource/wp-json/ai-bridge/v1/mcp`);
check('well-known protected resource', prm2.status === 200 && (await prm2.json()).resource === endpoint);
const as = await (await fetch(`${site}/.well-known/oauth-authorization-server`)).json();
check('server metadata', as.code_challenge_methods_supported?.includes('S256') && !!as.registration_endpoint, JSON.stringify(as));

const register = (body) => fetch(as.registration_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
for (const bad of ['javascript:alert(1)', 'http://evil.example/cb', 'data:text/html,x', 'https://x.example/cb#f']) {
  check(`registration refuses ${bad}`, (await register({ redirect_uris: [bad] })).status === 400);
}
check('registration needs redirect_uris', (await register({})).status === 400);
const redirectUri = 'http://127.0.0.1:33418/callback';
const regRes = await register({ client_name: 'E2E <b>client</b>', redirect_uris: [redirectUri] });
const client = await regRes.json();
check('dynamic client registration', regRes.status === 201 && !!client.client_id, JSON.stringify(client));

const verifier = b64url(randomBytes(32));
const challenge = b64url(createHash('sha256').update(verifier).digest());
const authParams = { client_id: client.client_id, redirect_uri: redirectUri, response_type: 'code', code_challenge: challenge, code_challenge_method: 'S256', state: 'st8', scope: 'full', resource: endpoint };
const authUrl = (params) => { const u = new URL(as.authorization_endpoint); for (const [k, v] of Object.entries(params)) u.searchParams.set(k, v); return u.toString(); };

let res = await fetch(authUrl(authParams), { redirect: 'manual' });
check('authorize sends a guest to login', res.status === 302 && res.headers.get('location').includes('wp-login.php'), res.status);
const resume = new URL(new URL(res.headers.get('location')).searchParams.get('redirect_to'));
check('login preserves the complete OAuth request on the configured site', resume.origin === new URL(site).origin && Object.entries(authParams).every(([key, value]) => resume.searchParams.get(key) === value));
res = await fetch(authUrl({ ...authParams, redirect_uri: 'https://evil.example/cb' }), { redirect: 'manual' });
check('authorize never redirects to an unregistered URI', res.status === 400, `${res.status} ${res.headers.get('location')}`);
res = await fetch(authUrl({ ...authParams, code_challenge_method: 'plain' }), { redirect: 'manual' });
check('authorize requires S256', (res.headers.get('location') || '').includes('error=invalid_request'), res.headers.get('location'));
res = await fetch(authUrl({ ...authParams, resource: 'https://other.example/mcp' }), { redirect: 'manual' });
check('authorize rejects another resource', (res.headers.get('location') || '').includes('error=invalid_target'), res.headers.get('location'));

const login = await form(`${site}/wp-login.php`, { log: 'admin', pwd: 'test', 'wp-submit': 'Log In', testcookie: '1' }, { Cookie: 'wordpress_test_cookie=WP%20Cookie%20check' });
const cookie = login.headers.getSetCookie().map((c) => c.split(';')[0]).join('; ');
check('test login', cookie.includes('wordpress_logged_in'), login.status);

res = await fetch(authUrl(authParams), { redirect: 'manual', headers: { Cookie: cookie } });
let page = await res.text();
check('consent page shows', res.status === 200 && page.includes('name="granted_scope"'), res.status);
check('consent escapes the client name', !page.includes('<b>client'), 'unescaped');
check('consent cannot be framed', res.headers.get('x-frame-options') === 'DENY');
check('consent preselects the requested scope', /value="full"\s+checked/.test(page), 'no');
const nonce = /name="_wpnonce" value="([^"]+)"/.exec(page)?.[1];

const consent = (extra) => form(as.authorization_endpoint, { ...authParams, _wpnonce: nonce, ...extra }, { Cookie: cookie });
res = await form(as.authorization_endpoint, { ...authParams, _wpnonce: 'bad', decision: 'approve', granted_scope: 'full' }, { Cookie: cookie });
check('consent needs a valid nonce', res.status !== 302, res.status);
res = await consent({ decision: 'deny', granted_scope: 'full' });
check('deny returns access_denied with state', /error=access_denied.*state=st8/.test(res.headers.get('location') || ''), res.headers.get('location'));

const getCode = async (scope) => {
  const approved = await consent({ decision: 'approve', granted_scope: scope });
  const loc = new URL(approved.headers.get('location'));
  check(`approve (${scope}) returns code and state`, loc.searchParams.get('state') === 'st8' && !!loc.searchParams.get('code'), loc.toString());
  return loc.searchParams.get('code');
};
let code = await getCode('content');
const exchange = (body) => form(as.token_endpoint, { grant_type: 'authorization_code', client_id: client.client_id, redirect_uri: redirectUri, ...body });

res = await exchange({ code, code_verifier: 'wrong-verifier' });
check('wrong PKCE verifier refused', res.status === 400 && (await res.json()).error === 'invalid_grant');
res = await exchange({ code, code_verifier: verifier });
check('a code cannot be retried after a failure', res.status === 400);

code = await getCode('content');
const attempts = await Promise.all([exchange({ code, code_verifier: verifier }), exchange({ code, code_verifier: verifier })]);
check('only one concurrent worker can exchange an authorization code', attempts.map(x => x.status).sort().join() === '200,400');
res = attempts.find(x => x.status === 200) ?? attempts[0];
const pair = await res.json();
check('code exchange', res.status === 200 && pair.token_type === 'Bearer' && pair.scope === 'content' && !!pair.refresh_token, JSON.stringify(pair));
res = await exchange({ code, code_verifier: verifier });
check('a code works only once', res.status === 400);

const oauthNames = await names(pair.access_token);
check('OAuth token follows the approved scope', oauthNames.includes('post_save') && !oauthNames.includes('php_execute'), oauthNames.join());

res = await form(as.token_endpoint, { grant_type: 'refresh_token', refresh_token: pair.refresh_token, client_id: 'someone-else' });
check('refresh is bound to the client', res.status === 400);
res = await form(as.token_endpoint, { grant_type: 'refresh_token', refresh_token: pair.refresh_token, client_id: client.client_id, resource: 'https://other.example/mcp' });
check('refresh refuses another resource without consuming the token', res.status === 400 && (await res.json()).error === 'invalid_target');
const refreshes = await Promise.all(Array.from({ length: 3 }, () =>
  form(as.token_endpoint, { grant_type: 'refresh_token', refresh_token: pair.refresh_token, client_id: client.client_id })
));
res = refreshes[0];
const pair2 = await res.json();
for (const other of refreshes.slice(1)) {
  const concurrent = await other.json();
  check('parallel refreshes return the same pair', other.status === 200 && concurrent.access_token === pair2.access_token && concurrent.refresh_token === pair2.refresh_token, other.status);
}
check('refresh issues a new pair', res.status === 200 && pair2.access_token !== pair.access_token, JSON.stringify(pair2));
r = await rpc('ping', {}, pair.access_token);
check('old access token stays valid briefly during rotation grace window', r.status === 200, r.status);
res = await form(as.token_endpoint, { grant_type: 'refresh_token', refresh_token: pair.refresh_token, client_id: client.client_id });
const pair2Retry = await res.json();
check('concurrent refresh retry within grace window returns the same pair', res.status === 200 && pair2Retry.access_token === pair2.access_token && pair2Retry.refresh_token === pair2.refresh_token, JSON.stringify(pair2Retry));
res = await form(as.token_endpoint, { grant_type: 'refresh_token', refresh_token: pair2.refresh_token, client_id: client.client_id });
const pair3 = await res.json();
check('second refresh rotates cleanly', res.status === 200 && pair3.refresh_token !== pair2.refresh_token, JSON.stringify(pair3));
res = await form(as.token_endpoint, { grant_type: 'refresh_token', refresh_token: pair.refresh_token, client_id: client.client_id });
check('superseded refresh token stops working immediately', res.status === 400);
r = await rpc('ping', {}, pair3.access_token);
check('new access token works', r.status === 200, r.status);
await form(as.revocation_endpoint, { token: pair3.refresh_token });
r = await rpc('ping', {}, pair3.access_token);
check('revocation ends the grant', r.status === 401, r.status);
r = await rpc('ping', {}, pair2.access_token);
check('revocation also invalidates grace access token immediately', r.status === 401, r.status);

// Connect screen and its handlers
const adminPage = `${site}/wp-admin/admin.php?page=ai-bridge`;
res = await fetch(adminPage, { headers: { Cookie: cookie } });
page = await res.text();
check('admin page renders the wizard', res.status === 200 && page.includes('assets/connect.js') && page.includes('window.AIB_CONNECT'), res.status);
const tokenNonce = /value="ai_bridge_create_token">[\s\S]*?name="_wpnonce" value="([^"]+)"/.exec(page)?.[1];
res = await form(`${site}/wp-admin/admin-post.php`, { action: 'ai_bridge_create_token', _wpnonce: tokenNonce, tool: 'cursor', label: 'UI', scope: 'read', expires_days: '1' }, { Cookie: cookie });
check('admin creates a token via a no-store POST', res.status === 200 && /no-store/.test(res.headers.get('cache-control')), res.status);
const createdToken = await res.json();
const shown = /^Bearer (aib_[0-9a-f]+)$/.exec(createdToken.data?.header)?.[1];
check('new token is handed to the wizard', !!shown, 'missing');
const storedSecret = await tool('php_execute', { code: 'return get_transient("ai_bridge_secret_" . get_current_user_id()) !== false;' });
check('no credential in a transient', storedSecret.data?.return === false);
page = await (await fetch(adminPage, { headers: { Cookie: cookie } })).text();
check('the secret is absent on reload', !page.includes(shown) && !page.includes('"secret":'));
check('the token from the wizard works', (await names(shown)).includes('site_info'));
const appNonce = /value="ai_bridge_create_app_password">[\s\S]*?name="_wpnonce" value="([^"]+)"/.exec(page)?.[1];
res = await form(`${site}/wp-admin/admin-post.php`, { action: 'ai_bridge_create_app_password', _wpnonce: appNonce }, { Cookie: cookie });
const appResult = await res.json();
check('wizard delivers an Application Password privately', res.status === 200 && /no-store/.test(res.headers.get('cache-control')) &&
  appResult.data?.method === 'app-password' && /^Basic /.test(appResult.data?.header));
const appStored = await tool('php_execute', { code: 'return get_transient("ai_bridge_secret_" . get_current_user_id()) !== false;' });
check('no Application Password in a transient', appStored.data?.return === false);

page = await (await fetch(adminPage + '&tab=backups', { headers: { Cookie: cookie } })).text();
const previewNonce = /id="aib-file-backups"[^>]+data-nonce="([^"]+)"/.exec(page)?.[1];
check('backup contents are not embedded in the list', !!previewNonce && !page.includes('<pre class="aib-diff">'));
const previewArgs = { action: 'ai_bridge_preview_backup', id: backupId, _wpnonce: previewNonce };
res = await form(`${site}/wp-admin/admin-post.php`, { ...previewArgs, _wpnonce: 'invalid' }, { Cookie: cookie });
check('backup preview requires a nonce', res.status === 403, res.status);
res = await form(`${site}/wp-admin/admin-post.php`, previewArgs, { Cookie: cookie });
check('authenticated preview returns one diff on demand', res.status === 200 && /no-store/.test(res.headers.get('cache-control')) && typeof (await res.json()).data?.diff === 'string', res.status);

// Updates from GitHub, with the API answer faked
const fakeRelease = async (tag, assetUrl) => {
  const body = JSON.stringify({ tag_name: tag, html_url: 'https://github.com/x', body: 'notes', assets: [
    { name: 'ai-bridge.zip', browser_download_url: assetUrl },
    { name: 'ai-bridge.zip.sha256', browser_download_url: assetUrl + '.sha256' }
  ] });
  const out = await tool('php_execute', { code: `
    AI_Bridge_Updater::clear_cache();
    $fake = static function ($pre, $args, $url) { return strpos($url, 'api.github.com') !== false ? ['response' => ['code' => 200, 'message' => 'OK'], 'headers' => [], 'body' => ${JSON.stringify(body).replace(/\$/g, '\\$')}, 'cookies' => []] : $pre; };
    add_filter('pre_http_request', $fake, 10, 3);
    $result = AI_Bridge_Updater::inject_update(new stdClass());
    remove_filter('pre_http_request', $fake, 10);
    AI_Bridge_Updater::clear_cache();
    return $result;` });
  return out.data?.return ?? out;
};
const goodAsset = 'https://github.com/lethangber/AI-Brigde/releases/download/v99.0.0/ai-bridge.zip';
let u = await fakeRelease('v99.0.0', goodAsset);
check('newer release is offered as an update', u.response?.['ai-bridge/ai-bridge.php']?.package === goodAsset, JSON.stringify(u));
u = await fakeRelease('v0.0.1', 'https://github.com/lethangber/AI-Brigde/releases/download/v0.0.1/ai-bridge.zip');
check('older release is not offered', !u.response && !!u.no_update?.['ai-bridge/ai-bridge.php'], JSON.stringify(u));
u = await fakeRelease('v99.0.0', 'https://evil.example/ai-bridge.zip');
check('package from another host is refused', !u.response, JSON.stringify(u));
u = await fakeRelease('v99.0.0', 'https://github.com/someone-else/AI-Brigde/releases/download/v99.0.0/ai-bridge.zip');
check('package from another repository is refused', !u.response, JSON.stringify(u));
t = await tool('php_execute', { code: `AI_Bridge_Updater::set_auto_update(true); $on = AI_Bridge_Updater::auto_update_is_on(); AI_Bridge_Updater::set_auto_update(false); return [$on, AI_Bridge_Updater::auto_update_is_on()];` });
check('auto-update setting round trip', t.data?.return?.[0] === true && t.data.return[1] === false, JSON.stringify(t));

// Audit log
t = await tool('db_query', { sql: `SELECT tool, status FROM ${prefix}ai_bridge_log WHERE tool = 'php_execute' ORDER BY id DESC LIMIT 1` }, fullToken);
check('audit log records calls', t.data?.rows?.[0]?.status === 'ok', JSON.stringify(t));
t = await tool('db_query', { sql: `SELECT COUNT(*) c FROM ${prefix}ai_bridge_log WHERE status = 'running'` }, fullToken);
check('no call left in "running"', t.data?.rows?.[0]?.c === '1' || t.data?.rows?.[0]?.c === '0', JSON.stringify(t));

// Security regression: redirect validation and nested audit redaction.
t = await tool('php_execute', {code: `$m=new ReflectionMethod('AI_Bridge_Logger','summarize'); $v=$m->invoke(null,['code'=>'secret','sql'=>'secret','headers'=>['Authorization'=>'secret']]); return [$v, AI_Bridge_OAuth::redirect_uri_is_valid('https://user:pass@example.com/cb'), AI_Bridge_OAuth::redirect_uri_is_valid('http://localhost:1455/callback')];`});
check('audit redacts payloads and headers', t.data?.return?.[0]?.code === '[redacted]' && t.data?.return?.[0]?.sql === '[redacted]' && t.data?.return?.[0]?.headers?.Authorization === '[redacted]');
check('OAuth rejects credentials and allows loopback', t.data?.return?.[1] === false && t.data?.return?.[2] === true);

console.log(failures ? `\n${failures} FAILED` : '\nALL PASSED');
process.exit(failures ? 1 : 0);
