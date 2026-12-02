# Ask: model and effort choice, faster answers (F3.1)

Objective: in Ask, the user picks the local agent's model and effort (e.g. Gemini 4 Neon · Low), and answers from the computer arrive noticeably faster.
Branches: `feat/ask-agent-models` (funwork) and `feat/agent-models` (keystone-companion) · Delivery: `ask-on-risk`, one commit per task · Test runner: Pest in both repos.

## Specs

- **S1 — Models reported by the computer.** The companion learns each ACP agent's models from `session/new` (`models.availableModels`, `currentModelId`) and reports them in the heartbeat per agent (`id`, `name`), refreshed at startup and at most once an hour (named constant), never on every heartbeat. The server stores them per device and agent, replacing the previous list; unknown or malformed entries are dropped.
- **S2 — Model and effort selector.** In Ask, when the source is a computer, the composer shows the model choice next to the source: models grouped by family with the effort as a second choice when the family offers several efforts (Antigravity ids end in `-low|-medium|-high|-xhigh`; anything without an effort suffix is a single option). Default: the agent's `currentModelId` as reported. The choice is stored on the conversation and can change between messages. Only models reported by that device can be chosen; a stale choice falls back to the default with a short note.
- **S3 — Apply the model.** The ask job carries the chosen model id (server-validated against the device's reported list). The companion calls `session/set_model` after `session/set_mode` and before the prompt; if it fails, the answer continues with the default model and the reply notes the model actually used. The message stores the model actually used and shows it ("Antigravity · Gemini 4 Neon (Low)").
- **S4 — Pick up asks quickly.** A computer-source question starts being processed within ~3 seconds (named constant) instead of waiting for the next 15-second heartbeat: the companion checks a lightweight jobs endpoint on a short interval while idle, keeping the heartbeat at 15 s. Rate limits and per-device scoping stay as today.
- **S5 — Warm session per conversation.** The companion keeps the `agy acp` process and ACP session of the latest Ask conversation alive for a short idle window (named constant, e.g. 10 minutes) and sends follow-up questions to the same session with only the new question (no re-sent history or project context). A change of model uses `session/set_model` on the warm session. Any mismatch (different conversation, process died, mode or cwd changed, history edited by retry) starts a fresh session with full context as today. At most one warm Ask session per device.
- **S6 — Lighter first prompt.** The first prompt of a conversation sends a compact project context (named byte cap) and tells the agent it can read the repository for details, instead of the full context dump. History is capped as today.
- **S7 — Timing evidence.** Each answer records pickup delay, session setup time and answer time on the message (not shown to users by default; visible in the message details for the owner) so latency changes can be measured.

### Evidence (2026-12-02 probe, `agy` 1.5.20, tiny repo, one-line answer)
- `session/new` 2.7–2.9 s; `session/set_mode plan` and `session/set_model gemini-4-neon-low` both accepted.
- Answer time: `gemini-4-neon-high` (default) 22.8 s; `gemini-4-neon-low` 15.8 s.
- `agy` delivered the answer text at the end, not progressively.
- Gemini CLI 0.46 `--acp`: `session/new` rejected with "This client is no longer supported for Gemini Code Assist for individuals. To continue using Gemini, please migrate to the Antigravity suite of products" — dropped from scope.
- Production question "que tareas faltan sobre este proyecto?" took about 1 minute (up to 15 s waiting for the heartbeat, full project context, high effort).

### Out of scope
- Gemini CLI (no longer supported for individual accounts). Claude Code needs the `claude-code-acp` adapter: Execution v2 (#107). Model choice for agent runs: #107 reuses S1–S3.

## Tasks

| ID | Specs | Route | Risk | Status | Commit |
|----|-------|-------|------|--------|--------|
| T1 | S1 (server), S2, S3 (server), S4 (server), S7 (server) | Antigravity, funwork, after Stitch | item 3 (heartbeat contract change), item 2 (job payload validation) | done | |
| T2 | S1 (client), S3 (client), S4 (client), S5, S6, S7 (client) | Antigravity, keystone-companion | item 4 (warm process lifecycle), item 2 (process launch) | done | keystone-companion `0f5fc92` |

## Log

- **L1 (2026-12-02, user, verbatim):** "porque no puedo seleccionar ninguno, ademas de eso no puedo seleccionar el agente ejemplo si selecciono antigravity no puedo colocar el modelo neon con esfuerzo bajo o medio o alto, esto me gustaria poder hacerlo, otra cosa la respuesta tardo 1 minuto, no fue mucho pero para la pregunta que le hice debio ser mas rapido"
- **L2 (2026-12-02, user):** "Sí, F3.1"
- **L3 (2026-12-02, evidence):** probe above; Gemini CLI dropped, Claude Code moved to #107.
- **L4 (2026-12-02, T1):** Server-side model catalog & effort selector, heartbeat `models`/`current_model_id` (0.4.0 back-compat), `model_id` job payload + `model_used` finish/header, lightweight `GET /api/companion/jobs` 3s poll + per-device rate-limit budget, and owner-only collapsed timing details. Verified with Pest (including MySQL Sail migration) and browser 1440/768/390 light/dark.
- **L5 (2026-12-02, T2 review):** server payload gained `previous_assistant_message_id` and job `created_at` (`7c6d55a`, requested by the T2 writer). keystone-companion `0f5fc92`: model discovery, 3 s jobs poll, `session/set_model`, warm Ask session per conversation, compact first prompt, timings. 84 Pest tests pass on a clean clone. Local E2E with `gemini-4-neon-low`: fresh question pickup 2626 ms, setup 3308 ms, answer 12926 ms (~19 s); warm follow-up pickup 1282 ms, setup 0 ms, answer 5415 ms (~6.7 s). Production before F3.1: about 1 minute.
