# Gym Kiosk Service Configurator (KioskConfigurator.exe)

A Windows desktop program for building kiosk deployment bundles without editing JSON by hand. It produces the same output as the command-line `KioskServiceConfigurator.exe`: a folder holding `KioskServiceInstaller.exe`, `config.pkg`, `config.sig`, `config.key`, `config.pub`, the install and uninstall scripts and `README-for-gym.txt`. The bundle format, the crypto and the file list are described in [README.md](README.md).

Window title: `Gym Kiosk Service Configurator`. Built with Dear ImGui (docking branch), GLFW 3.4 and the OpenGL 3 backend; CMake fetches all three.

## Build

```powershell
cd KS-Auto\KioskServiceDeployer
cmake -S . -B build -G "Visual Studio 17 2022" -A x64
cmake --build build --config Release --target KioskConfigurator
```

Output: `build\Release\KioskConfigurator.exe`. The GUI looks for `KioskServiceInstaller.exe` in its own folder, so build the whole solution (or point Generation Settings at another copy). `-DBUILD_CONFIGURATOR_GUI=OFF` leaves the GUI and its dependencies out of the build.

## Workflow

1. **File > Load Example Template** loads the default manifest (the same content as `deploy_config.template.json`), or open a manifest you saved earlier.
2. In **Components**, tick the fingerprint scanner, the turnstile relay and/or the offline database.
3. Fill in the secrets: engine API key, relay token, MQTT password, and for the offline database the two MySQL passwords. Each has a Generate button.
4. Fix every red line in the Validation panel. Yellow lines are warnings and do not block.
5. Check Generation Settings: installer path, repository root, output root.
6. Click **Deploy Packages**. The dialog shows the log and offers to open the output folder.
7. Give the output folder to the gym.

The recent-files list is kept in `%APPDATA%\KioskConfigurator\recent-files.json`.

## Sections

The left navigation has nine sections. Sections for a component that is switched off are greyed out but keep their values.

Every text field shows an example of the expected value inside the box while it is empty, and repeats it in a grey caption under the box together with the rule for that field (for example `Example: /dingtian/relay100. Starts with / and matches the board serial shown in the relay board web UI`). Required fields carry a red `*` after their label; every other label ends in `(optional)`, and a blank optional field means the kiosk service uses its default. Two fields switch between the two: the engine API key is optional while `Allow requests without API key` is ticked, and the broker username and password are optional when the installer neither installs nor configures Mosquitto.

| Section | Controls | Manifest keys |
|---|---|---|
| **Components** | `Fingerprint scanner`, `Turnstile relay gateway`, `Offline database`. A grey line under each names what it installs and the ports it uses. | `components.fingerprint.enabled`, `components.relay.enabled`, `components.database.enabled` |
| **Install** | Install path; Windows service name; Start the service automatically; SDK architecture (`auto (detect)`, `x64`, `x86`); Install the DigitalPersona SDK; Manage Windows Firewall rules; Install the tray icon; Remove an old FingerprintService before installing | `install_path`, `service_name`, `auto_start`, `components.fingerprint.sdk.architecture`, `components.fingerprint.sdk.install`, `firewall.manage_rules`, `optional_overrides.tray_enabled`, `optional_overrides.retire_legacy_fingerprint_service` |
| **Fingerprint scanner** | Listen address; WebSocket port; Engine port; Engine API key + `Generate key`; Allow requests without API key (development only); Simulate the scanner (development only); Match threshold; Match margin; Minimum capture quality; DigitalPersona runtime folder (optional) | `env.fingerprint.FINGERPRINT_SERVICE_HOST`, `FINGERPRINT_SERVICE_PORT`, `FINGERPRINT_ENGINE_PORT`, `FINGERPRINT_ENGINE_API_KEY`, `FINGERPRINT_ENGINE_ALLOW_NO_AUTH`, `FINGERPRINT_SERVICE_SIMULATION`, `FINGERPRINT_ENGINE_MATCH_THRESHOLD`, `FINGERPRINT_ENGINE_MATCH_MARGIN`, `FINGERPRINT_MIN_QUALITY`, `DPUDD_PATH` |
| **Turnstile relay** | Listen address; Gateway port; Gateway token + `Generate token`; Relay board topic prefix; Turnstile channel; Channels locked on connect | `env.relay.RELAY_GATEWAY_HOST`, `RELAY_GATEWAY_PORT`, `RELAY_GATEWAY_TOKEN`, `RELAY_TOPIC_PREFIX`, `RELAY_CHANNEL`, `RELAY_RESET_CHANNELS` |
| **MQTT broker** | Broker host; Broker port; Username; Password + `Generate password`; QoS; Broker URL override (optional); Install Mosquitto with Chocolatey; Configure the Mosquitto listener on this PC; Mosquitto folder; Listener bind address; Add firewall rule for the broker port | `env.relay.MQTT_HOST`, `MQTT_PORT`, `MQTT_USERNAME`, `MQTT_PASSWORD`, `MQTT_QOS`, `MQTT_URL`, `components.relay.mosquitto.install_via_choco`, `configure_listener`, `install_dir`, `bind_address`, `firewall_rule` |
| **Offline database** | Gym's web address; Activation code; Name for this PC; App folder; Web port for the tablets; Address the tablets use; PHP workers; Install MySQL, PHP and Caddy with Chocolatey; MySQL port; Database name; App login; App login password + `Generate password`; MySQL root password + `Generate root password`; Send every / Fetch every / Check while offline (seconds) | `components.database.cloud_url`, `activation_code`, `label`, `app_dir`, `http_port`, `lan_url`, `php_workers`, `install_via_choco`, `mysql.port`, `mysql.database`, `mysql.username`, `mysql.password`, `mysql.root_password`, `env.database.DATABASE_SYNC_PUSH_SECONDS`, `DATABASE_SYNC_PULL_SECONDS`, `DATABASE_SYNC_RECONNECT_SECONDS` |
| **Cloudflare tunnel** | Connector token (optional); `Show secrets` / `Hide secrets`. Leave the token blank if the kiosk has no Cloudflare tunnel. | `cloudflared_token` |
| **Advanced env** | Group picker (`shared`, `fingerprint`, `relay`, `database`); a Key / Value / Remove table; `Add variable`; npm registry; npm install timeout (s); Chocolatey install timeout (s); cloudflared install timeout (s); Service start delay (s); Health check timeout (s) | `env.<group>.<KEY>`, `optional_overrides.*` |
| **Preview & Generate** | Read-only summary: install path, service name, enabled components, effective ports, cloudflared yes/no, and the files that will be packaged (a dry run of the file resolver). Generation itself is the **Deploy Packages** button in the left panel. | – |

The Raw JSON view edits the whole manifest as text. Apply pushes it back into the form and re-runs validation. Renaming a key in the Advanced env table takes effect when the field loses focus.

## Secrets

- A key counts as secret when its name contains `KEY`, `TOKEN`, `SECRET`, `PASSWORD` or `PASSWD` (any case). Secret fields and table cells show as dots until you click `Show secrets`. `cloudflared_token` is always treated as secret.
- `Generate key` produces 32 random bytes as 64 hex characters (fingerprint engine API key). `Generate token` produces 32 random bytes as base64url (relay gateway token). `Generate password` produces a random broker password.
- **Clear Secrets** replaces every secret value in every env group with a `<KEY>` placeholder (the tunnel token becomes `<CLOUDFLARED_TOKEN>`), so a manifest can be saved and shared as a starting point.
- Do not commit a manifest with secrets filled in. The template in the repository holds placeholders only (`<FINGERPRINT_ENGINE_API_KEY>`, `<RELAY_GATEWAY_TOKEN>`, `<MQTT_PASSWORD>`, empty `cloudflared_token`), and validation refuses to package a placeholder.

## Validation

Errors (E) block generation. Warnings (W) and Info lines do not. The IDs below are the ones in `configurator/SchemaValidator.cpp`.

**Whole manifest and files**

| ID | Severity | Rule |
|---|---|---|
| V01 | E | Root must be a JSON object. |
| V02 | E / W | `schema_version` present but not 3 is an error. Absent is a warning: the manifest is treated as a legacy fingerprint-only manifest. |
| V30 | E | `files` must map a package path to a source path; every value must be a path. |

**Install**

| ID | Severity | Rule |
|---|---|---|
| V03 | E | `install_path` is required and must be an absolute Windows path (`C:\...`). |
| V04 | E | `service_name` is required; letters, digits, `-` and `_` only; 64 characters at most. |
| V05 | E | `auto_start` must be true or false. |
| V29 | E | Overrides: timeouts and delays are whole seconds (at least 1); the npm registry is an http(s) URL; flags are true or false. |
| V32 | W | Fingerprint is on but the SDK will not be installed. The scanner needs it. |
| V33 | W | Firewall rules are not managed while a component listens on a non-loopback address. Open the port by hand. |

**Components**

| ID | Severity | Rule |
|---|---|---|
| V06 | E | `components.<key>.enabled` must be true or false. At least one component must be enabled. |
| V07 | E | SDK architecture must be `auto`, `x64` or `x86`. |

**Env, all groups**

| ID | Severity | Rule |
|---|---|---|
| V08 | E / W | `env` must be an object of groups and each group an object. An unknown group is ignored (warning). |
| V09 | E / W | A key must be a valid variable name. Objects and arrays are errors. Booleans and numbers are stored as text (warning). |
| V10 | E | The same key in two groups. |
| V11 | E | `FINGERPRINT_SERVICE_ENABLED` and `RELAY_GATEWAY_ENABLED` are set by the component checkboxes. Remove them from env. |
| V12 | E | A `<PLACEHOLDER>` value in a required or secret key of an enabled component, or in the tunnel token. |
| V16 | E | A port must be a whole number between 1 and 65535. |
| V17 | E | The effective ports of enabled components must all differ. |
| V18 | E | Hosts and the Mosquitto bind address must be `127.0.0.1`, `0.0.0.0` or an IPv4 address. `MQTT_HOST` is skipped when `MQTT_URL` is set. |
| V31 | W | A non-secret key holds something that looks like a secret (32 or more hex characters, or starts with `eyJ`). Move it to a key whose name contains KEY, TOKEN, SECRET or PASSWORD so it is masked. |

**Fingerprint scanner**

| ID | Severity | Rule |
|---|---|---|
| V13 | E / W | The engine API key is required unless `FINGERPRINT_ENGINE_ALLOW_NO_AUTH` is true. A key shorter than 32 characters is a warning. |
| V14 | W | No-auth or simulation is switched on. Development only. |
| V23 | E | Match threshold and match margin must be numbers between 0 and 1. |
| V24 | E | Minimum capture quality must be a whole number between 0 and 100. |
| V34 | W | `dpudd-addon.node` is not built in the repository. Run `npm run build:addon` in `kiosk-service` before packaging. |

**Turnstile relay and MQTT broker**

| ID | Severity | Rule |
|---|---|---|
| V15 | E / W | The relay gateway token is required. A token shorter than 16 characters is a warning. |
| V19 | W | The topic prefix does not start with `/`. The gateway adds it, so this is only a warning. |
| V20 | E | Turnstile channel must be between 1 and 32. |
| V21 | E | Reset channels must be a comma-separated list of channels between 1 and 32. |
| V22 | E | QoS must be 0, 1 or 2. |
| V25 | E | Broker username and password are required when the installer installs or configures Mosquitto. |
| V26 | W | The listener is configured on this PC but `MQTT_HOST` points elsewhere. |
| V27 | E | The broker URL must start with `mqtt://`, `mqtts://`, `ws://` or `wss://`. |

**Offline database**

The GUI shows the manifest loader's own rules for `components.database`, so the GUI and the command-line tool agree: both MySQL passwords set (12–128 of `A-Z a-z 0-9 - _`, not the same), names of letters, digits and `_` (the login is not `root`), `app_dir` an absolute folder outside `install_path`, `cloud_url` an `https://` address (empty is a warning), `lan_url` an `http://` address or empty, every port different from the others and from the PHP worker range. A warning also appears while `build\offline-app.zip` has not been built.

**Cloudflare tunnel**

| ID | Severity | Rule |
|---|---|---|
| V28 | E / Info | A non-empty token must be base64 JSON with string fields `a`, `t` and `s`. An empty token is an Info line: no tunnel will be installed. |

## Generation settings

| Setting | Default | Notes |
|---|---|---|
| Generic installer binary | `KioskServiceInstaller.exe` next to `KioskConfigurator.exe` | Copied into every bundle. |
| Repository root | Found automatically: the closest folder above the exe or the current folder that contains `kiosk-service/package.json` | Relative `files` paths in the manifest resolve from here. Use `...` to pick a different checkout. |
| Output root | `.\deploy-output` | Each run writes `Deploy-<service_name>-<YYYY-MM-DD_HHMMSS>` inside it. |
| Encryption key | Random per bundle | Stored as `config.key` in the bundle. |
| Zip | Off | Also writes `<folder>.zip` next to the folder. |

Before generating, the GUI checks that the installer, the signing keys and the repository root exist, then runs the same bundle builder as the command-line tool and streams its log into the dialog. Generation is refused while the Validation panel shows an error.

## Signing keys

Keys are stored in `%ProgramData%\KioskConfigurator\keys\private.pem` and `public.pem` (RSA-3072, the same algorithm as the command-line tool's `signing.private` / `signing.public`). They are created the first time they are needed. **Cryptographic Settings** in the left panel regenerates or exports them; the private key is never shown.

The old FingerprintConfigurator keys under `%ProgramData%\FingerprintConfigurator` are not reused. Generate a new pair. Fingerprint kiosks never receive kiosk-service packages and the new installer only accepts packages signed with the key embedded in `config.pkg`, so the two key sets never need to match.

## Adding a component

The installer, the tray configuration, the env flattening and most validation rules are driven by two catalogs, so a new component is mostly data:

1. Add one `ComponentDescriptor` to `src/ComponentCatalog.cpp`: key, display name, enable variable, required/secret/port/host env keys, prerequisite kind, health probe, tray status probe and firewall rules.
2. Add the component's files to `src/PackageFileCatalog.cpp` with `requiredFor` set to the new component id.
3. Add the component's env group to `BuildDefaultManifest()` in `src/ManifestLoader.cpp` and to `deploy_config.template.json`. A test checks that the two match.
4. Add one form section in `configurator/FormEditor.cpp` and a `NavigationSection` entry, then any component-specific validation rules in `configurator/SchemaValidator.cpp`.
