# Tenant Website Fitness Brand Redesign Design

**Date:** 2026-03-13

**Sub-project:** Tenant public website redesign and holding-page upgrade

**Goal:** Refactor the tenant-facing gym website templates into six distinct premium fitness-brand experiences, add structured owner controls for text and page imagery, and replace the holding page with a shared quiet-luxury launch screen.

## Scope

This spec covers:

- six redesigned tenant website templates for:
  - boutique hotel gyms
  - combat gyms
  - functional fitness gyms
  - strength training gyms
  - wellness gyms
  - yoga gyms
- template-specific public pages for:
  - `home`
  - `classes`
  - `memberships`
  - `contact`
- one shared premium holding page used while the website is in draft mode
- structured owner-side editing for copy and images on any public page
- local template imagery sourced from Pexels and served from app-controlled assets only
- a Tailwind- and Blade-component-driven refactor of the tenant public presentation layer

## Out Of Scope

This spec does not include:

- a drag-and-drop page builder
- arbitrary custom pages
- freeform layout editing by gym owners
- changes to checkout/payment business logic beyond presentation integration
- changes to member portal or dashboard features
- replacing existing gym/class/membership source models with a new CMS database

## Approved Product Rules

The following rules are approved:

- Keep the six public template categories fixed to:
  - boutique hotel gyms
  - combat
  - functional
  - strength training gyms
  - wellness gyms
  - yoga gyms
- Every public page must be template-specific, not just the homepage.
- Use one shared holding page for all gyms.
- Owner controls must stay structured, not builder-style.
- Gym owners must be able to customize text and change images on any page.
- Template images must be sourced from Pexels, downloaded locally, and linked from local assets only.
- The public memberships page must show all plans marked as visible on the website, not just a limited subset.
- The redesign must move away from generic SaaS layouts toward premium consumer-facing fitness-brand presentation.

## Visual Direction

All six templates should sit under a shared premium umbrella, but each one must feel meaningfully different in composition, tone, and pacing.

### Boutique Hotel Gyms

- hospitality-forward premium aesthetic
- high-contrast luxury with editorial rhythm
- facility, amenities, and club-access framing
- membership tiers positioned as elevated access

### Combat

- disciplined, poster-like energy
- harder contrast and sharper geometry
- training programs and coaches framed with fight-camp intensity
- direct, high-impact visual hierarchy

### Functional

- community-first performance brand
- coached, event-driven, momentum-heavy layout
- scorecard, challenge, and schedule-forward storytelling
- denser motion and more obvious energy shifts between sections

### Strength Training Gyms

- industrial, heavy, progress-oriented visual language
- oversized typography and dense stat framing
- barbell and performance imagery
- premium but serious rather than hospitality-led

### Wellness Gyms

- quiet luxury
- trust-first composition with controlled whitespace
- editorial restraint and recovery/service storytelling
- softer neutral surfaces with upscale spa-club cues

### Yoga Gyms

- airy, ritual-led presentation
- more spacious than wellness and less overtly luxurious
- intentional pacing, calm section transitions, and teacher/practice-led storytelling
- elegant minimal cards and softer motion

### Shared Holding Page

- one shared premium “coming soon” page for all gyms
- quiet-luxury aesthetic
- centered card/stationery composition
- neutral palette such as off-white, warm gray, or deep charcoal
- `grid-rows-[auto_1fr_auto]` page structure so the footer remains anchored cleanly
- main heading:
  - `The new home of [Gym Name]`
- supporting copy:
  - `Something powerful is moving. We'll be ready for you soon.`

## UX Goals

### Typography

- Use a bold modern sans-serif for headings with tight tracking and premium impact.
- Use a highly legible body font with generous line height.
- Use fluid typography so headings scale dramatically on desktop and remain controlled on mobile.
- Preserve template quality by keeping font choices template-defined rather than owner-editable.

### Hero Sections

- Every template uses a high-impact hero.
- Heroes should be full-bleed media sections or equivalent immersive compositions rather than boxed cards.
- Dark overlay + white type should be used where appropriate for contrast-heavy templates.
- Lighter templates may use atmospheric light treatments while maintaining premium contrast and readability.

### Section Rhythm

- Use zebra section transitions between dark and light surfaces where it helps the brand energy.
- Avoid flat single-tone page runs.
- Section ordering and pacing should vary by template rather than repeating the same SaaS section stack.

### Cards And Interaction

- Replace generic bordered cards with:
  - stark premium blocks
  - glassmorphism where appropriate
  - deep shadow cards
  - gradient or glow treatments for emphasis
- Recommended membership plans should use:
  - floating badge
  - gradient border or glow treatment
  - stronger scale-on-hover behavior
- Scroll reveal and hover motion should be subtle and premium, not busy.

## Page-by-Page Experience

### Home

- Each template gets a bespoke home composition.
- The page should foreground the brand’s strongest differentiators:
  - amenities for boutique hotel gyms
  - disciplines and coaches for combat
  - schedule/community momentum for functional
  - measurable progress and performance proof for strength
  - recovery/services for wellness
  - practice styles and teacher philosophy for yoga

### Classes

- Mobile uses a horizontal-scroll calendar/day rail with stacked cards.
- Desktop uses a denser multi-column schedule grid.
- The layout should feel modern and operational rather than like a plain list.
- Template variants should adjust the framing and secondary details without changing the underlying schedule data source.

### Memberships

- The memberships page must show every plan marked as visible on the website.
- Recommended plans should visually pop with premium emphasis.
- Plans should be framed around access, coaching, perks, and training rhythm instead of flat pricing tables.
- The design may feature a highlighted plan, but all visible plans must still render.

### Contact

- Contact pages should feel like part of the brand, not a fallback utility screen.
- Boutique hotel gym and wellness contact pages should feel concierge-like.
- Combat and functional contact pages should feel more direct and operational.
- Location, opening rhythm, arrival information, and trust cues should be integrated into the page storytelling.

## Architecture

### Shared Engine, Distinct Page Compositions

The approved approach is:

- one shared content and rendering engine
- one normalized website view model
- fixed layouts
- distinct page compositions for every template and every public page

This provides meaningful differentiation without introducing a page-builder maintenance problem.

### Template Registry

`WebsiteTemplateRegistry` should become the declarative source of truth for:

- template identity and labels
- preview assets
- default copy
- default local image assets
- template views for each supported page
- section definitions
- editable field schema per page/section
- visual token defaults such as palette and accent behavior

### Website View Model

`WebsiteViewModelBuilder` should normalize:

- gym identity and branding
- owner overrides
- owner-uploaded image references
- class and schedule data
- membership plan data
- page visibility and availability state
- fallback defaults from the template manifest

Blade views should render from that normalized payload rather than reaching directly into model logic.

### Blade Structure

Keep the public site modular.

Shared Blade components should cover:

- nav
- footer
- section headers
- hero media shells
- schedule rail/grid
- membership cards
- stat bands
- CTA blocks
- media blocks

Template-specific views should compose those components differently for each category.

## Owner Editing Model

### Editing Philosophy

- fixed layouts
- structured fields
- no drag-and-drop builder

Gym owners should be able to edit copy and imagery without changing the underlying layout composition.

### Content Shape

Owner-editable settings should be stored under `settings.website.content.*` or an equivalent structured namespace inside `settings.website.*`.

The content model should support fields such as:

- hero heading
- hero subheading
- CTA labels and links
- small feature lists
- section headings and body copy
- badges/eyebrows
- image slots for any public page section

The model should remain manifest-driven so the settings UI can be rendered from template definitions rather than hardcoded form sprawl.

### Images

- Each editable media slot should have a local fallback template image.
- Owners can replace any defined page image slot.
- Runtime rendering must always serve local files only.
- All media should use consistent aspect ratios and `object-cover` behavior.

### Brand Controls

Allow structured brand color customization through CSS variables:

- primary
- secondary
- accent/glow
- surface/text variants as derived tokens

This allows gyms to swap core brand emphasis without destabilizing layout quality.

## Rendering And Styling Stack

### Tailwind 4 Direction

The redesigned public templates should lean on Tailwind utilities and variables rather than large bespoke inline CSS blocks wherever practical.

Use:

- CSS variables for theme tokens
- fluid sizing for display typography
- color-aware glow and shadow utilities
- consistent responsive spacing and aspect ratios

### Layout Standards

- use full-bleed media where appropriate
- rely on `object-cover` and stable aspect ratios for owner-uploaded and template images
- ensure strong desktop and mobile presentation
- keep the holding page vertically and horizontally centered with a professional footer lock

## Data Rules

### Membership Plans

- The public memberships page must include all plans marked visible on the website.
- Do not artificially cap the list to three for the memberships page.
- A smaller homepage preview may be acceptable, but the dedicated memberships page must remain complete.

### Classes

- Classes data should come from existing visible/active classes and upcoming schedules.
- If classes are unavailable, the template should degrade gracefully instead of rendering empty schedule scaffolding.

### Contact

- Contact sections should render only when supporting data exists.
- Missing data should remove unsupported blocks rather than producing broken placeholders.

## Media Policy

This is a hard implementation rule:

- source template imagery from Pexels
- download the selected images into local project/public assets
- do not hotlink Pexels or third-party CDN images in rendered output
- keep an internal manifest of selected images and source attribution for maintenance

Recommended asset groups:

- template hero image
- template preview image
- per-page fallback imagery for classes, memberships, contact, or secondary home sections where needed

## Validation And Error Handling

- blank owner fields should fall back to polished template defaults
- invalid or missing image overrides should fall back to local template assets
- disabled or unavailable public pages should disappear from navigation and return `404`
- the published/draft switch should continue to govern website vs holding-page rendering
- no missing optional data should break page rendering

## Testing Expectations

Add automated coverage for:

- template registry resolution
- settings persistence for structured content and brand tokens
- public page visibility rules
- owner override merge behavior
- image fallback behavior
- membership visibility behavior, including the requirement that all visible website plans appear on the memberships page
- published site vs holding page behavior

Add manual/browser verification for:

- each template page on desktop and mobile widths
- visual schedule behavior on mobile and desktop
- local image rendering
- motion polish and hover states
- holding page layout stability with minimal data
