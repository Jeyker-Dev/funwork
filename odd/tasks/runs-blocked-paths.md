Feature: runs-blocked-paths (Keystone task 120, v1: blocked paths only).
Branch: `feat/runs-blocked-paths` in funwork and keystone-companion (created from `master` / `main`). Delivery: `ask-on-risk`, one commit per work unit. Tests: Pest, `docker exec -u 1000:1000 funwork-laravel.test-1 php artisan test --compact --filter=...`; companion `vendor/bin/pest`. Pint: `vendor/bin/pint --dirty --format agent`.

## Specs

- **S1 — User's request (verbatim, 2026-12-29):** "Runs: per-project limits for commands and protected paths" (task 120). Original description: "Each project defines the commands an agent may run without asking, and the paths it may never touch (for example .env, migrations, or deploy files) without explicit approval."
- **S2 — v1 scope (verbatim from task 120):** "Suggested for v1 in a basic form (blocked paths only)." The allowlist of commands is out of scope for v1.
- **S3 — Decision ADR-036 (2026-12-29):** the server evaluates the project's blocked paths when the companion requests Ask permission. A command that touches a blocked path is not allowed without explicit approval in the approval card.
- **S4 — Matching (user confirmed "si", 2026-12-29):** the match is a simple substring check on the command text. No shell parsing. A match only adds a warning and requires explicit approval; it never refuses a command by itself.
- **S5 — Command field (user confirmed "si agrega command", 2026-12-29):** the companion sends the command text as an optional `command` field with each Ask permission request. Companions that do not send it fall back to `title`. Risk item 3 (contract).
- **S6 — Storage and defaults (confirmed by the user, 2026-12-30):** blocked paths are stored per project in a nullable JSON column. When null, the project uses the default list from `config/ask.php`, which is `.env`, `database/migrations/`, `.github/`, `Dockerfile`, `compose`, `scripts/deploy`. A project can override the list.
- **S7 — Out of scope now:** the command allowlist, blocked paths for agent runs (ReportAgentRunPermission), and the settings UI. The settings UI is a later task; v1 is editable only from the database or a later screen.

### Open (not decided)
- **O1 — Settings UI.** Who edits the list and where it lives in the app. Not decided; S7.

## Tasks

| ID | Specs | Route | Status | Commit / evidence |
|----|-------|-------|--------|-------------------|
| T1 | S3, S4, S6 | funwork, inline: migration, config defaults, `Project::effectiveBlockedPaths()`, match in `ReportAskPermissionAction`, card row. RED: 3 failed (flag, override, defaults), card RED 1 failed. Risk item 2 and item 3. | Done | funwork `7c63b7e` |
| T2 | S5 | funwork, inline: optional `command` on `ReportAskPermissionRequest` (max 2000), used for matching before `title`. RED: 2 failed. Risk item 3. | Done | funwork `260cb5f` |
| T3 | S5 | keystone-companion: send `command` from `rawInput.command` on the first report and on retries; run permissions unchanged. RED: 1 failed (no `command` key). Risk item 3. | Done | companion `bd9d989` (amended to name the contract risk) |
| T4 | S1–S7 | focused tests, full funwork suite once, companion suite once, Pint in both repos. | Done | See results below |

### Results (observed)

- funwork full suite: 1650 passed, 2 skipped (8249 assertions).
- companion full suite: 219 passed (1068 assertions).
- Pint: passed in both repos on the changed files.

### S → tests map

- S1, S2: no code (request and scope).
- S3 server: `AskBlockedPathsTest` "flags an ask permission whose command names a default blocked path", "uses the project blocked paths instead of the defaults when the project overrides them".
- S3 card: `AskBlockedPathCardTest` "shows the blocked path on a command that names it and still lets the command be allowed".
- S4 (no refusal, substring): `AskBlockedPathsTest` "does not flag an ask permission whose command names no blocked path"; the card test above checks the command can still be allowed.
- S5 server: `AskBlockedPathsTest` "flags a blocked path from the command text even when the tool title hides it", "rejects a command longer than the allowed length".
- S5 companion: `AskAgentDriverTest` "sends the command text with each Ask permission request when the tool call carries it".
- S6: `AskBlockedPathsTest` "keeps the default blocked paths when a project has not overridden them".
- S7: no code.

## Log

- **L1 — User's original request (verbatim):** "Tarea 120" (from the task "Runs: per-project limits for commands and protected paths", description quoted in S1).
- **L2 — Decision (2026-12-29, verbatim):** "evaluar en el servidor" (answer to: evaluate on the server or in the companion). ADR-036.
- **L3 — Decision (2026-12-29, verbatim):** "si" (answer to: match the path in the command text, no shell parsing).
- **L4 — Decision (2026-12-29, verbatim):** "si agrega command" (answer to: add the `command` field to the contract).
- **L5 — Finding (2026-12-29):** the permission request had no command text. The companion sends `title` = tool title, or the command only when the tool title is empty (`ActiveAgentAsk::handlePermissionRequest`). That is why S5 exists.
- **L6 — Correction:** the companion commit first said `Risk: none`. The payload changes, so it is item 3. Amended before any push.
- **L7 — Not verified:** the migration was run only in tests, not in the development database or production. Older companions are assumed to ignore the unknown `command` field (Laravel ignores unknown input); not tested end to end against a real companion.
- **L8 — User decision (2026-12-30, verbatim):** "Sí, confirmo" (answer to: confirm the default blocked path list in S6). S6 is no longer an assumption.
- **Next step:** none in code. Push, PR and merge stay with the user.
