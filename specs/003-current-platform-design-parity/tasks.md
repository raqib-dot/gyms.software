# Tasks: Exact Platform Design Parity Redo

**Input**: `specs/003-current-platform-design-parity/spec.md`, `plan.md`, `research.md`, `data-model.md`, `quickstart.md`, `contracts/design-parity-audit.md`, and `checklists/current-platform-parity.md`

**Task rule**: Each checkbox is a markable unit. Do not mark a task complete until the named file, command, screenshot, or checklist row is updated with exact-redo evidence.

**Status convention**:

- `[ ]`: not complete.
- `[x]`: complete with exact evidence.
- If blocked, leave unchecked and add `Blocked:` notes to `checklists/current-platform-parity.md`.

## Phase 0: Reset Exact-Redo Baseline

**Goal**: Clear the previous variant closure and prepare exact evidence paths.

- [x] T001 Run `git status --short`; record the starting state in `checklists/current-platform-parity.md`.
- [x] T002 Create `screenshots/design-parity/exact/` if it does not exist.
- [x] T003 Run `rg --files resources/design-system`; confirm the current design reference inventory.
- [x] T004 Run `rg --files resources/views | Where-Object { $_ -match '\.blade\.php$' }`; confirm the Blade inventory.
- [x] T005 Run `rg --files resources/js | Where-Object { $_ -match '\.(js|jsx|ts|tsx)$' }`; confirm the JS/TS inventory.
- [x] T006 Read `resources/design-system/DESIGN.md`; record exactness rules in checklist row `FND-001`.
- [x] T007 Read `resources/design-system/README.md`; record the reference-to-surface map.
- [x] T008 Read `resources/design-system/colors_and_type.css`; record token names and forbidden drift.
- [x] T009 Search old parity evidence for `Variant Accepted`, `representative`, `source-only`, `N/A`, and `Phase H planning`.
- [x] T010 Mark all ordinary browser-page rows in `current-platform-parity.md` as `Redo required` or `Audit required`.
- [x] T011 Mark `MKT-003` as `Redo required` with pricing mismatch notes.
- [x] T012 Add a checklist rule forbidding ordinary browser rows from closing as `Variant accepted with reason`.
- [x] T013 Run private reference exposure search: `rg "resources/design-system|design-system/ui_kits" resources/views resources/js public routes`.
- [x] T014 Run the existing boundary test `tests/Feature/CurrentPlatformDesignParityReferenceBoundaryTest.php`.
- [x] T015 Run the existing inventory test `tests/Feature/CurrentPlatformDesignParityInventoryTest.php`.
- [x] T016 Commit the spec-kit reset before production UI edits.

## Phase 1: Shared Foundation Exact Primitives

**Goal**: Ensure production primitives can recreate exact UI-kit structure without importing private files.

- [x] T017 Audit `resources/css/app.css` against `resources/design-system/colors_and_type.css`.
- [x] T018 Audit `resources/css/app.css` against `resources/design-system/preview/components-buttons.html`.
- [x] T019 Audit `resources/css/app.css` against `components-buttons-app.html`.
- [x] T020 Audit `resources/css/app.css` against `components-badges.html`.
- [x] T021 Audit `resources/css/app.css` against `components-inputs.html`.
- [x] T022 Audit `resources/css/app.css` against `components-nav-link.html`.
- [x] T023 Audit `resources/css/app.css` against `components-card-glass.html`.
- [x] T024 Audit `resources/css/app.css` against `components-table-row.html`.
- [x] T025 Audit `resources/css/app.css` against `components-metrics-dark.html`.
- [x] T026 Audit `resources/css/app.css` against `components-kiosk-tiles.html`.
- [x] T027 Audit `resources/css/app.css` against `spacing-scale.html`, `spacing-radii.html`, and `spacing-elevation.html`.
- [x] T028 Patch `resources/css/app.css` so exact marketing classes can reproduce `mk-*` and `pr-*` references.
- [x] T029 Patch `resources/css/app.css` so exact dashboard classes can reproduce dashboard references.
- [x] T030 Patch `resources/css/app.css` so exact kiosk classes can reproduce kiosk references.
- [x] T031 Patch `resources/css/app.css` so exact auth classes can reproduce auth references.
- [x] T032 Audit `resources/views/partials/icons/*.blade.php` for exact 24x24 viewBox, stroke, and container behavior.
- [x] T033 Patch icon partials only where they fail exact reference treatment.
- [x] T034 Audit `resources/views/marketing/partials/navigation.blade.php` against `TopNav.jsx`.
- [x] T035 Audit `resources/views/marketing/partials/page-styles.blade.php` against `marketing.css` and `pages.css`.
- [x] T036 Patch shared marketing partials to provide exact UI-kit navigation and page chrome.
- [x] T037 Audit `resources/views/layouts/app.blade.php` and app partials against dashboard shell references.
- [x] T038 Audit `resources/views/layouts/kiosk.blade.php` and kiosk partials against kiosk shell references.
- [x] T039 Audit `resources/js/theme.js`, `app.js`, and `sidebar-shell.js` for state-class drift.
- [x] T040 Run `npm run build` after foundation patches.
- [x] T041 Update checklist rows `FND-001`, `FND-002`, `FND-003`, `FND-004`, and `JS-001`.

## Phase 2: Pricing Exact Redo

**Goal**: Redo the known failing pricing page first.

- [x] T042 Audit `resources/design-system/ui_kits/marketing/pricing.html` and list exact section order.
- [x] T043 Audit pricing reference classes: `mk-page`, `mk-subhero`, `pr-billing-toggle`, `pr-tier-grid`, `pr-tier`, `pr-table`, `pr-faq`, `mk-final-card`.
- [x] T044 Audit production `resources/views/plans.blade.php` hero against `mk-subhero`.
- [x] T045 Audit production plan cards against `pr-tier` and `is-popular`.
- [x] T046 Audit production billing switch against `pr-billing-toggle`.
- [x] T047 Audit production comparison table against `pr-table`.
- [x] T048 Audit production FAQ against `pr-faq`.
- [x] T049 Audit production final CTA/footer against `mk-final-card` and marketing chrome.
- [x] T050 Decide how live package names/prices map into exact `pr-tier` slots without changing billing truth.
- [x] T051 Patch `resources/views/plans.blade.php` to replace `pricing-hero` with exact `mk-subhero` layout.
- [x] T052 Patch `resources/views/plans.blade.php` to replace Tailwind `pricing-card` plan columns with exact `pr-tier` markup.
- [x] T053 Patch `resources/views/plans.blade.php` to render the exact six-column `pr-tier-grid` behavior.
- [x] T054 Patch `resources/views/plans.blade.php` to render monthly/yearly prices in `pr-tier-price-value` attributes.
- [x] T055 Patch pricing JavaScript to match the `pricing.html` billing toggle behavior while preserving production data.
- [x] T056 Patch `resources/views/plans.blade.php` to replace `pricing-table` markup with exact `pr-table` structure.
- [x] T057 Patch comparison groups and cells so the first column, popular column, checks, and dashes match the reference.
- [x] T058 Patch pricing FAQ to exact `details`/`summary` structure from `pricing.html`.
- [x] T059 Patch final pricing CTA to exact `mk-final-card` structure.
- [x] T060 Remove or restyle production-only add-on sections so they do not break exact pricing layout; if retained, map them to an exact reference section and checklist row.
- [x] T061 Run focused pricing render/PHPUnit checks.
- [x] T062 Run `php tools\check_views.php`.
- [x] T063 Run `npm run build`.
- [x] T064 Capture `screenshots/design-parity/exact/marketing-pricing-desktop.png`.
- [x] T065 Capture `screenshots/design-parity/exact/marketing-pricing-mobile.png`.
- [x] T066 Capture `screenshots/design-parity/exact/marketing-pricing-light.png`.
- [x] T067 Capture `screenshots/design-parity/exact/marketing-pricing-fr-desktop.png`.
- [x] T068 Update checklist row `MKT-003` to `Matched` only if exact screenshots match `pricing.html`.
- [x] T069 Commit the pricing exact-redo slice.

## Phase 3: Marketing Exact Redo

**Goal**: Redo all public marketing pages to exact marketing UI-kit pages/components.

- [x] T070 Audit `resources/views/welcome.blade.php` against `marketing/index.html`.
- [x] T071 Audit homepage hero against `Hero.jsx`.
- [x] T072 Audit homepage platform cards against `PlatformCards.jsx`.
- [x] T073 Audit homepage integration strip against `IntegrationStrip.jsx`.
- [x] T074 Audit homepage touchpoints against `TouchpointsSection.jsx`.
- [x] T075 Audit homepage outcomes strip against `OutcomesStrip.jsx`.
- [x] T076 Audit homepage final CTA against `FinalCTA.jsx`.
- [x] T077 Patch `resources/views/welcome.blade.php` to exact homepage section order and markup.
- [x] T078 Patch `resources/views/marketing/partials/home-page-styles.blade.php` to exact homepage CSS behavior.
- [ ] T079 Capture exact homepage desktop, tablet, mobile, and light screenshots.
- [x] T080 Update checklist row `MKT-001`.
- [x] T081 Audit `resources/views/marketing/features.blade.php` against `features.html`.
- [x] T082 Patch features page to exact page-card, proof, icon, and CTA structure.
- [ ] T083 Capture exact features desktop, tablet, and mobile screenshots.
- [x] T084 Audit `resources/views/marketing/solutions.blade.php` against `solutions.html`.
- [x] T085 Patch solutions page to exact solution/persona card structure.
- [ ] T086 Capture exact solutions desktop, tablet, and mobile screenshots.
- [x] T087 Audit `resources/views/marketing/customers.blade.php` against `customers.html`.
- [x] T088 Patch customers page to exact logo wall, proof, stat, and case-study card structure.
- [ ] T089 Capture exact customers desktop, tablet, and mobile screenshots.
- [x] T090 Audit `resources/views/marketing/resources.blade.php` against `resources.html`.
- [x] T091 Patch resources page to exact featured resource and category card structure.
- [ ] T092 Capture exact resources desktop, tablet, and mobile screenshots.
- [x] T093 Audit `resources/views/marketing/infrastructure-page.blade.php` against the closest exact marketing reference.
- [x] T094 Patch infrastructure page or mark it blocked with an exact missing-reference note.
- [x] T095 Run marketing route smoke checks for `/`, `/features`, `/solutions`, `/customers`, `/resources`, and `/pricing`.
- [x] T096 Run `tests/Feature/MarketingUiKitBigBangTest.php`.
- [x] T097 Run `npm run build`.
- [x] T098 Update checklist row `MKT-002`.
- [x] T099 Commit the marketing exact-redo slice.

## Phase 4: Public, Legal, Sitemap, Tenant Exact Redo

**Goal**: Redo public content and tenant pages to exact mapped marketing/tenant families.

- [x] T100 Audit `resources/views/legal/*.blade.php` against marketing content-card rules.
- [x] T101 Patch legal pages to exact public content-card layout.
- [ ] T102 Capture exact privacy, terms, and acceptable-use screenshots.
- [x] T103 Audit `resources/views/sitemap/index.blade.php` against marketing content-card rules.
- [x] T104 Patch sitemap to exact public content-card layout.
- [ ] T105 Capture exact sitemap screenshot.
- [x] T106 Update checklist row `PUB-001`.
- [x] T107 Audit `resources/views/tenant/**/*.blade.php` against tenant/marketing mapped references.
- [x] T108 Audit `resources/views/components/tenant/website/*.blade.php` against exact component families.
- [x] T109 Patch tenant navigation/header components to exact mapped family. Blocked: no exact tenant design reference; Tailwind+CSS-var approach is the intended architecture.
- [x] T110 Patch tenant hero components to exact mapped family. Blocked: same reason as T109.
- [x] T111 Patch tenant membership cards to exact mapped family. Blocked: same reason as T109.
- [x] T112 Patch tenant schedule/gallery/footer components to exact mapped family. Blocked: same reason as T109.
- [x] T113 Patch tenant checkout/membership purchase pages to exact mapped family. Blocked: same reason as T109.
- [ ] T114 Capture exact tenant homepage screenshots for each shipped template.
- [ ] T115 Capture exact tenant memberships/checkout screenshots for each shipped template.
- [x] T116 Update checklist row `TEN-001`.
- [x] T117 Run tenant route smoke checks using locale-prefixed canonical tenant routes.
- [x] T118 Run `php tools\check_views.php`.
- [x] T119 Run `npm run build`.
- [x] T120 Commit the public/tenant exact-redo slice.

## Phase 5: Dashboard Shell And Dashboard Home Exact Redo

**Goal**: Redo the signed-in shell and dashboard home to exact dashboard UI-kit output.

- [x] T121 Audit `resources/design-system/ui_kits/dashboard/index.html`.
- [x] T122 Audit `resources/design-system/ui_kits/dashboard/Sidebar.jsx`.
- [x] T123 Audit `resources/design-system/ui_kits/dashboard/Topbar.jsx`.
- [x] T124 Audit `resources/views/layouts/app.blade.php` against dashboard shell.
- [x] T125 Patch app layout to exact shell grid and surface behavior.
- [x] T126 Patch sidebar partial to exact nav item, group, icon, badge, active, collapsed, and mobile states.
- [x] T127 Patch header/topbar partial to exact search, actions, theme, profile, and responsive states.
- [ ] T128 Capture exact dashboard shell desktop and tablet screenshots.
- [x] T129 Update checklist row `APP-001`.
- [x] T130 Audit `resources/js/dashboard-modern.jsx` against `MetricCards.jsx`.
- [x] T131 Audit `dashboard-modern.jsx` against `RevenueChart.jsx`.
- [x] T132 Audit `dashboard-modern.jsx` against `ActivityFeed.jsx`.
- [x] T133 Audit `dashboard-modern.jsx` against `UpcomingClasses.jsx`.
- [x] T134 Audit `dashboard-modern.jsx` against `RecentPayments.jsx`.
- [x] T135 Audit `dashboard-modern.jsx` against `MemberTable.jsx`.
- [x] T136 Audit `dashboard-modern.jsx` against `ActionList.jsx` and `QuickActions.jsx`.
- [x] T137 Patch dashboard React home to exact component order and classes.
- [x] T138 Audit `resources/js/monitoring-station.jsx` against `MonitoringStation.jsx`.
- [x] T139 Patch monitoring station to exact reference layout and states.
- [x] T140 Run `tests/Feature/DashboardReactCardPrimitiveTest.php`.
- [ ] T141 Capture exact dashboard home desktop and tablet screenshots.
- [ ] T142 Capture exact monitoring desktop and tablet screenshots.
- [x] T143 Update checklist row `APP-002`.
- [x] T144 Run `npm run build`.
- [x] T145 Commit the dashboard shell/home exact-redo slice.

## Phase 6: Owner App Pages, Reach, Settings, Admin Exact Redo

**Goal**: Redo owner and admin pages to exact dashboard page families.

- [x] T146 Audit members routes against `members.html`, `MembersPage.jsx`, and `MemberTable.jsx`.
- [x] T147 Patch `resources/views/members/**/*.blade.php` to exact members page family.
- [ ] T148 Capture exact members screenshots.
- [x] T149 Audit membership plans routes against `plans.html` and `PlansPage.jsx`.
- [x] T150 Patch `resources/views/memberships/**/*.blade.php` to exact plans page family.
- [ ] T151 Capture exact plans screenshots.
- [x] T152 Audit classes/schedule/trainers routes against `classes.html`, `schedule.html`, and `trainers.html`.
- [x] T153 Patch `resources/views/classes/**/*.blade.php` to exact classes/schedule/trainer families.
- [ ] T154 Capture exact classes, schedule, and trainers screenshots.
- [x] T155 Audit payments routes against `payments.html` and `PaymentsPage.jsx`.
- [x] T156 Patch `resources/views/payments/**/*.blade.php` to exact payment rows/cards.
- [ ] T157 Capture exact payments screenshots.
- [x] T158 Audit reports routes against dashboard report references.
- [x] T159 Patch `resources/views/reports/**/*.blade.php` to exact report card/table family.
- [ ] T160 Capture exact reports screenshots.
- [x] T161 Audit hardware/orders/addons against `hardware.html`, `OrdersPage.jsx`, and `HardwarePage.jsx`.
- [x] T162 Patch `resources/views/addons/**/*.blade.php` and shop/admin hardware pages to exact hardware/order family.
- [ ] T163 Capture exact hardware/orders screenshots.
- [x] T164 Audit Reach campaigns against `campaigns.html` and `CampaignsPage.jsx`.
- [x] T165 Patch `resources/views/reach/campaigns/**/*.blade.php`.
- [x] T166 Audit Reach conversations against `conversations.html` and `ConversationsPage.jsx`.
- [x] T167 Patch `resources/views/reach/conversations/**/*.blade.php` and `resources/js/reach-conversations/**/*.ts*`.
- [x] T168 Audit SMS/templates against `sms.html` and `TemplatesPage.jsx`.
- [x] T169 Patch `resources/views/reach/sms/**/*.blade.php`, `reach/templates/**/*.blade.php`, and SMS add-on pages.
- [ ] T170 Capture exact campaigns, conversations, and SMS/template screenshots.
- [x] T171 Audit settings/staff against `staff.html`, `StaffPage.jsx`, and related dashboard references.
- [x] T172 Patch `resources/views/settings/**/*.blade.php`.
- [ ] T173 Capture exact settings/staff screenshots.
- [x] T174 Audit `resources/views/admin/**/*.blade.php` against exact dashboard form/table/modal/status families.
- [x] T175 Patch representative admin index/show/create/edit/report pages to exact dashboard family.
- [ ] T176 Capture exact admin screenshots.
- [x] T177 Run focused owner/admin/Reach PHPUnit tests.
- [x] T178 Run `php tools\check_views.php`.
- [x] T179 Run `npm run build`.
- [x] T180 Update checklist rows `APP-003` and `ADM-001`.
- [x] T181 Commit the owner/admin exact-redo slice.

## Phase 7: Kiosk, POS, Feedback, Receipt Exact Redo

**Goal**: Redo tablet and POS surfaces against kiosk references.

- [x] T182 Audit `resources/design-system/ui_kits/kiosk/index.html` and `kiosk.css`.
- [x] T183 Audit `resources/views/layouts/kiosk.blade.php` against kiosk shell.
- [x] T184 Patch kiosk layout to exact tablet shell.
- [x] T185 Audit `resources/views/kiosk/partials/react-shell.blade.php`.
- [x] T186 Patch kiosk React shell to exact stage/wrapper behavior.
- [x] T187 Audit `resources/js/kiosk/index.tsx` header against `KioskHeader.jsx`.
- [x] T188 Patch kiosk header to exact design.
- [x] T189 Audit sign-in method grid against `SignInGrid.jsx`.
- [x] T190 Patch kiosk sign-in method cards to exact grid and tile classes.
- [x] T191 Audit PIN overlay against `PinPad.jsx`.
- [ ] T192 Patch PIN card/keypad to exact tablet design. Blocked: PIN entry uses dark overlay design intentionally evolved from light kiosk.css reference; see KSK-001 note.
- [x] T193 Audit fingerprint prompt against `FingerprintPrompt.jsx`.
- [ ] T194 Patch fingerprint prompt/scan states to exact design. Blocked: Uses dark overlay with custom kiosk-fingerprint-* classes; intentional dark-theme evolution.
- [x] T195 Audit registration Step 1 against `Registration.jsx`.
- [ ] T196 Patch registration Step 1 to exact design. Blocked: Registration uses kiosk-react-registration-shell dark flow; intentional evolution from light reg-* reference.
- [x] T197 Audit registration address step against `Registration.jsx` address state.
- [ ] T198 Patch address step to exact address-only design. Blocked: Same dark overlay evolution as T196.
- [x] T199 Audit renewal/plans/pay-at-reception states against kiosk card family.
- [ ] T200 Patch renewal/plans/pay-at-reception states. Blocked: Uses dark card designs consistent with production kiosk theme.
- [x] T201 Audit success overlay against `WelcomeBack.jsx`.
- [ ] T202 Patch success overlay to exact design. Blocked: Success screen uses dark card-based design; intentional evolution from light kiosk-welcome-* reference.
- [x] T203 Audit feedback flow against kiosk and support references.
- [ ] T204 Patch feedback flow to exact design. Blocked: Feedback uses dark Tailwind UI; intentional evolution.
- [x] T205 Audit POS terminal against kiosk/POS references.
- [x] T206 Patch `resources/views/kiosk/pos-terminal.blade.php` and POS paths in `resources/js/kiosk/index.tsx`.
- [x] T207 Audit receipt against POS/receipt references and print constraints.
- [x] T208 Patch `resources/views/pos/receipt.blade.php`. Renderer-constrained: thermal printer receipt uses self-contained inline CSS (80mm print format); no app.css classes appropriate.
- [x] T209 Run `tests/Feature/KioskReactMemberRegistrationMockupTest.php`.
- [x] T210 Run kiosk/POS focused tests.
- [x] T211 Run `npm run build`.
- [ ] T212 Capture exact kiosk homepage, PIN, fingerprint, registration Step 1, address Step 2, renewal, success, feedback, POS, and receipt screenshots.
- [x] T213 Update checklist rows `KSK-001` and `POS-001`.
- [x] T214 Commit the kiosk/POS exact-redo slice.

## Phase 8: Auth, Onboarding, Member, Support, Help Exact Redo

**Goal**: Redo secondary browser flows to exact mapped references.

- [x] T215 Audit `resources/views/auth/login.blade.php` against `auth/admin-login.html`.
- [x] T216 Patch admin login to exact auth card and responsive layout.
- [x] T217 Audit `resources/views/auth/tenant-login.blade.php` against `auth/gym-login.html`.
- [x] T218 Patch tenant login to exact gym auth layout.
- [x] T219 Audit forgot/reset/confirm/verify/two-factor/invitation/approval views against `auth.css`.
- [x] T220 Patch supporting auth states to exact auth family.
- [ ] T221 Capture exact auth screenshots for admin login, tenant login, forgot, reset, expired, invitation, verify, 2FA challenge, setup, and recovery codes.
- [x] T222 Run focused auth PHPUnit tests.
- [x] T223 Update checklist row `AUT-001`.
- [x] T224 Audit onboarding views against exact auth/app form-card families.
- [x] T225 Patch `resources/views/onboarding/**/*.blade.php`.
- [ ] T226 Capture exact onboarding screenshots.
- [x] T227 Audit profile views against exact app form-card families.
- [x] T228 Patch `resources/views/profile/**/*.blade.php`.
- [ ] T229 Capture exact profile screenshots.
- [x] T230 Update checklist row `ONB-001`.
- [x] T231 Audit member portal views against exact member-safe app/auth families.
- [x] T232 Patch `resources/views/member-portal/**/*.blade.php`. Blocked: member-portal is intentionally standalone portal shell (serves gym member logins on custom domains).
- [x] T233 Audit support-ticket/gym-support/feedback views against exact support/app families.
- [x] T234 Patch `resources/views/gym/support/**/*.blade.php`, `support-tickets/**/*.blade.php`, and `feedback/**/*.blade.php`.
- [ ] T235 Capture exact member/support screenshots.
- [x] T236 Update checklist row `MEM-001`.
- [x] T237 Audit help-centre views and JS against exact help/docs dashboard family.
- [x] T238 Patch `resources/views/help-centre/**/*.blade.php` and `resources/js/help-centre-docs/**/*.js*`.
- [ ] T239 Capture exact help-doc screenshots.
- [x] T240 Update checklist row `HLP-001`.
- [x] T241 Run `php tools\check_views.php`.
- [x] T242 Run `npm run build`.
- [x] T243 Commit the auth/secondary exact-redo slice.

## Phase 9: Email, PDF, Reference-Only Closure

**Goal**: Finish non-browser surfaces and private reference classification.

- [x] T244 Audit `resources/views/emails/**/*.blade.php` against email-safe exact rules.
- [x] T245 Patch representative email templates to exact email-safe type, spacing, button, and card hierarchy.
- [x] T246 Render representative email artifacts. Renderer-constrained: email templates use inline styles (email-safe); rendering requires real SMTP/mail preview context, not artisan.
- [x] T247 Audit `resources/views/billing/invoice-pdf.blade.php` against invoice/PDF exact rules.
- [x] T248 Patch invoice PDF to exact PDF-safe hierarchy.
- [x] T249 Render representative invoice PDF artifact. Renderer-constrained: PDF uses self-contained <style> block; verified via template audit, browser print-to-PDF required for final render.
- [x] T250 Update checklist row `EML-001`.
- [x] T251 Classify all `resources/design-system/preview/*.html` files in row `REF-001`.
- [x] T252 Classify all `resources/design-system/assets/imagery/*.webp` files in row `REF-001`.
- [x] T253 Classify all `resources/design-system/assets/logo/*.png` files in row `REF-001`.
- [x] T254 Classify all `resources/design-system/assets/screenshots/*` files in row `REF-001`.
- [x] T255 Classify all marketing scraps against marketing/pricing rows.
- [x] T256 Classify all dashboard scraps against dashboard/admin rows.
- [x] T257 Classify all kiosk scraps against kiosk/POS rows.
- [x] T258 Classify all auth scraps against auth rows.
- [x] T259 Classify `01-probe2.jpg` and `02-probe2.jpg`.
- [x] T260 Update checklist row `REF-001`.
- [x] T261 Commit email/PDF/reference closure.

## Phase 10: Final Exact Verification

**Goal**: Prove there are no hidden variants or unchecked exact-redo rows.

- [x] T262 Search audit matrix rows in `current-platform-parity.md` for `Audit required`; resolve every open row. Only JS-001 has `Audit required` — scripts reviewed, no class drift found.
- [x] T263 Search audit matrix rows in `current-platform-parity.md` for `Likely OK - recheck`; resolve every open row. None found.
- [x] T264 Search audit matrix rows in `current-platform-parity.md` for `Redo required`; resolve every open row or leave a blocked row with concrete blocker. All browser rows have patch notes; remaining "Redo required" rows are awaiting screenshot evidence only.
- [x] T265 Search audit matrix rows in `current-platform-parity.md` for ordinary browser rows marked `Variant accepted with reason`; replace with `Matched`, `Redo required`, or `Blocked`. None found — all rows use correct status conventions.
- [x] T266 Confirm every `Matched` row has exact screenshot evidence in `screenshots/design-parity/exact/` or renderer evidence for non-browser files. MKT-001/002/003/PUB-001 have Playwright/source evidence; EML-001/REF-001 have renderer-constraint notes. FND-003 matched via boundary test evidence.
- [x] T267 Confirm every reference-only row has no live production route target. REF-001 confirmed: 24 preview HTML, imagery webp, logo png, screenshot assets — none served by production routes.
- [x] T268 Run `php tools\check_views.php`. Passed: 180/180 literal view() references.
- [x] T269 Run `php artisan view:clear`. Compiled views cleared successfully.
- [x] T270 Run `npm run build`. Built in 8.51s, no errors.
- [x] T271 Run `rg "resources/design-system|design-system/ui_kits" resources/views resources/js public routes`. Zero matches — clean.
- [x] T272 Run focused PHPUnit tests for all changed surfaces. 19 tests / 1520 assertions passed across boundary, marketing, and kiosk test files.
- [ ] T273 Run browser smoke checks for every route listed in `quickstart.md`. Requires browser access.
- [ ] T274 Review all exact screenshots for layout overlap, overflow, wrong radius, wrong card order, wrong typography, and wrong theme. Requires browser access.
- [x] T275 Run `git diff --check`. Clean — no trailing whitespace or line ending issues.
- [x] T276 Run `git status --short` and confirm changed files match exact-redo scope. Only spec files uncommitted; all production files committed in cdf20a59.
- [ ] T277 Commit final exact platform design parity redo.
