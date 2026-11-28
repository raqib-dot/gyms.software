# Contract: Public Marketing Routes

The big-bang implementation must preserve these route contracts.

## Routes

| Route | View or Controller | Expected Result |
|-------|--------------------|-----------------|
| `/` | `TenantWebsiteController::root` on admin/master surface | Marketing homepage renders |
| `/{locale}` | `TenantWebsiteController::root` on admin/master surface | Localized marketing homepage renders |
| `/features` | `marketing.features` | Feature page renders |
| `/{locale}/features` | `marketing.features` | Localized feature page renders |
| `/solutions` | `marketing.solutions` | Solutions page renders |
| `/{locale}/solutions` | `marketing.solutions` | Localized solutions page renders |
| `/customers` | `marketing.customers` | Customer proof page renders |
| `/{locale}/customers` | `marketing.customers` | Localized customer proof page renders |
| `/resources` | `marketing.resources` | Resources page renders |
| `/{locale}/resources` | `marketing.resources` | Localized resources page renders |
| `/resources/help-center` | `marketing.help-center` | Help Center page renders |
| `/{locale}/resources/help-center` | `marketing.help-center` | Localized Help Center page renders |
| `/resources/blog` | `marketing.blog.index` | Blog index page renders |
| `/{locale}/resources/blog` | `marketing.blog.index` | Localized blog index page renders |
| `/resources/blog/uk-fitness-market-2026` | `marketing.blog.uk-fitness-market-2026` | UK fitness market 2026 article renders |
| `/{locale}/resources/blog/uk-fitness-market-2026` | `marketing.blog.uk-fitness-market-2026` | Localized UK fitness market 2026 article renders |
| `/resources/blog/member-retention-benchmark-2026` | `marketing.blog.member-retention-benchmark-2026` | Member-retention benchmark article renders |
| `/{locale}/resources/blog/member-retention-benchmark-2026` | `marketing.blog.member-retention-benchmark-2026` | Localized member-retention benchmark article renders |
| `/resources/blog/uk-gym-membership-prices-2026` | `marketing.blog.uk-gym-membership-prices-2026` | UK gym membership prices 2026 article renders |
| `/{locale}/resources/blog/uk-gym-membership-prices-2026` | `marketing.blog.uk-gym-membership-prices-2026` | Localized UK gym membership prices 2026 article renders |
| `/resources/about` | `marketing.about` | About page renders |
| `/{locale}/resources/about` | `marketing.about` | Localized About page renders |
| `/pricing` | `plans` | Pricing page renders |
| `/{locale}/pricing` | `plans` | Localized pricing page renders |
| `/plans` | redirect | Redirects to `/pricing` |

## Preserved Behaviors

- Guest marketing navigation links to `route('gym.login')` for login.
- Guest marketing navigation links to `route('register')` for trial signup.
- Authenticated gym owners see only the dashboard CTA in the marketing navigation.
- Page order remains Solutions, Features, Pricing, Customers, Resources.
- Canonical and alternate URLs remain available for localized pages.
- Sitemap includes localized marketing pages.
- Pricing keeps backend package and add-on values.
- `/design-system/` remains unserved publicly.

## Failure Conditions

- Any marketing route returns 500.
- Any route imports or serves files from `resources/design-system/`.
- Pricing loses backend-driven package data.
- Mobile pages show horizontal overflow at 390px.
- Theme toggle changes markup without synchronizing `gs-light` and `data-theme`.
