# Feature Specification: UI Kit Marketing Pages Big Bang

**Feature Branch**: `002-ui-kit-marketing-big-bang`
**Created**: 2026-05-21
**Status**: Draft
**Input**: User description: "make a plan with speckit to implement the ui kit marketing pages in one big bang session"

## User Scenarios & Testing

### User Story 1 - Marketing Home Matches The UI Kit (Priority: P1)

Public visitors land on the gyms.software homepage and see the same premium marketing system as the private UI kit: floating navigation, hero, trust strip, outcome metrics, platform cards, integration strip, touchpoints, final CTA, and footer.

**Why this priority**: The homepage is the primary first impression and sets the visual language for every public marketing page.

**Independent Test**: Open `/` and `/en` at desktop, tablet, mobile, and light mode, then compare against `resources/design-system/ui_kits/marketing/index.html` plus `Hero.jsx`, `TopNav.jsx`, `OutcomesStrip.jsx`, `PlatformCards.jsx`, `IntegrationStrip.jsx`, `TouchpointsSection.jsx`, `FinalCTA.jsx`, and `FinalCTA.jsx` footer markup.

**Acceptance Scenarios**:

1. **Given** the homepage is opened on desktop, **When** the first viewport and platform section render, **Then** the hero, navigation, metrics, and platform cards use the same hierarchy, glass surfaces, spacing, icon treatment, and CTA styling as the UI kit.
2. **Given** the homepage is opened on mobile, **When** the same content renders, **Then** no text overlaps, no horizontal overflow appears, and the next section remains discoverable below the first viewport.
3. **Given** the homepage theme toggle is used, **When** the page changes between dark and light modes, **Then** all UI kit card families remain readable and keep their intended contrast.

---

### User Story 2 - Marketing Subpages Match The UI Kit (Priority: P1)

Prospects browsing the public marketing site see features, solutions, customers, resources, and pricing pages that all use the shared UI kit chrome and page-card system.

**Why this priority**: The marketing pages are a single buyer journey. A polished homepage with mismatched subpages would break trust.

**Independent Test**: Open `/features`, `/solutions`, `/customers`, `/resources`, and `/pricing`, plus their localized `/en/...` variants, and compare against `features.html`, `solutions.html`, `customers.html`, `resources.html`, and `pricing.html`.

**Acceptance Scenarios**:

1. **Given** a visitor opens a marketing subpage, **When** the header, hero, cards, proof blocks, and footer render, **Then** the page uses the UI kit `mk-page`, `mk-hero`, card, pill, and CTA patterns instead of legacy generic card styling.
2. **Given** a visitor opens pricing, **When** live or configured plan data renders, **Then** package values, add-ons, and existing pricing behavior remain intact while adopting the UI kit pricing surface.
3. **Given** any localized marketing route renders, **When** navigation and SEO metadata are inspected, **Then** existing canonical, alternate URL, sitemap, and language selector behavior remains intact.

---

### User Story 3 - One Session Leaves Evidence And No Private Kit Exposure (Priority: P2)

The implementation session finishes with build, route, screenshot, and checklist evidence proving the marketing UI kit was recreated in production without exposing the private reference files.

**Why this priority**: The private UI kit is an acceptance reference, not a public asset tree. Evidence is the only way to make a broad visual change safe.

**Independent Test**: Run the verification commands in `quickstart.md`, inspect `screenshots/design-parity/marketing-*`, and confirm `/design-system/` is not publicly served.

**Acceptance Scenarios**:

1. **Given** the implementation finishes, **When** `php tools/check_views.php`, focused marketing tests, `php artisan view:clear`, `npm run build`, and `git diff --check` run, **Then** all commands pass.
2. **Given** browser smoke checks run, **When** desktop, tablet, mobile, dark, and light pages are captured, **Then** every target route has screenshot evidence and no horizontal overflow.
3. **Given** production code is searched, **When** `resources/design-system` references are inspected, **Then** no private UI kit file is imported into public Vite bundles or exposed by routes.

## Edge Cases

- Existing dirty working tree changes may already touch the marketing files; implementation must preserve user edits and avoid broad reverts.
- Pricing uses backend package data and cannot become a static copy of `pricing.html`.
- Public root routing depends on master or tenant host behavior; tests must seed the admin node where needed.
- Light mode, localized routes, and sitemap alternates must stay consistent.
- Footer markup is duplicated across marketing pages and pricing; the big-bang session should standardize it without introducing a new abstraction unless that reduces real duplication.
- Screenshot-only scrap references under `resources/design-system/scraps/` should be mapped as acceptance references, not copied into `public/`.
- The private marketing UI kit may use demo-only React and CDN dependencies; production must recreate the visual patterns in Blade/CSS.

## Requirements

### Functional Requirements

- **FR-001**: Production marketing pages MUST recreate the private marketing UI kit patterns from `resources/design-system/ui_kits/marketing/`.
- **FR-002**: The implementation MUST cover `resources/views/welcome.blade.php`, `resources/views/marketing/features.blade.php`, `resources/views/marketing/solutions.blade.php`, `resources/views/marketing/customers.blade.php`, `resources/views/marketing/resources.blade.php`, `resources/views/plans.blade.php`, `resources/views/marketing/partials/navigation.blade.php`, `resources/views/marketing/partials/page-styles.blade.php`, and `resources/views/marketing/partials/home-page-styles.blade.php`.
- **FR-003**: Production MUST NOT import JSX, CSS, or HTML directly from `resources/design-system/` into the live app.
- **FR-004**: Navigation MUST preserve the public page order: Solutions, Features, Pricing, Customers, Resources.
- **FR-005**: Navigation MUST preserve guest login, registration CTA, authenticated dashboard CTA, theme toggle, and language selector behavior.
- **FR-006**: Pricing MUST preserve backend package values, add-on pricing, feature rows, legacy `/plans` redirect, and existing tests.
- **FR-007**: Localized marketing routes MUST keep canonical, alternate, and sitemap behavior.
- **FR-008**: Marketing pages MUST support dark and light surfaces wherever the current marketing shell supports theme switching.
- **FR-009**: Mobile layouts MUST avoid horizontal overflow, text clipping, and incoherent overlap at 390px width.
- **FR-010**: Evidence MUST be recorded in `specs/002-ui-kit-marketing-big-bang/checklists/marketing-parity.md`.
- **FR-011**: Screenshots MUST be written under `screenshots/design-parity/` using the `marketing-*` naming scheme.
- **FR-012**: Verification MUST include view compilation, focused marketing tests, Vite build, route smoke checks, screenshot checks, and a private-reference exposure check.

### Key Entities

- **Marketing UI Kit Reference**: Private files under `resources/design-system/ui_kits/marketing/` and related scraps/screenshots used as visual acceptance references.
- **Marketing Surface**: A live public Blade page or partial that participates in the buyer journey.
- **Marketing Card Family**: A reusable surface style for glass cards, page cards, platform cards, pricing cards, resource cards, proof cards, and final CTA cards.
- **Evidence Row**: A checklist record linking a production page to reference files, screenshot paths, viewport, status, and notes.

## Success Criteria

### Measurable Outcomes

- **SC-001**: All seven public marketing routes (`/`, `/features`, `/solutions`, `/customers`, `/resources`, `/pricing`, `/en/pricing`) return 200 on the master/admin surface.
- **SC-002**: Each marketing route has desktop evidence; homepage and pricing also have tablet, mobile, and light-mode evidence.
- **SC-003**: Existing `MarketingNavigationPagesTest`, `PlansPagePresentationTest`, `WelcomePricingPackagesSyncTest`, locale tests, and marketing CSS tests pass.
- **SC-004**: `npm run build` passes after the production Blade/CSS changes.
- **SC-005**: `rg "resources/design-system|design-system/ui_kits" resources/views resources/js public routes` finds no live public import or exposure.
- **SC-006**: The checklist has no `Pending` row for marketing UI kit references.
