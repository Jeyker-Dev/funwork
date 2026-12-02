# Ask controls: approvals, cancel, regenerate, edit (F3.2)

Objective: Ask through the user's computer never ends with an empty answer, lets the user approve the agent's commands and MCP tools from the chat, shows which tools were used, and lets the user cancel, regenerate or edit a question.
Branches: `feat/ask-controls` (funwork) and `feat/ask-controls` (keystone-companion) · Delivery: `ask-on-risk`, one commit per task · Test runner: Pest in both repos.

## Specs

- **S1 — Never an empty answer.** If an Ask turn on a computer ends (`end_turn`) with no answer text, the companion sends exactly one follow-up prompt in the same session: "Shell commands and tools were not available. Using only what you have already read (and more file reads if needed), write your answer to the question now." If that turn also produces no text, the message is marked failed with "The agent ended without an answer." and Retry is offered. A completed message is never empty.
- **S2 — Approvals in the chat.** Commands (`kind` execute) and MCP tool calls requested by the agent during an Ask become pending approvals shown inside the conversation, under the streaming answer: what it wants to run (command text or "MCP · <server> · <tool>"), and Allow / Deny buttons. Only the conversation owner can decide, only for a pending request of that message, only with one of the options the agent offered (same rules as agent-run approvals). No decision within the agent-run timeout (300 s) ⇒ the companion denies it. The agent stays in `plan` mode, so file edits remain impossible. The UI states clearly that an allowed command runs in the user's linked repository.
- **S3 — Tools used.** Each computer answer lists the tools the agent used, grouped: files read (as today), MCP tools called (server · tool, with allowed/denied/failed), commands (allowed/denied, with status) and skills read (files under `.agents/skills/*/SKILL.md` or similar skill folders, shown by skill name). Collapsed by default, like "Read N files".
- **S4 — Cancel.** While an answer is pending, the composer's send button becomes Stop. Stopping marks the message cancelled (keeping any text received so far, labelled "Stopped"); for a computer source the companion sends ACP `session/cancel` and discards the warm session; for an API connection the late reply is discarded when it arrives. The user can ask again immediately.
- **S5 — Regenerate.** The latest assistant answer (completed, failed or cancelled) has Regenerate: it replaces that answer with a new one for the same question, using the conversation's current source and model (so the user can switch model and regenerate). Earlier answers do not get it.
- **S6 — Edit the last question.** The latest user question has Edit: the user changes the text and resends; the old question's answer is discarded and the conversation continues from the edited question. Only the last question is editable. A computer source starts a fresh session (history changed).
- **S7 — Isolation and safety.** All new actions are owner-only and scoped to the conversation; a device reaches only approvals of its own ask jobs. Approvals never let the server send a command of its own.

### Evidence
- 2026-12-02 production: question "ok y no faltan otras fases? como modulo de ejecucion, design y database design?" with Gemini 4 Neon (High) read 8 files and completed with no text (Answer 33.02 s).
- 2026-12-02 local reproduction against the funwork repo in `plan` mode: after a denied `ls -la docs odd` (and, with an up-front instruction, a denied MCP `mem_current_project`), `agy` ended with `end_turn` and 0 characters. One follow-up prompt ("Shell commands are not available here. Using only what you have already read …") produced a full 3662-character answer.
- `agy` loads the user's own MCP configuration (e.g. engram) even with `mcpServers: []`; MCP calls arrive as `session/request_permission` with kind execute and title "MCP Tool <name>".

### Out of scope (F3.3)
- Actions from answers (create task, log decision, save to notebook), project prompt shortcuts, cited sources, token usage views (inbox #10, #11). "Always allow for this conversation" for read-only commands.

## Tasks

| ID | Specs | Route | Risk | Status | Commit |
|----|-------|-------|------|--------|--------|
| T1 | S2 (server), S3 (server), S4 (server), S5, S6, S7 | Antigravity, funwork, after Stitch | item 2 (approval authority) | done | |
| T2 | S1, S2 (client), S3 (client), S4 (client) | Antigravity, keystone-companion | item 2 (permission relay), item 4 (cancel vs warm session) | pending | |

## Log

- **L1 (2026-12-02, user, verbatim):** "me gustaria mejorar como por ejemplo el poder cancelar un mensaje que envie o hacer un redo o edit ademas le hice una pregunta y no me dio una respuesta completa, revisa esto"
- **L2 (2026-12-02, user, verbatim):** "porque no le permitimos ejecutar comandos o al menos que me aparezcan para yo darle allow ademas de quitarle el uso de mcps porque tambien?"
- **L3 (2026-12-02, user, verbatim):** "ok entiendo entonces pasemos a implemtar esto ademas me gustaria tambien poder ver que mcps se estan usando y quizas luego de ver de skills u otras cosas"
- **L4 (2026-12-02, evidence):** reproduction and fix probe above.
- **L5 (2026-12-02, T1, funwork):** Implemented server-side Ask controls on `feat/ask-controls` (`AiMessagePermission` + `POST /api/companion/asks/{message}/permissions` + `GET /api/companion/asks/{message}/permissions/decisions`, `tools_used` storage/sanitization/skill extraction on `/finish`, `cancelled` status + `cancel_requested` signal + API late-reply discard + Stop button, latest-answer Regenerate, latest-question Edit with fresh-session `previous_assistant_message_id` semantics). Verified Pest suite, Pint, Vite build, Sail MySQL migrate/rollback, and browser 1440/768/390 light/dark.
