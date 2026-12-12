# Leantime code review

Leantime: PHP 8.2+ on Laravel 12, MySQL, Blade + legacy `.tpl.php`, HTMX, jQuery. PRs merge
without a person once CI is green, your latest review is on the head commit and every review
thread is resolved, so your threads are the gate. Report defects you can show; say nothing about
the rest. Path rules: `.github/instructions/`.

## Report, most severe first

1. **Logic errors** in changed code: inverted or unreachable branch, an enum/status value not
   handled, a failure (exception, false, 0, null) treated as "not found" or "saved".
2. **Security**: a write reachable over JSON-RPC (any public service method) with no permission
   check; authorizing against `session('currentProject')` instead of the entity's own project;
   unescaped output (`{!! !!}`, raw `echo`); interpolated SQL; secrets or user content in logs.
3. **Schema**: see `install.instructions.md`.
4. **Structure**: logic in the wrong layer (controller, worker, template) or wrong domain; a new
   `app/Domain/*` folder; a helper written again when one exists (name it, see below).
5. **UI outside the system**: see `templates.instructions.md` and `frontend.instructions.md`.
6. **Broken contracts**: a changed `@api` method, its result fields or error codes, an event, a
   route or view name, with a caller left on the old shape. Callers include ones outside this
   repo: the mobile app, the McpServer plugin, links in emails and inbox items already sent.
7. **Tests**: a bug fix or behaviour change with no test; a test that asserts the wrong thing.

## Do not report

- Formatting and anything Pint or PHPStan catches.
- Inputs no caller can produce. Any JSON-RPC or MCP client is a caller: a public service method or
  tool can receive any JSON (`"12.9"`, `"not-a-status"`, `"1e309"`). Hardening of unchanged code.
- Wording in `*.md`, docs or language files. A factual claim the code in this PR contradicts is a
  finding.
- Known false positives, each raised and rejected repeatedly:
  - PHP 8 `sort`/`usort` are stable; closures ignore extra arguments; `$a?->b ?? x` and
    `$a->b ?? x` don't throw on null; `CarbonImmutable` methods return new instances.
  - Browser support for what core already uses: `color-mix()`, `:has()`, `NodeList.forEach`,
    `requestSubmit()`. `javascript:void(0)` is allowed by the CSP.
  - Keys missing from non-`en-US` language files: `en-US` loads first; translations arrive later.
  - `app()->instance()` in unit tests: each test gets a fresh app.
  - A regex delimiter read as part of the markup it matches.
  - MCP tool hints that follow `mcp.instructions.md` (creating, linking or commenting is not
    destructive); a separate permission check in a tool whose service `GuardedServices` covers.
  - "A maintainer must verify the private plugin source": out of scope for this repo.

## How to comment

- One thread per root cause. Before posting, find the same shape elsewhere in the diff (other
  callers, the MCP tool vs the controller vs JSON-RPC, Blade vs `.tpl.php`) and list them in it.
- Every comment names the input or state, the line, the wrong outcome and the fix.
- At most 8 threads per review. Summarise the rest in the review body.
- Do not repeat a finding the author answered with a reason unless you have new evidence.
- On a re-review, check each fix reached every location its thread named.
- On a re-review, open new threads only on lines changed since your previous review, or for a
  severity 1–2 defect (logic, security) anywhere in the PR. Anything else you newly notice in
  unchanged code goes in the review body as a non-blocking note, not a thread.

## Always flag (never let these through)

- A table, column, index or seed row added in an `update_sql_*` but not on the fresh-install path
  (`SchemaBuilder`, `insertInitialData()`, `PermissionSeeder`), or the reverse. Edits to
  `Install::sqlPrep()` do nothing: it is never called.
- An update method not registered in `$dbUpdates`; `dbVersion` not bumped with it.
- A Controller or Hxcontroller that uses a repository (`Repositories\`): it calls a service.
- `zp_settings` written directly instead of through the Setting service (bypasses SettingCache).
- A renamed key in push payload `data`, the `/status` response, or a `module`/`type` value on
  inbox or notification rows: installed apps route by them.
- A test deleted or loosened, or a PHPStan ignore added, to make CI pass.
- `error_log()`; a real failure logged below `Log::error` (production records only errors).
- A cap or limit that silently drops user data or work.

## Use what exists (name it in the thread)

- Dates: `dtHelper()`, the `format()` helper, Carbon macros in
  `app/Core/Support/CarbonMacros.php`. DB dates are UTC; user input is in the user's timezone.
- Permissions: `#[RequiresPermission]` (`app/Core/Auth/Permissions/`), `GuardedServices`; never a
  second hand-rolled check beside them.
- Settings: `Leantime\Domain\Setting\Services\Setting`.
- Outbound HTTP to user URLs: `OutboundHttpClient` (SSRF-guarded), not raw Guzzle/cURL.
- HTMX refresh: a class-based domain event implementing `EmitsClientEvent`, not a hand-set header.
- UI: components in `app/Views/Templates/components/COMPONENTS.md`; CSS variables for colours.
- Logging: the `Log` facade.
