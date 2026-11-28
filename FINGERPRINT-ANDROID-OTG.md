# Fingerprint on Android Tablet (OTG) — DigitalPersona U.are.U 4500

This repo already supports fingerprint capture via a **Windows kiosk bridge** (`kiosk-service` over WebSocket).

This document adds the **Android OTG** path:

- The tablet runs a tiny **Android WebView wrapper app** (`android-kiosk-webview/`).
- The WebView loads your kiosk URL and exposes `window.DigitalPersona.capture()`.
- The kiosk pages in this repo will automatically use that bridge if present.

## Why you need an app (not plain Chrome)

A normal mobile browser cannot call the DigitalPersona **Java SDK** or load the SDK native libraries. The only practical way to use the Java SDK with a web UI is:

- **WebView wrapper** (recommended), or
- a separate native app.

## 1) Web app (Laravel) — already updated

The following kiosk pages now detect `window.DigitalPersona.capture()` and will use it instead of the WebSocket bridge:

- `resources/views/kiosk/check-in.blade.php`
- `resources/views/kiosk/check-out.blade.php`
- `resources/views/kiosk/member-register.blade.php` (enrollment captures 3 samples)
- `resources/views/kiosk/classes.blade.php` (class booking by fingerprint)

So you don’t need any new API endpoints — the app still posts:

- `POST /api/kiosk/check-in/fingerprint`
- `POST /api/kiosk/check-out/fingerprint`
- `POST /api/kiosk/register/member`
- `POST /api/kiosk/classes/book/fingerprint`

## 2) Android WebView wrapper — build + install

Project:
- `android-kiosk-webview/`

### 2.1 Copy the vendor SDK (don’t commit it)

Copy:
- `C:\Program Files (x86)\DigitalPersona-Android\U.are.U SDK\Android\bin\android-21\dpuareu.aar`

To:
- `android-kiosk-webview/app/libs/dpuareu.aar`

### 2.2 Set the kiosk URL

Edit:
- `android-kiosk-webview/app/src/main/res/values/strings.xml`

Set `kiosk_url` to your kiosk page, e.g.
- `https://<your-app-domain>/kiosk/<kiosk-link-token>`

### 2.3 Run

Open `android-kiosk-webview/` in Android Studio and run it on the tablet.

The app injects a JS object:

- `window.DigitalPersona.capture()` → returns base64 ANSI 378 template (or empty string)
- `window.DigitalPersona.getLastError()` → reason when capture fails

## 3) Biometric matching engine (important)

For production-quality matching you should configure Laravel to use the **biometric engine HTTP API** exposed by `kiosk-service` on port **8766**.

### 3.1 Run the engine on a Windows machine

On a Windows machine with the DigitalPersona SDK installed:

```bash
cd kiosk-service
npm start
```

This starts:
- WebSocket capture bridge: `ws://<host>:8765` (Windows kiosk flow)
- HTTP engine: `http://<host>:8766` (matching + enroll/identify/verify)

Even in the Android OTG flow, you still want the **HTTP engine** so Laravel can do reliable identification.

### 3.2 Configure Laravel (.env)

Set these on the Laravel server (same values you already use for the Windows path):

```env
BIOMETRIC_URL=http://<windows-host>:8766
BIOMETRIC_API_KEY=<shared-key>
BIOMETRIC_TIMEOUT=30
```

### 3.3 Configure kiosk-service env

Set in `kiosk-service/.env` on the Windows machine running the engine:

```env
FINGERPRINT_ENGINE_API_KEY=<shared-key>
FINGERPRINT_ENGINE_MATCH_THRESHOLD=0.92
FINGERPRINT_ENGINE_MATCH_MARGIN=0.08
```

The engine reports the threshold and margin back to Laravel on every check, so set
them here rather than on the Laravel server.

Watch the precedence: the engine reads `BIOMETRIC_MATCH_THRESHOLD` and
`BIOMETRIC_MATCH_MARGIN` first and only falls back to the two names above. On a
machine running Laravel and the engine side by side, the engine also reads Laravel's
`.env`, so a `BIOMETRIC_MATCH_*` value there overrides what you set here.

If Laravel can’t reach the engine, the app falls back to a naive matcher (not recommended for production).

### 3.4 Cloudflare Tunnel (production)

If your Laravel server is remote (cloud) and the engine is on-site (Windows), use **Cloudflare Tunnel** so the cloud server can reach the on-prem engine without opening inbound ports.

See: `FINGERPRINT-CLOUDFLARE-TUNNEL.md`

## 4) Enrollment + verification flow

- **Enrollment** happens in `member-register` (captures 3 samples and posts them).
- **Verification/Identification** happens in `check-in`, `check-out`, and class booking.

Make sure the engine is configured **before you enroll**, so the engine’s enrollment store stays in sync.
