# Turnstile Outbound-Network Policy Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Prevent gym-managed turnstile settings from making arbitrary server-side HTTP requests while retaining explicitly approved LAN terminals and local relay gateways.

**Architecture:** Put URL/IP decisions in a `TurnstileTargetPolicy` used both at settings-save time and immediately before network access. Direct terminals accept only IP literals in configured CIDRs and ports; relays accept exact configured origins or configured IP ranges, never follow redirects, and revalidate resolved addresses at runtime.

**Tech Stack:** Laravel validation rules and HTTP client, Symfony `IpUtils`, PHP DNS resolution, PHPUnit

## Global Constraints

- Direct terminal CIDRs are empty by default and must be configured by an operator.
- Relay loopback is allowed only through an exact configured origin.
- Always deny unspecified, link-local, multicast, and cloud metadata ranges.
- Allow only HTTP and HTTPS relay schemes.
- Reject credentials, fragments, protocol-relative URLs, and unapproved ports.
- Disable redirects for direct and relay HTTP requests.
- Validate on settings write and again immediately before the request.

---

## File Structure

- Create `app/Services/HostAddressResolver.php`: A/AAAA lookup boundary.
- Create `app/Services/TurnstileTargetPolicy.php`: direct and relay target decisions.
- Create `app/Rules/AllowedTurnstileRelayUrl.php`: form validation adapter.
- Modify `config/turnstile.php`: CIDRs, ports, and exact origins.
- Modify `app/Services/TurnstileService.php`: enforce policy and disable redirects.
- Modify `app/Http/Controllers/SettingsController.php`: validate relay settings through policy.
- Create `tests/Unit/TurnstileTargetPolicyTest.php`.
- Modify `tests/Unit/TurnstileServiceMqttGatewayTest.php`.
- Modify `tests/Feature/KioskPerTerminalSettingsTest.php`.

### Task 1: Define the target policy with unit tests

**Files:**
- Create: `app/Services/HostAddressResolver.php`
- Create: `app/Services/TurnstileTargetPolicy.php`
- Create: `tests/Unit/TurnstileTargetPolicyTest.php`

**Interfaces:**
- Produces: `directUrl(string $target, string $endpoint): string` and `relayUrl(string $baseUrl, string $endpoint): string`.
- Consumes: `HostAddressResolver::resolve(string $host): array` and `config('turnstile.network.*')`.

- [ ] **Step 1: Write failing policy tests**

Create `tests/Unit/TurnstileTargetPolicyTest.php` with this complete class:

```php
<?php

namespace Tests\Unit;

use App\Services\HostAddressResolver;
use App\Services\TurnstileTargetPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TurnstileTargetPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('turnstile.network.direct_allowed_cidrs', ['10.0.0.0/8']);
        config()->set('turnstile.network.direct_allowed_ports', [80, 443]);
        config()->set('turnstile.network.relay_allowed_origins', [
            'http://127.0.0.1:8787',
            'http://relay.example.test',
        ]);
        config()->set('turnstile.network.relay_allowed_cidrs', ['10.0.0.0/8']);
        config()->set('turnstile.network.relay_allowed_ports', [80, 443, 8787]);
    }

    public function test_approved_direct_and_exact_loopback_relay_targets_are_normalized(): void
    {
        $policy = $this->policy(['10.20.30.40']);
        $this->assertSame('http://10.20.30.40/api/unlock', $policy->directUrl('10.20.30.40', '/api/unlock'));
        $this->assertSame('http://127.0.0.1:8787/unlock', $policy->relayUrl('http://127.0.0.1:8787', '/unlock'));
    }

    #[DataProvider('forbiddenTargets')]
    public function test_forbidden_targets_are_rejected(string $kind, string $target): void
    {
        $policy = $this->policy(['10.20.30.40']);
        $this->expectException(InvalidArgumentException::class);

        $kind === 'direct'
            ? $policy->directUrl($target, '/api/unlock')
            : $policy->relayUrl($target, '/unlock');
    }

    public static function forbiddenTargets(): array
    {
        return [
            'metadata' => ['direct', '169.254.169.254'],
            'mapped metadata' => ['direct', '[::ffff:169.254.169.254]'],
            'provider metadata' => ['direct', '100.100.100.200'],
            'direct loopback' => ['direct', '127.0.0.1'],
            'direct port' => ['direct', '10.20.30.40:8080'],
            'file scheme' => ['relay', 'file:///etc/passwd'],
            'credentials' => ['relay', 'http://user:pass@example.test'],
            'relay port' => ['relay', 'http://10.20.30.40:8080'],
        ];
    }

    public function test_all_hostname_answers_are_revalidated(): void
    {
        $policy = $this->policy(['10.20.30.40', '169.254.10.20']);
        $this->expectException(InvalidArgumentException::class);
        $policy->relayUrl('http://relay.example.test', '/unlock');
    }

    private function policy(array $addresses): TurnstileTargetPolicy
    {
        $resolver = $this->createMock(HostAddressResolver::class);
        $resolver->method('resolve')->willReturn($addresses);

        return new TurnstileTargetPolicy($resolver);
    }
}
```

The hostname case is the DNS-rebinding-style rejection: one forbidden answer rejects the entire set.

- [ ] **Step 2: Run the test and verify failure**

Run: `php -d memory_limit=512M vendor/bin/phpunit tests/Unit/TurnstileTargetPolicyTest.php --no-coverage`

Expected: FAIL because the resolver and policy do not exist.

- [ ] **Step 3: Create the resolver boundary**

```php
class HostAddressResolver
{
    /** @return list<string> */
    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) return [$host];

        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        if (! is_array($records)) return [];

        return array_values(array_unique(array_filter(array_map(
            static fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null,
            $records,
        ))));
    }
}
```

- [ ] **Step 4: Implement the policy parsing and network checks**

The public methods must call these private boundaries:

```php
private const ALWAYS_BLOCKED = [
    '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4',
    '100.100.100.200/32',
    '::/128', '::1/128', 'fe80::/10', 'ff00::/8', 'fd00:ec2::254/128',
];

private function inAnyCidr(string $ip, array $cidrs): bool
{
    return $cidrs !== [] && IpUtils::checkIp($this->policyIp($ip), $cidrs);
}

private function isAlwaysBlocked(string $ip): bool
{
    return IpUtils::checkIp($this->policyIp($ip), self::ALWAYS_BLOCKED);
}

private function policyIp(string $ip): string
{
    if (preg_match('/\A::ffff:(\d{1,3}(?:\.\d{1,3}){3})\z/i', trim($ip, '[]'), $match) === 1) {
        return $match[1];
    }

    return trim($ip, '[]');
}

private function configuredList(string $key): array
{
    return array_values(array_filter(array_map('trim', (array) config($key, []))));
}
```

`directUrl()` parses `http://{$target}`, requires an IP-literal host, derives port 80 when absent, rejects `ALWAYS_BLOCKED`, requires `turnstile.network.direct_allowed_cidrs`, requires an allowed port, and joins only a relative endpoint beginning with `/`.

`relayUrl()` parses the base URL, allows only `http`/`https`, rejects user/pass/query/fragment and non-root paths, normalizes the origin including a non-default port, and then:

1. allows an exact origin from `relay_allowed_origins` (including an exact loopback IP origin);
2. otherwise requires an IP literal in `relay_allowed_cidrs` and an allowed port;
3. for exact hostname origins, resolves all addresses, rejects an empty answer, and rejects any unspecified/link-local/multicast/loopback result;
4. joins only the configured relative endpoint.

Use bracket notation when returning an IPv6 URL.

- [ ] **Step 5: Run the policy tests and commit**

Expected: all target cases pass.

```powershell
git add app/Services/HostAddressResolver.php app/Services/TurnstileTargetPolicy.php tests/Unit/TurnstileTargetPolicyTest.php
git commit -m "feat: define turnstile outbound target policy"
```

### Task 2: Add fail-closed deployment configuration

**Files:**
- Modify: `config/turnstile.php`
- Modify: `phpunit.xml`

**Interfaces:**
- Produces: parsed configuration arrays for the target policy.

- [ ] **Step 1: Add a local comma-list parser in `config/turnstile.php`**

At the top of the config file:

```php
$list = static fn (string $value): array => array_values(array_filter(
    array_map('trim', explode(',', $value)),
    static fn (string $item): bool => $item !== '',
));
```

Add:

```php
'network' => [
    'direct_allowed_cidrs' => $list((string) env('TURNSTILE_DIRECT_ALLOWED_CIDRS', '')),
    'direct_allowed_ports' => array_map('intval', $list((string) env('TURNSTILE_DIRECT_ALLOWED_PORTS', '80,443'))),
    'relay_allowed_origins' => $list((string) env('TURNSTILE_RELAY_ALLOWED_ORIGINS', '')),
    'relay_allowed_cidrs' => $list((string) env('TURNSTILE_RELAY_ALLOWED_CIDRS', '')),
    'relay_allowed_ports' => array_map('intval', $list((string) env('TURNSTILE_RELAY_ALLOWED_PORTS', '80,443,8787'))),
],
```

- [ ] **Step 2: Add deterministic test policy values**

Add to `phpunit.xml`:

```xml
<env name="TURNSTILE_DIRECT_ALLOWED_CIDRS" value="10.0.0.0/8"/>
<env name="TURNSTILE_DIRECT_ALLOWED_PORTS" value="80,443"/>
<env name="TURNSTILE_RELAY_ALLOWED_ORIGINS" value="http://127.0.0.1:8787,http://relay-gateway.local"/>
<env name="TURNSTILE_RELAY_ALLOWED_PORTS" value="80,443,8787"/>
```

- [ ] **Step 3: Run configuration and policy tests**

Run:

```powershell
php artisan config:clear
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/TurnstileTargetPolicyTest.php --no-coverage
```

Expected: all tests pass with no developer-machine environment dependency.

- [ ] **Step 4: Commit configuration**

```powershell
git add config/turnstile.php phpunit.xml
git commit -m "config: require approved turnstile targets"
```

### Task 3: Enforce the policy before every HTTP request

**Files:**
- Modify: `app/Services/TurnstileService.php:11-162`
- Modify: `tests/Unit/TurnstileServiceMqttGatewayTest.php`

**Interfaces:**
- Consumes: `TurnstileTargetPolicy` through constructor injection.
- Produces: no outbound HTTP request unless the policy returns a normalized URL; redirects disabled.

- [ ] **Step 1: Add failing service tests**

Add one direct-terminal test using `169.254.169.254` and one relay test using an unapproved origin. Both call `requestUnlock()`, assert `false`, and assert `Http::assertNothingSent()`. Keep the existing allowed MQTT relay payload test and configure its exact origin.

Add `use App\Services\HostAddressResolver;` and bind a deterministic safe result before resolving `TurnstileService` in this test class:

```php
protected function setUp(): void
{
    parent::setUp();

    $resolver = $this->createMock(HostAddressResolver::class);
    $resolver->method('resolve')->willReturn(['10.20.30.40']);
    $this->app->instance(HostAddressResolver::class, $resolver);
}
```

This keeps the existing configured hostname case independent of developer/CI DNS while still exercising runtime address validation.

Add these complete methods to the class:

```php
#[Test]
public function direct_metadata_target_is_rejected_before_http(): void
{
    Http::fake();
    [$gym, $terminal] = $this->terminal('169.254.169.254');

    $this->assertFalse(app(TurnstileService::class)->requestUnlock($gym->id, $terminal->id));
    Http::assertNothingSent();
}

#[Test]
public function unapproved_relay_origin_is_rejected_before_http(): void
{
    Http::fake();
    [$gym, $terminal] = $this->terminal(null, [
        'relay_driver' => 'mqtt_gateway',
        'relay_gateway_url' => 'http://evil.example.test',
    ]);

    $this->assertFalse(app(TurnstileService::class)->requestUnlock($gym->id, $terminal->id));
    Http::assertNothingSent();
}

#[Test]
public function approved_relay_redirect_is_not_followed(): void
{
    Http::fake([
        'http://relay-gateway.local/unlock' => Http::response('', 302, [
            'Location' => 'http://169.254.169.254/latest/meta-data',
        ]),
        '*' => Http::response(['unexpected' => true]),
    ]);
    [$gym, $terminal] = $this->terminal(null, [
        'relay_driver' => 'mqtt_gateway',
        'relay_gateway_url' => 'http://relay-gateway.local',
    ]);

    $this->assertFalse(app(TurnstileService::class)->requestUnlock($gym->id, $terminal->id));
    Http::assertSentCount(1);
}

/** @return array{0:Gym,1:Terminal} */
private function terminal(?string $ip, array $settings = []): array
{
    $gym = Gym::factory()->create();
    $terminal = Terminal::query()->create([
        'gym_id' => $gym->id,
        'name' => 'Policy test turnstile',
        'device_type' => 'turnstile_controller',
        'status' => 'online',
        'ip_address' => $ip,
        'settings' => $settings,
    ]);

    return [$gym, $terminal];
}
```

Add a relay redirect test whose approved origin returns `302 Location: http://169.254.169.254/latest/meta-data`; the implementation step below sets `allow_redirects` to false on both direct and relay requests.

- [ ] **Step 2: Run the service tests**

Run: `php -d memory_limit=512M vendor/bin/phpunit tests/Unit/TurnstileServiceMqttGatewayTest.php --no-coverage`

Expected: new forbidden-target tests fail because requests are still attempted.

- [ ] **Step 3: Inject and call the policy**

```php
public function __construct(private readonly TurnstileTargetPolicy $targetPolicy) {}
```

For direct requests:

```php
$url = $this->targetPolicy->directUrl((string) $terminal->ip_address, (string) $endpoint);
$response = Http::timeout($timeout)
    ->withOptions(['allow_redirects' => false])
    ->post($url, ['action' => 'unlock', 'duration' => $terminal->getSetting('unlock_duration', 3000)]);
```

For relay requests:

```php
$url = $this->targetPolicy->relayUrl($gatewayUrl, $endpoint);
$request = Http::timeout((float) config('turnstile.relay.gateway_timeout', 5))
    ->withOptions(['allow_redirects' => false]);
```

Catch `InvalidArgumentException`, log terminal ID and exception message only, and return `false`. Do not log the relay token or response body.

- [ ] **Step 4: Run service tests and commit**

Expected: allowed request tests pass and forbidden targets send no HTTP request.

```powershell
git add app/Services/TurnstileService.php tests/Unit/TurnstileServiceMqttGatewayTest.php
git commit -m "fix: constrain turnstile HTTP requests"
```

### Task 4: Reject unsafe settings before persistence

**Files:**
- Create: `app/Rules/AllowedTurnstileRelayUrl.php`
- Modify: `app/Http/Controllers/SettingsController.php:4626-4638`
- Modify: `tests/Feature/KioskPerTerminalSettingsTest.php:1305-1345`

**Interfaces:**
- Consumes: `TurnstileTargetPolicy::relayUrl()`.
- Produces: Laravel validation error for an unapproved gateway URL.

- [ ] **Step 1: Add settings validation tests**

The existing `turnstile_relay_settings_can_be_saved_to_gym_terminal_settings` test covers the approved `http://127.0.0.1:8787` origin. Add this rejected case:

```php
#[Test]
public function turnstile_relay_settings_reject_unapproved_network_targets(): void
{
    $gym = $this->createGymWithTerminalPackage();
    $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

    $response = $this->actingAs($owner)->from('/settings/integrations')->put(
        '/settings/integrations/turnstile-relay',
        [
            'name' => 'Unsafe turnstile',
            'location' => 'Reception',
            'relay_driver' => 'mqtt_gateway',
            'relay_gateway_url' => 'http://169.254.169.254/latest',
            'relay_gateway_token' => 'must-not-persist',
            'mqtt_topic_prefix' => '/dingtian/relay100',
            'relay_channel' => 1,
            'relay_pulse_ms' => 1000,
            'relay_contact_mode' => 'normally_open',
            'kiosk_terminal_ids' => 'front-kiosk-1',
        ],
    );

    $response->assertRedirect('/settings/integrations')
        ->assertSessionHasErrors('relay_gateway_url');
    $this->assertDatabaseMissing('terminals', [
        'gym_id' => $gym->id,
        'device_type' => 'turnstile_controller',
    ]);
}
```

- [ ] **Step 2: Create the validation rule**

```php
final class AllowedTurnstileRelayUrl implements ValidationRule
{
    public function __construct(private readonly TurnstileTargetPolicy $policy) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || trim((string) $value) === '') return;

        try {
            $this->policy->relayUrl((string) $value, '/unlock');
        } catch (InvalidArgumentException) {
            $fail('The relay gateway URL is not approved for this server.');
        }
    }
}
```

- [ ] **Step 3: Attach the rule in `SettingsController`**

```php
'relay_gateway_url' => [
    'nullable', 'url', 'max:255',
    app(AllowedTurnstileRelayUrl::class),
],
```

- [ ] **Step 4: Run all turnstile tests and commit**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/TurnstileTargetPolicyTest.php tests/Unit/TurnstileServiceMqttGatewayTest.php tests/Feature/KioskPerTerminalSettingsTest.php tests/Feature/KioskTurnstileRelayUnlockTest.php --no-coverage
```

Expected: all tests pass.

```powershell
git add app/Rules/AllowedTurnstileRelayUrl.php app/Http/Controllers/SettingsController.php tests/Feature/KioskPerTerminalSettingsTest.php
git commit -m "fix: validate turnstile relay settings"
```
