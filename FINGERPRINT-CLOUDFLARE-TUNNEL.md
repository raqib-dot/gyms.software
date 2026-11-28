# Cloudflare Tunnel setup for fingerprint engine (production)

This repo’s fingerprint matching is performed by the **kiosk service fingerprint engine** (`kiosk-service/`) (default `http://127.0.0.1:8766`) and called by the cloud Laravel app (`App\Services\BiometricService`).

When kiosks live behind gym NAT/private networks, you need a **reverse tunnel** so the cloud server can reach the on‑prem engine.

This guide standardizes on **Cloudflare Tunnel** (cloudflared) as the production approach.

## What you will end up with

Per gym (or per site) you will have:

- A kiosk/on‑prem machine running:
  - `kiosk-service` (Node) locally
  - `cloudflared` as a service
- A stable HTTPS hostname that Cloudflare routes to the local engine:
  - `https://<gym-or-site>-biometric.yourdomain.com` → `http://127.0.0.1:8766`
- Laravel configured **per gym** (via Settings → Integrations → Fingerprint / Biometric Engine):
  - `Biometric URL` = the Cloudflare hostname
  - `Biometric API Key` = shared secret (must match `FINGERPRINT_ENGINE_API_KEY` on the kiosk)
  - (optional) Cloudflare Access service token headers

## 1) Kiosk/on‑prem machine prerequisites

1. Install Node.js (v16+ recommended; v18+ is fine).
2. Ensure `kiosk-service` runs and responds locally:
   - `curl -H "Authorization: Bearer <FINGERPRINT_ENGINE_API_KEY>" http://127.0.0.1:8766/health`
3. Set **engine auth** on the kiosk machine (do not leave it blank in production):
   - Set `FINGERPRINT_ENGINE_API_KEY` in `kiosk-service/.env`.

> Security default: the engine now **requires** `FINGERPRINT_ENGINE_API_KEY` unless you explicitly set `FINGERPRINT_ENGINE_ALLOW_NO_AUTH=true` (dev-only).

## 2) Create a Cloudflare Tunnel

In Cloudflare Dashboard:

1. Go to **Zero Trust** → **Access** → **Tunnels**.
2. Create a new tunnel (name it like `gym-<id>-biometric`).
3. Choose the connector type for the kiosk OS (Windows/Linux) and follow the install steps.

Cloudflare will provide:
- a **Tunnel token** OR a credentials file depending on install method.

## 3) Configure the tunnel to route the engine

In the tunnel configuration, add a **Public Hostname**:

- **Hostname:** `gym-<id>-biometric.yourdomain.com`
- **Service:** `http://127.0.0.1:8766`

Notes:
- Cloudflare Tunnel supports WebSockets automatically when routing HTTP services.
- You are not opening inbound ports on the gym router; the connector makes an outbound connection.

### Optional: also tunnel the WebSocket capture port (advanced)

Only do this if you must (it exposes capture over the internet and requires a stronger threat model).

- Hostname: `gym-<id>-fingerprint-ws.yourdomain.com`
- Service: `http://127.0.0.1:8765`

Then set the kiosk WS URL accordingly (see `config/kiosk.php` usage). For most deployments, keep the WS capture local to the kiosk.

## 4) (Recommended) Protect the tunnel with Cloudflare Access

If you enable Cloudflare Access in front of the hostname, you can require a **Service Token** from your Laravel server.

In Cloudflare Zero Trust:

1. Go to **Access** → **Applications** → **Add an application**.
2. Type: **Self-hosted**.
3. Domain: `gym-<id>-biometric.yourdomain.com`
4. Add a policy that allows **Service Auth**.
5. Create a **Service Token**.

You’ll get:
- `Client ID`
- `Client Secret`

In this repo, `BiometricService` will send these headers **if configured on the gym**:
- `CF-Access-Client-Id: <client id>`
- `CF-Access-Client-Secret: <client secret>`

## 5) Configure the gym in Laravel (per gym)

In the web app:

1. Log in as a gym owner/admin.
2. Go to **Settings → Integrations → Fingerprint / Biometric Engine**.
3. Set:
   - **Biometric URL**: `https://gym-<id>-biometric.yourdomain.com`
   - **Biometric API Key**: a strong shared secret
   - (optional) Cloudflare Access Client ID/Secret
4. Ensure the kiosk/on‑prem engine uses the same shared secret:
   - `FINGERPRINT_ENGINE_API_KEY=<same secret>`

## 6) Verify

From the cloud server/app environment (or locally if you can reach it):

- Health:
  - `GET https://gym-<id>-biometric.yourdomain.com/health` (requires Authorization header)
- Engine auth:
  - Any `POST` call should return `401 Unauthorized` unless you send:
    - `Authorization: Bearer <BIOMETRIC_API_KEY>`
    - and if Access is enabled, the `CF-Access-*` headers too.

In the app:
- Try a fingerprint check-in. If matching fails, check Laravel logs and `kiosk-service/logs/fingerprint-service-*.log` on the kiosk.

## Operational notes

- Keep the engine bound to localhost (`127.0.0.1`) on the kiosk.
- Do not expose ports 8765/8766 directly on the public internet.
- Rotate the shared API key if you suspect exposure.
