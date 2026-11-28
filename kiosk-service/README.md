# Gyms Software kiosk service

One Node.js process that runs on the Windows PC next to a gym's kiosk hardware. It replaces the
separate `relay/` gateway and `fingerprint-service/` apps.

| Component | What it does | Listens on | Used by |
|---|---|---|---|
| Fingerprint capture | Talks to the URU 4500 scanner and hands templates to the browser | `ws://127.0.0.1:8765` | Kiosk pages in the browser (`KIOSK_FINGERPRINT_WS_URL`) |
| Fingerprint engine | Enroll, identify and verify templates with the DigitalPersona SDK | `http://127.0.0.1:8766` | Laravel `BiometricService` (`BIOMETRIC_URL`) |
| Turnstile relay gateway | Pulses the dry-contact relay board over MQTT when a check-in succeeds | `http://0.0.0.0:8787` | Android kiosk app and Laravel turnstile settings |
| Database sync | Keeps this PC's local database and the gym's server in step, so kiosks keep working when the internet is down | `http://127.0.0.1:8788` (status only) | Tray controller and installer health checks |

Fingerprint and relay start by default. Turn one off with `FINGERPRINT_SERVICE_ENABLED=false` or
`RELAY_GATEWAY_ENABLED=false` on a PC that does not have that hardware. Database sync is off until
you set `DATABASE_SYNC_ENABLED=true`; see [Database sync](#database-sync-offline-mode).

## Requirements

- Windows 10 or 11.
- Node.js 18.17 or newer (22 LTS recommended).
- For fingerprints: a URU 4500 / HID DigitalPersona 4500 reader, the **legacy non-WBF** DigitalPersona
  driver, the U.are.U SDK and Visual Studio C++ build tools. See [docs/BUILD_ADDON.md](docs/BUILD_ADDON.md).
- For the turnstile: a Dingtian (or compatible) MQTT relay board and a Mosquitto broker on this PC.

## Install

```bash
cd kiosk-service
npm install
```

`npm install` builds the native addon (`build/Release/dpudd-addon.node`) when the DigitalPersona SDK
is present. If the build fails or the SDK is missing, the install still finishes; the service then
reports the scanner as not ready until you run `npm run build:addon` on a PC that has the SDK.

## Configure

```bash
copy .env.example .env
```

Edit `.env`. Every setting is documented inline. The ones you normally change:

| Setting | Meaning |
|---|---|
| `FINGERPRINT_ENGINE_API_KEY` | Shared secret for the engine HTTP API. Required unless the fingerprint component is off. Put the same value in Laravel as `BIOMETRIC_API_KEY`. |
| `FINGERPRINT_SERVICE_HOST` | `127.0.0.1` when the kiosk browser runs on this PC. `0.0.0.0` when tablets or another PC connect over the LAN. |
| `FINGERPRINT_ALLOWED_ORIGINS` | Usually left empty. Pages from the gym's site bring a ticket signed with `FINGERPRINT_ENGINE_API_KEY`, so they get in wherever the site lives, a custom domain included. List web addresses here, e.g. `https://yourgym.co.uk`, only for pages that bring no ticket. |
| `RELAY_GATEWAY_TOKEN` | Token the Android app and Laravel send with unlock requests. Required: while it is empty or `change-me` every unlock is refused. |
| `RELAY_CONTACT_MODE` | `normally_open` (default) or `normally_closed`, as in Settings → Access. Used by the safety reset until the first unlock tells the service. |
| `MQTT_USERNAME` / `MQTT_PASSWORD` | Broker credentials created by `scripts/configure-mosquitto-lan.ps1`. |
| `RELAY_TOPIC_PREFIX` / `RELAY_CHANNEL` | Must match the relay board's web UI (topic prefix is the board serial, e.g. `/dingtian/relay100`). |

Values already present in the process environment (shell, Task Scheduler, installer) win over `.env`.
The service also reads the repository root `.env` one level up, so a development machine that runs
Laravel next to it shares `BIOMETRIC_MATCH_THRESHOLD` and `BIOMETRIC_MATCH_MARGIN` automatically.

## Run

```bash
npm start
```

You should see lines like:

```text
Fingerprint service started on ws://127.0.0.1:8765
✓ Fingerprint engine listening on http://127.0.0.1:8766
✓ dpudd-addon loaded. devices=1
[relay] MQTT connected
[relay] Safety reset topic=/dingtian/relay100/in/r1 message=OFF retain=false
[relay] Gateway listening on http://0.0.0.0:8787
Ready: fingerprint service + relay gateway
```

Logs are written daily to `logs/`:

- `logs/kiosk-service-YYYY-MM-DD.log`: startup, shutdown and relay gateway lines.
- `logs/fingerprint-service-YYYY-MM-DD.log`: fingerprint lines. Laravel's `fingerprint:sync-logs`
  downloads these through the engine API, so the file name is unchanged from the old service.

Files older than 30 days are removed (`KIOSK_SERVICE_LOG_RETENTION_DAYS`).

If the MQTT broker is down at startup the service still starts. It logs a warning, keeps retrying,
and unlock requests return HTTP 502 until the broker connects, including requests that do not wait
for the whole pulse. Every time the broker connects, the gateway puts the channels in
`RELAY_RESET_CHANNELS`, and any channel an unlock has used, back to their locked state so the
turnstile is never left open. Locked is `OFF` for a normally-open turnstile and `ON` for a
normally-closed one. The service learns which from the contact mode Laravel and the tablets send
with each unlock and keeps it in `relay-state.json`; before the first unlock it uses
`RELAY_CONTACT_MODE`.

If a port is already in use the process exits with code 1 and names the port. Task Scheduler
(below) restarts it.

## Laravel and app settings

On the Laravel server (`.env`):

```env
KIOSK_FINGERPRINT_WS_URL=ws://127.0.0.1:8765      # or ws://<kiosk-pc-lan-ip>:8765 for tablets
BIOMETRIC_URL=http://127.0.0.1:8766              # or the Cloudflare tunnel hostname
BIOMETRIC_API_KEY=<same as FINGERPRINT_ENGINE_API_KEY>
BIOMETRIC_TIMEOUT=30
```

For the turnstile, open **Settings → Terminals** for the gym and fill in the **Turnstile relay** card.
The values are stored on the gym's `turnstile_controller` terminal record and picked up by every
paired kiosk:

```json
{
  "relay_driver": "mqtt_gateway",
  "relay_gateway_url": "http://<kiosk-pc-lan-ip>:8787",
  "relay_gateway_token": "<RELAY_GATEWAY_TOKEN>",
  "mqtt_topic_prefix": "/dingtian/relay100",
  "relay_channel": 1,
  "relay_pulse_ms": 1000,
  "relay_contact_mode": "normally_open",
  "kiosk_terminal_ids": ["front-kiosk-1"]
}
```

When the Laravel server is in the cloud, expose the engine with a Cloudflare Tunnel rather than
opening ports: see [../FINGERPRINT-CLOUDFLARE-TUNNEL.md](../FINGERPRINT-CLOUDFLARE-TUNNEL.md).

## Relay board and broker setup

1. Install Mosquitto on this PC, then run (as Administrator) to add a LAN listener, a password file
   and a firewall rule:

   ```powershell
   .\scripts\configure-mosquitto-lan.ps1
   ```

   The script makes up a random broker password and prints it once. Put the username and that
   password in `.env` (`MQTT_USERNAME`, `MQTT_PASSWORD`). To choose your own, pass `-Password`.
   Every gym needs its own: the broker listens on the LAN, and anyone who can sign in to it can
   open the turnstile.

2. In the relay board's web UI (default `http://192.168.1.100`, login `admin` / `admin` on a new
   board), configure MQTT:
   - broker host: this PC's LAN IP, port `1883`, with the username and password above
   - topic prefix matching the board serial, e.g. `/dingtian/relay100`
   - retained commands **off**, power-failure relay recovery **off**
   - change the web UI password once the relay works

3. Wire the turnstile to `COM` and `NO`, so it stays locked unless the relay is pulsed.

Default Dingtian topics: availability `/dingtian/relay100/out/lwt_availability`, relay 1 state
`/dingtian/relay100/out/r1`, relay 1 command `/dingtian/relay100/in/r1`. An unlock publishes
`OFF → ON → wait pulse_ms → OFF` (normally-open) with `retain=false`.

Test from another machine on the LAN:

```bash
curl -X POST http://<kiosk-pc-lan-ip>:8787/unlock -H "Authorization: Bearer <RELAY_GATEWAY_TOKEN>" -H "Content-Type: application/json" -d "{}"
```

The kiosk-service log shows three `[relay] MQTT publish` lines per unlock. If they do not appear,
the request never reached the gateway: check the URL and token on the tablet, the Windows firewall,
and that both devices are on the same LAN.

## Database sync (offline mode)

With offline mode, this PC holds a copy of the gym in its own MySQL or MariaDB database. The
kiosks sign members in and out, register people, book classes and take POS sales against that
copy over the LAN, so they carry on when the internet or the gym's server is down. The full
design is in [../docs/KIOSK_OFFLINE_MODE.md](../docs/KIOSK_OFFLINE_MODE.md).

The rules for what is copied, and in which direction, live in the Gyms Software app installed on
this PC (`php artisan offline:sync`). This component is what runs it:

- sends what happened here every 30 seconds, and fetches the server's changes every 60;
- runs one sync at a time. Intervals count from the end of a run, so a slow one never stacks up;
- while the server cannot be reached, checks every 5 seconds (`GET <server>/up`, no PHP) whether
  it is back, and syncs both ways the moment it is (`DATABASE_SYNC_RECONNECT_SECONDS`);
- after an outage, keeps sending batch after batch until the queue is empty instead of waiting
  30 seconds between each;
- stops a run that hangs (`DATABASE_SYNC_RUN_TIMEOUT_SECONDS`) and starts the next one on time.

Nothing else needs scheduling on the PC. Do not also run Laravel's `schedule:work` there: it
would run the server's billing and email jobs against the local copy. If it does get started,
the two will not collide, because `offline:sync` holds a lock while it sends or fetches.

Turn it on once the app, PHP and the database are installed and `php artisan offline:activate`
has connected the PC to the gym:

```env
DATABASE_SYNC_ENABLED=true
DATABASE_SYNC_APP_DIR=C:\GymSoftware\app
DATABASE_SYNC_PHP_PATH=C:\GymSoftware\php\php.exe
```

A healthy start looks like this:

```text
[sync] App folder: C:\GymSoftware\app
[sync] Sending every 30s, fetching every 60s
[sync] Status on http://127.0.0.1:8788/status
[sync] fetched 412 changes.
[sync] In step with the gym's server.
```

When the line drops, the log says so once and again every ten minutes, not every 30 seconds:

```text
[sync] The gym's server cannot be reached. Kiosks carry on from this PC. 14 waiting to go up.
```

A server that cannot be reached is what this component is for, so it never stops the service. A
wrong folder or a missing PHP does not stop it either. The problem is shown on `/status`, and the
sync starts working as soon as it is fixed, without a restart.

Nothing here can take the fingerprint reader or the turnstile down with it. Sync starts after both
of them and its failures are its own: if port 8788 is taken the sync still runs and only the status
page is lost, and if it cannot start at all the rest of the service carries on without it. That is
the opposite of the other two components, where a port clash exits the process for Task Scheduler
to restart — the reader and the turnstile are what somebody is standing in front of, and a day's
takings can wait an hour.

Starting PHP costs a few seconds per run (about 10 on a slow PC). That is why sending runs
every 30 seconds and not every 5.

## Auto-start on Windows

Use Task Scheduler so the service is running before the kiosk browser opens.

1. **Create Task…** → General: name `kiosk-service`, tick **Run with highest privileges** (helps USB access).
2. Triggers: **At startup**, optionally delayed 15–30 seconds so the USB stack is up.
3. Actions: **Start a program**
   - Program: `cmd.exe`
   - Arguments: `/c "C:\path\to\kiosk-service\scripts\start-kiosk-service.bat"`
   - Start in: `C:\path\to\kiosk-service`
4. Settings: **Do not start a new instance** if already running; **restart every 1 minute** on
   failure, up to 999 times; do not stop the task after a time limit.

PowerShell alternative: program `powershell.exe`, arguments
`-NoProfile -ExecutionPolicy Bypass -File "C:\path\to\kiosk-service\scripts\start-kiosk-service.ps1"`.

The start scripts run the service once and exit with node's exit code. Task Scheduler owns the
restart and back-off, which avoids tight restart loops when something is wrong.

## HTTP and WebSocket endpoints

Engine (`:8766`, all routes need `Authorization: Bearer <FINGERPRINT_ENGINE_API_KEY>`):

| Route | Purpose |
|---|---|
| `GET /health` | Scanner state and SDK version |
| `POST /capture` | Capture one finger (`timeout` in seconds, 1–60) |
| `POST /enroll` | Returns an `enrollment_id`; templates are stored by Laravel |
| `POST /identify` | 1:N match against `candidates` sent in the request (or `enrollments.json`) |
| `POST /verify` | 1:1 match against `enrolled_templates` (or an `enrollment_id`) |
| `POST /debug/identify-scores` | Per-candidate scores for calibrating `threshold` and `margin` |
| `GET /logs`, `GET /logs/read` | Daily fingerprint log files, used by `fingerprint:sync-logs` |
| `POST /cleanup/orphaned-enrollments`, `POST /reset/enrollments` | Maintenance of the legacy `enrollments.json` |

Relay gateway (`:8787`):

| Route | Purpose |
|---|---|
| `GET /health` | Always open; reports `mqtt_connected` |
| `POST /unlock` | Needs `Authorization: Bearer <token>` or `X-Relay-Gateway-Token`; 503 while `RELAY_GATEWAY_TOKEN` is empty or `change-me`. Body may set `topic_prefix`, `channel`, `pulse_ms`, `contact_mode`, `wait_for_completion` |

Database sync (`:8788`, this PC only by default):

| Route | Purpose |
|---|---|
| `GET /health` | Always 200. Reports `cloud_reachable`, `pending` (waiting to go up), `stuck` (refused by the server, needs somebody to look) and `problem` |
| `GET /status` | The same, plus the last send and fetch, and `consecutive_failures` |
| `POST /sync` | Sync now. Only accepted from this PC. Joins the run in progress if there is one |

WebSocket (`:8765`): send `{"type":"ping"}`, `{"type":"check_scanner"}` or `{"type":"capture"}`;
receive `connected`, `pong`, `scanner_status`, `capture_result` or `capture_error`.

Only pages from the gym's own site may use the reader. Laravel puts a ticket on the address it gives
the kiosk and staff pages (`?ticket=...`): the host name the page came from and an expiry, signed
with `FINGERPRINT_ENGINE_API_KEY`. The reader checks it against the `Origin` the browser sends, so
the gym keeps its reader when its web address changes, and a ticket copied onto another site does
nothing. Each address a good ticket came from is kept in `fingerprint-origin.json`, and a page from
one of them is still let in after its ticket runs out (a kiosk left on one screen for over a week).
Pages from `FINGERPRINT_ALLOWED_ORIGINS` and from `localhost` get in without a ticket. So does the
first site to connect while no ticket has arrived yet, for Laravel versions that send none. Any
other page gets HTTP 403 and the log names its address and why. Programs that send no `Origin`,
such as the tray, are let in only from this PC.

## Troubleshooting

**Port already in use.** The log names the port. Find the process with `netstat -ano | findstr :8766`,
then `tasklist /FI "PID eq <PID>"`; stop an old instance with `taskkill /PID <PID> /F`, or change the
port in `.env` and in the matching Laravel or tablet setting.

**Scanner not detected** (`scanner_status.ready=false`). Check the reason in the WebSocket reply or
the fingerprint log. Common causes: SDK not installed at `C:\Program Files\DigitalPersona\Bin` (set
`DPUDD_PATH`), addon not built (`npm run build:addon`), or the WBF driver is installed. A capture error
like `dpfpdd_capture(...) failed: 96075796` and a device name ending in `(WBF)` mean the Windows Hello
driver is active: uninstall it in Device Manager, install the legacy non-WBF DigitalPersona driver and
reboot.

**Capture quality too low.** The member is asked to clean the sensor and try again. Lower
`FINGERPRINT_MIN_QUALITY` only if a clean sensor still fails.

**Unlock returns 502 `MQTT broker is not connected`.** Mosquitto is not running or the credentials in
`.env` do not match. `Get-Service mosquitto` and `C:\Program Files\Mosquitto\mosquitto.log` show why.

**Tablet cannot reach the gateway.** `RELAY_GATEWAY_HOST` must be `0.0.0.0`, and Windows Firewall must
allow inbound TCP 8787.

**Sync: `PHP could not be started`.** The account running the service cannot find `php`. Set
`DATABASE_SYNC_PHP_PATH` to the full path of `php.exe`.

**Sync: `This PC has not been connected to a gym yet`.** Run `php artisan offline:activate` in the
app folder with an activation code from the gym's server. No restart is needed afterwards.

**Sync: `The gym's server answered but did not accept this PC (HTTP 401)`.** The line is fine; the
server no longer accepts this PC's token. Get a new activation code and run
`php artisan offline:activate --force`.

**Sync: `pending` keeps growing while `cloud_reachable` is true.** Run `php artisan offline:status`
in the app folder. It shows how many items are waiting, how many the server refused, and any
table that failed to fetch.

**Mixed content in the browser.** An HTTPS kiosk page cannot open `ws://`. Serve the kiosk page over
HTTP on the LAN, or put the WebSocket behind TLS (`wss://`).

## Development

```bash
npm test          # unit and HTTP tests, no hardware needed
npm run dev       # restart on file changes
```

`FINGERPRINT_SERVICE_SIMULATION=true` fakes captures, and `FINGERPRINT_ENGINE_ALLOW_NO_AUTH=true`
drops the API key check. Both are for development only.

Layout:

```text
src/index.mjs              entry point: env, loggers, starts the enabled components
src/env.mjs                dotenv loading and typed env readers
src/logger.mjs             daily file logger
src/http.mjs               JSON helpers, listen/close promises
src/fingerprint/           scanner (addon), matching, engine HTTP API, WebSocket bridge, log reader
src/relay/gateway.mjs      MQTT publisher, unlock handler, gateway HTTP API
src/sync/                  database sync: the timing loop, status API, and the php artisan runner
native/dpudd_addon.cc      DigitalPersona SDK addon (built by binding.gyp)
images/                    Gyms Software icon (favicon.ico + PNG sizes) for the tray controller, shortcuts and the deployer
scripts/                   Windows launchers and the Mosquitto setup script
docs/                      addon build, matching internals, remote deployment
test/                      node --test suites
```

Further reading: [docs/FINGERPRINT_MATCHING.md](docs/FINGERPRINT_MATCHING.md) (how scores are
computed), [docs/REMOTE-DEPLOYMENT.md](docs/REMOTE-DEPLOYMENT.md) (scanner on a local PC, Laravel on a
remote server), [../FINGERPRINT-ANDROID-OTG.md](../FINGERPRINT-ANDROID-OTG.md) (Android tablets with an
OTG reader).
