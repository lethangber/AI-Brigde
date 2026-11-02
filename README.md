# AI Bridge

WordPress plugin and MCP server. It lets AI agents such as Claude Code and Cursor work directly on a site: source files, database, PHP, WP-CLI, content, plugins and themes. It needs no Composer and no outside service. Requires PHP 7.4+ and WordPress 5.7+.

## Install

1. Zip the `ai-bridge` folder (or use `dist/ai-bridge.zip`) and upload it under **Plugins → Add New**.
2. Open **AI Bridge** in wp-admin, turn the server on, and create a token.
3. Pick your AI tool and how to connect. The page gives you a prompt to paste into the tool, and the manual configuration.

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
| `read` | Inspect files except secrets, SQL (Full scope), list posts, users, plugins and themes |
| `content` | `read`, plus create, edit and delete posts and pages, and upload media |
| `full` | Everything: write any file, change the database, run PHP and WP-CLI, install plugins and themes, read secrets |

SQL queries require `full`, because database rows can expose password hashes and API keys stored in options.

## Tools

- **Files:** `file_list` `file_read` `file_search` `file_write` `file_edit` `file_move` `file_delete` `backup_list` `backup_restore`
- **.htaccess:** `htaccess_read` `htaccess_write`
- **Database:** `db_tables` `db_describe` `db_query` `db_execute` `db_export`
- **Code:** `php_execute` `wp_cli`
- **WordPress:** `site_info` `post_list` `post_get` `post_save` `post_delete` `media_sideload` `user_list` `option_get` `option_set` `plugin_list` `plugin_install` `plugin_toggle` `theme_list` `theme_install` `theme_switch`

Other plugins can add tools on the `ai_bridge_register_tools` action with `AI_Bridge_Tools::add()`.

## Safeguards

- The server is off until an administrator turns it on. Add `define('AI_BRIDGE_DISABLE', true);` to wp-config.php to force it off.
- Only token hashes are stored. Tokens can expire and be revoked, and they work only on the MCP route.
- HTTPS is required, except on local sites.
- File tools back up before changing or deleting a file (kept 14 days) and refuse PHP with a syntax error.
- `htaccess_write`, `file_write` and `file_edit` test each `.htaccess` change by calling the home page and the MCP route, and put the old file back if either gets worse.
- Destructive SQL needs an explicit flag. Every call is logged (kept 30 days).

These limit mistakes. They do not contain a `full` token, which can undo any of them.

## Known limits

- **A fatal error can lock you out.** PHP that passes the syntax check can still crash every request, including MCP. Recover by FTP or the hosting file manager: rename the broken plugin or restore the copy from `wp-content/ai-bridge-backups-*/`.
- `file_delete` with `recursive=true` and SQL writes are not backed up automatically.
- The `.htaccess` test covers only the home page and the MCP route, so a rule that breaks another URL stays in place. If the site cannot call itself, the change is kept and the result says `verified: false`. Visitors can see a bad rule for the few seconds the test takes. `file_move`, `file_delete` and `backup_restore` do not run the test.
- `.htaccess` has no effect on nginx. The tools still write the file and return a warning.
- `wp_cli` needs WP-CLI on the server and `proc_open` enabled.
- Tokens and OAuth clients use shared WordPress options. Concurrent credential creation, refresh or revocation can overwrite another request's update; transactional per-credential storage is a future improvement.
- Dynamic client registration retains at most 200 clients and evicts the oldest by activity. Sustained registrations can displace clients before their next sign-in. Protect the registration endpoint at the edge if it receives abusive traffic.
- Read access filters common secret filenames, rather than proving that every readable file is free of secrets. Custom configuration files may contain credentials; only grant access to trusted clients.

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
php tests/oauth-unit.php
php tests/htaccess-unit.php
node tests/connect-ui.mjs
```

Set `PHP_BINARY` and `PLAYWRIGHT_MODULE` if these are outside PATH/local dependencies. Full WordPress integration still uses `sh tests/run.sh` and requires a running Docker engine.

## Test

Needs Docker and Node. This creates a throwaway site, runs `tests/e2e.mjs`, and deletes it.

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
