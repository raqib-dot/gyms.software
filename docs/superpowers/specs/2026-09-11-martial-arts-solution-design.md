# Martial Arts Solution Page Design

## Goal

Add a public martial arts gym marketing page at `/en/solutions/mixed-martial-arts-mma-gym-software`, following the supplied mockup and speaking directly to martial arts academy owners.

## Page design

The page uses the same light, blue, dashboard-led visual system as the boxing and fitness solution pages. It opens with a martial-arts-specific value proposition, interactive sample dashboard and booking confirmation, followed by seven capability cards. Four paired content sections cover operations, bookings, student engagement and payments. Benefits, illustrative academy stories and metrics, and a photographic closing call to action complete the page.

The page will use original, photorealistic martial arts images without embedded text or logos. UI product previews remain deterministic React/CSS so text is accessible and responsive.

## Architecture

- A dedicated `marketing-martial-arts` React entry owns the page and sample product data.
- The established boxing marketing stylesheet supplies the shared combat-sports layout; the new page uses the same stable class contract rather than duplicating the stylesheet.
- A Blade view supplies localized copy, URLs, signup state, image URLs, metadata and a server fallback through `marketing.solution-page`.
- Laravel routes provide localized and unprefixed URLs, navigation services provide footer and mega-menu links, and the sitemap publishes every supported locale.

## Content

Copy targets mixed martial arts, Brazilian jiu-jitsu, karate, kickboxing, Muay Thai, taekwondo and multi-discipline academies. It focuses on class scheduling, belt and grade progression, instructor management, student attendance, family-friendly booking, memberships, class packs, recurring payments, and retention.

Testimonials and performance figures are explicitly presented as illustrative examples, avoiding unsupported customer claims.

## Responsive and accessible behavior

The page inherits the homepage typography and outer width rules. Desktop uses the mockup's split panels and dashboard composition; tablet and mobile stack sections and preserve readable type. Interactive chart and timetable controls use native form controls and buttons, tables retain captions, images have descriptive alt text, and the no-JavaScript fallback exposes the same core copy and links.

## Verification

- Feature tests cover routes, canonical data, localized footer and mega-menu links, sitemap entry, copy, React mount payload, and closed-signup escaping.
- The Vite production build must include the new entry.
- Browser checks cover desktop and mobile rendering, overflow, links, controls, image loading, and console errors.
