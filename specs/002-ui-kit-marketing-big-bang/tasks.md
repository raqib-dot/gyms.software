# Tasks: UI Kit Marketing Pages Big Bang

**Input**: Design documents from `specs/002-ui-kit-marketing-big-bang/`
**Prerequisites**: `spec.md`, `plan.md`, `research.md`, `contracts/marketing-routes.md`, `quickstart.md`

**Tests**: Required. This change touches public marketing pages, pricing behavior, localization, shared navigation, shared CSS, and visual evidence.

**Organization**: Tasks are grouped by setup plus user story so each story remains independently testable, even though the requested delivery style is one big-bang marketing session.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel because it touches different files or only reads references.
- **[Story]**: User story from `spec.md`: `US1` homepage, `US2` subpages/pricing, `US3` evidence and private-reference safety.
- Every implementation task names exact production paths.

---

## Phase 1: Setup And Reference Inventory

**Purpose**: Confirm scope, preserve user work, and map references before production edits.

- [x] T001 [US3] Run `git status --short` and record dirty files that predate this implementation.
- [x] T002 [P] [US3] Read homepage UI kit references: `resources/design-system/ui_kits/marketing/index.html`, `Hero.jsx`, `OutcomesStrip.jsx`, `PlatformCards.jsx`, `IntegrationStrip.jsx`, `TouchpointsSection.jsx`, `FinalCTA.jsx`, and `marketing.css`.
- [x] T003 [P] [US3] Read subpage UI kit references: `features.html`, `solutions.html`, `customers.html`, `resources.html`, `pages.css`, `mk-chrome.js`, `mk-i18n.js`, and `mk-i18n-pages.js`.
- [x] T004 [P] [US3] Read pricing UI kit reference: `resources/design-system/ui_kits/marketing/pricing.html`.
- [x] T005 [P] [US3] Read production homepage and pricing files: `resources/views/welcome.blade.php` and `resources/views/plans.blade.php`.
- [x] T006 [P] [US3] Read production subpage files: `resources/views/marketing/features.blade.php`, `solutions.blade.php`, `customers.blade.php`, `resources.blade.php`, and `infrastructure-page.blade.php`.
- [x] T007 [P] [US3] Read production shared marketing files: `resources/views/marketing/partials/navigation.blade.php`, `page-styles.blade.php`, `home-page-styles.blade.php`, and `resources/css/app.css`.
- [x] T008 [US3] Update `specs/002-ui-kit-marketing-big-bang/checklists/marketing-parity.md` with any newly discovered reference or production target gaps.
- [x] T009 [US3] Run `Test-Path public/design-system`; expected result is `False`.
- [x] T010 [US3] Run `rg "resources/design-system|design-system/ui_kits" resources/views resources/js public routes`; expected result is no live public import or route exposure.

**Checkpoint**: Reference mapping is complete and the private UI kit boundary is still intact.

---

## Phase 2: Guardrail Tests First

**Purpose**: Add or tighten tests before implementation changes.

- [x] T011 [US3] Create `tests/Feature/MarketingUiKitBigBangTest.php` with homepage section marker assertions for `gs-hero`, `gs-outcome-bar`, `gs-platform-grid`, `gs-integration-strip`, `gs-touchpoints`, and `gs-final-card`.
- [x] T012 [US3] Add subpage shell assertions in `tests/Feature/MarketingUiKitBigBangTest.php` for `marketing.features`, `marketing.solutions`, `marketing.customers`, `marketing.resources`, and `plans`.
- [x] T013 [US3] Add private-reference safety assertions in `tests/Feature/MarketingUiKitBigBangTest.php` that production views do not contain `resources/design-system` or `design-system/ui_kits`.
- [x] T014 [US3] Run `php artisan test --filter=MarketingUiKitBigBangTest`; expected result is FAIL if markers are missing or PASS if current dirty work already covers them.
- [x] T015 [US3] Run `php artisan test --filter=MarketingNavigationPagesTest`; record any pre-existing failure before editing.
- [x] T016 [US3] Run `php artisan test --filter=PlansPagePresentationTest`; record any pre-existing failure before editing.
- [x] T017 [US3] Run `php artisan test --filter=WelcomePricingPackagesSyncTest`; record any pre-existing failure before editing.
- [x] T018 [US3] Run `php artisan test --filter=LocaleSelectionTest`; record any pre-existing failure before editing.
- [x] T019 [US3] Run `php artisan test --filter=MarketingThemeToggleCssTest`, `php artisan test --filter=MarketingLightModeBackgroundCssTest`, and `php artisan test --filter=PublicMobileLayoutCssTest`; record any pre-existing failure before editing.

**Checkpoint**: The test baseline is known before visual implementation begins.

---

## Phase 3: Shared Marketing Chrome And Styling Foundation

**Purpose**: Stabilize shared nav, page shell, typography, theme, and card primitives before page bodies.

- [x] T020 [US1] Update `resources/views/marketing/partials/navigation.blade.php` to match `TopNav.jsx` floating glass nav spacing and link order.
- [x] T021 [US1] Preserve guest login, registration CTA, authenticated dashboard CTA, localized links, theme toggle, and language selector behavior in `resources/views/marketing/partials/navigation.blade.php`.
- [x] T022 [US1] Add or align shared marketing page tokens in `resources/views/marketing/partials/page-styles.blade.php` for dark surface, light surface, text, muted text, brand blue, borders, shadows, and focus states.
- [x] T023 [US1] Add or align shared marketing component classes in `resources/views/marketing/partials/page-styles.blade.php` for page shell, hero, cards, pills, buttons, footer, subpage grids, and mobile behavior.
- [x] T024 [US1] Add or align homepage-specific classes in `resources/views/marketing/partials/home-page-styles.blade.php` for hero media, dashboard frame, outcomes, platform cards, integration strip, touchpoints, final CTA, and mobile breakpoints.
- [x] T025 [US2] Update `resources/css/app.css` only for shared marketing rules that tests already expect globally, especially theme toggle and language selector state.
- [x] T026 [US3] Run `php artisan test --filter=MarketingNavigationPagesTest`; expected result is PASS.
- [x] T027 [US3] Run `php artisan test --filter=MarketingThemeToggleCssTest`; expected result is PASS.
- [x] T028 [US3] Run `npm run build`; expected result is PASS.

**Checkpoint**: Shared marketing chrome builds and the navigation/theme tests pass.

---

## Phase 4: User Story 1 - Homepage UI Kit Parity

**Goal**: Homepage matches the private marketing UI kit sequence while preserving production SEO, routing, package, and CTA behavior.

**Independent Test**: Open `/` and `/en` at desktop, tablet, mobile, and light mode; compare against `resources/design-system/ui_kits/marketing/index.html`.

### Implementation

- [x] T029 [US1] Update `resources/views/welcome.blade.php` first viewport to match `Hero.jsx`: eyebrow, H1, lede, two CTAs, trust strip, and dashboard/laptop frame.
- [x] T030 [US1] Preserve `x-seo-meta`, JSON-LD, localized URLs, `route('register')`, and `route('gym.login')` behavior in `resources/views/welcome.blade.php`.
- [x] T031 [US1] Update homepage outcomes strip in `resources/views/welcome.blade.php` to match `OutcomesStrip.jsx`.
- [x] T032 [US1] Update homepage platform cards in `resources/views/welcome.blade.php` to match `PlatformCards.jsx` card hierarchy, inner panels, icon treatment, and responsive grid.
- [x] T033 [US1] Ensure homepage platform cards include the production-approved module coverage: Owner Dashboard, Member CRM & Leads, Kiosk & Access Control, Billing & Direct Debit, Classes & Scheduling, and Marketing & Retention.
- [x] T034 [US1] Update homepage integration strip in `resources/views/welcome.blade.php` to match `IntegrationStrip.jsx`.
- [x] T035 [US1] Update homepage touchpoints section in `resources/views/welcome.blade.php` to match `TouchpointsSection.jsx`, including image card, overlay metric, and feature rows.
- [x] T036 [US1] Update homepage final CTA in `resources/views/welcome.blade.php` to match `FinalCTA.jsx`.
- [x] T037 [US1] Update homepage footer treatment in `resources/views/welcome.blade.php` to match the UI kit footer style without breaking localized links.
- [x] T038 [US1] Run `php artisan test --filter=WelcomePricingPackagesSyncTest`; expected result is PASS.
- [x] T039 [US1] Run `php artisan test --filter=PublicMobileLayoutCssTest`; expected result is PASS.
- [x] T040 [US1] Run `php artisan test --filter=MarketingUiKitBigBangTest`; expected result is PASS for homepage markers.

**Checkpoint**: Homepage is ready for browser evidence.

---

## Phase 5: User Story 2 - Subpage UI Kit Parity

**Goal**: Features, solutions, customers, and resources use the UI kit page-card system.

**Independent Test**: Open `/features`, `/solutions`, `/customers`, and `/resources` at desktop and mobile widths; compare against the matching UI kit HTML files.

### Implementation

- [x] T041 [US2] Update `resources/views/marketing/features.blade.php` hero and feature cards to match `resources/design-system/ui_kits/marketing/features.html`.
- [x] T042 [US2] Preserve existing features page SEO, localized nav, signup links, and footer links in `resources/views/marketing/features.blade.php`.
- [x] T043 [US2] Update `resources/views/marketing/solutions.blade.php` hero and solution cards to match `resources/design-system/ui_kits/marketing/solutions.html`.
- [x] T044 [US2] Preserve existing solutions page SEO, localized nav, signup links, and footer links in `resources/views/marketing/solutions.blade.php`.
- [x] T045 [US2] Update `resources/views/marketing/customers.blade.php` hero, proof cards, metrics, and testimonial surfaces to match `resources/design-system/ui_kits/marketing/customers.html`.
- [x] T046 [US2] Preserve existing customers page SEO, localized nav, signup links, and footer links in `resources/views/marketing/customers.blade.php`.
- [x] T047 [US2] Update `resources/views/marketing/resources.blade.php` hero, resource cards, categories, and CTA surfaces to match `resources/design-system/ui_kits/marketing/resources.html`.
- [x] T048 [US2] Preserve existing resources page SEO, localized nav, signup links, and footer links in `resources/views/marketing/resources.blade.php`.
- [x] T049 [US2] Check `resources/views/marketing/infrastructure-page.blade.php` after shared style changes and update only if the page has broken contrast, layout, or footer styling.
- [x] T050 [US2] Standardize duplicated marketing footer markup in subpages only if it reduces duplication without changing routes or SEO behavior.
- [x] T051 [US2] Run `php artisan test --filter=MarketingNavigationPagesTest`; expected result is PASS.
- [x] T052 [US2] Run `php artisan test --filter=MarketingUiKitBigBangTest`; expected result is PASS for subpage shell markers.
- [x] T053 [US2] Run `php tools/check_views.php`; expected result is PASS.

**Checkpoint**: Marketing subpages are ready for browser evidence.

---

## Phase 6: User Story 2 - Pricing UI Kit Parity

**Goal**: Pricing matches the UI kit while preserving backend package values, add-ons, feature rows, and localized pricing behavior.

**Independent Test**: Open `/pricing`, `/en/pricing`, and `/fr/pricing`; compare against `resources/design-system/ui_kits/marketing/pricing.html`.

### Implementation

- [x] T054 [US2] Update `resources/views/plans.blade.php` body/page shell to match `pricing.html` while keeping `data-pricing-mockup`.
- [x] T055 [US2] Update pricing hero in `resources/views/plans.blade.php` to match `pricing.html`, preserving `route('register')`, `contactLocalizedUrl`, SEO metadata, and localized alternates.
- [x] T056 [US2] Update plan card styling in `resources/views/plans.blade.php` to match UI kit pricing cards while preserving backend package values and `data-plan-column` markers.
- [x] T057 [US2] Preserve billing switch behavior and labels in `resources/views/plans.blade.php`.
- [x] T058 [US2] Update comparison table styling in `resources/views/plans.blade.php` to match UI kit pricing surfaces while preserving every `data-feature-row` marker.
- [x] T059 [US2] Update add-on card styling in `resources/views/plans.blade.php` while preserving configured add-on prices from settings.
- [x] T060 [US2] Update enterprise CTA, FAQ, and pricing footer styling in `resources/views/plans.blade.php` to match the UI kit.
- [x] T061 [US2] Preserve `/plans` redirect and all localized pricing route expectations.
- [x] T062 [US2] Run `php artisan test --filter=PlansPagePresentationTest`; expected result is PASS.
- [x] T063 [US2] Run `php artisan test --filter=LocaleSelectionTest`; expected result is PASS.
- [x] T064 [US2] Run `php artisan test --filter=MarketingLightModeBackgroundCssTest`; expected result is PASS.

**Checkpoint**: Pricing is ready for browser evidence.

---

## Phase 7: User Story 3 - Browser Evidence And Checklist Closure

**Goal**: Capture evidence for the whole marketing journey and update the Spec Kit checklist.

**Independent Test**: Inspect `screenshots/design-parity/marketing-*` and confirm `marketing-parity.md` has no `Pending` rows.

### Browser Setup

- [x] T065 [US3] Start Laravel locally if needed with `php artisan serve --host=127.0.0.1 --port=8000`.
- [x] T066 [US3] Start Vite locally if needed with `npm run dev`.
- [x] T067 [US3] Confirm `/`, `/features`, `/solutions`, `/customers`, `/resources`, `/pricing`, and `/fr/pricing` return 200 in the browser.

### Screenshot Evidence

- [x] T068 [US3] Capture homepage evidence: `screenshots/design-parity/marketing-home-desktop.png`, `marketing-home-tablet.png`, `marketing-home-mobile.png`, and `marketing-home-light.png`.
- [x] T069 [US3] Capture feature page evidence: `screenshots/design-parity/marketing-features-desktop.png` and `marketing-features-mobile.png`.
- [x] T070 [US3] Capture solutions page evidence: `screenshots/design-parity/marketing-solutions-desktop.png` and `marketing-solutions-mobile.png`.
- [x] T071 [US3] Capture customers page evidence: `screenshots/design-parity/marketing-customers-desktop.png` and `marketing-customers-mobile.png`.
- [x] T072 [US3] Capture resources page evidence: `screenshots/design-parity/marketing-resources-desktop.png` and `marketing-resources-mobile.png`.
- [x] T073 [US3] Capture pricing evidence: `screenshots/design-parity/marketing-pricing-desktop.png`, `marketing-pricing-mobile.png`, `marketing-pricing-light.png`, and `marketing-pricing-fr-desktop.png`.
- [x] T074 [US3] Check every captured viewport for horizontal overflow, text clipping, nav overlap, and CTA/footer contrast issues.
- [x] T075 [US3] Update `specs/002-ui-kit-marketing-big-bang/checklists/marketing-parity.md` so every reference row has screenshot paths, viewport, status, and notes.

**Checkpoint**: Screenshot evidence is complete and the parity checklist has no `Pending` rows.

---

## Phase 8: Final Verification

**Purpose**: Finish the big-bang session with automated proof and scope review.

- [x] T076 [US3] Run `php tools/check_views.php`; expected result is PASS.
- [x] T077 [US3] Run `php artisan test --filter=MarketingUiKitBigBangTest`; expected result is PASS.
- [x] T078 [US3] Run `php artisan test --filter=MarketingNavigationPagesTest`; expected result is PASS.
- [x] T079 [US3] Run `php artisan test --filter=PlansPagePresentationTest`; expected result is PASS.
- [x] T080 [US3] Run `php artisan test --filter=WelcomePricingPackagesSyncTest`; expected result is PASS.
- [x] T081 [US3] Run `php artisan test --filter=LocaleSelectionTest`; expected result is PASS.
- [x] T082 [US3] Run `php artisan test --filter=MarketingThemeToggleCssTest`, `php artisan test --filter=MarketingLightModeBackgroundCssTest`, and `php artisan test --filter=PublicMobileLayoutCssTest`; expected result is PASS.
- [x] T083 [US3] Run `php artisan view:clear`; expected result is PASS.
- [x] T084 [US3] Run `npm run build`; expected result is PASS.
- [x] T085 [US3] Run `Test-Path public/design-system`; expected result is `False`.
- [x] T086 [US3] Run `rg "resources/design-system|design-system/ui_kits" resources/views resources/js public routes`; expected result is no live public import or route exposure.
- [x] T087 [US3] Run `git diff --check`; expected result is PASS.
- [x] T088 [US3] Run `git status --short` and confirm changed production files are limited to this marketing big-bang scope plus accepted pre-existing dirty files.

---

## Dependencies & Execution Order

### Phase Dependencies

- **Phase 1**: Starts immediately and blocks implementation.
- **Phase 2**: Depends on Phase 1 and blocks production UI edits.
- **Phase 3**: Depends on Phase 2 because shared chrome/styles affect all pages.
- **Phase 4**: Depends on Phase 3 so subpages inherit stable shared styles.
- **Phase 5**: Depends on Phase 3 and should happen after subpages to reuse shared page styles.
- **Phase 7**: Depends on Phases 3-6.
- **Phase 8**: Depends on complete evidence and checklist closure.

### User Story Dependencies

- **US1 Homepage**: Depends on guardrails and shared chrome.
- **US2 Subpages/Pricing**: Depends on guardrails and shared chrome; pricing additionally depends on preserving backend data tests.
- **US3 Evidence/Safety**: Starts in Phase 1, continues through all phases, and closes after implementation.

### Parallel Opportunities

- T002-T007 can run in parallel because they only read files.
- T041/T043/T045/T047 can run in parallel only if separate workers own separate Blade files and do not edit shared CSS.
- T068-T073 can run in parallel after the app is running and all routes render.

## Implementation Strategy

1. Establish baseline and tests.
2. Stabilize shared marketing chrome and CSS.
3. Implement homepage parity.
4. Implement subpage parity.
5. Implement pricing parity.
6. Capture browser evidence.
7. Run final verification.
8. Commit only after all required checks pass, or keep WIP commits clearly marked and squash before handoff.
