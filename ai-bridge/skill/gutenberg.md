---
name: ai-bridge-gutenberg
description: Create and edit valid serialized WordPress Gutenberg block content safely through AI Bridge post_save without triggering Block Recovery errors.
---

# WordPress Gutenberg Block Authoring

*(Distilled for live MCP editing from WordPress/agent-skills, GPL-2.0-or-later.)*

## 1. Pre-flight checks before writing blocks

1. Call `site_info` to check `block_theme`, active theme and `integrations.builder`.
2. **Never write Gutenberg blocks into an Elementor page.** Check `post_get` first: if `_elementor_edit_mode` is `builder`, edit via Elementor's API/data instead.
3. Read the active theme's `theme.json` via `file_read` (child theme first, then parent theme) to discover real color slugs, font-size slugs, spacing presets and `layout.contentSize` / `wideSize`. Never reference preset slugs that do not exist in `theme.json`.
4. When updating an existing post/page, read the current `content` via `post_get` first and preserve untouched blocks intact.

## 2. Strict serialization rules (prevent "Attempt Block Recovery")

WordPress validates every static block when opened in the Block Editor. Any mismatch between the JSON comment attributes and the saved HTML markup breaks the block:

- **Valid JSON only:** Block comments (`<!-- wp:name {...} -->`) must use valid double-quoted JSON with no trailing commas. Omit empty `{}` attributes when defaults apply.
- **Exact wrapper classes:** Always include the canonical root class on the HTML element:
  - `wp:group` → `<div class="wp-block-group">`
  - `wp:columns` → `<div class="wp-block-columns">`
  - `wp:column` → `<div class="wp-block-column">`
  - `wp:heading` → `<h2 class="wp-block-heading">` (level must match `"level"`, default `2`)
  - `wp:buttons` → `<div class="wp-block-buttons">`
  - `wp:button` → `<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="...">Label</a></div>`
  - `wp:list` → `<ul class="wp-block-list">` containing `<!-- wp:list-item --><li>...</li><!-- /wp:list-item -->`
  - `wp:image` → `<figure class="wp-block-image ..."><img src="..." alt="..." class="wp-image-123"/></figure>`
  - `wp:separator` → `<hr class="wp-block-separator has-alpha-channel-opacity"/>`
- **Attribute-to-HTML parity:**
  - `"align":"wide"` ↔ class `alignwide`; `"align":"full"` ↔ class `alignfull`
  - `"textAlign":"center"` ↔ class `has-text-align-center`
  - `"backgroundColor":"slug"` ↔ classes `has-slug-background-color has-background`
  - `"textColor":"slug"` ↔ classes `has-slug-color has-text-color`
  - `"fontSize":"slug"` ↔ class `has-slug-font-size`
  - `"style":{"spacing":{"padding":...}}` ↔ matching inline `style="padding-top:...;"` on the wrapper element
- **No raw HTML inside paragraphs:** Never nest `<div>`, `<section>`, `<style>` or headings inside `wp:paragraph`. Reserve `wp:html` strictly for genuine third-party embeds (iframes, scripts, booking widgets).

## 3. Canonical block patterns

### Section container (constrained width)
```html
<!-- wp:group {"align":"full","layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull">
<!-- wp:heading {"level":2} -->
<h2 class="wp-block-heading">Section title</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Short, clear supporting copy.</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
```

### Two-column layout
```html
<!-- wp:columns -->
<div class="wp-block-columns">
<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph -->
<p>Left column content.</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph -->
<p>Right column content.</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->
```

### Button CTA
```html
<!-- wp:buttons -->
<div class="wp-block-buttons">
<!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/contact/">Book now</a></div>
<!-- /wp:button -->
</div>
<!-- /wp:buttons -->
```

## 4. Save safely & verify

- Save brand-new pages as `status: "draft"` unless the user explicitly asks to publish immediately.
- Use `post_save` with the full serialized block string in `content`.
- After saving, call `cache_clear` with `post_ids` and run `page_check` on the page URL to verify status, H1, canonical and rendered content.
