# Martial Arts Solution Page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build and publish a responsive React marketing page for martial arts gym owners at the requested localized URL.

**Architecture:** Add a dedicated React page and product-preview module while reusing the existing combat-sports CSS contract and shared solution-page mount/fallback. Laravel supplies localized copy, routing, SEO, signup state, sitemap entries, and navigation URLs.

**Tech Stack:** Laravel 12, Blade, React 19, Vite 7, shared marketing CSS, PHPUnit.

## Global Constraints

- Route slug: `mixed-martial-arts-mma-gym-software`.
- Copy must target martial arts academy owners and remain accurate across common disciplines.
- Footer and mega-menu Martial Arts links must resolve to the localized route.
- Generated photos must contain no logos, watermarks or embedded text.
- Commit and push the finished implementation to `master` only after verification.

---

### Task 1: Public route and navigation contract

**Files:**
- Create: `tests/Feature/MartialArtsSolutionsPageTest.php`
- Modify: `routes/web.php`
- Modify: `app/Support/Marketing/FooterNavigation.php`

- [ ] Write a feature test for localized and unprefixed routes, footer and mega-menu links, sitemap inclusion, canonical data, owner-focused copy, React mount payload, and safe closed-signup output.
- [ ] Run the test and confirm it fails because the route and view do not exist.
- [ ] Add the route, sitemap builder and navigation destination.

### Task 2: Localized server shell

**Files:**
- Create: `lang/en/martial-arts-solutions.php`
- Create: `resources/views/marketing/martial-arts.blade.php`

- [ ] Add precise martial arts marketing copy for the hero, feature cards, content sections, benefits, illustrative stories, metrics and closing call to action.
- [ ] Configure the shared Blade solution shell with martial arts SEO, signup state, image URLs and React entry.
- [ ] Run the feature test and confirm the server contract passes once the React entry exists.

### Task 3: React page and product previews

**Files:**
- Create: `resources/js/marketing-martial-arts/MartialArtsPage.jsx`
- Create: `resources/js/marketing-martial-arts/ProductPreviews.jsx`
- Create: `resources/js/marketing-martial-arts/index.jsx`
- Modify: `vite.config.js`

- [ ] Build the page from static, module-level content and direct imports, using the shared page mount and combat-sports style contract.
- [ ] Add martial arts dashboard, chart, timetable filters, booking confirmation, student messages and package examples.
- [ ] Register the Vite entry and confirm the production build succeeds.

### Task 4: Martial arts photography

**Files:**
- Create: `public/images/solutions/martial-arts/class-booking.webp`
- Create: `public/images/solutions/martial-arts/student-experience.webp`
- Create: `public/images/solutions/martial-arts/martial-arts-training.webp`
- Create: `public/images/solutions/martial-arts/README.md`

- [ ] Generate three photorealistic, diverse martial arts academy scenes with composition suited to their page panels.
- [ ] Inspect the outputs, save selected assets in the project, and document that they were generated for this page.

### Task 5: Browser verification and delivery

**Files:**
- Verify all files above.

- [ ] Run the focused PHPUnit test, view/i18n checks, Vite build and diff checks.
- [ ] Inspect desktop and mobile layouts for overflow, broken images, controls, links and console errors.
- [ ] Commit the complete implementation and push `master`.
- [ ] Confirm the remote branch contains the commit and monitor the deployment workflow.
