---
applyTo: "app/**/*.blade.php,app/**/*.tpl.php,app/**/*.sub.php,app/**/*.inc.php"
---

# Template review rules

## Components first

The component catalogue is `app/Views/Templates/components/COMPONENTS.md`. Flag new markup that
hand-builds something a component already covers, and name the component:

- buttons `forms.button`; inputs `forms.text-input`, `forms.textarea`, `forms.select`,
  `forms.checkbox` (on/off is `variant="toggle"`), `forms.radio`, `forms.date-picker`,
  `forms.tags`; a labelled field `forms.field`
- `elements.card`, `elements.badge`, `elements.status-dot`, `elements.avatar`,
  `elements.accordion`, `elements.empty-state`, `elements.list-item`, `elements.section-header`,
  `elements.details-list`, `elements.info-tip`, `feedback.alert`, `feedback.progress`
- `actions.dropdown`, `actions.modal-header`, `actions.add-toggle`
- `navigation.tabs`, `navigation.section-tabs`, `navigation.view-tabs`, `navigation.steps`
- `layout.page-header`, `layout.content-box`
- self-loading or refreshing content: `<x-global::hx>` with an `HxComponent`, not hand-written
  `hx-get` / `hx-trigger` boilerplate

A new component or a new variant updates `COMPONENTS.md` in the same PR.

## Flag

- A new `.tpl.php` file: new templates are Blade.
- Inline `style="..."` beyond a dynamic value (a colour or width from data). Styling belongs in
  the component or a CSS file, with CSS variables.
- Inline `<script>` blocks and `onclick=` / `onchange=` handlers in new markup. Behaviour goes in
  a JS module (`leantime.*`) or HTMX attributes.
- Hard-coded colours, font sizes or radii instead of the theme's CSS variables.
- New Tailwind classes without the `tw-` prefix.
- jQuery AJAX or `fetch` to load or refresh content where HTMX fits.
- Visible text not passed through `__()` with a key in `app/Language/en-US.ini`.
- `{!! !!}` on anything that is not already-sanitised HTML; double quotes or `<?php echo ?>`
  inside a component attribute value (breaks the attribute).
- Page-specific fragments outside `partials/`; reusable entity markup (ticket, project, user
  cards) written as a partial instead of a component.

## Accessibility

- Icon-only controls need an accessible name (`aria-label` or `sr-only` text).
- Information shown only in `title` or a tooltip also needs visible or `sr-only` text.
- An `<a>` or `<span>` with `role="button"` must handle Enter and Space; prefer `<button>`.
- Colour alone never carries meaning: a status dot or colour has its name next to it.
