### What and why

*What changes for users or developers, and why this approach.*

### Issue and related PRs

*Link the GitHub issue, if there is one. Name open or recently merged PRs that touch the same files or feature, and how this one relates. A plugins PR that needs this one: name it.*

### Decisions

*New domain, table, column, setting, dependency, `@api` change, a mechanism every caller must adopt, or a change to who may do what? Say which, and who decided it. Review findings you declined go here too. Otherwise "None".*

### Docs

*The docs.leantime.io page to update, or "No docs change".*

### Checklist

- [ ] Under 500 changed lines of production code (tests, language files and `public/dist` don't count), or the reason it isn't
- [ ] Schema or seed changes are in both `update_sql_*` and the fresh install (`SchemaBuilder`, `insertInitialData()`, `PermissionSeeder`), with `$dbVersion` bumped and `Migration: NNNNN` claimed in this description
- [ ] New UI uses the components in `COMPONENTS.md`, theme CSS variables and HTMX; no inline styles or scripts
- [ ] Reused existing helpers (dates, permissions, settings) instead of writing new ones
- [ ] Tests cover the change
- [ ] Screenshot for UI changes
