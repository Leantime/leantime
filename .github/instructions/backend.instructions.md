---
applyTo: "app/**/*.php,bin/**,tests/**/*.php"
---

# Backend review rules

## Layers

- Controllers and Hxcontrollers: read the request, call one or a few services, render. No
  business rules, no loops over records, no repository calls. More than ~30 lines of logic in an
  action is a finding: name the service it belongs in.
- Services hold business rules, validation (throw on bad input) and authorization. Services may
  call repositories and other services; watch for a new circular dependency.
- Repositories only read and write data. No permission checks, no session reads, no formatting.
- Queue workers, listeners, commands and MCP tools are thin: parse input, call a service, report.
- `register.php` registers listeners; it holds no logic beyond a closure that calls a service.
- Cross-cutting behaviour (permissions, tracking, logging) runs once, where calls enter. A PR that
  adds the same trait, attribute or boilerplate to many callers is a finding.

## Domains

- New code goes in the domain that owns the entity: reports in Reports, reminders and digests in
  Notifications, settings in Setting. A new `app/Domain/*` folder needs a stated reason; flag it.
- Cross-cutting infrastructure (permissions, plugins, modules, events) lives in `app/Core`.
- A file that is already very large (`Tickets/Services/Tickets.php`, `Projects/Services/Projects.php`)
  should not grow by a large new feature: suggest a focused service in the same domain.

## Duplication

- Before accepting a new helper, function or class, search the repo for one that does the same.
  Dates and formatting (`dtHelper()`, `format()`, Carbon macros), permissions
  (`#[RequiresPermission]`), settings, outbound HTTP and email sending all exist. Name the one to
  use and where it lives.
- The same check or mapping written twice in one PR (controller and MCP tool, two services) is
  a finding: one method, two callers.

## Data

- A query inside a loop over records (N+1), in a service or a repository, where one query with
  `whereIn` would do.
- Read-modify-write on a row or setting runs under a row lock or as one atomic update; two
  requests must not overwrite each other.
- Never hard-code the id of a seeded row (client 1, user 1, a status or role): store the choice
  in a setting or require it from the caller. Seeded rows can be deleted.
- Files that must survive between requests go on the default disk, not local temp: Cloud runs
  several servers.

## JSON-RPC, MCP and `@api`

- Every public service method is callable over JSON-RPC, and any JSON-RPC or MCP client is a
  caller. A new public method that reads or writes another user's or project's data needs an
  authorization check against that entity's project.
- Numeric ids and amounts from requests: validate with `filter_var(..., FILTER_VALIDATE_INT)` (or
  `FILTER_VALIDATE_FLOAT` with a range); a bare `(int)` cast turns `"abc"` into 0 and `"12.9"`
  into 12, and `"1e309"` becomes INF.
- The mobile app and the McpServer plugin read `@api` results and error codes directly. Removing or
  renaming a field, switching a date between calendar date and UTC instant, or changing which
  error a missing method (-32601) or bad parameter (-32602) returns is a contract change.
- Moving or renaming a service, method or domain changes its JSON-RPC name
  (`leantime.rpc.{Domain}.{Service}.{method}`), view names (`domain::view`) and `/hx/domain/…`
  routes. Flag it unless the description lists each caller outside the repo (mobile app,
  McpServer, links in emails and inbox items already sent) and how it is handled.

## PHP

- Strict parameter and return types on new and changed methods; phpDoc on every method changed.
- Dates: `CarbonImmutable` / `dtHelper()`. Read from the DB as UTC; return to users in their
  timezone (`AbstractEntityFormatter::formatDate`).
- Config: in `app/Core/Configuration/laravelConfig.php`; a user-editable value is a `LEAN_*`
  variable added to `config/sample.env`. No new files in `config/*.php`.
- Events: prefer class-based events for new events.

## Tests

- Tests live under `tests/` mirroring `app/`, never inside a domain folder.
- Unit tests use no MySQL or shared database; in-memory SQLite fixtures are fine (that is how
  `update_sql_*` methods are tested).
