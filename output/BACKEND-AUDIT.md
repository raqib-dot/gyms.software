# Laravel Backend Audit - gym-software

## 1. Architecture Summary

Multi-tenant SaaS gym-management platform (Laravel 12, PHP 8.2, single-db tenancy with optional multi-db mode, config/tenancy.php). Domains:

- Tenancy & infrastructure: gyms, server nodes, cluster sync (multi-node master/slave), Cloudflare tunnels/SaaS, tenant migrations (Gym, ServerNode, TenantMigrationService 2,863 lines, Internal/ClusterController)
- Access & kiosk: check-ins (PIN / fingerprint / QR / RFID), kiosk pairing, turnstiles, webcam captures (KioskController 8,740 lines, BiometricService)
- Membership & billing: plans, memberships, passes, Stripe (Connect + Terminal), GoCardless, package add-ons, SMS credits (~25 Stripe/GoCardless services)
- POS: registers, sessions, products, orders, offline sync (Pos controllers/services, Offline*)
- Communication ("Reach"): email/SMS campaigns, automations, conversations, templates, Mailcow/Mailcast provisioning (~25 Reach models)
- Member/staff portals, admin panel, tenant websites, support tickets, feedback, reporting (~20 report/payload builder services)

## 2. Scale

| Item | Count |
|---|---|
| PHP files in app/ | 745 (~107k lines controllers, ~101k lines services) |
| Controllers | 144 |
| Models | 98 |
| Services (top level) | 199 |
| Route definitions (Route:: lines) | web 1,097 / api 62 / internal 61 / auth 52 / browser-api 49 |
| Middleware | 32 |
| Policies | 10 (for 98 models) |
| FormRequest classes | 18 (used by only 12 controllers) |
| Migrations / Seeders / Factories | 165 / 5 / 16 |
| Jobs / Listeners / Events / Notifications | 13 / 18 / 11 / 35 |
| Tests | 496 (414 Feature, 82 Unit, 0 Integration) |
| DB::raw/whereRaw usages | 386 across 95 files |
| try/catch blocks | ~1,061; 159 files use Log:: |
| TODO/FIXME/HACK | ~11 in source |

## 3. Findings

### Architecture
- **God controllers**: `KioskController.php` 8,740 lines / 55 public methods; `Admin/AdminGymController.php` 6,621; `SettingsController.php` 6,043 / 55 methods; `Internal/ClusterController.php` 6,006 / 55 methods; `Admin/AdminBillingController.php` 4,719; `Auth/AuthenticatedSessionController.php` 1,982.
- **God models with I/O in model events**: `app/Models/Gym.php` (1,422 lines) imports 5 services and calls `GymDirectorySyncService`, `MailcowProvisioningService`, `TenantProvisioningService` from saved/deleted hooks (lines 133-168) - network I/O inside Eloquent events. `User.php` 1,400 lines.
- **Monolithic routes**: `routes/web.php` 1,907 lines; `routes/console.php` 701 lines mixing ad-hoc artisan commands + scheduling.
- **Validation inconsistency**: only 12 of 144 controllers use FormRequests; the rest inline validate() calls (e.g. 37 inline blocks in ClusterController).
- **Thin authorization layer**: 10 Policies for 98 models; only ~20 controllers call authorize(); most access control is middleware-role-based, few per-resource ownership checks in admin/POS/Reach controllers.
- **Payload service pattern** (~60 classes like `MembersIndexPayload`, 21 raw SQL usages) - fat presenter classes; `MembershipPlansPayload.php` 1,335 lines.

### Security
- **CRITICAL - committed production passwords**: `database/seeders/IronParadiseProductionSeeder.php:195` hashes a hardcoded plaintext owner password, and line 342 hardcodes the member password as a shared literal for all seeded members.
- **Hardcoded admin IP bypass**: `config/security.php` - permanent admin-bypass CIDR 192.248.151.38/32 merged in code, not env-overridable.
- **Tenant scope fails open**: `app/Traits/BelongsToGym.php` applies no scoping when current_gym is absent from the container (queues, console, kiosk flows) - any code path forgetting to set context gets cross-tenant access. 264 withoutGlobalScope / withoutGymScope call sites, incl. HTTP controller `ContactController.php:275`.
- Runtime env reads at runtime (KioskController.php:459, ClusterContext.php:297) break under cached config.
- CSP allows public CDNs as script origins (config/csp.php): cdn.jsdelivr.net and unpkg.com - weakens XSS posture.
- Weak password rules in some endpoints: plain min:8 instead of Password::defaults() in Admin/AdminUserController.php:545,621; Internal/ClusterController.php:1551,1854; Api/MemberApiController.php:81.
- Kiosk auth (RequireKioskSecret.php: 199-316): 1-year token lifetime; link credential hash embedded client-side; validator falls back to stripping the prefix without key validation.
- Global trim exception (bootstrap/app.php): fields named content / content.* skip TrimStrings normalization application-wide.
- Mass assignment: PaymentWebhookReceipt.php sets guarded to empty array (the only such model; all others use fillable). No create-from-request-all patterns found - good.
- Artifacts tracked in the repo: mosquitto.db (MQTT broker DB), kreg-flow.tmp.mjs; dotenv backup/preview copies exist on disk in repo root (excluded by ignore rules, still a leak risk).
- Positives: internal API auth middleware (ValidateInternalApiRequest) uses HMAC with nonce + timestamp replay protection and hash_equals; cluster log-reader guards path traversal; no live API keys found (only test placeholders); CSRF exemptions narrowly scoped; Turnstile, IP-blocking, 2FA, WebAuthn, security-headers middleware present.

### Data layer
- Missing FK constraints: several foreignId columns without constrained() - e.g. 2024_01_01_000007_create_class_bookings_table.php:43; 2025_12_21_210100_add_gym_package_id_to_gyms_and_gym_networks_table.php; 2026_02_09_010100_add_server_node_and_subdomain_to_gyms_table.php:14; 2026_03_03_100100; 2026_03_03_100200; 2026_03_06_060000.
- Commented-out migration code: 2024_12_05_000001_add_attempt_tracking_to_check_ins.php:40.
- Raw SQL sprawl: 386 DB::raw / whereRaw across 95 files; heaviest: PosOperationsController (34), MembersIndexPayload (21), ReportingService (18), MembershipReportPayload and RevenueReportPayload (17 each), AdminSystemReportsController (16). Identifiers are interpolated into whereRaw strings (MembersIndexPayload.php:359-901) - internally derived so low injection risk, but fragile and opaque to static analysis.
- N+1 risk: only 30 of 144 controllers use eager loading (->with([) - 71 occurrences total; heavy list/payload endpoints build aggregates per row.
- Factories exist for only 16 of 98 models, limiting test data builders.

### Testing
- 496 tests total, but the Integration suite is empty (0 tests) despite composer test:integration existing.
- Coverage skew: many Feature tests assert rendered admin React pages (Admin*ReactPageTest, *ReactSourceTest) rather than domain behavior; 199 top-level services vs only 82 unit tests.
- phpunit.xml: APP_DEBUG=true during tests; the suite runs against MySQL (slow, environment-dependent) instead of SQLite; a hardcoded test APP_KEY is committed.
- tests/deployment/__pycache__ is tracked in the repo.
- The biggest files have thin dedicated coverage (SettingsController, 6,043 lines; TenantMigrationService, 2,863 lines - only indirect coverage).

### Error handling and logging
- ~1,061 try/catch blocks across app/; catch-log-continue is the dominant pattern; JSON error shapes (success/message) are hand-built per controller - no consistent API error contract.
- catch-Throwable blocks with silent fallbacks sit in an auth-critical path (RequireKioskSecret.php:221,256,265).
- No empty catch blocks found (good); Log:: is used in 159 files but there is no correlation-ID or structured-context convention.

### Tech debt and dependencies
- composer.json still identifies the app as the laravel/laravel skeleton; laravel/breeze is in require (should be require-dev); full aws/aws-sdk-php is pulled in (heavy) presumably for S3 only; endroid/qr-code ^4.8 is behind the current major; pragmarx/google2fa-laravel has a low-maintenance upstream. composer audit could not be run in this shell (composer not on PATH) - unverified.
- Framework: laravel/framework v12.64.0 (current major, fine).
- TODOs cluster: unimplemented notifications in app/Jobs/CheckStockLevels.php:96 and app/Jobs/ProcessWaitlistPromotions.php:145 (also referenced from app/Events/LowStockAlert.php:17); a dead commented-out route group for staff check-ins at routes/web.php:1179-1185.
