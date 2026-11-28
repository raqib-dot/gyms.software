# MailCast Partner Specification

Prepared for: MailCast product and engineering  
Prepared by: Clickshow Ltd  
Date: April 13, 2026

## Purpose

This document defines the MailCast capabilities and implementation work required for Clickshow Ltd's ongoing enterprise use of MailCast inside `gym-software`.

This is not a speculative wishlist. These are the concrete integration gaps currently forcing us to add workarounds, reimport logic, and template simplification on our side.

## Executive Summary

MailCast is now embedded as the required visual editor for:

- gym-level Reach templates
- platform-level Reach templates
- platform-level Reach campaigns
- gym onboarding template bootstrapping

The current integration works, but only by routing everything through HTML import and then compensating in our own code for fidelity issues, merge-tag corruption, stale design recovery, and non-deterministic block conversion.

The biggest gap is simple:

- we need MailCast-native template and campaign design APIs
- we need merge-tag-safe round-tripping
- we need reliable block preservation without depending on lossy HTML import

## Current Integration Footprint

MailCast is part of multiple user flows in our application.

### Active product flows

- Software admins edit platform email templates in MailCast.
- Software admins create and edit platform campaigns in MailCast.
- Gym owners edit gym-specific Reach templates in MailCast.
- New gyms are provisioned with MailCast workspaces and preloaded templates at signup.
- Existing gyms can be synced with starter and automation templates through MailCast.

### Current MailCast surfaces we depend on

- Embedded editor script: `/build/editor/embed.js`
- Workspace provisioning: `POST /api/platform/workspaces`
- Editor token exchange: `POST /api/editor/auth/token`
- HTML import: `POST /api/editor/templates/import-html`

### Relevant integration points in our codebase

- [app/Services/MailcastService.php](/c:/Users/Saqi/Desktop/GitHub%20Projects/gym-software/app/Services/MailcastService.php)
- [app/Services/ReachMailcastSetupService.php](/c:/Users/Saqi/Desktop/GitHub%20Projects/gym-software/app/Services/ReachMailcastSetupService.php)
- [app/Http/Controllers/Reach/TemplateController.php](/c:/Users/Saqi/Desktop/GitHub%20Projects/gym-software/app/Http/Controllers/Reach/TemplateController.php)
- [app/Http/Controllers/Admin/AdminReachTemplateController.php](/c:/Users/Saqi/Desktop/GitHub%20Projects/gym-software/app/Http/Controllers/Admin/AdminReachTemplateController.php)
- [app/Http/Controllers/Admin/AdminReachCampaignController.php](/c:/Users/Saqi/Desktop/GitHub%20Projects/gym-software/app/Http/Controllers/Admin/AdminReachCampaignController.php)
- [resources/views/reach/templates/partials/mailcast-script.blade.php](/c:/Users/Saqi/Desktop/GitHub%20Projects/gym-software/resources/views/reach/templates/partials/mailcast-script.blade.php)
- [app/Services/ReachEmailTemplateLibrary.php](/c:/Users/Saqi/Desktop/GitHub%20Projects/gym-software/app/Services/ReachEmailTemplateLibrary.php)
- [tests/Feature/MailcastIntegrationTest.php](/c:/Users/Saqi/Desktop/GitHub%20Projects/gym-software/tests/Feature/MailcastIntegrationTest.php)

## What We Are Currently Forced To Do On Our Side

These are real workarounds already implemented by Clickshow because MailCast currently does not provide the required contract or import reliability.

- Replace merge tags with preview values before HTML import, then restore the original tokens back into stored design JSON after import.
- Detect URL-encoded placeholders inside imported MailCast design JSON and force a full reimport when they appear.
- Rebuild starter templates into simplified inline-safe markup purely to improve block conversion in MailCast.
- Strip hidden preheader content from MailCast-facing template versions because the importer may surface it as visible body content.
- Detect legacy and broken default templates and automatically replace them with refreshed HTML so the editor becomes usable again.
- Normalize multiple possible response shapes for workspace creation because the API may return different token and ID keys.
- Normalize multiple possible response shapes for editor token issuance.
- Maintain fallback behavior so template HTML is still safe even if MailCast fails to restore the saved design.

These workarounds are proof that the integration contract is currently too weak for enterprise use.

## Root Causes

The current pain points are driven by a few underlying platform gaps.

- HTML import is our only way to seed editable designs.
- HTML import is not reliable enough for complex email layouts and hidden preheaders.
- Merge tags are not a first-class concept in the MailCast data model.
- We do not have a stable public design JSON contract for blocks, rows, and schema versions.
- We do not have native APIs to create, update, duplicate, and fetch templates or campaigns as editable design JSON.
- We do not have import diagnostics that tell us which parts of the HTML became native blocks and which parts degraded into custom HTML or visible junk.

## Required Deliverables From MailCast

The following items are the required MailCast work for Clickshow's enterprise use.

## Priority P0: Mandatory Platform Work

### 1. Native Design JSON API For Templates And Campaigns

#### Requirement

MailCast must provide supported APIs to create, update, fetch, duplicate, and export templates and campaigns as native editable design JSON.

#### Minimum capability

- Create a template directly from MailCast-native design JSON.
- Update an existing template directly from MailCast-native design JSON.
- Fetch a template's canonical design JSON.
- Duplicate an existing template.
- Create a campaign from an existing template or design JSON.
- Fetch rendered HTML from the saved design without losing block editability.

#### Why this is mandatory

Today we are forced to push HTML into `import-html` and hope MailCast reconstructs editable blocks from it. That is the wrong integration surface for a system that depends on reliable block editing.

#### Acceptance criteria

- Clickshow can create a starter template without calling `import-html`.
- A saved template reopens with the exact same block structure it was created with.
- A create, fetch, update, fetch round-trip preserves the same block tree and merge tags.
- Campaigns can be seeded from templates without degrading into custom HTML blobs.

### 2. Stable Documented Design Schema And Versioning Policy

#### Requirement

MailCast must provide a stable, documented schema for its native design JSON, with a clear versioning and backward-compatibility policy.

#### Minimum capability

- Official documentation for rows, blocks, settings, styles, and supported field types.
- A documented schema version value in API responses.
- A migration policy for any schema changes.
- Advance notice for breaking changes.

#### Why this is mandatory

Without this, even if a JSON API exists, we still cannot safely build or maintain native templates against it.

#### Acceptance criteria

- We can validate a MailCast design payload against a documented schema.
- A schema version is present and documented.
- MailCast commits to compatibility or migration behavior across schema versions.

### 3. Batch Workspace Seeding And Cross-Workspace Template Duplication

#### Requirement

MailCast must support efficient workspace bootstrapping and template duplication across workspaces.

#### Minimum capability

- Batch create or seed multiple templates in one request.
- Duplicate a template from one workspace to another.
- Optionally seed a new workspace from a master template pack.

#### Why this is mandatory

We provision MailCast workspaces per gym and preload starter and automation templates. Doing this one HTML import at a time is slow, fragile, and creates unnecessary failure points during signup and onboarding.

#### Acceptance criteria

- A new gym workspace can be provisioned and seeded from a template pack in a single workflow.
- We can copy approved default templates from a platform workspace to gym workspaces without converting them through HTML.
- A batch response clearly indicates per-template success and failure.

### 4. First-Class Merge Tag Support

#### Requirement

MailCast must treat merge tags as first-class content tokens, not as plain text that may be rewritten, encoded, or normalized unpredictably.

#### Minimum capability

- Preserve merge tags exactly in text nodes.
- Preserve merge tags exactly inside `href` attributes.
- Preserve merge tags exactly inside `src` attributes.
- Preserve merge tags exactly inside inline style values such as colors and backgrounds.
- Preserve merge tags exactly in alt text, title text, button URLs, and metadata fields.
- Support merge tags that are previewable and merge tags that should remain raw.

#### Why this is mandatory

We use tags such as `{{billing_url}}`, `{{gym_logo_url}}`, `{{accent_color}}`, `{{owner_first_name}}`, and more. We have already had to implement token hydration and restoration logic to prevent MailCast import from producing broken URLs or encoded placeholders.

#### Acceptance criteria

- Import plus save plus reopen plus export preserves merge tags byte-for-byte.
- No `%7B%7B...%7D%7D` encoding appears in design JSON or exported HTML unless it existed in the original source.
- Preview values can be shown in the editor without permanently replacing the stored tokens.

### 5. First-Class Hidden Preheader Support

#### Requirement

MailCast must provide a dedicated hidden preheader field or block type that does not render as visible body content in the editor or exported email.

#### Why this is mandatory

We had to remove preheaders from some MailCast-facing templates because they were being surfaced as visible text blocks and disrupting the layout.

#### Acceptance criteria

- Preheader content is editable in MailCast.
- Preheader content remains hidden in the final email body.
- Preheader content does not become the first visible text block after import.

### 6. Deterministic Import Fidelity For Email Layouts

#### Requirement

If `import-html` remains part of the platform, MailCast must make it deterministic and reliable for standard email-safe layouts.

#### Minimum capability

- Preserve colored header sections as editable rows or sections.
- Preserve notice panels, buttons, dividers, images, and lists as native blocks when the structure is compatible.
- Avoid collapsing a valid layout into one large custom HTML area unless absolutely necessary.
- Handle table-based email markup and inline styles consistently.

#### Why this is mandatory

Several templates became only partially block-editable or visually flattened after import, even though the source HTML was valid and email-safe.

#### Acceptance criteria

- The same HTML imported twice produces the same block structure.
- Supported structures do not randomly degrade into custom HTML.
- A simple branded card email with header, image, text, buttons, and list imports as separate editable blocks.

### 7. Import Diagnostics And Conversion Reports

#### Requirement

MailCast must return structured diagnostics from HTML import.

#### Minimum capability

- Which elements became native blocks.
- Which elements became custom HTML.
- Which elements were dropped.
- Which tokens or attributes were rewritten.
- Which unsupported constructs caused fallback behavior.

#### Why this is mandatory

Right now we can only detect failures after rendering the result in the editor. That is too late and too expensive for a production integration.

#### Acceptance criteria

- The import response includes machine-readable diagnostics.
- Diagnostics identify fallbacks, dropped nodes, and rewritten attributes.
- We can use diagnostics in our own logs and tests.

## Priority P1: Strongly Recommended Product And API Work

### 8. Block Locking And Protected Regions

#### Requirement

MailCast should support lockable sections, rows, or blocks so system templates can remain structurally safe while still allowing content editing.

#### Use cases

- protect compliance footers
- protect branded headers
- protect system-required CTAs
- allow admins to edit copy without damaging layout

#### Acceptance criteria

- Locked sections cannot be structurally deleted or broken by regular editors.
- Editable fields inside a locked layout remain editable if configured that way.

### 9. Template Variables Or Theme Tokens

#### Requirement

MailCast should support reusable design tokens or theme variables for values such as brand color, logo, button style, and base typography.

#### Why this matters

Some of our placeholders are really theme variables rather than content variables. Treating them as first-class design variables would reduce the need to place merge tags inside style values.

#### Acceptance criteria

- Variables can be referenced in style-aware fields.
- Variables can be previewed without losing their raw stored identifiers.

### 10. Revision History And Version Recovery

#### Requirement

MailCast should support version history, rollback, and revision metadata for templates and campaigns.

#### Why this matters

When imports degrade unexpectedly or users save accidental structural changes, we need a fast recovery path without recreating templates manually.

#### Acceptance criteria

- Revisions can be listed.
- A previous revision can be restored.
- Revisions include timestamps and editor identity where available.

### 11. Idempotent Workspace APIs And Better Admin Retrieval

#### Requirement

Workspace APIs should support idempotent create-or-get behavior and predictable retrieval by slug or external key.

#### Why this matters

We currently provision workspaces during signup and onboarding and would benefit from fewer race conditions and fewer custom retries.

#### Acceptance criteria

- Repeated requests for the same workspace do not create duplicates.
- Workspace lookup by slug or external reference is supported.
- The response shape is stable and documented.

### 12. Template-To-Campaign Native Duplication

#### Requirement

MailCast should support creating a campaign directly from an existing template or design object without a lossy reimport step.

#### Acceptance criteria

- A platform template can be cloned into a campaign with block fidelity preserved.
- Merge tags and editable structure survive the duplication unchanged.

## Priority P2: Enterprise Quality-Of-Life Improvements

### 13. Sandbox Or Staging Environment

#### Requirement

MailCast should provide a staging or sandbox environment with safe test tokens and isolated workspaces.

#### Why this matters

We need to validate imports, schema changes, and provisioning behavior without touching production workspaces.

### 14. Webhooks And Lifecycle Events

#### Requirement

MailCast should emit webhooks or callback events for key document lifecycle actions.

#### Suggested events

- template saved
- template published
- campaign saved
- campaign published
- import completed
- import completed with warnings

### 15. Auditability

#### Requirement

MailCast should expose edit metadata for enterprise support and debugging.

#### Suggested capability

- last edited at
- last edited by
- source of creation
- import source
- schema version

## API Contract Improvements We Expect

These are specific contract qualities we expect from MailCast going forward.

- Stable response shapes for workspace creation.
- Stable response shapes for editor token issuance.
- Stable error format with `code`, `message`, and structured `details`.
- Clear token TTL and refresh behavior.
- Explicit rate-limit headers.
- Explicit schema version in document payloads.
- Machine-readable import warnings.

## Example Capability Set We Want MailCast To Provide

The exact route names are negotiable. The capabilities are not.

- `POST /api/editor/templates`
- `GET /api/editor/templates/{id}`
- `PUT /api/editor/templates/{id}`
- `POST /api/editor/templates/{id}/duplicate`
- `POST /api/editor/campaigns`
- `GET /api/editor/campaigns/{id}`
- `PUT /api/editor/campaigns/{id}`
- `POST /api/editor/workspaces/{id}/seed-templates`
- `POST /api/editor/templates/import-html`
- `GET /api/editor/schema`
- `GET /api/editor/template-revisions/{id}`

## Acceptance Test Scenarios MailCast Should Be Able To Pass

### Scenario 1: Native starter template creation

- Clickshow submits MailCast-native design JSON for a default template.
- MailCast stores it.
- MailCast returns canonical design JSON.
- The template opens in the editor with the same block structure.

### Scenario 2: Merge-tag-safe round trip

- Template contains `{{billing_url}}`, `{{gym_logo_url}}`, `{{accent_color}}`, and `{{owner_first_name}}`.
- Template is saved, reopened, duplicated, and exported.
- All tokens remain intact and unencoded.

### Scenario 3: Hidden preheader support

- Template includes preheader text.
- Preheader is editable.
- Preheader is not shown as a visible content block.

### Scenario 4: Gym workspace bootstrap

- A new workspace is created for a gym.
- A starter template pack is seeded into that workspace.
- The seeded templates remain block-editable without HTML reimport.

### Scenario 5: Template to campaign duplication

- A platform template is promoted into a campaign.
- The campaign opens with the same block structure and tokens intact.

## Business Impact For Clickshow

Without the work above, Clickshow must continue to spend engineering time on issues that should be handled by the editor platform itself.

Current impact includes:

- extra engineering effort to maintain MailCast-specific workarounds
- brittle onboarding flows for new gym workspaces
- template regressions caused by import fidelity changes
- slower support cycles when a template imports incorrectly
- unnecessary QA burden for templates that should be stable system assets

## Requested Delivery Priority

If MailCast wants to make the partnership materially stronger, the order of work should be:

1. Native design JSON API
2. Stable schema and versioning documentation
3. Batch workspace seeding and cross-workspace duplication
4. Merge-tag-safe handling
5. Hidden preheader support
6. Deterministic import diagnostics
7. Locking, revisions, sandbox, and audit improvements

## Internal Clickshow Notes

The current integration already proves demand and usage. These asks are justified by production code and production user flows, not by hypothetical future plans.

Key current evidence inside our app includes:

- per-gym workspace provisioning during onboarding
- platform workspace provisioning for admin content
- starter and automation template syncing
- custom merge-tag hydration and restoration logic
- reimport logic for corrupted or degraded MailCast designs
- template rebuild work performed purely to accommodate MailCast import behavior

This specification should be used as the basis for a direct product and engineering conversation with the MailCast team.
