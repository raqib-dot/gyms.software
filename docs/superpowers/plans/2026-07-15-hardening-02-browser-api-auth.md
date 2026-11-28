# Browser API Session Authentication Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Put every first-party browser JSON route on Laravel's session, CSRF, tenant, and authorization stack while preserving guard-neutral application code for future Sanctum APIs.

**Architecture:** Extract the authenticated route declarations into `routes/browser-api.php` and mount that file from `routes/web.php` beneath `/api`. Keep controllers dependent only on `$request->user()`, policies, validation, and services; kiosk, webhook, and internal routes remain in their dedicated API surfaces.

**Tech Stack:** Laravel 12 routing, session guard, CSRF middleware, tenant middleware, PHPUnit feature tests

## Global Constraints

- Browser users authenticate only through Laravel sessions in this pass.
- Do not install Sanctum or accept bearer tokens on browser routes.
- Kiosk, fingerprint, node, webhook, and public authentication mechanisms remain unchanged.
- Controllers must not read session state directly.
- Preserve all existing URLs under `/api`.

---

## File Structure

- Create `routes/browser-api.php`: guard-neutral first-party browser endpoint declarations.
- Modify `routes/api.php`: remove only the broken session-authenticated group and unused imports.
- Modify `routes/web.php`: mount the browser endpoint file with session authentication and throttling.
- Modify `app/Providers/AppServiceProvider.php`: register the `browser-api` limiter.
- Create `tests/Feature/BrowserApiAuthenticationTest.php`: authentication and middleware-boundary regression tests.

### Task 1: Specify the route security boundary with failing tests

**Files:**
- Create: `tests/Feature/BrowserApiAuthenticationTest.php`

**Interfaces:**
- Consumes: route `/api/user`, Laravel `Router::gatherRouteMiddleware()`, and the default `web` guard.
- Produces: executable proof that browser routes use sessions/CSRF and machine routes do not.

- [ ] **Step 1: Create the feature test**

```php
<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantScope;
use App\Models\User;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class BrowserApiAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_browser_api_rejects_anonymous_and_bearer_only_requests(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();

        $this->withToken('not-a-session-token')
            ->getJson('/api/user')
            ->assertUnauthorized();
    }

    public function test_machine_credentials_cannot_authenticate_a_browser_api(): void
    {
        foreach ([
            ['X-Kiosk-Secret' => 'kiosk-secret'],
            ['X-Tide-Signature' => str_repeat('a', 64)],
            ['X-Cluster-Node' => 'node-a', 'X-Cluster-Signature' => str_repeat('b', 64)],
        ] as $headers) {
            $this->withHeaders($headers)->getJson('/api/user')->assertUnauthorized();
        }
    }

    public function test_browser_api_accepts_the_existing_session_guard(): void
    {
        $user = User::factory()->gymOwner()->create();

        $this->actingAs($user)
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_browser_api_route_contains_session_and_csrf_middleware(): void
    {
        $middleware = $this->middlewareFor('GET', '/api/user');

        $this->assertContains(EncryptCookies::class, $middleware);
        $this->assertContains(StartSession::class, $middleware);
        $this->assertContains(ValidateCsrfToken::class, $middleware);
        $this->assertContains(TenantScope::class, $middleware);
        $this->assertNotContains('auth:sanctum', $middleware);
    }

    public function test_csrf_middleware_rejects_missing_and_invalid_tokens_for_writes(): void
    {
        foreach ([null, 'invalid-token'] as $token) {
            $session = app('session')->driver();
            $session->flush();
            $session->start();
            $session->put('_token', 'expected-token');

            $request = Request::create('/api/feedback', 'POST');
            $request->setLaravelSession($session);
            if ($token !== null) $request->headers->set('X-CSRF-TOKEN', $token);

            try {
                $this->csrfMiddleware()->handle($request, static fn () => new Response('', 204));
                $this->fail('CSRF middleware accepted a missing or invalid token.');
            } catch (TokenMismatchException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_webhook_route_does_not_inherit_browser_session_or_csrf_middleware(): void
    {
        $middleware = $this->middlewareFor('POST', '/api/webhooks/tide');

        $this->assertNotContains(StartSession::class, $middleware);
        $this->assertNotContains(ValidateCsrfToken::class, $middleware);
    }

    /** @return list<string> */
    private function middlewareFor(string $method, string $uri): array
    {
        $router = app(Router::class);
        $route = $router->getRoutes()->match(Request::create($uri, $method));

        return array_values($router->gatherRouteMiddleware($route));
    }

    private function csrfMiddleware(): ValidateCsrfToken
    {
        return new class(app(), app('encrypter')) extends ValidateCsrfToken {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        };
    }
}
```

- [ ] **Step 2: Run the test and verify the current API-stack failure**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/BrowserApiAuthenticationTest.php --no-coverage
```

Expected: anonymous requests are rejected, but the session request and middleware topology assertions fail because `/api/user` is still mounted in `routes/api.php`.

### Task 2: Extract and mount the browser API route file

**Files:**
- Create: `routes/browser-api.php`
- Modify: `routes/api.php:3-14,79-172`
- Modify: `routes/web.php:690`

**Interfaces:**
- Consumes: existing API controllers and `ReportingService`.
- Produces: the same endpoint paths beneath middleware `auth`, `auth.ip_block`, `password.change.required`, and `throttle:browser-api` on the `web` stack.

- [ ] **Step 1: Create the guard-neutral browser route declarations**

Create `routes/browser-api.php` with the following complete route set:

```php
<?php

use App\Http\Controllers\Api\ClassApiController;
use App\Http\Controllers\Api\FeedbackApiController;
use App\Http\Controllers\Api\MemberApiController;
use App\Http\Controllers\Api\MembershipPlanApiController;
use App\Http\Controllers\Api\PassApiController;
use App\Http\Controllers\Api\TransactionApiController;
use App\Services\ReportingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', fn (Request $request) => $request->user()
    ->load(['gym', 'activeMembership.membershipPlan']));

Route::prefix('members')->group(function (): void {
    Route::get('/', [MemberApiController::class, 'index']);
    Route::post('/', [MemberApiController::class, 'store']);
    Route::get('/{member}', [MemberApiController::class, 'show']);
    Route::put('/{member}', [MemberApiController::class, 'update']);
    Route::delete('/{member}', [MemberApiController::class, 'destroy']);
    Route::post('/{member}/check-in', [MemberApiController::class, 'checkIn']);
    Route::get('/{member}/check-ins', [MemberApiController::class, 'checkInHistory']);
});

Route::prefix('classes')->group(function (): void {
    Route::get('/', [ClassApiController::class, 'index']);
    Route::get('/schedules', [ClassApiController::class, 'schedules']);
    Route::post('/schedules/{schedule}/book', [ClassApiController::class, 'book']);
    Route::delete('/bookings/{booking}', [ClassApiController::class, 'cancelBooking']);
    Route::get('/my-bookings', [ClassApiController::class, 'myBookings']);
});

Route::prefix('transactions')->group(function (): void {
    Route::get('/', [TransactionApiController::class, 'index']);
    Route::post('/', [TransactionApiController::class, 'store']);
    Route::get('/{transaction}', [TransactionApiController::class, 'show']);
    Route::post('/{transaction}/pay', [TransactionApiController::class, 'processPayment']);
});

Route::prefix('products')->group(function (): void {
    Route::get('/', [TransactionApiController::class, 'products']);
    Route::get('/barcode/{barcode}', [TransactionApiController::class, 'findByBarcode']);
});

Route::get('/dashboard/stats', function (Request $request) {
    return response()->json(app(ReportingService::class)->getDashboardStats($request->user()->gym_id));
});

Route::prefix('feedback')->group(function (): void {
    Route::get('/', [FeedbackApiController::class, 'index']);
    Route::post('/', [FeedbackApiController::class, 'store']);
    Route::get('/{feedback}', [FeedbackApiController::class, 'show']);
    Route::post('/{feedback}/respond', [FeedbackApiController::class, 'respond']);
});

Route::prefix('membership-plans')->group(function (): void {
    Route::get('/', [MembershipPlanApiController::class, 'index']);
    Route::post('/', [MembershipPlanApiController::class, 'store']);
    Route::get('/{plan}', [MembershipPlanApiController::class, 'show']);
    Route::put('/{plan}', [MembershipPlanApiController::class, 'update']);
    Route::delete('/{plan}', [MembershipPlanApiController::class, 'destroy']);
});

Route::prefix('passes')->group(function (): void {
    Route::get('/', [PassApiController::class, 'index']);
    Route::post('/', [PassApiController::class, 'store']);
    Route::get('/expiring-soon', [PassApiController::class, 'expiringSoon']);
    Route::get('/low-quantity', [PassApiController::class, 'lowQuantity']);
    Route::get('/statistics', [PassApiController::class, 'statistics']);
    Route::post('/check-validity', [PassApiController::class, 'checkValidity']);
    Route::post('/use-entry', [PassApiController::class, 'useForEntry']);
    Route::post('/use-class', [PassApiController::class, 'useForClass']);
    Route::get('/{pass}', [PassApiController::class, 'show']);
    Route::put('/{pass}', [PassApiController::class, 'update']);
    Route::post('/{pass}/cancel', [PassApiController::class, 'cancel']);
    Route::get('/{pass}/usage', [PassApiController::class, 'usageHistory']);
});

Route::get('/members/{member}/passes', [PassApiController::class, 'memberPasses']);
```

- [ ] **Step 2: Mount the file from the web route surface**

Add before the super-admin API group in `routes/web.php`:

```php
Route::middleware(['auth', 'auth.ip_block', 'password.change.required', 'throttle:browser-api'])
    ->prefix('api')
    ->group(base_path('routes/browser-api.php'));
```

- [ ] **Step 3: Remove the old group from `routes/api.php`**

Delete lines 86–172 containing `Route::middleware('auth')`. Remove now-unused imports for `Request`, `MemberApiController`, `ClassApiController`, `TransactionApiController`, and `PassApiController`. Retain `FeedbackApiController` and `MembershipPlanApiController` because kiosk feedback and public plans still use them.

- [ ] **Step 4: Confirm there are no duplicate or missing routes**

Run:

```powershell
php artisan route:list --path=api/user
php artisan route:list --path=api/members
```

Expected: each route appears exactly once and lists the `web`-surface middleware.

### Task 3: Add browser API throttling and verify boundaries

**Files:**
- Modify: `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/BrowserApiAuthenticationTest.php`

**Interfaces:**
- Consumes: the authenticated user ID or request IP.
- Produces: rate limiter named `browser-api`, allowing 120 requests per minute per authenticated user or IP.

- [ ] **Step 1: Register the limiter from `boot()`**

Call `bootBrowserApiRateLimiter()` from `boot()` and add:

```php
private function bootBrowserApiRateLimiter(): void
{
    RateLimiter::for('browser-api', function (Request $request) {
        $identity = $request->user()?->getAuthIdentifier();
        $key = $identity !== null ? 'user:'.$identity : 'ip:'.$request->ip();

        return Limit::perMinute(120)->by($key);
    });
}
```

- [ ] **Step 2: Run the focused authentication tests**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/BrowserApiAuthenticationTest.php --no-coverage
```

Expected: all six tests pass, including explicit CSRF rejection and machine-credential isolation.

- [ ] **Step 3: Run affected API feature tests**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/SuperAdminDashboardApiTest.php tests/Feature/AdminConversationApiTest.php --no-coverage
```

Expected: all tests pass; the already-correct super-admin and admin conversation session APIs remain functional.

- [ ] **Step 4: Prove API controllers remain session-independent**

Run:

```powershell
rg -n 'session\(|Session::|Auth::|auth\(' app/Http/Controllers/Api
```

Expected: no output.

- [ ] **Step 5: Commit the browser authentication boundary**

```powershell
git add routes/browser-api.php routes/api.php routes/web.php app/Providers/AppServiceProvider.php tests/Feature/BrowserApiAuthenticationTest.php
git commit -m "fix: secure browser APIs with session authentication"
```
