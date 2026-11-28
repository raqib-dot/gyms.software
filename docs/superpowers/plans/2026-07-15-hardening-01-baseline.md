# Dependency and Test Baseline Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Remove current dependency advisories and repair the known non-DNS baseline test failures before security behavior changes begin.

**Architecture:** Keep the current Laravel 12, React 19, and Vite 7 architecture. Upgrade packages inside compatible major versions, expose stable local test commands, and repair only failures whose intended behavior is already established; DNS failures are intentionally handled in Plan 6.

**Tech Stack:** PHP 8.2+, Laravel 12, PHPUnit 11, MySQL 8, Node.js, React 19, Vite 7, Node test runner, Composer, npm

## Global Constraints

- Keep PHP support at `^8.2` and Laravel on major version 12.
- Keep React on major version 19 and Vite on major version 7.
- Do not add Composer or npm audit ignores.
- `composer audit --locked` must report no advisories.
- `npm audit --audit-level=moderate` must pass for the full locked tree.
- Preserve the kiosk idle model of 60 active seconds plus a 30-second warning.
- Do not skip tests or weaken package-access authorization.

---

## File Structure

- Modify `composer.lock`: resolved PHP dependency versions.
- Modify `package.json`: stable JavaScript test and audit scripts.
- Modify `package-lock.json`: resolved JavaScript dependency versions.
- Modify `resources/js/kiosk/index.tsx`: no-image fingerprint recovery.
- Modify `resources/css/admin-awaiting-approval.css`: constrained table overflow.
- Modify `tests/js/kiosk-pin-reset.test.mjs`: current 90-second idle contract.
- Modify `tests/Unit/ClusterRelaySubjectFallbackTest.php`: current controller dependency list.
- Modify `tests/Feature/AnonymousFeedbackTest.php`: provision the kiosk license used by the fixture.
- Modify `tests/Feature/FeedbackSubmissionTest.php`: provision a current package for the plan-gated web route.
- Modify every exact test file in Appendix A: migrate `@test` to `#[Test]` without changing assertions.

### Task 1: Repair the three JavaScript baseline failures

**Files:**
- Modify: `resources/js/kiosk/index.tsx:2587-2610`
- Modify: `resources/js/kiosk/index.tsx:3299-3325`
- Modify: `resources/css/admin-awaiting-approval.css:436-464`
- Modify: `tests/js/kiosk-pin-reset.test.mjs:21-40`
- Test: `tests/js/admin-awaiting-approval-layout.test.mjs`
- Test: `tests/js/kiosk-fingerprint-capture-indicator.test.mjs`
- Test: `tests/js/kiosk-pin-reset.test.mjs`

**Interfaces:**
- Consumes: `redirectToKioskHome(payload): boolean` and `useIdleCountdown(totalMs, onTimeout, paused, warningMs)` from `resources/js/kiosk/index.tsx`.
- Produces: no-image recovery that returns home silently; approval table scroll containment; a test aligned with `PIN_ENTRY_IDLE_REDIRECT_MS = 90_000`.

- [ ] **Step 1: Run the focused JavaScript tests and record the three failures**

Run:

```powershell
node --test tests/js/admin-awaiting-approval-layout.test.mjs tests/js/kiosk-fingerprint-capture-indicator.test.mjs tests/js/kiosk-pin-reset.test.mjs
```

Expected: FAIL for the approval table width, no-image redirect, and obsolete ten-second PIN assertion.

- [ ] **Step 2: Make no-image fingerprint failures return home without an error sound**

Replace the sign-in no-image branch with:

```tsx
if (isFingerprintSubmit && isFingerprintNoImageCaptureFailure(error)) {
    setFingerprintCapturePhase('idle');
    setActiveMethodOverlay(null);
    setStatus(null);
    redirectToKioskHome(payload);
    return;
}
```

Replace the registration no-image branch with:

```tsx
if (isFingerprintNoImageCaptureFailure(error)) {
    setFingerprintGuide(initialRegistrationFingerprintGuide());
    setStatus(null);
    redirectToKioskHome(payload);
    return;
}
```

- [ ] **Step 3: Restore intentional table overflow containment**

Use these declarations:

```css
.aap-table-scroll {
    max-width: 100%;
    overflow-x: auto;
}

.aap-table-scroll.is-scrollable {
    overflow-x: auto;
}

.aap-table {
    border-collapse: collapse;
    min-width: 1280px;
    table-layout: fixed;
    width: 100%;
}
```

- [ ] **Step 4: Update the stale PIN idle test without changing production timing**

Replace the obsolete test with:

```js
test('PIN entry uses the shared sixty-second active period and thirty-second warning before returning home', () => {
  assert.match(source, /const KIOSK_IDLE_ACTIVE_MS\s*=\s*60_000;/);
  assert.match(source, /const KIOSK_IDLE_WARNING_MS\s*=\s*30_000;/);
  assert.match(source, /const PIN_ENTRY_IDLE_REDIRECT_MS = KIOSK_IDLE_ACTIVE_MS \+ KIOSK_IDLE_WARNING_MS;/);

  const overlayStart = source.indexOf('const PinEntryOverlay = ({');
  const overlaySource = source.slice(overlayStart, source.indexOf('const QrEntryOverlay', overlayStart));
  assert.notEqual(overlayStart, -1);
  assert.match(overlaySource, /useIdleCountdown\(\s*PIN_ENTRY_IDLE_REDIRECT_MS,/);
  assert.match(overlaySource, /KIOSK_IDLE_WARNING_MS/);
  assert.match(overlaySource, /onPointerDown=\{noteActivity\}/);
  assert.match(overlaySource, /onKeyDown=\{noteActivity\}/);

  const usageStart = source.indexOf("activeMethodOverlay === 'pin'");
  const usageSource = source.slice(usageStart, source.indexOf("activeMethodOverlay === 'qr_code'", usageStart));
  assert.match(usageSource, /closeMethodOverlay\(\);/);
  assert.match(usageSource, /redirectToKioskHome\(payload\);/);
});
```

- [ ] **Step 5: Run all JavaScript tests**

Run:

```powershell
node --test tests/js/*.mjs
```

Expected: `55` tests pass, `0` fail.

- [ ] **Step 6: Commit the JavaScript baseline repairs**

```powershell
git add resources/js/kiosk/index.tsx resources/css/admin-awaiting-approval.css tests/js/kiosk-pin-reset.test.mjs
git commit -m "fix: restore kiosk and approval baseline behavior"
```

### Task 2: Repair stale PHPUnit construction and metadata

**Files:**
- Modify: `tests/Unit/ClusterRelaySubjectFallbackTest.php:5-85`
- Modify: every file returned by `rg -l '/\*\* @test \*/' tests`
- Test: `tests/Unit/ClusterRelaySubjectFallbackTest.php`

**Interfaces:**
- Consumes: `ClusterMailRelayController::__construct(MailManager, MailHistoryService, InlineEmailImageService, EmailRecipientComplianceService)`.
- Produces: PHPUnit 11 attribute metadata with no doc-comment deprecations.

- [ ] **Step 1: Confirm the stale constructor failures**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/ClusterRelaySubjectFallbackTest.php --no-coverage
```

Expected: two `ArgumentCountError` errors reporting that the fourth constructor argument is missing.

- [ ] **Step 2: Supply the current compliance dependency in both tests**

Add the import:

```php
use App\Services\EmailRecipientComplianceService;
```

Construct the controller in both tests as:

```php
$controller = new ClusterMailRelayController(
    $this->createMock(MailManager::class),
    $this->createMock(MailHistoryService::class),
    $this->createMock(InlineEmailImageService::class),
    $this->createMock(EmailRecipientComplianceService::class),
);
```

- [ ] **Step 3: Run the focused constructor test**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/ClusterRelaySubjectFallbackTest.php --no-coverage
```

Expected: `4` tests pass.

- [ ] **Step 4: Convert every PHPUnit doc-comment test marker mechanically**

For each file returned by the command below, replace every exact `/** @test */` marker with `#[Test]` and add `use PHPUnit\Framework\Attributes\Test;` after the namespace imports if the import is absent:

```powershell
rg -l '/\*\* @test \*/' tests
```

The resulting method form must be:

```php
#[Test]
public function descriptive_test_name(): void
{
    // Existing test body remains byte-for-byte equivalent.
}
```

- [ ] **Step 5: Verify the deprecation count is zero apart from the DNS failures reserved for Plan 6**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit --testsuite=Unit --no-coverage
```

Expected: only the two `DnsMxInspectorTest` failures remain; output reports `PHPUnit Deprecations: 0`.

- [ ] **Step 6: Commit the PHPUnit baseline repairs**

```powershell
git add tests
git commit -m "test: update PHPUnit baseline fixtures and metadata"
```

### Task 3: Repair feedback fixtures without weakening authorization

**Files:**
- Modify: `tests/Feature/AnonymousFeedbackTest.php:22-38`
- Modify: `tests/Feature/FeedbackSubmissionTest.php:3-176`

**Interfaces:**
- Consumes: `Gym::allowsKioskLinkType()` and `EnsureGymHasCurrentPlan`.
- Produces: fixtures that satisfy the same package/license checks as production.

- [ ] **Step 1: Reproduce the fixture failures**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/AnonymousFeedbackTest.php tests/Feature/FeedbackSubmissionTest.php --no-coverage
```

Expected: eight kiosk submissions fail with `403`, and the resolve route lacks the expected success message because its gym has no current package.

- [ ] **Step 2: Give the feedback kiosk fixture one non-POS kiosk license**

In `AnonymousFeedbackTest::makeKioskAuth()`, replace the empty limits with:

```php
'limits' => [
    'kiosk_licenses' => 1,
],
```

Do not bypass `RequireKioskSecret` or `Gym::allowsKioskLinkType()`.

- [ ] **Step 3: Give the resolve-route fixture a current package**

Add `use App\Models\GymPackage;` and `use Illuminate\Support\Str;` to `FeedbackSubmissionTest`. Immediately after creating the gym in `user_can_mark_feedback_as_resolved()`, create and attach this package:

```php
$package = GymPackage::query()->create([
    'code' => 'pkg-feedback-resolve-'.strtolower(Str::random(8)),
    'name' => 'Feedback Resolve Package',
    'description' => 'Feedback Resolve Package',
    'display_order' => 0,
    'is_active' => true,
    'is_public' => false,
    'currency' => 'GBP',
    'price' => 0,
    'billing_period' => 'monthly',
    'features' => [],
    'limits' => [],
]);
$gym->update([
    'gym_package_id' => $package->id,
    'subscription_status' => 'active',
    'trial_ends_at' => null,
]);
```

Do not remove `EnsureGymHasCurrentPlan` from the route.

- [ ] **Step 4: Run and commit the fixture repairs**

Run the command from Step 1. Expected: all `16` tests pass and the metadata conversion reports no deprecations.

```powershell
git add tests/Feature/AnonymousFeedbackTest.php tests/Feature/FeedbackSubmissionTest.php
git commit -m "test: align feedback fixtures with entitlements"
```

### Task 4: Upgrade vulnerable PHP and JavaScript packages

**Files:**
- Modify: `composer.lock`
- Modify: `package.json`
- Modify: `package-lock.json`

**Interfaces:**
- Consumes: existing Composer constraints (`laravel/framework:^12.0`) and npm major constraints.
- Produces: Laravel `>=12.61.1`, Guzzle `>=7.12.1`, PSR-7 `>=2.12.1`, JMESPath `>=2.9.1`, affected Symfony components `>=7.4.13`, Axios `>=1.15.3`, and Vite `>=7.3.4` within the existing majors.

- [ ] **Step 1: Capture the failing audits**

Run:

```powershell
composer audit --locked
npm audit --audit-level=moderate
```

Expected: Composer reports the currently locked advisories; npm reports `10` vulnerabilities.

- [ ] **Step 2: Update the affected Composer dependency graph**

Run:

```powershell
composer update laravel/framework guzzlehttp/guzzle guzzlehttp/psr7 mtdowling/jmespath.php symfony/http-foundation symfony/http-kernel symfony/mailer symfony/mime symfony/polyfill-intl-idn symfony/routing symfony/yaml --with-all-dependencies
```

Expected: the lockfile resolves at or above every minimum listed in this task without moving Laravel to major version 13.

- [ ] **Step 3: Update the affected npm dependency graph**

Run:

```powershell
npm audit fix
npm install
```

Expected: direct packages remain on their current major versions; transitive fixes update `package-lock.json`.

- [ ] **Step 4: Add stable npm verification scripts**

Merge these keys into `package.json`:

```json
{
  "scripts": {
    "audit": "npm audit --audit-level=moderate",
    "build": "vite build",
    "dev": "vite",
    "test": "node --test tests/js/*.mjs",
    "test:ci": "npm run test && npm run build"
  }
}
```

- [ ] **Step 5: Verify audits, tests, and build**

Run:

```powershell
composer audit --locked
npm run audit
npm run test
npm run build
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/ClusterRelaySubjectFallbackTest.php --no-coverage
```

Expected: both audits pass, all JavaScript tests pass, Vite builds successfully, and the focused PHP test passes.

- [ ] **Step 6: Commit dependency remediation**

```powershell
git add composer.lock package.json package-lock.json
git commit -m "build: update vulnerable dependencies"
```

## Plan Completion Check

Run:

```powershell
git status --short
composer audit --locked
npm run audit
npm run test
npm run build
```

Expected: clean status, clean audits, `55` passing JavaScript tests, and a successful production build. The two DNS unit failures remain explicitly assigned to Plan 6.

## Appendix A: Exact PHPUnit metadata migration set

Replace every exact `/** @test */` marker in these files with `#[Test]` and add the PHPUnit attribute import:

- `tests/Feature/ActiveMembershipExtensionViaPosTest.php`
- `tests/Feature/AdminGymDeletePurgesTenantDataTest.php`
- `tests/Feature/AdminGymServerAssignmentAwaitingApprovalTest.php`
- `tests/Feature/AdminGymsIndexShowsSoftDeletedGymsTest.php`
- `tests/Feature/AdminGymTenantMigrationFromAdminNodeTest.php`
- `tests/Feature/AdminLoginAttemptsInterfaceTest.php`
- `tests/Feature/AdminNodeLoginRestrictionTest.php`
- `tests/Feature/AdminSettingsPurgeSoftDeletesTest.php`
- `tests/Feature/AdminUserRemoteSyncQueueTest.php`
- `tests/Feature/AnonymousFeedbackTest.php`
- `tests/Feature/BillingJobsTest.php`
- `tests/Feature/BillingPackageAddonsTest.php`
- `tests/Feature/BillingPackageCatalogIntegrationTest.php`
- `tests/Feature/ClassBookingBasicTest.php`
- `tests/Feature/ClassBookingWaitlistTest.php`
- `tests/Feature/ClassScheduleManagementTest.php`
- `tests/Feature/ClientUserObserverQueuesDirectorySyncTest.php`
- `tests/Feature/CloudflareSaasServiceSettingsTest.php`
- `tests/Feature/ClusterMoveGymCommandTest.php`
- `tests/Feature/ClusterPromoteAdminCommandTest.php`
- `tests/Feature/ClusterRegistryBackupRestoreCommandTest.php`
- `tests/Feature/ClusterRuntimeContextTest.php`
- `tests/Feature/ClusterVerifyCredentialsTest.php`
- `tests/Feature/DashboardUpdatesTest.php`
- `tests/Feature/DashboardWebSocketTest.php`
- `tests/Feature/DuplicateMemberCheckInTest.php`
- `tests/Feature/ExportSingleDbPackageDependenciesTest.php`
- `tests/Feature/FeedbackSubmissionTest.php`
- `tests/Feature/GymLogoFallbackTest.php`
- `tests/Feature/GymOwnerPackageSwitchTest.php`
- `tests/Feature/InternalIpRuleSyncTest.php`
- `tests/Feature/KioskCheckInRenewalPaymentFlowTest.php`
- `tests/Feature/KioskClassBookingTest.php`
- `tests/Feature/KioskMemberRegistrationPhotoPersistenceTest.php`
- `tests/Feature/KioskMemberRegistrationPinResponseTest.php`
- `tests/Feature/KioskOverdueCheckInPayloadTest.php`
- `tests/Feature/KioskPaidPlanRegistrationRequiresPaymentTokenTest.php`
- `tests/Feature/KioskPayAtReceptionRecallFlowTest.php`
- `tests/Feature/KioskRegistrationPaymentMethodControlsTest.php`
- `tests/Feature/MemberAgeDisplayTest.php`
- `tests/Feature/MemberAwaitingReceptionPaymentStatusTest.php`
- `tests/Feature/MemberCsvImportDateFormatTest.php`
- `tests/Feature/MemberFingerprintDeletionTest.php`
- `tests/Feature/MemberPhotoPathIsolationTest.php`
- `tests/Feature/MemberPinGenerationTest.php`
- `tests/Feature/MembershipBillingDateTest.php`
- `tests/Feature/MembershipCreationTest.php`
- `tests/Feature/MembershipManagementTest.php`
- `tests/Feature/MembershipRenewalViaPosTest.php`
- `tests/Feature/MembersIndexShowsPhotoTest.php`
- `tests/Feature/MinimumAgeForMembershipTest.php`
- `tests/Feature/ReachAccessControlTest.php`
- `tests/Feature/ReachAutomationWelcomeDispatchTest.php`
- `tests/Feature/ReportsAttendanceTest.php`
- `tests/Feature/ReportsClassesTest.php`
- `tests/Feature/ReportsMembershipsTest.php`
- `tests/Feature/RequireClusterRoleMiddlewareTest.php`
- `tests/Feature/RootLandingByNodeRoleTest.php`
- `tests/Feature/SettingsGymLogoUploadTest.php`
- `tests/Feature/SettingsStaffInviteTest.php`
- `tests/Feature/SidebarNavigationVisibilityTest.php`
- `tests/Feature/SignInBasicTest.php`
- `tests/Feature/SignInWebAuthnTest.php`
- `tests/Feature/SoftwareAdminLoginTest.php`
- `tests/Feature/SubscriptionCancellationFlowTest.php`
- `tests/Feature/SupportTicketFeatureTest.php`
- `tests/Feature/TenantMediaSupportAttachmentMigrationTest.php`
- `tests/Feature/TrainerClassSchedulingTest.php`
- `tests/Feature/TrialPlanFlowTest.php`
- `tests/Feature/UserRegionalServerUrlTest.php`
- `tests/Unit/BiometricServiceTest.php`
- `tests/Unit/CheckInFailureReasonDisplayTest.php`
- `tests/Unit/CheckInServiceFingerprintServiceOfflineTest.php`
- `tests/Unit/GymTenantDatabaseTest.php`
- `tests/Unit/MembershipOverdueTest.php`
- `tests/Unit/MembershipRenewalTest.php`
- `tests/Unit/MembershipVisitLimitTest.php`
- `tests/Unit/UserFullNameAttributeTest.php`
- `tests/Unit/UserPhotoUrlAttributeTest.php`
