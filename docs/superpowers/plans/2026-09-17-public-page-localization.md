# Public Page Localization Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Finish the public marketing site localization so every in-scope unprefixed URL redirects to a locale-prefixed page, every catalogue has exact key parity across all 17 locales, and automated tests prove redirects, parity, and no English leakage.

**Architecture:** Server-side locale resolution (existing `App\Services\LocaleResolver`) + locale-prefixed routes (already registered for every in-scope page). This plan closes the remaining gaps: 20 unprefixed master-host GET routes that still serve content directly instead of redirecting, 25 missing `pricing-page.php` `addons.*` keys (plus 20 stale keys) in all 16 non-English locales, and two small SEO metadata items.

**Tech Stack:** Laravel 12 (PHP 8.4), Blade, PHPUnit via `php artisan test`, Vite (npm).

## Global Constraints

- Work happens in the worktree `E:\GitHub Projects\gym-software\.worktrees\public-page-localization` on branch `codex/public-page-localization`. All paths below are relative to that root.
- PHP binary: `/c/tools/php84/php.exe` (plain `php` is NOT on PATH in Git Bash). Composer: `/c/ProgramData/ComposerSetup/bin/composer` (needs `export PATH="/c/tools/php84:$PATH"` first). npm: `export PATH="$PATH:/c/Program Files/nodejs"` first. `vendor/` and `.env` are already installed/copied in the worktree.
- Run tests with: `/c/tools/php84/php.exe artisan test <path>` from the worktree root.
- Supported locales (17): `en, es, pt_BR, fr, de, it, nl, ar, ja, ko, zh_CN, zh_TW, hi, th, vi, id, ms`. URL segments lowercase with dashes (`pt_BR` → `pt-br`).
- Product names, plan names (Basic/Scale/Pro), currency codes, prices, URLs, technical identifiers (`QR`, `RFID`, `BYOD`, `POS`, `Android`, `iOS`, `FreePBX`), and `:placeholder` tokens are NEVER translated or altered.
- Automatic country/browser locale guesses are never persisted to session/cookie (already shipped in `fb836e25`). Do not regress this.
- Public legal, contact, login, registration, and authenticated pages are OUT of scope. Do not add translations or change routes for `legal/privacy.blade.php`, `legal/terms.blade.php`, `legal/acceptable-use.blade.php` — their hardcoded English is accepted by the spec.
- POST endpoints and file-download endpoints keep existing behavior; only GET pages redirect.
- Redirects must stay same-host route redirects (`redirect()->route(...)`, HTTP 302 — matching the existing `/solutions/*` closures). Never redirect to a user-supplied URL.
- DB-driven plan names/descriptions on the pricing page stay as-is (spec: plan names remain unchanged).

---

### Task 1: Redirect the remaining unprefixed master marketing GET routes to their localized counterparts

**Files:**
- Modify: `routes/web.php:163` (`/solutions`), `:204-214` (`/features` + 9 feature details), `:220-223` (`/pricing`, `/customers`, `/resources`, `/resources/help-center`), `:225` (`/resources/downloads` GET index only — NOT the POST/download routes in the same group), `:233-237` (`/resources/blog`, 3 articles, `/resources/about`), `:238-240` (`/plans` currently redirects to the UNPREFIXED `pricing` route — bug)
- Test: `tests/Feature/MarketingUnprefixedRedirectTest.php` (create)

**Interfaces:**
- Consumes: existing localized route names `solutions.localized`, `features.localized`, `features.membership-management.localized`, `features.branded-mobile-app.localized`, `features.class-scheduling.localized`, `features.member-crm.localized`, `features.staff-management.localized`, `features.access-control.localized`, `features.billing-and-payments.localized`, `features.reports.localized`, `features.multi-location.localized`, `pricing.localized`, `customers.localized`, `resources.localized`, `resources.help-center.localized`, `resources.downloads.localized`, `resources.blog.localized`, `resources.blog.uk-fitness-market-2026.localized`, `resources.blog.member-retention-benchmark-2026.localized`, `resources.blog.uk-gym-membership-prices-2026.localized`, `resources.about.localized` (all registered at `routes/web.php:246-294`).
- Produces: unchanged route names for the unprefixed routes (`solutions`, `features`, `features.*`, `pricing`, `customers`, `resources*`, `plans`) — `App\Support\Marketing\LocaleNavigation` and existing tests reference these names.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/MarketingUnprefixedRedirectTest.php`:

```php
<?php

namespace Tests\Feature;

use Tests\TestCase;

class MarketingUnprefixedRedirectTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['security.proxy.trust_cloudflare_headers' => true]);
        // CF-IPCountry only counts on a request from a Cloudflare edge.
        $this->withServerVariables(['REMOTE_ADDR' => '172.68.10.11']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unprefixedMarketingPages(): array
    {
        return [
            'solutions index' => ['/solutions', '/{locale}/solutions'],
            'features index' => ['/features', '/{locale}/features'],
            'feature membership' => ['/features/membership-management-software', '/{locale}/features/membership-management-software'],
            'feature app' => ['/features/branded-mobile-app', '/{locale}/features/branded-mobile-app'],
            'feature scheduling' => ['/features/class-scheduling', '/{locale}/features/class-scheduling'],
            'feature crm' => ['/features/member-crm', '/{locale}/features/member-crm'],
            'feature staff' => ['/features/staff-management', '/{locale}/features/staff-management'],
            'feature access' => ['/features/cloud-access-control', '/{locale}/features/cloud-access-control'],
            'feature billing' => ['/features/billing-and-payments', '/{locale}/features/billing-and-payments'],
            'feature reports' => ['/features/reports', '/{locale}/features/reports'],
            'feature multi-location' => ['/features/multi-location', '/{locale}/features/multi-location'],
            'pricing' => ['/pricing', '/{locale}/pricing'],
            'customers' => ['/customers', '/{locale}/customers'],
            'resources' => ['/resources', '/{locale}/resources'],
            'help center' => ['/resources/help-center', '/{locale}/resources/help-center'],
            'downloads' => ['/resources/downloads', '/{locale}/resources/downloads'],
            'blog' => ['/resources/blog', '/{locale}/resources/blog'],
            'article market' => ['/resources/blog/uk-fitness-market-2026', '/{locale}/resources/blog/uk-fitness-market-2026'],
            'article retention' => ['/resources/blog/member-retention-benchmark-2026', '/{locale}/resources/blog/member-retention-benchmark-2026'],
            'article prices' => ['/resources/blog/uk-gym-membership-prices-2026', '/{locale}/resources/blog/uk-gym-membership-prices-2026'],
            'about' => ['/resources/about', '/{locale}/resources/about'],
            'legacy plans' => ['/plans', '/{locale}/pricing'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unprefixedMarketingPages')]
    public function test_unprefixed_marketing_get_redirects_to_fallback_locale_prefix(string $path, string $target): void
    {
        $response = $this->get($path);

        $response->assertRedirect(str_replace('{locale}', 'en', $target));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unprefixedMarketingPages')]
    public function test_unprefixed_marketing_get_redirects_to_country_mapped_locale(string $path, string $target): void
    {
        $response = $this->withHeader('CF-IPCountry', 'ES')->get($path);

        $response->assertRedirect(str_replace('{locale}', 'es', $target));
    }

    public function test_pricing_redirect_preserves_safe_query_parameters(): void
    {
        $response = $this->get('/pricing?currency=EUR&utm_source=share');

        $response->assertRedirect('/en/pricing?currency=EUR&utm_source=share');
    }

    public function test_redirect_query_parameters_cannot_override_the_locale_segment(): void
    {
        $response = $this->get('/pricing?locale=zz&currency=EUR');

        $response->assertRedirect('/en/pricing?currency=EUR');
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `/c/tools/php84/php.exe artisan test tests/Feature/MarketingUnprefixedRedirectTest.php`
Expected: FAIL — most unprefixed routes return 200 instead of a redirect (`/solutions`, `/features`, `/pricing`, etc.), and `/plans` redirects to `/pricing` instead of `/en/pricing`.

- [ ] **Step 3: Implement the redirects**

In `routes/web.php`, immediately ABOVE the `/solutions` route (line 163), add the shared factory:

```php
// Unprefixed master marketing pages exist only as entry points: redirect to
// the locale-prefixed canonical URL, keeping safe query params (currency,
// tracking) but never letting the query override the locale segment.
$redirectToLocalizedMarketingPage = static function (string $localizedRouteName): Closure {
    return static function (Request $request) use ($localizedRouteName) {
        $query = \Illuminate\Support\Arr::except($request->query(), ['locale', '_token']);

        return redirect()->route($localizedRouteName, array_merge(
            ['locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale())],
            $query
        ));
    };
};
```

`Closure` and `Request` are already imported or resolvable in this file — check the `use` block at the top of `routes/web.php`; add `use Closure;` and `use Illuminate\Http\Request;` only if absent (`LocaleResolver` is already imported at line 113).

Then replace each `Route::view(...)` with a `Route::get(...)` using the factory, keeping the existing `->middleware('route.surface:master')->name(...)` exactly as-is. Concretely:

- Line 163 `/solutions` → `Route::get('/solutions', $redirectToLocalizedMarketingPage('solutions.localized'))->middleware('route.surface:master')->name('solutions');`
- Line 204 `/features` → factory with `features.localized`, name `features`
- Lines 206-214 feature details → factories with `features.membership-management.localized`, `features.branded-mobile-app.localized`, `features.class-scheduling.localized`, `features.member-crm.localized`, `features.staff-management.localized`, `features.access-control.localized`, `features.billing-and-payments.localized`, `features.reports.localized`, `features.multi-location.localized`; keep each existing route name unchanged
- Line 220 `/pricing` → `pricing.localized`, name `pricing`
- Line 221 `/customers` → `customers.localized`, name `customers`
- Line 222 `/resources` → `resources.localized`, name `resources`
- Line 223 `/resources/help-center` → `resources.help-center.localized`, name `resources.help-center`
- Line 225 `/resources/downloads` — replace ONLY this GET inside the `ProtectKioskDownloads` group with `Route::get('/resources/downloads', $redirectToLocalizedMarketingPage('resources.downloads.localized'))->name('resources.downloads');` (the group's middleware array still applies). Leave the POST unlock/lock and the two file-download routes untouched. NOTE: `resources.downloads.localized` is conditionally registered (routes/web.php:275). If `Route::has('resources.downloads.localized')` is false at runtime the redirect would throw — verify how the condition is evaluated; if it depends on config that is off in production, instead point the redirect at `resources.downloads.localized` only when registered and otherwise keep serving the controller. Check `routes/web.php:274-278` and keep behavior safe.
- Line 233 `/resources/blog` → `resources.blog.localized`, name `resources.blog`
- Lines 234-236 articles → `resources.blog.uk-fitness-market-2026.localized`, `resources.blog.member-retention-benchmark-2026.localized`, `resources.blog.uk-gym-membership-prices-2026.localized`; names unchanged
- Line 237 `/resources/about` → `resources.about.localized`, name `resources.about`
- Lines 238-240 `/plans` → change `redirect()->route('pricing')` to the factory: `Route::get('/plans', $redirectToLocalizedMarketingPage('pricing.localized'))->middleware('route.surface:master')->name('plans');`

- [ ] **Step 4: Run test to verify it passes**

Run: `/c/tools/php84/php.exe artisan test tests/Feature/MarketingUnprefixedRedirectTest.php`
Expected: PASS (46 tests)

- [ ] **Step 5: Run neighboring regression tests**

Run: `/c/tools/php84/php.exe artisan test tests/Feature/LocaleSelectionTest.php tests/Feature/MarketingLocaleNavigationTest.php tests/Feature/PublicSeoMetaTagsTest.php tests/Feature/MarketingNavigationPagesTest.php tests/Feature/MarketingResourcesPagesTest.php tests/Feature/TenantHostRoutingTest.php`
Expected: PASS, except the known pre-existing failure `LocaleSelectionTest::test_marketing_home_page_renders_translated_content_for_selected_locale` (missing Spanish marketing string, fails on unmodified master too — do not chase it). If any OTHER test expected a 200 from an unprefixed route, update that test to expect the redirect (the redirect is the spec'd behavior).

- [ ] **Step 6: Commit**

```bash
git add routes/web.php tests/Feature/MarketingUnprefixedRedirectTest.php
git commit -m "Redirect unprefixed master marketing pages to locale-prefixed URLs"
```

---

### Task 2: Pricing add-on catalogue translations — es, pt_BR, fr, de

**Files:**
- Modify: `lang/es/pricing-page.php`, `lang/pt_BR/pricing-page.php`, `lang/fr/pricing-page.php`, `lang/de/pricing-page.php`
- Test: `tests/Feature/MarketingTranslationCoverageTest.php` (existing, no edits)

**Interfaces:**
- Consumes: nothing from other tasks.
- Produces: `pricing-page.php` key parity for these 4 locales; `PricingPageLocalizationTest` and `plans.blade.php` / `pricing-react-props.blade.php` consume keys like `pricing-page.addons.section_heading`.

**Context:** The English `addons` section of `lang/en/pricing-page.php` has 41 keys; the 16 non-English files are each missing exactly these 25 (English source text, translate per locale):

| Key | English |
|---|---|
| `addons.section_eyebrow` | `Add-ons` |
| `addons.section_heading` | `Extend your gym with add-ons` |
| `addons.section_description` | `Optional extras that bolt onto any plan — billed monthly or yearly, in your currency.` |
| `addons.kiosk_yearly_label` | `:price/year/kiosk` |
| `addons.price_monthly` | `:price/month` |
| `addons.price_yearly` | `:price/year` |
| `addons.yearly_label` | `Add-on - :price/year` |
| `addons.mobile_yearly_label` | `Available as add-on for :price/year` |
| `addons.api_addon_label` | `Available as an add-on` |
| `addons.website_title` | `Your own domain + Pick a design` |
| `addons.website_copy` | `Your gym website on your own domain, built from a design you pick.` |
| `addons.website_badge` | `Works with every plan` |
| `addons.qr_title` | `QR Access` |
| `addons.qr_copy` | `Members check in from QR codes on their own device.` |
| `addons.qr_badge` | `BYOD Required` |
| `addons.fingerprint_title` | `Fingerprint Access` |
| `addons.fingerprint_copy` | `Biometric check-in for supported terminals.` |
| `addons.fingerprint_badge` | `Fingerprint Scanner Required + Internet Connection` |
| `addons.rfid_title` | `RFID Access` |
| `addons.rfid_copy` | `Card or fob check-in at the turnstile.` |
| `addons.rfid_badge` | `Internet Required + Custom App` |
| `addons.telephone_title` | `Telephone Management App` |
| `addons.telephone_copy` | `Handle calls smarter with member recognition, automatic logging, and lead capture.` |
| `addons.telephone_badge` | `Most Popular` |
| `addons.telephone_note` | `Provisioned manually after purchase` |

Each non-English file also carries exactly 20 stale keys (absent from English) that MUST be deleted: `plans.starter.summary`, `plans.starter.catalogue_summary`, `plans.growth.summary`, `plans.growth.catalogue_summary`, `plans.business.summary`, `plans.business.catalogue_summary`, `addons.calls_label`, `addons.api_label`, `addons.calls_suffix`, `addons.pos_title`, `addons.pos_copy`, `addons.pos_badge`, `addons.calls_title`, `addons.calls_copy`, `addons.calls_badge`, `addons.calls_note`, `addons.api_category`, `addons.api_copy`, `addons.api_badge`, `design.annual_unavailable`.

Translation rules:
- Keep `:price` exactly; keep `QR`, `RFID`, `BYOD`, `POS`, plan names, and the `+` joiners in badge strings (translate the words around them, e.g. German `Fingerprint-Scanner erforderlich + Internetverbindung`).
- REUSE existing translations already in the same file for identical strings: `addons.kiosks_badge` is already `Works with every plan` translated — copy it to `website_badge`. Mirror the existing `addons.monthly_label` (`Add-on - :price/month`) phrasing for `yearly_label`, and `addons.mobile_label` for `mobile_yearly_label`. Match the file's established tone and punctuation.

- [ ] **Step 1: Confirm the failing state**

Run: `/c/tools/php84/php.exe artisan test tests/Feature/MarketingTranslationCoverageTest.php`
Expected: FAIL — parity assertion reports missing `addons.*` keys (and stale extras) for `es`, `pt_BR`, `fr`, `de` (and the other 12 locales, fixed in Tasks 3-5).

- [ ] **Step 2: Translate es, pt_BR, fr, de**

For each of the 4 files: read the file, add the 25 missing keys to the `addons` array with natural marketing translations per the rules above, delete the 20 stale keys. Write fluent, idiomatic marketing copy — you are a native-level speaker of each language. Do not touch any other key.

- [ ] **Step 3: Verify parity for the 4 locales**

Run: `/c/tools/php84/php.exe artisan test tests/Feature/MarketingTranslationCoverageTest.php --filter=test_all_marketing_catalogs_are_complete_in_every_supported_locale`
Expected: still FAIL for the 12 locales owned by Tasks 3-5, but the failure output must no longer mention `es/`, `pt_BR/`, `fr/`, or `de/` pricing-page keys. Also run a direct parity check:

```bash
/c/tools/php84/php.exe -r "
function flat(\$a, \$p='') { \$o=[]; foreach (\$a as \$k=>\$v) { \$key=\$p===''?\$k:\$p.'.'.\$k; if (is_array(\$v)) \$o+=flat(\$v,\$key); else \$o[\$key]=\$v; } return \$o; }
\$en = flat(include 'lang/en/pricing-page.php');
foreach (['es','pt_BR','fr','de'] as \$l) {
    \$t = flat(include \"lang/\$l/pricing-page.php\");
    \$missing = array_diff_key(\$en, \$t); \$stale = array_diff_key(\$t, \$en);
    echo \$l.': missing='.count(\$missing).' stale='.count(\$stale).PHP_EOL;
    foreach (\$missing as \$k=>\$v) echo '  MISSING '.\$k.PHP_EOL;
    foreach (\$stale as \$k=>\$v) echo '  STALE '.\$k.PHP_EOL;
}"
```
Expected: `missing=0 stale=0` for all 4 locales.

- [ ] **Step 4: Commit**

```bash
git add lang/es/pricing-page.php lang/pt_BR/pricing-page.php lang/fr/pricing-page.php lang/de/pricing-page.php
git commit -m "Translate pricing add-on catalogue into es, pt_BR, fr, de"
```

---

### Task 3: Pricing add-on catalogue translations — it, nl, ar, hi

**Files:**
- Modify: `lang/it/pricing-page.php`, `lang/nl/pricing-page.php`, `lang/ar/pricing-page.php`, `lang/hi/pricing-page.php`
- Test: `tests/Feature/MarketingTranslationCoverageTest.php` (existing, no edits)

**Interfaces:** identical to Task 2 (same 25 missing keys, same 20 stale keys, same rules).

- [ ] **Step 1: Translate it, nl, ar, hi**

Same procedure as Task 2 Step 2, for these 4 locales. Arabic: translate normally (RTL rendering is handled by the layout via `dir="rtl"`; do NOT add any direction markers or HTML). Hindi: use Devanagari; keep `:price`, `QR`, `RFID`, `BYOD`, `POS` in Latin script.

- [ ] **Step 2: Verify parity for the 4 locales**

Run the same parity script as Task 2 Step 3 with `['it','nl','ar','hi']`.
Expected: `missing=0 stale=0` for all 4.

- [ ] **Step 3: Commit**

```bash
git add lang/it/pricing-page.php lang/nl/pricing-page.php lang/ar/pricing-page.php lang/hi/pricing-page.php
git commit -m "Translate pricing add-on catalogue into it, nl, ar, hi"
```

---

### Task 4: Pricing add-on catalogue translations — ja, ko, zh_CN, zh_TW

**Files:**
- Modify: `lang/ja/pricing-page.php`, `lang/ko/pricing-page.php`, `lang/zh_CN/pricing-page.php`, `lang/zh_TW/pricing-page.php`
- Test: `tests/Feature/MarketingTranslationCoverageTest.php` (existing, no edits)

**Interfaces:** identical to Task 2 (same 25 missing keys, same 20 stale keys, same rules).

- [ ] **Step 1: Translate ja, ko, zh_CN, zh_TW**

Same procedure as Task 2 Step 2. Keep `:price`, `QR`, `RFID`, `BYOD`, `POS`, `Android`, `iOS` in Latin script. zh_TW uses Traditional characters, zh_CN Simplified — match the existing style of each file.

- [ ] **Step 2: Verify parity for the 4 locales**

Run the parity script with `['ja','ko','zh_CN','zh_TW']`.
Expected: `missing=0 stale=0` for all 4.

- [ ] **Step 3: Commit**

```bash
git add lang/ja/pricing-page.php lang/ko/pricing-page.php lang/zh_CN/pricing-page.php lang/zh_TW/pricing-page.php
git commit -m "Translate pricing add-on catalogue into ja, ko, zh_CN, zh_TW"
```

---

### Task 5: Pricing add-on catalogue translations — th, vi, id, ms + full suite green

**Files:**
- Modify: `lang/th/pricing-page.php`, `lang/vi/pricing-page.php`, `lang/id/pricing-page.php`, `lang/ms/pricing-page.php`
- Test: `tests/Feature/MarketingTranslationCoverageTest.php` (existing, no edits)

**Interfaces:** identical to Task 2 (same 25 missing keys, same 20 stale keys, same rules).

- [ ] **Step 1: Translate th, vi, id, ms**

Same procedure as Task 2 Step 2. Keep `:price`, `QR`, `RFID`, `BYOD`, `POS` in Latin script.

- [ ] **Step 2: Verify the FULL coverage test now passes**

Run: `/c/tools/php84/php.exe artisan test tests/Feature/MarketingTranslationCoverageTest.php`
Expected: PASS (2 tests) — all 16 locales now have exact pricing-page parity.

- [ ] **Step 3: Run the per-page pricing localization regression**

Run: `/c/tools/php84/php.exe artisan test tests/Feature/PricingPageLocalizationTest.php`
Expected: PASS.

- [ ] **Step 4: Commit**

```bash
git add lang/th/pricing-page.php lang/vi/pricing-page.php lang/id/pricing-page.php lang/ms/pricing-page.php
git commit -m "Translate pricing add-on catalogue into th, vi, id, ms"
```

---

### Task 6: SEO metadata completeness (JSON-LD language list + localized layout fallback description)

**Files:**
- Modify: `resources/views/welcome.blade.php` (~line 55, `'availableLanguage' => ['en', 'es', 'pt-BR', 'fr', 'de', 'it', 'nl']` in the Organization JSON-LD)
- Modify: `resources/views/layouts/public.blade.php` (~line 13, hardcoded default description `Gym management software for memberships, classes, check-ins, payments, and reporting.`)
- Modify: `lang/en/marketing.php` and the other 16 `lang/<locale>/marketing.php` — add one key
- Test: `tests/Feature/PublicSeoMetaTagsTest.php` (extend)

**Interfaces:**
- Consumes: `App\Services\LocaleResolver::supportedLocales()` and `toHreflang()`.
- Produces: new catalogue key `marketing.public_layout.default_seo_description` in all 17 locales.

- [ ] **Step 1: Write the failing tests**

Add to `tests/Feature/PublicSeoMetaTagsTest.php`:

```php
public function test_organization_schema_lists_every_supported_locale(): void
{
    app()->setLocale('en');

    $html = view('welcome')->render();

    $resolver = app(\App\Services\LocaleResolver::class);
    foreach ($resolver->supportedLocales() as $locale) {
        $this->assertStringContainsString(
            '"'.$resolver->toHreflang($locale).'"',
            $html,
            'availableLanguage missing '.$locale
        );
    }
}

public function test_public_layout_fallback_description_is_localized(): void
{
    foreach (['en', 'fr', 'ar', 'ja'] as $locale) {
        $value = __('marketing.public_layout.default_seo_description', [], $locale);
        $this->assertIsString($value);
        $this->assertStringNotContainsString('marketing.public_layout', $value, 'missing key for '.$locale);
    }
    $this->assertNotSame(
        __('marketing.public_layout.default_seo_description', [], 'en'),
        __('marketing.public_layout.default_seo_description', [], 'fr')
    );
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `/c/tools/php84/php.exe artisan test tests/Feature/PublicSeoMetaTagsTest.php --filter="test_organization_schema_lists_every_supported_locale|test_public_layout_fallback_description_is_localized"`
Expected: FAIL — `availableLanguage` lacks 10 locales (e.g. `pt-BR` present but `ar`, `hi`, `th`… missing); `marketing.public_layout.default_seo_description` key does not exist.

- [ ] **Step 3: Implement**

In `resources/views/welcome.blade.php`, find the `'availableLanguage' => [...]` line inside the `@php`/JSON-LD block and replace the hardcoded 7-locale array with:

```php
'availableLanguage' => array_map(
    static fn (string $locale): string => app(\App\Services\LocaleResolver::class)->toHreflang($locale),
    app(\App\Services\LocaleResolver::class)->supportedLocales()
),
```

(Adapt to the file's existing style — if the JSON-LD is built in an `@php` array, edit the array; keep the surrounding structure identical.)

In `lang/en/marketing.php`, inside the `public_layout` array, add:

```php
'default_seo_description' => 'Gym management software for memberships, classes, check-ins, payments, and reporting.',
```

Add the equivalent translated key to the `public_layout` array of each other locale's `marketing.php` (es, pt_BR, fr, de, it, nl, ar, ja, ko, zh_CN, zh_TW, hi, th, vi, id, ms). If a locale's `marketing.php` has no `public_layout` section, copy the English section's shape and translate the values. Translate naturally; keep product/brand terms as-is.

In `resources/views/layouts/public.blade.php`, replace the hardcoded description string with:

```blade
{{ __('marketing.public_layout.default_seo_description') }}
```

(keeping whatever attribute/wrapping the line currently uses).

- [ ] **Step 4: Run tests to verify they pass**

Run: `/c/tools/php84/php.exe artisan test tests/Feature/PublicSeoMetaTagsTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add resources/views/welcome.blade.php resources/views/layouts/public.blade.php lang/*/marketing.php tests/Feature/PublicSeoMetaTagsTest.php
git commit -m "List all 17 locales in JSON-LD and localize layout fallback description"
```

---

### Task 7: Localized GET smoke coverage for all 17 locales + pricing English-leak guard

**Files:**
- Test: `tests/Feature/LocalizedPublicPagesSmokeTest.php` (create)

**Interfaces:**
- Consumes: localized route names (Task 1 list), `App\Services\LocaleResolver::supportedLocales()` / `toUrlSegment()`, and the translations from Tasks 2-5.
- Produces: nothing consumed by later tasks.

- [ ] **Step 1: Write the test**

Create `tests/Feature/LocalizedPublicPagesSmokeTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Services\LocaleResolver;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class LocalizedPublicPagesSmokeTest extends TestCase
{
    /**
     * Every in-scope localized GET page, as route name => path template.
     *
     * @return array<string, string>
     */
    private static function pageTemplates(): array
    {
        return [
            'home.localized' => '/{locale}',
            'pricing.localized' => '/{locale}/pricing',
            'customers.localized' => '/{locale}/customers',
            'resources.localized' => '/{locale}/resources',
            'resources.help-center.localized' => '/{locale}/resources/help-center',
            'resources.downloads.localized' => '/{locale}/resources/downloads',
            'resources.blog.localized' => '/{locale}/resources/blog',
            'resources.blog.uk-fitness-market-2026.localized' => '/{locale}/resources/blog/uk-fitness-market-2026',
            'resources.blog.member-retention-benchmark-2026.localized' => '/{locale}/resources/blog/member-retention-benchmark-2026',
            'resources.blog.uk-gym-membership-prices-2026.localized' => '/{locale}/resources/blog/uk-gym-membership-prices-2026',
            'resources.about.localized' => '/{locale}/resources/about',
            'features.localized' => '/{locale}/features',
            'features.membership-management.localized' => '/{locale}/features/membership-management-software',
            'features.branded-mobile-app.localized' => '/{locale}/features/branded-mobile-app',
            'features.class-scheduling.localized' => '/{locale}/features/class-scheduling',
            'features.member-crm.localized' => '/{locale}/features/member-crm',
            'features.staff-management.localized' => '/{locale}/features/staff-management',
            'features.access-control.localized' => '/{locale}/features/cloud-access-control',
            'features.billing-and-payments.localized' => '/{locale}/features/billing-and-payments',
            'features.reports.localized' => '/{locale}/features/reports',
            'features.multi-location.localized' => '/{locale}/features/multi-location',
            'solutions.localized' => '/{locale}/solutions',
            'solutions.gyms.localized' => '/{locale}/solutions/gyms',
            'solutions.yoga.localized' => '/{locale}/solutions/yoga-studio-management',
            'solutions.personal-training.localized' => '/{locale}/solutions/personal-trainer-software',
            'solutions.cycling.localized' => '/{locale}/solutions/cycling-studio-software',
            'solutions.wellness.localized' => '/{locale}/solutions/wellness-studio-management-software',
            'solutions.pilates.localized' => '/{locale}/solutions/pilates-management-software',
            'solutions.boxing.localized' => '/{locale}/solutions/boxing-gym-management-software',
            'solutions.martial-arts.localized' => '/{locale}/solutions/mixed-martial-arts-mma-gym-software',
            'solutions.fitness.localized' => '/{locale}/solutions/fitness-studio-management-software',
        ];
    }

    public function test_every_localized_public_page_renders_for_every_supported_locale(): void
    {
        $resolver = app(LocaleResolver::class);

        foreach (self::pageTemplates() as $routeName => $template) {
            if (! Route::has($routeName)) {
                continue; // downloads routes are conditionally registered
            }

            foreach ($resolver->supportedLocales() as $locale) {
                $segment = $resolver->toUrlSegment($locale);
                $url = str_replace('{locale}', $segment, $template);

                $response = $this->get($url);

                $response->assertOk($routeName.' failed for '.$locale.' at '.$url);
                $response->assertSee('lang="'.$resolver->toHreflang($locale).'"', false);
            }
        }
    }

    public function test_arabic_pages_render_right_to_left(): void
    {
        foreach (['/{locale}', '/{locale}/pricing', '/{locale}/features', '/{locale}/solutions', '/{locale}/resources'] as $template) {
            $response = $this->get(str_replace('{locale}', 'ar', $template));

            $response->assertOk();
            $response->assertSee('dir="rtl"', false);
        }
    }

    public function test_pricing_page_does_not_leak_english_addon_copy(): void
    {
        $englishOnly = [
            'Extend your gym with add-ons',
            'Optional extras that bolt onto any plan',
            'Handle calls smarter with member recognition',
            'Provisioned manually after purchase',
        ];

        foreach (['es', 'fr', 'de', 'ar', 'ja', 'hi', 'th', 'zh-cn'] as $segment) {
            $html = $this->get('/'.$segment.'/pricing')->assertOk()->getContent();

            foreach ($englishOnly as $needle) {
                $this->assertStringNotContainsString($needle, $html, $segment.' pricing leaks: '.$needle);
            }
        }
    }

    public function test_pricing_amounts_and_plan_names_survive_translation(): void
    {
        foreach (['en', 'es', 'fr', 'ar', 'ja'] as $segment) {
            $html = $this->get('/'.$segment.'/pricing?currency=GBP')->assertOk()->getContent();

            foreach (['Basic', 'Scale', 'Pro', '£'] as $fixed) {
                $this->assertStringContainsString($fixed, $html, $segment.' pricing lost '.$fixed);
            }
        }
    }
}
```

Note: the `home.localized` (`/{locale}`) route also serves tenant hosts — on the master host in the test environment it renders `welcome`. If any page errors because of missing DB data, check how `tests/Feature/PricingPageLocalizationTest.php` and the view composer in `app/Providers/AppServiceProvider.php:424` supply `publicMarketingPackages` — the composer should make the page render with an empty package set; if a page genuinely requires seeded data, seed the minimal factory record inside the test.

- [ ] **Step 2: Run and verify pass**

Run: `/c/tools/php84/php.exe artisan test tests/Feature/LocalizedPublicPagesSmokeTest.php`
Expected: PASS (4 tests). If `test_pricing_page_does_not_leak_english_addon_copy` fails for a locale, that locale's Tasks 2-5 translations are incomplete — fix the catalogue, not the test.

- [ ] **Step 3: Commit**

```bash
git add tests/Feature/LocalizedPublicPagesSmokeTest.php
git commit -m "Smoke-test every localized public page across all 17 locales"
```

---

### Task 8: Full regression, frontend build, merge to master

**Files:** none new.

- [ ] **Step 1: Full test suite**

Run: `/c/tools/php84/php.exe artisan test`
Expected: PASS except the single known pre-existing failure (`LocaleSelectionTest::test_marketing_home_page_renders_translated_content_for_selected_locale` — missing Spanish `marketing.home.hero_title_manage` string, fails on unmodified master). If anything else fails, fix it before proceeding. (Optionally also fix that pre-existing failure by translating the missing `hero_title_manage` key in `lang/es/marketing.php` — check what the test expects first.)

- [ ] **Step 2: Frontend build**

Run: `export PATH="$PATH:/c/Program Files/nodejs" && npm install && npm run build`
Expected: Vite build completes with no errors.

- [ ] **Step 3: Merge and push**

```bash
cd "E:/GitHub Projects/gym-software"
git checkout master
git merge --no-ff codex/public-page-localization -m "Merge public page localization"
git push origin master
```

Pushing to master auto-deploys to production via the existing NodePanel webhook.

- [ ] **Step 4: Post-deploy verification**

```bash
curl -s -o /dev/null -w "%{http_code} %{redirect_url}\n" https://gyms.software/pricing
curl -s https://gyms.software/fr/pricing | grep -o 'lang="fr"'
curl -s https://gyms.software/ar/pricing | grep -o 'dir="rtl"'
```

Expected: `/pricing` → 301/302 to `/en/pricing` (from a UK IP); `/fr/pricing` renders with `lang="fr"`; `/ar/pricing` renders RTL. Report the results to the user, including which browser checks (desktop + mobile nav, LTR + RTL, homepage/pricing/feature/solution/resource page) remain for them to eyeball, or perform them via the in-app browser if asked.

---

## Self-Review Notes

- Spec coverage: redirects (Task 1), catalogue parity (Tasks 2-5; the other 28 marketing catalogues already have parity, enforced by `MarketingTranslationCoverageTest`), SEO/document behavior (Task 6 + existing `seo-meta` component and sitemap, both already locale-aware), error handling (existing `LocaleResolverTest` covers trusted-Cloudflare-only country detection and unsupported→en fallback; Task 1 test covers query-param locale injection), verification (Tasks 1, 7, 8 + existing per-page localization tests). Legal pages intentionally untouched per spec §"Page scope".
- `MarketingLocaleNavigationTest::unprefixed_feature_and_solution_routes_gain_the_selected_locale` exercises `LocaleNavigation::urls()` against route names only — converting the routes from `Route::view` to redirect closures keeps their names, so it still passes.
- The pre-existing `LocaleSelectionTest` Spanish-marketing-string failure is documented in Tasks 1 and 8 so executors don't chase it.
