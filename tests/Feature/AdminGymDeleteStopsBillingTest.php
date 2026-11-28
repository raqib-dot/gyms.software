<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\CloudflareSaasService;
use App\Services\GymDataPurgeService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Deleting a gym used to remove only our rows. Stripe kept renewing the gym's
 * platform subscription on the owner's card, and members' Direct Debits and
 * card subscriptions kept collecting, with nothing left here to show it or
 * stop it.
 */
class AdminGymDeleteStopsBillingTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        // Any Stripe call a test did not stub fails the test.
        $this->stripe = FakeStripeHttpClient::install();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_gym_delete',
            'secret' => 'sk_test_gym_delete',
            'webhook_secret' => 'whsec_gym_delete',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function deleting_a_paying_gym_cancels_its_platform_subscription(): void
    {
        $gym = Gym::factory()->subscribed()->create(['stripe_subscription_id' => 'sub_gym_delete']);

        $this->stripe
            ->stub('GET', '/v1/subscriptions/sub_gym_delete', ['id' => 'sub_gym_delete', 'object' => 'subscription', 'status' => 'active'])
            ->stub('DELETE', '/v1/subscriptions/sub_gym_delete', ['id' => 'sub_gym_delete', 'object' => 'subscription', 'status' => 'canceled']);

        $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        $this->stripe->assertCalled('DELETE', '/v1/subscriptions/sub_gym_delete');
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function the_gym_is_kept_when_stripe_does_not_cancel_its_subscription(): void
    {
        $gym = Gym::factory()->subscribed()->create(['stripe_subscription_id' => 'sub_gym_delete']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $this->stripe->stubError('GET', '/v1/subscriptions/sub_gym_delete', ['type' => 'api_error', 'message' => 'Stripe is down.'], 500);

        $response = $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'may still be charging')
            && str_contains($message, 'Nothing was deleted.'));

        $this->stripe->assertNotCalled('DELETE', '/v1/subscriptions/sub_gym_delete');
        // The row, and the subscription id on it, stay so the charge stays visible.
        $this->assertDatabaseHas('gyms', ['id' => $gym->id, 'stripe_subscription_id' => 'sub_gym_delete']);
        $this->assertDatabaseHas('users', ['id' => $member->id]);
    }

    #[Test]
    public function a_subscription_stripe_already_ended_is_not_cancelled_again(): void
    {
        $gym = Gym::factory()->create(['stripe_subscription_id' => 'sub_gym_ended']);

        $this->stripe->stub('GET', '/v1/subscriptions/sub_gym_ended', ['id' => 'sub_gym_ended', 'object' => 'subscription', 'status' => 'canceled']);

        $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        $this->stripe->assertNotCalled('DELETE', '/v1/subscriptions/sub_gym_ended');
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function a_subscription_linked_gyms_share_is_left_for_the_other_gym(): void
    {
        $gym = Gym::factory()->create(['stripe_subscription_id' => 'sub_shared']);
        Gym::factory()->create(['stripe_subscription_id' => 'sub_shared']);

        $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        $this->assertSame([], $this->stripe->requests);
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function the_gym_is_kept_while_members_still_pay_by_direct_debit(): void
    {
        $gym = Gym::factory()->subscribed()->create(['stripe_subscription_id' => 'sub_gym_delete']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $this->billingProfile($gym, $member, 'gocardless', 'SB000123', 'active');

        $response = $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error', '1 member still pays this gym by Direct Debit or card. Deleting the gym would leave those payments running with no record of them. Cancel their memberships first, then delete the gym.');

        // Refused before anything changed: the platform subscription was not touched.
        $this->assertSame([], $this->stripe->requests);
        $this->assertDatabaseHas('gyms', ['id' => $gym->id]);
        $this->assertDatabaseHas('users', ['id' => $member->id]);
    }

    #[Test]
    public function stopped_member_subscriptions_do_not_block_the_delete(): void
    {
        $gym = Gym::factory()->create();
        $first = User::factory()->member()->create(['gym_id' => $gym->id]);
        $second = User::factory()->member()->create(['gym_id' => $gym->id]);
        $this->billingProfile($gym, $first, 'gocardless', 'SB000124', 'cancelled');
        $this->billingProfile($gym, $second, 'stripe', 'sub_member_done', 'canceled');

        $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function the_hosting_node_refuses_a_delete_purge_while_members_pay_but_not_a_move(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $this->billingProfile($gym, $member, 'stripe', 'sub_member_live', 'active');

        $purges = app(GymDataPurgeService::class);

        $refused = $purges->purgeSingleDbGym($gym);
        $this->assertFalse($refused['success']);
        $this->assertSame(1, $refused['members_still_paying']);
        $this->assertDatabaseHas('gyms', ['id' => $gym->id]);

        // After a move the subscriptions carry on at the new node, so the old
        // node's copy is still removed.
        $moved = $purges->purgeSingleDbGym($gym, true);
        $this->assertTrue($moved['success']);
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function a_gym_on_a_client_node_is_checked_at_stripe_before_its_data_there_is_purged(): void
    {
        [$gym, $node] = $this->remoteGym('sub_remote_gym');

        $this->stripe
            ->stub('GET', '/v1/subscriptions/sub_remote_gym', ['id' => 'sub_remote_gym', 'object' => 'subscription', 'status' => 'active'])
            ->stub('DELETE', '/v1/subscriptions/sub_remote_gym', ['id' => 'sub_remote_gym', 'object' => 'subscription', 'status' => 'canceled']);

        $stripeCallsAtPurge = null;
        Http::fake([
            $node->url.'/api/internal/tenants/purge-single-db*' => function () use (&$stripeCallsAtPurge) {
                $stripeCallsAtPurge = array_map(
                    static fn (array $request): string => $request['method'].' '.$request['path'],
                    $this->stripe->requests,
                );

                return Http::response(['success' => true]);
            },
        ]);

        $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        // Read before the purge, cancelled after it.
        $this->assertSame(['GET /v1/subscriptions/sub_remote_gym'], $stripeCallsAtPurge);
        $this->stripe->assertCalled('DELETE', '/v1/subscriptions/sub_remote_gym');
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function a_gym_on_a_client_node_keeps_its_data_when_stripe_cannot_be_checked(): void
    {
        [$gym, $node] = $this->remoteGym('sub_remote_gym');

        $this->stripe->stubError('GET', '/v1/subscriptions/sub_remote_gym', ['type' => 'api_error', 'message' => 'Stripe is down.'], 500);
        Http::fake([$node->url.'/*' => Http::response(['success' => true])]);

        $response = $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'may still be charging')
            && str_contains($message, 'Nothing was deleted.'));

        // The node was never asked to purge.
        Http::assertNothingSent();
        $this->assertDatabaseHas('gyms', ['id' => $gym->id, 'stripe_subscription_id' => 'sub_remote_gym']);
    }

    #[Test]
    public function a_failed_cancel_after_the_node_purged_is_finished_by_deleting_again(): void
    {
        [$gym, $node] = $this->remoteGym('sub_remote_gym');

        $this->stripe
            ->stub('GET', '/v1/subscriptions/sub_remote_gym', ['id' => 'sub_remote_gym', 'object' => 'subscription', 'status' => 'active'])
            ->stubSequence('DELETE', '/v1/subscriptions/sub_remote_gym', [
                [['error' => ['type' => 'api_error', 'message' => 'Stripe is down.']], 500],
                [['id' => 'sub_remote_gym', 'object' => 'subscription', 'status' => 'canceled']],
            ]);

        Http::fake([
            $node->url.'/api/internal/tenants/purge-single-db*' => Http::sequence()
                ->push(['success' => true, 'purged_gym_id' => 41])
                // The retry finds nothing left to purge on the node.
                ->push(['success' => true, 'message' => 'Gym not found on this node (already purged).']),
        ]);

        $first = $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym));

        $first->assertRedirect(route('admin.gyms.show', $gym));
        $first->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'may still be charging')
            && str_contains($message, "The gym's data on {$node->name} was removed.")
            && str_contains($message, 'The gym itself was not deleted. Delete it again to finish.'));
        $this->assertDatabaseHas('gyms', ['id' => $gym->id, 'stripe_subscription_id' => 'sub_remote_gym']);

        $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        $this->assertCount(2, $this->stripe->requestsFor('DELETE', '/v1/subscriptions/sub_remote_gym'));
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function a_subscription_this_stripe_account_does_not_have_is_named_after_the_delete(): void
    {
        $gym = Gym::factory()->create(['stripe_subscription_id' => 'sub_other_account']);

        $this->stripe->stubError('GET', '/v1/subscriptions/sub_other_account', [
            'type' => 'invalid_request_error',
            'code' => 'resource_missing',
            'message' => 'No such subscription: sub_other_account',
        ], 404);

        $response = $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.index'));
        $response->assertSessionHas('success', 'Gym deleted and tenant data purged successfully. Stripe has no subscription sub_other_account on this account. If the gym was billed on an earlier Stripe account, check that account and cancel it there.');
        $this->stripe->assertNotCalled('DELETE', '/v1/subscriptions/sub_other_account');
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function a_subscription_stripe_will_not_show_this_server_stops_the_delete(): void
    {
        $gym = Gym::factory()->create(['stripe_subscription_id' => 'sub_forbidden']);

        $this->stripe->stubError('GET', '/v1/subscriptions/sub_forbidden', [
            'type' => 'invalid_request_error',
            'message' => 'The provided key does not have access to this subscription.',
        ], 403);

        $response = $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error', "Stripe would not show this server the gym's subscription sub_forbidden, so it may belong to another Stripe account and still be charging. "
            ."Cancel it in that account, clear the link with php artisan billing:reset-stale-stripe-links --gym={$gym->id}, then delete the gym. Nothing was deleted.");
        $this->assertDatabaseHas('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function the_admin_is_told_the_subscription_was_cancelled_when_a_later_step_fails(): void
    {
        $gym = Gym::factory()->subscribed()->create([
            'stripe_subscription_id' => 'sub_gym_delete',
            'cloudflare_hostname_id' => 'cf_host_1',
        ]);

        $this->stripe
            ->stub('GET', '/v1/subscriptions/sub_gym_delete', ['id' => 'sub_gym_delete', 'object' => 'subscription', 'status' => 'active'])
            ->stub('DELETE', '/v1/subscriptions/sub_gym_delete', ['id' => 'sub_gym_delete', 'object' => 'subscription', 'status' => 'canceled']);

        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('isEnabled')->andReturn(true);
        $cloudflare->shouldReceive('deleteCustomHostname')->with('cf_host_1')->andReturn(['success' => false, 'message' => 'Cloudflare API timed out']);
        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        $response = $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error', 'Cloudflare hostname deletion failed: Cloudflare API timed out. Its Stripe subscription sub_gym_delete was cancelled. The gym itself was not deleted. Delete it again to finish.');
        $this->assertDatabaseHas('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function the_multi_database_delete_cancels_the_subscription_too(): void
    {
        config()->set('tenancy.mode', 'multi_db');

        $paying = Gym::factory()->subscribed()->create(['stripe_subscription_id' => 'sub_multi_db']);
        $unreadable = Gym::factory()->subscribed()->create(['stripe_subscription_id' => 'sub_multi_db_down']);

        $this->stripe
            ->stub('GET', '/v1/subscriptions/sub_multi_db', ['id' => 'sub_multi_db', 'object' => 'subscription', 'status' => 'active'])
            ->stub('DELETE', '/v1/subscriptions/sub_multi_db', ['id' => 'sub_multi_db', 'object' => 'subscription', 'status' => 'canceled'])
            ->stubError('GET', '/v1/subscriptions/sub_multi_db_down', ['type' => 'api_error', 'message' => 'Stripe is down.'], 500);

        $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $paying))
            ->assertRedirect(route('admin.gyms.index'));

        $this->stripe->assertCalled('DELETE', '/v1/subscriptions/sub_multi_db');
        $this->assertSoftDeleted('gyms', ['id' => $paying->id]);

        $this->actingAs($this->admin())
            ->delete(route('admin.gyms.destroy', $unreadable))
            ->assertRedirect(route('admin.gyms.show', $unreadable))
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'Nothing was deleted.'));

        $this->assertNotSoftDeleted('gyms', ['id' => $unreadable->id]);
    }

    /**
     * @return array{0: Gym, 1: ServerNode}
     */
    private function remoteGym(string $subscriptionId): array
    {
        // Calls to a node are signed as this admin node.
        $adminNode = ServerNode::query()->create([
            'name' => 'admin-delete',
            'url' => 'https://admin-delete.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);

        $node = ServerNode::query()->create([
            'name' => 'client-delete-1',
            'url' => 'https://client-delete-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'server_node_id' => $node->id,
            'stripe_subscription_id' => $subscriptionId,
        ]);

        return [$gym, $node];
    }

    private function admin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    private function billingProfile(Gym $gym, User $member, string $provider, string $subscriptionId, string $status): void
    {
        MemberBillingProfile::query()->withoutGlobalScope('gym')->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => $provider,
            'payment_mode' => $provider === 'stripe' ? 'card' : 'direct_debit',
            'provider_subscription_id' => $subscriptionId,
            'subscription_status' => $status,
        ]);
    }
}
