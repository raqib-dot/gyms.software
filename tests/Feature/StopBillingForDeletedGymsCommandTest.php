<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Gyms deleted before deletes cancelled their platform subscription are
 * still being charged. The command finds those subscriptions by the gym they
 * name, lists them, and cancels them only when asked.
 */
class StopBillingForDeletedGymsCommandTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    private Gym $liveGym;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_deleted_gyms',
            'secret' => 'sk_test_deleted_gyms',
            'webhook_secret' => 'whsec_deleted_gyms',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $this->liveGym = Gym::factory()->create(['stripe_subscription_id' => 'sub_live_gym']);

        $this->stripe = FakeStripeHttpClient::install()
            ->stub('GET', '/v1/subscriptions', [
                'object' => 'list',
                'url' => '/v1/subscriptions',
                'has_more' => false,
                'data' => [
                    $this->subscription('sub_live_gym', 'active', ['gym_uuid' => (string) $this->liveGym->uuid]),
                    $this->subscription('sub_deleted_gym', 'active', ['gym_uuid' => '9d6c3f38-0000-4000-8000-00000000dead']),
                    $this->subscription('sub_deleted_and_ended', 'canceled', ['gym_uuid' => '9d6c3f38-0000-4000-8000-00000000beef']),
                    $this->subscription('sub_not_a_gym', 'active', []),
                ],
            ])
            ->stub('DELETE', '/v1/subscriptions/sub_deleted_gym', $this->subscription('sub_deleted_gym', 'canceled', []));
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function it_only_lists_without_apply(): void
    {
        $this->artisan('billing:stop-deleted-gym-subscriptions')
            ->expectsOutputToContain('sub_deleted_gym')
            ->doesntExpectOutputToContain('sub_live_gym')
            ->doesntExpectOutputToContain('sub_not_a_gym')
            ->assertSuccessful();

        $this->assertSame([], array_values(array_filter(
            $this->stripe->requests,
            static fn (array $request): bool => $request['method'] === 'DELETE',
        )));
    }

    #[Test]
    public function with_apply_it_cancels_only_the_deleted_gyms_subscription(): void
    {
        $this->artisan('billing:stop-deleted-gym-subscriptions', ['--apply' => true])
            ->expectsOutputToContain('Cancelled 1 of 1 subscription(s).')
            ->assertSuccessful();

        $this->stripe->assertCalled('DELETE', '/v1/subscriptions/sub_deleted_gym');
        $this->stripe->assertNotCalled('DELETE', '/v1/subscriptions/sub_live_gym');
        $this->stripe->assertNotCalled('DELETE', '/v1/subscriptions/sub_not_a_gym');
        $this->stripe->assertNotCalled('DELETE', '/v1/subscriptions/sub_deleted_and_ended');
    }

    #[Test]
    public function it_refuses_to_run_on_a_client_node(): void
    {
        config()->set('cluster.node_role', 'client');

        $this->artisan('billing:stop-deleted-gym-subscriptions', ['--apply' => true])->assertFailed();

        $this->assertSame([], $this->stripe->requests);
    }

    /**
     * @param  array<string, string>  $metadata
     * @return array<string, mixed>
     */
    private function subscription(string $id, string $status, array $metadata): array
    {
        return [
            'id' => $id,
            'object' => 'subscription',
            'status' => $status,
            'customer' => 'cus_'.$id,
            'metadata' => $metadata,
        ];
    }
}
