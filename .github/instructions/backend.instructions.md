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

## JSON-RPC, MCP and `@api`

- Every public service method is callable over JSON-RPC. A new public method that reads or writes
  another user's or project's data needs an authorization check against that entity's project.
- `@api` methods take and return plain types or models; changing a parameter name or type
  breaks API callers and MCP tools. Check `app/Domain/*/Tools/` for callers.
- Numeric ids from requests: validate with `filter_var(..., FILTER_VALIDATE_INT)`; a bare
  `(int)` cast turns `"abc"` into 0 and `2.5` into 2.

## PHP

- Strict parameter and return types on new and changed methods; phpDoc on every method changed.
- Dates: `CarbonImmutable` / `dtHelper()`. Read from the DB as UTC; return to users in their
  timezone (`AbstractEntityFormatter::formatDate`).
- Config: in `app/Core/Configuration/laravelConfig.php`; a user-editable value is a `LEAN_*`
  variable added to `config/sample.env`. No new files in `config/*.php`.
- Events: prefer class-based events for new events.

## Tests

- Tests live under `tests/` mirroring `app/`, never inside a domain folder.
- Unit tests have no database. A test that needs one is an acceptance test.
