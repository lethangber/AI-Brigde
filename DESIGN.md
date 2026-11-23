# AI Bridge admin

Use WordPress system typography and native form controls. Primary blue #2271b1, text #1d2327, secondary text #50575e, border #c3c4c7, canvas #f0f0f1 and white surfaces; green #008a20, red #d63638 and amber #996800 only for status. Styles live in `assets/admin.css`, scoped to `.aib`, with these colours as custom properties.

Keep the screen at 1000px maximum width. The header shows the name, version and a server status pill with its on/off button. Below it, four stat cards (connections, calls and errors in 24 hours, last call), then WordPress nav tabs: Connect an AI app, Connections, Activity, Settings.

Content sits on white cards with an 8px radius. Number each setup step with a blue circle, use a native application selector whose first option is the universal prompt, and display connection status inline. Show access levels and call results as small badges. Empty tabs say what will appear and offer the next action.

Buttons retain WordPress conventions with visible keyboard focus. Stack controls on narrow screens; tables become one block per row below 782px, and stat cards fall to two columns. Do not animate setup or use decorative graphics.
