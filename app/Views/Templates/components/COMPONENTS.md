# Frontend Componentization — Tracker & Playbook

### Variants added for the plugin move (3.12)
- `forms.button`: `icon` + `ariaLabel` → icon-only square button (32px, 24px with `scale="s"`), name as tooltip. `btn-sm`/`btn-xs` → `scale="s"`.
  `ariaLabel` without `icon` (2026-12): names a slot button whose content has no words (an icon plus a dot or badge that `icon` can't carry). Only `aria-label` is added; the look and any tooltip stay the caller's. Callers without `ariaLabel` render the same.
- `actions.modal-header`: `eyebrow` (12 / 600 upper) and `description` (12 muted) around the title; without them the markup is unchanged.
- `pageheader`: `icon` is a real prop (was an untyped variable that also leaked an `icon=""` attribute onto the header); `status` slot for badges right after the title.
- `elements.card`: `tone="accent"` (highlight card: trial banner, recommended plan); `selected` (the picked card in a set of choices; the caller owns the input).
- `statTile`: `tone` also takes `danger` (= `risk`), `warning`, `success`.
- `statTile`: `as="button"` (the whole tile opens something: one real button; the caller sets `aria-expanded` / `aria-controls`), `labelFirst` (the name before the value), `selected` (the open tile in a set: outlined). Without them the markup is unchanged.
> **Owner:** maintained by Claude as the single source of truth for the componentization
> effort. Supersedes the "Component Updates Tracker" spreadsheet (whose *status* column is
> stale — the taxonomy, naming, prop vocabulary, and priorities are kept).

## Goal

Route **all** of Leantime's HTML through a central component layer so that a future design
overhaul (e.g. daisyUI) becomes a one-file change instead of an N-thousand-call-site change.

## The rules (how we do this safely)

1. **No-op first.** Every component renders **byte-for-byte what the page renders today** —
   same Bootstrap/`lt-`/`forms.css` classes. **Zero visual change.** We insert the abstraction
   layer without touching the output.
2. **The prop API is the durable contract; the rendered classes are the swappable
   implementation.** Call-sites are written against the canonical prop vocabulary (below) now.
   At design time, only each component's internal class-map + the CSS change — restyling the
   whole app from one place. This is the entire point.
3. **One component at a time, tested each step.** Build no-op component → verify identical
   render (compile + Playwright before/after) → migrate call-sites in small batches → test →
   commit → next. No big-bang merges (that's what broke `feature/ui-components`).
4. **Defer the design engine.** No daisyUI, no `tw-`-prefix churn, no JS rewrite during the
   no-op phase. The design update (daisyUI or otherwise) is a later, separate phase that
   becomes trivial *because* the component layer exists.
5. **Old branches are API reference only**, never a merge source (see Branch Landscape).

## Raw markup guard

`tests/Unit/app/Views/Components/RawMarkupTest.php` fails when a core template gains hand-written markup that a
component covers: buttons (`<button>`, `a.btn`, submit inputs), text fields, checkboxes, radios, selects, textareas,
labels, and the classes `dropdown-menu`, `pageheader`, `maincontentinner`, `widgettitle` and `progress`, plus
`profileImage` pictures.

- `fixtures/raw-markup-baseline.json` lists what each template still had on 2026-12-24. A template that isn't listed may
  have none. **Counts only go down:** when you convert markup, lower or remove its entry in the same PR. Never raise one.
- Markup that has to stay raw (a library looks for it, a script clones it) says why, right before the tag. The next tag
  is then not counted:
  ```blade
  {{-- raw-html: FullCalendar looks for this button --}}
  <button class="fc-next-button btn btn-default" type="button">
  ```
- Rich-text editors, file and colour inputs and tables aren't counted yet: they have no component. The PR that adds one
  adds its markup to the guard.
- Plugins aren't checked; they live in their own repository.

### What's left (2026-12-24)
Done means: every control, table and repeated block comes from a component. Plain layout markup (`row` / `col-md-*`,
inline styles) moves with the later CSS upgrade, not here (Marcel, 2026-12-24).

1. **Core leftovers** in the baseline, on components that exist (dates → `forms.date-picker`, pictures →
   `elements.avatar`). Settings pages move once, onto `settings.section` / `settings.row`, not in this sweep.
2. **Missing small components:** `forms.text-editor`, `forms.inline-edit` (fields that look like text until clicked,
   today `.secretInput`), `forms.file-upload`, `forms.color-picker`, `forms.pick-list` (tick several people or projects).
3. **`elements.table`.**
4. **Repeated blocks, one template each:** file list, comments, subtasks, to-do card parts, idea boards, API key and user
   forms, milestone table and overview.
5. **Large one-off screens:** report deck, help guide, plugin window.
6. **Plugins** (own repository), alongside 2–5.

`ComponentTagsCompileTest` catches a component tag Blade can't read. Blade prints such a tag as text, so the
control is missing. The usual cause is an attribute that holds its own kind of quote:
`hx-vals='{"id": {{ $row['id'] }}}'`. Write `hx-vals="{{ json_encode(['id' => $row['id']]) }}"`.

## Taxonomy & naming

Category-namespaced anonymous Blade components — resolves today with **no** ServiceProvider
change (nested folders already work):

```
<x-global::{category}.{name}>  →  app/Views/Templates/components/{category}/{name}.blade.php
```

Six categories: **`elements` · `forms` · `actions` · `navigation` · `feedback` · `layout`**.
Domain-specific components live under their domain namespace, e.g.
`<x-tickets::ticket-card>` → `app/Domain/Tickets/Templates/components/ticket-card.blade.php`.

## Prop vocabulary (the IDL — the durable contract)

| Prop | Options | Default | Notes |
|---|---|---|---|
| `contentRole` | default · primary · secondary · tertiary(=ghost) · accent · link | primary (actions) | semantic role |
| `state` | default · info · warning · danger · success | default | |
| `variant` | component-specific | `''` | behavior/shape variant |
| `scale` | xs · s · m · l · xl | m | size |
| `position` | left · right · top · bottom · inner · outer · start · end | bottom | |
| `tag` (element) | a · input · button · … | component-specific | polymorphic element |
| `align` | start · end | | |
| `labelText` | text | `''` | |
| `labelPosition` | top · left · right · bottom · inside | | |
| `caption` | text | `''` | helper text under the control |
| `validationText` / `validationState` | text / state | `''` | |
| `leadingVisual` / `trailingVisual` | icon class | `''` | |
| `items` | array | `[]` | for list-driven components |

> Props are **camelCase** in `@props` (`contentRole`); Blade normalizes `content-role="…"`
> attributes to the same variable, so call-sites may use either.

## No-op mapping principle (worked example: button)

The canonical vocabulary maps to **today's** classes so output is unchanged:

| canonical | renders today | (at design time →) |
|---|---|---|
| `contentRole="primary"` | `btn btn-primary` | `dui-btn dui-btn-primary` |
| `contentRole="secondary"` | `btn btn-secondary` | … |
| `contentRole="default"` | `btn btn-default` | … |
| `contentRole="tertiary"`/`ghost` | `btn btn-transparent` | … |
| `contentRole="link"` | `btn btn-link` | … |
| `state="danger"` | `btn btn-danger` | … |
| `scale="s"` / `scale="l"` | `btn btn-small` / `btn btn-large` | … |

Extra/legacy classes pass through via `$attributes->merge` (e.g. `class="addCanvasLink"`).
JS-coupled buttons (`dropdown-toggle`) are migrated in the **dropdown** component phase, not here.

## Component registry

Status: ⬜ todo · 🟡 in progress · ✅ no-op done (on master) · 🎨 design-updated.
"Ref" = branch to crib the prop API from (reference only — do not merge).

### P0 — primitives & core
| Component | Tag | Cat | Status | Ref | Notes |
|---|---|---|---|---|---|
| button | `forms.button` | forms | ✅ | refactor/table-component | merged #3531: no-op migration + 3-tier role model |
| text-input | `forms.text-input` | forms | ✅ | refactor/table-component | merged #3558: no-op; 146 call-sites / 56 files; variants `headline`/`large`/`small` (dropped `form`/`legacy` as CSS-redundant); HTML-native `type` prop; **defer JS-coupled** (datepickers/tags/inline-edit/color/sorter/hourCell) + legacy `<?php echo ?>`-in-attr Width via `width` (sm/md/lg/full/auto); the width-only `large`/`small` variants were removed (→ md / sm). |
| textarea | `forms.textarea` | forms | ✅ | selectsComponentUpdates | merged #3562: thin no-op (attrs + inner-content slot); 10 plain migrated / 6 files; **defer Tiptap editors** (`.tiptapSimple`/`.tiptapComplex`/`.wiki-editor-textarea`) |
| select | `forms.select` + `forms.select.option` | forms | 🟡 | selectsComponentUpdates | P1 (#3873) no-op shell, 115 core Blade selects / 43 files. P2: `enhanced` prop → SlimSelect v2 via one registry (`core/selects.js`); **Chosen removed**; 45 core select tags enhanced; canvas-dialog icons server-rendered (goal dialog icons restored). `optgroup` stays raw markup (no sub-component needed). Plugins + `.tpl.php` in P5/P6. See "Select & dropdown phase" `width` prop (sm/md/lg/full/auto, default md) shared with text-input. |
| label | `forms.label` | forms | 🟡 | — | One field label: 14px / semibold / text colour (`for`, `required`; layout classes pass through). Base `form label` rule matches, so unmigrated labels agree. Migrated: every core field label (the 28 `control-label` ones, then 234 plain / `inline` / `span4` labels in 49 templates, incl. the filter-dropdown labels outside a `<form>`, which now get the shared look). Not labels for this component: checkbox/radio labels (15 `for=` a checkbox + 14 wrappers → the checkbox→toggle sweep), colour/colour-mode pickers, period picker, search filter chips, sr-only. `forms.field` wraps label + control |
| tags | `forms.tags` | forms | 🟡 | — | Tag field on the enhanced select (SlimSelect `search` → `Tags.Tags.getTags` RPC, `addable` → Enter adds a tag). Posts through a hidden input with the old `name`/`id` as one comma-separated string (old jQuery tagsInput contract) and fires `change` on it. Done: to-do details (new + edit), idea dialog, article dialog, Docs page. The jQuery tagsInput plugin, its CSS and its accessibility pass are removed |
| tag-list | `elements.tag-list` | elements | 🟡 | — | Read-only tags as chips: `tags` (comma string or array). Badge size (20px, 12 / semibold), soft accent tint. Done: kanban + table tag panels, idea boards |
| field | `forms.field` | forms | 🟡 | refactor/table-component | One form field: `forms.label` + the control (default slot) + an optional `help` line (12 muted, escaped; with `for` it gets id `{for}-help`, which the control references via `aria-describedby`). `label` prop (escaped) or `label` slot (markup), `help` slot for help with markup (a link), `for`, `required`. Several controls side by side (date + time, toggle + date, select + "Assign to me") go in `<div class="lt-field-row">`, which drops their own bottom margin too. `layout` stacked (label above: dialogs, side panels, narrow forms) / inline (label column on the left, `labelWidth` px, default 150, via `--lt-field-label-w`; stacks below 576px). The field owns the 10px gap to the next field: the control's own bottom margin and the `<br />` between fields go. Each form keeps its arrangement (stacked stays stacked, beside stays beside). Done: user (new, edit, own account), client (new, show, edit) and API key (new, edit) forms; dialogs: calendar event (add, edit), calendar connect / import / edit, sprint, milestone, Docs (new, article), duplicate project, status label, board title (Blueprints, ideas ×2 pages), goal description, Blueprint / Canvas / Logic Model item, personal access token, integration entity, dashboard project status; pages: to-do details (main fields inline 100px, sidebar stacked) + time tab, project settings + new project, timesheets (add, edit), company settings, onboarding steps, filters (to-do, all timesheets, my timesheets). Left: plugins; the To-Do status rows in project settings (a grid editor, not fields) and the logo / avatar upload. The goal dialog keeps its own `gv-*` grid for now. Not fields: pick-several list rows, theme / colour / font pickers, toggles (`forms.checkbox` has its own label) |
| card | `elements.card` | elements | 🟡 | — | Card INSIDE the content box: border + `--card-shadow`, `--card-radius` = `--box-radius` (16px — Marcel 2026-10-11: keep core corners and shadow); `title` (prop, or slot for markup — the card wraps it in `.lt-card-title`), `header` (extra items after the title) / `footer` slots, `flush`, `tone` success/warning/danger/info/muted/empty. Used by every report deck page (Overview, Logic Model, Resources & Coverage, Impact Journey, Programs). Pop-overs inside a card stay visible; only `flush` clips. The page content box (`.maincontentinner`, 167 sites) is a separate later step |
| section-header | `elements.section-header` | elements | 🟡 | — | Section title inside a page, card or dialog: default slot = title (markup ok), `icon`, `eyebrow` (12 / 600 upper), `description` (12 muted), `as` h2–h6 (default h4), `actions` slot right-aligned. Title 16 / 700 in `--primary-color`. Replaced every core `h4.widgettitle.title-light` (70 sites: to-do dialog, project settings, user/API key/company settings, Docs, Blueprint/idea/goal dialogs). Left: `canvasComment` first rows (old comment-only dialogs). Board column titles are `elements.board-column-header` |
| board-column-header | `elements.board-column-header` | elements | 🟡 | — | Title bar on top of a board column (`h4.widgettitle.title-primary.board-column-header`: raised card with the Logic Model columns' shadow and a faint status-colour tint fading to white): default slot = title (markup ok), `icon`, `count` (number before the title; the kanban script rewrites `.widgettitle .count`), `statusClass` (`label-*` → `--status-color` via `title-border-{class}`: tint, 3px bottom rule, count colour), `align` start/center, `actions` slot (column ⋮ / edit link, floated right, so it comes first). **Column focus** (2026-12, Gloria): `column` (the column's key) + `focusable` make the title a toggle (`span.lt-column-focus`, role=button, aria-pressed, the keyboard target; "Highlight this column" as a tippy tooltip and as visually hidden text after the name); a click anywhere on the header (not its menu, links, buttons, labels or the add "+") toggles it too: it highlights the column, its header and every body marked `data-lt-column="{key}"` inside the same `data-lt-board="{id}"` wrapper (all swimlanes), clicking again clears it; remembered per tab and board (`core/boardFocus.js`, sessionStorage); `focused` renders it focused, and `data-lt-board-focus="{key}"` on the board focuses a column on first load. Styles in kanban.css (lifted body, accent tint from the top; a column that is one element with its header inside lifts as one card, the header without its own ring). On: To-Do kanban, idea board, Weekly Planner. Done: To-Do kanban statuses, idea board columns, Blueprint boxes, section rows, static rows and the empty row-label bar (95 headers on 9 boards, identical markup apart from `aria-hidden` icons). Left: PgmPro program kanban (plugin; needs a core with this component) |
| list-item | `elements.list-item` | elements | 🟡 | — | List row: `icon` + `tone` (or `leading` slot: avatar, status dot, checkbox), `title` (prop escaped / slot), `href` + `linkClass`, default slot = 12px muted meta line, `trailing` slot (badges, numbers, ⋮). Rows go in `<ul class="lt-list">` (hairline between rows); `as` li/div. Title 14 / 500 (Atkinson and Shantell only have regular and bold, so 600 would draw every row in full bold). A badge in the `title` slot sits on the title line ("Card validation `Sub-task`"). Below 576px a trailing select or button moves under the text, lined up with it (badges and numbers stay on the right). Done: report Needs attention |
| chip | `forms.chip` (+ `.option`) | forms | 🟡 | selectsComponentUpdates | P3: one delegated handler (`core/chips.js`) saving over JSON-RPC (adapters ticket/canvas/goal/idea); domain wrappers `tickets::chip-{status,milestone,effort,priority,user,sprint}`, `blueprints::chip-label`, `ideas::chip-status`; all 44 core chips migrated; canvas/idea author shown read-only (`elements.author-avatar`). Plugin `.tpl.php` chips in P5/P6 |
| dropdown-menu | `actions.dropdown` | actions | 🟡 | feature/dropdown-component | P4: variants `menu`/`header-menu`/`filter`/`button`/`panel`/`subject` (= today's DOM shapes); items stay raw `<li>` slot; `trigger` slot carries trigger attrs (tippy/hx/href); `ariaLabel` names an icon-only trigger, also a `trigger` slot (a tippy tooltip is not an accessible name); `panel` triggers carry `aria-expanded` (2026-12, core/menus.js keeps it current; no `aria-haspopup`, a panel holds inputs or tabs, not a menu); `keep-open` for panels; Bootstrap 2 data-api stays the engine (no core JS). 69 core dropdowns / 47 files migrated; `subjectSwitcher` composes it; dashboard widget shell server-rendered. Plugins in P6 |
| add-toggle | `actions.add-toggle` + `actions.add-panel` | actions | 🟡 | — | The "add one here" control of a list or board column, and the form it opens at the top of the list (two pieces, because a "+" in a column's header opens a form in the column body). Toggle: `for` (panel id) or `href` (opens a dialog instead), `label` (default "Add To-Do"), `variant` inline ("+ Add To-Do" link, hides while its panel is open) / icon (quiet "+", label as tooltip, stays pressed while open), `reveal` always / hover (shows while you point at its `[data-lt-add-scope]` area, has focus or is open; always on touch screens; areas with the same scope value count as one, e.g. a kanban column's header and its body), `expanded`. Panel: `id`, `open`, default slot = the form (each list keeps its own fields). A closed panel is `hidden` and takes no room. `core/addToggle.js`: toggle, focus the first field (`[data-lt-add-focus]`), Escape closes and clears, a click outside closes an empty panel; `lt:add:opened` / `lt:add:closed` for page follow-ups; `data-lt-add-open="{panel id}"` opens a panel from anything (a menu item), `data-lt-add-close` on a panel's Cancel closes and clears it (no inline onclick). An open panel keeps a 10px gap (the gap between cards) to the first item. Done: To-Do kanban ("+" in the column header next to the ⋮, shown while you point at that column, when ungrouped; a "+" per swimlane column when grouped); My ToDos (a "+" on each group heading, shown while you point at the group; "+ Add To-Do" when empty and under a milestone's to-dos; ⋮ "Add Subtask" opens the subtask form); a to-do's Subtasks tab ("+ Add Subtask"). Next: Blueprint boxes and the idea board (href), Weekly Planner (plugin) |
| modal | `actions.modal` | actions | ⬜ | modal line | unify 3 legacy modal systems; HxComponent-aligned |
| modal-header | `actions.modal-header` | actions | ✅ | — | First row of every dialog: `icon`, `title` (prop or slot), `meta` slot, `actions` slot (→ ⋮ menu; Delete lives here, never in the body) and its OWN close X (nyroModal's X is pinned outside the content with inline positions and never lined up; hidden via `.nyroModalCont:has(.lt-modal-header) ~ .nyroModalCloseButton`). Close calls `jQuery.nmTop().close()` so it survives htmx re-renders. Done: to-do (`Task #92`, headline stays the big field), goal, milestone, every titled core dialog (#3901), Delete in the ⋮ (#3902), plugin dialogs incl. PgmPro's eyebrow/hint pickers (plugins#139) |
| tabs | `navigation.tabs` | navigation | ✅ | ui-components | ARIA button-tablist (roving tabindex, Arrow/Home/End, storage prop, lt:tabs:changed event); vanilla JS, htmx.onLoad-aware; variants attached/floating/underline (underline = section tabs, see "Section tabs"); tab+panel sub-components (no raw contract HTML in consumers); jQuery-UI wrapper retired (deliberate markup change, called out) |
| section-tabs | `navigation.section-tabs` | navigation | ✅ | feature/section-tabs-component | Section tab sets plugins print into (the old jQuery-UI `.tabbedwidget` sets); keeps `ul > li > a[href=#id]` + `div#id`, `core/sectionTabs.js` makes the tablist; `label`, `remember` (hash / query:x / local:x); `.tab` sub-component (`for`, `icon`). Same underline look as `navigation.tabs`. See "Section tabs" |
| view-tabs | `navigation.view-tabs` | navigation | ✅ | feature/page-toolbars | The bar between page header and content box: page VIEWS as link tabs on the left (server-side active), page ACTIONS on the right (`actions` slot: New, Filter, Group By, view settings, ranges). On narrow screens the actions wrap onto a second row; below 768px their menus open under the actions. Replaces the hand-rolled bars in tickets (ticketBoardTabs/timelineTabs, `tickets::portfolio-tabs`). See "Page layout" |
| text-editor | `forms.text-editor` | forms | ⬜ | (Tiptap core) | wrap Tiptap (already HTMX-aware) |
| date-picker | `forms.date-picker` | forms | 🟡 | — | Date field on the jQuery-UI picker (user's format + language): `name`, `id`, `value` (user-format string or DateTimeInterface), `range` from/to + `rangeGroup` (to ≥ from, a later from moves to along, empty to takes from), `width` (default sm). `core/datePickers.js` inits on render, on every htmx swap and in every dialog, and destroys on `htmx:beforeCleanupElement` (no per-page `initDatePicker` scripts). A time next to it is `forms.text-input type="time"`. Done: projects, calendar events, sprints, to-do details, goals, timesheets, milestone dialog. Left: project settings (wait for open work), search filter (native date field), inline-edit dates (`forms.inline-edit`) |

### P1
| Component | Tag | Cat | Status | Notes |
|---|---|---|---|---|
| radio | `forms.radio` | forms | 🟡 | One radio with its label, same look/props as `forms.checkbox` (`name`, `value` required) |
| checkbox | `forms.checkbox` | forms | 🟡 | Checkbox or on/off switch (`variant="toggle"`, the existing `.toggle` look) with its label; label wraps the control. Props `name`, `value` (default '1'), `checked`, `id` (generated), `description` (12 muted line), `wrapperClass`; slot = label (markup ok, empty for a bare control + `aria-label`); other attributes → `<input>` (onchange, hx-*, disabled). Label 14 / regular. **Rule (Marcel):** a checkbox that turns something on or off (setting, option, on/off filter) is a toggle; checkboxes stay only for selecting rows for a bulk action, picking several items from a list (users for a project, projects for a user/API key, LDAP users, search types) and ticking off tasks (project checklist); radios stay radios. Toggles: account notifications, company settings (telemetry, default notification types, push relay), widget manager, project modules, plugin auto-update, Show Tasks filter, Kanban card fields, status label "show on Kanban", show closed projects, duplicate project's same users, timesheet invoiced/approval/paid (add, edit, All Timesheets filter), calendar all day, search "only mine", onboarding "don't show again", editor TOC numbering. A toggle that needs its own line goes in a `<div>`: `label.lt-check` is inline-flex and wins over a `tw-flex` wrapperClass |
| toggle | `forms.checkbox variant="toggle"` | forms | ✅ | Folded into `forms.checkbox` (`variant="toggle"`): same label/description/attribute contract, the existing `.toggle` switch look |
| button-group | `forms.button-group` | forms | 🟡 | Buttons that belong together: joined (shared borders, default) or `segmented` (pill track, one choice; clicking moves `.active` + `aria-pressed`, `core/snippets.js`). `label` → `aria-label`. Done: Reports chart metric toggles (to-dos / effort / hours) |
| badge | `elements.badge` | elements | 🟡 | Status label: `tone` default/accent/success/warning/danger/info/muted, `variant` soft (read-only, default) / solid, `dot`, `icon`, `count`, `href` (→ `<a>`). One box: 20px, 12 / semibold. Replaces the old flat Tailwind `badge` (removed). Done: project card status, program-sprint label, plugin details categories/tags. Counters on filter buttons stay `.badge` (10px counter rule) |
| status-dot | `elements.status-dot` | elements | 🟡 | 8px dot in a badge tone; `label` gives a lone dot its accessible name and Leantime's tooltip (`data-tippy-content`, not the browser's `title`). For "● On track" next to text. `colorClass` (a to-do status's `label-*` class) colours it like that status's pill, from the same rules in dropdowns.css, instead of `tone`. `priority` (1–5, int or numeric string) uses core's priority colours (`priority-bg-N`, same as the chip and card edge) and, without `label`, the priority's name as accessible name ("High Priority"); it wins over `colorClass` and `tone`, other values keep the tone. Write the status name next to it: colour alone never carries the meaning |
| sparkline | `elements.sparkline` | elements | 🟡 | A small trend line without axes: `values` (oldest first), `label` (what it shows, for screen readers; the first and last number are added), `gaps` (a null is a missing period and breaks the line; without it nulls are left out), `invert` (a rank, where 1 is best), `width` / `height`. Draws nothing under two numbers. Never the only place a number is shown: put the value next to it. For plugins; no core page uses it yet. |
| avatar | `elements.avatar` | elements | 🟡 | One round profile picture: `userId` (empty → unassigned placeholder), `name` (alt + tooltip), `size` xs 20 / sm 24 / md 32 / lg 40 / xl 64, `version` (user `modified` → cache-busting `v=`). The `/api/users?profileImage=` endpoint already falls back to initials. Overlapping rows: wrap in `.lt-avatar-stack`. Doubled class beats the legacy `.maincontent .dropdown img`. Done: `author-avatar` composes it, to-do history. Old flat `avatar` removed (its one caller, `stageflow.item` (Logic Model stage items), now uses `elements.avatar`). Left: chip avatars (`tickets::chip-user`), comments / headMenu / project team `<img>`s with their own context CSS — sweep with their components |
| accordion | `elements.accordion` | elements | ✅ | Collapsible section on native `<details>`: `title` (prop / slot), `icon`, `subtitle` (small line under the title), `color` (title colour: hex or `var(--x)` only, it lands in a style attribute), `count` (counter badge), `open`, `id` (remembers open/closed per user in the old accordion's store, `accordion_content-{id}`; saves only on a real change — browsers fire `toggle` on first render), `card` (bordered), `onPage` (summary in the page-title colour when it sits on the page background), `actions` slot (right of the summary, before the body in focus order, doesn't toggle). Opening a section re-measures DataTables inside it. Summary 16 / 700; `size="sm"` (2026-12) is the compact size for groups inside a narrow panel or sidebar: summary 14 / 600, 32px rows instead of 40, also with an `actions` slot (36 instead of 48 with `card`) (first user: the Weekly Planner's idea groups). `row` (2026-12): the section is one row of a list, in an `<li>` of `<ul class="lt-list">`, on its own or between `elements.list-item` rows, with their title weight (500). Use it with `size="sm"`, not with `card`. The chevron comes after the title, so icons and pictures line up with the other rows; rows get the list's hairline; the title line is 32px with 8px above and below; below 576px `actions` with a button, select or field in them move under the title as one line, a ⋮ menu at its end (only text, badges or a ⋮ menu: they stay beside the title). A picture in the `title` slot: set `--lt-accordion-lead` on the wrapper to its width plus the gap (32px + 10px = `42px`), so that button lines up with the title; `icon` does it by itself. `lead="tile"` (2026-12, with `row`): the icon sits in the 32px square of `elements.list-item lead="tile"` (first user: Project settings, Integrations). The body isn't indented: give its content `padding-left: var(--lt-accordion-lead)` to line it up too. Without `row` nothing changes (`AccordionTest` pins the HTML). Done: Project Hub, My Projects widget, Connect calendar, Search panels, My ToDos groups, to-do group views (table/list/milestones via `tickets::group-section`, which skips the ungrouped "all" group and keys the state per group-by field), to-do sidebar (Organization, Schedule), Blueprints templates, user + API-key project lists (one section per client). Not an accordion: the My ToDos subtask expand/collapse arrow (tree toggle inside the task row; nestedSortable removes it). The old flat `x-global::accordion` is removed (CustomFields moved in plugins#140; Llamadorian is not maintained). `snippets.accordionToggle` stays for the subtask arrow |
| table | `elements.table` | elements | ⬜ | DataTables-coupled; class-backed (`Table.php`) |
| empty-state | `elements.empty-state` | elements | 🟡 | Nothing-here-yet block: `icon` (round muted) or `image` (undraw file from dist/images/svg), `title` (16 / 600), `description` or default slot (12 muted hint), `actions` slot (CTA). `compact`: left-aligned single row inside a list or card. Done: report empty lists (milestones, goals, status updates), plugin store empty states. `undrawSvg` stays for illustrations that are not empty states (project type picker, help pages) |
| info-tip | `elements.info-tip` | elements | 🟡 | (?) button that explains the thing next to it: `text` (escaped), `label` (aria, default "More information"). Own tippy on hover, focus AND tap (works on touch, where `data-tippy-content` tooltips are off), text also in an sr-only span via `aria-describedby`. Slot (optional): words that are part of the button and open it too ("Where's my key?"). Done: the 6 `fa-question-circle-o helperTooltip` icons (linked-milestone headers, project checklist) |
| date-info | `elements.date-info` | elements | ⬜ | relative-time |
| statistic / code | `elements.statistic` / `elements.code` | elements | ⬜ | |
| steps | `navigation.steps` | navigation | 🟡 | Where you are in a multi-step flow: `steps` (labels, or `label`/`href`/`description`), `current` (1-based; past the end = all done), `orientation` horizontal/vertical, `variant` `on-color` (opt-in: white text and dots, bigger labels, for a coloured or gradient background; the sign-up's left panel), `label` (aria). Numbered dots joined by a line, done = check (finished steps with `href` link back), current = accent ring + `aria-current="step"`. Labels 12 / 600. Done: invite onboarding (`x-auth::onboardingProgress` composes it). Left: project checklist (`.progressWrapper`, has its own sub-task popovers) |
| breadcrumbs / pagination | `navigation.*` | navigation | ⬜ | |
| progress | `feedback.progress` | feedback | 🟡 | Progress bar on the existing `.progress` look with the ARIA progressbar contract: `value` (0–100, clamped), `tone` default (theme gradient)/info/warning/danger, `color` (custom bar colour, milestones), `size` default/sm (6px), `label` (accessible text, default "N% complete"), `showLabel` (12px muted line under it). Done: project cards, milestone cards, Blueprint boards, goal board + goal dashboard. Left: step bars (`.progressWrapper`: checklist, onboarding, import) and the milestone overview table |
| alert | `feedback.alert` | feedback | 🟡 | Message inside the page (not a toast, not a card): `tone` info/success/warning/danger (warning + danger use `role="alert"`, the others `status`), `title`, `icon` (tone default, '' for none), `dismissible`, `actions` slot. Done: project integrations mute notice |
| details-list | `elements.details-list` (+ `.item`) | elements | 🟡 | Read-only facts: `items` (label => escaped value) or `.item label="…"` rows with markup; `layout` stacked (side panels) / inline (label column). Labels 12 / 600 upper muted, values 14 |
| skeleton / loading / indicator | `feedback.*` | feedback | ⬜ | `loader`/`loadingText` exist on master |
| page-header | `layout.page-header` | layout | 🟡 | Header card at the top of a page: `icon` (omit for none), `eyebrow` (prop, escaped, or slot), default slot = the `<h1>` title, `switcher` slot (a `subjectSwitcher` instead of the h1; define it inside an `@if` to fall back to the title), `status` slot, `actions` slot (right cluster: meta, buttons, `header-menu` ⋮). Fires the four `before/afterPageHeaderOpen/Close` hooks on every page (they take the page's name). **Browser tab title** (2026-12): the first page header on a page names the tab, "<page name> · <project> · <site name>" (`Leantime\Core\UI\PageTitle`, built in the `Header` composer; the project only on project pages, the company's site name when set). The page name is the heading's text, or the switcher's parent crumb ("To-Dos"), or the `title` prop when the tab should say something else. `visuallyHidden`: the header is there for screen readers and the tab title only (My Work, Project Hub: pages whose look has no header card); the h1 stays the page's one h1. Done: all 59 core page headers. The old flat `x-global::pageheader` is DEPRECATED (no core callers; plugin releases still use it): remove in the release after 3.12 |
| content-box | `layout.content-box` | layout | 🟡 | The page's content box (`.maincontentinner`), optionally split into `left` sidebar / main (default slot) / `right` sidebar. No sidebars → the plain `.maincontentinner` (same markup, so its ~120 CSS rules keep applying). Sidebars: grey `--content-sidebar-bg` (theme token), padding `--box-padding`, a divider that resizes them (drag, arrow keys ±16px, Home/End, double-click = default; `core/contentBox.js`, delegated, fires `resize` so calendars/DataTables re-measure). Props `id` (the box's HTML id; also remembers widths per user in the UI state store: `content-box_{id}_left|right`, dot-free, clamped 160–800px), `leftWidth` (260), `rightWidth` (300), `resizable`, `collapsible` (a button on each divider hides its sidebar, remembered as `content-box_{id}_left|right_collapsed` = `closed`; below the stack breakpoint collapsible sidebars don't stack, they start hidden and open over the main content, not remembered; Escape / a click outside closes), `stack` (`lg` stacks below 1200px), `mainClass`. Below 992px sidebars stack. Sidebars: To-Do list view (list | detail), My Calendar (calendars | calendar), Docs (contents | document | details, collapsible). Every core content box uses it (70 boxes; the legacy `Canvas/showCanvasTop` is unused), and so do the plugins (plugins#130) |
| period picker | `periodpicker` | navigation | 🟡 | Choosing a period. `variant`: **`dropdown`** (default, the reports: one pill with the preset and its range, a menu of quarter presets + custom range; needs `period`, `url`, optional `hxUrl`/`target`/`hints`; `url` and `hxUrl` may carry their own query, which is kept), **`stepper`** (`‹ Dec 7 – 13 ›`: one period back or forward; `from`, `to`, `prevUrl`, `nextUrl`; a missing URL is a limit and disables that arrow; `unit` week/month/quarter names the arrows; with `calendarUrl` the dates open the calendar), **`calendar`** (a pill with the range opening an inline calendar; picking a day goes to `calendarUrl` with `{date}` → Y-m-d; `min`/`max` grey out days outside the window). Range text: `Dec 7 – 13`, `Nov 30 – Dec 6`, `Dec 28, 2026 – Jan 3, 2027`. Where it goes: the page header's `actions` slot (right = what about it), before settings ⚙ and ⋮. Done: reports (dropdown). Next: Weekly Planner (stepper, this week and next), My Timesheets (stepper + calendar, any week) |
| selectable | `selectable` | forms | 🟡 | Pick one (or several, `type="checkbox"`) from big tiles: `name`, `id`, `value`, `label` (names the choice for screen readers), `selected` (`'true'`), default slot = what the tile shows. The radio is visually hidden, not `display:none`: Tab reaches it, arrow keys move the choice, and the tile shows the focus ring. Wrap a set in `role="radiogroup"` with an `aria-label`. Opt-in `class="selectable--row"`: a full-width row with a check on the right; in the slot an icon or swatch, then `.selectable-title` and an optional `.selectable-desc`. Done: sign-up set-up screens (row), own account (theme, light or dark, font, colours) |
| inline-edit | `forms.inline-edit` | forms | ⬜ | A field that looks like text until it is clicked (`.secretInput`: due dates, planned hours, milestone dates) |
| file-upload | `forms.file-upload` | forms | ⬜ | The 6 Bootstrap `fileupload` blocks and the background picker |
| pick-list | `forms.pick-list` | forms | ⬜ | Tick several people or projects (users, API keys, project team, LDAP import) |
| color-picker | `forms.color-picker` | forms | ⬜ | `.simpleColorPicker` fields (calendars, milestones) |

### Domain-specific
| Component | Tag | Status | Notes |
|---|---|---|---|
| ticket-card | `tickets::ticket-card` | ⬜ | **= the tile from `refactor/card-column-components`** |
| ticket-column | `tickets::ticket-column` | ⬜ | **= `column` from `refactor/card-column-components`** |
| hx | `hx` | 🟡 | Mount of a part that loads itself (`for` an HxComponent, or `endpoint`). `near` = once, shortly before it comes into view and before printing, for rows and cards a page has many of; `tag` (`span` inside a line); slot = placeholder of the final size instead of the loading shape; `loader="none"`; `:indicator="false"` |
| milestone-card | `tickets::milestone-card` (+ `tickets::milestone-progress`) | 🟡 | Milestone as a card: `title`, `href` (null = plain name, for a milestone that doesn't exist yet: the import preview), `due`, `percentDone`, `color` (hex, with or without `#`), `noText`; `progress` slot replaces the due/percent/bar block (the hx partial wraps it in its `progress` fragment), default slot = content under the bar. `milestone-progress` is the due line + percent + `feedback.progress`; `loading` keeps its place until it arrives. `tickets::milestone-card-loader` (`milestoneId`, `title`) is the same card before its progress is there: it loads the rest shortly before it comes into view (`<x-global::hx near>`). Leave out `title` where the milestone can be from another project. Not for the idea wall, which counts every `.ticketBox` as an idea. Done: `tickets::partials.milestoneCard` (all hx milestone cards) |
| project-card | `projects::project-card` | ⬜ | |
| way | `connector::way` | ✅ | One way to bring data in or take it out, on Import & export: `title`, `image` (a drawing from dist/images/svg), `best` (after "Best if"); `picture` slot replaces the drawing, `action` slot = the button or a form, at the bottom so a row lines up |
| comments list | `comments::list` | ⬜ | HxController-backed |

## Card naming resolution (decided)

- `elements.card` = the glass **content-box** that replaces `.maincontentinner`.
- The small **tile** I shipped on `refactor/card-column-components` becomes `tickets::ticket-card`.
- My `column` becomes `tickets::ticket-column`.
- `refactor/card-column-components` is **superseded** — its work folds into the above; the
  Logic Model board will consume `tickets::*` + `elements.card`.

## Branch landscape (reference only — DO NOT merge)

| Branch | Age | Use as | Verdict |
|---|---|---|---|
| `feature/ui-components` | fresh (Feb 2026) | richest reference: daisyUI theme, full category layer, 11/12 P0, domain cards, JS modules | reference; broke features as a big-bang — harvest APIs, don't merge |
| `refactor/table-component` | ~2024 | **best forms/table/form-field + prop IDL + `Table.php`** | reference |
| `selectsComponentUpdates` | Jan 2025 | superset forms incl. chip/datepicker/select + 113 call-site examples | reference |
| `feature/leantime-design-tokens` | 2024 | daisyUI theme + Material-3 palette token values | reference (for design phase) |
| modal line (`feature/modal-component`) | 2024 | `<dialog>` + hash-routed global page-modal pattern | reference (rebuild on HxComponent) |
| `refactor/javascript-to-modules-…` | 2024 | full domain-JS ESM conversion (still pending eventually) | reference |
| `feature/card-component`, `feature/table-component`, `left-nav-design-fix`, `file-component`, `button/text-input/checkbox-radio-component`, `commentsComponent` | 2024 | stale/subsumed | reference at most |

## JS-backed component pattern (the standard)

Copy **Tiptap** (`public/assets/js/app/core/tiptap/index.js`) — the only widget already correct:
- markup carries a `data-lt-*` initializer attribute (never an inline `<script>`),
- one central **idempotent registry** per widget type (`WeakMap`, `data-…-initialized` guard),
- wired to **`htmx.onLoad`** (init on first paint + every swap) and, where teardown is needed,
  `htmx:beforeSwap`/`htmx:afterSwap`,
- heavy bundles lazy-loaded via `Template::requireComponents([...])` / `needsComponent()`.

This fixes the SlimSelect / Chosen / jQuery-UI-datepicker / tabs / inlineSelect bug where
inline `jQuery(document).ready` init runs only on first paint and breaks after HTMX swaps.

## ⚠️ Gotcha: no double-quotes inside a component attribute value

Blade parses **component** attributes more strictly than plain HTML. A `"` inside a `{{ }}`
expression within an attribute value terminates the attribute early and breaks the tag —
even though the same markup works as a raw `<a href="...">`. So when migrating:
- `href="{{ $x["key"] }}"` → use `{{ $x['key'] }}` (single-quote the array key), or `:link="$x['key']"`.
- `href="{{ BASE_URL . "/path/$id" }}"` → use `link="{{ BASE_URL }}/path/{{ $id }}"` (Blade interpolation).
- `class="{{ $c ? "a" : "b" }}"` → single-quote the strings, or compute in `@php`.
Run the brace/quote-aware scan (forms.button opening tags with a `"` inside any `{{ }}`) after any
button migration batch — `view:cache` does NOT catch these (they fail at render, not compile).

## ⚠️ Gotcha: no legacy `<?php echo ?>` / `<?= ?>` inside a component attribute value

Raw PHP echo tags work in a plain `<input placeholder="<?php echo … ?>">` (PHP executes at render),
but Laravel's **component-tag compiler** treats a non-bound attribute value as a *literal string*, so
`<?php … ?>` inside a `<x-…>` attribute does NOT reliably execute. **Leave such inputs RAW** (or first
modernize the echo to `{{ … }}` / `{!! $tpl->escape(…) !!}` in a separate step, then migrate). Found in
`Auth/userInvite` (placeholders use `<?php echo $tpl->language->__('…') ?>`) — deferred. Scan migrated
tags for `<?php` / `<?=` before committing.

## Per-component playbook (repeatable)

1. Read what the primitive renders today (classes, JS hooks, every call-site shape).
2. Build the **no-op** component under the right category, full prop IDL, mapping to today's classes.
3. `php bin/leantime view:cache` + `vendor/bin/pint --test` (syntactic gate).
4. Migrate a **small pilot** batch of call-sites; **Playwright before/after** to prove zero visual diff.
5. Migrate the rest in batches, re-verifying; commit per batch.
6. Update this tracker (status, gotchas, call-site count migrated).

## Button migration — deferral backlog (handle in later passes)

The no-op migration deliberately defers buttons it can't migrate without changing the rendered
class set / behavior. Categories found (to revisit, some need a design decision):
- ~~**`class="button"` (not `btn`)**~~ — DONE (#3563): a CSS audit found `.button` has **no rule at
  all**; `input[type='submit']` is styled by the `.btn-primary` element-selector group (forms.css:313), so
  these 44 submits already render as primary buttons. Migrated all 44 to
  `<x-global::forms.button tag="input" inputType="submit" contentRole="primary">` (no-op). Also cleaned up a
  few pre-existing duplicate `class="button" class="button"` attrs. **Follow-up:** ~16 are `del*` confirmation
  submits that look primary today — candidates for `state="danger"` in a later semantic pass (a visual change,
  not a no-op).
- ~~**Unstyled `<input type="submit">`** (no class)~~ — DONE (#3564, round 2): NOT a design change after all —
  `input[type='submit']` is in the `.btn-primary` element-selector group (forms.css:313), so bare submits
  **already looked primary**. Migrated to `contentRole="primary"` (~30 of them). **Intended visual no-op**, not
  strictly byte-identical: the component adds the shared `.btn` base (`input.btn { vertical-align: top; … }`)
  which a bare submit lacked — imperceptible, but worth stating precisely.
- **Unmapped btn variants** — `btn-sm`/`btn-lg` (vs Leantime `btn-small`/`btn-large`),
  `btn-danger-outline`, `btn-circle`, `btn-inverse`, `btn-file`. Add mappings (after confirming CSS) or keep deferred.
- **role+state combo** (`btn btn-default btn-success`) — component currently emits one color; allow coexistence.
- ~~`<a onclick>` without `href`~~ — DONE: component emits `href` only when `link` is set; migrate these by omitting the `link` prop.
- **dropdown-toggle / data-toggle / fileupload / span.btn** — handled in the dropdown / file-upload / later phases.

## Text-input migration — scope & defer rubric

`forms.text-input` is a **thin no-op**: it emits a plain `<input>` with today's class (default = no
class) and passes all attributes through; the label/validation IDL props are declared but not rendered
(a wrapper would change markup — that's the design phase). Pass the **HTML-native `type=`** (it is a
declared `@prop`, so Blade extracts it from the attribute bag — emits exactly one `type`, never a duplicate).

- ✅ **Migrate (146 done in PR #3558; more in follow-ups):** standard inputs (bare), headline title inputs
  (`main-title-input` → `variant="headline"`), search inputs. Map source class → `variant`; any extra
  non-variant class (tw-utilities, `pull-left`, …) passes through `class=`.
  **`.form-control` AND `.input` → bare** (NOT variants): both are pure Bootstrap cruft — forms.css element
  selectors override `.form-control`, and `.input` has *no backing CSS rule at all*; a bare input renders
  identically (the entry-page width that `.form-control` gave comes from `.regpanelinner input{width:100%}`).

### Variant taxonomy (evidence-backed — 4-agent CSS audit)
Only visually-distinct treatments earn a variant. Verdicts:
| variant | class | real? | what it actually is |
|---|---|---|---|
| `headline` | `.main-title-input` | ✅ | large 24/26px (`--font-size-xxxl`) title font + `box-shadow:none`; keeps border/bg |
| `large` | `.input-large` | ✅ (width-only) | fixed `width:210px` — forms.css never sets width, so it survives |
| `small` | `.input-small` | ✅ (width-only) | fixed `width:90px` |
| `ghost` *(planned)* | `.secretInput` | ✅ | inline-edit "looks like text until touched": transparent, no border/shadow, hover/focus reveal box. Pending its async-save JS migration. |
| ~~`form`~~ | `.form-control` | ❌ removed | overridden by forms.css element selectors |
| ~~`legacy`~~ | `.input` | ❌ removed | no `.input` CSS rule exists anywhere |
- ⛔ **Leave RAW — do-not-touch signals** (JS-coupled; breaking these regresses behavior):
  - **dates**: use `forms.date-picker`. Still raw: inline-edit dates (`.duedates .quickDueDates
    .secretInput`), the week picker (`.week-picker`) and the milestone dialog.
  - **tags**: use `forms.tags` (its hidden input keeps the field's old `name`/`id`, e.g. `#wikiTagsInput`).
  - **inline-edit / async-save**: `.secretInput`, `.asyncInputUpdate` (+ `data-label` / `data-id`).
  - **color**: `.simpleColorPicker`.   **honeypot**: `.ohnohoney`.
  - **JS grids / clone-templates**: `.hourCell` (timesheet grid), `.sorter` + `name`/`id` clone markers
    like `XXNEWKEYXX` or pipe-keyed `name="new|GENERAL_BILLABLE|…"`.
  - **dynamic `class`/`id`** built with `{{ }}` / `{!! !!}` (can't statically classify → defer).
  - **legacy `<?php echo ?>` / `<?= ?>` in an attribute value** (see gotcha above).
  - **any inline `onchange` / `onblur` / `onkeyup` / `oninput` / `onfocus` handler**.

## Select & dropdown phase — plan

Covers every `<select>`, every colored value-picker "chip", and every Bootstrap menu/nav dropdown in
`app/Domain/**` **and** `app/Plugins/**`. Inventory last refreshed **2026-10-09**.

### Decisions (made)
- Enhanced selects standardize on **SlimSelect v2 (npm `slim-select`)**; **Chosen is removed** entirely.
- The legacy plugin `.tpl.php` pages are **converted to Blade** as part of this phase.
- Chips persist uniformly over **JSON-RPC** (no more `$.ajax PATCH /api/{x}canvas`, no double writes).
- **Native by default**: `forms.select` renders a plain `<select>`; enhancement is opt-in (`enhanced`).
- **Canvas dialog status/relates keep their icons.** #3776 made the Goalcanvas dialog plain native and
  dropped the icons to stop mismatched side-by-side styling; P2 restores them as server-rendered icon
  options on an `enhanced` select (consistent look *and* icons). Same treatment for Canvas, Blueprints,
  Logicmodel and StrategyPro dialogs.

### Inventory (2026-10-09)
| Thing | Count | Notes |
|---|---|---|
| `<select>` | 171 (123 core / 48 plugins; 147 Blade, 20 `.tpl.php`, 3 echoed from `register.php`) | 19 `.chosen(` inits (blanket sweeps `.ticketTabs select`, `#projectdetails select`, global `.project-select` in `menuController.js:35` that also hits ticketFilter's SlimSelect); 15 live `new SlimSelect` (vendored **v1** — ticketFilter's v2 `settings.placeholderText` is silently ignored today); 13 inline `onchange`; 8 option lists built by PHP `echo`/`sprintf` |
| Chips (status · priority · milestone · user/avatar · sprint · effort · relates) | ~54 in 21 files (4 `.tpl.php`) | 25 build their `<li>`s by PHP string concat; **5 incompatible `data-value` grammars**; 5 copies of `initUserDropdown`, 4 of `initStatusDropdown` (tickets/canvas/blueprints/goalcanvas/ideas controllers); canvas binders `body.on` **stack** on re-init; `initStatusDropdown` does `removeClass()` wholesale; HTMX-rendered `partials/ticketCard` is never re-bound; to-do widget status is **written twice** (`hx-post` + RPC) |
| Bootstrap menus/nav | 180 `dropdown-toggle` in 74 files (8 `.tpl.php`) | 6 DOM shapes (see variants); 8 files still hand-roll `header-title-dropdown`; 3 menus built as JS strings (Files uppy ×2, `Widgetcontroller.js` duplicating `moveableWidget.blade.php`); no Escape / close-on-swap anywhere |
| Existing components | — | `dropdownPill` = the chip, **0 call-sites**, duplicate-`class` bug → delete. `inlineSelect` = 3 plugin sites (Implementationintentions), inline non-`htmx.onLoad` script → replace. `subjectSwitcher` (10) = keep. `periodpicker` = the HTMX-correct model. `selectable` = radio tile, see P1 |
| Dead code | — | `Tickets/submodules/additionalFields.blade.php` (0 refs), 8× `new SlimSelect({select:'#searchCanvas'})` (no such element), `#themeSelect` chosen init, `goalCanvasController` chip binders (never called), `Billing/subscriptions_old.tpl.php` (0 refs) |

### Which component do I use? (the line, drawn once)
The header sprint/board switcher, the group-by button and the ⋮ menu all share one mechanism (Bootstrap
`dropdown-toggle` + `dropdown-menu`). They differ only in what the trigger looks like and what picking an
item **means**. Decide by meaning; the variant follows from the trigger shape and is cosmetic.

| Picking an item… | Component | Examples |
|---|---|---|
| is submitted with a form (it is a `<select>`) | `forms.select` | ticket type, client, role, timezone, ticket-filter multi-selects |
| **persists a field on an entity now**, toggle shows the current value in color | `forms.chip` | status, priority, milestone, assignee, sprint, effort, relates |
| **navigates to another subject** (page title changes) | `subjectSwitcher` (composes `actions.dropdown variant="subject"`) | sprint switcher, board switcher on canvases/wiki/ideas, "All Notes ▾" |
| **changes how the current subject is viewed** (one item active) | `actions.dropdown variant="filter"` | group-by, Day/Week/Month, status filter, list/kanban toggle, search type filter |
| **runs a command** on the thing | `variant="menu"` (row/card ⋮) / `variant="header-menu"` (page-header ⋮) | edit / delete / export / print |
| **creates something** | `variant="button"` | "New ▾" |
| opens a **panel** of inputs, not a list | `variant="panel"` | invite link, share URL, recurring-task form, kanban view menu, news/notifications, tags popover |

Tells: `data-value` on items + a `label-*`/color on the toggle → chip. `nav-header` + edit/delete links →
menu. `btn-group.viewDropDown` → filter. `header-title-dropdown` → subject. Gray areas: the ticketHeader
sprint switcher navigates *and* writes `#sprintSelect` → stays `subjectSwitcher` (the hidden-input write is
the item's own `onclick`). `projectHub` uses `header-title-dropdown` but is a client **filter** → `filter`.

### HTMX contract (`forms.select`, `forms.chip`)
1. **`hx-*` lands on the `<select>` itself** — `$attributes` merge onto the control, no wrapper in between,
   so `hx-trigger="change"`, `hx-include`, `hx-vals` behave exactly as raw markup.
2. **Enhanced selects still fire native `change`** on the underlying `<select>` (SlimSelect v2 does this;
   verify on a test page in P2, and re-dispatch from `afterChange` if it ever doesn't).
3. **Survives swaps**: the select registry inits on `htmx.onLoad` (first paint, every swap, nyroModal
   content via `modals.js:47`) and destroys instances inside the target on `htmx:beforeSwap`. No inline
   `<script>` init anywhere.
4. **Chips are delegated** (document-level click), so HTMX-rendered chips work without re-init. After a
   save the chip emits `lt:chip:changed` (bubbles); consumers can `hx-trigger="lt:chip:changed from:body"`.
   `form` mode fires `htmx.trigger(hiddenInput, 'change')`. `adapter="none"` + `hx-post` on options = pure
   HTMX persistence — **never both** (that is today's to-do double write).
5. `hx-*` attribute sets are part of every before/after diff.

### Components
**`forms.select`** (+ `forms.select.option`, `forms.select.optgroup`) — no-op `<select {attrs}>{slot}</select>`,
or renders `:options` when there is no slot. Extra classes pass through (`span11`, `tw-w-full`,
`user-select`; `form-control` too until audited for selects).

| Prop | Default | Renders |
|---|---|---|
| `name`, `multiple`, `disabled`, `required` | — | declared so Blade emits exactly one |
| `value` | null | selected option(s) in `:options` mode |
| `placeholder` | '' | `data-placeholder` (enhanced) |
| `enhanced` | false | `data-lt-select` |
| `search` | auto | `data-search` (auto = >10 options; replaces Chosen `disable_search_threshold:10`) |
| `allowDeselect` / `closeOnSelect` | false / true | `data-*` |
| `options` | [] | `[v => label]` or `[v => [label, icon, color, colorClass, image, selected, disabled]]` |
| `variant="card"` + `leadingVisual` | '' | with `enhanced`: the field as a card, the icon in a tile and the picked text in bold; the open list gets `lt-select-card-list` (the to-do in Edit Time) |
| `labelText`, `caption`, `validationText/State`, `scale` | '' | declared, not rendered (design phase; `forms.field` carries label + help) |

`.option`: `value`, `selected`, `disabled`, `icon`, `color`, `colorClass`, `image` → `data-icon/-color/-class/-image`,
turned into SlimSelect v2 `html` by the registry. Replaces the "empty `<select>` filled by JS
`data:[{innerHTML}]`" canvas-dialog pattern with server-rendered options. `.optgroup`: `label`.

**`forms.chip`** (+ `forms.chip.option`) — byte-identical to today's chip markup (classes/ids
`{type}Dropdown`, `{type}DropdownMenuLink{id}`, `.label-*`, `priority-bg-*`, `nav-header border` kept, so
kanban drag/drop, `colorTicketBoxes()` and `.nyroModalCont .ticketDropdown` CSS keep working), plus
`data-lt-chip="{adapter}" data-entity-id data-field [data-canvas-type]` on the wrapper and
`data-current-class` on the toggle.

| Prop | Values |
|---|---|
| `type` | status · user · milestone · effort · priority · relates · sprint |
| `adapter` | ticket · canvas · goal · idea · form · none |
| `entityId`, `field` | id; column (`status`, `editorId`, `milestoneid`, `storypoints`, `priority`, `sprint`, `relates`, `author`, `box`) |
| `value`, `label`, `colorClass`, `color`, `image` | current selection + visual |
| `textColor` | text on `color`. Empty (default): picked per hex fill by `Core\Support\ColorContrast::labelTextColor` — `grey-text-color` (dark) on light fills, `dark-grey-text-color` (white) on dark ones, whichever contrasts more; non-hex fills keep the CSS text colour |
| `header`, `align` (end → `pull-right`), `canvasType`, `name` (form mode → hidden input) | |
| `sharedMenu` | a name: chips with this name share one printed menu, for pages with hundreds of rows (the to-do table). Rules below |

**Shared menus** (`shared-menu="status-12"`): the first chip with a name puts its choices in the `chip-menus` stack; the
others print an empty menu that `core/chips.js` fills just before it opens. Two rules, or the menus stay empty or wrong:
- The page prints `@stack('chip-menus')` once, **after** the rows and inside the content that a refresh replaces.
- One name = exactly the same choices. Choices that differ per project need the project in the name (`status-{projectId}`);
  a chip that leaves a choice out (a milestone's own) gets no name.

`.option`: `value` (**raw key only** — retires all 5 grammars), `label`, `colorClass`, `color`, `textColor` (same rule; sent as `data-text-color` so a pick recolours the chip's text too), `image`. Admin
free-text status classes are validated `^[A-Za-z0-9_-]+$` at render (fallback `label-default`).
Thin domain wrappers hold the option loops copy-pasted ~54×:
`tickets::chip-{status,priority,effort,milestone,user,sprint}` (effort/priority labels rendered server-side →
JS label maps go away), `blueprints::chip-{status,relates,user}` (shared by Canvas/Blueprints/Logicmodel/
Goalcanvas/StrategyPro/Whiteboards via `adapter` + `canvasType`), `ideas::chip-status` (field `box`).

**`actions.dropdown`** — variant = today's DOM shape (as built in P4; `.item`/`.header`/`.divider` sub-components were dropped — raw `<li>` items are already uniform):

| `variant` | wrapper → trigger → menu |
|---|---|
| `menu` (default) | `div.inlineDropDownContainer` → `a.dropdown-toggle.ticketDropDown > i.fa-ellipsis-v` → `ul.dropdown-menu` |
| `header-menu` | `span.dropdown.dropdownWrapper.headerEditDropdown` → `a.dropdown-toggle.btn.btn-transparent` → `ul.dropdown-menu.editCanvasDropdown` |
| `filter` | `div.btn-group.viewDropDown` → `button.btn.dropdown-toggle` → `ul.dropdown-menu` |
| `button` | `div.btn-group` → `.btn.btn-primary.dropdown-toggle` + caret |
| `panel` | bare `div` → `a.dropdown-toggle` → `div.dropdown-menu` — popovers with content (inputs, tabs, htmx) and menus whose trigger brings its own look (head menu, round buttons); `keep-open` stops inside clicks closing it |
| `subject` | `span.dropdown.dropdownWrapper` → `a.dropdown-toggle.header-title-dropdown` (used by `subjectSwitcher`) |

Props (built): `variant`, `label` (raw trigger HTML) or `trigger` slot (its attributes — `data-tippy-content`,
`hx-*`, `preload`, `href`, extra `class` — go on the trigger), `icon` (⋮ variants), `href`, `as` (wrapper tag, e.g.
`li` in the head menu), `menuAs` (`div` menu for a filter holding a form), `triggerClass`, `menuClass`, `menuId`,
`menuStyle`, `keepOpen`, `ariaLabel`, `floating`, `keyboard`. Wrapper attributes pass through. Escape/outside-click/arrow handling is
Bootstrap 2.3's own, so there is no `core/dropdown` JS — except what `core/menus.js` adds (below).

`menu` / `header-menu` triggers carry `aria-haspopup` + `aria-expanded` (kept current by `core/menus.js`) and, when
icon-only with no `ariaLabel`, the name "Actions". Opt-ins: `floating` positions the menu against the window (so a
dialog or scrolling box can't clip it; flips up when there's more room above, follows the trigger on scroll);
`keyboard` adds ArrowUp/ArrowDown/Home/End between the menu's items, Escape to close and refocus the trigger, and Space
on radio/menuitem/button items — for menus that aren't `role="menu"` (they mix headings, text and items).

### JS modules (IIFE on `leantime.*`, added to `compiled-app` after `app.js`)
- **`public/assets/js/app/core/select/index.js`** — Tiptap-style registry: `leantime.select.{init, get,
  refresh, destroy, destroyWithin}`; `select[data-lt-select]:not([data-lt-select-ready])`; WeakMap; builds
  v2 `html` from `data-icon/-color/-class/-image`; class swap on `.ss-main` for `colorClass` options
  (replaces `projectsController.initSelectFields`); `refresh()` for Timesheets project→ticket filtering
  (native `hidden` options) and project-settings status-row cloning. `htmx.onLoad` + `htmx:beforeSwap` +
  modal-close teardown in `modals.js`. Lib: `slim-select@^2` replaces `public/assets/js/libs/slimselect.min.js`
  in `compiled-global-component`; CSS `~slim-select/dist/slimselect.css` in `main.less`.
- **`public/assets/js/app/core/chip/index.js`** — one delegated click handler on
  `[data-lt-chip] .dropdown-menu a[data-value]`; adapters (extensible via `leantime.chip.registerAdapter`):
  `ticket` → `Tickets.Tickets.patchTicket {id, values}`, `canvas` → `Blueprints.Blueprints.patchCanvasItem
  {id, params, canvasType}`, `goal` → `Goalcanvas.Goalcanvas.patchGoalItem`, `idea` → `Ideas.Ideas.patchIdeaItem`,
  `form` → hidden input + `change`. Updates text/class (via `data-current-class`)/color/avatar, growls, emits
  `lt:chip:changed`; `ticketsController` listens once for kanban side effects (`moveCardToSwimlane`,
  `priority-border-*`).
- ~~`core/dropdown/index.js`~~ — not needed: Bootstrap 2.3's data-api already closes on Escape and outside click,
  and a swapped-out menu takes its `.open` wrapper with it.
- **`public/assets/js/app/core/menus.js`** (`leantime.menus.{announce, place}`) — all delegated from `document`: keeps
  `aria-expanded` current, places `[data-lt-dropdown-float]` menus, keyboard for `[data-lt-menu-keys]` menus, Escape on a
  closed trigger closes the dialog it is in (Bootstrap 2 would reopen the menu), returns focus after an htmx pick inside a
  menu, and reads out `data-lt-announce="…"` from swapped content through one polite live region (`#lt-live-region`).
- **Dialogs** (`core/modals.js`): every nyroModal gets `role="dialog"`, `aria-modal`, `aria-labelledby` (the
  `actions.modal-header` title's id), focus into the dialog on open (its `[autofocus]` or title), Tab kept inside, and
  focus back to what opened it on close.

### Phases (one PR each)
| # | Repo | Scope |
|---|---|---|
| **P1** native select (no-op) | core | `forms.select` shell only (options stay as the slot — `.option`/`.optgroup` arrive with P2's icon options, when something needs them); migrate **every** core Blade select incl. `hx-*`, inline `onchange`, and the Chosen/Slim-enhanced ones (identical markup → existing inits still bind; P2 then only adds `enhanced`). Option lists built by `@php` echo / `sprintf` stay untouched inside the slot. Plugins + `.tpl.php` + `register.php` wait for P5/P6. Delete `additionalFields.blade.php`. |
| **P2** enhanced select, drop Chosen (**visual change**, isolated) | core | slim-select v2 + `core/select`; migrate 15 Slim + 19 Chosen sites; **canvas dialogs (incl. Goalcanvas) get server-rendered icon options back**; remove dead `#searchCanvas`/`#themeSelect` inits, `menuController` global `.project-select`, ticketFilter duplicate `multiple`; rewrite `.ss-*` CSS for v2 (`forms.css:144-154,1205-1266`, `slimselect.leantime.css`); delete Chosen from `package.json`, `webpack.mix.js`, `main.less:21,31`, `css/libs/jquery.chosen.css`, forms.css `.chosen-*`, `accessibility.js` chosen block; update `TimesheetCest` selectors. |
| **P3** chips | core | add `@api` to `Blueprints::patchCanvasItem` + `Goalcanvas::patchGoalItem` (enforced by `Jsonrpc::isApiMethod`); `forms.chip` + wrappers + `core/chip`; migrate the 17 Blade chip files (un-concatenate PHP-echo option lists); drop the to-do `hx-post` double write; delete all 5 controllers' `init*Dropdown` + ~74 template calls + REST-PATCH paths; fix `ticketsController.js:~1377` selector; delete `dropdownPill`. |
| **P4** menus | core | `actions.dropdown` + `core/dropdown`; migrate core menus (hand-rolled subject switchers → `subjectSwitcher`, ⋮, filters incl. Search + kanbanViewMenu, split buttons, panels, headMenu); server-render the `Widgetcontroller.js` shell; drop vestigial `data-toggle` in `onboardingProgress`. Defer Files uppy JS-string menus, icon-picker, projectSelector inner. |
| **P5** `.tpl.php` → Blade port (markup-identical) | plugins | StrategyPro, Whiteboardscanvas, PgmPro, Llamadorian pages; `Billing/subscriptions` (check routing); delete `subscriptions_old`; `register.php` selects → rendered partials; fix Whiteboards `canvasName` casing. Core: pointer bump. |
| **P6** plugin migration | plugins | Apply all four components across `app/Plugins/**` Blade (incl. ported pages, 3 `inlineSelect` sites, PgmPro `resourceAllocation`, colorChosen). Core: pointer bump. |
| **P7** cleanup | core | delete `inlineSelect`, leftover dead JS, REST `patch` in `Api/Controllers/Canvas.php`/`Goalcanvas.php` if no external callers; final tracker update. |

Order: P1 → P2 → P3; P4 can run in parallel with P2/P3; P5 after P1–P4; P6 after P5; P7 last. Plugin
PRs branch from the plugins repo's default branch.

Port recipe (P5): create `X.blade.php` and delete `X.tpl.php` in the same commit; `@extends($layout)` /
`@section('content')`; drop `defined('RESTRICTED')` and `$tpl->get()`; `$tpl->e()` → `{{ }}`, `$tpl->__()` →
`__()`, `echo "<li…"` → `@foreach`; keep inline scripts for P6 to clean. Both attribute gotchas above apply.

### Defer rubric (stays raw)
Selects with inline handlers beyond `submit()`/`location.href`; option lists built by PHP concat or
`sprintf` over a `dispatchTplFilter` format (Timesheets `showMy` is a plugin extension point — migrate the
shell only); radio-item menus (raw slot); `<?php echo` in attributes (modernize first); JS-string menus.

### Risks
| Risk | Mitigation |
|---|---|
| Kanban drag/drop + `colorTicketBoxes()` read chip classes / `a[data-value^=…]` | classes/ids byte-identical; one selector updated in P3; Playwright kanban drag |
| Chosen→Slim and Slim v1→v2 restyle (~34 sites) | isolated in P2 with screenshot review |
| Timesheets project→ticket filter used Chosen DOM | native `hidden` options + `refresh()`; `-g timesheet` |
| projectsController colorChosen clone/destroy | `refresh()` after clone; add-status-row check |
| `canvasType` allowlist per board | wrappers pass it explicitly; one status change per board type |
| Plugin submodule branch state | plugin PRs from default branch; core bumps pointer after merge |

### Verification (per PR)
`php bin/leantime view:cache` + the quote/`<?php`-in-attr scan; Pint, PHPStan, `npm run build`; Playwright
before/after `outerHTML` of `select, .ticketDropdown, .dropdown, .btn-group, .inlineDropDownContainer`
(incl. `hx-*`) on showAll, showKanban, showList, ticket modal, dashboard, roadmap, timesheets/showMy,
project settings, users/editOwn, goal/lean canvases, ideas, wiki, search, plus StrategyPro/Whiteboards/PgmPro
pages; no-op PRs must match apart from added `data-lt-*`, P2 gets screenshots. Behavior: one RPC call per chip
change (showAll, kanban, to-do widget, ticket modal, a canvas board); kanban drag; Escape and swap-close;
one HTMX select end-to-end. Codeception `-g timesheet`, `-g api`, `-g ticket`, `-g user`.

## Progress log

- _Phase 0_: tracker created; `feature/componentization` branched off master; card-naming resolved.
- _button_: no-op `forms.button` built + 2 correctness fixes (native button-type, no default color).
- _button pilot_: `Auth/login` migrated; Playwright before/after = byte-identical (proven).
- _button batch 1_: ~65 plain buttons migrated across 46 core form/admin/CRUD templates (9-agent
  fan-out, disjoint files); ~70 deferred per the backlog above. Verified: view:cache compiles,
  audit shows no JS-coupled class swallowed, real before/after on /users/showAll = identical class set.
- _button href tweak_: component emits href only when `link` is set (so `<a onclick>` w/o href migrates).
- _button batch 2_: ~100 plain buttons migrated across 43 JS-heavy templates (Tickets, Dashboard,
  Widgets, Canvas/Blueprints/Goalcanvas/Logicmodel, Ideas, Wiki, Calendar, Sprints); the rest deferred
  (dropdown-toggles, fc-* calendar, file-uploads, class="button", unmapped variants, role+state).
  Verified: compile clean, audit clean, live no-op spot-check on /goalcanvas/showCanvas.
  **Core plain-button migration is now essentially complete** — remaining work = the deferral backlog
  (dropdowns get migrated in the dropdown-component phase; class="button"/unstyled = design decisions).
- _button role sanity pass_: 15 Back/Cancel/"Go Back" buttons that were hard-coded btn-primary in the
  original markup demoted to contentRole="secondary" (alternative/navigate-away actions). Only the role
  VALUE changed. This is intentionally NOT a no-op (appearance changes; secondary is unstyled until the
  design phase).
- _button role promotions_: 5 main-action submits that were `default` promoted to `primary` for
  consistency with siblings — Ideas board create/save (advancedBoards + showBoards, ×4) and the
  Comments/showAll reply (generalComment's reply was already primary). Genuinely-secondary `default`
  buttons (Back, Export, Copy, Reset Logo, Resend Invite, Close, Activate) left as-is.
- _button outline variant_: added `variant="outline"` to forms.button (emits btn-outline /
  btn-{state}-outline). All "Save & Close" buttons set to variant="outline" to match the edit-ticket
  save style (7 sites: 5 canvas/idea dialogs + the ticketDetails/articleDialog inputs componentized).
- _action-links -> secondary_: ~35 standalone Cancel/Back/Close/Delete/Remove links that were bare
  `<a>` text-links (no btn class) converted to `<x-global::forms.button ... contentRole="secondary">`,
  preserving onclick + JS-hook classes (delete/formModal/editTimeModal/...). Strictly skipped: dropdown
  `<li>` menu-items (incl. menu delete/edit), accordion + inline `|`-separated toggles, add/create
  toggles, nav, timers, and already-`btn` links. Still bare (flagged, not converted): inline per-comment
  `deleteComment` links + per-row table delete actions (would need a smaller-scale/inline treatment).
- _text-input_: thin no-op `forms.text-input` built on `feature/text-input-component` (off master, post-#3531).
  Scope + datepicker/tags/inline-edit defer rubric above. **PR #3558.**
- _text-input pilot_: `Projects/newProject` headline (`main-title-input` → `variant="headline"`) migrated;
  Playwright = byte-identical (same class/type/name/id/style/value/placeholder); the two `.dateFrom/.dateTo`
  datepickers on the same page left RAW (component never applied to JS-coupled inputs → can't regress).
  (Note: dev instance currently isn't loading `compiled-app`/jQuery, so runtime datepicker init couldn't be
  exercised — but the datepicker DOM is byte-identical to master since those lines are untouched.)
- _text-input sweep_: **146 call-sites across 56 files** migrated (63-file 2-phase workflow: per-file migrate
  + adversarial diff-verify; all 63 verified ok). Diff is perfectly symmetric (202 ins / 202 del = pure
  in-place swaps). Static audit of all 146: 0 problems (no `type=`/inputType dup, no variant class left in
  `class=`, no JS-coupled signal swallowed, no nested-quote, no dup attrs). Compile + Pint clean. Live render
  no-op confirmed on `/setting/editCompanySettings` (`pull-left` passthrough) + `/clients/newClient` (bare).
  **Deferred to follow-ups:** `Auth/userInvite` (3 inputs w/ legacy `<?php echo ?>` in attrs — see gotcha),
  `Tickets/partials/ticketCard` + `partials/subtasks` (HTMX inline-edit/date), and everywhere the
  do-not-touch signals (datepickers/tags/inline-edit/color/`sorter`/`hourCell`/dynamic-class).
- _text-input API refinement (review feedback)_: two API cleanups after review.
  (1) **`inputType` → `type`**: renamed the prop to the HTML-native `type` (17 call-sites). It's a declared
  `@prop`, so Blade extracts it from the attribute bag → exactly one `type`, no duplication. (`forms.button`
  keeps `inputType` because it's polymorphic — `type` is ambiguous across a/button/input.)
  (2) **dropped `variant="form"`** (the `form`/`bordered`→`.form-control` arm). 3-agent CSS audit proved
  `.form-control` is cosmetically redundant in Leantime: `forms.css` element selectors (`input[type=text]…`,
  loaded after Bootstrap) override its bg/border/radius/shadow/padding/height/color, and the only residual
  effect (desktop `width:100%`) is already supplied by container rules (`.regpanelinner input{width:100%}`)
  for the sole 7 call-sites (login ×2, twoFA/verify ×1, install ×4 — all entry pages). No JS hooks
  `.form-control` on inputs. Collapsed those 7 to bare; live render on `/auth/login` = bare inputs, single
  `type`, no `form-control`. Bare IS the form look now.
- _text-input variant taxonomy (review feedback)_: 4-agent CSS audit to keep ONLY evidence-backed variants.
  Findings: `headline`(.main-title-input) = REAL (large `--font-size-xxxl` font + shadow removed);
  `large`(.input-large)/`small`(.input-small) = REAL but width-only (210px/90px — the one prop forms.css
  doesn't set); `ghost`(.secretInput) = REAL inline-edit treatment (4 distinct low-chrome looks found, the
  canonical one being .secretInput) but its call-sites are the deferred async-save fields, so it's a planned
  variant; `legacy`(.input) = REDUNDANT (no `.input` CSS rule exists anywhere). **Dropped `variant="legacy"`**
  (1 call-site, TwoFA/edit → bare; removed the arm). Component now exposes only `headline`/`large`/`small`.
- _textarea_: thin no-op `forms.textarea` (#3562). Body is `<textarea {{ $attributes }}>{{ $slot }}</textarea>`
  — attributes pass through, the field value is the slot (inner content) preserved EXACTLY (textareas are
  whitespace-sensitive). **10 plain textareas migrated across 6 files** (Help projectDefinitionStep ×3,
  Ideas/Wiki newMilestone, Timesheets add/edit + Tickets timesheet description, Widgets myToDos
  description-input ×2). **19 Tiptap editor textareas left RAW** — JS upgrades exactly `textarea.tiptapSimple`
  / `textarea.tiptapComplex` (core/tiptap/index.js) plus the Wiki `.wiki-editor-textarea`; never route those
  through the component. No `variant` arm (plain textareas carry no distinct style class; the only textarea
  classes are editor-coupled).
- _button + text-input completion (round 2)_: swept blade for buttons/inputs missed by #3531/#3558.
  **53 migrated across 38 files**: 29 bare `<input type=submit>` (no class — already looked primary via
  forms.css:313, so `contentRole="primary"` is an intended **visual** no-op; the `.btn` base adds minor props
  like `vertical-align`, imperceptible), 4 token-UI text inputs/buttons, Errors back ×4,
  support sponsor, Auth token UI (create/copy/close/delete), Files cancel ×2, widgetManager reset
  (btn-outline→secondary), Reports chart toggles ×6, showProject delete (btn-danger-outline→state=danger
  variant=outline), 1 comment reply. `btn-sm`/`btn-lg`/`btn-secondary` (own CSS, ≠ Leantime's
  small/large/outline) passed through `class=` pending a design-phase scale/role mapping.
  **Left deferred (correct):** 3 comment `btn-success` role+state combos (component emits one color);
  `partials/subtasks` quickadd (nested `__("…")` + HTMX file); `ticketFilter` raw `<a>` (whitespace-sensitive,
  intentional); custom non-`btn` widget buttons (Wiki collapse/panel, calendar day-button, todoItem reset); modal
  `data-dismiss`/`.close`, file-upload `picSubmit`, dropdown-toggles, `<?php echo` invite variants.
  Verified: compile + Pint clean, 0 button-tag problems, diff is tag swaps (multiline tags collapse to 1 line).
  ALSO: TimesheetCest selectors that clicked `.button` repointed to `input[type=submit]`/name (the `.button`
  class is removed by the migration) — see #3563.
- _select P1 (no-op shell)_: `forms.select` built (thin: `<select {{ $attributes }}>{{ $slot }}</select>`, IDL props
  declared-not-rendered like text-input/textarea). **115 selects across 43 core Blade files** migrated by a brace/quote/
  directive-aware converter (opening + closing tag swap only; diff +226/−226, every changed line a tag). Blocked by the
  component-tag rules: 1 (`__("…")` inside an attr in Goalcanvas `canvasDialog`) → fixed to single quotes, then migrated.
  Deleted dead `Tickets/submodules/additionalFields.blade.php` (0 refs). Verified: `view:cache` clean; 43 compiled views
  reference the component; before/after DOM diff of every `<select>` (sorted attrs, boolean attrs normalized, option
  value/label/selected/disabled/class, optgroups) on 36 pages = **234/235 identical** (the 1 diff is `editOwn` `time_format`,
  whose option labels are a live clock preview); live: SlimSelect binds the ticket-filter selects, Chosen binds all 11
  ticket-modal selects, the HTMX `projectListFilter` selects are processed and a `change` round-trips
  (`/hx/menu/projectSelector/update-menu` 200 → `#mainProjectSelector`). Rendering note: bare boolean attrs come out as
  `multiple="multiple"` / `required="required"` (component attribute bag) — DOM-identical. Duplicate `multiple` on ticketFilter
  `#statusSelect` collapses to one.
- _select P2 (enhanced + Chosen removed)_: `slim-select@^2.13.1` (npm) replaces the vendored v1 and Chosen
  (`chosen-js` uninstalled; Chosen JS/CSS/sprites + vendored v1 files deleted; ~90 `.chosen-*`/v1 `.ss-*` CSS
  selector lines removed — SortableJS's `.sortable-chosen` deliberately kept). New registry `core/selects.js`
  (`leantime.selectController.{init,get,setValue,destroy,destroyWithin}`): inits `select[data-lt-select]` on
  `htmx.onLoad` + modal show, destroys on `htmx:beforeCleanupElement` + modal release (v2 mounts its list on
  `<body>`; verified 5→16→5 panels across a ticket-modal open/close). No inline `new SlimSelect`/`.chosen()` left
  in core (19 Chosen + 14 live Slim inits + 6 dead `#searchCanvas` + `#themeSelect` removed). `forms.select.option`
  (`icon`/`color`/`colorClass` → `data-html`, which v2 reads natively): Canvas/Blueprints/Logicmodel/Goalcanvas
  dialog options now server-rendered instead of JS `data:[{innerHTML}]` arrays; **goal dialog status/relates icons
  restored** and its Type select enhanced too (consistent look, the #3776 goal). Project status colors: enhanced
  + `colorClass` options; row template is now a `<template>` (else the registry enhances it before it's cloned);
  `projectsController.initSelectFields()` kept as a delegate (PgmPro/StrategyPro pages call it). Timesheets
  project↔to-do sync moved into `timesheetsController.initProjectTicketSync` (shared by showMy + editTime).
  Theme: `slimselect.leantime.css` maps `--ss-*` to Leantime tokens on the elements (dark mode resolves);
  label-color rules in dropdowns.css extended to `.ss-values/.ss-list span.label-*`. a11y: v2's own
  combobox/listbox ARIA replaces accessibility.js's Chosen/Slim patches. TimesheetCest repointed to v2 DOM.
  **Gotchas found:** (1) v2 copies the select's classes AND inline style onto its control + panel — Bootstrap
  `span*` grid classes floated/indented it (CSS reset added); an option's class lands on its list row (so color
  goes in `data-html` only). (2) `setSelected` rewrites `<option>`s from v2's own copy (its MutationObserver is
  async) → set the value BEFORE hiding/showing options. (3) setting a value fires `change` → guard handlers that
  set each other (Timesheets). (4) open state is `.ss-open-below`/`.ss-open-above`, not `.ss-open`. (5) jQuery
  `.trigger('change')` doesn't reach native listeners — use `selectController.setValue`. (6) `$attributes->merge()`
  rewrites `style` (`width: 220px` → `width: 220px;`) — emit extra attributes directly instead.
  Verified: view:cache; every `<select>` on 36 pages vs the P1 baseline = 151 identical + 55 differing only by the
  new `data-lt-select*` attrs + 7 expected (canvas options moved server-side, `<template>`, clock labels); live:
  filter, ticket modal (mouse + keyboard picks, modal stays open), canvas dialogs, project colors (+ add row),
  Timesheets sync both pages, editOwn, newProject, moveTicket; light + dark. Companion plugins change: CustomFields
  select enhanced; StrategyPro goal-dialog KPI select moved from `register.php` echo strings into
  `partials/goalKpiSelect` (enhanced).
- _select P2 review fixes (native/enhanced parity)_: (1) the extension-less `~slim-select/styles` import landed
  AFTER our theme in main.css, so equal-specificity theme rules (padding, z-index…) silently lost → import the CSS
  by path. (2) the open list's z-index was `--zlayer-9` (40) < nyroModal (100) → list hidden in modals; now 10000.
  (3) option icons sat high (v2's flex row + Font Awesome line-height) → `line-height: inherit`. (4) Native selects
  now share the enhanced closed state: `appearance:none` + the same chevron SVG (`--select-caret`, dark themes
  override the stroke color), same padding/height. (5) bootstrap.min.css caps every select at 175px, which beat
  templates' own widths → `select[style*="width"] { max-width: 100% }` (explicit widths win; everything else keeps
  the cap — dropping the cap globally grew long-label selects to content width, up to 352px). Rule: mixing
  enhanced and native in one form is fine; they must look the same closed.
- _chip P3_: `forms.chip` + `forms.chip.option` (global) and `core/chips.js` — ONE delegated document click handler for
  `[data-lt-chip] .dropdown-menu a[data-value]` (no per-page init; HTMX/modal-rendered chips just work). Adapters:
  `ticket` → `Tickets.Tickets.patchTicket`, `canvas` → `Blueprints.Blueprints.patchCanvasItem` (with `canvasType`),
  `goal` → `Goalcanvas.Goalcanvas.patchGoalItem`, `idea` → `Ideas.Ideas.patchIdeaItem`; `leantime.chipController.
  registerAdapter()` for plugins. `@api` + `#[RequiresPermission(..., entityScoped: true)]` added to patchCanvasItem /
  patchGoalItem (both already authorize fail-closed against the item's real project). After a save the chip fires
  `lt:chip:changed`; ticketsController listens for the kanban side effects (move card when grouped by that field,
  priority border, timer refresh on status). Markup keeps the old ids/classes (`{type}DropdownMenuLink{id}`,
  `.label-*`, `priority-bg-*`), but `data-value` is now the RAW key (5 old grammars gone); option colors in
  `data-class`/`data-color`, avatars in `data-image`. Domain wrappers hold the option loops that were copy-pasted
  (25 of them built by PHP string concat). 44 chips / 16 core files migrated; deleted dead `canvas::element`; the
  to-do widget's double write (hx-post + RPC) and its now-unused `MyToDos::updateStatus/updateMilestone` removed.
  **Decision (Marcel):** canvas/goal/idea *author* chips can't save (author is not patchable, on purpose) → shown
  read-only via `elements.author-avatar` (avatar + name tooltip). Legacy binders kept ONLY for plugin pages
  (tickets: effort/milestone/status — Llamadorian; canvas: user/status/relates — StrategyPro/Whiteboards; ideas:
  status/user — Whiteboards), each guarded to skip `[data-lt-chip]`; removed in P6. Unknown status now shows
  `label.status_unknown` ("No Status Set") instead of hard-coded "new"/"unknown". Gotchas: the kanban recolors chips
  directly, so chips.js removes every color class the chip's options declare (not just the last saved one); an
  avatar-only chip (kanban) keeps its name in an `.sr-only` `[data-chip-label]` so a pick can't overwrite the avatar.
- _dropdown P4_: `actions.dropdown` (global). 69 core dropdowns in 47 Blade files migrated by script
  (wrapper/trigger/menu classes diffed against the variant's base; remaining classes/attrs passed through), the
  Blade-control-flow ones (guarding `@if`, `@php`, `@if/@else` triggers) by a second pass, the rest by hand (head
  menu, Dashboard round buttons, widget filters, tag popovers, invite link, kanban view menu). Verified by
  before/after DOM of every `.dropdown-toggle` parent on 21 pages: 214/305 byte-identical after normalising, the rest
  only intended deltas — `type="button"` on button triggers, `href="javascript:void(0);"` on hx triggers,
  `aria-hidden` on ⋮ icons, `onclick="event.stopPropagation()"` on keep-open panels (replaces the head menu's jQuery
  binder and the user-invite panel's `noClickProp` jQuery binder), `viewDropDown` on
  the to-do/calendar widget and roadmap timeframe filters (same right-alignment they already had). Empty wrappers
  around a guarded menu (non-editors on canvas/idea cards, canvas filters with no boards) are no longer rendered,
  and the `&nbsp;` spacer inside idea/blueprint card ⋮ menus is gone (aligns them with every other card).
  `subjectSwitcher` composes `variant="subject"`; projectHub's client filter uses the same shape (`as="div"`).
  Dashboard: the widget shell is one partial (`widgets::partials.widgetShell`) rendered by the dashboard and by
  `Hxcontrollers\WidgetShell` when the widget manager turns a widget on — the JS string copy in
  `Widgetcontroller.js` is gone (it also printed the untranslated, unescaped widget name), and the ⋮ handlers are
  delegated, so a newly added widget's Hide/Resize work without a reload. Vestigial `data-toggle` removed from
  `onboardingProgress` (×4) and `importProgress`; `dropdownPill` deleted (0 call-sites). **Deferred:** `loginInfo`
  (plugin hook `afterUserinfoMenuOpen` sits inside the wrapper), `stopwatch` (htmx-swapped `li` with conditional
  content), project checklist step popovers, `projectSelector`, Wiki icon picker, Files uppy JS-string menus, plugin
  pages (P6).
- _dropdown P4, review round (Marcel)_: the remaining **non-Bootstrap dropdowns** were found by inventorying JS
  toggles (`.toggle()`, `hideOnLoad`, `.dropdown-menu` without a toggle) instead of only `dropdown-toggle`: the three
  jQuery-toggled `.filterBar` panels (tickets filter — shared by kanban/list/roadmap/milestones —, search page,
  timesheets list) are now `variant="filter" menu-as="div" keep-open` panels: same position as their neighbours
  (they sat 10px lower), close on Escape/outside click. Enhanced selects work inside dropdown panels now (the SlimSelect
  list stops click propagation when its select is inside a `.dropdown-menu`; the jQuery UI datepicker div does the same
  globally) — the "selects inside dropdown panels stay native" rule is lifted. `loginInfo` (plugin hooks kept, dropdown
  nested in `.userinfo`), `stopwatch` (`as="li"` with its hx attributes) and the project checklist steps converted too.
  `ticketsController.toggleFilterBar` and three dead `noClickProp` binders removed (editUser's DID bind — keep-open
  replaced it). CSS: list menus inset their items (8px menu padding + `--box-radius-small` items) so a hovered item no
  longer pokes out of the rounded corners; `.btn-group > div.dropdown-menu` resets `white-space` (btn-group's nowrap
  broke wrapping in panels); checkbox/radio rows in menus are flex rows. Still custom, with reasons: `projectSelector`
  (its menu IS an HxController view swapped whole), Wiki icon picker (library markup), Files upload rows (built
  client-side), global search results (an autocomplete listbox, not a menu). Also fixed on the way: Goalcanvas
  `canvasComment` 500 (undefined `$id` since the Blade conversion); canvas author images round again (`.authorAvatar`).

### Field widths (2026-10-10, Marcel)
One scale for selects (native + enhanced) and text inputs, set in `forms.css` (`--field-width-*`), so a form
never mixes widths (before: content width capped at 175px for selects, Bootstrap's fixed 206px for inputs, plus
seven different inline widths). Default **md** on the base `select`/`input` rules — so raw inputs (date pickers,
legacy fields) get it too — and the `width` prop on `forms.select` / `forms.text-input` (classes
`field-width-{sm,md,lg,full,auto}` on raw fields) for the rest:

| width | size | use for |
|---|---|---|
| `sm` | 10rem | numbers, times, dates, durations, short codes / enums (priority, frequency), toolbar filters |
| `md` | 16rem | default — names, languages, most single choices |
| `lg` | 24rem | long titles (projects, to-dos, milestones), multi-selects with several picks |
| `full` | 100% | single-column modals, narrow rails (goal dialog sidebar), filter panels (automatic in `.filterBar`) |
| `auto` | content | rare: an inline control that must hug its content (plugin version picker) |

Every size stops at its container (`max-width: 100%`, `box-sizing: border-box` so a select and an input with the
same width render the same). Rules: no pixel widths inline; one width per column of a form (dates may be `sm` next
to `md`/`full` fields). A row of filters above a table is a `.filterRow` (wrapping flex row of `sm` fields), not a
layout table. Not a prop name: `size` (the native listbox-rows attribute). Applied in core: 29 templates (inline
widths, `span11`/`tw-w-full` selects, date/time inputs → `sm`); All Timesheets filter table → `.filterRow`; ticket
modal labels no longer shrink (fields line up). Plugins (Billing's inline `width:200px` selects, StrategyPro KPI)
follow in P6.

### Page layout: header → view bar → content box (2026-10-10, Marcel)
The To-Do board structure is the standard: **page header** (title / subject switcher / header ⋮ menu) →
**view bar** `navigation.view-tabs` (views left, actions right) → **content box** `.maincontentinner`.
- View selectors are tabs in the bar, never a "… View ▾" dropdown in the box.
- Page-level actions and filters (New / Add …, Filter, Group By, status/relates filters, timeframe, week range)
  go in the bar's actions. Filter-style triggers use `btn-link` (white pills); primary buttons stay primary.
- When the table IS the page's content (To-Do table, Milestones table + overview, My Timesheets list, All Timesheets),
  its DataTables Export / Columns (`#tableButtons`) go in the bar's actions too (Marcel, 2026-10-11). Pass
  `['tableButtons' => true]` to `ticketBoardTabs` / `timelineTabs`. Only a page with several tables keeps them
  above their own table in the box.
- Toggles that narrow what is listed (Show Tasks) live inside the Filter panel, not as a loose switch in the bar.
- A page without views still gets the bar (actions only, right-aligned).
- Fields moved out of their `<form>` keep submitting via `form="…"`; inline `submit()` → `this.form.submit()`.
- Many filters → a Filter panel (`variant="filter" menu-as="div" menu-class="filterBar" keep-open`), not a row.
- A view a phone can't show well gets `'hideOnPhone' => true` on its tab: the tab is hidden below 576px
  (`.lt-tabs-hide-phone`, tab-group.css). Give that bar a `label` too, since the default name lists every tab.
  Used by the To-Do Table, whose page also sends phones to the List.

Applied: Ideas wall/kanban (Wall | Kanban tabs + Add Idea), Goals board, Blueprints + old Canvas boards, Logic
Model, My Timesheets (Week | List tabs + week range / Filters), All Timesheets (Filter panel), portfolio timeline
(Client + Timeframe) and portfolio table (New / Filter / Group By; the nested `#ticketSearch` forms are gone), To-Do
roadmap (Timeframe — shared `tickets::partials.ganttTimeframe`). Not touched: Calendar (FullCalendar's own toolbar),
Goal dashboard (section-level "Create New Goal"), Wiki/Docs (no view or filter controls in the box).

### Section tabs: inside the box (2026-10-10, Marcel)
Two kinds of tabs, one test: does the tab change **how the same data is shown** (view → `navigation.view-tabs`
in the bar, outside the box) or **which part of one thing you edit** (section → inside the card/modal)?
Section tabs each own their form / Save and post back to `…#section`; nothing applies across them.
- One look: **underline** — full-width hairline, quiet grey labels, active section dark with an accent1 underline,
  icon on every tab. `navigation.tabs variant="underline"` for new work (Goal dialog, plugin details).
- Sets plugins print into use `navigation.section-tabs` (2026-11-23): To-Do view/new (dialog + page), project
  settings + new project, client, Company settings, My Profile, project selector. It **keeps the
  `ul > li > a[href=#id]` + `div#id` markup** because plugins print tabs into these sets through hooks (CustomFields →
  `showTicketModal.ticketTabs`/`ticketTabsContent`, AdvancedAuth → `editCompanySettings.tabs`/`tabsContent`,
  Llamadorian → `showProject.projectTabsList`/`projectTabsContent`); the hook names and the markup plugins echo are
  unchanged. `core/sectionTabs.js` replaces jQuery-UI `.tabs()`: ARIA tablist (roving tabindex, Arrow/Home/End,
  Space), `hidden` panels, `lt:tabs:changed`. The URL hash naming a tab opens it; `remember` keeps the choice:
  `hash` (page-level sets), `query:tab` (To-Do), `local:currentMenuTab` (project selector). Tabs: `for` (panel id),
  `icon`; extra attributes land on the link (`id="timesheetTab"`).
- `leantime.projectsController.initProjectTabs()` now runs the same enhancer on bare `.projectTabs` markup, so the
  PgmPro/StrategyPro project/program pages get it without a plugin change. Left on jQuery-UI tabs: StrategyPro's goal
  dialog (`jQuery(".goalTabs").tabs()`), which is why the `.tab-primary.ui-tabs` selectors stay in `tab-group.css`
  and the `.ui-tabs-panel` rules in `style.default.css`. Moving it (and the plugin pages to the component) goes in a
  plugins-repo PR; then those selectors go.
- `actions` slot (2026-12-21): buttons for the whole thing you edit (project settings: Copy, Delete) sit at the right
  end of the tab row, and on their own row above it below 992px, so they never cover a tab. Up to 1200px a row
  that doesn't fit scrolls sideways and fades the edge that has more tabs past it (a scroll timeline drives the
  fade; browsers without one keep the plain row).



### Plugin design alignment (2026-10-10, Marcel)
PgmPro / StrategyPro screens (report deck, resource allocation, reverse wizard) are the design source for the
newer patterns; their private `--rd-*` / `--ra-*` palette and type sizes go away. Picks per pattern (audit page:
claude.ai/artifact/A1KrfZ7XJduFnqecZ7G2Ug):
- **Plugin look** → eyebrow, page-header status slot, card (header row; but core 16px corners + shadow, decided 2026-10-11), callout + note (card
  tones), stat tile (delta pill, "See list"), entity chip, table rows, details list (kv rows), icon list rows.
- **Merge** → type scale, section title, status badge, accordion. **Core** → buttons (`forms.button`, add `sm`).

**Type rule — sizes must not drift apart.** Text never goes below `--font-size-s` (12px); 10px (`--font-size-xs`)
is for counters on icons only. No half pixels, no sizes off the scale. Each role has one size:

| Role | Size / weight | Replaces (plugin) |
|---|---|---|
| page title | `--font-size-xl` 18 / 500 | |
| section title | `--font-size-l` 16 / 700 | 13.5px upper accent title |
| card title | `--base-font-size` 14 / 600 | |
| list row title | `--base-font-size` 14 / 500 | 14.5px row title |
| body, table cell, details value | 14 / 400 | 13–15px |
| meta, secondary line, description | `--font-size-s` 12 / 400, muted colour | 12.5 / 13px |
| eyebrow, table header, details label | 12 / 600 upper, `.04em` tracking, muted | 10–11.5px upper |
| badge, chip, delta pill | 12 / 600, **one height (20px)** everywhere | 10 / 10.5 / 11.5px badges |
| stat value | `--font-size-xxxl` 24 / 600 | 28px |

Within one element use at most two sizes next to each other (stat tile: 24 value + 12 label, nothing smaller).
Badges in a card header (e.g. "No capacity" + effort) sit on the same 20px box so they line up; solid badges
(clickable chip) and soft-tint badges (read-only status) share that box and only differ in colour.
Colours: text `--primary-font-color`, secondary `--color-text-secondary`, muted `--color-text-muted` (never the
legacy `--secondary-font-color`, which is #000); accent is `--accent1` so company colours apply. Card corners
`--card-radius` (= `--box-radius`), inner chips `--box-radius-small` — no hard-coded radii.
Also fix: `dark.css` has `--font-size-xxl` 22 / `xxxl` 26 while `light.css` has 20 / 24.

Done (PR 1): `--color-text-secondary` / `--color-text-muted` are real greys (85% / 75% of the text colour; were
#000 and the icon grey, unused); dark themes now 20 / 24px; the report's `--rd-*` palette aliases the core
tokens (company accent, both themes), fixed `rgba(0,71,102,…)` tints → `--accent1`.

Done (PR 2): every report deck box is an `elements.card`; all text in `report-deck.css`, `stat-tiles.css`,
`period-picker.css` snapped to the scale (uppercase labels 12/600, `.04em`). Stat tile drill-down `has-detail`
class was never applied (Blade `@if` inside a component attribute) → fixed with `:class`. Left accent bars stay
on Logic Model stages and Impact Journey beats (they mark the stage, not a tone). Still 13px: `navigation.tabs`
labels (`tab-group.css`) — snap them with every tab bar at once, not report-only.

Card rollout (43 card types found 2026-10-11 — 34 core, 9 plugin-only; ~41 core + ~27 plugin files):
1. ✅ plain core boxes — report needs-attention / milestone rows / slippage, team-assignment `.userBox`, API key,
   invite info, `.widget`+`.widgetcontent` panels (client edit/new, delete pages, add time), app-URL warning.
   Card got `as` (li rows) and `compact` (12/16 padding). Legacy classes still used by plugin markup are scoped
   `:not(.lt-card)` until the plugins convert.
2. ✅ shared partials — `projectCard` (7 sites), `milestoneCard` (14 hx sites), `blueprints::element` (16 boards),
   `x-users::profile-box`, plugin card. Entity cards keep the legacy class on the root (`.lt-card.ticketBox`,
   `.projectBox`, `.profileBox` → legacy padding dropped); milestone card gained `.milestoneCard` (wiki embed, tours).
3. ✅ inline entity cards swapped in place — kanban to-do, dashboard latest to-dos, ideas wall + kanban, goal board +
   goal dashboard, project status-label rows, plugin rows, legacy report milestones, `ticketCard`. No per-entity
   component yet: each has ONE core caller; extract when the plugin copies (StrategyPro goals, Whiteboards ideas,
   PgmPro/StrategyPro project kanban) convert and a second caller exists.
4. ✅ My Work `todoItem` (card + both add-subtask form cards). The milestone strip `@if` inside the tag became a
   computed `:style`; `data-event` JSON passes through the attribute bag unchanged. 5. ✅ comments (+ replies, `x-comments::reply`), project status updates, subtasks (both partials), file tiles
   (`as="li"`, 5 lists). `.commentContent` / `.listfile > li` legacy looks scoped `:not(.lt-card)` for plugins. 6. plugins (Notes, Whiteboards, PgmPro/StrategyPro
   kanban, Llamadorian, …).
Entity-card rules: keep `.ticketBox`/`.moveable`/`.priority-border-N`/ids on the root; `@dispatchEvent` hooks stay
in the owning template (event names come from it) and pass in as slot content; drag selectors using `> .x`
need the card without the body wrapper.

Build order: tokens → `elements.card` (tones) → `elements.badge` → `elements.section-header` → `elements.table`
(real `<table>`, DataTables optional, `allTicketsTable.*` hooks keep firing) / `elements.details-list` /
`elements.list-item` → accordion (`<details>`) → convert PgmPro (Resources first), then StrategyPro → move
`resource-allocation.css`, `report-deck.css`, `reverse-wizard.css` out of core into the plugins.

### Settings layout building blocks (2026-12-21)
The parts settings pages will move to: a menu card beside the open section, each group of settings in a card, one
row per setting (label and one line of help on the left, the control on the right). **All opt-in.** Without the new
props every component renders byte for byte as before; `SettingsLayoutInertTest` pins that against snapshots taken on
master for every section-tabs set (project switcher, To-Do window and page, New To-Do, Company settings, My Profile,
Client, New project, Project settings), for ListItem and for ButtonGroup. The styles live in
`settings-layout.css`, and every selector there names one of the new classes (the same test checks it). Review
fixture with every piece: `tests/Unit/app/Views/Components/fixtures/settings-layout-preview.blade.php`.
- **`navigation.section-tabs layout="menu"`** → class `lt-section-tabs--menu` on the same box. The `ul > li >
  a[href=#id]` list and the panels stay direct children (nothing wraps them), so tab switching, `remember`, deep links
  and plugin tabs keep working. From 992px the box looks like Docs: the list is a grey panel on the left like Contents
  (one row per tab with its plain icon, the open one filled), the open panel sits beside it, and the panel has the hide
  button of `layout.content-box` (remembered per user, one setting for all of these menus). A direct child
  `div.lt-section-tabs-actions` (Copy, Delete; rendered by the component's actions slot where it has one) goes under the
  menu. Below 992px nothing applies: today's scrolling tab row. `core/sectionTabs.js` gives such a list
  `aria-orientation` (vertical from 992px) and Up/Down keys; boxes without the class are untouched. Plugin pages on raw
  `.tabbedwidget` markup opt in with the class, which does nothing on older cores. Never on the project switcher, the
  To-Do window or New To-Do.
- **`elements.list-item`**: `lead="tile"` (the icon in a 32px `--box-radius-small` square tinted with its tone at 12%,
  the soft badge mix; no icon → an empty neutral tile), `current` (accent1 at 6% behind the row, title in the accent
  colour, `aria-current="page"` on a title link, `aria-current="true"` on the row without one), `edge="status"` + `statusClass` (a 3px left edge in the status colour;
  the colour comes from the board columns' `title-border-label-*` map, the edge drops that rule's bottom border).
- **`forms.button-group` with `name`** → `role="radiogroup"`, segmented look, options from
  **`forms.button-group.option`** (`value`, `checked`, `disabled`): a visually hidden radio in a `label.btn`, so the
  choice posts with the form and the browser handles the arrow keys. The picked option has the active-segment look.
  `core/snippets.js` leaves these groups alone (no `.active` / `aria-pressed`). Without `name` nothing changes.
- **`settings.section`**: `elements.card` + `elements.section-header` (`title`, `icon`, `description`, `count` as a
  count badge, `as` = h3) + `ul.lt-list` of rows (`list=false` for other content) + a `footer` slot for the section's
  Save. These pages save with a button, so the Save always sits in the footer; nothing saves on change.
- **`settings.row`**: `elements.list-item` plus what a form row needs: `for` makes the title the control's `<label>`,
  `help` is the meta line with id `{for}-help` (or `helpId`) for the control's `aria-describedby`; `icon` + `tone` →
  tile; `statusClass` → status edge; `stack` puts a wide control (editor, several fields) under the label; the default
  slot is the control. On phones a trailing toggle keeps its size.
- **`lt-settings-page`** (class on `layout.content-box`): the page's own box goes; the menu and the open section are the
  boxes. **`lt-settings-panel`** on a form makes it one panel: its sections lose their own boxes and get a line between
  them, with one `lt-card-ft` for the Save.
- **`layout.title-area`** (`tone` = quiet | gradient; slots `eyebrow`, default, `below`): the top of a screen that shows one
  thing. Quiet by default; windows get it through `actions.modal-header band`, which adds the ⋮ and the close X.
- **`forms.title-field`** (`value`, `multiline`): `forms.text-input variant="headline"` in a white box with a pencil.
- **detail-view.css**: `lt-detail-body` (text left, `lt-detail-side` right, lines instead of boxes), rows with an icon tile
  in the side, `lt-editor-box` around a tiptap textarea (its toolbar shows at the bottom while someone writes, so nothing
  moves). Used by project settings (`projects::partials.settings.page`).
- Not built yet: a row drag handle (Statuses keeps the mouse sortable and the Order field); the board column headers
  still own the `title-border-label-*` map.
