# Gym Kiosk Service Zero-Touch Deployer v3

Windows installer tooling for the merged kiosk service in `kiosk-service/`: the fingerprint scanner engine and the turnstile relay gateway. You describe one kiosk in a JSON manifest, generate an encrypted bundle on your PC, and the gym runs one `.bat` file on the kiosk. The kiosk asks no questions.

Both components are optional per kiosk. A fingerprint-only kiosk gets no Mosquitto and no relay firewall rule; a relay-only kiosk gets no DigitalPersona SDK.

## Components

Four executables are built from this folder:

| Executable | Runs where | What it does |
|---|---|---|
| `KioskServiceInstaller.exe` | On the kiosk, once per install | Loads `config.pkg` and `config.sig` from its own folder, verifies the signature, decrypts the payload and runs the 17-step pipeline below. The AES key comes from the `KS_DEPLOYER_KEY_B64` environment variable or from a `config.key` file next to `config.pkg`. |
| `GymKioskServiceHost.exe` | On the kiosk, as the Windows service | Starts `node.exe src\index.mjs`, appends its output to `logs\service-stdout.log`, and restarts it after a crash with a growing delay (1.5 s doubling up to 30 s; reset after a minute of healthy running). With the offline database a second copy in `hub\` runs the `<service_name>-Web` service: its `service-host.json` lists several processes (the `php-cgi` workers and Caddy), each supervised and restarted on its own. |
| `KioskServiceConfigurator.exe` | On your PC | Command-line bundle generator: manifest in, deployment folder out. |
| `KioskConfigurator.exe` | On your PC | GUI for the same job, with forms, Generate buttons and validation. See [README-GUI.md](README-GUI.md). |

The old `FingerprintInstaller.exe` cannot read the new packages; it stops with `Invalid package magic.` The new installer still reads old `FPPKG200` packages and treats them as fingerprint-only.

## What gets installed per component

| | Installed or configured | Ports (defaults) | Firewall rules |
|---|---|---|---|
| Always | Chocolatey (if missing); Node.js LTS (`nodejs-lts`); npm dependencies with `--omit=dev --ignore-scripts`; the `GymKioskService` Windows service; the tray icon task `GymKioskService-Tray` (unless `tray_enabled` is false) | – | – |
| Fingerprint scanner | DigitalPersona SDK, x64 or x86 chosen from the kiosk's CPU unless the manifest fixes it | engine `FINGERPRINT_ENGINE_PORT` 8766, WebSocket `FINGERPRINT_SERVICE_PORT` 8765 | `GymKioskService Fingerprint Engine 8766` and `GymKioskService Fingerprint WebSocket 8765`, only when `FINGERPRINT_SERVICE_HOST` is not a loopback address |
| Turnstile relay | Mosquitto via Chocolatey; a Mosquitto listener block and password file; the `Mosquitto MQTT <port>` rule | gateway `RELAY_GATEWAY_PORT` 8787, broker `MQTT_PORT` 1883 | `GymKioskService Relay Gateway 8787` when `RELAY_GATEWAY_HOST` is not loopback |
| Cloudflare tunnel | Only when `cloudflared_token` is set: the `cloudflared` package and the `cloudflared` Windows service | – | – |
| Offline database | Off unless `components.database.enabled`. MySQL, PHP and Caddy via Chocolatey; the Gyms Software app from `offline-app.zip` in `app_dir`; its database, login and `.env`; `php artisan migrate`; the `<service_name>-Web` service (Caddy + `php_workers` × `php-cgi`); activation with the gym. See "Offline database" below. | web `http_port` 8080, MySQL 3306 (127.0.0.1 only), PHP 9101.. (127.0.0.1), sync status 8788 (127.0.0.1) | `GymKioskService Offline Hub Web 8080` |

A failed install rolls back only what that run created (services, tray task, firewall rules, a new install folder, a new app folder). Chocolatey, Node, the SDK, Mosquitto, cloudflared, MySQL, PHP and Caddy stay on the kiosk.

Everything that goes into a bundle is packaged from this repository: the service files from `kiosk-service/` (including the icon set in `kiosk-service/images/`), the DigitalPersona SDK installers from `KS-Auto/SDK/x64` and `KS-Auto/SDK/x86`, `GymKioskServiceHost.exe` from this project's `build\Release`, and for the offline database `build\offline-app.zip` from `scripts\Build-OfflineApp.ps1`.

## Build

Requirements: Visual Studio 2022 with the C++ workload, CMake 3.24 or newer, and internet access at configure time (nlohmann/json, GLFW, Dear ImGui and GoogleTest are fetched).

```powershell
cd kiosk-service
npm install
npm run build:addon           # writes build/Release/dpudd-addon.node; needed for bundles with fingerprint enabled

cd ..\KS-Auto\KioskServiceDeployer
cmake -S . -B build -G "Visual Studio 17 2022" -A x64
cmake --build build --config Release
ctest --test-dir build -C Release --output-on-failure
```

Binaries land in `build\Release\`. Add `-DBUILD_CONFIGURATOR_GUI=OFF` to skip the GUI and its dependencies.

The tests need no admin rights, no scanner and no network beyond loopback. One test (`RunWithAutoHealFailsWhenCommandAlwaysFails`) would open a UAC prompt, so it is skipped unless the environment variable `KS_TESTS_ALLOW_UAC=1` is set.

## Manifest (schema v3)

Start from [`deploy_config.template.json`](deploy_config.template.json). It holds placeholders only: `<FINGERPRINT_ENGINE_API_KEY>`, `<RELAY_GATEWAY_TOKEN>`, `<MQTT_PASSWORD>` and an empty `cloudflared_token`. The generator refuses to package a placeholder. Do not commit a filled-in copy.

| Key | Type | Default | Meaning |
|---|---|---|---|
| `schema_version` | int | – | Must be `3`. Absent means a legacy v2 manifest (see below). Any other value is an error. |
| `install_path` | string | `C:\GymKioskService` | Where the service files go. |
| `service_name` | string | `GymKioskService` | Windows service name. Letters, digits, `-` and `_`; starts with a letter; 64 characters at most. |
| `auto_start` | bool | `true` | `false` registers the service as manual start, does not start it and skips the health check. |
| `cloudflared_token` | string | `""` | Cloudflare connector token. Empty means no tunnel. The old name `cloudflared_key` is accepted with a warning. |
| `components.fingerprint.enabled` | bool | `true` | |
| `components.fingerprint.sdk.architecture` | string | `auto` | `auto`, `x64` or `x86`. |
| `components.fingerprint.sdk.install` | bool | `true` | `false` if the SDK is already on the kiosk. |
| `components.relay.enabled` | bool | `true` | |
| `components.relay.mosquitto.install_via_choco` | bool | `true` | Install Mosquitto with Chocolatey. |
| `components.relay.mosquitto.configure_listener` | bool | `true` | Write the listener block and the password file into the Mosquitto folder and restart the broker. |
| `components.relay.mosquitto.install_dir` | string | `C:\Program Files\mosquitto` | |
| `components.relay.mosquitto.bind_address` | string | `0.0.0.0` | Address the broker listens on. |
| `components.relay.mosquitto.firewall_rule` | bool | `true` | Add the `Mosquitto MQTT <port>` inbound rule. |
| `components.database.enabled` | bool | `false` | Turn this PC into the gym's offline database. Sets `DATABASE_SYNC_ENABLED`. |
| `components.database.install_via_choco` | bool | `true` | Install MySQL (`mysql`), PHP (`php`) and Caddy (`caddy`) with Chocolatey. |
| `components.database.app_dir` | string | `C:\GymSoftware\app` | Where the app goes. Must be outside `install_path`; letters, digits, spaces and `\ : . - _` only. Never removed by the uninstaller. |
| `components.database.cloud_url` | string | `""` | The gym's server, `https://…`. Empty: the PC is set up but not connected (warning). |
| `components.database.activation_code` | string | `""` | From the gym's Offline mode page. Lasts 30 minutes; a code that has run out does not fail the install. |
| `components.database.lan_url` | string | `""` | What the tablets call this PC, `http://<address>[:port]`. Empty: the PC's LAN IPv4 address and `http_port`. |
| `components.database.label` | string | `""` | A name for this PC on the gym's Offline mode page. |
| `components.database.http_port` | int | 8080 | Where Caddy serves the app on the LAN. |
| `components.database.php_workers` | int | 4 | `php-cgi` processes (1–16). Each serves one request at a time. |
| `components.database.php_fastcgi_port` | int | 9101 | First of `php_workers` consecutive loopback ports. |
| `components.database.mysql.port` / `.database` / `.username` | int / string / string | 3306 / `gym_hub` / `gym_hub` | MySQL listens on 127.0.0.1 only. Names: letters, digits and `_`; the login is never `root`. |
| `components.database.mysql.password` | string | placeholder | The app's login. 12–128 of `A-Z a-z 0-9 - _`. |
| `components.database.mysql.root_password` | string | placeholder | Set on root when Chocolatey left it blank; on a PC whose MySQL already has a root password, it must be that password. Keep a copy. |
| `firewall.manage_rules` | bool | `true` | Create inbound rules for the service ports (table above). |
| `env.shared`, `env.fingerprint`, `env.relay`, `env.database` | objects | | Environment variables for the service, grouped by component. See "How env becomes .env". `env.database` tunes the sync (`DATABASE_SYNC_PUSH_SECONDS`, `_PULL_SECONDS` 20, `_RECONNECT_SECONDS`, `_RUN_TIMEOUT_SECONDS`, `_STATUS_HOST`, `_STATUS_PORT`); `DATABASE_SYNC_APP_DIR` and `DATABASE_SYNC_PHP_PATH` are set by the installer. |
| `optional_overrides.npm_registry` | string | `""` | Passed as `--registry` to `npm install`. |
| `optional_overrides.npm_install_timeout_seconds` | int | 600 | |
| `optional_overrides.choco_install_timeout_seconds` | int | 1200 | |
| `optional_overrides.cloudflared_install_timeout_seconds` | int | 120 | |
| `optional_overrides.service_startup_delay_seconds` | int | 2 | Wait after starting the service before reading its first log lines. |
| `optional_overrides.health_check_timeout_seconds` | int | 60 | How long each component may take to answer `/health`. |
| `optional_overrides.tray_enabled` | bool | `true` | Register and launch the tray icon. |
| `optional_overrides.retire_legacy_fingerprint_service` | bool | `true` | Remove an old `FingerprintService` on first install. |
| `files` | object | | `logicalName: sourcePath`. Relative paths resolve from the repository root; absolute paths are accepted as they are. |

Old names still read, each with a warning: top-level `sdk_architecture`, `cloudflared_key`, `optional_overrides.max_npm_install_timeout_seconds`, `optional_overrides.max_choco_install_timeout_seconds`.

Mosquitto's port, username and password are not repeated in the manifest. They come from `env.relay.MQTT_PORT`, `MQTT_USERNAME` and `MQTT_PASSWORD`.

The repository root is not a manifest key because it differs per PC. It is a CLI flag (`--repo-root`), a GUI setting, or found automatically as the closest parent folder that contains `kiosk-service/package.json`.

### How env becomes .env

1. Start with `env.shared`.
2. For each enabled component, fingerprint first then relay, merge its group. The group of a disabled component is not written at all.
3. The same key in two groups is an error: `Env key 'X' appears in both 'shared' and 'fingerprint'. Keep it in one group.`
4. Values: strings as they are; `true`/`false` and numbers become text; `null` becomes empty; objects and arrays are an error.
5. Values that are empty after trimming are dropped, so the service's own defaults apply.
6. `FINGERPRINT_SERVICE_ENABLED` and `RELAY_GATEWAY_ENABLED` are written from `components.*.enabled`. Putting them in `env` is an error.
7. Keys must match `^[A-Za-z_][A-Za-z0-9_]*$`, the same rule `kiosk-service/src/env.mjs` applies when it reads the file.

Values are written raw, with no escaping, because `env.mjs` takes `\` and `#` literally. A value with leading or trailing whitespace, or one that starts with a quote, is wrapped in double quotes (`env.mjs` strips exactly one matching pair). A value containing a line break cannot be stored and stops generation.

### Legacy v2 manifests

A manifest without `schema_version` is read the old way: the flat `env` becomes `shared`; fingerprint is on and relay is off, unless the flat env contains `FINGERPRINT_SERVICE_ENABLED` / `RELAY_GATEWAY_ENABLED`, which then decide and are removed from the group. The loader warns: `Legacy manifest (no schema_version): env treated as 'shared', fingerprint enabled, relay disabled.`

## Generate a bundle

```powershell
cd KS-Auto\KioskServiceDeployer\build\Release
.\KioskServiceConfigurator.exe --manifest C:\deploy\my-gym.json --generate-keys
```

```
KioskServiceConfigurator --manifest <file.json> [--output-dir <dir>] [--repo-root <dir>] [--installer <KioskServiceInstaller.exe>]
                         [--private-key <file>] [--public-key <file>] [--key-b64 <base64 32 bytes>] [--generate-keys] [--zip] [--no-key-file]
```

| Flag | Default |
|---|---|
| `--output-dir` | `.\deploy-output\Deploy-<service_name>-<timestamp>` |
| `--repo-root` | Searched from the manifest folder, the current folder and the exe folder. If none contains `kiosk-service/package.json`: `Repository root not found (needs kiosk-service/package.json). Pass --repo-root.` |
| `--installer` | `KioskServiceInstaller.exe` next to the configurator |
| `--private-key` / `--public-key` | `signing.private` / `signing.public` in the current folder |
| `--key-b64` | Package AES key. Otherwise `KS_DEPLOYER_KEY_B64`, otherwise a random key. |
| `--generate-keys` | Create a new RSA-3072 signing pair. Missing key files are created anyway; an existing private key is never overwritten without this flag. |
| `--zip` | Also write `<output-dir>.zip`. |
| `--no-key-file` | Do not write `config.key`. Set `KS_DEPLOYER_KEY_B64` on the kiosk before installing. |
| `--hub-app` | Offline database only: the app archive. Default `offline-app.zip` next to the installer, then `build\offline-app.zip` in this project. |

Manifest problems print as `[WARN]` or `[ERROR]`; any error exits with code 1 before anything is written. On success the tool prints `Bundle written to: <dir>` and the file list.

The old flags `--output-pkg` (its parent folder becomes the output folder) and `--output-sig` (ignored) print a warning. The GUI does the same job with forms: [README-GUI.md](README-GUI.md).

## Bundle contents

```
Deploy-GymKioskService-2026-09-05_120000\
  KioskServiceInstaller.exe
  config.pkg                      encrypted, signed payload: manifest plus every packaged file
  config.sig                      RSA-PSS-SHA256 signature
  config.key                      AES key, base64 (absent with --no-key-file)
  config.pub                      signing public key
  Install-GymKioskService.bat     what the gym double-clicks
  Install-GymKioskService.ps1
  Uninstall-GymKioskService.bat
  Uninstall-GymKioskService.ps1
  README-for-gym.txt
  service-fallback\               plain copies of the service files, used if extraction from the package fails
  offline-app.zip                 offline database only: the app; its SHA-256 is signed inside config.pkg
```

A bundle holds one gym's relay token and MQTT password. There is no shared "latest" `config.pkg` in the output root any more, so a bundle cannot be picked up by mistake for another gym.

Files are resolved like this. For every catalog entry a component needs, the manifest's `files` path is used if it exists (absolute, or relative to the repository root); otherwise the catalog's default repository path. `GymKioskServiceHost.exe` is taken from next to the installer first. A missing file stops generation: `Required file for <component> is missing: <logicalName> (looked in <path>).` Entries that belong to a disabled component are skipped with a log line. Extra `files` entries that are not in the catalog are packaged as given.

`kiosk-service/build/Release/dpudd-addon.node` is git-ignored. Run `npm run build:addon` in `kiosk-service` before generating a bundle with fingerprint enabled. `binding.gyp` and `native/` are not packaged on purpose: the kiosk compiles nothing (`npm install --ignore-scripts`).

## Offline database

A gym PC with `components.database` on keeps a copy of the gym in MySQL and serves it to the kiosk tablets while the gym's server cannot be reached. The tablets use the gym's server whenever it answers; this PC sends up what happened on it within seconds of the line coming back. Design: [docs/KIOSK_OFFLINE_MODE.md](../../docs/KIOSK_OFFLINE_MODE.md).

1. On the machine that builds bundles (git, PHP 8.2+, Composer; the front end built with `npm run build`):
   `powershell -ExecutionPolicy Bypass -File scripts\Build-OfflineApp.ps1` writes `build\offline-app.zip` from the committed app (uncommitted changes are left out, with a warning). About 100 MB.
2. On the gym's Offline mode page, make an activation code. It lasts 30 minutes, so generate the bundle and install within that, or leave `activation_code` empty and activate afterwards.
3. Enable the component, fill in `cloud_url` and the two MySQL passwords (Generate password), and generate the bundle.
4. Run the installer on the PC. The "Set up offline database" step:
   - MySQL: `bind-address=127.0.0.1` and the port go into a marked block in `my.ini`; root gets `root_password` if it had none; the database and the app's login are created (again, with the current password, on every run).
   - PHP: a marked block in `php.ini` loads the extensions the app needs; `php -m` must list `pdo_mysql`, `openssl`, `mbstring`, `fileinfo` and `curl`.
   - The app: `offline-app.zip` is checked against the signed hash and unpacked into `app_dir` with `tar.exe`. On a PC that already has the app, the old version steps aside and its `.env` and `storage\` move into the new one. Skipped when the installed version is already this one.
   - The app's `.env`: the installer sets the keys it owns (`OFFLINE_ROLE=hub`, `NODE_ROLE=client`, `DB_*`, `APP_URL`, `OFFLINE_HUB_LAN_URL`, `QUEUE_CONNECTION=sync`, …) and keeps every other line, so the hub identity from activation, `APP_KEY` and your own additions survive. Admin-only.
   - `php artisan optimize:clear` and `php artisan migrate --force`.
   - The `<service_name>-Web` service: Caddy on `http_port` hands PHP to the workers; the installer waits for `GET /up` to answer 200.
   - Activation: `php artisan offline:activate` when `cloud_url` and `activation_code` are set and the PC is not connected yet. A refused or expired code is a warning, not a failure.
5. Not connected yet? Run `Activate-OfflineHub.bat` in the install folder: it asks for a new code, connects and fetches the gym once.

Give the PC a fixed LAN address (a DHCP reservation) so the address the tablets were given stays right. Laravel's scheduler must not run on the PC; the kiosk service's database sync is what keeps it in step.

The tablets reach the PC from a page served over HTTPS by the gym's server, and the kiosk WebView blocks plain-`http://` calls from such a page. Until that is settled (see the design doc), the PC is set up and kept in step, but tablets may not be able to fall back to it.

## Install on a kiosk

1. Copy the bundle folder to the kiosk. Keep `KioskServiceInstaller.exe`, `config.pkg`, `config.sig`, `config.key` and `config.pub` together.
2. Run `Install-GymKioskService.bat`. Accept the Windows security prompt.
3. Watch the window. It ends with `Installer completed successfully.`, or with the failing step and the reason.
4. A tray icon named "Gym Kiosk Service" appears right away and after every logon. It shows whether the scanner and the relay respond.

The `.bat` elevates itself, starts `KioskServiceInstaller.exe --no-pause` and copies `%ProgramData%\KioskServiceInstaller\install.log` line by line into `install-session-<timestamp>.log` next to the bundle. `--no-pause` means the installer never waits for a key press, so the same bundle also works from a remote-management tool.

## Pipeline

Every step logs `Step N/17: <name>`. A failure logs `Step N failed (<name>): <detail>` and rolls back what this run created.

1. **Validate environment** - admin rights, Windows version, CPU architecture; create `C:\ProgramData\KioskServiceInstaller`.
2. **Load and verify package** - signature and decryption; at least one component must be enabled; secret values are registered so the log masks them.
3. **Install base tooling** - Chocolatey and `nodejs-lts`; `cloudflared` if a token is set; `mosquitto` if relay is enabled and `install_via_choco` is true; `mysql`, `php` and `caddy` for the offline database.
4. **Retire legacy fingerprint service** - first install only; see "Upgrading from FingerprintService".
5. **Prepare install directory** - at least 1 GiB free; create the folder; make it readable by Users (the tray runs as the logged-on user).
6. **Extract package files** - every packaged file; missing service files are taken from `service-fallback\`.
7. **Install component prerequisites** - DigitalPersona SDK (fingerprint); Mosquitto listener, password file, `mosquitto --test-config` and broker restart (relay).
8. **Configure cloudflared** - only with a token: `cloudflared service install`, start, wait for Running.
9. **Install npm dependencies** - `npm install --omit=dev --no-fund --no-audit --ignore-scripts`; then checks that `mqtt` and `ws` are present.
10. **Set up offline database** - only with `components.database`; see "Offline database". A PC where it has been switched off keeps its app and data; its web service is stopped and set to manual.
11. **Write .env and tray config** - `.env` with an admin-only ACL, read back and compared key by key; `tray-config.json` without secrets.
12. **Configure firewall** - inbound TCP rules for enabled components that listen on a non-loopback address, and the offline database's web port.
13. **Register Windows service** - `sc.exe create` pointing at `GymKioskServiceHost.exe`, description, restart-on-failure policy.
14. **Start service and tray** - tray task `<service_name>-Tray` at logon; warns if a service port is already in use; starts the service; launches the tray.
15. **Health check** - cloudflared and mosquitto services Running where relevant; a `node.exe` running `src\index.mjs`; `GET /health` on each enabled component until `status` is `ok` or the timeout passes.
16. **Write deployment metadata** - `last_install.json`, admin-only ACL.
17. **Finalize success marker** - `<install_path>\.install_success`.

With `auto_start: false`, step 14 registers the tray task without launching it, the services are not started, and step 15 is skipped.

## Files on the kiosk

| Path | What it is |
|---|---|
| `<install_path>\.env` | Service environment. Admin-only. Rewritten on every run of the installer. |
| `<install_path>\service-host.json` | Tells `GymKioskServiceHost.exe` which `node.exe`, script and working folder to use. |
| `<install_path>\tray-config.json` | Service name, log folder and one status URL per component for the tray icon. No secrets. |
| `<install_path>\logs\service-stdout.log` | Everything the Node process prints. Renamed to `.1` when it passes 10 MiB. |
| `<install_path>\logs\kiosk-service-YYYY-MM-DD.log` | Daily log of the kiosk service, including the relay gateway. |
| `<install_path>\logs\fingerprint-service-YYYY-MM-DD.log` | Daily log of the fingerprint component (the same file name the Laravel log sync downloads). |
| `C:\ProgramData\KioskServiceInstaller\install.log` | Installer log, every run. Secrets are replaced with `***`. |
| `C:\ProgramData\KioskServiceInstaller\last_install.json` | What was installed: paths, components, env. Admin-only. |
| `C:\ProgramData\KioskServiceInstaller\sdk_installed.marker` | Present once this tool has installed the DigitalPersona SDK. |
| `<install_path>\hub\` | Offline database: the web service's `GymKioskServiceHost.exe`, its `service-host.json` and the `Caddyfile`. |
| `<install_path>\logs\hub-*.log` | Offline database: `hub-web-stdout.log` (the host), `hub-php-<port>.log`, `hub-caddy.log`, `hub-web-access.log`. |
| `<install_path>\Activate-OfflineHub.bat` | Offline database: connects the PC to the gym with a new code. |
| `<app_dir>\.env` | Offline database: the app's settings and, after activation, the PC's token. Admin-only. |
| `<app_dir>\storage\logs\` | Offline database: the app's own logs. |

`KIOSK_SERVICE_LOG_DIR` in `env.shared` moves the two daily logs elsewhere. `service-stdout.log` always stays in the install folder. Old daily logs are deleted after `KIOSK_SERVICE_LOG_RETENTION_DAYS` days (30 by default).

## Re-running the installer

Running the same bundle again on an installed kiosk repairs instead of reinstalling. The installer re-checks tooling, prerequisites, cloudflared, the service files, `node_modules`, `.env`, the firewall rules, the service registration, the tray, the health check and the metadata, and fixes what is missing. The installed `service_name` and `install_path` are kept even if the new package says otherwise; a warning is logged. Nothing is rolled back in this mode; failures read `Installed-state verify failed: <detail>`.

A kiosk counts as installed when `last_install.json` says `INSTALLED`, names an `install_path`, and `<install_path>\.install_success` exists.

## Uninstall

Run `Uninstall-GymKioskService.bat` as Administrator. The installer also copies it into the install folder. It stops the tray, stops and deletes the Windows service, ends the Node process, removes the tray task and its Run entry, deletes the firewall rules the installer created for the service ports, removes `last_install.json` and the desktop shortcut, and deletes the install folder.

Left in place: Node.js, Mosquitto (with its listener, password file and `Mosquitto MQTT <port>` rule), the DigitalPersona SDK, and cloudflared. With the offline database, the `<service_name>-Web` service and its firewall rule are removed; MySQL, PHP, Caddy, `app_dir` and the database stay, because they may hold sales and check-ins the gym's server has not received yet. If the bundle configured a tunnel, `Uninstall-GymKioskService.ps1 -RemoveCloudflared` also runs `cloudflared service uninstall`.

## Upgrading from FingerprintService

On a first install with `retire_legacy_fingerprint_service: true`, step 4 looks for the old service under the name recorded in `C:\ProgramData\FingerprintInstaller\last_install.json` and under `FingerprintService`, `GymFingerprintService` and `GymFingerprintSvc`. A service whose executable is `GymFingerprintServiceHost.exe` or `nssm` is stopped and deleted. A service with one of those names but a different executable is left alone with a warning. The old tray task and Run entry are removed, and any running `tray-fingerprint-service.ps1` or `server.js` process is ended. The old install folder (usually `C:\FingerprintService`) is not deleted; remove it by hand once the new service works.

Old packages made for `FingerprintInstaller.exe` load into the new installer as fingerprint-only packages.

## Troubleshooting

| Symptom | Where to look | Usual cause |
|---|---|---|
| Health check reports `HTTP 401` / `API key rejected` for the fingerprint engine | `install.log`, step 14 | `FINGERPRINT_ENGINE_API_KEY` in the package differs from what the engine loaded. Re-run the installer with the right bundle. |
| `Turnstile relay is up but mqtt_connected=false.` | `Get-Service mosquitto`; `netsh advfirewall firewall show rule name="Mosquitto MQTT 1883"`; `C:\Program Files\mosquitto\mosquitto.log` | Broker not running; `MQTT_USERNAME`/`MQTT_PASSWORD` in `.env` differ from the broker's password file; or `MQTT_HOST` points at another machine. |
| `EADDRINUSE` in `logs\kiosk-service-*.log` | `netstat -ano \| findstr :8765` (or the port named in the error) | Another program holds the port, often the old FingerprintService. Stop it, or change the port in the manifest. |
| `Port 8765 is already in use; the kiosk service may fail to bind it.` | Same as above | Same as above, caught before the service was started. |
| `Required kiosk service files are missing: ...` | `service-fallback\` in the bundle | The bundle was copied incompletely. Copy the whole folder. |
| `Missing decryption key. Set KS_DEPLOYER_KEY_B64 or place config.key next to config.pkg.` | Bundle folder | `config.key` was not copied, or the bundle was made with `--no-key-file`. |
| `Invalid package magic.` | – | An old `FingerprintInstaller.exe` was run on a new bundle. Use `KioskServiceInstaller.exe`. |
| No tray icon after logon | Task Scheduler task `GymKioskService-Tray`; `<install_path>\tray-config.json` | `tray_enabled` was false, or `tray-config.json` is missing. Re-run the installer. |
| `Mosquitto rejected the configuration: ...` | `mosquitto.conf` and the backup `mosquitto.conf.backup-<timestamp>` next to it | A hand-edited `mosquitto.conf` conflicts with the listener block the installer wrote. |
| `Kiosk service process not detected.` | `logs\service-stdout.log` | Node exited at start. The log shows why (usually a missing addon or a bad `.env` value). |
| `MySQL refused root with components.database.mysql.root_password and with no password.` | – | This PC's MySQL already had a root password. Put it in `root_password`, or reset it, and run the installer again. |
| `offline-app.zip is not the one this package was built with` | Bundle folder | The archive was replaced or copied incompletely. Copy the whole bundle again. |
| `The app did not answer on http://127.0.0.1:8080/up` | `logs\hub-*.log`, `<app_dir>\storage\logs` | PHP or Caddy did not start (port taken, missing extension) or the app cannot reach MySQL. |
| `This PC could not be connected to the gym` | `install.log` | The activation code had run out or was already used. Run `Activate-OfflineHub.bat` with a new one. |
| `Offline database: the gym's server is not answering yet (cloud_reachable=false)` | `http://127.0.0.1:8788/status` on the PC | Not activated yet, or no internet. Tablets can use the PC meanwhile. |

## Security notes

- Package crypto is unchanged from v2: AES-256-GCM for the payload, RSA-PSS-SHA256 for the signature. Only the package magic (`KSPKG300`) and the payload layout changed. The installer binary contains no private key.
- `.env` and `last_install.json` are readable by Administrators and SYSTEM only. The install folder itself is readable by Users so the tray can run as the logged-on account; `tray-config.json` contains no secrets, and the tray reads component status from the auth-free WebSocket `connected` frame and the open relay `/health` endpoint.
- `config.key` sits next to the bundle. Anyone who has the bundle folder can decrypt the package. Treat the folder like the credentials inside it. Use `--no-key-file` with `KS_DEPLOYER_KEY_B64` when the bundle travels separately from the key.
- The installer log and the debug console replace every registered secret (tunnel token, engine API key, relay token, MQTT password) with `***` and also mask `key=`, `token=`, `password=` and `Bearer` patterns.
- Stopping the service terminates the Node process; the relay gateway does not disconnect from MQTT cleanly. On the next start it returns the channels listed in `RELAY_RESET_CHANNELS` to their locked state (`OFF` for a normally-open turnstile, `ON` for a normally-closed one). A named stop event for a clean shutdown is a follow-up.
- `kiosk-service/scripts/configure-mosquitto-lan.ps1` is packaged for manual use only; the installer configures Mosquitto itself. The script no longer has a built-in password: run without `-Password` it makes up a random one and prints it.
- The fingerprint reader answers pages that bring a ticket signed with `FINGERPRINT_ENGINE_API_KEY`, so it must be the gym's biometric API key in Laravel. A gym that moves to a custom domain keeps its reader with no change here.
- The form has no fields yet for `FINGERPRINT_ALLOWED_ORIGINS` (web addresses whose pages bring no ticket but may still use the reader) or `RELAY_CONTACT_MODE` (`normally_closed` turnstiles). Add them by hand to `env.fingerprint` and `env.relay` in the manifest when a gym needs them.
