# AI Bridge

WordPress plugin and MCP server. It lets AI agents such as Claude Code and Cursor work directly on a site: source files, database, PHP, WP-CLI, content, plugins and themes. It needs no Composer and no outside service. Requires PHP 7.4+ and WordPress 5.7+.

## Install

1. Zip the `ai-bridge` folder or use the ZIP for the desired version. Upload it under **Plugins → Add New**.
2. Open **AI Bridge** in wp-admin and turn the server on. Use OAuth when your app supports it.
3. Keep **Any AI app** for general instructions or pick your app for its exact configuration. Token and Application Password prompts contain `REPLACE_LOCALLY`. Copy the real value from **Manual configuration** into your client’s private settings. Keep the manual configuration out of chat and version control.

## Connection methods

| Method | Use it for |
| --- | --- |
| **OAuth 2.1** (PKCE, dynamic client registration) | Web tools such as Claude.ai and ChatGPT, and any client with browser sign-in. Web tools need the site on public HTTPS. |
| **Access token** | Coding tools, with a chosen scope and expiry |
| **Application Password** | WordPress's built-in credential. Always has the full scope. |

The wizard has configuration for Claude Code, Claude Desktop, Claude.ai, ChatGPT, Grok, Codex CLI, Gemini CLI, Antigravity, Cursor, VS Code, GitHub Copilot, Windsurf, Cline, Roo Code, Kilo Code, Amazon Q, Zed and OpenCode, plus generic HTTP and stdio. Clients without a verified native HTTP format connect through `npx mcp-remote`, which needs Node on that machine.

If the host strips the `Authorization` header, send the token as `X-AI-Bridge-Token` instead.

OAuth discovery needs `/.well-known/` at the domain root to reach WordPress. A site in a subfolder, or a server that handles that path itself, may need a rewrite rule.

## Updates

Sites update from the latest [GitHub release](https://github.com/lethangber/AI-Brigde/releases) through WordPress's normal updater. Automatic installation is off until you turn it on under **AI Bridge → Updates** or on the Plugins screen. The repository must stay public, because the updater sends no GitHub credentials.

To publish a version, set the same number in the `Version:` header and `AI_BRIDGE_VERSION` in `ai-bridge.php`, commit, then push a tag. GitHub Actions checks the version and builds the release.

```bash
git tag v1.0.1
```

```bash
git push origin v1.0.1
```

## Access levels

| Scope | Can do |
| --- | --- |
| `read` | Inspect non-secret files, private posts, metadata, comments, user and commenter email addresses, plugins and themes |
| `content` | `read`, plus manage posts, pages, terms and media, moderate comments and clear caches |
| `full` | Everything: write any file, change the database, run PHP and WP-CLI, install plugins and themes, read secrets |

SQL queries require `full`, because database rows can expose password hashes and API keys stored in options.

## Tools

- **Files:** `file_list` `file_read` `file_search` `file_write` `file_edit` `file_move` `file_delete` `backup_list` `backup_restore` `debug_log_read`
- **.htaccess:** `htaccess_read` `htaccess_write`
- **Database:** `db_tables` `db_describe` `db_query` `db_execute` `db_export` `db_search_replace`
- **Code:** `php_execute` `wp_cli` `runtime_info` `elementor_flush_css`
- **WordPress:** `site_info` `post_list` `post_get` `post_save` `post_delete` `term_list` `term_save` `term_delete` `media_list` `media_update` `media_upload` `media_sideload` `comment_list` `comment_update` `cron_list` `transient_delete` `user_list` `option_get` `option_set` `plugin_list` `plugin_install` `plugin_toggle` `plugin_update` `plugin_delete` `theme_list` `theme_install` `theme_switch` `rewrite_flush`
- **Site checks & skills:** `cache_clear` `page_check` `skill_get`
- **Abilities** (WordPress 6.9+): `ability_list` `ability_get` `ability_run`

Other plugins can add tools on the `ai_bridge_register_tools` action with `AI_Bridge_Tools::add()`.

## Safeguards

- The server is off until an administrator turns it on. Add `define('AI_BRIDGE_DISABLE', true);` to wp-config.php to force it off, or `AI_BRIDGE_DISABLE_PHP_EXEC` / `AI_BRIDGE_DISABLE_WP_CLI` (also available in **Settings**) to disable arbitrary code execution even for Full tokens.
- The credential table stores token hashes. OAuth retries can briefly recover an encrypted token pair. The wizard delivers a manual credential to the creating tab in a single non-cacheable response. If that response is lost, check **Connections** or **Users → Profile** and revoke the unused credential before trying again.
- **Revoke all** covers AI Bridge tokens and OAuth connections. Revoke WordPress Application Passwords separately under **Users → Profile**.
- HTTPS is required, except on local sites.
- File tools back up before changing or deleting a file (kept 14 days) and refuse PHP with a syntax error.
- `htaccess_write`, `file_write` and `file_edit` test each `.htaccess` change by calling the home page and the MCP route, and put the old file back if either gets worse.
- Destructive SQL needs an explicit flag. Every call is logged (kept 30 days).

These limit mistakes. They do not contain a `full` token, which can undo any of them.

## Skills and other plugins

Agent skills work best when they learn the site from AI Bridge instead of hard-coding it:

- `site_info.integrations` names the SEO plugin, page builder, shop, cache and translation plugins. For Rank Math, Yoast SEO, SEOPress and The SEO Framework it lists the post meta keys for title, description, focus keyword and canonical, which `post_save` accepts in `meta`. All in One SEO keeps these fields in its own table.
- Abilities that plugins register with the WordPress Abilities API, such as `rank-math/...` or `woocommerce/...`, run through `ability_run` with the ability's own permission check. A skill written for an Abilities MCP server (`discover-abilities`, `get-ability-info`, `execute-ability`) maps to `ability_list`, `ability_get` and `ability_run`.
- Read and Content connections may run only abilities marked read-only that their plugin also publishes for REST or MCP. Everything else needs Full. The `ai_bridge_ability_scope` filter changes this per ability.
- Tools that change nothing carry `readOnlyHint`, so clients can approve them without asking.
- `cache_clear` purges WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, FlyingPress, SiteGround Optimizer, Breeze, Hummingbird, Nginx Helper and Autoptimize, per post or URL where the plugin allows it. `page_check` then fetches the page and reports status, redirects, cache headers and SEO tags. Read and Content connections may only check this site.
- The agent skill (`ai-bridge/skill/SKILL.md`, also under **Settings**) teaches an app this workflow. Claude Code reads it from `~/.claude/skills/ai-bridge/`, Codex from `~/.codex/skills/ai-bridge/`.
- **Settings → Share tools with other MCP plugins** registers every tool as an `ai-bridge/…` ability, so servers built on the Abilities API, such as the WordPress MCP Adapter, can call them. It is off by default. Only administrators can run them, with full access. `ability_run` refuses these names, so a Read or Content token cannot reach full access through them.

## Known limits

- **A fatal error can lock you out.** PHP that passes the syntax check can still crash every request, including MCP. Recover by FTP or the hosting file manager: rename the broken plugin or restore the copy from `wp-content/ai-bridge-backups-*/`.
- `file_delete` with `recursive=true` and SQL writes are not backed up automatically.
- The `.htaccess` test covers only the home page and the MCP route, so a rule that breaks another URL stays in place. If the site cannot call itself, the change is kept and the result says `verified: false`. Visitors can see a bad rule for the few seconds the test takes. `file_move`, `file_delete` and `backup_restore` do not run the test.
- `.htaccess` has no effect on nginx. The tools still write the file and return a warning.
- `wp_cli` needs WP-CLI on the server and `proc_open` enabled.
- `cache_clear` does not reach host or CDN caches (Cloudflare, Varnish) unless a supported plugin manages them.
- Dynamic client registration retains at most 200 clients and evicts the oldest by activity. Sustained registrations can displace clients before their next sign-in. Protect the registration endpoint at the edge if it receives abusive traffic.
- Read access filters common secret filenames, rather than proving that every readable file is free of secrets. Custom configuration files may contain credentials; only grant access to trusted clients.

## 1.5.4

- Load MCP tool modules only when the registry is used. Keep normal page views free of OAuth and REST handlers unless requested. The admin header loads a count outside **Connections**.
- Load backup diffs on demand and limit each side to 64 KiB. Check the full archive and its metadata before changing a file. Pruning and removal match the backup filename format. Use a dedicated private `AI_BRIDGE_BACKUP_DIR` per site if you configure one, since another site can use the same filename format.
- Inspect selected tables once per export. Verify the snapshot, writes and final file size before publishing the SQL dump. Exports warn about tables outside the InnoDB snapshot and reject views.
- Stream remote media with the [WordPress HTTP response size limit](https://developer.wordpress.org/reference/classes/wp_http/request/) and check the downloaded file. Reject MCP batches above 16 messages before running any tools. The `ai_bridge_max_batch_size` filter adjusts that limit.
- Return manual credentials directly to the creating tab. Check revocation results, reject unknown access levels, and consume each authorization code once. Publish OAuth retry data before committing a token rotation on transactional tables.
- Keep manual credentials out of [WordPress transients](https://developer.wordpress.org/reference/functions/set_transient/), which can be backed by the options table or an object cache. Keep raw PHP, WP-CLI and SQL query error details in tool responses and out of the activity log.
- Require the exact GitHub repository, release tag, ZIP and matching SHA-256 file for updates. Use the [WordPress download filter](https://developer.wordpress.org/reference/hooks/upgrader_pre_download/) to stop unverified updates. The checksum and ZIP share a publisher. Protect release access accordingly.

### Measuring startup

Run `php -d opcache.enable_cli=0 tests/bootstrap-unit.php --measure` in a fresh process for each sample. The fixture simulates a normal frontend request using stubbed WordPress hooks, with shared abilities disabled. It excludes core, theme, database and network time.

| Median of 31 alternating runs on PHP 8.2.37 | 1.5.3 | 1.5.4 |
| --- | ---: | ---: |
| PHP files loaded by the plugin | 17 | 3 |
| PHP heap increase in bytes | 1,376,992 | 95,912 |
| Plugin startup in milliseconds | 5.49 | 0.54 |

These are local measurements of plugin startup with CLI OPcache disabled. Check page latency on the target hosting configuration separately.

For a separate HTTP check, a fresh local WordPress 7.2 site ran Apache, PHP 8.2.37 with OPcache enabled and MariaDB 11. The test switched between the two installed ZIP builds on the same site, alternated their order, warmed each build with six requests and measured 40 anonymous homepage requests per build. The MCP server was off. The following medians include the instrumentation used for both builds.

| Homepage measurement | 1.5.3 | 1.5.4 |
| --- | ---: | ---: |
| Loopback HTTP request | 36.56 ms | 34.81 ms |
| Plugin loading interval from `muplugins_loaded` to `plugin_loaded` | 2.27 ms | 0.52 ms |
| Peak PHP memory in bytes | 5,253,456 | 4,792,616 |
| Database queries | 25 | 25 |

## 1.5.3

- **Built-in on-demand agent skills:** Bundle lightweight WordPress-ready `ai-bridge/skill/design.md` (art direction, brand alignment, responsive craft & anti-AI-slop rules adapted from Taste Skill MIT) and `ai-bridge/skill/gutenberg.md` (valid serialized Gutenberg block markup, `theme.json` presets & Block Recovery prevention distilled from WordPress Agent Skills GPL-2.0-or-later).
- **New MCP tool `skill_get` (`scope: read`):** Allow cloud and local AI clients to list or load `core`, `design`, or `gutenberg` on demand via a strict allowlist (filterable via `ai_bridge_skills`, blocking path traversal), with `initialize.instructions` hinting when to load them.
- **Settings UI:** Add download links for `SKILL.md`, `design.md` and `gutenberg.md` plus optional upstream `npx skills add` hints under **Settings → Agent skills**.

## 1.5.2

- **Compact connection prompt:** Shorten the universal (`Any AI app`) and per-app setup prompts in `connect.js` by ~85% (~9 lines instead of 20 repeated JSON blocks) while keeping all required MCP details, Streamable HTTP + `mcp-remote` stdio fallback, auth settings, optional `SKILL.md` link and compact per-client config hints.
- **Clean admin screen:** Suppress WordPress core and third-party notices on AI Bridge screens (`toplevel_page_ai-bridge` and multisite network admin) via `in_admin_header` hook cleanup, scoped CSS rules and DOM cleanup while preserving AI Bridge's own `.aib-notice` messages.
- **Release workflow:** Upgrade `actions/checkout` from `@v4` to `@v5` in `.github/workflows/release.yml`.

## 1.5.1

- **Connection stability & OAuth resilience:** Increase default OAuth access token lifetime to 24 hours (`ai_bridge_oauth_access_ttl`) and refresh token lifetime to 90 days (`ai_bridge_oauth_refresh_ttl`); add an encrypted 120-second idempotent refresh grace window (`ai_bridge_oauth_refresh_grace`) and a 60-second in-flight access token grace window (`ai_bridge_oauth_access_grace`) so concurrent cloud workers or dropped refresh responses recover the rotated pair cleanly instead of breaking the session with `invalid_grant`, while keeping immediate invalidation on revocation or subsequent rotation; accept omitted or HTTP Basic `client_id` on public client refresh; update client `last_used` on refresh and protect clients with active credentials from `trim_clients()`.
- **Auth rate-limiting, headers & protocol:** Exclude unauthenticated OAuth discovery probes and known naturally-expired bearer tokens from IP brute-force failure counters and `auth_failed` log noise; switch auth and token rate-limit windows from sliding-reset to fixed 10-minute windows; add `HTTP_AUTHORIZATION`, `REDIRECT_REDIRECT_HTTP_AUTHORIZATION` and `apache_request_headers()`/`getallheaders()` fallbacks in `read_bearer_token()`; negotiate newer `YYYY-MM-DD` `MCP-Protocol-Version` headers down to the latest supported version instead of returning HTTP 400; default manual Access Token expiry to `0` (never).

## 1.5.0

- **P0 bugfixes & protocol hardening:** Self-probes from PHP/`.htaccess` verification now send a single-use `X-AI-Bridge-Probe` token so they no longer pollute `auth_failed` logs or trigger loopback rate-limit false rollbacks; enforce `ai_bridge_content_allows_taxonomy()` on `post_save` `terms`; set `additionalProperties: false` on MCP tool schemas and add full MCP `idempotentHint`/`openWorldHint` annotations; preserve Multisite Network Admin context across form POST redirects; verify DB inserts on OAuth client registration; exclude `ai-bridge/*` from `site_info.abilities` count; handle empty canonical `href=""` and disallow non-HTTP redirect schemes in `page_check`; use UTF-8-safe `mb_strcut` truncation across logger, auth and search.
- **Security & reliability hardening:** Context-aware audit log redaction for sensitive `option_set` values, secret `file_edit` payloads, `wp_cli` secret flags and `media_upload` base64; expand `AI_Bridge_Paths::is_secret()` (SSH keys, `wp-config*.php*`, `.netrc`, `credentials*.json`, `.sql` dumps) and make `is_backup_path()` case-insensitive; validate paths and write atomically in `backup_restore`; add `AI_Bridge_Auth::client_ip()` with `ai_bridge_client_ip` filter for reverse-proxy deployments; cap `media_sideload` download size with `ai_bridge_max_upload_bytes`; prune backup and `cache` directories in `file_search`; upgrade `db_export` with `REPEATABLE READ` snapshot, batched multi-row `INSERT`s and hex `0x...` BLOB literals; detect `ALTER TABLE ... DROP`, `RENAME TABLE` and `WITH ... DELETE/UPDATE` in destructive SQL checks.
- **New tools & integrations:** Serialized-safe `db_search_replace` (defaults to `dry_run: true`, handles nested arrays and `stdClass` while safely skipping custom class objects); `cron_list`, `transient_delete`, `comment_list`, `comment_update`; expand `cache_clear` and `site_info.integrations.cache` with Cloudflare, Kinsta Cache, WP Engine and Cache Enabler.
- **Full-width backend & UX:** Redesign wp-admin to a full-width fluid layout with responsive 2-column grids for Connect steps and Settings; add **Execution restrictions** card (`php_execute` / `wp_cli` toggles + `wp-config.php` constants); add inline **Preview diff** for file backups and **Download** for database exports on the Backups tab; add CSP-safe confirmation prompts (`assets/admin.js`) for destructive actions; complete `connect.js` i18n and ship `languages/ai-bridge.pot`.

## 1.4.0

- **Security & reliability fixes:** Block symlink escapes in `file_search` and `file_list`; guard unreadable subdirectories with `CATCH_GET_CHILD`; properly `rawurlencode()` OAuth query parameters across WordPress login redirects; anchor `/.well-known/` routes and handle `OPTIONS` CORS preflight; rate-limit failed `/mcp` auth and `/oauth/token` requests and log auth failures; verify DB inserts when issuing tokens/OAuth credentials; cap MCP response size, `wp_cli` output and `php_execute` return size; stream `db_query` unbuffered on mysqli to prevent OOM and make `db_export` atomic with PK-cursor pagination; fix `mb_substr()` fallback and multi-type JSON-LD `@type` arrays in `page_check`; harden `content` scope in `post_save` against non-public CPTs and protected `_` meta keys; fix Apache 2.4 backup `.htaccess` and multisite uninstall/subsite admin management.
- **PHP runtime probe & rollback:** `file_write` and `file_edit` now probe the home page and MCP route after writing `.php` files and automatically roll back on regression (`verify_php: false` to opt out).
- **New WordPress & ops tools:** `term_list`, `term_save`, `term_delete`, `media_list`, `media_update`, `media_upload`, `debug_log_read`, `rewrite_flush`, `plugin_update`, `plugin_delete`; `post_save` adds `date`, `date_gmt`, `author`, and meta deletion via `null`; `site_info.integrations.cache` now detects all 11 supported cache plugins.
- **MCP & Updater:** Support MCP protocol `2025-11-25` and `MCP-Protocol-Version` header; add `requires`/`requires_php`/`tested` metadata and SHA-256 package checksum verification to the GitHub updater.
- **Admin UI & Wizard:** New **Backups** tab (restore/delete file backups and DB exports in wp-admin); **Activity** log filtering, pagination, JSON export and Clear log; **Connections** owner display and **Revoke all**; smart **Test connection** auto-detects stripped `Authorization` headers and switches configs to `X-AI-Bridge-Token`; CSP-clean WordPress script enqueue and i18n textdomain loading.

## 1.3.0

- One setup prompt for every AI app. It holds each app's configuration; the app finds its own section, configures itself and verifies with `site_info`. Browser apps reply with their own steps.
- Agent skill for apps that support Agent Skills, linked from the prompt and downloadable under **Settings**.
- `cache_clear` and `page_check` tools.
- Optional sharing of all tools through the WordPress Abilities API.
- Tokens, OAuth credentials and OAuth clients are stored one row each in `{prefix}ai_bridge_credentials` and `{prefix}ai_bridge_clients`, so concurrent sign-ins, refreshes and revocations no longer overwrite each other. A refresh token used twice at once yields one new pair. Existing connections move over automatically on the first request after the update.
- Redesigned admin screen: status, 24-hour activity, and tabs for connecting, connections, activity and settings.
- WordPress Abilities API gateway: `ability_list`, `ability_get`, `ability_run`.
- `site_info` reports the SEO, builder, shop, cache and translation plugins, SEO meta keys, the web server and the number of abilities.
- `db_query`, `option_get` and `runtime_info` are annotated read-only.
- Connection instructions tell agents where plugin settings live and to clear Elementor CSS and caches after edits.

## 1.2.0

- `.htaccess` tools: read a file and its blocks, replace it, or manage one marked block, with an automatic test and rollback. The home folder's `.htaccess` is reachable when WordPress sits in a subfolder.
- Redesigned connection wizard: application selector, three setup steps, recommended browser sign-in and actionable server status.
- Test newly created token/Application Password credentials before copying configuration. The test uses MCP ping, times out after 15 seconds and does not modify site content. It verifies the browser-to-server path; the AI app may have different network access.
- Clipboard failures select the text for manual copying. Switching methods clears old configuration output; credentials are removed from the global wizard data after initialization.
- OAuth login resumes on the configured site URL with request parameters preserved. Validate PKCE verifier syntax and reject a different resource during refresh without consuming the credential.
- Respect per-user Application Password restrictions before creating credentials.
- Correct minimum WordPress version to 5.7, when the Application Password introspection function used by authentication was introduced.

Standalone regression checks (PHP 7.4+, Node and Playwright with Microsoft Edge installed):

```sh
for test in tests/*-unit.php; do php "$test" || exit 1; done
node tests/connect-ui.mjs
```

Set `PHP_BINARY` and `PLAYWRIGHT_MODULE` if these are outside PATH/local dependencies. Full WordPress integration still uses `sh tests/run.sh` and requires a running Docker engine.

## Test

Needs Docker Compose. This creates a throwaway WordPress site with MariaDB and a Node client on a private network, runs `tests/e2e.mjs`, and deletes the test environment. Set `KEEP=1` for local browser debugging on port 8089.

```bash
sh tests/run.sh
```


## 1.1.0

Author: **thang.me by me-toolkit.com** — https://me-toolkit.com

- Codex Desktop / CLI: browser OAuth login and native HTTP TOML for tokens/Application Passwords. Existing bridge configurations continue to work.
- Security: exact scheme/host/port Origin checks; reset authentication context per request; SQL requires Full scope; fail closed when a SQL (Full scope) transaction cannot start; reject credential-bearing/control-character OAuth redirects; redact executable payloads and authentication headers from new audit records.
- Includes 1.0.1 runtime diagnostics, native Elementor CSS regeneration and correct MCP error reporting.

### Codex login

Select **Codex Desktop / CLI → OAuth** in WordPress → AI Bridge. Run the generated `codex mcp add ... --url ...` and `codex mcp login ...` commands. Approve access in WordPress, then start a new Codex chat. Token and Application Password alternatives generate native HTTP settings for `~/.codex/config.toml`; never commit generated credentials. Existing connections need not be replaced.

Official configuration reference: https://developers.openai.com/codex/mcp

### Security scope change

`db_query` now requires **Full**, including SELECT. Database read access can expose credentials; read-only transactions are not a confidentiality boundary. Read/Content still provide private posts, metadata and non-secret files, so issue them only to trusted clients. Old audit records are not rewritten by this upgrade. Full access intentionally permits arbitrary PHP and site administration; this plugin is not a sandbox.
