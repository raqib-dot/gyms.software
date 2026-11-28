<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantScope;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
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

    public function test_the_user_endpoint_does_not_expose_the_gym_settings(): void
    {
        $gym = \App\Models\Gym::factory()->create([
            'settings' => ['integrations' => ['cloudflare' => ['tunnel_token' => 'secret-tunnel-token']]],
        ]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $response = $this->actingAs($member)->getJson('/api/user')->assertOk();

        $response->assertJsonPath('id', $member->id)
            ->assertJsonPath('gym.id', $gym->id)
            ->assertJsonMissingPath('gym.settings')
            ->assertJsonMissingPath('password')
            ->assertJsonMissingPath('pin_code');
        $this->assertStringNotContainsString('secret-tunnel-token', $response->getContent());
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
            if ($token !== null) {
                $request->headers->set('X-CSRF-TOKEN', $token);
            }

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
        app(HttpKernel::class)->bootstrap();

        $router = app(Router::class);
        $route = $router->getRoutes()->match(Request::create($uri, $method));

        return array_values($router->gatherRouteMiddleware($route));
    }

    private function csrfMiddleware(): ValidateCsrfToken
    {
        return new class(app(), app('encrypter')) extends ValidateCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        };
    }
}
