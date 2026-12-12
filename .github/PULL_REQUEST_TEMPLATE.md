### What and why

*What changes for users or developers, and why this approach.*

### Issue

*Link the GitHub issue, if there is one.*

### Decisions

*New domain, table, column, setting, `@api` change, or a change to who may do what? Say which, and who decided it. Otherwise "None".*

### Checklist

- [ ] Under 500 changed lines of production code (tests, language files and `public/dist` don't count), or the reason it isn't
- [ ] Schema changes are in both `update_sql_*` and the fresh install (`sqlPrep()`), with `$dbVersion` bumped
- [ ] New UI uses the components in `COMPONENTS.md`, theme CSS variables and HTMX; no inline styles or scripts
- [ ] Reused existing helpers (dates, permissions, settings) instead of writing new ones
- [ ] Tests cover the change
- [ ] Screenshot for UI changes
