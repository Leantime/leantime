---
applyTo: "app/**/*.js,public/assets/**/*.js,public/assets/**/*.css,public/theme/**/*.css,webpack.mix.js,tailwind.config.js"
---

# JavaScript and CSS review rules

## JavaScript

- HTMX loads and refreshes data; JS is for interactivity only (editors, drag and drop, pickers).
  A new jQuery `$.ajax` / `fetch` that loads markup or refreshes a list is a finding.
- Data calls from JS go through the JSON-RPC endpoint, not the deprecated `/api/*` controllers.
- Modules follow the `leantime.{name}` IIFE pattern in the domain's `Js/` folder (or `core/` for
  shared behaviour, `public/assets/js/app/core/`). A global function on `window` is a finding.
- Behaviour that runs on page load must also run after an htmx swap (`htmx.onLoad`) and clean up
  on `htmx:beforeCleanupElement`, as `public/assets/js/app/core/datePickers.js` does.
- Listen for data events by name (`lt:{domain}:{entity}.{verb}`); UI commands are `lt:ui:*` and
  only core defines them.
- No new third-party library for something an existing bundle already does (Luxon for dates,
  Tippy for tooltips, SlimSelect for selects).
- `alert()` / `confirm()` for user messages: use the growl notifications or a modal.

## CSS

- Colours, font sizes, radii, shadows and z-index come from CSS variables (`--accent1`,
  `--primary-font-color`, `--font-size-*`, `--box-radius`, `--regular-shadow`, `--zlayer-*`).
  A literal hex colour or px font size in new CSS is a finding.
- Component styles live with the component's CSS in `public/assets/css/components/`. A new CSS
  file for a single page, or rules for a component scattered into a page stylesheet, is a finding.
- `!important` only with a comment naming the rule it beats.
- Both themes (default, minimal) and dark mode must keep working: check that new rules don't
  set a light-only background or text colour.
