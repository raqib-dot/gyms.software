# Android Kiosk WebView Wrapper (DigitalPersona U.are.U 4500 OTG)

This project is a small **Android app (Java)** that:

- Hosts a **WebView** and loads your existing kiosk URL (your Laravel app).
- Exposes a native bridge to the page via `window.DigitalPersona.capture()`.
- Uses the **DigitalPersona Android SDK** to capture an **ANSI 378 FMD** template and returns it as **base64**.

Your kiosk pages in this repo already auto-detect `window.DigitalPersona.capture()` and will use it instead of the Windows WebSocket bridge when present.

## 1) Prereqs

- Android Studio
- A tablet that supports USB OTG + a powered OTG hub if needed
- DigitalPersona Android SDK installed (you said it is here on Windows):
  - `C:\Program Files (x86)\DigitalPersona-Android\U.are.U SDK\Android`

## 2) Add the vendor SDK (DO NOT COMMIT)

Copy the AAR into this project:

- From:
  - `C:\Program Files (x86)\DigitalPersona-Android\U.are.U SDK\Android\bin\android-21\dpuareu.aar`
- To:
  - `android-kiosk-webview/app/libs/dpuareu.aar`

This repo intentionally does **not** include the AAR due to licensing.

## 3) Flavors (separate wrapper apps per kiosk mode)

This wrapper supports product flavors so each kiosk mode can be its own installed app:

- `checkin` → `/kiosk/{token}`
- `checkout` → `/kiosk/{token}/checkout`
- `registration` → `/kiosk/{token}/registration`
- `classes` → `/kiosk/{token}/classes`
- `pos` → `/kiosk/{token}/pos`

Each flavor has its own:

- `applicationIdSuffix` (so they can be installed side-by-side)
- `app_name`

It also overrides:

- `kiosk_path_suffix` (so the setup screen can construct the correct entry URL when a user types the setup code)

## 3b) Building and publishing to the downloads page

A release build puts itself on the gym-facing **Downloads → Kiosk App** page. There is nothing
to upload by hand:

```
gradlew assembleRelease
```

That builds every flavor and then runs `php artisan kiosk:publish-app`, which reads the
`output-metadata.json` Gradle writes beside each APK and publishes the builds. To build without
publishing, add `-PkioskAutoPublish=false`.

### Versions

`version.properties` holds the version. `versionCode` is Android's upgrade counter — a tablet
only offers an update when the new code is higher than the installed one — and a successful
publish bumps it, so the next build is always newer. Keep the file in version control and never
move the counter backwards. Set `versionName` (what gyms see, e.g. `1.5.0`) by hand.

Rebuilding without bumping replaces that version on the downloads page rather than adding a
second row, which is what you want while iterating. Tablets that already have that exact
versionCode installed will not treat it as an upgrade, so testers should uninstall first.

### Signing (required for release builds)

Without a keystore the release APK is unsigned and **no tablet will install it** — the publish
step prints a warning when that happens. Create the keystore once and back it up: every future
update must be signed with the same key, or Android treats it as a different app.

```
keytool -genkeypair -v -keystore kiosk-release.jks -keyalg RSA -keysize 2048 -validity 10000 -alias kiosk
```

Then create `android-kiosk-webview/keystore.properties` (gitignored, never commit it):

```
storeFile=kiosk-release.jks
storePassword=...
keyAlias=kiosk
keyPassword=...
```

A build machine can use `KIOSK_KEYSTORE_FILE`, `KIOSK_KEYSTORE_PASSWORD`, `KIOSK_KEYSTORE_ALIAS`
and `KIOSK_KEYSTORE_KEY_PASSWORD` instead.

### Where builds are published

`kiosk:publish-app` publishes to the Laravel site in this repo, and — when
`KIOSK_APP_PUBLISH_URL` and `KIOSK_APP_PUBLISH_TOKEN` are set — uploads to that remote site too.
Client nodes are told to refresh as soon as the admin node has the build, so the whole platform
picks it up rather than waiting for a cache to expire.

Useful flags:

| Flag | What it does |
|---|---|
| `--draft` | Upload but leave hidden until you publish it from Shop → Kiosk App |
| `--local` / `--remote` | Publish to only one of the two targets |
| `--build-type=debug` | Publish debug APKs instead of release |
| `--flavor=checkin` | Only publish one flavor (repeatable) |
| `--notes="..."` | Release notes shown to gyms |
| `--min-android=5.0` | Lowest Android version that can install the build |

## 3c) How an installed app updates itself

From 1.0.3 every flavor keeps itself up to date (`AppUpdater`). Publishing a build is all it
takes; nobody reinstalls anything and **nobody types three words again**. An update goes in over
the top of the installed app, which keeps the app's data, and the link to the gym is in that data.

What the app does, about every six hours and thirty seconds after it starts:

1. Asks its own gym's address — not gyms.software — `GET /api/kiosk-app/update?type=<type>&version_code=<installed>`,
   with the licence secret it was linked with in an `X-Kiosk-Secret` header. The builds are not
   public (the marketing downloads page has a password, the owner page a sign-in), so the secret
   is what proves the tablet may have one. It works on every node: a client node relays the list
   and the file from the admin node, the same way the owner Downloads page does.
2. If a higher `versionCode` is published, downloads it to the app's cache and checks it: the
   SHA-256 the server published, that it is this flavor's package, that it is newer, and that the
   tablet's Android is new enough for it. Android itself then refuses anything not signed with the
   same key as the installed app.
3. Installs it. How much of that happens by itself is Android's decision:

| Tablet | What happens |
|---|---|
| Android 12 or later, with **Install unknown apps** and **Display over other apps** both allowed for the app | Installs by itself once the screen has gone untouched for two minutes, and the kiosk reopens itself. Nobody does anything. |
| Android 9 or earlier, or Android 10–11 with **Display over other apps** allowed | A bar appears above the page. **Update now**, then **Update** on Android's prompt, and the kiosk reopens itself. |
| Anything else (the default on Android 10 and later) | The same bar. **Update now** opens Android's installer, which ends on **Open**. |

The first update on a tablet also asks for **Install unknown apps**: Settings, switch it on, Back.
**Later** on the bar hides it until the next check. A tablet with Google Play Protect may add its
own "App scan recommended" step; that is Google's, not ours.

Why **Display over other apps**: replacing an app closes it, and from Android 10 an app with
nothing on screen may not open itself. That switch is the one thing a gym can grant that lifts
the rule. The app draws nothing over anything. Without it the app never installs unasked,
because a kiosk that closes and stays closed is worse than one that is a version behind.

What does not update itself:

- **Builds older than 1.0.3.** They have no updater. Install 1.0.3 over the top once, from
  Downloads → Kiosk App; the tablet stays linked.
- **A tablet with no secret** — a POS tablet set up by hand on 1.0.2, which did not ask for one.
  Link it with a pairing key, or enter the licence secret under "Set up manually".
- **A licence that has been rotated or revoked.** The old secret stops working for updates, as
  it does for everything else.

A POS tablet linked before the till moved to `/pos` still holds `/kiosk/<token>/pos`. 1.0.3
moves that stored address to `/pos` on first start and keeps the secret, so it opens the new till
without being linked again (`KioskSetupFlow.entryUrlForStoredUrl`).

To watch it work: `adb logcat GymKioskUpdate:V *:S`.

### Testing an update

Two builds that differ only in version code, without touching `version.properties`:

```
gradlew assemblePosDebug -PkioskVersionCode=900
gradlew assemblePosDebug -PkioskVersionCode=901
```

Install 900, publish 901 to a test site, link the tablet to that site. On the Android emulator
reach the host over `adb reverse tcp:<port> tcp:<port>` and `http://127.0.0.1:<port>`, not
`10.0.2.2`: the emulator's built-in network cuts a 60 MB download short.

## 4) Configure kiosk credentials at runtime

This wrapper no longer hardcodes any per-gym kiosk URL.

### 4a) Pairing key (the normal way)

On first launch (or when app storage is cleared) the app shows **Link this kiosk** with a
three-word **kiosk key** (for example `amber tiger kiosk`) that it fetched from
`https://gyms.software/api/kiosk/pairing`.

1) On the gym's site open **Settings → Terminals** (`/settings/kiosk/links`).
2) Issue (or pick) the licence for this kiosk type and type the three words under **Link a kiosk**.
3) The kiosk, which polls gyms.software every few seconds, receives that licence's sign-in URL,
   secret and the gym's turnstile relay settings, stores them and opens the kiosk page.

Keys expire after 15 minutes; **New key** asks for another. The kiosk only ever talks to
gyms.software for this, so it works for gyms on their own node or custom domain without typing
a URL. The pairing server can be overridden for testing with
`adb shell am start -n <appId>/com.gymsoftware.kioskwebview.SetupActivity --es pairing_server_url http://<host>:<port>`
(persisted until `pm clear`).

### 4b) Manual setup (QR or setup code)

Tap **Set up manually instead** on the setup screen:

1) Scan the **Link QR** from the Terminal Links page.
2) Scan the **Secret QR** from the same license row.
3) Tap **Connect**.

If scanning isn’t possible, enter:

- setup code (or full URL)
- server base URL (when using setup code)
- kiosk secret

### Admin portal (where the QR + code come from)

In the Laravel app:

- Go to **Settings → Kiosk → Terminal Links**
- Click **Generate** (or **Rotate**) for the kiosk terminal type
- You’ll see:
  - a **Setup code** (short, human-enterable)
  - the kiosk URL(s) + **Link QR**
  - the **Kiosk Secret** + **Secret QR**

### Manual setup code entry

If you type the setup code on the tablet, you’ll also need:

- the **server base URL** (e.g. `https://gyms.software` or your own domain)
- the **kiosk secret**

The app stores base URL/setup code/secret locally after successful setup.

## 5) Configure turnstile relay unlocks

The check-in app can pulse the local MQTT relay gateway after a successful PIN or fingerprint check-in.

Set the relay once on the gym's **Settings → Terminals** page (the **Turnstile relay** card);
every kiosk linked with a pairing key picks it up automatically. For a manual setup, fill the
**Turnstile relay** fields under "Set up manually instead":

- **Relay gateway URL**: the LAN URL for the gateway, for example `http://192.168.1.183:8787`
- **Relay gateway token**: the same `RELAY_GATEWAY_TOKEN` set in `kiosk-service/.env`
- **Terminal ID**: the kiosk terminal ID, for example `front-kiosk-1`
- **MQTT topic prefix**: the module topic prefix, for example `/dingtian/relay100`
- **Relay channel**: usually `1`
- **Pulse duration**: usually `1000`
- **Contact mode**: usually `normally_open`

When scanning setup QR codes, the scanner only fills fields. Scan the **Link QR**, tap **Scan Secret QR**, enter the turnstile details, then tap **Connect**. The app clears any old saved secret when a Link QR does not contain one, so the tablet does not jump into the kiosk with a stale secret.

The Android app injects `X-Terminal-Id` into kiosk API requests and watches successful `/check-in/pin` and `/check-in/fingerprint` responses. It does not pulse the relay for failed attempts, checkout, registration, classes, POS, or QR check-ins.

For a tablet to reach the gateway, the relay gateway must listen on the LAN, not only loopback. In `kiosk-service/.env`, use a host like:

```env
RELAY_GATEWAY_HOST=0.0.0.0
RELAY_GATEWAY_PORT=8787
RELAY_GATEWAY_TOKEN=your-strong-local-token
```

The default unlock payload targets the Dingtian relay defaults:

- topic prefix: `/dingtian/relay100`
- relay channel: `1`
- pulse: `1000ms`
- contact mode: `normally_open`
- retained MQTT commands: disabled by the gateway

## 6) Build & install

Open `android-kiosk-webview/` in Android Studio, let it sync Gradle, then choose the variant.

Notes:

- This project targets **Java 17**.
- You’ll also need the vendor `dpuareu.aar` copied into `app/libs/` (see above).

CLI examples (Windows):

```powershell
cd android-kiosk-webview
./gradlew.bat assembleCheckinDebug
./gradlew.bat assemblePosDebug
```

## 7) What the web app expects

The WebView injects a Java object named `DigitalPersona` with:

- `String capture()`
  - Returns **base64** (ANSI 378 FMD) on success.
  - Returns empty string on failure.

- `String getLastError()`
  - Human-readable last error.

Your kiosk pages call `window.DigitalPersona.capture()` and then `POST` the returned string as `fingerprint_data`.

### The tablet itself (every build)

Every build injects `GymKioskApp`, for the things only the app can do to the tablet.

- `String signOut()`
  - Forgets the gym and goes back to the three-word pairing screen, the same as **Sign out this
    kiosk** on the hidden admin menu. The till calls it from its own Sign out button, after
    signing out of the site. Only the gym's own page is listened to: a page from any other address
    is ignored. Returns `{"ok":true}` at once; the page is gone a moment later.

### Receipt printer and cash drawer (POS build only)

The POS build also injects `GymPosPrinter`. A web page cannot open a connection to a receipt
printer, so the till page builds the receipt and the app prints it.

- `String printLocalJob(String jobJson)`
  - Saves the job to the tablet's own queue, then prints it. Jobs survive a reload or a restart and
    are retried until they print (twelve tries, or one day).
  - Returns `{"ok":true,"id":"…","deduped":false}`, or `{"ok":false,"error":"…"}` when there is no
    printer to send it to.
- `String openCashDrawer(String payloadJson)`
  - Pulses the drawer through the receipt printer. `{"pulse":{"pin":0,"on_ms":25,"off_ms":250}}`
    overrides the default pulse.
- `void updateBrandingCache(String json)`
  - The gym's receipt header and footer, kept for text receipts. Its `printer` entry is the printer
    the till prints to.
- `void setReceiptPrinter(String printerJson)`
  - `{"name","address","connection_type"}` straight after somebody picks a printer, or `null`.
- `String getPrintQueueStatus()`
  - `{"pending":0,"last_error":null}`
- `String scanForPrinters(String optionsJson)` (from 1.0.10)
  - Looks for receipt printers on the network the tablet is on: every address is tried on ports
    9100 and 9101. `{"skip":["192.168.1.50"]}` names the printers already set up, which are left
    alone. Nothing is sent to a printer, so no paper is fed.
  - Returns `{"ok":true}` at once, or `{"ok":false,"error":"no_network"}` /
    `"scan_in_progress"`. The result arrives a few seconds later as a `gym-pos-printer-scan`
    event: `{"status":"done","subnets":["192.168.1"],"factory_subnets":["192.168.123"],
    "printers":[{"host","port","address","network","make","model"}]}`.
    `make` and `model` come from the printer's own settings page, or (from 1.0.14) from the printer
    itself, asked on its print port with the ESC/POS identity query (GS I), which prints nothing. A
    printer that answers neither is listed by its address alone. An office printer (one taking IPP on
    port 631, which would print the query as a page) is not asked and is listed as "Office printer".
  - From 1.0.13, on a rooted tablet, the search goes on to the networks printers ship on
    (192.168.123.x, 192.168.192.x, 192.168.0.x) by borrowing an address on each for a few seconds.
    `factory_subnets` lists the ones it looked on. A printer found there has `network` set
    (`"192.168.123"`) and cannot be printed to until it is moved; see `adoptPrinter`. An unrooted
    tablet searches its own network only and sends `factory_subnets` empty.
- `String adoptPrinter(String optionsJson)` (from 1.0.13)
  - Moves a printer the search found on a factory network onto the gym's network:
    `{"host":"192.168.123.100","skip":[…]}`. The printer is switched to DHCP through its own
    settings page (the "J-Speed" Ethernet module most cheap 80mm printers use), restarted, and
    looked for again on the gym's network. Rooted tablets only.
  - Returns `{"ok":true}` at once, or `{"ok":false,"error":"no_network"|"scan_in_progress"}`. The
    outcome arrives up to a minute and a quarter later as a `gym-pos-printer-adopt` event:
    `{"status":"done","host","port","address","make","model"}` with the printer's new address, or
    `{"status":"failed","error":"no_root"|"unsupported_printer"|"not_found_after"|"exception"}`.
- `String checkPrinters(String optionsJson)` (from 1.0.13)
  - Whether each printer can be reached right now: `{"addresses":["192.168.1.50"]}`. Each is
    connected to on its print port and dropped, nothing sent. Returns `{"ok":true}`; the result
    arrives as a `gym-pos-printer-status` event: `{"status":"done","printers":[{"address","online"}]}`.
    Bluetooth addresses are left out.

The app reports back with `gym-pos-print` events on `window`: `detail.type` is `job` or `drawer`,
`detail.status` is `printed`, `retrying`, `failed` or `opened`.

The app never fetches print jobs from the site. Jobs the site queues (`pos_print_jobs`) are
claimed by the till page and handed to `printLocalJob`; see
`resources/js/pos-register/services/serverPrintJobs.js`.

A printer's address is `host`, `host:port` (9100 when no port is given) or a Bluetooth MAC. A
Bluetooth printer has to be paired in Android's settings first. USB printers are not supported.

Receipts print as a picture of the receipt page, so the logo and layout match the screen. If the
picture cannot be made the same receipt prints as plain text. Star printers are detected from
their settings page on port 80 and sent StarPRNT; everything else gets ESC/POS.

The page side is `resources/js/pos-register/util/nativeBridge.js`.

## Notes / troubleshooting

- The kiosk check-in endpoint currently requires a `webcam_capture` image.
  - This wrapper auto-grants WebView camera permission and requests Android runtime camera permission.

- The wrapper app locks orientation to **landscape** (`sensorLandscape`).

- If your kiosk URL is HTTPS (recommended), nothing special is needed.
  - If you test against an HTTP dev server, you may need to allow cleartext traffic.

- If the scanner isn’t detected:
  - Confirm OTG works and the app gets the USB attach prompt.
  - Confirm the `device_filter.xml` matches your reader VID/PID (adjust if needed).
