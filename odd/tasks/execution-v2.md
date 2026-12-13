# Execution module v2: Runs module (Keystone task #107)

Objective: a Runs module per project to list, follow and review agent runs, with the analysis and decision happening in Ask first and the run starting only from a brief the user has confirmed.
Branch: `feat/execution-v2` (created 2026-12-12 from `master`; merged into `master` when the feature closes) · Delivery: `ask-on-risk`, one commit per task · Test runner: Pest (`php artisan test --compact`) on the server; Pest in `keystone-companion`.

## Specs

- **S1 — Runs module, no chat of its own.** The Runs module is a list and a detail view per project. It has no chat. Ask is the project chat. Each run has its own reply box for follow-ups.
- **S2 — Primary action on a task: "Discuss in Ask".** It opens a new Ask conversation with the task as context (title, acceptance criteria, specs). Analysis and decision happen there.
- **S3 — "Start run" is secondary.** It launches a run with the brief confirmed in that conversation. The device and agent picker is the last step before launch, not the starting point.
- **S4 — Brief from a draft, confirmed by the user.** Ask generates a draft brief from the decisions in the conversation, citing the messages it comes from. The user reviews, edits and confirms it. Only a confirmed brief can start a run. The brief is stored as a snapshot per run; editing the conversation later does not change a run that already started. The task's acceptance criteria stay the specification; the brief references them. The confirmed steps of the task are part of the brief (S13, S14).
- **S5 — Multi-turn runs.** A run that is waiting for the user stays open ("waiting for you") instead of closing at `end_turn`. The user replies from the run's reply box, as a follow-up in the same ACP session, or with `loadSession` if the process was stopped.
- **S6 — Agent, model and mode.** Mode via ACP `session/set_mode` (for example plan first, then execute). Model from the models the agent reports. Only agents detected on the user's computer with the `ask` capability are offered.
- **S7 — Agent order.** OpenCode is the first additional agent (ACP through `opencode acp`). Codex comes after its ACP support is verified; it has no official ACP mode and needs a third-party adapter. Gemini CLI is deprioritized: the Pro plan now goes through Antigravity, and Gemini CLI use is by API.
- **S8 — Honest usage.** Show only numbers the agent really reports: context used and size, run duration, commands run, files touched, and cost when the agent reports it. Never invent plan or quota limits; ACP does not expose them for Antigravity.
- **S9 — Approvals and command flood.** A sticky pending-approval card is always visible, so the user never scrolls to allow or deny. Resolved commands collapse into one expandable line. The feed follows the latest event, with a toggle to pause following.
- **S10 — Reviewable view.** The run's checklist is the task steps (S14), updated from ACP `plan` updates. The changes tab shows a live per-file diff while the agent writes. Before approving a command, show it with the agent's preceding reasoning.
- **S11 — No gate for now.** A recorded decision is not required before a run. Revisit only if usage shows the need.
- **S12 — "Do with agent" is superseded** as the primary path. It survives only as the label of the secondary action, or is dropped.
- **S13 — Task steps (decided 2026-12-12).** A task can have steps: an ordered list in table `task_steps` with title, position, status (`pending`, `running`, `done`) and `completed_by_run_id`. Steps are how the work is executed; they are not acceptance criteria. Acceptance criteria stay the markdown checklist in the task description and define "done". The steps are proposed in Ask when the brief is drafted (T2) and confirmed by the user like the rest of the brief. The task panel shows them in their own section, separate from the description checklist.
- **S14 — Steps in the run.** The confirmed steps are the run's plan. The ACP `plan` updates of the run map onto those steps and set their status. Items the agent adds by itself show as "extra" and do not change the confirmed steps. The brief snapshot of each run (S4) includes the steps that existed when the run started. Later edits to the task do not change a running run.

### Open (not decided)

- **O1 — Worktree setup command.** How a project declares the command that prepares dependencies in a run worktree (for example `composer install`), and who may set it. It runs on the user's computer, so its safety must be decided before implementation.
- **O2 — Brief selection detail (decided 2026-12-13).** The draft covers the whole conversation, capped to the most recent messages that fit the model context. The decision in S4 fixes the flow.

### Assumptions

- A task-to-Ask link is needed; it does not depend on task #111.
- Launching a run from an Ask answer depends on task #111 ("actions from answers"), which is in Todo.
- The Runs UI is prototyped in Stitch before code, per the user's rule for UI changes.

### Out of scope (later)

- Codex driver (until S7 verification).
- Comparing two agents side by side (#119), handoff between runs (#121), per-project limits (#120).

## Tasks

| ID | Specs | Route | Risk | Status | Commit |
|----|-------|-------|------|--------|--------|
| T1 | S2, S4 | Ask link to task (`ai_conversations.task_id`, Discuss in Ask). Focused tests 4 passed; Ask, action and model suite 22 passed; full suite 1293 passed, 2 skipped | item 1 (nullable FK migration), item 2 (cross-project and task view authorization) | done | `e380d0e` |
| T2 | S4 | Ask run brief: `run_briefs` draft and confirm, citations, per-run snapshot field on `agent_runs`. Focused 18 passed (107 assertions); Actions, Livewire Projects and Companion suites 478 passed (2927 assertions). Open: Ask layout not checked in a browser; live provider replies not checked; snapshot is filled by T6 | item 1 (two migrations, nullable json `brief`), item 2 (who may request, edit, or confirm; snapshot contents), item 5 (extra model call per draft) | done (T6 fills the snapshot) | `2d5ea92` |
| T3 | S1, S8, S9, S10 | Stitch screens approved (Run view, Project list). Project runs list with filters, route `project.runs`, sidebar item, `aria-controls` on run view tabs. Focused 11 passed (103 assertions); Projects and Tasks suites 196 passed (1420 assertions). Open: run view follow toggle and collapsed commands feed from the approved design (S9) not built; status label "Waiting for approval" in the list vs "Awaiting approval" elsewhere; browser check reported by the agent, not repeated here | item 2 (run list shows per-project run details; authorized by project view) | partial | `c59710a` |
| T4 | S5 | run reply box and ACP follow-up | item 2 (permission authority), item 4 (live session state) | pending | |
| T5 | S6, S7 | OpenCode driver in `keystone-companion` | item 2 (process launch), item 5 (new dependency) | pending | |
| T6 | S3, S12 | "Start run" secondary action on the confirmed brief in Ask, reusing the device and agent picker; the run prompt uses the brief snapshot; "Run with agent" removed from the task panel (decided 2026-12-13). Focused: RunBrief 26 passed (161 assertions), AgentRun 57 passed (505 assertions); Actions, Livewire Projects, Companion and Models suites 530 passed (3115 assertions); after the copy fix, task and project page tests 185 passed (1317 assertions). Open: Ask layout and picker not checked in a browser | item 2 (launches a process on the user's computer; device and task authorization in StartAgentRunAction) | done | `9c5e4ed` |
| T7 | O1 | Worktree setup command design | item 2 (runs on the user's computer) | pending, needs decision | |
| T8 | S13 | `task_steps` table, model, factory, and policy (steps follow the task's view/update rules). Focused 7 passed (25 assertions); Models, Authorization and Tasks suites 78 passed (316 assertions) | item 1 (new table, FKs with cascade and nullOnDelete), item 2 (who may change steps) | done | `51c04ad` |
| T9 | S13 | Steps section in the task panel, separate from the description checklist. Stitch screen approved (`node_5553521093897036043`). Focused 18 passed (96 assertions); Livewire, Actions, Models and Authorization suites 335 passed (1505 assertions) | item 2 (step add and reorder for owned tasks, enforced by policies) | done | `919d367` |
| T10 | S14, S10 | ACP `plan` updates map onto the run's steps by title; unmatched entries are stored as extras on the run; the run page shows the plan. Focused 20 passed (69 assertions); Companion, Actions and Tasks suites 391 passed (2406 assertions). Open: companion does not forward `plan` yet; per-run snapshot is T2 | item 1 (nullable `plan_extras` column), item 2 (device-scoped event endpoint writes steps), item 4 (plan updates racing with user reorder, mitigated by lock) | done (Keystone side); companion side pending | `ca564ef` |

## Log

- **L1 (2026-12-12, user's request, verbatim):** "ok empecemos a analizar y discutir sobre la tarea 107"
- **L2 (2026-12-12, decisions):** No separate chat in Runs; "Discuss in Ask" is the primary action; "Start run" becomes secondary; the brief is a confirmed draft stored per run. Recorded in Keystone task #107.
- **L3 (2026-12-12, user's request, verbatim):** "crea el documento de especificación"
- **L4 (2026-12-12, agent order):** OpenCode first, verified locally: ACP handshake and session work with the free tier at version 1.19.6; a prompt returned `end_turn`. Codex deferred until its ACP path is verified.
- **L5 (2026-12-12, prototype status):** Stitch screen "Runs - Run view" accepted after two edits. It covers the status header, plan checklist, sticky approval with the agent's reasoning, collapsed command feed, follow toggle, brief snapshot, changes/tests/criteria tabs, usage, and the reply box shown only in "Waiting for you". Minor items recorded and accepted as design debt, not reopened in Stitch: (a) one `TaskBoardTest` line remains in the resolved commands feed, where `TaskCsvExportTest` would be fully uniform; (b) tabs and the follow toggle lack `aria-controls`; (c) the 390 px and 1440 px renders were checked from HTML only, not visually, so the implementation must verify both in the browser.
- **L6 (2026-12-12, user's decision, verbatim):** "sobre la primera seguiremos por la rama" (branch for the feature; T1 implemented on it, not yet committed).
- **L7 (2026-12-12, user's decision, verbatim):** "si hagamoslo de esta manera" (option B for subtasks, with the rule that acceptance criteria stay the description checklist and steps are separate). Added as S13, S14, S10 and S4 changes, and T8 to T10.
- **L8 (2026-12-12, evidence):** T8 committed as `51c04ad`. Migration `task_steps` with cascade on `task_id` and nullOnDelete on `completed_by_run_id`; `Task::steps()` orders by position then id; `TaskStepPolicy` delegates to `TaskPolicy`. Verified by re-running focused and suite tests before commit.
- **L9 (2026-12-12, evidence):** T9 committed as `919d367`. Steps section after the description, with add and move up/down through `AddTaskStepAction` and `MoveTaskStepAction`. The description and its checklist are unchanged. Stitch differences kept open: the panel does not use the label "Acceptance criteria", and the run link points to the existing `show.agent-run` route. `MoveTaskStepAction` and `AddTaskStepAction` use `DB::transaction()`; project rules prefer Eloquent, kept as a reviewed exception.
- **L10 (2026-12-13, evidence):** T10 committed as `ca564ef`. Plan updates map onto the task's steps by trimmed, case-insensitive title, under a lock on the task's steps. Unmatched entries are stored in `plan_extras` and change no step. Verified by re-running focused and suite tests before commit. Still open: the companion does not forward ACP `plan` updates (separate change in `keystone-companion`), and the per-run snapshot of steps belongs to T2.
- **L11 (2026-12-13, user's decision, verbatim):** "Toda la conversación" (O2: the run brief draft covers the whole conversation, with a cap on messages to fit the model context). T2 planned: `run_briefs` table, generation with citations, confirm action, per-run snapshot on `agent_runs`.
- **L12 (2026-12-13, evidence):** T2 committed as `2d5ea92`. Draft generation runs in the background through the reply path, citing the messages it uses. Confirm, edit (new draft after confirmation), and per-run snapshot are implemented; the snapshot is stored on `agent_runs.brief`. Verified by re-running focused and suite tests before commit. Not verified: Ask layout in a browser and real provider replies.
- **L13 (2026-12-13, user's decision, verbatim):** "Quitarlo" (remove the "Run with agent" button from the task panel, per S12; the picker modal stays and is reused by "Start run" in Ask).
- **L14 (2026-12-13, evidence):** T6 committed as `9c5e4ed`. "Start run" is a secondary action on the confirmed brief in Ask and opens the existing picker. Starting a run stores the brief snapshot in the same transaction and the run's prompt uses it; runs without a snapshot keep the task prompt. The task panel's "Run with agent" button is removed. The empty-state copy now points to Ask. Verified by re-running focused and suite tests before commit. Not verified: Ask layout and picker in a browser.
- **L15 (2026-12-13, evidence):** T3 committed as `c59710a`. The project runs list is built with status and agent filters, counts, empty and no-results states, and metrics only when the agent reported them. It is linked from the project sidebar after Ask. Verified by re-running focused and suite tests before commit. Not built yet: the run view's follow toggle and collapsed commands feed (S9). The "Waiting for you" chip waits for T4. Not verified here: the browser check at 390, 768, and 1440 px.
