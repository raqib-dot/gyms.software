# Tenant Website Template Gallery Design

**Date:** 2026-03-10

**Sub-project:** Tenant website templates and owner-side website configuration

**Goal:** Build a full multi-template public website system for tenant gyms, with modern polished designs, owner-side template/configuration controls, and data-driven public pages rendered from the existing gym platform models.

## Scope

This spec covers:

- a shared public-website rendering engine on tenant hosts
- a six-template gallery for different fitness business types
- owner-side website configuration under gym settings
- light marketing overrides on top of existing gym/class/membership/contact data
- module-aware public pages such as home, classes, memberships, and contact
- local-first template photography and media policy

## Out Of Scope

This spec does not include:

- a freeform page builder
- drag/drop section editing
- arbitrary custom pages
- per-template CMS schemas
- member portal/dashboard features under `/member/*`
- booking, billing, renewal, or messaging flows inside the public website

## Approved Product Rules

The following rules are approved:

- The tenant website remains public-only at the root host.
- Template content is primarily auto-populated from existing data.
- Owner controls are limited to light marketing overrides, page toggles, template selection, and publish state.
- The first release should ship a full gallery, not a single template.
- The first release should include six distinct template families:
  - strength/bodybuilding gym
  - boutique class studio
  - yoga/pilates studio
  - functional fitness / CrossFit-style box
  - boxing or martial arts gym
  - premium wellness club
- The designs must feel modern and highly polished, not generic placeholders.
- Template imagery must be downloaded from Pexels and served locally. No hotlinking is allowed for gallery previews or public template assets.

## Core Product Model

### Shared Website Engine

The gallery should not create six unrelated implementations. Instead:

- one shared website data contract powers all templates
- one template registry maps `template_key` to:
  - visual metadata
  - supported pages
  - supported section variants
  - default copy/media tokens
  - module requirements

This keeps the system scalable and avoids turning template work into six separate mini-products.

### Primary Data Sources

Public website content should be assembled from existing platform entities wherever possible:

- `Gym`
  - name
  - logo
  - description
  - primary/secondary colors
  - phone/email
  - website
  - address
  - opening hours
- `GymClass` and upcoming `ClassSchedule`
  - featured classes
  - classes page content
  - schedule snippets
- `MembershipPlan`
  - visible public plans for memberships/packages pages
- `gyms.settings.website.*`
  - template choice
  - publish state
  - page toggles
  - light override content

The default should be “existing data first, override only where needed.”

## Owner Experience

Owner configuration should live under the existing gym settings area as a new website section.

Recommended structure:

- `Template`
  - template gallery
  - preview cards
  - desktop/mobile preview states
  - category tags such as `Classes-first`, `Membership-led`, `Calm`, `High energy`
- `Content`
  - hero heading
  - hero subheading
  - CTA label
  - intro/supporting marketing copy
  - feature highlight cards
  - social links
  - hero media override
- `Pages`
  - page visibility toggles for `home`, `classes`, `memberships`, `contact`
  - toggle availability should respect enabled modules and available data
- `Publish`
  - `draft` vs `published`
  - preview information
  - validation warnings for missing public data

This is intentionally not a page builder. It is a structured website configurator.

## Website Configuration Model

Website settings should continue to live inside `gyms.settings.website.*`.

Recommended structure:

```php
settings.website = [
    'status' => 'draft|published',
    'template_key' => 'strength-iron-house',
    'pages' => [
        'home' => ['enabled' => true],
        'classes' => ['enabled' => true],
        'memberships' => ['enabled' => true],
        'contact' => ['enabled' => true],
    ],
    'overrides' => [
        'hero' => [
            'heading' => '...',
            'subheading' => '...',
            'cta_label' => '...',
            'hero_image_path' => '...',
        ],
        'intro' => [
            'title' => '...',
            'body' => '...',
        ],
        'highlights' => [
            ['title' => '...', 'body' => '...'],
        ],
        'social' => [
            'instagram_url' => '...',
            'facebook_url' => '...',
        ],
    ],
];
```

The keys should be shared across templates wherever possible. Templates may interpret the same data differently, but they should not require isolated schemas.

## Rendering Architecture

### Website View Model

Introduce a dedicated website view-model builder that normalizes public website data into one payload.

Responsibilities:

- collect gym profile and branding
- resolve template configuration
- resolve public membership plans
- resolve public class summaries and upcoming schedule
- resolve contact/location/hours details
- merge template defaults with owner overrides
- expose module/data availability flags for page gating

Templates should render from this view model rather than reading Eloquent models directly.

### Template Registry

Introduce a template registry responsible for:

- listing all available templates for the owner gallery
- mapping `template_key` to Blade views/partials
- exposing template metadata for previews and settings UI
- exposing recommended fallback assets/default copy

This keeps template selection declarative and makes later additions predictable.

### Public Page Routing Rules

Public tenant pages should expand from the host-aware root to include:

- `/`
- `/classes`
- `/memberships`
- `/contact`

Rules:

- page route availability depends on:
  - website module entitlement
  - website publish state
  - page enabled toggle
  - required data/module availability
- pages missing required data should not render empty scaffolding
- hidden/disabled pages should disappear from navigation and return `404` directly

## Template Families

Each template should have a distinct visual language, not just color swaps.

### 1. Strength / Bodybuilding

- dense, bold, high-contrast hero
- strong typography
- performance-first blocks
- dramatic imagery and aggressive callouts

### 2. Boutique Class Studio

- campaign-style layout
- schedule-first content hierarchy
- premium editorial feel
- social-proof and class rhythm emphasis

### 3. Yoga / Pilates

- calmer pacing
- more whitespace
- softer gradients and restrained typography
- trust, routine, and wellbeing cues

### 4. Functional Fitness

- energetic community-led composition
- event/coaching emphasis
- stronger use of badges, metrics, and upcoming sessions

### 5. Boxing / Martial Arts

- punchy hero composition
- program/training block focus
- sharper contrast and stronger framing

### 6. Premium Wellness Club

- luxury-leaning restraint
- elevated spacing and typography
- hospitality and trust cues

All six templates should feel production-ready and premium enough to sell the website module.

## Asset Policy

This is a hard rule for implementation:

- Do not hotlink Pexels or any third-party image CDN in template previews or public templates.
- Curated stock images may be sourced from Pexels, but they must be downloaded and stored locally.
- Runtime rendering must serve local files only.

Recommended asset split:

- shipped template/gallery assets:
  - versioned in the app under a local static asset directory
- tenant-uploaded overrides:
  - stored in app-managed media storage and served locally

Recommended supporting metadata:

- keep a local manifest of source URLs/photographer attribution for internal reference and future maintenance

## Design Quality Bar

The template gallery should not collapse into average SaaS design.

Required quality bar:

- clear visual differentiation between the six templates
- intentional typography choices
- modern color systems and gradients
- strong mobile layouts, not desktop-only compositions
- high-quality imagery and editorial hierarchy
- polished loading and hover states where relevant

The gallery itself should also feel premium. Owners should be able to believe the website module is a sellable product from the settings experience alone.

## Data And Module Awareness

Public sections must be aware of product/module state:

- classes content appears only when classes are enabled and visible class data exists
- memberships content appears only when visible public membership plans exist
- contact page appears only when there is enough contact/location data to be useful

Templates may vary layout and emphasis, but they must all obey the same availability logic.

## Testing Strategy

Coverage for this phase should include:

- template registry resolution
- tenant root and public-page rendering by template key
- page visibility behavior when modules/data are unavailable
- owner settings persistence under `settings.website.*`
- gallery availability only when website entitlement is enabled
- draft vs published rendering behavior
- local asset references for shipped template imagery

## Delivery Sequence

This sub-project should be implemented in this order:

1. shared website view model + template registry foundation
2. template gallery metadata + owner settings UI
3. public rendering for core pages
4. module-aware page gating
5. local template asset integration and regression coverage

## Success Criteria

This phase is successful when:

- a website-enabled tenant can choose from six polished templates
- the selected template renders at the tenant root and public page routes
- the site is largely auto-populated from existing gym/platform data
- owners can apply light marketing overrides without a builder
- gallery previews and public templates use local assets only
- template selection and rendering feel cohesive enough to support selling the website module as a package feature
