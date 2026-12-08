# Dark mode (1.3.15)

The portal pages (My Dashboard, My Attendance, Attendance Calendar, Day details, My Punches,
My Leaves, My Approvals, Manager Dashboard and the "not linked" pages) can be shown in dark colours.
The printed and PDF reports always stay light.

## When the pages are dark

*Integration Settings → System → Dark mode*:

| Choice | Dark when |
|---|---|
| **Follow the site template** (default) | the template is dark: it marks the page with `data-bs-theme="dark"` (Bootstrap 5.3) or `data-color-scheme="dark"` (Joomla) on `<html>` or any element around the portal, or (1.3.16) the background it shows around the portal is dark (`media/js/scheme.js`, for templates that turn dark without marking the page). |
| **Follow the device** | the visitor's device is set to dark (`prefers-color-scheme: dark`). Choose it only when the site template also turns dark with the device; the page heading and the space around the panels keep the template's own colours. |
| **Off (always light)** | never: the portal looks exactly as before 1.3.15. |

Joomla's own Cassiopeia template has no dark mode, so with Cassiopeia the portal stays light in
every choice except *Follow the device*. A dark child template or a dark third-party template
turns the portal dark by itself.

`scheme.js` reads the first mostly opaque background colour of the elements around the portal
(relative luminance below 0.2 = dark); when there is none (e.g. a background image), light text
around the portal means dark. It checks again on `DOMContentLoaded`, `load`, `bt:refreshed`,
`joomla:color-scheme-change`, a change of the device setting and a change of `class`, `style`,
`data-bs-theme`, `data-color-scheme`, `data-theme` or `data-mode` on `<html>` or `<body>` (a
template's own dark/light switch). Without JavaScript only the attributes above are followed.

## How it works

- `media/css/portal.css`: every colour of the portal pages is a token on `[data-bt-root]` (and the
  `.bt-tone-*` card and status colours). Inside `@supports (color: light-dark(#000, #fff))` each token
  is a `light-dark(light, dark)` pair whose light value is the colour used before 1.3.15 (checked by
  `tests/Unit/DarkModeTest.php`), so light mode is unchanged. The portal root is `color-scheme: light`.
- `media/css/portal-scheme-template.css` / `portal-scheme-device.css`: the setting loads one of them
  (`site/src/View/DarkMode.php`); it sets `color-scheme: dark` on the portal root when the template /
  the device is dark. That also turns native controls (lists, scrollbars) dark.
- The charts (`site/layouts/biotime/charts.php`) keep their colours as SVG attributes (strict CSP,
  no `style=""`); CSS selects them by attribute (`svg [fill="#3b5998"]`) and gives each a dark colour.
- The report page (`data-bt-report`), print and the PDF stay light. Browsers without `light-dark()`
  (before Chrome 123, Firefox 120, Safari 17.5) keep the light colours.

## Contrast

Dark values against the dark card background `#1e2532` (WCAG 2.2 AA: 4.5:1 for text, 3:1 for
borders and chart marks). Every pair passes.

| Pair | Foreground | Background | Ratio | Needs |
|---|---|---|---|---|
| Body text on card | `#e5e7eb` | `#1e2532` | 12.42:1 | 4.5:1 |
| Muted text on card | `#9ca3af` | `#1e2532` | 6.06:1 | 4.5:1 |
| Button text on primary | `#ffffff` | `#2c5c99` | 6.78:1 | 4.5:1 |
| Button text on primary hover | `#ffffff` | `#244d82` | 8.54:1 | 4.5:1 |
| Approve button text (1.3.19, both modes) | `#ffffff` | `#15803d` | 5.02:1 | 4.5:1 |
| Reject / Cancel button text (1.3.19, both modes) | `#ffffff` | `#b91c1c` | 6.47:1 | 4.5:1 |
| Accent (links, focus, today) on card | `#93c5fd` | `#1e2532` | 8.53:1 | 4.5:1 |
| Check-in on card | `#4ade80` | `#1e2532` | 8.82:1 | 4.5:1 |
| Check-out on card | `#93b4fd` | `#1e2532` | 7.46:1 | 4.5:1 |
| Late on card | `#fbbf24` | `#1e2532` | 9.21:1 | 4.5:1 |
| Late on late row | `#fbbf24` | `#3a2f14` | 7.88:1 | 4.5:1 |
| Missing on card | `#f87171` | `#1e2532` | 5.56:1 | 4.5:1 |
| Text on weekend row | `#e5e7eb` | `#1f2b45` | 11.39:1 | 4.5:1 |
| Text on holiday row | `#e5e7eb` | `#2a2347` | 11.86:1 | 4.5:1 |
| Refresh note | `#bfdbfe` | `#1e3a5f` | 8.10:1 | 4.5:1 |
| Refresh error note | `#fcd34d` | `#3a2f14` | 9.12:1 | 4.5:1 |
| Field border on card | `#6b7280` | `#1e2532` | 3.18:1 | 3.0:1 |
| Field border (hover) on card | `#9ca3af` | `#1e2532` | 6.06:1 | 3.0:1 |
| Tone blue: text on its soft background | `#8fb4e6` | `#303c4f` | 5.22:1 | 4.5:1 |
| Tone blue: value on card | `#8fb4e6` | `#1e2532` | 7.20:1 | 4.5:1 |
| Tone amber: text on its soft background | `#fbbf24` | `#413e30` | 6.43:1 | 4.5:1 |
| Tone amber: value on card | `#fbbf24` | `#1e2532` | 9.21:1 | 4.5:1 |
| Tone purple: text on its soft background | `#c4b5fd` | `#393c52` | 5.86:1 | 4.5:1 |
| Tone purple: value on card | `#c4b5fd` | `#1e2532` | 8.33:1 | 4.5:1 |
| Tone green: text on its soft background | `#4ade80` | `#25433e` | 6.18:1 | 4.5:1 |
| Tone green: value on card | `#4ade80` | `#1e2532` | 8.82:1 | 4.5:1 |
| Tone red: text on its soft background | `#fc8c8c` | `#423540` | 5.11:1 | 4.5:1 |
| Tone red: value on card | `#fc8c8c` | `#1e2532` | 6.79:1 | 4.5:1 |
| Tone teal: text on its soft background | `#2dd4bf` | `#204149` | 5.89:1 | 4.5:1 |
| Tone teal: value on card | `#2dd4bf` | `#1e2532` | 8.26:1 | 4.5:1 |
| Tone slate: text on its soft background | `#cbd5e1` | `#3a414e` | 6.91:1 | 4.5:1 |
| Tone slate: value on card | `#cbd5e1` | `#1e2532` | 10.36:1 | 4.5:1 |
| Tone muted: text on its soft background | `#9ca3af` | `#323946` | 4.57:1 | 4.5:1 |
| Tone muted: value on card | `#9ca3af` | `#1e2532` | 6.06:1 | 4.5:1 |
| Tone weekend: text on its soft background | `#93acdf` | `#313b4e` | 4.93:1 | 4.5:1 |
| Tone weekend: value on card | `#93acdf` | `#1e2532` | 6.74:1 | 4.5:1 |
| Tone sky: text on its soft background | `#7dd3fc` | `#2d4152` | 6.33:1 | 4.5:1 |
| Tone sky: value on card | `#7dd3fc` | `#1e2532` | 9.22:1 | 4.5:1 |
| Tone ink: text on its soft background | `#f1f5f9` | `#404652` | 8.65:1 | 4.5:1 |
| Tone ink: value on card | `#f1f5f9` | `#1e2532` | 14.03:1 | 4.5:1 |
| Tone orange: text on its soft background | `#fb923c` | `#413634` | 5.15:1 | 4.5:1 |
| Tone orange: value on card | `#fb923c` | `#1e2532` | 6.79:1 | 4.5:1 |
| Tone gold: text on its soft background | `#facc15` | `#41402d` | 6.87:1 | 4.5:1 |
| Tone gold: value on card | `#facc15` | `#1e2532` | 10.04:1 | 4.5:1 |
| Tone cyan: text on its soft background | `#67e8f9` | `#2a4452` | 7.08:1 | 4.5:1 |
| Tone cyan: value on card | `#67e8f9` | `#1e2532` | 10.61:1 | 4.5:1 |
| Tone lime: text on its soft background | `#a3e635` | `#334432` | 6.92:1 | 4.5:1 |
| Tone lime: value on card | `#a3e635` | `#1e2532` | 10.20:1 | 4.5:1 |
| Tone emerald: text on its soft background | `#34d399` | `#224142` | 5.74:1 | 4.5:1 |
| Tone emerald: value on card | `#34d399` | `#1e2532` | 8.00:1 | 4.5:1 |
| Tone indigo: text on its soft background | `#a5b4fc` | `#343c52` | 5.50:1 | 4.5:1 |
| Tone indigo: value on card | `#a5b4fc` | `#1e2532` | 7.71:1 | 4.5:1 |
| Tone rose: text on its soft background | `#fd8da2` | `#423644` | 5.16:1 | 4.5:1 |
| Tone rose: value on card | `#fd8da2` | `#1e2532` | 6.96:1 | 4.5:1 |
| Tone fuchsia: text on its soft background | `#f0abfc` | `#403a52` | 6.14:1 | 4.5:1 |
| Tone fuchsia: value on card | `#f0abfc` | `#1e2532` | 8.74:1 | 4.5:1 |
| Tone crimson: text on its soft background | `#fda4af` | `#423946` | 5.83:1 | 4.5:1 |
| Tone crimson: value on card | `#fda4af` | `#1e2532` | 8.13:1 | 4.5:1 |
| Tone brown: text on its soft background | `#e0a37a` | `#3d393e` | 5.23:1 | 4.5:1 |
| Tone brown: value on card | `#e0a37a` | `#1e2532` | 7.09:1 | 4.5:1 |
| Tone stone: text on its soft background | `#d6d3d1` | `#3b414b` | 6.90:1 | 4.5:1 |
| Tone stone: value on card | `#d6d3d1` | `#1e2532` | 10.32:1 | 4.5:1 |
| Chart #15803d -> #4ade80 on card | `#4ade80` | `#1e2532` | 8.82:1 | 3.0:1 |
| Chart #dc2626 -> #f87171 on card | `#f87171` | `#1e2532` | 5.56:1 | 3.0:1 |
| Chart #7c3aed -> #a78bfa on card | `#a78bfa` | `#1e2532` | 5.65:1 | 3.0:1 |
| Chart #3b5998 -> #7b9cdc on card | `#7b9cdc` | `#1e2532` | 5.59:1 | 3.0:1 |
| Chart #d97706 -> #fbbf24 on card | `#fbbf24` | `#1e2532` | 9.21:1 | 3.0:1 |
| Chart #be185d -> #f472b6 on card | `#f472b6` | `#1e2532` | 5.81:1 | 3.0:1 |
| Chart #0d9488 -> #2dd4bf on card | `#2dd4bf` | `#1e2532` | 8.26:1 | 3.0:1 |
| Chart #4f46e5 -> #818cf8 on card | `#818cf8` | `#1e2532` | 5.15:1 | 3.0:1 |
| Chart #64748b -> #94a3b8 on card | `#94a3b8` | `#1e2532` | 6.00:1 | 3.0:1 |
