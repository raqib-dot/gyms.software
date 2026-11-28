# CSP Nonce Migration and Final CI Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Remove executable inline-script allowances from the browser policy, constrain browser connections to exact origins, and install a clean-checkout CI gate for the complete hardening set.

**Architecture:** Generate one request-scoped nonce, give the same value to Laravel Vite, Blade script tags, and `SetSecurityHeaders`, and reject any literal Blade `<script>` tag that lacks the nonce directive. Build `connect-src` from exact configured origins rather than scheme wildcards. CI runs static view checks, PHP suites, JavaScript tests/build, and both dependency audits.

**Tech Stack:** Laravel 12 service container and Blade, Vite 7, CSP Level 3, PHPUnit 11, Node test runner, GitHub Actions, MySQL 8

## Global Constraints

- `script-src` must contain neither `'unsafe-inline'` nor `'unsafe-eval'`.
- `connect-src` must contain no bare `http:`, `https:`, `ws:`, or `wss:` source.
- Keep `style-src 'unsafe-inline'` for this pass; replacing inline styles is outside the approved scope.
- Every literal Blade `<script>` start tag must contain `@cspNonce`.
- The header nonce, literal script nonces, and Laravel Vite tag nonce must be identical within one response and different on a later response.
- Keep exact third-party script/frame origins already required by Turnstile, Mailcast, and the current CDNs.
- Do not weaken or exclude a failing test or advisory in CI.

---

## File Structure

- Create `app/Support/CspNonce.php`: request-scoped nonce value.
- Create `config/csp.php`: explicit script and connection origins.
- Create `tools/check_csp_nonces.php`: repository guard for literal Blade script tags.
- Create `tests/Feature/ContentSecurityPolicyTest.php`: header/body nonce and source regression tests.
- Create `.github/workflows/ci.yml`: clean-checkout verification and audits.
- Modify `app/Providers/AppServiceProvider.php`: scoped binding and Blade directive.
- Modify `app/Http/Middleware/SetSecurityHeaders.php`: nonce policy and exact connection origins.
- Modify `composer.json`: CSP scanner and stable PHP suite scripts.
- Modify every Blade file listed in Appendix A: add `@cspNonce` to each literal script start tag.

### Task 1: Specify and implement a request-scoped CSP nonce

**Files:**
- Create: `app/Support/CspNonce.php`
- Create: `config/csp.php`
- Create: `tests/Feature/ContentSecurityPolicyTest.php`
- Modify: `app/Providers/AppServiceProvider.php`
- Modify: `app/Http/Middleware/SetSecurityHeaders.php`

**Interfaces:**
- Produces: `CspNonce::value(): string` and Blade `@cspNonce`.
- Consumes: `config('csp.script_origins')`, `config('csp.connect_origins')`, `config('kiosk.fingerprint_ws_url')`, and the selected broadcasting connection.

- [ ] **Step 1: Write the failing CSP response tests**

Create `tests/Feature/ContentSecurityPolicyTest.php` with this complete test class:

```php
<?php

namespace Tests\Feature;

use Tests\TestCase;

class ContentSecurityPolicyTest extends TestCase
{
    public function test_script_and_connection_sources_are_strict(): void
    {
        $response = $this->get('/login')->assertOk();
        $policy = (string) $response->headers->get('Content-Security-Policy');

        $script = $this->directive($policy, 'script-src');
        $this->assertStringNotContainsString("'unsafe-inline'", $script);
        $this->assertStringNotContainsString("'unsafe-eval'", $script);

        $connect = $this->directive($policy, 'connect-src');
        $this->assertDoesNotMatchRegularExpression(
            '/(?:^|\s)(?:https?|wss?):(?:\s|$)/',
            $connect,
        );
    }

    public function test_header_literal_scripts_and_vite_share_one_fresh_nonce(): void
    {
        $first = $this->get('/login')->assertOk();
        $policy = (string) $first->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/'nonce-([^']+)'/", $policy, $matches));
        $nonce = $matches[1];

        $this->assertStringContainsString('nonce="'.$nonce.'"', $first->getContent());
        $this->assertMatchesRegularExpression(
            '/<script\b(?=[^>]*\bnonce="'.preg_quote($nonce, '/').'")(?=[^>]*\bsrc=)[^>]*>/i',
            $first->getContent(),
        );

        $second = $this->get('/login')->assertOk();
        $secondPolicy = (string) $second->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/'nonce-([^']+)'/", $secondPolicy, $secondMatches));
        $this->assertNotSame($nonce, $secondMatches[1]);
    }

private function directive(string $policy, string $name): string
{
    foreach (explode(';', $policy) as $directive) {
        $directive = trim($directive);
        if (str_starts_with($directive, $name.' ')) return $directive;
    }

    $this->fail("Missing {$name} directive.");
}
}
```

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/ContentSecurityPolicyTest.php --no-coverage
```

Expected: FAIL because the current policy uses unsafe script sources and has no nonce.

- [ ] **Step 2: Create the scoped nonce object**

```php
<?php

namespace App\Support;

final class CspNonce
{
    private ?string $value = null;

    public function value(): string
    {
        return $this->value ??= rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }
}
```

- [ ] **Step 3: Register the binding and Blade directive**

Add imports for `App\Support\CspNonce` and `Illuminate\Support\Facades\Blade`. In `register()` add:

```php
$this->app->scoped(CspNonce::class, static fn (): CspNonce => new CspNonce);
```

In `boot()` add:

```php
Blade::directive('cspNonce', static fn (): string =>
    '<?php echo \'nonce="\'.e(app(\\App\\Support\\CspNonce::class)->value()).\'"\'; ?>'
);
```

- [ ] **Step 4: Add explicit CSP configuration**

Create `config/csp.php`:

```php
<?php

$list = static fn (string $value): array => array_values(array_filter(
    array_map('trim', explode(',', $value)),
    static fn (string $item): bool => $item !== '',
));

return [
    'script_origins' => [
        'https://cdn.jsdelivr.net',
        'https://challenges.cloudflare.com',
        'https://unpkg.com',
    ],
    'connect_origins' => $list((string) env('CSP_CONNECT_ORIGINS', '')),
    'development_connect_origins' => $list((string) env(
        'CSP_DEVELOPMENT_CONNECT_ORIGINS',
        'http://localhost:5173,http://127.0.0.1:5173,ws://localhost:5173,ws://127.0.0.1:5173'
    )),
];
```

- [ ] **Step 5: Generate the nonce before rendering and build exact source lists**

Inject `CspNonce` into `SetSecurityHeaders`. Immediately before the existing `$response = $next($request);` line, insert:

```php
$nonce = $this->nonce->value();
Vite::useCspNonce($nonce);
```

Then change the existing policy-header call to:

```php
$headers->set('Content-Security-Policy', $this->contentSecurityPolicyValue($request, $nonce));
```

Change `contentSecurityPolicyValue()` to accept `$nonce`. Build `script-src` from:

```php
array_merge(["'self'", "'nonce-{$nonce}'"], config('csp.script_origins', []), $mailcastOrigins)
```

Build `connect-src` from `"'self'"`, `config('csp.connect_origins', [])`, `$mailcastOrigins`, the exact origin returned from `config('kiosk.fingerprint_ws_url')`, and the exact configured broadcasting origin. The broadcasting helper must choose `config('broadcasting.default')`, read that connection's `options.scheme`, `options.host`, and `options.port`, and assemble one URL. Add `development_connect_origins` only in `local` and `testing`.

Normalize every candidate through this stricter helper before deduplicating it:

```php
private function connectOrigin(mixed $candidate): ?string
{
    if (! is_string($candidate) || trim($candidate) === '') return null;
    $parts = parse_url(trim($candidate));
    if (! is_array($parts)) return null;

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');
    if (! in_array($scheme, ['http', 'https', 'ws', 'wss'], true) || $host === '' || str_contains($host, '*')) return null;
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return null;
    if ($path !== '' && $path !== '/') return null;

    $origin = $scheme.'://'.$host;
    if (isset($parts['port'])) $origin .= ':'.(int) $parts['port'];

    return $origin;
}
```

Filter nulls and deduplicate. Do not add a scheme-only source.

Keep all other current directives unchanged, including `style-src 'unsafe-inline'`.

- [ ] **Step 6: Run the focused CSP test and commit the core**

Run the command from Step 1. Expected: policy-source assertions pass; body nonce assertions may remain red until Task 2 migrates the templates.

```powershell
git add app/Support/CspNonce.php config/csp.php app/Providers/AppServiceProvider.php app/Http/Middleware/SetSecurityHeaders.php tests/Feature/ContentSecurityPolicyTest.php
git commit -m "feat: issue request-scoped CSP nonces"
```

### Task 2: Migrate every literal Blade script and add a static guard

**Files:**
- Create: `tools/check_csp_nonces.php`
- Modify: `composer.json`
- Modify: every exact file in Appendix A.

**Interfaces:**
- Consumes: Blade `@cspNonce`.
- Produces: no literal `<script>` start tag without a request nonce.

- [ ] **Step 1: Add the scanner before changing templates**

Create `tools/check_csp_nonces.php`:

```php
<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    $root.'/resources/views',
    FilesystemIterator::SKIP_DOTS,
));
$failures = [];

foreach ($iterator as $file) {
    if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) continue;

    $contents = file_get_contents($file->getPathname());
    if (! is_string($contents)) {
        $failures[] = $file->getPathname().': unreadable';
        continue;
    }

    preg_match_all('/<script\b[^>]*>/i', $contents, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[0] as [$tag, $offset]) {
        if (str_contains($tag, '@cspNonce')) continue;
        $line = substr_count(substr($contents, 0, $offset), "\n") + 1;
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        $failures[] = "{$relative}:{$line}: {$tag}";
    }
}

if ($failures !== []) {
    fwrite(STDERR, "Blade script tags missing @cspNonce:\n".implode("\n", $failures)."\n");
    exit(1);
}

fwrite(STDOUT, "All literal Blade script tags use @cspNonce.\n");
```

Add to `composer.json`:

```json
"check:csp-nonces": [
    "@php tools/check_csp_nonces.php"
]
```

Run `composer check:csp-nonces`. Expected: FAIL and list the templates in Appendix A.

- [ ] **Step 2: Add the directive mechanically to every literal script tag**

For each start tag in Appendix A:

```blade
<script @cspNonce>
<script @cspNonce type="module">
<script @cspNonce defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.14.8/dist/cdn.min.js">
```

Preserve every existing attribute and script body. If a tag already has a dynamic nonce attribute, replace it with `@cspNonce` so the scanner and policy use one source of truth. Do not add nonce attributes to JSON-only non-script nodes unless their tag name is literally `script`.

- [ ] **Step 3: Run static and rendered checks**

```powershell
composer check:csp-nonces
composer check:views
composer check:blade-i18n
php artisan view:clear
php artisan view:cache
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/ContentSecurityPolicyTest.php --no-coverage
```

Expected: scanner passes, all views compile, existing view checks pass, policy has no unsafe script source, and rendered scripts/Vite tags share the response nonce.

- [ ] **Step 4: Commit the template migration**

```powershell
git add resources/views tools/check_csp_nonces.php composer.json
git commit -m "fix: nonce every Blade script"
```

### Task 3: Install final local commands and clean-checkout CI

**Files:**
- Modify: `composer.json`
- Create: `.github/workflows/ci.yml`

**Interfaces:**
- Produces: `composer test:ci`, `npm run test:ci`, and independent audit gates.

- [ ] **Step 1: Add stable PHP suite commands**

Merge these scripts into `composer.json`:

```json
"test:unit": "@php -d memory_limit=512M vendor/bin/phpunit --testsuite=Unit --no-coverage",
"test:feature": "@php -d memory_limit=512M vendor/bin/phpunit --testsuite=Feature --no-coverage",
"test:integration": "@php -d memory_limit=512M vendor/bin/phpunit --testsuite=Integration --no-coverage",
"test:ci": [
    "@check:views",
    "@check:blade-i18n",
    "@check:csp-nonces",
    "@test:unit",
    "@test:feature",
    "@test:integration"
]
```

Keep the existing `test` command for developer compatibility. Plan 1 already adds npm `audit`, `test`, and `test:ci` scripts.

- [ ] **Step 2: Create the GitHub Actions workflow**

Create `.github/workflows/ci.yml`:

```yaml
name: CI

on:
  push:
  pull_request:

permissions:
  contents: read

jobs:
  security-audit:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
          coverage: none
      - uses: actions/setup-node@v4
        with:
          node-version: '22'
          cache: npm
      - uses: actions/cache@v4
        with:
          path: ~/.composer/cache/files
          key: composer-${{ runner.os }}-${{ hashFiles('composer.lock') }}
      - run: composer validate --strict
      - run: composer install --no-interaction --prefer-dist --no-progress
      - run: composer audit --locked
      - run: npm audit --audit-level=moderate

  views:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
          coverage: none
      - uses: actions/cache@v4
        with:
          path: ~/.composer/cache/files
          key: composer-${{ runner.os }}-${{ hashFiles('composer.lock') }}
      - run: composer install --no-interaction --prefer-dist --no-progress
      - run: composer check:views
      - run: composer check:blade-i18n
      - run: composer check:csp-nonces

  php-unit:
    needs: frontend
    runs-on: ubuntu-latest
    services:
      mysql:
        image: mysql:8.4
        env:
          MYSQL_ALLOW_EMPTY_PASSWORD: yes
          MYSQL_DATABASE: gym_software
        ports:
          - 3306:3306
        options: >-
          --health-cmd="mysqladmin ping --silent"
          --health-interval=10s
          --health-timeout=5s
          --health-retries=10
    steps:
      - uses: actions/checkout@v4
      - uses: actions/download-artifact@v4
        with:
          name: frontend-build
          path: public/build
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
          extensions: mbstring, pdo_mysql
          coverage: none
      - uses: actions/cache@v4
        with:
          path: ~/.composer/cache/files
          key: composer-${{ runner.os }}-${{ hashFiles('composer.lock') }}
      - run: composer install --no-interaction --prefer-dist --no-progress
      - run: php artisan migrate --force
      - run: composer test:unit

  php-feature-integration:
    needs: frontend
    runs-on: ubuntu-latest
    services:
      mysql:
        image: mysql:8.4
        env:
          MYSQL_ALLOW_EMPTY_PASSWORD: yes
          MYSQL_DATABASE: gym_software
        ports:
          - 3306:3306
        options: >-
          --health-cmd="mysqladmin ping --silent"
          --health-interval=10s
          --health-timeout=5s
          --health-retries=10
    steps:
      - uses: actions/checkout@v4
      - uses: actions/download-artifact@v4
        with:
          name: frontend-build
          path: public/build
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
          extensions: mbstring, pdo_mysql
          coverage: none
      - uses: actions/cache@v4
        with:
          path: ~/.composer/cache/files
          key: composer-${{ runner.os }}-${{ hashFiles('composer.lock') }}
      - run: composer install --no-interaction --prefer-dist --no-progress
      - run: php artisan migrate --force
      - run: composer test:feature
      - run: composer test:integration

  frontend:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: actions/setup-node@v4
        with:
          node-version: '22'
          cache: npm
      - run: npm ci
      - run: npm run test:ci
      - uses: actions/upload-artifact@v4
        with:
          name: frontend-build
          path: public/build
          retention-days: 1
```

- [ ] **Step 3: Run the complete local CI equivalent**

```powershell
composer validate --strict
composer audit --locked
npm run audit
php artisan migrate --force
composer test:ci
npm run test:ci
php artisan route:list
git diff --check
git status --short
```

Expected: Composer validation passes; both audits report zero actionable advisories; every PHP and JavaScript test passes without warnings/deprecations; Vite builds; routes load; `git diff --check` is clean; only the intended plan-7 files are uncommitted before the final commit.

- [ ] **Step 4: Commit CI and final command wiring**

```powershell
git add composer.json .github/workflows/ci.yml
git commit -m "ci: enforce hardening checks"
```

## Plan Completion Check

From a clean checkout with MySQL available, run:

```powershell
composer install --no-interaction --prefer-dist
npm ci
php artisan migrate --force
composer audit --locked
npm run audit
composer test:ci
npm run test:ci
```

Expected: all seven commands exit `0`, CSP contains one per-response nonce and no unsafe script source, exact connection origins are enforced, and CI executes the same gates.

## Appendix A: Exact Blade nonce migration set

The scanner baseline found literal script tags in these files; every literal script start tag in each file must receive `@cspNonce`:

- `resources/views/addons/hardware.blade.php`
- `resources/views/addons/partials/hardware-cart-script.blade.php`
- `resources/views/addons/sms/partials/number-search.blade.php`
- `resources/views/admin/addons/create.blade.php`
- `resources/views/admin/addons/index.blade.php`
- `resources/views/admin/gyms/awaiting-onboarding.blade.php`
- `resources/views/admin/gyms/edit.blade.php`
- `resources/views/admin/gyms/index.blade.php`
- `resources/views/admin/gyms/new.blade.php`
- `resources/views/admin/gyms/show.blade.php`
- `resources/views/admin/packages/index.blade.php`
- `resources/views/admin/packages/partials/form.blade.php`
- `resources/views/admin/reach/automations/activity.blade.php`
- `resources/views/admin/reach/automations/form.blade.php`
- `resources/views/admin/reach/automations/index.blade.php`
- `resources/views/admin/reach/campaigns/create.blade.php`
- `resources/views/admin/reach/sms/index.blade.php`
- `resources/views/admin/reach/templates/edit.blade.php`
- `resources/views/admin/reports/errors.blade.php`
- `resources/views/admin/servers/index.blade.php`
- `resources/views/admin/servers/launch.blade.php`
- `resources/views/admin/servers/launch-show.blade.php`
- `resources/views/admin/servers/show.blade.php`
- `resources/views/admin/settings/index.blade.php`
- `resources/views/admin/settings/integrations.blade.php`
- `resources/views/admin/shop/hardware/index.blade.php`
- `resources/views/admin/support-tickets/index.blade.php`
- `resources/views/admin/users/awaiting-approval.blade.php`
- `resources/views/admin/users/create.blade.php`
- `resources/views/admin/users/edit.blade.php`
- `resources/views/admin/users/index.blade.php`
- `resources/views/auth/register.blade.php`
- `resources/views/auth/register-packages.blade.php`
- `resources/views/classes/create-schedule.blade.php`
- `resources/views/components/app-layout.blade.php`
- `resources/views/components/cloudflare-turnstile.blade.php`
- `resources/views/components/dashboard/alerts.blade.php`
- `resources/views/components/dashboard/live-feed.blade.php`
- `resources/views/components/guest-layout.blade.php`
- `resources/views/components/seo-meta.blade.php`
- `resources/views/components/tenant/website/nav.blade.php`
- `resources/views/dashboard/activity.blade.php`
- `resources/views/dashboard/admin.blade.php`
- `resources/views/dashboard/index.blade.php`
- `resources/views/dashboard/monitoring.blade.php`
- `resources/views/kiosk/check-in.blade.php`
- `resources/views/kiosk/check-in-example.blade.php`
- `resources/views/kiosk/check-out.blade.php`
- `resources/views/kiosk/classes.blade.php`
- `resources/views/kiosk/feedback.blade.php`
- `resources/views/kiosk/guest-register.blade.php`
- `resources/views/kiosk/member-register.blade.php`
- `resources/views/kiosk/partials/react-shell.blade.php`
- `resources/views/kiosk/pos-terminal.blade.php`
- `resources/views/layouts/app.blade.php`
- `resources/views/layouts/kiosk.blade.php`
- `resources/views/layouts/partials/sidebar.blade.php`
- `resources/views/layouts/public.blade.php`
- `resources/views/legal/contact.blade.php`
- `resources/views/marketing/customers.blade.php`
- `resources/views/marketing/features.blade.php`
- `resources/views/marketing/infrastructure-page.blade.php`
- `resources/views/marketing/partials/navigation.blade.php`
- `resources/views/marketing/resources.blade.php`
- `resources/views/marketing/solutions.blade.php`
- `resources/views/member-portal/dashboard.blade.php`
- `resources/views/member-portal/layout.blade.php`
- `resources/views/members/create.blade.php`
- `resources/views/members/edit.blade.php`
- `resources/views/members/index.blade.php`
- `resources/views/members/show.blade.php`
- `resources/views/memberships/index.blade.php`
- `resources/views/memberships/plans.blade.php`
- `resources/views/memberships/show.blade.php`
- `resources/views/partials/dns-records-table.blade.php`
- `resources/views/plans.blade.php`
- `resources/views/pos/receipt.blade.php`
- `resources/views/profile/index.blade.php`
- `resources/views/reach/automations/index.blade.php`
- `resources/views/reach/campaigns/create.blade.php`
- `resources/views/reach/campaigns/edit.blade.php`
- `resources/views/reach/conversations/_workspace.blade.php`
- `resources/views/reach/templates/edit.blade.php`
- `resources/views/reach/templates/partials/mailcast-script.blade.php`
- `resources/views/reports/attendance.blade.php`
- `resources/views/reports/classes.blade.php`
- `resources/views/reports/memberships.blade.php`
- `resources/views/reports/revenue.blade.php`
- `resources/views/settings/billing.blade.php`
- `resources/views/settings/gym.blade.php`
- `resources/views/settings/integrations.blade.php`
- `resources/views/settings/integrations/gocardless-connect.blade.php`
- `resources/views/settings/integrations/stripe-connect.blade.php`
- `resources/views/settings/partials/terminal-licensing.blade.php`
- `resources/views/settings/partials/website-media-studio-script.blade.php`
- `resources/views/support-tickets/create.blade.php`
- `resources/views/support-tickets/index.blade.php`
- `resources/views/tenant/templates/boutique/home.blade.php`
- `resources/views/tenant/templates/boutique/membership-checkout.blade.php`
- `resources/views/tenant/templates/membership-checkout.blade.php`
- `resources/views/tenant/templates/membership-checkout-return.blade.php`
- `resources/views/tenant/templates/strength/home.blade.php`
- `resources/views/welcome.blade.php`
