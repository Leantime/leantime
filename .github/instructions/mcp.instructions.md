---
applyTo: "app/Domain/*/Tools/**"
---

# MCP tool review rules

- A tool is thin: validate and shape the input, call one service method, format the result.
  Business rules and permission checks live in the service; `GuardedServices` enforces
  `#[RequiresPermission]` on it. A second permission check in the tool is not needed.
- Hints (`ToolHintsTest` requires all three on every tool):
  - `IsReadOnly`: the tool changes nothing.
  - `IsDestructive`: the tool can change or remove existing data. Edits count, because they
    overwrite the old value. Creating, adding, linking or commenting is not destructive.
  - `IsOpenWorld`: the call can reach outside the workspace: a public link, an email, or a project
    notification (Slack, Discord, webhooks, email). Creating to-dos or comments, and status or
    due-date changes, notify.
- No `(int)` or `(bool)` cast before the service validates: `(int) "not-a-status"` is 0 and
  `(bool) "false"` is true, which bypasses the service's own checks. Pass the raw value or use
  `filter_var(..., FILTER_NULL_ON_FAILURE)`.
- The input schema and the description are a contract with the model: every parameter the code
  reads is in the schema, its type and wording match what the service accepts, and the
  description says what happens (including confirmation steps).
- User-written text returned to the model goes through `Str::sanitizeForLLM`. Longer text
  people wrote (descriptions, comments, doc, note and file content) goes through
  `PeopleText::wrap()` instead, which cleans it and marks it as someone's words, not instructions.
- A new tool that deletes something for good needs `confirm: true` and says so in its description.
- No tool moves money or changes payment or bank details.
- A `false`, `0` or empty result from the service is a failure: return an error, not success.
- A new tool is also listed in the McpServer plugin (it registers tools by hand): the PR says
  which plugins PR does that.
