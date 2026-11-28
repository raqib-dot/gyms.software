# Marketing UI Kit — gyms.software

Recreations of the public marketing pages from `resources/views/welcome.blade.php` and `resources/views/marketing/*`. Dark/blue surfaces, big gradient headlines, glass cards, atmospheric radial auras.

## Components

- `TopNav.jsx` — sticky glass nav with theme toggle and scroll detection
- `Hero.jsx` — eyebrow + gradient H1 + lede + dual CTA + trust strip + laptop frame
- `OutcomesStrip.jsx` — 4-up outcomes bar with accent-tile icons (the band under the hero)
- `PlatformCards.jsx` — three dark "module" tiles (Members · Classes · Reach) selling the platform breadth
- `IntegrationStrip.jsx` — partner-logo wall on a glass capsule
- `TouchpointsSection.jsx` — photo card paired with feature list (kiosk · CRM · billing · classes)
- `FinalCTA.jsx` — oversized blue-glow card with a single primary CTA
- `Footer.jsx` — sitemap + locale picker + small legal print

## How to run
Open `index.html`. Theme toggle in the top-right flips dark ↔ light. Hover any card to feel the lift / glow / border-shift transition.

## What this kit is NOT
A production rebuild. Components are cosmetic recreations meant to be cut-paste into new designs — they intentionally omit the i18n routing, the language picker, and the schema.org JSON-LD blocks that live in the real Blade templates.
