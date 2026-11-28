# Gyms Software Pro Logo Placement Design

## Goal

Apply the supplied Gyms Software Pro logo variants consistently across platform-owned public pages, authentication pages, and backend pages without changing tenant branding.

## Logo Rule

Only two platform logo assets are used:

- `public/images/gymsoftwarepro.png` on light or neutral backgrounds.
- `public/images/gymsoftwarepro-white.png` on dark backgrounds and blue backgrounds.

`public/images/gymsoftwarepro-black.png` remains an available source asset but is not used by platform-owned pages. Legacy platform logo assets are not used as fallbacks.

## Scope

The rule applies to every Gyms Software Pro-owned logo shown in:

- Public marketing, maintenance, holding, and other unauthenticated platform pages.
- Login, registration, guest, and tenant-login pages.
- Authenticated backend navigation, sidebars, footers, and related platform chrome.
- Platform-owned kiosk, email, PDF, SEO, and fallback contexts where the same brand logo is rendered.

Tenant-uploaded gym logos and customer media remain unchanged. When a page intentionally displays a tenant gym's logo, that logo continues to take precedence. Only the platform fallback follows the Gyms Software Pro rule.

## Implementation Approach

Update each existing platform-logo consumer to use the context-appropriate asset. Direct asset references are retained because the application renders logos through several independent systems, including Blade, React, controllers, email embedding, and PDF generation; a shared web component would not cover all of them.

Existing dimensions and surrounding layout remain unchanged unless they distort the supplied logo. Logo images retain their natural aspect ratio using an automatic width or height as appropriate.

## Verification

Verification will confirm:

- Light and neutral platform contexts use `gymsoftwarepro.png`.
- Dark and blue platform contexts use `gymsoftwarepro-white.png`.
- No platform-owned consumer uses `gymsoftwarepro-black.png` or a legacy platform logo path.
- Tenant-logo paths and tenant media references are unchanged.
- Relevant automated tests pass.
- The frontend production build succeeds.
- Static reference searches and `git diff --check` report no unexpected or malformed changes.

## Out of Scope

- Replacing or recoloring tenant-uploaded logos.
- Editing the supplied image bytes.
- Redesigning page layouts, typography, spacing, or themes.
- Introducing automatic CSS filtering or runtime background-color detection.
