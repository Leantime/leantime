### See it

*Screenshots in the order it happens, one plain sentence above each. Before and after for a fix. Use made-up names. If something surprised you while taking the pictures, say so at the top. If nothing changes on screen, say that in one line instead.*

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

*New domain, table, column, setting, dependency, `@api` change, a mechanism every caller must adopt, or a change to who may do what? Say which, and who decided it. Review findings you declined go here too. Otherwise "None".*

### Docs

*The docs.leantime.io page to update, or "No docs change".*

### Checklist

- [ ] Under 500 changed lines of production code (tests, language files and `public/dist` don't count), or the reason it isn't
- [ ] Schema or seed changes are in both `update_sql_*` and the fresh install (`SchemaBuilder`, `insertInitialData()`, `PermissionSeeder`), with `$dbVersion` bumped and `Migration: NNNNN` claimed in this description
- [ ] New UI uses the components in `COMPONENTS.md`, theme CSS variables and HTMX; no inline styles or scripts
- [ ] Reused existing helpers (dates, permissions, settings) instead of writing new ones
- [ ] Tests cover the change

<details>
<summary>Read the code with me</summary>

*The 3 to 8 lines that matter most, never every line. Quote each exactly as in the diff, with one plain sentence above it for someone learning to read code. If a line surprised you or you weren't sure, say so.*

</details>
