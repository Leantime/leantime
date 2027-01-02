*What happened to the person, in one or two sentences. The picture comes after that.*

### See it

<!-- For whoever makes the screenshots: use made-up names, and don't mention it here. -->

*Screenshots in the order it happens, one plain sentence above each. Before and after for a fix. If nothing changes on screen, say that in one line instead.*

**Where:** *the page or window where people see it*

**Who:** *who can use it, and who can't*

### How does it work?

*The steps in plain words, one line each.*

### How it's built

*Which way you chose, what you decided against, and what to watch out for.*

### What and why

*What changes for users or developers, and why.*

### Issue and related PRs

*Link the GitHub issue, if there is one. Name open or recently merged PRs that touch the same files or feature, and how this one relates. A plugins PR that needs this one: name it.*

### Decisions

*New domain, table, column, setting, dependency, `@api` change, a mechanism every caller must adopt, or a change to who may do what? Say which. Review findings you declined go here too. Otherwise "None".*

### Docs

*The docs.leantime.io page to update, or "No docs change".*

### Checklist

- [ ] Under 500 changed lines of production code (tests, language files and `public/dist` don't count), or the reason it isn't
- [ ] Schema or seed changes are in both `update_sql_*` and the fresh install (`SchemaBuilder`, `insertInitialData()`, `PermissionSeeder`), with `$dbVersion` bumped and `Migration: NNNNN` claimed in this description
- [ ] New UI uses the components in `COMPONENTS.md`, theme CSS variables and HTMX; no inline styles or scripts
- [ ] Reused existing helpers (dates, permissions, settings) instead of writing new ones
- [ ] Tests cover the change
