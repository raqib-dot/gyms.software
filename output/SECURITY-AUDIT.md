# Security Audit — Gym Management SaaS Platform

**Date:** 2026-09-11 · **Method:** static analysis (PHP/npm/composer CLIs unavailable on PATH; no runtime test execution) · **Scope:** full stack — Laravel app, cluster/internal API, webhooks, kiosk & hardware surface, frontend, git hygiene, dependencies (static)

---

## Executive Summary

**No critical unauthenticated vulnerabilities were identified.** The codebase shows above-average security maturity: HMAC-signed cluster APIs with nonce/timestamp replay protection, signature-validated webhooks across all four providers, hashed kiosk tokens, rate-limited PIN entry, custom HTML sanitizers for user content, and tenant scoping enforced before route model binding.

The findings concentrate in **data-at-rest protection for biometric/PIN data**, **repository hygiene** (tracked binary/credential artifacts), **one hardcoded trusted IP**, and **process gaps** (CI never gates deployment; no automated dependency auditing). Nothing found suggests remote compromise by an unauthenticated attacker; the realistic worst case is a **database exfiltration scenario**, where two findings (plaintext biometric templates, reversibly encrypted PINs) materially raise impact.

---

## Findings

### MEDIUM-1 — Biometric templates stored unencrypted at rest

**Where:** `database/migrations/2024_01_01_000002_add_gym_fields_to_users_table.php:48` — `users.biometric_template` is plaintext `TEXT`. Consumed by `BiometricService` (`storedTemplates()`, `matchScore()`, `enrollFingerprint()`).

**Impact:** A DB dump (backup theft, SQL injection elsewhere, rogue admin) yields raw fingerprint templates for every enrolled member across all tenants. Fingerprint templates are **special-category biometric data under GDPR Art. 9** — this materially changes breach-notification obligations and fines. Templates cannot be reissued like passwords.

**Fix:** Add an `encrypted` cast on the User model for `biometric_template` (Laravel's AES-256-GCM via APP_KEY). `BiometricService` already works on template strings in memory, so decryption-at-read is a small change. Confirm `GdprService::purge` still scrubs the column (User.php:258 already force-clears templates for deleted members — good).

### MEDIUM-2 — PINs reversibly encrypted by design; legacy plaintext until first use

**Where:** `app/Models/User.php` — `encodePinForStorage()`/`decodePinForStorage()` (~line 1145), `pinMatches()` (line 1324).

**Details:** PINs are encrypted rather than hashed because the product emails/displays them to members (see `emails/kiosk-member-pin.blade.php`). Two residual risks:
1. Reversible encryption means **APP_KEY + DB = all PINs**. Anyone with backup access to both recovers every member PIN. With a 5-digit space (100k), brute force is trivial regardless — but encryption-at-rest still blocks the DB-only exfiltration path.
2. `pinMatches()` contains a **lazy migration**: legacy plaintext 5-digit values are upgraded to encrypted storage only when that member next authenticates. Until then, the DB holds raw PINs (identifiable by `REGEX ^\d{5}$`).

**Fix:** Add a one-shot artisan command to bulk-encrypt any remaining `^\d{5}$` rows (the detection regex already exists in code). Consider documenting that PINs are a *convenience factor*, not an auth factor, anywhere they're used for sensitive actions.

### MEDIUM-3 — `mosquitto.db` (MQTT credential database) committed to git

**Where:** repo root `mosquitto.db` (2,106 bytes, tracked).

**Impact:** Mosquitto's persistence DB can contain hashed broker credentials and session state. Even if hashes are bcrypt-class, this is a credential artifact in version control — forever, across forks/clones. Companion bloat: `relaysdk/mosquitto-1.6.9-install-windows-x64.exe` (installer binary), Siemens TIA Portal project DBs — 570 MB pack total.

**Fix:** `git rm --cached mosquitto.db`, add to `.gitignore`, rotate any MQTT credentials that file ever protected. Purge from history with `git filter-repo` if the repo is ever made public. (`android-kiosk-webview/app/local.properties` is also tracked despite its own header saying it must not be — currently SDK paths only; remove it anyway.)

### MEDIUM-4 — Hardcoded admin-bypass IP

**Where:** `config/security.php` — `'192.248.151.38/32'` merged into `auth.ip_blocking.admin_bypass_cidrs` unconditionally.

**Impact:** Any principal at that IP permanently bypasses the IP-block layer on every node, and the address is disclosed to anyone who reads the code (or a leaked repo). If it's a static office IP, rotation/loss of that machine becomes a silent long-term trust. Defense-in-depth layer only (session auth still applies), but it defeats the stated purpose during a targeted attack.

**Fix:** Move to `env('AUTH_IP_ADMIN_WHITELIST')` only; keep the value in the ops runbook/secret store.

### MEDIUM-5 — Deployment is not gated by any check

**Where:** `.github/workflows/ci.yml` (`on: workflow_dispatch` only); `build-assets.yml` deploys on every push to `master`; NodePanel deploys from the push webhook.

**Impact:** Deliberate ("test failures cannot force production nodes to compile the frontend") but it means the 457-file test suite, view/i18n/CSP lints, and `composer validate` **never block a deploy**. A bad push — including one introducing a security regression — ships immediately to all nodes.

**Fix:** Add a fast-gate workflow (unit suite + JS tests + the three lint checkers + `composer audit`) as a required status check on `master`; keep the asset-build/deploy webhook flow unchanged.

### LOW-1 — SQL identifiers interpolated without backtick-escaping in tenant migration DDL

**Where:** `ClusterController::importTenantDatabaseDump()` — `DB::statement("CREATE DATABASE IF NOT EXISTS \`{$tenantDb}\` …")`; `remapTenantDatabaseIds()` — `UPDATE \`{$tenantDb}\`.\`{$table}\`` (lines ~5813, 5895+). Shell paths *are* properly `escapeshellarg`'d.

**Details:** `$tenantDb` originates from `gyms.tenant_database` / `gym_networks.tenant_database` (auto-generated as `gym_<uuid>`, but mass-assignable/admin-settable); `$table` comes from `information_schema` (trusted). The endpoint is HMAC-authenticated node-to-node, so exploitation requires a malicious/compromised admin node — but the code elsewhere (the operator-hint builder) *does* escape backticks, showing the authors know the rule and missed it here.

**Fix:** Add ``str_replace('`', '``', $tenantDb)`` (or a `quoteIdentifier()` helper) in the DDL paths. Cheap defense-in-depth at a cluster trust boundary.

### LOW-2 — Cluster node URLs used in HTTP client without scheme validation

**Where:** `ServerConnector::resolveNodeBaseUrl()` (line 356) — validates only non-empty.

**Impact:** SSRF-by-registry: if an attacker could write a `server_nodes.url` row (admin compromise), the app would POST HMAC-signed requests with node tokens to an arbitrary URL. The trust boundary is the admin node itself, so this is escalation-after-compromise, not a primary vector.

**Fix:** Validate `https?://` scheme + host against an allowlist pattern when resolving node URLs; fail closed on mismatch.

### LOW-3 — Session cookie `secure` defaults to env-unset

**Where:** `config/session.php` — `'secure' => env('SESSION_SECURE_COOKIE')` (null → auto/False in practice for non-HTTPS requests).

**Impact:** If a node's `.env` omits the variable, session cookies lack the Secure flag; combined with any plaintext-HTTP ingress (e.g., origin directly exposed, bypassing Cloudflare), sessions are stealable.

**Fix:** Default hard: `'secure' => env('SESSION_SECURE_COOKIE', true)` and explicitly set `false` in local dev configs.

### LOW-4 — Email HTML not sanitized server-side before send/render

**Where:** `emails/reach/raw.blade.php` renders campaign HTML raw; the Reach editor's `blocks/html` stores raw HTML; the *workspace preview* sanitizes client-side via `sanitizeEmailHtml()` (reach-mail/utils.ts — solid: DOMParser, `on*` strip, scheme blocklist, srcdoc removal, style allowlist).

**Details:** Client-side sanitization is fine for the staff viewer (attacker JS can't run unless it already ran), and mail clients strip scripts anyway. Residual risk is **phishing-content injection** by lower-trust staff roles into campaigns sent under the gym's domain — a policy/compliance issue more than technical.

**Fix:** Note in role docs; optionally server-side clean with an allowlist tag set before relaying through ClusterRelayTransport.

### INFORMATIONAL — verified strong (no action)

- **Internal cluster API:** HMAC-SHA256 over method+path+timestamp+nonce+body; nonce pattern + ±300 s window + atomic-cache uniqueness; per-node encrypted tokens; client nodes pin the single admin UUID. Fail-closed on missing/ambiguous registry rows.
- **Webhooks:** GoCardless (`Webhook::parse` signature), Stripe, Stripe-Connect account events, Tide, and Twilio (`validateWebhookSignature`) all signature-verified before processing; `PaymentWebhookReceipt` audit trail.
- **Kiosk tokens:** `KioskLink` stores SHA-256(token), encrypted copy, prefix only; `verifySecret()` uses `hash_equals`; rotation supported; secret stripped from URLs via redirect to avoid history/referer leakage; encrypted-cookie session binding.
- **Magic login:** `signed:relative` middleware, 10-minute `temporarySignedRoute` expiry, admin surface only.
- **Rate limiting:** kiosk PIN per-gym configurable max attempts + lockout; RFID tap throttling; registration OTP per-email + per-terminal cooldowns; password reset 3/60 s; `contact-form`/`registration-waitlist`/`browser-api` limiters registered.
- **XSS:** tenant-website HTML passes through a well-built server-side sanitizer (allowlist tags/attrs, `on*` strip, `javascript:` scheme rejection via entity-decoded comparison, `noopener noreferrer` on `_blank`); JSON payloads embedded via `json_encode` with full HEX flags; React raw-HTML sites are all server-generated QR SVGs.
- **SQLi:** no raw user-interpolated SQL found in app code (337 raw-query sites reviewed; all parameterized or static); no `create/update($request->all())` mass-assignment patterns; `shell_exec` confined to mysqldump/mysql with full `escapeshellarg`.
- **Uploads:** extension + MIME + size caps on all reviewed upload paths (images 2–8 MB, APK 200 MB with MIME type, CSV 10 MB, documents 10 MB).
- **Auth surfaces:** three guards policed by `EnsureRouteSurface` + `EnsureMemberPortalUser`/`EnsureStaffPortalUser`; member portal uses policy checks (`$this->authorize('view', $supportTicket)`) and feature-flag 404s; `Gate::before` software-admin override is explicit.
- **Tenant isolation:** `TenantScope` runs before route model binding; session gym-switching validated against linked networks; invalid tenant logs out all guards and redirects to the correct surface.
- **Secrets in code/git:** no live keys in source; `.env*` variants and `*.jks` correctly gitignored; no `.env` ever tracked in history; `APP_DEBUG` defaults false.
- **Crypto hygiene:** bcrypt password hashes with legacy-tolerant verification; `hash_equals` for token/PIN comparisons; decrypted node tokens never logged (only UUIDs).

### DEFERRED — could not verify in this environment

- **Dependency CVEs:** `composer audit` / `npm audit` could not run (PHP/composer/npm not on PATH; no npm CLI in the available Node runtime). Run both locally and ideally gate on them in CI. Review highlights by hand: `dompdf` (CVE-prone history — used for invoice PDFs), `zbateson/mail-mime-parser` (inbound email parsing is a hostile-input surface), `aws/aws-sdk-php`, `twilio/sdk`, `pragmarx/google2fa-laravel`.
- **Runtime behavior:** no tests executed; TLS/cookie/headers behavior on live nodes not observed.
- **C++ satellite services** (`kiosk-service`, `KS-Auto`, `FP-Auto`) — out of scope of this pass; they run on gym LANs with MQTT credentials and deserve their own native-code review.

---

## Remediation Priority

| # | Finding | Severity | Effort |
|---|---|---|---|
| 1 | Encrypt `users.biometric_template` (cast + verify purge) | Medium | Hours |
| 2 | Bulk-encrypt legacy plaintext PINs (artisan command) | Medium | Hours |
| 3 | Untrack `mosquitto.db` (+ rotate MQTT creds), `local.properties` | Medium | Minutes |
| 4 | Remove hardcoded `192.248.151.38/32` bypass IP | Medium | Minutes |
| 5 | Fast-gate CI on `master` (tests + lints + `composer audit`) | Medium | 0.5–1 day |
| 6 | Backtick-escape `$tenantDb` in migration DDL | Low | Minutes |
| 7 | Scheme-validate node URLs in `ServerConnector` | Low | Hours |
| 8 | `SESSION_SECURE_COOKIE` default true | Low | Minutes |
| 9 | Run `composer audit` + `npm audit`; review dompdf/mail-mime-parser advisories | Unknown | Hours |

## 交付文件

- [SECURITY-AUDIT](E:\GitHub Projects\gym-software\output\SECURITY-AUDIT.md)
