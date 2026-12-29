# Run review checklist from task acceptance criteria (Keystone task #113)

Objective: each agent run shows which acceptance criteria of its task it covered, with explicit evidence, and which it did not.
Branch: `feat/run-criteria-checklist` (to create from `master` before the first commit) · Delivery: `ask-on-risk`, one commit per work unit · Test runner: Pest (`docker exec -u 1000:1000 funwork-laravel.test-1 php artisan test --compact --filter=...`); Pint `vendor/bin/pint --dirty --format agent`.

## Specs

- **S1 — Compared with the task's criteria.** "Each run is compared with the acceptance criteria of its task (or with the S# of odd/tasks/*.md) and shows which ones it covered and which it did not." *Assumption:* the source is the `- [ ]` lines of `Task.description`, already parsed by `TaskDiscussionQuestions`. The `S#` source of `odd/tasks/*.md` is out of scope for this feature.
- **S2 — Why.** "IDE agents do not know what \"done\" means for the developer. Keystone does."
- **S3 — Explicit evidence only (ADR-033).** A criterion counts as covered only when the run gives explicit evidence: a file path or a test name. A self-report without evidence is not enough. A criterion without evidence shows as "sin evidencia", never as failed.
- **S4 — No criteria.** *Assumption (not in the task text):* a task with no `- [ ]` lines shows "Esta tarea no tiene criterios" in the run view and produces no coverage. It does not block the run.
- **S5 — Persistence per run.** *Assumption:* the coverage of each criterion (state and evidence) is stored with its run, so it survives reloads and reflects the criteria at run time. Risk item 1 (stored data); its migration gets its own commit.
- **S6 — Companion contract.** The companion returns the evidence per criterion when a run ends. Risk item 3 (contract consumed by the companion); its own commit, with the contract version handled explicitly.
- **S7 — Run view.** The run page shows the checklist: covered (with evidence), not covered, and "sin evidencia".

### Open (not decided)

- **O1 — Criteria in `odd/tasks/*.md`.** Whether a run also reads `S#` from the feature document. Not decided; out of scope until the user says otherwise.

## Tasks

| ID | Specs | Route | Status | Commit / evidence |
|----|-------|-------|--------|-------------------|
| T1 | S1, S4 | inline | Done | RED 5 failed → GREEN 10 passed; commit cf8a1c4 |
| T2 | S5 | inline (risk: data, own commit) | Done | RED 3 failed → GREEN 22 passed; commit T2HASH |
| T3 | S3, S6 | delegated only if the companion side needs a writer; contract change in its own commit (risk: contract) | Todo | — |
| T4 | S3, S7 | inline | Todo | — |
| T5 | S1–S7 | inline, focused tests per task | Todo | — |

## Log

- **L1 — User's original request (verbatim):** "veamos la 113" and "veamos el plan de la 113".
- **L2 — Decision (2026-12-29, verbatim):** "Sí, evidencia explícita" (answer to: how coverage is judged). Recorded as ADR-033.
- **L3 — User instruction (2026-12-29, verbatim):** "sí, créalo" (create the ODD feature document).
- **L4 — Plan notes (2026-12-29):** criteria come from the existing description checklist, so no new column for them; the run needs its own per-criterion storage (T2); the companion contract change is high risk and gets its own commit (T3).
- **Next step:** create the feature branch, then start T1 (parser) with a RED test.
