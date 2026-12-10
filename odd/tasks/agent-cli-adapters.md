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
| T1 | S1, S2, S4, S5 | inline | done: unknown names accepted, optional `capabilities` allowlisted to `ask`; full suite 1271 passed, 2 skipped | b7f8927 (pushed) |
| T2 | S3 | inline | pending | |
| T3 | S6, S7 | inline (investigation) | done: handshake, session/new, set_mode and a scratch write permission request all verified with `claude-agent-acp` 0.116.1-preview.3 on Claude Code 2.1.341 (see L8) | |
| T4 | S5, S6, S7 | inline in the companion repo (`~/Work/keystone-companion`, branch `feat/claude-code-acp-runner`) | done on the companion side: profile per agent, optional `agent` in the ask payload, `default` mode, fake-adapter tests. Not deployed; the server does not send `agent` yet (see L11) | a9a4753 (companion, not pushed) |
| T5 | S3, S5, S7 | inline | partial: `CreateAskAgentJobAction` takes an optional `$agent` and sends it only when given; no UI or conversation change yet (option 2, no migration); S7 source selection still open | |


## Log

- L1 (2026-12-09, user, verbatim): "ok que podemos hacer para esto, agregar los mas famosos? como los que ya tenemos y ver que otros? quiero ver opciones y cual es la mejor y porque"
- L2 (2026-12-09, user, verbatim): "Vamos con B"
- L3 (2026-12-09, assistant): Option B chosen: generic contract. Companion declares capabilities; server treats the CLI name as data. Option C (user-defined command) rejected for arbitrary-execution risk.
- L4 (2026-12-09, assistant): Verified: companion repo is at `~/Work/keystone-companion`. `AskAgentStarter` hard-codes `AgentKind::Antigravity`, and the companion `AgentKind` enum has only Antigravity. Funwork `AgentKind` also has only Antigravity.
- L5 (2026-12-09, assistant): Not mirrored to Engram yet. Mirror pending.
- L6 (2026-12-09, assistant): T1 server side. Heartbeat name validation moved from `Rule::enum` to a format pattern, so unknown CLIs are accepted. Optional `capabilities` per agent, allowlisted to `ask`, stored only when sent, so old payloads keep the same stored shape. One existing test row changed: "unknown agent name" (rejected) became "invalid agent name format" (still rejected), and a new test covers an unknown CLI with capabilities. Ask UI and companion are unchanged, so S2 remains open until the companion declares capabilities (T3/T2).
- Risk: none (additive contract change; old payloads still valid).
- L8 (2026-12-09, assistant, T3 evidence): Claude Code has no ACP mode; the community/official adapter `@agentclientprotocol/claude-agent-acp` (Apache-2.0) bridges it. Claude Code was updated 2.1.323 to 2.1.341 (the adapter README requires 2.1.328+). Verified over stdio, newline-delimited JSON-RPC: `initialize` (protocolVersion 1) OK; `session/new` OK; `session/set_mode` to `plan` OK; a read-only `ls` prompt in `default` mode ran with no permission request; a scratch write in `default` mode sent `session/request_permission` 207 ms after the tool call preview, and rejecting it left no file. Sessions created with no mode set start in `bypassPermissions`, where `canUseTool` is never called, so the companion must set the mode explicitly.
- L9 (2026-12-09, assistant, T4 open question): The companion's Antigravity runs fix `plan` as the required mode (`ActiveAgentAsk::REQUIRED_MODE_ID`). For Claude Code, `default` is needed so write permissions reach the relay. Not decided: whether `plan` also blocks writes (so the relay would never see them) and whether the Ask flow should use `default`. Decide before T4 starts.
- Next step: approve T4's mode choice, then the companion runner.
- L10 (2026-12-10, user, verbatim): "default (Manual)". Decision: the Claude Code ACP runner runs its sessions in `default` mode, so write permissions reach the companion relay. Not `plan` and not `bypassPermissions`.
- L11 (2026-12-10, assistant, T4 evidence): Companion commit a9a4753 on `feat/claude-code-acp-runner` (from `main`). `AgentKind` gains per-kind ACP profile (binary names, arguments, required mode, missing-binary message). Antigravity values are unchanged. The Ask starter reads an optional `agent` from the job payload, default `antigravity`; unknown names fail before launch. Companion suite: 111 passed. Verified with a fake `claude-agent-acp`: `initialize`/`session/new` run with no arguments, `session/set_mode` sends `default`. Not verified against the real adapter running a real Ask (no model call beyond the earlier scratch tests). Open: the funwork server does not put `agent` in the ask job payload yet, so no Claude Code ask can start from production. That is the next task (T5), and it also decides whether Claude Code appears in the source list (S7).
- L12 (2026-12-10, user, verbatim): "Opción 2". Decision: no migration; optional `agent` parameter on CreateAskAgentJobAction, stored in the payload only when given, so Antigravity payloads stay unchanged (S3). Conversation-level CLI storage deferred to S7.
- L13 (2026-12-10, assistant, T5 evidence): funwork RED test in tests/Feature/Companion/AskLocalAgentActionsTest.php ("sends the agent CLI in the AskAgent payload only when one is given") failed before the change and passes after. Companion and AiConversations suites: 127 passed. Not committed. Open: nothing in the UI passes `agent` yet, so no Claude Code ask is started from production.
