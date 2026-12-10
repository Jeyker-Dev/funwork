Objective: let Ask use any agent CLI the user has installed, through per-CLI adapters, without hard-coding the server to one CLI.
Branch: master (direct commits, per user preference). Delivery: ask-on-risk. Test runner: `php artisan test --compact` and `./vendor/bin/pest`.

## Specs

- S1: The server accepts agent CLI names as data. It must not reject a reported CLI for being absent from a fixed enum, and it must list only the CLIs that have an adapter on the companion.
- S2: The companion declares, per CLI, the capabilities it supports (Ask, permission relay, model list). The server shows a CLI as a source only when the device reports that capability.
- S3: Antigravity keeps its current behavior with no change in output, source selection, or job flow.
- S4: Initial set: `claude-code`, `gemini-cli`, `antigravity`. `codex` and `opencode` come later, each with its own adapter. Their status is pending, not supported.
- S5: No arbitrary command execution. The companion runs only CLIs from its allowlist (`AgentCli::candidateBinaries()`), never a command taken from the server.
- S6: Assumption, not verified: Claude Code can serve as an Ask transport. The companion currently runs Antigravity over ACP only (`app/Services/Acp`, README "Antigravity ACP agent runs"). Verify before T3.
- S7: Claude Code source must be selectable on Ask only if its adapter passes the Ask job in a real run.

## Tasks

| ID | Specs | Route | Status | Commit |
|----|-------|-------|--------|--------|
| T1 | S1, S2, S4, S5 | inline | done (server side, uncommitted): unknown names accepted, optional `capabilities` allowlisted to `ask`; full suite 1271 passed, 2 skipped | |
| T2 | S3 | inline | pending | |
| T3 | S6, S7 | inline (investigation first) | pending | |

## Log

- L1 (2026-12-09, user, verbatim): "ok que podemos hacer para esto, agregar los mas famosos? como los que ya tenemos y ver que otros? quiero ver opciones y cual es la mejor y porque"
- L2 (2026-12-09, user, verbatim): "Vamos con B"
- L3 (2026-12-09, assistant): Option B chosen: generic contract. Companion declares capabilities; server treats the CLI name as data. Option C (user-defined command) rejected for arbitrary-execution risk.
- L4 (2026-12-09, assistant): Verified: companion repo is at `~/Work/keystone-companion`. `AskAgentStarter` hard-codes `AgentKind::Antigravity`, and the companion `AgentKind` enum has only Antigravity. Funwork `AgentKind` also has only Antigravity.
- L5 (2026-12-09, assistant): Not mirrored to Engram yet. Mirror pending.
- L6 (2026-12-09, assistant): T1 server side. Heartbeat name validation moved from `Rule::enum` to a format pattern, so unknown CLIs are accepted. Optional `capabilities` per agent, allowlisted to `ask`, stored only when sent, so old payloads keep the same stored shape. One existing test row changed: "unknown agent name" (rejected) became "invalid agent name format" (still rejected), and a new test covers an unknown CLI with capabilities. Ask UI and companion are unchanged, so S2 remains open until the companion declares capabilities (T3/T2).
- Risk: none (additive contract change; old payloads still valid). Not committed.
- Next step: get user approval of this spec, then T3 investigation (can Claude Code run an Ask job?).
