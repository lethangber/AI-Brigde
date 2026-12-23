---
name: ai-bridge-design
description: Design, build or restyle WordPress pages, landing pages and templates with clear art direction, real brand alignment, responsive precision and anti-AI-slop discipline.
---

# WordPress Web Design & Art Direction

*(Art direction and anti-slop principles adapted for WordPress from Taste Skill, MIT License.)*

## 1. Read the site's identity before designing

1. Call `site_info` first to identify the active theme, page builder (`integrations.builder`), `block_theme`, language and existing plugins.
2. Inspect the site's existing visual tokens before picking any colors or fonts:
   - **Block theme:** read `theme.json` via `file_read`.
   - **Elementor:** inspect the Active Kit CSS (`uploads/elementor/css/post-<kit_id>.css` or `_elementor_page_settings` of `elementor_active_kit`).
   - **Classic / child theme:** read the child theme's `style.css`.
3. Honor the site's existing brand palette, typography, language and tone unless the user explicitly asks for a full rebrand.
4. Match the site's authoring surface — never mix approaches on the same page:
   - **Gutenberg / Block Theme:** call `skill_get(name="gutenberg")` and build with native blocks + `theme.json` tokens.
   - **Elementor:** build with native Elementor Flexbox Containers and native widgets (never dump a whole section into an HTML widget or override Elementor panel controls with utility classes), then call `elementor_flush_css`.
   - **Classic theme:** edit child-theme templates/CSS only (never edit parent theme files).

## 2. Art direction & anti-AI-slop rules

- **Clear 3-second opening:** Make the offer and primary action unmistakable above the fold. Let one focal photograph, product or typographic idea dominate.
- **Plain, concise copy:** Use one short intro paragraph. Move pricing terms, footnotes, filters and secondary details below the fold. Write in the site's exact language and formality register (e.g., German *Sie* vs *Du*). Never invent testimonials, awards, statistics or prices; mark placeholders explicitly.
- **Skip generic AI decoration:** Avoid unrequested purple/neon gradients, decorative divider lines, eyebrow/uppercase-mono tags above every heading, numbered `01 / 02 / 03` filler cards, generic 3-column icon-card rows, pill badge clutter, glow shadows and repeated giant brand names.
- **Color & contrast:** Ground accent colors in the site's photography or brand material. Keep text contrast at least **WCAG AA** (≥ 4.5:1 for body text, ≥ 3:1 for large headings and UI controls). Keep icons single-color and consistent.
- **Typography & rhythm:** Use clear size hierarchy (H1 → H2 → H3 → body), one `<h1>` per page, tight heading line-height (`1.15–1.35`), comfortable body line-height (`1.55–1.8`), and generous section whitespace instead of cramped borders.
- **Real assets:** Prefer existing Media Library photos (`media_list`) over generic stock icons. Keep image aspect ratios consistent and always provide meaningful `alt` text.

## 3. Responsive & motion discipline

- Design explicitly for three viewports: **Desktop (1440px)**, **Tablet (768–1024px)** and **Mobile (390px)**.
- Prevent common WordPress layout breaks:
  - Never leave a multi-column tablet row half-stacked (if column 1 becomes `100%` on tablet, set sibling columns to `100%` too).
  - Give circular icon badges explicit fixed `width` and `height` on mobile as well as desktop so they never stretch into wide ovals.
  - Scale long uppercase headlines smoothly (`clamp(...)` or native mobile font sizes) so text never clips or causes horizontal overflow.
  - Keep card rows with trailing arrows/actions `flex-wrap: nowrap` on mobile when intended as a single-row link.
- Respect `prefers-reduced-motion: reduce`; keep native scroll, focus outlines and keyboard navigation intact.

## 4. Verify before reporting

1. For Elementor edits, call `elementor_flush_css`.
2. Call `cache_clear` for the changed `post_ids` or `urls`.
3. Call `page_check` on the live URL to verify HTTP 200, headings, metadata and cache headers (and visually inspect desktop/tablet/mobile if a browser tool is available).
