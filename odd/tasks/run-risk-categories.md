# Run risk categories before approving changes (Keystone task #114)

Objective: before a developer approves a run's changes, the approval card lists the high-risk categories the diff triggers, each with the file that triggered it, so the developer knows where to look without reading the whole diff.
Branch: `feat/run-risk-categories` (to create from `master` before the first commit) · Delivery: `ask-on-risk`, one commit per work unit · Test runner: Pest (`docker exec -u 1000:1000 funwork-laravel.test-1 php artisan test --compact --filter=...`); Pint `vendor/bin/pint --dirty --format agent`.

## Specs

- **S1 — Shown before approval.** "Before the developer approves a run's changes, show a risk level using the high-risk list of the ODD workflow: data or irreversible effects, security, public contracts, concurrency, delivery or environment, and no test covering the change." *Decided 2026-12-29:* the card shows a list of categories, not a single level (see L3).
- **S2 — Why.** "Why: the developer knows where to look without reading the whole diff."
- **S3 — Rules first.** "Acceptance criteria to define: how the level is computed (rules first, agent opinion only as an extra), and how it is shown in the approval card." *Decided:* the rules compute the categories from the diff. An agent opinion can only add a category, never remove one. Each category shows the file that triggered it.
- **S4 — Same categories as the plan (ADR-032).** The categories are `PlanRiskCategory` (data, security, public_contracts, concurrency, delivery_environment, untested). No separate list for runs.
- **S5 — Path rules (assumption, to confirm in T1).** data: `database/migrations/`. security: paths with `Policy`, `Middleware`, `Auth`, `Token` or `permission`, and `config/auth.php` (never under `tests/`, see L6). public_contracts: `routes/`, `app/Http/Requests/Companion/`, `app/Data/Companion/`, `app/Mcp/`. concurrency: `app/Jobs/`, files named `*Job.php`, or paths with `Lock` or `Queue`, or a `lockForUpdate` call in the added lines. delivery_environment: `.github/`, `compose*.yaml`, `Dockerfile`, `scripts/`, `composer.json`, `package.json`.
- **S6 — Untested (assumption).** A change under `app/` with no file under `tests/` in the same diff triggers `untested`.
- **S7 — Computed on read (assumption).** The categories are computed from the stored `agent_runs.diff` when the card renders. No new column, so there is no backfill and no stored risk data. Risk item 1 does not apply.
- **S8 — Scope of this feature.** "Suggested for v1 (basic version) and v2 (full rules)." *Assumption:* this feature builds the basic version, the path rules of S5 and S6. The full rules are out of scope until the user says otherwise.

### Open (not decided)

- **O1 — Exact path patterns.** S5 and S6 are a first list. T1 fixes the final patterns with tests; any change to them is a new Log entry.

## Tasks

| ID | Specs | Route | Status | Commit / evidence |
|----|-------|-------|--------|-------------------|
| T1 | S3, S4, S5, S6 | inline: pure rules class over the diff, with tests (RED first) | Done | `c51e454` · RED: 32 failed · GREEN: 32 passed (37 assertions) |
| T2 | S1, S2, S7 | inline: wire the categories into the approval card (Livewire) | Done | `06ff8b3` · RED: 2 failed, 3 passed · GREEN: 5 passed |
| T3 | S1–S8 | inline: focused tests per task, closing run of the full suite and Pint | Done | Full suite: 1628 passed, 2 skipped (8192 assertions) · Pint: pass |

### Spec to test map

| Spec | Proven by |
|------|-----------|
| S1 | `RunRiskCategoriesUiTest`: shows each triggered category; shows several at once |
| S2 | `RunRiskCategoriesUiTest`: each category lists the file that triggered it |
| S3 | `RunRiskRulesTest`: rules compute from the diff; agent opinion adds a category without files, never removes one, keeps rule files when it repeats one |
| S4 | `RunRiskRulesTest`: results are keyed by `PlanRiskCategory` values; `None` and `Large` opinions are ignored |
| S5 | `RunRiskRulesTest`: one dataset case per path rule (data, security x6, public_contracts x4, concurrency x3 + `lockForUpdate` in added lines only, delivery_environment x7) |
| S6 | `RunRiskRulesTest`: untested flagged without tests, not flagged with a tests file or nothing under `app/` |
| S7 | `RunRiskCategoriesUiTest`: no risk attribute on the run; no migration added |
| S8 | basic version only: path rules and untested; no extra rules |

## Log

- **L1 — User's original request (verbatim):** "veamos la 114".
- **L2 — Decision (2026-12-29, verbatim):** "Sí, reutilizarla" (answer to: does 114 reuse `PlanRiskCategory`). Recorded as ADR-032.
- **L3 — Decision (2026-12-29, verbatim):** "lista de categorias" (answer to: how the result is shown in the approval card; the choice was a list of categories, not one level).
- **L4 — User instruction (2026-12-29, verbatim):** "crea el documento ODD de la 114".
- **L5 — Flag (T1, real diffs):** the S5 rules were run over the last 25 commits as a sanity check; rules left unchanged as instructed. Clearly wrong or noisy results: (a) paths under `tests/` match the name rules, e.g. `tests/Feature/Jobs/GenerateRunBriefDraftJobTest.php` and `tests/Feature/Companion/ExpireRunBriefDraftJobsTest.php` trigger concurrency (commit 5ceda79); a test under `tests/**/Auth/` would trigger security; (b) `app/Enums/CompanionJobType.php` and `ExpireCompanionJobsAction.php` trigger concurrency because the word `Job` names a companion job, not queue code. The user decides whether to exclude `tests/` from the name rules and tighten `Job`.
- **L6 — Decision (2026-12-29, verbatim):** "Yes, tighten rules" (answer to: exclude test paths and the word "Job" from the S5 rules). Applied: files under `tests/` never trigger a path category (they still count as tests for S6); concurrency matches `app/Jobs/` or a file name ending in `Job.php`, plus `Lock` and `Queue`, instead of any path containing `Job`. S5 is amended accordingly; evidence in `RunRiskRulesTest`.
- **L7 — Verification (2026-12-29):** full suite rerun after `203f54e`: 1634 passed, 2 skipped (8198 assertions). Focused `RunRiskRulesTest` and `RunRiskCategoriesUiTest`: 43 passed.
- **Next step:** review L5 and L6, then decide on merge and push (not done).
