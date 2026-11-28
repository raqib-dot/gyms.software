# Resources Pages Plan — 2026-09-14

## Goal
Build out the full Resources section of the marketing site, link every page in the
header mega-menu + footer, and ground all factual claims in live 2025–2026 sources
(verified 2026-09-14) instead of stale data (e.g. the old "71% retention" IHRSA 2015
figure, 2019-era global club counts).

## Current state
- `/resources` hub exists (`marketing.resources`) but only links to contact/pricing/features/signup.
- FooterNavigation placeholders (`/#`): Help Center, Blog, About.
- HeaderNavigation mega-menu pulls from FooterNavigation, so fixing footer links fixes the menu.
- Shell translations for "Help Center", "Blog", "About" already exist in all 16 locales.

## Information architecture (new routes, master + localized)
| Path | Route name | View |
|---|---|---|
| `/resources` | `resources(.localized)` | `marketing.resources` (updated hub) |
| `/resources/help-center` | `resources.help-center(.localized)` | `marketing.help-center` |
| `/resources/blog` | `resources.blog(.localized)` | `marketing.blog.index` |
| `/resources/blog/uk-fitness-market-2026` | `resources.blog.uk-fitness-market-2026(.localized)` | `marketing.blog.uk-fitness-market-2026` |
| `/resources/blog/member-retention-benchmark-2026` | `resources.blog.member-retention-benchmark-2026(.localized)` | `marketing.blog.member-retention-benchmark-2026` |
| `/resources/blog/uk-gym-membership-prices-2026` | `resources.blog.uk-gym-membership-prices-2026(.localized)` | `marketing.blog.uk-gym-membership-prices-2026` |
| `/resources/about` | `resources.about(.localized)` | `marketing.about` |

All master routes get `route.surface:master`; localized routes go inside the
existing localized group in `routes/web.php`. Sitemap `$localizedPageBuilders`
gets an entry per page.

## Verified live facts to use (all re-verified 2026-09-14)
- **UK market (ukactive UK Health & Fitness Market Report 2026, Apr 2026)**: record 12.2M
  members = 18% of over-16s (14.6% 2022 → 18.0% 2025); 679M visits in 2025 (+10% YoY),
  nearly 2× the 383M GP visits; membership income £5.0bn → £5.7bn (+14%); 5,842 clubs (+4.2%);
  £7.5bn social value. UK is Europe's largest market (€6.7bn revenue — EuropeActive/Deloitte
  EHFMR 2026, Apr 2026).
- **Europe (EuropeActive/Deloitte EHFMR 2026, Apr 2026)**: 75.5M members (+5.8%),
  €39.1bn revenue (+9.1%), 67,515 clubs.
- **Global (HFA 2025 Global Report, Aug 2025)**: memberships +6% YoY, revenue +8%,
  facilities +4%; 91% of operators expect further revenue gains in 2025.
- **Retention (HFA 2025 Fitness Industry Benchmarking Report, Nov 2025; 175 companies,
  17k+ facilities, 27 countries)**: average annual retention 66.4% — 1 in 3 members cancels
  yearly. The old 71.4% figure is 2015 IHRSA data — stale, do not use. Median revenue
  +9.9%, EBITDA margin 23.6%.
- **Pricing (Leisure DB State of the UK Fitness Industry Report 2025, Jun 2025, data to
  Mar 2025)**: average UK private-sector membership £48.45/mo; independent £43.12;
  multi-site £53.51; low-cost £25.78 (first time above £25); London £76.26;
  7,202 gyms / 11.5M members / £6.5bn value / 16.6% penetration (note: different
  methodology to ukactive's club count — cite source when quoting).
- **Payments (GoCardless, vendor data)**: recurring card payments fail 3–5%/mo;
  Direct Debit 97.3–99.5% success; ~30–40% of subscription churn is involuntary.
- **Consumer trends (ClassPass 2025 Look Back, Dec 2025)**: reservations +36% YoY;
  Pilates #1 for 3rd year (+66%); strength +27%; gym time +51%; recovery +155%.
  HFA 2025: 42% of club floor space now strength training. The Gym Group Gen Z Pulse
  (Sep 2025): Gen Z monthly fitness spend £48.81 (+17% YoY); 73% work out 2×+/week.
- **Software market (Market Research Future, Aug 2026)**: gym management software
  $11.57bn (2025) → $63.94bn by 2035 (18.64% CAGR); alternate estimate Data Bridge
  $16.55bn (2023) → $32.75bn by 2031 (8.9% CAGR) — quote as a range, attribute firm.
- Do NOT quote: app-booking share %, contactless-entry adoption %, "5–25× cheaper to
  retain" (no verifiable primary source), worldwide gym/member absolute counts (2019-era).

## Page plans
1. **Resources hub (update)** — keep featured walkthrough + trial CTA; replace the
   action grid with links to all resource pages: Help Center, Blog, Customer Stories,
   FAQs (pricing#faq), About, Pricing. Breadcrumb JSON-LD unchanged.
2. **Help Center** — support hub: category grid (Getting started, Billing & Direct
   Debit, Access control & hardware, Member app, Classes & bookings, Data & security),
   each with 3–5 disclosure Q&As; escalate-to-contact CTA. FAQPage JSON-LD.
3. **Blog index** — "The Gym Owner's Briefing": featured article + article cards with
   date/read-time; every article labelled "Data verified <date>". CollectionPage +
   ItemList JSON-LD.
4. **Three launch articles** (BlogPosting JSON-LD, sources cited at bottom with
   publisher + report name + date):
   - *UK fitness market 2026: 12.2 million members, 679 million visits* (ukactive).
   - *The member-retention benchmark moved: 66.4%, not 71%* (HFA Benchmarking 2025).
   - *What UK gyms charge in 2026: £48.45 average, low-cost above £25* (Leisure DB + GoCardless payment-failure angle).
5. **About** — company page: what the platform is (UK-built, master/tenant self-hosted
   architecture angle kept light), principles (honest pricing £9.99 trial, no lock-in,
   hardware-agnostic), market context strip using ukactive/HFA facts, contact CTA.

## Wiring
- `app/Support/Marketing/FooterNavigation.php`: replace the 3 placeholders with real routes.
- `routes/web.php`: 7 new master routes + 7 localized routes + 7 sitemap entries.
- Icons already mapped in HeaderNavigation (`book`, `article`, `building`).

## Tests
- Extend `MarketingNavigationPagesTest` (200 + headline per new page).
- Extend `SitemapAndRobotsTest` (`<loc>` assertions).
- New `tests/Feature/MarketingResourcesPagesTest.php` following `GymSolutionsPageTest`:
  route names, `route.surface:master` middleware, FooterNavigation hrefs, rendered
  copy (withVite off), and key live-fact figures present on the pages.

## Conventions
Family A standalone blades (clone `customers.blade.php` head block verbatim): LocaleResolver
header, canonical + hreflang alternates, `<x-seo-meta>` (auto-appends ` | Gyms Software`),
bunny fonts, `marketing.partials.page-styles`, `@vite`, pinned Alpine 3.14.8 SRI tag,
`body.gs-page.mk-shell`, navigation/footer includes, `$activeNav = 'resources'`.
Body copy hardcoded English (nav chrome translated via marketing-shell). Reuse
`public/assets/images/**` photography and `images/og/resources.jpg` for OG.
