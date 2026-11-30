# Agent runs (Keystone task #16, F2)

Objective: from a Keystone task, start an Antigravity (`agy acp`) run on the user's paired computer, inside its own git worktree, with live logs, command approval from the Keystone web UI, and the resulting diff.
Branch: `feat/agent-runs` · Delivery: `ask-on-risk`, one commit per task · Test runner: Pest (`php artisan test --compact`) on the server, Pest in `keystone-companion`.

## Specs

- **S1 — Agent allowlist, Antigravity first.** F2 supports one agent: Antigravity, launched as `agy acp` over stdio with an argument array (never a shell). The companion only launches binaries from its fixed allowlist; the server names the agent with an enum value, never a path or a command. `--dangerously-skip-permissions` is never passed. Other agents (Claude Code, Codex, Gemini CLI) are later work and must fit the same ACP driver.
- **S2 — Local repository mapping.** Repository paths live only on the computer. A new companion command `keystone-companion link <project-id> <path>` stores the mapping in the companion config (same 0600 file), validates that the path is a git repository, and `unlink`/`status` show or remove it. The heartbeat reports only the project ids that are linked, never paths. The server offers "Run with agent" only for projects linked on an online device.
- **S3 — Starting a run.** On a task, the owner picks an online device that has that project linked and Antigravity detected, and starts a run. The server creates an `agent_runs` record (user, device, project, task, agent, status, branch name, timestamps) and an `AgentRun` job whose payload holds the run id only. The companion fetches the run details (task title and description as the prompt, agent, project id) from an authenticated endpoint scoped to its own device.
- **S4 — One worktree per run.** The companion creates a worktree from the linked repository's current `HEAD` on a new branch `keystone/run-<run id>`, in a directory outside the repository, and runs the agent with that worktree as its `cwd`. It never touches the user's checkout. File edits by `agy` are auto-approved by the agent (observed in the ACP probe), so the worktree is the guard for edits.
- **S5 — Live events.** The companion forwards ACP `session/update` notifications as run events: agent messages, thoughts, tool calls with their status, kind and diff, usage and the session title. Events are sent in batches with short requests (no long polling, the app runs on Octane/FrankenPHP), stored in order per run, and capped in size per event (named constant). The run page shows them live by polling only while the run is active.
- **S6 — Command approval in the Keystone web UI.** When `agy` sends `session/request_permission` (observed for `run_command`, kind `execute`, options `allow` / `deny`), the companion reports it as a pending permission request with the command title and options. The run owner sees it on the run page and clicks Allow or Deny. The server only accepts a decision for a pending request of that run, from the run owner, with one of the options the agent offered; it never sends a new command. The companion relays the chosen `optionId` back to `agy`. A request with no decision within 5 minutes (named constant) is denied by the companion.
- **S7 — Responsive polling during a run.** While a run is active the companion checks for decisions and new jobs every 2 seconds (named constant), and returns to the 15-second heartbeat when idle. The agent process runs as a child process so heartbeats and polling never block on it.
- **S8 — Finish, diff and cancel.** When the prompt ends (`stopReason`), the companion commits the worktree changes on the run branch, reports the status (completed, failed, cancelled), the stop reason, token usage, the diff stat and the unified diff (capped in size, named constant), and leaves the branch for the user to review or merge locally. The owner can cancel an active run; the companion sends ACP `session/cancel`, then stops the process. A run whose device stops sending heartbeats is marked failed after the online window.
- **S9 — Isolation and safety.** A user sees and controls only their own runs. A device token reaches only that device's runs, events and permission requests. Nothing from one user's run is visible to another user. No secret, token or absolute path is stored in run events beyond what the agent itself printed in tool output.
- **S10 — Run UI.** A "Run with agent" action on the task, a run page with the event stream, the pending approval card, the diff and the branch name, and the run history on the task. Prototyped in Stitch before code.

### Assumptions
- The prompt is the task title plus description; a custom extra instruction field is out of scope for F2.
- One active run per device at a time.

### Out of scope (later)
- Claude Code, Codex and Gemini CLI drivers; multi-turn follow-ups (`loadSession`); opening a PR from the run branch; F3 Ask provider.

## Tasks

| ID | Specs | Route | Risk | Status | Commit |
|----|-------|-------|------|--------|--------|
| T1 | S3, S5, S6, S8, S9 | Antigravity | item 2 (device-scoped endpoints, approval authority), item 1 (migrations), item 4 (permission decision races) | done | `9d848f1` |
| T2 | S1, S2, S4, S5, S6, S7, S8 | Antigravity, `keystone-companion` | item 2 (process launch, allowlist), item 4 (child process and polling) | pending | |
| T3 | S10, S2 (offer rule) | Antigravity, after Stitch mockup | item 2 (approve only own pending requests) | pending | |

## Log

- **L1 (2026-11-30, user's request, verbatim):** "dale, arranquemos con F2"
- **L2 (2026-11-30, user, verbatim):** "ok veo que si funciona con esos agentes o proveedores pero realmente el que mas queria era el de antigravity y pense que con esto iba a funcionar"
- **L3 (2026-11-30, evidence):** Installed the official Antigravity CLI `agy` 1.5.20 and probed `agy acp`. ACP v1 over stdio, `loadSession` supported. `write_file` edits ran without a permission request; `run_command` sent `session/request_permission` with options `allow` (allow_once) and `deny` (reject_once), request id as a string. Prompt ends with `stopReason: end_turn` and token usage.
- **L4 (2026-11-30, user decision, verbatim):** "en la web de Keystone" — command approvals happen in the Keystone web UI. This supersedes the "approval on the computer by default" part of companion-channel L4; the safeguards are in S6.
- **L5 (2026-11-30, evidence):** F1 ping round trip was 8000 ms because the companion only polls on its 15-second heartbeat; S7 adds 2-second polling while a run is active.
- **L6 (2026-11-30, T1 — S2 server, S3, S5, S6, S8, S9, commit `9d848f1`):** Extended `POST /api/companion/heartbeat` with optional `linked_project_ids` filtered to projects owned by the device's user (paths/non-ints rejected; omitting preserves existing IDs). Added `CompanionJobType::AgentRun`, `AgentRunStatus`, `AgentKind` (`Antigravity`), `AgentPermissionStatus`, migrations/models/factories for `agent_runs` (`MAX_DIFF_BYTES = 262144`, `keystone/run-<id>`), `agent_run_events` (`MAX_EVENT_PAYLOAD_BYTES = 32768`, unique `(agent_run_id, sequence)`), and `agent_run_permissions` (`DECISION_TIMEOUT_SECONDS = 300`, `delivered_at` for once-only delivery). Added `StartAgentRunAction` (owner, online, linked project, Antigravity detected, one active run per device, ids-only job payload), device-scoped `/api/companion/runs/{run}` endpoints (`GET /`, `POST /events`, `POST /permissions`, `GET /permissions/decisions`, `POST /finish`) with a `companion-agent-run` 120/min per-device rate limiter, `AgentRunPolicy`, atomic `DecideAgentRunPermissionAction`, `CancelAgentRunAction`, and `companion:expire-runs` scheduled every minute. Observed RED first (`19 failed`), then GREEN: T1 agent run tests `19 passed (262 assertions)`, all Companion tests `75 passed (659 assertions)`, full suite `1162 passed, 2 skipped (5359 assertions)`, and `vendor/bin/pint --dirty --format agent` pass.
