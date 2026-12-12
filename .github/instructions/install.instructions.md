---
applyTo: "app/Domain/Install/**,app/Core/Configuration/AppSettings.php,app/**/Repositories/**/*.php"
---

# Schema and install review rules

A fresh install runs the SQL in `Install::sqlPrep()` and is then marked as the current
`dbVersion`; it never runs the `update_sql_*` methods. An existing install runs every
`update_sql_*` listed in `$dbUpdates` above its stored version. Both paths must end with the same
schema and the same seed data.

## Flag when

- An `update_sql_NNNNN` adds or changes a table, column, index or default, and `sqlPrep()` does
  not create the same thing (or `sqlPrep()` changes and no update brings existing installs along).
- An `update_sql_*` is not in `$dbUpdates`, or `AppSettings::$dbVersion` is not bumped to match
  the highest entry (`30538` ↔ `3.5.38`).
- Two migrations use the same number (another open PR may hold the next one; say so if the PR
  description does not).
- An update is not safe to run twice or on a partial install: check that the table or column
  exists before altering, as the recent updates do, and return an error array rather than
  throwing.
- An update throws away data (drop, type narrowing) without the PR saying why.
- Seed data a feature needs (a setting, a default row, a permission) is added only in the update
  and not in the fresh install, or the reverse.
- SQL that only works on MySQL where `DatabaseHelper` already offers the portable form.

## Repositories

- Parameterized queries or the Query Builder; never interpolate request values into SQL.
- A query inside a loop over records (N+1) where one query with `whereIn` would do.
- `zp_canvas` / `zp_canvas_items` are shared by every canvas type: a read or write by bare id must
  also check `type` / `box` and fail closed.
