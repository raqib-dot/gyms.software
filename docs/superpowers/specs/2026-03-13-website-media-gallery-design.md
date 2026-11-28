# Website Media Gallery Design

**Sub-project:** Tenant website media catalog and owner-side image management

**Goal:** Expand `/settings/website` into a feature-rich media studio that lets gym owners choose from locally bundled premade images or reusable uploaded images for every editable website image slot, with instant preview updates and explicit final save.

## Scope

In scope:
- a shipped local image catalog sourced from Pexels and Unsplash
- richer website image management inside `/settings/website`
- support for all editable public website image slots, not only hero images
- per-gym reusable uploaded media library
- live preview updates without autosaving
- final explicit save through the website settings form
- slot-aware recommended images, larger library browsing, and upload staging
- local-only serving of all public and settings images
- manifest-driven source attribution and asset metadata

Out of scope:
- image cropping UI
- focal point editing
- external hotlinked image URLs
- page-builder style layout changes
- bulk asset lifecycle tooling beyond reset/remove/reassign

## Validated Decisions

- Use a `curated catalog + reusable gym media library` architecture.
- Gallery layout direction is a `dedicated media drawer` inside `/settings/website`.
- The gallery must cover `all editable images on the page`, not only current hero slots.
- The owner experience must use `live preview first, explicit save second`.
- Gym uploads should become part of a `reusable media library per gym`.
- Each slot should surface `3 recommended picks first`, with access to a broader local library behind filters.
- No hotlinking. All shipped and uploaded assets must be stored and referenced locally.

## Current State

Today the website settings screen supports:
- template selection
- brand colors
- publish status
- hero copy editing for `home`, `classes`, `memberships`, and `contact`
- one upload field per page hero image

Current website image persistence is limited to:
- `settings.website.images.{page}.hero.{path,url}`

Current template media metadata is limited to:
- `hero_image_path`
- `preview_image_path`

This is not sufficient for a broader image system, reusable uploads, or richer owner browsing.

## Architecture

The feature should introduce three media layers.

### 1. Shipped Media Catalog

A bundled, local image catalog shipped with the application.

Responsibilities:
- hold all premade assets used by templates and settings previews
- describe which templates, pages, and slots each asset is suitable for
- provide `recommended` assets per slot
- keep attribution metadata for internal settings use

Storage:
- local files under a public app-controlled path such as:
  - `public/images/website-gallery/{template_key}/...`

Data source:
- manually curated downloads from Pexels and Unsplash
- source URLs and photographer metadata stored in a manifest only
- public pages and settings UI render local asset paths exclusively

### 2. Gym Media Library

A reusable per-gym library of uploaded images.

Responsibilities:
- store owner-uploaded media for reuse across multiple website slots
- expose uploaded images inside the settings gallery under `Your Library`
- keep upload metadata for filtering and assignment

Storage:
- physical files under:
  - `storage/app/public/website/{gym_id}/library/...`
- metadata stored in tenant settings or a dedicated structured store attached to website settings

### 3. Website Media Assignments

The final saved mapping from `slot_id` to asset choice.

Responsibilities:
- persist which image each slot should render
- support either shipped catalog assets or gym-library assets
- fall back to template defaults when no override exists

## Slot Registry

Move from page-only hero images to a formal image slot registry.

Each editable slot must have a code-defined definition with:
- `id`
- `page`
- `label`
- `description`
- `ratio`
- `template_keys`
- `default_asset_id`
- `recommended_asset_ids`
- `preview_context`

Example slot ids:
- `home.hero.primary`
- `home.story.secondary`
- `home.memberships.feature`
- `classes.hero.primary`
- `classes.schedule.support`
- `memberships.hero.primary`
- `memberships.feature.secondary`
- `contact.hero.primary`
- `contact.visit.secondary`

The slot registry should live in the website support layer alongside template registry logic, not in Blade templates.

## Owner Experience

The website settings page should gain a richer `Website Media Studio` section.

### Layout

Left column:
- page and slot navigator
- grouped by `Home`, `Classes`, `Memberships`, `Contact`
- every slot shows status:
  - `Default`
  - `Premade selected`
  - `Custom upload`
  - dirty/unsaved indicator when changed in the current session

Center panel:
- large preview for the currently selected slot
- slot details:
  - label
  - usage description
  - required/suggested ratio
  - where the slot appears on the public page
- quick actions:
  - `Reset to template default`
  - `Remove override`
  - `Apply recommended`

Right drawer:
- `Recommended`
  - three strongest curated assets for the selected template/slot
- `Premade Library`
  - larger local catalog with filtering
- `Your Library`
  - per-gym uploaded reusable assets
- `Upload`
  - upload dropzone and file picker

### Interaction Model

- Clicking an asset updates the center preview immediately.
- Preview changes do not persist until the owner clicks `Save website settings`.
- Uploads should appear in the session immediately and become assignable without waiting for final save.
- Slot-level dirty state must remain visible while the owner moves around the page/slot navigator.
- Unsaved changes should survive slot switching during the same page session.
- Leaving with unsaved changes should warn the owner.

### Recommended Enhancements

- show source badge and photographer attribution inside the settings drawer only
- show filter chips for orientation, mood, template, and source
- support `apply to similar slots` where helpful later, but not required for the first pass
- show clear fallback messaging so owners know whether they are seeing template default or an override

## Data Model

### Shipped Catalog Manifest

Create a broader catalog manifest, replacing the current simple single-source manifest.

Suggested path:
- `docs/website-assets/catalog-manifest.json`

Each asset record should include:
- `id`
- `source` (`pexels` or `unsplash`)
- `source_url`
- `photographer`
- `photographer_url`
- `local_path`
- `width`
- `height`
- `orientation`
- `tags`
- `template_keys`
- `pages`
- `slots`
- `recommended_for`

### Website Settings Structure

Recommended shape:

```php
settings.website.media = [
    'assignments' => [
        'home.hero.primary' => [
            'type' => 'catalog',
            'asset_id' => 'functional-home-hero-02',
            'path' => '/images/website-gallery/functional/home-hero-02.jpg',
            'url' => '/images/website-gallery/functional/home-hero-02.jpg',
        ],
    ],
    'library' => [
        [
            'id' => 'lib_01...',
            'path' => 'website/123/library/custom-hero.jpg',
            'url' => '/storage/website/123/library/custom-hero.jpg',
            'original_name' => 'club-hero.jpg',
            'mime_type' => 'image/jpeg',
            'width' => 2400,
            'height' => 1350,
            'orientation' => 'landscape',
            'uploaded_at' => '2026-03-13T10:00:00Z',
        ],
    ],
];
```

### Staged Upload State

Do not persist staged uploads into tenant settings immediately.

Instead:
- upload staged files into a temporary website media staging area
- return a session-scoped token plus preview metadata
- promote staged uploads into the permanent gym library only when the owner clicks save

## Save Flow

Use `live preview + explicit save` with temporary upload staging.

### Premade Asset Selection

- owner selects an image from `Recommended` or `Premade Library`
- preview updates instantly in the browser
- slot becomes dirty in client state
- no persistence until final save

### Upload Flow

- owner uploads an image from the `Upload` tab
- backend stores it in temporary staging immediately
- UI receives temporary preview URL and metadata
- staged upload appears in `Your Library` for this editing session
- owner can assign that staged asset to multiple slots before saving
- final `Save website settings` promotes the staged upload into the permanent gym library and persists slot assignments

### Save Submission

The existing website settings save endpoint remains the authoritative commit point.

On save:
- persist all pending slot assignments
- promote staged uploads into the gym’s permanent reusable library
- merge with existing website settings for copy/colors/pages
- remove/replace assignments as requested by the owner

## Backend Endpoints

Recommended endpoint set:
- `GET /settings/website/media/catalog`
  - slot-aware premade assets and recommendations
- `GET /settings/website/media/library`
  - current gym reusable uploads
- `POST /settings/website/media/stage`
  - temporary upload for immediate preview and assignment
- `DELETE /settings/website/media/stage/{token}`
  - cleanup abandoned staged uploads
- existing `PUT /settings/website`
  - final persistence of settings + media assignments + staged upload promotion

## Registry And Rendering Changes

### Template Registry / Website Support

Expand the website support layer to expose:
- image slot definitions
- per-template recommended asset mappings
- local catalog asset metadata

### Website Settings Controller

Expand current normalization logic from page-only hero images to:
- full slot assignment normalization
- permanent gym library metadata merge
- staged upload promotion at save time

### Website View Model Builder

Public rendering should resolve each slot like this:
1. tenant media assignment for the slot
2. slot default asset from the template registry/catalog
3. no external URL fallback

This keeps public views simple and avoids special-case Blade logic.

## Asset Sourcing Plan

Per theme, curate at least `12 shipped images`:
- 3 hero-capable wides
- 3 classes/programming images
- 3 membership/lifestyle images
- 3 contact/location/arrival images

Across 6 templates this yields a meaningful bundled catalog while still being manageable.

All shipped assets must:
- be downloaded locally
- be referenced by local app paths only
- have attribution metadata in the manifest
- never expose source-hosted URLs in public pages or settings previews

## Validation And Error Handling

### Upload Validation

Validate:
- mime type
- file size
- image readability
- allowed image dimensions/orientation if necessary

Capture:
- width
- height
- mime type
- orientation

Reject:
- unsupported file types
- broken images
- oversized uploads beyond the configured limits

### Save Validation

Validate:
- assignment slot ids exist in the slot registry
- catalog asset ids exist in the local catalog
- gym library asset ids belong to the current gym
- staged tokens belong to the current gym/session

### Fallback Behavior

If a slot assignment is invalid or missing:
- fall back to slot default asset
- never break public rendering
- never attempt external remote images

## Testing

Add coverage for:
- slot registry exposure
- catalog manifest loading and local-only asset policy
- website settings page rendering the richer media studio structure
- staged upload endpoint behavior
- gym library persistence on final save
- slot assignment persistence and merge behavior
- preview data resolution using assigned asset vs default fallback
- public page rendering with assigned local assets
- no hotlinked Pexels/Unsplash URLs in settings or public pages

Browser verification should cover:
- selecting a premade asset updates preview immediately without save
- uploading an asset adds it to the current session library immediately
- switching slots preserves unsaved preview choices
- clicking final save persists those choices
- revisiting settings shows the saved assignments and library assets

## Why This Design

This design solves the actual product request rather than incrementally decorating the current upload form.

It gives you:
- a premium owner-facing image management experience
- reusable local uploads per gym
- richer bundled image choices for every template and slot
- safer live preview behavior without accidental autosave
- a clean local-only media model for public rendering

It also scales beyond the current four hero images without collapsing the settings page into a brittle page builder.
