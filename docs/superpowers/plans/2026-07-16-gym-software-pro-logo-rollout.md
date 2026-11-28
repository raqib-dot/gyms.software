# Gyms Software Pro Logo Rollout Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Roll out the supplied Gyms Software Pro logo variants across every platform-owned logo surface, publish all approved work to `origin/main`, and deploy that revision to production.

**Architecture:** Keep the three immutable PNGs in `public/images` and point each existing platform logo consumer at the context-appropriate asset. Preserve tenant-uploaded logos, use direct public asset paths for web/email/PDF/SEO consumers, and deploy through the repository's RunCloud script after a fast-forward production pull.

**Tech Stack:** Laravel 12, Blade, PHP 8.2+, React/TypeScript kiosk client, Git, GitHub, SSH, RunCloud deployment shell script.

## Global Constraints

- Do not run automated tests or validation suites.
- Do not alter tenant-uploaded gym logos or customer media.
- Do not alter the bytes of the three supplied PNG assets.
- Do not store or print SSH credentials.
- Work directly on `main` as explicitly requested.
- Stage only the approved seed, login-fixture, branding, plan, and asset files.

---

### Task 1: Replace platform logo references with the supplied logo family

**Files:**
- Add: `public/images/gymsoftwarepro.png`
- Add: `public/images/gymsoftwarepro-white.png`
- Add: `public/images/gymsoftwarepro-black.png`
- Modify: `app/Http/Controllers/Admin/AdminGymController.php`
- Modify: `app/Http/Controllers/Admin/AdminReachCampaignController.php`
- Modify: `app/Http/Controllers/Admin/AdminReachTemplateController.php`
- Modify: `app/Http/Controllers/Auth/RegistrationWizardController.php`
- Modify: `app/Http/Controllers/GymMediaController.php`
- Modify: `app/Http/Controllers/KioskController.php`
- Modify: `app/Http/Controllers/OwnerOnboardingController.php`
- Modify: `app/Services/BillingInvoicePdfService.php`
- Modify: `app/Services/InlineEmailImageService.php`
- Modify: `app/Services/ReachEmailPersonalization.php`
- Modify: `resources/js/kiosk/index.tsx`
- Modify: `resources/views/auth/login.blade.php`
- Modify: `resources/views/auth/register.blade.php`
- Modify: `resources/views/auth/tenant-login.blade.php`
- Modify: `resources/views/components/guest-layout.blade.php`
- Modify: `resources/views/components/seo-meta.blade.php`
- Modify: `resources/views/components/tenant/website/footer.blade.php`
- Modify: `resources/views/emails/gym-owner-registration-otp.blade.php`
- Modify: `resources/views/emails/kiosk-registration-otp.blade.php`
- Modify: `resources/views/kiosk/check-in.blade.php`
- Modify: `resources/views/kiosk/classes.blade.php`
- Modify: `resources/views/kiosk/guest-register.blade.php`
- Modify: `resources/views/kiosk/registration.blade.php`
- Modify: `resources/views/kiosk/secret.blade.php`
- Modify: `resources/views/layouts/partials/footer.blade.php`
- Modify: `resources/views/layouts/partials/sidebar.blade.php`
- Modify: `resources/views/maintenance.blade.php`
- Modify: `resources/views/marketing/infrastructure-page.blade.php`
- Modify: `resources/views/marketing/partials/footer.blade.php`
- Modify: `resources/views/marketing/partials/navigation.blade.php`
- Modify: `resources/views/member-portal/layout.blade.php`
- Modify: `resources/views/settings/gym.blade.php`
- Modify: `resources/views/tenant/holding.blade.php`
- Modify: `resources/views/welcome.blade.php`
- Modify: `tests/Feature/GymLogoFallbackTest.php`
- Modify: `tests/Feature/MailcastIntegrationTest.php`
- Modify: `tests/Feature/OtpEmailLogoTest.php`
- Modify: `tests/Unit/InlineEmailImageServiceTest.php`
- Modify: `tests/Unit/ReachEmailPersonalizationGymLogoTest.php`

**Interfaces:**
- Consumes: public asset paths resolved by Laravel `asset()`, `public_path()`, inline-email embedding, PDF image loading, SEO metadata, and kiosk web rendering.
- Produces: `images/gymsoftwarepro.png`, `images/gymsoftwarepro-white.png`, and `images/gymsoftwarepro-black.png` as the platform branding contract.

- [ ] **Step 1: Replace general fallback paths**

Use `images/gymsoftwarepro.png` for every application-owned reference currently targeting `images/gymsoftware-logo.png` in PHP services/controllers, neutral Blade views, SEO metadata, and kiosk React code. Update exact path assertions in existing tests to match. Do not change any dynamic `$gym->logo_path`, `logo_url`, or tenant media route.

Apply the exact string mapping in PHP, Blade, TypeScript, and assertion strings:

```text
images/gymsoftware-logo.png -> images/gymsoftwarepro.png
```

- [ ] **Step 2: Replace explicit color variants**

Map existing `images/logo-white.png` references to `images/gymsoftwarepro-white.png`, `images/logo-black.png` references to `images/gymsoftwarepro-black.png`, and `images/logo-blue.png` references to `images/gymsoftwarepro.png`.

```text
images/logo-white.png -> images/gymsoftwarepro-white.png
images/logo-black.png -> images/gymsoftwarepro-black.png
images/logo-blue.png  -> images/gymsoftwarepro.png
```

- [ ] **Step 3: Use variants on known fixed backgrounds**

Point dark sidebar/auth/email/kiosk headers at `gymsoftwarepro-white.png`. Point fixed light footers and light document contexts at `gymsoftwarepro-black.png`. Keep `gymsoftwarepro.png` on neutral or theme-adaptive surfaces. Preserve existing dimensions unless the new 1360:223 aspect ratio would be distorted; in that case retain width auto and remove conflicting fixed height/width pairs without changing surrounding layout.

Use the same Laravel asset/public-path forms already present in each file:

```php
asset('images/gymsoftwarepro.png');
asset('images/gymsoftwarepro-white.png');
asset('images/gymsoftwarepro-black.png');

public_path('images/gymsoftwarepro.png');
public_path('images/gymsoftwarepro-white.png');
public_path('images/gymsoftwarepro-black.png');
```

- [ ] **Step 4: Perform static reference inspection**

Run only static searches and Git checks:

```powershell
rg -n "gymsoftware-logo|images/logo-(white|black|blue)\.png" app resources tests
rg -n "gymsoftwarepro(-white|-black)?\.png" app resources tests
git diff --check
git status --short
```

Expected: no application-owned old platform-logo references remain, all three new variants have consumers, the diff has no whitespace errors, and only approved files are modified or untracked.

### Task 2: Publish the complete approved change set to main

**Files:**
- Include: `database/seeders/DatabaseSeeder.php`
- Include: `tests/Feature/DatabaseSeederTest.php`
- Include: `tests/Feature/SoftwareAdminLoginTest.php`
- Include: `docs/superpowers/plans/2026-07-16-default-software-admin-seed.md`
- Include: `docs/superpowers/plans/2026-07-16-gym-software-pro-logo-rollout.md`
- Include: the three supplied logo assets and all Task 1 reference changes

**Interfaces:**
- Consumes: local `main`, authenticated GitHub remote `origin`.
- Produces: a pushed commit on `origin/main` containing the entire approved scope.

- [ ] **Step 1: Inspect the complete publication scope**

```powershell
git status -sb
git diff --check
git diff --stat
git diff -- database/seeders/DatabaseSeeder.php tests/Feature/DatabaseSeederTest.php tests/Feature/SoftwareAdminLoginTest.php app resources docs/superpowers public/images/gymsoftwarepro.png public/images/gymsoftwarepro-white.png public/images/gymsoftwarepro-black.png
```

Expected: only the approved account seed, login fixture, branding references, documentation, and three PNG assets are in scope.

- [ ] **Step 2: Stage explicit approved paths and commit**

Stage the changed paths explicitly rather than using `git add -A`, review `git diff --cached --name-only`, then commit:

```powershell
git commit -m "feat: roll out Gyms Software Pro branding"
```

- [ ] **Step 3: Push main**

```powershell
git push origin main
```

Expected: the push succeeds and `git rev-parse HEAD` matches `git rev-parse origin/main`.

### Task 3: Fast-forward and deploy production

**Files:**
- Server checkout only; no repository file edits.

**Interfaces:**
- Consumes: the user-provided production SSH endpoint and pushed `origin/main` revision.
- Produces: production checkout and deployed application at the pushed Git SHA.

- [ ] **Step 1: Authenticate without exposing credentials and locate the checkout**

Use an SSH client that accepts the credential through an in-memory API rather than embedding it in a command line. Find Git worktrees below the production user's home and select only the checkout whose `origin` normalizes to `raqib-dot/gym-software`.

- [ ] **Step 2: Confirm deployment safety**

From the discovered checkout, capture `git status --porcelain`, current branch, current `HEAD`, and remote URL. Stop if tracked changes exist, the branch is not `main`, or the remote does not match.

- [ ] **Step 3: Fast-forward and deploy**

Run these server-side commands from the verified application root:

```bash
git fetch origin main
git pull --ff-only origin main
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
npm ci --no-audit --no-fund
npm run build
php artisan migrate --force
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan queue:restart
php artisan db:seed --force
```

Do not run separate tests. These authorized deployment commands install dependencies, build frontend assets, run migrations and the approved seed, clear caches, and restart workers without applying hardcoded ownership changes.

- [ ] **Step 4: Compare revisions**

Read server `git rev-parse HEAD` and compare it with the local pushed SHA. Report the deployment script exit status and whether both revisions match.
