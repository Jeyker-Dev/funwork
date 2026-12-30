# Ask approvals show the folder where a command runs (Keystone task #124)

Objective: every command approval in Ask shows the folder it will run in, so the developer sees where a command runs before allowing it.
Branch: `feat/ask-command-folder` (to create from `master` before the first commit) · Delivery: `ask-on-risk`, one commit per work unit · Test runner: Pest (`docker exec -u 1000:1000 funwork-laravel.test-1 php artisan test --compact --filter=...`); Pint `vendor/bin/pint --dirty --format agent`. Companion: `vendor/bin/pest` in `keystone-companion` (branch to create from `main`).

## Specs

- **S1 — The observed problem.** "Observed 2026-12-02: an Ask run in funwork listed files in /home/jeyker-dev/Work/keystone-companion after a get_task call was cancelled. Commands ran read-only (find), but they left the repo linked to the project."
- **S2 — Why it matters.** "Why it matters: S2 of ask-controls states that commands run in the linked repository. The app does not enforce that boundary today."
- **S3 — Chosen option (ADR-035, 2026-12-29).** The approval card shows the folder a command runs in, next to the command text. The companion sends that folder with each permission. The server shows it as received and does not validate it by parsing the command. Rejecting `cd` or absolute paths by shell analysis was rejected as fragile.
- **S4 — Risk.** Item 2 (approval boundary): a test must prove that a command outside the linked repository is shown with its folder. Item 3 (contract): the companion sends the folder, so the permission payload changes and gets its own commit.
- **S5 — Old companion.** A companion that does not send the folder shows "Unknown folder" on the card (wording decided in L7; the task text said "carpeta desconocida"). It does not block the command.
- **S6 — Out of scope now.** A hard limit in the companion that refuses commands outside the repo. It is a later decision, if the owner asks for it.

### Open (not decided)

- **O1 — Hard limit.** Whether the companion also refuses commands outside the linked repo. Not decided; S6.

## Tasks

| ID | Specs | Route | Status | Commit / evidence |
|----|-------|-------|--------|-------------------|
| T1 | S3, S4 (item 3) | inline, server: accept the folder field on the permission payload, store it with the permission, own commit | Done | funwork `de8fd56`. RED: 2 failed (stores folder, not validated against repo), null case already passed as a pin. GREEN: `tests/Feature/Companion` + Ask broadcast 216 passed |
| T2 | S3, S4 (item 3) | companion repo `keystone-companion`: send the run's folder with each permission, own commit | Done | companion `4a7a24a` (branch `feat/ask-command-folder`). RED: undefined `folder` key. GREEN: Ask + run permission + warm session files 54 passed |
| T3 | S3, S4 (item 2), S5 | inline, approval card shows the folder, "carpeta desconocida" when absent | Done | funwork `8c37421`. RED: 2 failed. GREEN: `AskControlsUiTest` 10 passed. Wording decided in L7 |
| T4 | S1–S6 | focused tests per task, full suite once, Pint | Done | Final full funwork suite and Pint: see L8 |

## Log

- **L1 — User's original request (verbatim):** "Tarea 124".
- **L2 — Decision (2026-12-29, verbatim):** "sí, mostrar la ruta" (answer to: show the path in the card instead of shell-analysis rejection). Recorded as ADR-035.
- **L3 — User instruction (2026-12-29, verbatim):** "Sí, crearlo" (create the ODD feature document).
- **L4 — T1/T2 done (2026-12-29).** The folder rule lives in `ReportAskPermissionRequest` only (optional, string, max 1024, absolute path by regex `/…` or `X:\…`); the shared `ValidatesCompanionPermission` trait and the agent run endpoint are untouched. The DTO gets a nullable `folder`. Companion sends `realRepoPath` (the cwd given to the agent session, resolved) on first report and on retry; run permissions do not send it. The companion repo has no codegraph index, so it was read with grep.
- **L5 — FLAG, not decided (T3 / S5).** The card (`resources/views/components/projects/ask/permission-card.blade.php`) is entirely English via `__()` keys and the app has no `lang/` directory, so "carpeta desconocida" would be the only Spanish string on it. Also the card already says "Runs in your linked repository on :device", which contradicts a folder outside the repo shown next to it. Needs a decision on wording and on that line before T3.
- **L6 — Observed results after T1+T2.** funwork full suite: 1640 passed, 2 skipped (8216 assertions). Companion full suite: 218 passed (1066 assertions). Pint passed in both repos.
- **L7 — User decision (2026-12-29, verbatim):** "Unknown folder" (answer to: what text to show when the folder is missing). The card is English via `__()`, so the S5 text became "Unknown folder". The user did not answer the second part of L5: the line "Runs in your linked repository on :device" was left unchanged (an existing test asserts it) and was still open because the server cannot know whether a folder is inside the repository; closed in L9.
- **L8 — Final observed results.** funwork full suite: 1642 passed, 2 skipped (8229 assertions). Companion full suite: 218 passed (1066 assertions), run after T2 and not changed since. Pint passed in both repos.
- **S → tests map.**
  - S1, S2, S6: no code (problem, rationale, out of scope).
  - S3 server: `AskControlsEndpointsTest` "stores the folder the command runs in…", "stores a null folder…", "does not validate the folder against any repository path", "rejects a folder that is not an absolute path" (3 cases).
  - S3 companion: `AskAgentDriverTest` "sends the folder the Ask command runs in with each permission request".
  - S3 card: `AskControlsUiTest` "shows the folder next to a command that runs outside the linked repository…".
  - S4 item 2 (approval boundary): the same card test (command outside the repo shown with its folder, still allowable).
  - S4 item 3 (contract): the server and companion tests above; older companion = null-folder test.
  - S5: `AskControlsUiTest` "shows "Unknown folder" when the companion did not send a folder…".
- **L9 — User decision (2026-12-29, verbatim):** "Dejarla como está" (answer to: what to do with the "Runs in your linked repository" line). The line stays unchanged. Known limit: it can sit next to a folder outside the repository; the folder row is the source of truth for where the command runs.
- **Next step:** none in code. Push, PR and merge stay with the user.
