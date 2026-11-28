# Gym Management SaaS — Full-Depth Technical Analysis

**Date:** 2026-09-11 · **Branch:** `master` (clean) · **Analyzed statically** (PHP CLI not on PATH; no test execution)

---

## 1. Executive Summary

This is not a gym app. It is a **white-label SaaS platform for gym operators** that happens to contain a gym app. Roughly half the codebase is platform infrastructure: multi-node server clustering, per-tenant payment orchestration (GoCardless + Stripe Connect), a full email/SMS communications suite ("Reach"), tenant provisioning/migration between nodes, a hardware ecosystem (Android kiosk, Windows service, fingerprint scanners, turnstiles, card readers), and a marketing website generator.

Scale: ~26.3k LOC PHP, ~40.2k LOC Blade, ~80.2k LOC JS/JSX, ~106.8k LOC tests, 148 migrations, 1,944 commits since Dec 2025, ~112 commits in the last 30 days.

Overall assessment: **ambitious, well-tested, operationally mature — but showing structural strain at the seams.** The three dominant risks are god-object controllers, absent CI gating, and secrets/keystore hygiene at the repo edge.

---

## 2. System Topology

```
                        ┌──────────────────────────┐
                        │      ADMIN NODE           │
                        │  (hub: admin panel,       │
                        │   node pool, cluster      │
                        │   orchestration,          │
                        │   central auth, shop)     │
                        └───────┬──────────────────┘
              HMAC-signed        │        HMAC-signed
        /api/internal/*          │          /api/internal/*
        ┌──────────────┐         │         ┌──────────────┐
        │  CLIENT NODE │◄────────┴────────►│  CLIENT NODE │
        │ (tenant host)│   heartbeats      │ (tenant host)│
        └──────┬───────┘                   └──────┬───────┘
               │                                  │
     ┌─────────┼──────────────┐        ┌──────────┼─────────┐
     ▼         ▼              ▼        ▼          ▼         ▼
  Kiosk     POS          Member    Android    Windows    Fingerprint
  tablets   (browser)    portal    WebView    service    scanner svc
```

- **Node roles** (`config/cluster.php`): `admin` (hub) vs `client` (tenant-facing). Admin can also host tenants (`cluster.admin_hosts_tenants`).
- **Tenancy modes** (`config/tenancy.php`): `single_db` (default; `gym_id` scoping) or `multi_db` (per-gym/per-network MySQL schema with a `tenant` DB connection).
- **Distribution**: NodePanel-managed VPS fleet, deployed via push webhook + `deploy.sh` (v2.0, NodePanel port; legacy RunCloud support retained).

---

## 3. Request Lifecycle & Middleware Pipeline

`bootstrap/app.php` (Laravel 12 style, no Kernel class) defines a heavily customized pipeline:

**Web group (prepended, order matters):**
1. `ResolveTenantHost` — maps custom domains/subdomains → gym/node (multi-tenant host routing)
2. `CanonicalHostRedirect` — host canonicalization
3. `TenantScope` — **runs before route model binding** (explicitly appended to the middleware priority list) to prevent cross-tenant implicit binding leaks

**Web group (appended):**
4. `SetRequestLocale` / `TenantLocalePrefixRedirect` — i18n
5. `MaintenanceMode` — soft maintenance (guests 503; auth/kiosk/webhooks allowed)
6. `EnforcePlatformSecurityModes` — emergency lockdown / read-only toggle from Security settings

**API group:** `TenantScope` prepended.

**Notable details:**
- Event discovery is **disabled** (`withEvents(discover: false)`) with an explicit comment: discovery double-registers listeners. All 18 listeners mapped in `EventServiceProvider`.
- CSRF exemptions are surgical: Stripe/Twilio webhooks, `/api/internal/*`, email unsubscribe.
- Custom TokenMismatch rendering regenerates tokens for auth-flow POSTs (login/admin login/cluster login/2FA/logout) with password + Turnstile response stripped from flashed input.
- `trimStrings` exempts `content` fields to preserve intentional whitespace in marketing copy.

**Route surfaces** (guards in `config/auth.php`: `web`, `admin`, `member` — all session guards on the `users` provider, differentiated by middleware):
- **Gym/staff surface** — the main app (dashboard, members, classes, EPOS)
- **Admin surface** (`admin/*`) — software-admin node/cluster/platform management
- **Member portal** (`member/*`) — self-service bookings, billing, support
- **Kiosk** (public, token-gated via `RequireKioskSecret`, HMAC pairing)
- **Tenant marketing websites** — per-gym public sites with template/content overrides (`TenantWebsiteController`, `routes/web.php` 1,678 lines, 868 named routes)
- **Internal cluster API** (`routes/internal.php`, HMAC + nonce, no CSRF)

---

## 4. Tenancy Deep-Dive

### Resolution (`TenantScope` middleware)

Resolution order:
1. `X-Gym-ID` header — **only** in testing, or for `software_admin` role in production
2. Authenticated user's `gym_id`, with session-based switching to **linked gyms** (verified against `TenantContext::linkedGymIds()` — a session value pointing at an unlinked gym is rejected)
3. `software_admin` → full bypass (`tenant_scope_bypassed` container flag)

Defensive behavior worth noting: if the resolved gym doesn't exist (deleted tenant), the middleware **logs the user out of all known guards, invalidates the session, and redirects to the correct login surface** (gym/admin/member) with a clear error — explicitly designed to avoid production 500s from dangling `gym_id` references.

### Scoping

- `TenantContext` (static service, 248 LOC) holds current gym, resolves linked gym networks, and — in `multi_db` mode — **rewires the `tenant` DB connection per gym** (`resolveTenantDatabase` → `configureTenantConnectionDatabase`) and even applies per-connection **session timezones** (`applyDatabaseSessionTimezone`).
- `BelongsToGym` trait + `ResolvesTenantStorageConnection` concern give models automatic gym scoping and storage connection resolution.
- The middleware priority manipulation (`appendToPriorityList(StartSession::class, TenantScope::class)`) shows the author has been burned by binding-time leaks before and fixed it structurally.

### Tenant migration (node-to-node moves)

`TenantMigrationService` (2,863 LOC) + `ClusterController::provisionTenant` (lines 2054–3076 in a 6,003-line controller) implement full tenant relocation:
- `exportTenantPackage` / `importTenantPackage` (multi-db)
- `exportSingleDbPackage` / `importSingleDbPackage` (single-db)
- `exportTenantPhotos` / `importTenantPhotos` (media transfer)
- `purgeSingleDbTenant` / `purgeMultiDbTenant` (source cleanup, gated by `tenancy.purge_source_after_migration`)
- `MigrateGymToDedicatedNodeJob` (queue-driven) and an admin "resume migration" flow (there is a dedicated `AdminGymMigrationResumeTest`)

This is one of the most sophisticated parts of the system — essentially a self-hosted tenant relocation pipeline with checkpoint/resume.

---

## 5. Cluster / Multi-Node Design

### Node registry

`ServerNode` model (5 migrations) is the source of truth: UUID, encrypted per-node API token (`api_token_encrypted` + `api_token_hash`), role flags (`is_admin_node`), hosting metadata. **Strict mode**: runtime values (`cluster.node_id`, `cluster.admin_node_uuid`) must match registry rows — no silent fallback to another master URL; mismatches fail loudly. Recovery runbook + two repair shell scripts ship in-repo.

### Internal API security (`ValidateInternalApiRequest`)

- HMAC-SHA256 over `method + path + timestamp + nonce + body`, keyed with the per-node token
- Replay protection: nonce pattern-validated (`{16,128}` charset), timestamp window ±300s, nonce uniqueness cache (`cluster.replay.cache_store` — **required to be atomic**; the config comment explicitly warns about non-atomic stores)
- Bidirectional verification asymmetry: admin resolves any calling node from the registry; client nodes only accept the **one** admin node UUID
- `cluster_caller` ServerNode bound in container for downstream authorization

### Sync jobs (`ClusterSyncJobService`, 800+ LOC)

Durable outbox pattern: `ClusterSyncJob` records (pending → retrying → delivered/failed) with per-attempt `next_attempt_at` backoff, idempotency keys (`withIdempotencyKey`), and dual paths (`dispatchToNodeOrQueue` / `dispatchToAdminOrQueue`). 26 scheduled tasks include `cluster:heartbeat`, `cluster:monitor-heartbeats`, and `cluster:process-sync-jobs --limit=200`. Failures can be queued or recorded inline depending on persistence availability (`canPersistJobs`).

### Cross-node auth

- `validateAuthToken` / `verifyCredentials` endpoints for cluster SSO; client nodes cache validated auth for `auth_cache_ttl` (default 300s) so admin-node outages don't block logins.
- `ClusterSessionLogoutService` propagates logout across nodes (`syncLogout`, `logoutUser`).
- `UserClusterSyncObserver` (the only observer) syncs user directory upserts/deletes — disabled by default in tests.

### Heartbeat & outages

60s heartbeat interval, 135s stale threshold, outage windows (`ServerNodeOutage`), alert emails with reminder cadence. `LaunchServerNodeJob` (3,169 LOC!) handles node provisioning from the admin panel; `GymNodeAutoLaunchService` + `ServerNodeLaunch` track launches.

---

## 6. Billing Domain

The deepest third-party integration surface. ~10.5k LOC across GoCardless + Stripe service classes alone.

### GoCardless (~5.5k LOC)

- `GoCardlessPartnerService` (1,224 LOC): partner-level OAuth, app fees, Success+/Protect+ preferences, outbound payments
- `GoCardlessBillingService` (1,236 LOC): member billing, mandates, subscriptions
- `GoCardlessWebhookService` (617 LOC): payment/mandate/subscription events → `Payment` rows → `MemberBillingProfile` state machine, with provider snapshot fetching and defensive normalization (`normalizeEvent`, `markEventAsFresh` — freshness dedup)
- `BillingIntent` model: stateful billing operations with a `creating` hook
- `PaymentWebhookReceipt` table for webhook audit trail
- OAuth tokens live **only** in connection rows (`GymPaymentConnection`), never legacy gym settings — an explicit data-ownership decision documented in the README

### Stripe (~3.5k LOC)

- `StripePartnerService` + `StripeConnectedAccountService`: Connect OAuth, per-gym accounts
- `StripeTerminalPaymentService` (829 LOC) + `StripeTerminalService`: in-person card readers at kiosks
- `StripeBalanceSubscriptionService`, `StripeSubscriptionLinkResetService`, `StripeConnectStaleResetService` (admin-aggregated staleness reset across nodes)
- Admin↔client sync of partner config via `/api/internal/config/stripe-connect/sync`; admin diagnostics aggregate connection rows from hosting nodes

### Platform monetization

- `GymPackage` / `GymPackageAddon` / `PackageAddon` catalog, `ShopOrder`/`ShopProduct` hardware shop, `SmsCreditLedger` + `SmsTopupProduct` (SMS is a metered, purchasable resource), `EmailPackage`/`EmailPackageAssignment` quotas (`GymEmailUsageCounter` + `GymEmailLimitService`)
- `ProcessBilling`, `RetryFailedPayment`, `ProcessWaitlistPromotions` queue jobs

---

## 7. Communications ("Reach")

A full messaging platform embedded in the app:

- **Email campaigns**: `ReachEmailCampaign` + recipients, `MailcastService` (1,114 LOC — a partner mailcast integration, spec'd in `docs/mailcast-partner-spec.md`), `ReachEmailTemplateLibrary` (1,480 LOC), template editor (`ReachEditor/HtmlImportService`, 1,695 LOC) with a rich-text/MJML-ish pipeline and link-type registry
- **Inbound email**: `EnquiryInboundMailRouter` + `InboundRawMimeStorageService` (raw MIME storage), `Mailcow` integration (`reach:pull-mailcow-inbound` scheduled), unsubscribe + suppression lists (`EmailSuppression`), `EmailRecipientComplianceService`
- **SMS**: Twilio SDK, alpha-sender registration per country (`SmsAlphaSenderRegistration`, country catalog config), destination rates (`SmsDestinationRate`), per-number charge configs, sending policy, billing
- **Automations**: `ReachAutomation` + `ProcessReachAutomationsJob` + `SendReachAutomationEmailJob` — trigger-based email/SMS flows
- **Conversations**: unified inbox (`ReachConversation`, messages, attachments, ingress events) with cluster inbound sync
- **Compliance**: GDPR purge service, email authentication (SPF/DKIM/DMARC inspection via `DnsMxInspector`/`DnsRecordInspector`/`EmailAuthenticationService`)

---

## 8. Kiosk & Hardware Ecosystem

### Kiosk app (`KioskController` — 8,757 lines, 50 public methods)

A god controller, but a well-organized one: 8 service dependencies injected, React view-data assembly centralized (`baseKioskReactPayload`). It covers:
- **Check-in by PIN / QR / fingerprint / RFID** (+ check-out for each), guest check-in/out, occupancy
- **POS**: product search, barcode lookup, customer context, pending recalls, transaction storage, Stripe card-reader payments (start/status/cancel)
- **Class booking** from kiosk (PIN/fingerprint/QR)
- **Member registration** with fingerprint precheck, email OTP, webcam capture, profile-photo capture
- Turnstile integration (`TurnstileService`, `TurnstileEvent`, MQTT gateway in unit tests — `TurnstileServiceMqttGatewayTest`)

Business logic is properly delegated: `CheckInService` (membership validation, capacity limits, payment grace period, linked-gym cross-access, transactional guest/class check-ins), `BiometricService` (local template matching with match scores, duplicate detection across users, enrollment consistency validation), `ClassBookingService`, `TransactionService`.

### Distribution & hardware

- **Android**: `android-kiosk-webview/` — WebView wrapper loading the kiosk React app from the site; signed release APKs (keystore gitignored ✓), flavors, auto-versioning, published via `kiosk:publish-app` to a Download Center (`KioskAppRelease` model, per-release node sync)
- **Windows**: `KS-Auto/` (kiosk service deployer), `FP-Auto/` (fingerprint service deployer — DigitalPersona SDK bridge, per the JS tests)
- **Relay SDK** (`relaysdk/`): third-party relay/PLC integration samples (MQTT, Modbus, HomeAssistant, Siemens PLC) for door/turnstile control
- **Kiosk pairing**: `KioskPairing` claim flow via internal cluster API (`/kiosk-pairings/claim`)

---

## 9. Data Model

148 migrations. Heaviest tables by migration count: `users` (9), `gyms` (9), `membership_plans` (6), `server_nodes` (5), `kiosk_links` (5), `check_ins` (5), `payments` (4). Key architectural tables:

- **Platform**: `server_nodes`, `server_node_launches`, `server_node_outages`, `cluster_sync_jobs`, `tenant_migrations`, `gym_packages`, `package_addons`, `shop_*`, `support_tickets`
- **Tenant**: `gyms`, `gym_networks` (linked-gym networks), `settings` (JSON settings store — the cluster runtime values live here), `users`, `members`, `memberships`, `class_schedules`, `check_ins`, `transactions`
- **Billing/comms**: `gym_payment_connections`, `billing_intents`, `payment_webhook_receipts`, `member_billing_profiles`, `reach_*` (~10 tables), `email_*` (~8 tables), `sms_*` (~8 tables)
- **Security**: `login_attempts`, `login_ip_blocks`, `login_ip_whitelists`, `audit_logs`, `webauthn_credentials` (passkeys!), `staff_invitations`

Model richness: `User` has 56 relations; `Gym` has 23.

---

## 10. Frontend Architecture

- **Vite 7 with 60+ explicit entry points** — every React island is a separate entry (`admin-dashboard`, `reach-editor/main.ts`, kiosk `index.tsx`, 10 marketing pages…)
- **Three paradigms coexisting**: Blade (349 views, server-rendered app shell), React 19 islands (dominant, with lucide-react icons), Vue 3 (present in build; Pinia installed). React is clearly the strategic choice; Vue looks legacy.
- **Sophisticated bundle engineering**: custom `manualChunks` splits lucide-react into kiosk-icons / full-icons / core chunks because ~35 tiny icon chunks × HTTP/1.1 `artisan serve` was killing kiosk boot — with detailed comments explaining why the barrel file must stay with the union chunk. This level of comment quality is typical of the codebase.
- **JS test suite**: 46 `node --test` wiring/rendering tests (kiosk behavior, fingerprint SDK bridge, admin wiring)

---

## 11. Security Posture

**Strengths:**
- HMAC + nonce + timestamp on all internal cluster traffic
- Per-node encrypted tokens (no shared cluster secret)
- Turnstile (Cloudflare) bot protection with direct/relay allowlist policies
- IP blocking/whitelisting with admin bypass CIDRs, enforced at session level (`EnforceBlockedIpSession`)
- 2FA (Google2FA) with enforced enrollment middleware; WebAuthn/passkeys present
- CSP with nonces (enforced by a CI checker), security headers middleware, audit logging
- GDPR service with data purge; email suppression/compliance; webhook receipt audit trail
- Hard fail-closed behavior for tenant/cluster mismatches

**Findings (ranked):**

1. **Hardcoded admin-bypass IP** — `config/security.php` embeds `192.248.151.38/32` as an "emergency lockout safety net" admin bypass. This is a single point of knowledge/deception risk: anyone reading the config can identify a permanently trusted IP. Move to env-only with the value documented in the ops runbook.
2. **No CI gating** — `.github/workflows/ci.yml` is **manual-only** (`workflow_dispatch`); `build-assets.yml` deploys on every push to `master`. The comment says this is deliberate ("test failures cannot force production nodes to compile the frontend"), but it means the 457-file test suite never blocks a deploy. Push protection (branch rules requiring the check suite) is worth adding even if deploy stays webhook-driven.
3. **Keystore/secrets hygiene** — `.jks`/`keystore.properties` are gitignored ✓, but multiple live `.env` variants sit in the working tree (`.env.backup`, `.env.bak-kioskapp-*`, `.env.preview`). Any tooling that archives/copies the directory (including this analysis) touches real secrets. Rotate anything that ever leaked into a backup, and prune the stale variants.
4. **Session-guard triplication** — `web`/`admin`/`member` are three session guards over one users table. `TenantScope` iterates guards in surface-dependent order. This works, but guard confusion is a classic auth-bypass source; the `EnsureRouteSurface` middleware exists precisely to police it — keep that test coverage high.
5. Repo pack is 570 MB — mostly binary history; consider `git gc`/BFG housekeeping if clone times matter.

---

## 12. Test Suite

- **106.8k LOC across 457 files** — test code exceeds application code 4:1
- 366 Feature / 81 Unit / **0 Integration** (the suite exists in `phpunit.xml` but is empty — either a placeholder or an abandonment; `tests/deployment` and `tests/js` similarly sit outside PHPUnit)
- **Strict mode**: `failOnRisky`, `failOnWarning`, `beStrictAboutTestsThatDoNotTestAnything` — no placeholder tests allowed
- Tests run against **real MySQL** (`DB_CONNECTION=mysql`), not SQLite — production parity, at the cost of needing a live DB in CI
- Payment/biometric providers mocked via env (sandbox tokens, `BIOMETRIC_SDK_ENV=test`)
- Coverage areas match the risk map: cluster sync, tenant migration/resume, internal API auth, host routing, kiosk flows, GoCardless/Stripe, webhooks
- Non-PHP checks wired into `composer test`: view integrity, Blade i18n, CSP nonce lint

---

## 13. Operations

- **Deploy**: `deploy.sh` (19k, versioned header) — NodePanel-aware (dynamic site-user, PHP version normalization, NVM-managed Node 24), push-webhook driven
- **Schedules**: 26 in `routes/console.php` — cluster heartbeat/monitor/sync, membership expiry/unpaid reminders, fingerprint log sync, report dispatch, mailcow inbound pull, maintenance runner
- **Docs culture**: `docs/` has a cluster recovery runbook, GoCardless operations runbook, localization workflow, partner specs, gym-owner knowledge base — plus `DEPLOYMENT.md`, `DESIGN.md` (24.9k), and five fingerprint setup guides
- **CLAUDE.md codifies a real release process**: Android wrapper changes must bump `version.properties`, build signed APKs, publish to the Download Center, and commit the bump — evidence the author thinks about "how does this change reach a physical tablet?"

---

## 14. Code Quality Hotspots

| File | LOC | Issue |
|---|---|---|
| `KioskController.php` | 8,757 | God controller; 50 public actions. Split by concern (CheckIn, Pos, Registration, PaymentReader). |
| `AdminGymController.php` | 6,621 | Admin gym lifecycle; extract provisioning/migration subflows. |
| `Internal/ClusterController.php` | 6,003 | 50+ methods; tenant export/import is 2,000+ lines that belong in services. |
| `SettingsController.php` | 5,851 | Settings aggregation; payload services already exist — finish the extraction. |
| `AdminBillingController.php` | 4,710 | Billing ops console. |
| `LaunchServerNodeJob.php` | 3,169 | A job that is really a provisioning workflow. |

Encouragingly, the extraction pattern is already established (40+ `*Payload` services, single-responsibility service classes elsewhere) — the god objects are mostly **older surface area** that hasn't been refactored yet. Comments throughout are unusually honest about *why* decisions were made (event discovery off, middleware ordering, chunking strategy) — a strong maintenance signal.

---

## 15. Strategic Recommendations

1. **Split the platform from the product.** Reach, cluster orchestration, and billing rails are a separate SaaS. At minimum, enforce module boundaries (e.g., `App\Platform\*` namespace + dependency lint) so gym-app changes can't silently couple to platform internals.
2. **Gate `master`.** Add the check suite (or a fast subset: unit + JS + view/i18n/CSP lints) as a required status check; keep the NodePanel webhook deploy as-is.
3. **Refactor the five god controllers** in descending size order; the payload-service pattern to follow already exists in-repo.
4. **Kill the hardcoded bypass IP**; move to env-only.
5. **Decide Vue's fate** (migrate remaining islands to React or fence them) to retire the third UI paradigm.
6. **Populate or delete the empty Integration suite** — the current 4:1 test ratio is impressive, but integration-shaped coverage (multi-node flows) currently lives in Feature tests with HTTP fakes; real cross-node contract tests would catch sync-payload drift.
7. **Housekeeping**: prune stale `.env*` backups; consider shrinking the 570 MB pack; commit-signed APK versions per the CLAUDE.md process are already handled well.

---

*Generated by static analysis. Runtime verification (test execution, PHP linting) was not possible in this environment — `php` is not on the shell PATH.*
