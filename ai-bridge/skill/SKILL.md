---
name: ai-bridge
description: Work on a live WordPress site through its AI Bridge MCP server (tools such as site_info, post_save, file_edit, php_execute, cache_clear, page_check). Use whenever a task reads or changes content, SEO fields, files, settings, plugins or the database of a WordPress site connected through an MCP server named ai-bridge-*.
---

# AI Bridge

The MCP server is a live site. Every change is immediately public unless you save drafts.

## Start

1. Call `site_info`. It names the theme, plugins, permalinks, web server and `connection.scope` (read, content or full). Do not call tools the scope forbids.
2. Read `site_info.integrations`. It tells you which plugin owns each kind of setting:
   - `seo`: change titles, descriptions, focus keywords and canonicals through the listed `post_meta` keys in `post_save` → `meta`. When `post_meta` is null (All in One SEO), use that plugin's own API through `php_execute`.
   - `builder`: Elementor pages keep their layout in `_elementor_data`, not in `post_content`. Change them with Elementor's API, then call `elementor_flush_css`.
   - `cache`: after any visible change, call `cache_clear` with the changed `post_ids` or `urls`.
3. If a plugin registers WordPress abilities, `ability_list` shows them. Prefer an ability over raw PHP when one does the job (for example `rank-math/...`, `woocommerce/...`).

## Change safely

- Prefer dedicated tools: `post_save`, `term_list`, `term_save`, `media_list`, `media_update`, `media_upload`, `media_sideload`, `comment_list`, `comment_update`, `cron_list`, `transient_delete`, `option_set`, `file_edit`, `htaccess_write`, `debug_log_read`, `rewrite_flush`, `db_search_replace`. Use `php_execute` only when none fits (it may be disabled on hardened sites).
- Files: `file_write`, `file_edit` and `file_delete` back up first; `backup_list` and `backup_restore` undo them. PHP with a syntax error is refused, and PHP writes automatically probe the home page and MCP route and roll back on regression (`verify_php: false` disables probing for multi-file refactors).
- `.htaccess`: use `htaccess_write` with a named `block`. A change that breaks the home page or the MCP route is rolled back automatically.
- Database: call `db_export` on the tables before `db_execute` or `db_search_replace`. Never search and replace serialized data with raw SQL; use `db_search_replace` (defaults to `dry_run: true`) or `wp_cli` `search-replace`.
- Editing a theme's `functions.php` or a plugin file runs on every request. Keep edits small and call `page_check` on the home page after each one; if a non-probed route breaks, restore the backup via `backup_restore` or the wp-admin Backups tab.

## Built-in skills

For specialized workflows, call `skill_get` on demand instead of guessing:

- `skill_get(name="design")` — web design, art direction, brand alignment, responsive craft and anti-AI-slop rules (before building or restyling pages/landing pages).
- `skill_get(name="gutenberg")` — valid serialized Gutenberg block markup, `theme.json` tokens and Block Recovery prevention (before writing or editing block content).

Local IDE users can optionally install the full upstream packs: `npx skills add WordPress/agent-skills` and `npx skills add Leonxlnx/taste-skill --skill design-taste-frontend`.

## Verify

After a change, call `page_check` on the affected URL. It returns the status, redirects, cache headers, title, description, robots, canonical, H1, hreflang, Open Graph and JSON-LD types, so you can confirm the visitor sees the change. Pass `user_agent: "googlebot"` to see what Google gets.

Report what you changed, where, the backup ids, and what `page_check` showed.
