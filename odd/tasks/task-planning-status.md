# Task Planning Status (ADR-027)

Branch: `feat/task-planning-status`. Prior commits completed and untouched:
- `b6a8121` feat(tasks): add Planning as a task status
- `4c6312e` feat(tasks): show a Planning column on the task board
- `71ebdc0` refactor(tasks): render list status filters from TaskStatus cases

## Specs

### ADR-027 (verbatim)

- **Code:** `ADR-027` — `Planning como estado nuevo de la tarea (TaskStatus)` (`Accepted`, `2026-12-23`)
- **Context:**
  > Hoy una tarea tiene solo Todo, Doing o Done. Un plan confirmado en Ask no se ve en el tablero, y el brief, el plan y los pasos describen lo mismo en tres artefactos. Los clientes MCP y la importación de tareas usan el enum de estado, así que agregar un valor es un cambio de contrato.
- **Decision:**
  > Agregar `Planning` a `TaskStatus` como columna propia del tablero, entre Todo y Doing (Todo → Planning → Doing → Done). Se implementa en cuatro commits: contrato (enum, MCP, importación), tablero, transiciones desde Ask y Runs, y lecturas (dashboard, salud, historial, contexto, digest), cada uno con sus pruebas.
  >
  > Transiciones automáticas:
  > - Abrir la discusión de la tarea en Ask: la tarea pasa de Todo a Planning.
  > - Confirmar el plan y arrancar la run: la tarea pasa a Doing.
  > - La run termina con todos los pasos del plan en `completed` (bloque `keystone-plan`): la tarea pasa a Done.
  > - La run termina sin todos los pasos completados: la tarea queda en Doing, marcada como lista para revisar, y el usuario decide si la cierra.
  > - La run falla o se cancela: la tarea regresa a Planning, porque el plan sigue vigente pero no hubo entrega.
- **Consequences:**
  > - Beneficio: el tablero muestra qué tareas están en planeación, qué tareas tienen una run activa, y cuáles están terminadas, sin copiar estados a mano.
  > - Costo: cambia el contrato de MCP y de la importación; los clientes que usan el enum deben aceptar el valor nuevo.
  > - Done depende de la señal del plan, no solo de que la run termine. Si el agente no reporta los pasos, la tarea nunca pasa a Done automáticamente, y el usuario la cierra a mano.
  > - Pendiente: decidir si el brief se elimina (opción B) o queda opcional.

### Transition rules and constraints (from request, verbatim)

- **S1:** "Opening a task discussion in Ask moves a Todo task to Planning." (Leave tasks already in Planning, Doing, or Done unchanged. Verified entry point: `app/Actions/AiConversations/StartAiConversationAction.php`, called from `resources/views/components/projects/tasks/⚡task-detail-panel.blade.php` `discussInAsk`.)
- **S2:** "Confirming the plan and starting a run moves the task to Doing." (Keep `ConfirmRunBriefAction` and the brief flow untouched per open question. Verified entry point: `app/Actions/Companion/StartAgentRunAction.php`, called from `resources/views/components/projects/tasks/⚡run-with-agent-modal.blade.php` `startRun`.)
- **S3:** "A run completes with every plan step `completed`: task goes to Done." (Verified completion paths: `app/Actions/Companion/FinishAgentRunAction.php` and `app/Actions/Companion/CompleteAgentRunAction.php`, after `SyncAgentRunPlanFromOutputAction`. Requires no `plan_warning`, at least one `TaskStep`, and every step `TaskStepStatus::Done`.)
- **S4:** "A run completes with incomplete steps: task stays in Doing and is marked \"Ready to review\". This is a DERIVED marker, not a new status or column." (Also applies when the task has no steps or `plan_warning` is set. Derived via `Task::latestAgentRun` and `Task::isReadyToReview()` when `status === TaskStatus::Doing` and latest run `status === AgentRunStatus::Completed`; displayed on board card, list table, and task detail panel.)
- **S5:** "A run fails or is cancelled: task goes back to Planning." (Verified terminal paths: `app/Actions/Companion/FinishAgentRunAction.php` for `Failed`/`Cancelled`, and `app/Actions/Companion/ExpireAgentRunStateAction.php` for stale active runs marked `Failed`. `CancelAgentRunAction` only sets `cancel_requested_at` and does not terminate the run. `ClosedForInactivity` is out of scope and left unchanged.)
- **S6:** "Use the existing status-change path (`changeStatus`, which also sets `status_changed_at`). Do not write status directly."
- **S7:** Planning in read models:
  - Dashboard (`GetDashboardStatsAction`, `DashboardStatsData`, `project-header.blade.php`, `GetProjectHomeDataAction`) counts and displays `Planning` and includes it in open/today/upcoming queries.
  - Health (`GetProjectHealthAction`) keeps `stuck_doing_tasks` strictly `Doing`-only (does not flag `Planning` as stuck in Doing) and counts `Planning` toward total tasks (`no_decisions`).
  - History (`ListProjectHistoryAction`, `ListRecentActivitiesAction`) excludes `Planning` tasks because they are not `Done`.
  - Project context (`BuildProjectContextAction`) includes `TaskStatus::Planning` between `TaskStatus::Todo` and `TaskStatus::Doing` inside `## Open Tasks` (currently drops `Planning` tasks silently at line 114).
  - Digest (`BuildDailyDigestAction`) includes due/overdue/upcoming `Planning` tasks via `Task::scopeOpen()`.

### Out of scope / open questions (do NOT decide)

- Whether the project brief is removed or made optional. Keep the brief flow exactly as it is.
- Task 168 proposal frequency. Out of scope.
- `AgentRunStatus::ClosedForInactivity` task transition (not specified in ADR-027 or request).
- A new `stuck_planning_tasks` health check rule (no threshold specified in ADR-027 or request).

## Tasks

- [x] T1 [S1, S2, S3, S4, S5, S6] — Write failing Pest tests (RED) for Ask→Planning, Run start→Doing, Run complete (all steps done→Done; incomplete/no steps/plan_warning→stays Doing + Ready to review), Run fail/cancel/expire→Planning, and UI "Ready to review" badge (inline, `0cd323b`).
- [x] T2 [S1, S2, S3, S4, S5, S6] — Implement `SyncTaskStatusForFinishedRunAction`, wire transitions via `Task::changeStatus()` in `StartAiConversationAction`, `StartAgentRunAction`, `FinishAgentRunAction`, `CompleteAgentRunAction`, and `ExpireAgentRunStateAction`, add `Task::latestAgentRun()` and `Task::isReadyToReview()`, and render the derived "Ready to review" badge in board card, list table, and detail panel (inline, `0cd323b`).
- [x] T3 [S7] — Write failing Pest tests (RED) for `BuildProjectContextAction` and add Planning coverage tests for dashboard stats/home, health, history, and daily digest (inline, Commit 4).
- [x] T4 [S7] — Fix `BuildProjectContextAction::formatOpenTasksSection()` to iterate `[TaskStatus::Todo, TaskStatus::Planning, TaskStatus::Doing]` so `### Planning` appears in `## Open Tasks`, run Pint + full Pest suite, and commit (inline, Commit 4).

## Log

### 2026-12-23 — Original user request (verbatim)

```text
Repository: /home/jeyker-dev/Work/funwork (Laravel 13, Livewire 4, Pest 4).
Branch: feat/task-planning-status. Do NOT push, do NOT open a PR, do NOT
merge. Do NOT stage or modify .atl/skill-registry.md.

## Goal
Finish the Planning task status (Keystone ADR-027). Commits 1 and 2 are
done and must not be redone:
- b6a8121 feat(tasks): add Planning as a task status
- 4c6312e feat(tasks): show a Planning column on the task board
- 71ebdc0 refactor(tasks): render list status filters from TaskStatus cases

Implement the remaining two work units, each as its own commit:
- Commit 3: automatic transitions from Ask and Runs.
- Commit 4: Planning in read models (dashboard, health, history, project
  context, digest).

## Transition rules (from ADR-027, already agreed)
- Opening a task discussion in Ask moves a Todo task to Planning.
- Confirming the plan and starting a run moves the task to Doing.
- A run completes with every plan step `completed`: task goes to Done.
- A run completes with incomplete steps: task stays in Doing and is marked
  "Ready to review". This is a DERIVED marker, not a new status or column.
- A run fails or is cancelled: task goes back to Planning.

Use the existing status-change path (`changeStatus`, which also sets
`status_changed_at`). Do not write status directly.

## Do NOT decide these (open questions)
- Whether the project brief is removed or made optional. Keep the brief
  flow exactly as it is. If your work depends on this, STOP and report.
- Task 168 proposal frequency. Out of scope.

## Process (ODD, required)
1. Before the first source write, create `odd/tasks/task-planning-status.md`
   with: a short header; `## Specs` (S1..Sn, quoting the rules above and
   ADR-027 verbatim); `## Tasks` (one line per task with linked S#, route,
   commit); `## Log` last, with the user's original request verbatim.
2. Follow TDD: write a failing Pest test for each rule first, observe RED,
   then implement GREEN.
3. Before each commit run `vendor/bin/pint --dirty --format agent` and the
   affected tests with `docker exec -u 1000:1000 funwork-laravel.test-1
   php artisan test --compact --filter=<name>`. Before the final commit run
   the full suite the same way.
4. Keep each commit near 400 authored changed lines (additions plus
   deletions) with its tests. If it is larger, explain why in the body.

## Commit format
- Conventional Commits. Title `type(scope): imperative summary`, at most
  72 characters.
- Body: plain English prose wrapped at about 72 columns. Explain what
  changed, the visible behavior, and why.
- NO Co-Authored-By lines and no AI attribution.

## Verify before you edit
- Confirm which action opens a task discussion in Ask and which one confirms
  the plan and starts the run. Report the file paths you found.
- Confirm where a run is marked failed or cancelled, and where it completes.
  Report what you found. Do not guess.
- Use codegraph_explore (or `codegraph` CLI) first for structural questions.

## Stop and report if
- A rule above conflicts with the code.
- You would need to decide one of the open questions.
- A test you did not write starts failing for reasons outside this change.

## Report back
- Commit hashes and titles.
- Each rule and the test that proves it.
- Test and Pint output summary.
- Any open question or deviation, stated plainly.
```
