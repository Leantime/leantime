---
applyTo: "app/Domain/Install/**,app/Core/Configuration/AppSettings.php,app/Core/Auth/Permissions/PermissionSeeder.php,app/**/Repositories/**/*.php"
---

# Schema and install review rules

A fresh install (`Install::setupDB()`) builds the schema with `SchemaBuilder::createAllTables()`
(one `create*Table()` method per table), seeds it with `SchemaBuilder::insertInitialData()` and
`PermissionSeeder`, and is then marked as the current `dbVersion`. It never runs the
`update_sql_*` methods. An existing install runs every `update_sql_*` listed in `$dbUpdates` above
its stored version. Both paths must end with the same schema and the same seed data.

`Install::sqlPrep()` is dead code: nothing calls it. A change there does nothing; flag it.

## Flag when

- An `update_sql_NNNNN` adds or changes a table, column, index or default, and `SchemaBuilder`
  does not create the same thing (or `SchemaBuilder` changes and no update brings existing
  installs along).
- Seed data a feature needs (a setting, a default row, a permission or role) is added only in the
  update and not in `insertInitialData()` / `PermissionSeeder`, or the reverse.
- An `update_sql_*` is not in `$dbUpdates`, or `AppSettings::$dbVersion` is not bumped to match
  the highest entry (`30538` ↔ `3.5.38`).
- The PR description has no `Migration: NNNNN` line for a new update (other open PRs may claim
  the same number; the line is how authors check).
- An update is not safe to run twice or on a partial install: check that the table or column
  exists before altering, as the recent updates do, and return an error array rather than
  throwing.
- An update throws away data (drop, type narrowing) without the PR saying why.
- SQL that only works on MySQL where `SchemaBuilder` or `DatabaseHelper` offers the portable form.

## Repositories

- Parameterized queries or the Query Builder; never interpolate request values into SQL.
- `zp_canvas` / `zp_canvas_items` are shared by every canvas type: a read or write by bare id must
  also check `type` / `box` and fail closed.
