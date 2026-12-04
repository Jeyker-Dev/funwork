# Laravel Reverb Operations

This guide covers running Laravel Reverb outside Laravel Sail for live Ask streaming and approval updates, along with environment configuration, port mapping, TLS termination, and queue worker requirements.

## Broadcast Events and Channels

Live Ask updates dispatch three queued broadcast events implementing `Illuminate\Contracts\Broadcasting\ShouldBroadcast`:

- `App\Events\AskChunksAppended` (`ask.chunks.appended`)
- `App\Events\AskPermissionCreated` (`ask.permission.created`)
- `App\Events\AskPermissionDecided` (`ask.permission.decided`)

All three broadcast on the private channel `conversation.{id}`, authorized in `routes/channels.php` using the `view` policy on `App\Models\AiConversation`.

## Queue Worker Requirement

Because these events implement `ShouldBroadcast` (rather than `ShouldBroadcastNow`), Laravel pushes each broadcast job onto the configured queue (`QUEUE_CONNECTION`) after `DB::afterCommit()`.

A queue worker (`php artisan queue:work`) **must** run alongside Reverb. If Reverb is running without an active queue worker, broadcast events accumulate in the queue and live chunks or approval updates never reach connected browsers.

## Environment Variables (Server vs. Browser)

Reverb uses two distinct sets of environment variables: server-side configuration read by PHP at runtime, and `VITE_*` variables embedded into the frontend JavaScript bundle at build time (`resources/js/app.js`).

### Server-side (`config/broadcasting.php` and `config/reverb.php`)

| Variable | Purpose | Default |
|---|---|---|
| `BROADCAST_CONNECTION` | Active broadcaster driver (`reverb` when enabled) | `null` |
| `REVERB_APP_ID` | Reverb application identifier | `null` |
| `REVERB_APP_KEY` | Public application key shared with clients | `null` |
| `REVERB_APP_SECRET` | Private signing secret for server-to-Reverb API calls | `null` |
| `REVERB_HOST` | Hostname PHP publishes to and Reverb serves for | `null` |
| `REVERB_PORT` | Port PHP publishes broadcast HTTP requests to | `443` |
| `REVERB_SCHEME` | Scheme PHP uses when publishing (`http` or `https`) | `https` |
| `REVERB_SERVER_HOST` | Bind IP passed to `php artisan reverb:start` | `0.0.0.0` |
| `REVERB_SERVER_PORT` | Listen port passed to `php artisan reverb:start` | `8080` |

### Browser-side (`resources/js/app.js`, baked by Vite)

| Variable | Purpose | Default |
|---|---|---|
| `VITE_REVERB_APP_KEY` | Echo client key; if empty, Echo is disabled and Ask uses `wire:poll.2s` | unset |
| `VITE_REVERB_HOST` | WebSocket hostname the browser connects to | unset |
| `VITE_REVERB_PORT` | WebSocket port the browser connects to | `80` (`ws`) / `443` (`wss`) |
| `VITE_REVERB_SCHEME` | Browser transport scheme (`http` for `ws`, `https` for `wss`) | `https` |

Because `VITE_*` values are compiled into `public/build/` by Vite, rebuild frontend assets (`npm run build`) or restart `npm run dev` whenever any `VITE_REVERB_*` variable changes.

## `REVERB_PORT` vs. `VITE_REVERB_PORT` and Local Sail Ports

- `REVERB_PORT` is the **server-side publish port** that PHP uses to send broadcast payloads to Reverb.
- `REVERB_SERVER_PORT` is the **process listen port** that `reverb:start` binds to (`8080` inside the container or service).
- `VITE_REVERB_PORT` is the **browser WebSocket port** that Laravel Echo connects to from the user's machine.

In local Sail development, both the web app and Reverb bind port `8080` inside their container networks, so Sail maps Reverb to a separate host port:

- Sail web app: host port `8080` (`APP_PORT=8080`).
- Reverb inside container: listen port `8080` (`REVERB_SERVER_PORT=8080`), server publish `REVERB_PORT=8080` with `REVERB_SCHEME=http`.
- Reverb published to host: host port `8081` (`REVERB_HOST_PORT=8081`), so the browser connects with `VITE_REVERB_PORT=8081` and `VITE_REVERB_SCHEME=http`.

## Production TLS Termination

Reverb listens for plain HTTP and WebSocket connections on its internal port (for example `127.0.0.1:8080` via `REVERB_SERVER_HOST` and `REVERB_SERVER_PORT`). Do not expose the unencrypted Reverb port directly to the public internet.

In production, place a TLS-terminating reverse proxy (such as Caddy or Nginx) on port `443` in front of Reverb:

1. Terminate TLS (`wss://`) for your WebSocket hostname (for example `ws.example.com`) at the reverse proxy on port `443`.
2. Forward WebSocket upgrade requests and Reverb HTTP traffic to Reverb's local bind address (`127.0.0.1:8080` or the internal container service).
3. Configure browser variables for TLS:
   - `VITE_REVERB_HOST=ws.example.com`
   - `VITE_REVERB_PORT=443`
   - `VITE_REVERB_SCHEME=https`
4. Configure server-side publishing (`REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`) to match how the PHP runtime reaches Reverb (either `443` + `https` through the proxy, or `8080` + `http` on loopback/internal network).

## Systemd User Service Setup

A template systemd user unit is provided at [`docs/deploy/reverb.service`](reverb.service). It uses environment variables (`REVERB_SERVER_HOST` and `REVERB_SERVER_PORT`) with no hard-coded secrets or absolute machine paths.

1. Copy the template to your user systemd directory:

   ```bash
   mkdir -p ~/.config/systemd/user
   cp docs/deploy/reverb.service ~/.config/systemd/user/reverb.service
   ```

2. Update `WorkingDirectory` and `EnvironmentFile` (or create a drop-in with `systemctl --user edit reverb.service`) to match your deployment directory and PHP binary path.
3. Ensure user services survive logout, reload systemd, and start Reverb:

   ```bash
   loginctl enable-linger "$USER"
   systemctl --user daemon-reload
   systemctl --user enable --now reverb.service
   ```

4. Check service status and logs:

   ```bash
   systemctl --user status reverb.service
   journalctl --user -u reverb.service -f
   ```

5. Ensure a matching queue worker service (`php artisan queue:work`) is also running and enabled alongside `reverb.service`.

> **Note:** Installation of the user unit and TLS reverse proxy wiring must be verified on the target host before relying on live streaming in production.
