# AI Bridge admin

Use WordPress system typography and native form controls. Primary blue #2271b1, text #1d2327, secondary text #50575e, border #c3c4c7, canvas #f0f0f1 and white surfaces; green #008a20, red #d63638 and amber #996800 only for status. Styles live in `assets/admin.css`, scoped to `.aib`, with these colours as custom properties.

Use a full-width fluid backend layout (`width: 100%; max-width: none`) across wp-admin so wide tables, code snippets, diff previews and multi-column cards make full use of the screen while prose stays comfortable to read. The header shows the name, version and a server status pill with its on/off button. Below it, four stat cards (connections, calls and errors in 24 hours, last call), then WordPress nav tabs: Connect an AI app, Connections, Activity, Backups, Settings.

Content sits on white cards with an 8px radius. On wide screens, Steps 1 and 2 of the Connect wizard and the Settings cards use responsive two-column grids while Step 3 and data tables span full width. Number each setup step with a blue circle, use a native application selector whose first option is the universal prompt, and display connection status inline. Show access levels and call results as small badges. Empty tabs say what will appear and offer the next action. Destructive actions require explicit confirmation via CSP-safe `data-confirm` handlers in `assets/admin.js`.

Buttons retain WordPress conventions with visible keyboard focus. Stack controls and grids on narrow screens; tables become one block per row below 782px, and stat cards fall to two columns below 960px. Do not animate setup or use decorative graphics.
