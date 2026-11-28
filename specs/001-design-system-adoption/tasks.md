# Tasks: Production Design System Adoption

**Input**: Design documents from `specs/001-design-system-adoption/`, `docs/plans/2026-05-21-design-system-mockup-parity-design.md`, `docs/plans/2026-05-21-design-system-mockup-parity.md`, and `docs/plans/2026-05-21-complete-ui-mockup-task-list.md`
**Prerequisites**: `spec.md`, `plan.md`, non-public static design-system reference under `resources/design-system/`

**Tests**: Include view checks, Vite build, and browser smoke checks because this adoption spans Blade, React, and kiosk UI.

**Organization**: Tasks are grouped by user story so each surface can be implemented and verified independently.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel because it touches different files or only reads references.
- **[Story]**: User story mapping from `spec.md`.
- Every implementation task lists exact production paths.

## Phase 1: Setup And Card Audit

**Purpose**: Lock the static kit as the source of truth and create the card parity checklist before touching production views.

- [x] T001 Confirm `resources/design-system/index.html` and all `resources/design-system/ui_kits/*` references are present.
- [x] T002 [P] Audit marketing card patterns from `resources/design-system/ui_kits/marketing/*.html`, `*.jsx`, `resources/design-system/scraps/home-*.jpg`, `resources/design-system/scraps/feat*.jpg`, and `resources/design-system/assets/screenshots/*`.
- [x] T003 [P] Audit dashboard card patterns from `resources/design-system/ui_kits/dashboard/*.html`, `*.jsx`, `resources/design-system/scraps/dash-new.jpg`, `resources/design-system/scraps/mon-1.jpg`, and `resources/design-system/assets/screenshots/dashboard-*.png`.
- [x] T004 [P] Audit kiosk card patterns from `resources/design-system/ui_kits/kiosk/*.html`, `*.jsx`, `kiosk.css`, `resources/design-system/scraps/*kiosk*.jpg`, and `resources/design-system/assets/screenshots/kiosk-*`.
- [x] T005 [P] Audit auth card patterns from `resources/design-system/ui_kits/auth/*.html`, `auth.css`, `resources/design-system/scraps/admin-login.jpg`, and `resources/design-system/scraps/gym-login.jpg`.
- [x] T006 Complete the card parity checklist in `specs/001-design-system-adoption/card-parity-checklist.md`, covering radius, borders, shadows, typography, icons, internal spacing, hover/active/focus, light/dark, responsive behavior, reference image path, production screenshot path, viewport, and status.
- [x] T007 Map each production card in `resources/views/welcome.blade.php`, `resources/views/marketing/*.blade.php`, `resources/js/dashboard-modern.jsx`, `resources/js/monitoring-station.jsx`, `resources/js/kiosk/index.tsx`, and `resources/views/auth/*.blade.php` to a static reference card family or an approved production variant.
- [x] T007A Identify every static card or feature that production currently lacks and mark it as "New code required" in `specs/001-design-system-adoption/card-parity-checklist.md`.
- [x] T007B Create `screenshots/design-parity/` if it does not exist and reserve screenshot names for every surface before implementation starts.

**Checkpoint**: Every production card has a target static pattern or a documented variant before implementation begins.

## Phase 2: Shared Token And Card Foundation

**Purpose**: Add the reusable styling layer needed by all stories.

- [x] T008 Add production CSS custom properties derived from `resources/design-system/colors_and_type.css` to `resources/css/app.css`.
- [x] T009 Add shared marketing card classes in `resources/views/marketing/partials/page-styles.blade.php` or `resources/css/app.css`, choosing the location that reduces duplication most.
- [x] T010 Add shared dashboard card classes in `resources/css/app.css` for metric cards, app panels, table rows, status pills, and action cards.
- [x] T011 Add shared kiosk card classes in `resources/css/app.css` for touch tiles, PIN cards, biometric cards, registration panels, success cards, and assistance cards.
- [x] T012 Add shared auth card classes in `resources/css/app.css` for login panels, inputs, validation states, and action blocks.
- [x] T013 Add local React card primitives only where useful in `resources/js/dashboard-modern.jsx`, `resources/js/monitoring-station.jsx`, or `resources/js/kiosk/index.tsx`; do not import static demo components from `resources/design-system/`.
- [x] T014 Run `npm run build` and fix any CSS/Vite errors before user-story work.

**Checkpoint**: Shared tokens and card primitives build cleanly.

## Phase 3: User Story 1 - Marketing Pages Match The Static Brand System (P1)

**Goal**: Public marketing pages match the static marketing card system and include missing feature cards.

**Independent Test**: Open homepage and marketing subpages side by side with `resources/design-system/ui_kits/marketing/*.html`.

### Implementation

- [x] T015 [US1] Update `resources/views/welcome.blade.php` platform section to match `PlatformCards.jsx`.
- [x] T016 [US1] Add or align the Owner Dashboard card in `resources/views/welcome.blade.php`.
- [x] T017 [US1] Add or align the Member CRM & Leads card in `resources/views/welcome.blade.php` with New Members, Renewals Due, Enquiries, and Total Members.
- [x] T018 [US1] Add or align the Kiosk & Access Control card in `resources/views/welcome.blade.php`.
- [x] T019 [US1] Add or align the Billing & Direct Debit card in `resources/views/welcome.blade.php`.
- [x] T020 [US1] Add or align the Classes & Scheduling card in `resources/views/welcome.blade.php`.
- [x] T021 [US1] Add or align the Marketing & Retention card in `resources/views/welcome.blade.php`.
- [x] T022 [US1] Update the homepage touchpoints section in `resources/views/welcome.blade.php` to match `TouchpointsSection.jsx`, including image card, overlay metric card, and four feature rows.
- [x] T023 [US1] Update the homepage outcomes strip in `resources/views/welcome.blade.php` to match `OutcomesStrip.jsx`.
- [x] T024 [US1] Update the homepage final CTA in `resources/views/welcome.blade.php` to match `FinalCTA.jsx`.
- [x] T025 [US1] Capture homepage screenshots at desktop, light, tablet, and mobile widths under `screenshots/design-parity/`.
- [x] T026 [US1] Update `resources/views/marketing/features.blade.php` cards to match `features.html`.
- [x] T027 [US1] Update `resources/views/marketing/solutions.blade.php` cards to match `solutions.html`.
- [x] T028 [US1] Update `resources/views/marketing/customers.blade.php` cards to match `customers.html`.
- [x] T029 [US1] Update `resources/views/marketing/resources.blade.php` cards to match `resources.html`.
- [x] T030 [US1] Update `resources/views/marketing/infrastructure-page.blade.php` cards using the closest matching marketing static card family.
- [x] T031 [US1] Update `resources/views/marketing/partials/navigation.blade.php` to keep the refined premium header while matching the static nav spacing and control treatment.

### Verification

- [x] T032 [US1] Run `php tools\check_views.php`.
- [x] T033 [US1] Run `php artisan view:clear`.
- [x] T034 [US1] Run `npm run build`.
- [x] T035 [US1] Browser-check `/`, `/features`, `/solutions`, `/customers`, and `/resources` at desktop, tablet, and mobile widths.
- [x] T036 [US1] Confirm no generic production marketing card remains where a static reference card exists.
- [x] T037 [US1] Update `specs/001-design-system-adoption/card-parity-checklist.md` with reference path, production screenshot path, viewport, and status for each marketing row.

**Checkpoint**: Marketing pages can ship independently.

## Phase 4: User Story 2 - Owner Dashboard Uses The Dashboard Card System (P2)

**Goal**: Owner dashboard cards and app shell match the static dashboard kit while preserving live data.

**Independent Test**: Open dashboard pages and compare to `resources/design-system/ui_kits/dashboard/index.html` and dashboard page references.

### Implementation

- [x] T038 [US2] Update `resources/views/layouts/app.blade.php` shell surfaces to align with `dashboard.css`.
- [x] T039 [US2] Update `resources/views/layouts/partials/sidebar.blade.php` to match the static sidebar card/navigation style.
- [x] T040 [US2] Update `resources/views/layouts/partials/header.blade.php` to match the static topbar style.
- [x] T041 [US2] Update `resources/js/dashboard-modern.jsx` metric cards to match `MetricCards.jsx`.
- [x] T042 [US2] Update `resources/js/dashboard-modern.jsx` revenue card to match `RevenueChart.jsx`.
- [x] T043 [US2] Update `resources/js/dashboard-modern.jsx` activity card to match `ActivityFeed.jsx`.
- [x] T044 [US2] Update `resources/js/dashboard-modern.jsx` class card to match `UpcomingClasses.jsx`.
- [x] T045 [US2] Update `resources/js/dashboard-modern.jsx` payment card to match `RecentPayments.jsx`.
- [x] T046 [US2] Update `resources/js/dashboard-modern.jsx` member table/list cards to match `MemberTable.jsx`.
- [x] T047 [US2] Add missing quick action or action list cards from `ActionList.jsx` and `QuickActions.jsx` where useful in `resources/js/dashboard-modern.jsx`.
- [x] T048 [US2] Update `resources/js/monitoring-station.jsx` status and event cards to match `MonitoringStation.jsx`.
- [x] T049 [US2] Add loading, empty, and error card variants in dashboard React files using the same dashboard card shell.
- [x] T050 [US2] Capture dashboard and monitoring screenshots at desktop and tablet widths under `screenshots/design-parity/`.

### Verification

- [x] T051 [US2] Run `npm run build`.
- [x] T052 [US2] Browser-check owner dashboard home and monitoring station at desktop and tablet widths.
- [x] T053 [US2] Confirm dashboard cards still use live data and existing actions.
- [x] T054 [US2] Update `specs/001-design-system-adoption/card-parity-checklist.md` with reference path, production screenshot path, viewport, and status for each dashboard row.

**Checkpoint**: Dashboard surfaces can ship independently.

## Phase 5: User Story 3 - Kiosk Cards Stay Touch-First And Match Static Kiosk Screens (P3)

**Goal**: Kiosk screens match the static kiosk card system while preserving hardware and touch behavior.

**Independent Test**: Open kiosk flows at Android tablet dimensions and compare to `resources/design-system/ui_kits/kiosk/index.html`.

### Implementation

- [x] T055 [US3] Update `resources/views/layouts/kiosk.blade.php` shared kiosk shell to align with `kiosk.css`.
- [x] T056 [US3] Update `resources/views/kiosk/partials/react-shell.blade.php` only if the shell blocks the static card layout.
- [x] T057 [US3] Update sign-in method cards in `resources/js/kiosk/index.tsx` to match `SignInGrid.jsx`.
- [x] T058 [US3] Update PIN entry card and keypad in `resources/js/kiosk/index.tsx` to match `PinPad.jsx` while preserving pointer handlers and keyboard support.
- [x] T059 [US3] Update fingerprint prompt cards in `resources/js/kiosk/index.tsx` to match `FingerprintPrompt.jsx` while preserving scanner behavior.
- [x] T060 [US3] Update registration Step 1 cards in `resources/js/kiosk/index.tsx` to match `Registration.jsx`.
- [x] T061 [US3] Update registration Step 2 Address cards in `resources/js/kiosk/index.tsx`, ensuring no member photo or fingerprint scan appears on this step.
- [x] T062 [US3] Update renewal required, plans, and pay-at-reception cards in `resources/js/kiosk/index.tsx` using the closest static kiosk card family.
- [x] T063 [US3] Update sign-in success card in `resources/js/kiosk/index.tsx` to match `WelcomeBack.jsx`.
- [x] T064 [US3] Add missing security, staff assistance, and guidance cards where they support the existing kiosk flow.
- [x] T065 [US3] Capture kiosk screenshots for homepage, PIN, fingerprint, registration Step 1, registration Step 2 Address, renewal/plans, and success screens under `screenshots/design-parity/`.

### Verification

- [x] T066 [US3] Run `npm run build`.
- [x] T067 [US3] Run `vendor\bin\phpunit --configuration phpunit.xml tests\Feature\KioskReactMemberRegistrationMockupTest.php --do-not-fail-on-warning --do-not-fail-on-phpunit-warning --do-not-fail-on-deprecation --do-not-fail-on-phpunit-deprecation --no-coverage`.
- [x] T068 [US3] Browser-check kiosk homepage, PIN entry, fingerprint prompt, registration Step 1, registration Step 2 Address, renewal required, and sign-in success at tablet width.
- [x] T069 [US3] Confirm kiosk buttons remain at least 72px for keypad/sign-in controls and at least 56px for registration actions.
- [x] T070 [US3] Confirm no overlay or z-index layer blocks touch input.
- [x] T071 [US3] Confirm no Android kiosk app changed/requested, so no wireless rebuild/install is needed.
- [x] T072 [US3] Update `specs/001-design-system-adoption/card-parity-checklist.md` with reference path, production screenshot path, viewport, and status for each kiosk row.

**Checkpoint**: Kiosk surfaces can ship independently.

## Phase 6: User Story 4 - Auth Screens Match The Static Auth Cards (P4)

**Goal**: Auth screens match the static auth references while preserving login and validation behavior.

**Independent Test**: Open admin and gym login screens and compare to `resources/design-system/ui_kits/auth/*.html`.

### Implementation

- [x] T073 [US4] Confirm `resources/views/layouts/public.blade.php` is not an auth dependency and keep auth shell/background work scoped to `resources/views/auth/*.blade.php` and `resources/css/app.css`.
- [x] T074 [US4] Update `resources/views/auth/*.blade.php` login card shells to match `admin-login.html` and `gym-login.html`.
- [x] T075 [US4] Update auth input wrappers, labels, helper text, validation errors, and primary action blocks using the static auth card family.
- [x] T076 [US4] Confirm CSRF, redirects, password reset links, and validation messages still render correctly.
- [x] T077 [US4] Capture admin login and gym login screenshots at desktop and mobile widths under `screenshots/design-parity/`.

### Verification

- [x] T078 [US4] Run `php tools\check_views.php`.
- [x] T079 [US4] Run `php artisan view:clear`.
- [x] T080 [US4] Browser-check admin login and gym login at desktop and mobile widths.
- [x] T081 [US4] Update `specs/001-design-system-adoption/card-parity-checklist.md` with reference path, production screenshot path, viewport, and status for each auth row.

**Checkpoint**: Auth surfaces can ship independently.

## Phase 7: Final Visual And Build Verification

**Purpose**: Verify the complete adoption and protect against regressions.

- [x] T082 Run `php tools\check_views.php`.
- [x] T083 Run `php artisan view:clear`.
- [x] T084 Run `npm run build`.
- [x] T085 Verify `/design-system/` is not publicly served, then smoke the local file references under `resources/design-system/` for Marketing UI kit, Dashboard UI kit, Kiosk UI kit, Auth screens, Component previews, scraps, and screenshot references.
- [x] T086 Browser smoke production marketing pages, owner dashboard, monitoring station, kiosk flows, and auth screens.
- [x] T087 Complete `specs/001-design-system-adoption/card-parity-checklist.md` with pass/fail notes, reference paths, screenshot paths, viewport, and variant notes for each production surface.
- [x] T088 Run `git diff --check`.
- [x] T089 Review `git status --short` and confirm the staged/changed files are limited to the intended design-system adoption scope.

## Phase 8: Complete UI Mockup Coverage Addendum

**Purpose**: Ensure the full mockup set is covered, not only the first-pass marketing/dashboard/kiosk/auth surfaces.

- [x] T090 Compare all 156 private references listed in `docs/plans/2026-05-21-complete-ui-mockup-task-list.md` against production targets.
- [x] T091 [P] Add foundation preview coverage for colors, type, spacing, buttons, badges, inputs, nav links, glass cards, app cards, table rows, metric cards, and kiosk tiles.
- [x] T092 [P] Add marketing coverage for Hero, IntegrationStrip, Footer, pricing, language variants, and all scrap-image references.
- [x] T093 [P] Add dashboard page coverage for members, classes, schedule, payments, plans, orders, hardware, campaigns, conversations, SMS, templates, staff, trainers, reports, and monitoring.
- [x] T094 [P] Add kiosk coverage for header, feedback, POS terminal, receipt, and screenshot-only references.
- [x] T095 [P] Add auth coverage for forgot/reset password, verify email, staff invitation, approval waiting, two-factor challenge, two-factor setup, and recovery codes.
- [x] T096 Update `specs/001-design-system-adoption/card-parity-checklist.md` so every reference file is mapped, marked reference-only, or marked blocked with a reason.
- [x] T097 Create screenshot evidence rows for every production page listed in the complete task list.
- [x] T098 Run final full verification after addendum work: `php tools\check_views.php`, `php artisan view:clear`, `npm run build`, and `git diff --check`.
- [x] T099 Complete Phase H in `docs/plans/2026-05-21-complete-ui-mockup-task-list.md` so root public pages, legal, sitemap, tenant websites, app shell, dashboard, members, memberships, classes, payments, reports, reach, settings, admin, add-ons, kiosk, auth, member portal, support, profile, onboarding, help centre, emails, layouts, components, icons, and partials are each explicitly planned.
- [x] T100 Confirm the Production UI Inventory table covers all 326 current Blade files and all 37 current JavaScript/TypeScript UI or support files.
- [x] T101 Confirm the Complete Production Page Coverage Matrix has no unplanned top-level directory from `resources/views` and no unplanned production React/support entrypoint from `resources/js`.

## Phase 9: 2FA Recovery Evidence Blocker Closure

**Purpose**: Remove the final documented browser-evidence blocker for the 2FA recovery-code route.

- [x] T102 Add regression coverage proving `users.two_factor_secret` can store current Laravel encrypted secret payloads.
- [x] T103 Add a forward migration widening `users.two_factor_secret` from `VARCHAR(100)` to `TEXT`.
- [x] T104 Capture `screenshots/design-parity/auth-two-factor-recovery-codes-desktop.png` from the authenticated recovery-code route.
- [x] T105 Update `specs/001-design-system-adoption/card-parity-checklist.md` and `docs/plans/2026-05-21-complete-ui-mockup-task-list.md` so the 2FA recovery-code row is no longer marked blocked.

## Dependencies & Execution Order

### Phase Dependencies

- **Phase 1**: Starts immediately and blocks implementation.
- **Phase 2**: Depends on Phase 1 because tokens/classes should be based on audited card families.
- **US1 Marketing**: Depends on Phase 2.
- **US2 Dashboard**: Depends on Phase 2 and can run in parallel with US1 if different files are owned.
- **US3 Kiosk**: Depends on Phase 2 and should be handled carefully because kiosk behavior is high-risk.
- **US4 Auth**: Depends on Phase 2 and can run in parallel with US1/US2.
- **Final Verification**: Depends on all adopted stories.
- **Phase 8 Addendum**: Runs after or alongside the user-story phases to catch every extra page/mockup found during full comparison.

### Parallel Opportunities

- T002-T005 can run in parallel.
- US1 subpage tasks T026-T030 can run in parallel if separate developers own separate Blade files.
- US2 React tasks can run in parallel with US1 Blade tasks.
- US4 auth tasks can run in parallel with marketing/dashboard work.
- Phase 8 addendum audits T091-T095 can run in parallel because they touch different surface families.
- Kiosk tasks should usually be sequential in one ownership path because many flows share `resources/js/kiosk/index.tsx`.

## Implementation Strategy

### MVP First

1. Complete Phase 1 and Phase 2.
2. Complete US1 homepage cards first: T015-T025.
3. Verify homepage at desktop, tablet, and mobile.
4. Continue subpages only after the homepage card system is stable.

### Incremental Delivery

1. Marketing homepage and subpages.
2. Dashboard shell and cards.
3. Kiosk cards and Android tablet visual checks.
4. Auth screens.
5. Full build and browser smoke.

### Commit Strategy

- Commit the static design-system import separately if it has not already been committed.
- Commit shared token/card foundation separately.
- Commit each independently verified user story separately.
- Avoid mixing kiosk behavior changes with marketing card changes in the same commit.
