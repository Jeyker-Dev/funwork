# Ask with the local agent (Keystone task #16, F3)

Objective: Ask the Brain can answer through the user's paired computer: Antigravity (`agy acp`) runs in the linked repository in read-only `plan` mode and streams the answer into the Ask conversation, without an API key.
Branch: `feat/ask-local-agent` (funwork) and `feat/ask-agent` (keystone-companion) · Delivery: `ask-on-risk`, one commit per task · Test runner: Pest in both repos.

## Specs

- **S1 — Source per conversation.** Ask's composer gets a source selector with two groups: "Your computer" (one entry per device of the user that is online, has the project linked and Antigravity detected, labelled "Antigravity · <device name>", subtitle "Reads your linked repo · read-only") and "API connections" (the user's existing `AiConnection`s). Offline or unlinked devices show disabled with "Offline". The choice is stored on the conversation (`companion_device_id` nullable, alongside the existing `ai_connection_id`; exactly one source is active) and can be changed between messages. Without any API connection, Ask still works when a device is ready.
- **S2 — Ask job, ids only.** Sending a message with a computer source creates the pending assistant `AiMessage` and a `CompanionJob` of a new type `AskAgent` whose payload holds the message id only. Same guards as agent runs: owner, device online, project linked, Antigravity detected; otherwise a `BusinessRuleException` with a clear message in the composer.
- **S3 — Companion fetch.** A device-scoped endpoint returns, for that job's message only: the project id, the conversation history (previous user/assistant messages, capped by a named constant), the new question, and the project context text produced by `BuildProjectContextAction`. A device token reaches only its own ask jobs.
- **S4 — Read-only run.** The companion runs `agy acp` with `cwd` = the linked repository (the user's checkout, no worktree, no branch), sets the ACP session mode to `plan` right after `session/new` (if it fails, the ask fails), and sends one prompt: project context + history + question. Every `session/request_permission` is answered with the reject option immediately; Ask never runs commands, edits files or calls MCP tools. One new ACP session per question (stateless; history comes from Keystone).
- **S5 — Streaming answer.** `agent_message_chunk` text is sent in short batched requests and appended to the assistant message content, so the Ask page (already polling every 2s while a reply is pending) shows it growing. `file://` markdown links are reduced to their label. Files the agent read (`tool_call` kind `read`) are reported as repository-relative paths and stored on the message (capped list). Thoughts are not stored.
- **S6 — Finish and failure.** On `stopReason` the companion reports completion with token usage; the message becomes completed with model label "Antigravity". Errors, a timeout (named constant, e.g. 5 minutes) or the device going offline mark the message failed with a user-facing reason, and the existing Retry works. One ask at a time per device can run alongside an agent run; asks never block agent-run approvals polling.
- **S7 — UI.** Assistant messages from a computer source show "Antigravity on <device name>" above the reply and a collapsible "Read N files: …" line below it. Prototype: Stitch "Keystone - Ask with Local Agent Source Selector".
- **S8 — Isolation.** A user sees and uses only their own devices and conversations. No absolute paths are stored (paths relative to the linked repo; anything outside it is dropped from the "read files" list).

### Evidence
- 2026-12-01 probe: `agy` 1.5.20 in `plan` mode read `notes.txt` without asking, answered "The number written in notes.txt is 42", did not create a requested file, and sent `session/request_permission` for an MCP tool (denied). It can read outside `cwd` (its own `~/.gemini` config).

### Out of scope
- Model selection (ACP exposes `models.availableModels`; goes to Execution v2, task #107). Other agents. Ask creating tasks from answers.

## Tasks

| ID | Specs | Route | Risk | Status | Commit |
|----|-------|-------|------|--------|--------|
| T1 | S1, S2, S3, S5 (server), S6, S7, S8 | Antigravity, funwork, after Stitch | item 2 (device-scoped endpoint, job authority), item 1 (migration) | done | `c0a7292` |
| T2 | S3 (client), S4, S5, S6 | Antigravity, keystone-companion | item 2 (process launch, permission auto-deny) | done | keystone-companion `93cdd52` |

## Log

- **L1 (2026-12-01, user, verbatim):** "si arranquemos con f3"
- **L2 (2026-12-01, user decision):** the agent may read the linked repo (read-only, plan mode, nothing executed) instead of only Keystone context.
- **L3 (2026-12-01, evidence):** plan-mode probe above; Stitch mockup reviewed.
- **L4 (2026-12-01, evidence):** T1 implemented on `feat/ask-local-agent`. Full `php artisan test --compact` passed (1193 passed, 2 skipped Fortify-disabled auth tests, 5782 assertions; 15 new T1 tests with 259 assertions), `vendor/bin/pint --dirty --format agent` passed, `pnpm run build` succeeded, and browser verification at 1440x900, 768x1024, and 390x844 in light and dark mode passed with 0 console/network errors and no horizontal overflow.
- **L5 (2026-12-02, T2 review):** keystone-companion `93cdd52` on `feat/ask-agent`: shared ACP launcher/lifecycle/batching extracted and reused by agent runs, `ActiveAgentAsk` in `plan` mode with every permission answered by a `reject*` option (or `cancelled` when none exists, never `allow`), 300 s timeout. 65 Pest tests pass on a clean clone; Pint passes. Local E2E against Sail: the agent read `notes.txt` in a linked scratch repo and answered `7492-ALPINE` with "Read 1 file: notes.txt"; the repo stayed clean; the test device was revoked. MySQL migrate/rollback of the T1 migration verified; full funwork suite 1193 passed, 2 skipped.
