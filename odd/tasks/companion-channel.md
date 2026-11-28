# Companion channel (FunWork task #16, F1)

Objective: a local companion app that each user pairs with their own account, so Keystone can see their computer online and send it jobs. F1 builds only the channel and a test "ping" job; running agents is F2.
Branch: `feat/companion-channel` · Delivery: `ask-on-risk`, one commit per task · Test runner: Pest (`php artisan test --compact`) on the server, Pest in the companion repo.

## Specs

- **S1 — Pairing with a device code.** The companion asks the server for a pairing code (`POST /api/companion/pairings`) and gets a short user code (8 characters, no ambiguous letters), a secret device code and the verification URL. The user opens the URL while logged in, types the code, sees the computer name and platform, and clicks Approve or Deny. The companion polls with the device code until it gets the result; on approval it receives the device token once. Codes expire after 10 minutes, are single use, and the endpoints are rate limited. A wrong, expired or denied code never reveals whether another code exists.
- **S2 — Devices and their tokens.** A `companion_devices` record belongs to one user: name, platform, companion version, detected agents, last seen time, revoked time. The device token is shown only once, stored as a SHA-256 hash like `ApiToken`, uses its own prefix, and only works on the companion endpoints (never on MCP or the web). Revoking a device makes its token fail with 401 on the next request.
- **S3 — Heartbeat and job polling, no long polling.** The companion sends a heartbeat every 15 seconds (named constant) with its version and the agent CLIs it detected (name and version: Claude Code, Codex, Gemini CLI, Antigravity). A device is online when its last heartbeat is within 45 seconds (named constant). The companion asks for pending jobs with a short request on each heartbeat; requests never wait open, because the app runs on Octane/FrankenPHP and a held request would block a worker.
- **S4 — Jobs, ping only.** A `companion_jobs` record belongs to one device and its user, with a type (only `Ping` in F1), a payload holding ids only, a status (pending, claimed, completed, failed, expired), a result and timestamps. A job is claimed atomically by its own device only. Pending jobs not claimed within 2 minutes expire. The companion rejects any job type it does not know and reports it as failed.
- **S5 — Strict per-user isolation.** A user sees, tests and revokes only their own devices. A device token reaches only that device's jobs. The server can only create jobs for devices of the user who asked. Nothing from one user's computer is ever visible to another user.
- **S6 — Settings UI.** In Settings → Integrations, the "Your computer (FunWork Companion) · Coming soon" row becomes "Your computers": paired devices with an online dot, last seen, version and detected agents; a "Test connection" button that sends a Ping job and shows the round trip result (polling only while the job is pending); Revoke with confirmation; and "Pair a computer" instructions with the install and pair commands. Plus the approval page for a pairing code. Prototyped in Stitch before code.
- **S7 — Companion app.** A separate repository built with Laravel Zero, distributed as a single PHAR. Commands: `pair` (shows the code and URL, waits for approval, saves the token), `run` (heartbeat and polling loop, stops cleanly on Ctrl+C and on 401), `status` and `unpair`. The token is saved in the user's config directory with file permissions 0600. It detects the installed agent CLIs and answers Ping jobs. It runs nothing else in F1.

### Out of scope (later)
- F2: running Claude Code, Codex, Gemini CLI or Antigravity on a task (ACP, worktrees, approval on the PC, live logs, diff).
- F3: a companion provider for the Ask chat.
- Mapping projects to local repository paths (F2; paths are configured on the computer, never sent from the server).
- Installers, auto start on login, auto update.

## Tasks

| ID | Specs | Route | Risk | Status | Commit |
|----|-------|-------|------|--------|--------|
| T1 | S1, S2, S5 | Antigravity | item 2 (device tokens, pairing), item 1 (migrations) | done | `74661f2` |
| T2 | S3, S4, S5 | Antigravity | item 2 (token-scoped job access), item 4 (atomic claim) | pending | — |
| T3 | S6 | Antigravity, after Stitch mockup | item 2 (no token in Livewire state) | pending | — |
| T4 | S7 | Antigravity, new repository | item 2 (token stored on disk), item 5 (distribution) | pending | — |

Required tests per task:
- T1: pairing start, approve, deny, poll states; codes expire and are single use; token returned once and stored hashed; device token rejected on MCP and web; revoked token gets 401; another user cannot approve into their account a code they did not see, list or revoke someone else's device; rate limits.
- T2: heartbeat updates last seen, version and agents; online window; jobs listed and claimed only by their own device; a second claim of the same job fails; unclaimed jobs expire; results saved; a user cannot create jobs for another user's device.
- T3: devices list only shows the user's own devices; online and offline states; Test connection creates a Ping job and shows its result; polling only while pending; revoke; pairing approval page; no token in HTML or Livewire snapshot.
- T4: pair flow against a faked server; token file written with 0600; run loop sends heartbeats and answers Ping; unknown job types reported as failed; stops on 401; agent detection with faked CLIs.

## Log

- **L1 (2026-11-28, user's request, verbatim):** "dale, arranquemos con la #16"
- **L2 (2026-11-28, user, verbatim):** "creo que lo mejor es que la hagamos como la 2 de una vez porque estaria haciendo doble trabajo ya que al aplicar la opcion1 pasare inmediamente a la 2, analicemos esto"
- **L3 (2026-11-28, user, verbatim):** "ok me gusta aunque veo algunas cosas y es que si ya tenemos el companion y podemos ejecutar codigo o bueno tener algo asi como t3code dentro de funwork proque no es buena idea tener un modulo de ejecucion como si fuera antigravity y asi no tendriamos que salirnos de funwork para practicamente nada ademas de agregarle cosas mejores o que nos sirvan o que hagan falta para el modulo en especifico como nose ver el codigo y hacer un refactor en tal parte o linea por ejemplo, es solo un ejemplo esto ya lo tienen la mayoria de uis de agentes ademas los modulode de design y database no seran solo contexto seran una propia aplicacion de design como stich en el mismo modulo y una de design de database algo asi como esta https://dbschema.com, analicemos esto tambien"
- **L4 (2026-11-28, decision):** Execution module approved (supersedes the earlier "no execution module" decision). #16 is split into F1 channel, F2 agent runs via ACP, F3 Ask provider. Security baseline: the server sends ids only, the companion uses a fixed CLI allowlist, repository paths live on the computer, each run uses its own worktree and branch, and runs need approval on the computer by default with per-project trust as an opt-in.
- **L5 (analysis):** Production runs Octane on FrankenPHP (Dockerfile) with no Reverb or Pusher installed, so the channel uses short polling on each heartbeat instead of long polling. Device tokens follow the `ApiToken` pattern (SHA-256 hash, prefix, `AuthenticateMcpWithApiToken`) but stay a separate model so a device token can never call MCP. *Assumption: the companion lives in a new repository named `keystone-companion`.*
- **L6 (2026-11-28, T1 — S1, S2, S5, commit `74661f2`):** Added stateless JSON-only `routes/companion.php` under `/api/companion` (`ForceJsonResponse`, `SubstituteBindings`), `CompanionPairingStatus` enum, `companion_devices` and `companion_pairings` migrations, `CompanionDevice` (`kc_` prefix, SHA-256 `token_hash`, hidden) and `CompanionPairing` (`CODE_LENGTH = 8`, `TTL_MINUTES = 10`, unambiguous alphabet) models + factories, `User::companionDevices()`, owner-only `CompanionDevicePolicy`, pairing start/poll/approve/deny and device revoke actions with named `BusinessRuleException` subclasses, named IP/device-code rate limiters, `AuthenticateCompanionDevice` middleware, `GET /api/companion/me`, and authenticated `/companion/pair` placeholder route. Observed RED first (`22 failed`), then verified GREEN: affected tests (`tests/Feature/Companion` + `ApiTokensTest`) `37 passed (289 assertions)`, full `php artisan test --compact` `1108 passed, 2 skipped (4833 assertions)`, and `vendor/bin/pint --dirty --format agent` pass.
- **Next step:** Implement T2 (S3, S4, S5 — heartbeat, online window, and atomic Ping job channel) or Stitch mockup for S6.
