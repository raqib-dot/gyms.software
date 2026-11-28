<?php

namespace Tests\Feature;

use App\Jobs\NotifyGymOwnerNodeReadyJob;
use App\Mail\GymNodeReadyMail;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\Setting;
use App\Models\User;
use App\Services\GymBillingSyncService;
use App\Services\GymNodeReadyNotifier;
use App\Services\TenantMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class GymNodeReadyEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');
        // Tenant hosts follow the same base domain Cloudflare provisioning uses (DB setting first).
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
    }

    public function test_signup_keeps_the_chosen_password_encrypted_for_the_node_ready_email(): void
    {
        $response = $this->withSession([
            'registration_wizard.verified_email' => 'owner@example.test',
            'registration_wizard.verified_at' => now()->toIso8601String(),
            'registration_wizard.transactional_consent' => true,
        ])->post(route('register.details'), [
            'gym_name' => 'Password Gym',
            'first_name' => 'Owner',
            'last_name' => 'One',
            'password' => 'ChosenAtSignup123!',
            'password_confirmation' => 'ChosenAtSignup123!',
        ]);

        $response->assertRedirect(route('register.packages.show'));

        $gym = Gym::query()->where('name', 'Password Gym')->firstOrFail();
        $stored = (string) data_get($gym->settings, 'onboarding.signup_credentials.password_encrypted');

        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('ChosenAtSignup123!', json_encode($gym->settings));
        $this->assertSame('ChosenAtSignup123!', Crypt::decryptString($stored));

        $owner = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $this->assertSame('ChosenAtSignup123!', GymNodeReadyNotifier::signupPasswordFor($gym, $owner));
    }

    public function test_notifier_emails_login_link_username_and_chosen_password_once_the_gym_answers_on_its_node(): void
    {
        Mail::fake();
        Http::fake([
            'https://iron-paradise.gyms.software/gym/login' => Http::response('<form>login</form>', 200),
        ]);

        [$gym, $owner, $node] = $this->gymOnDedicatedNode(password: 'ChosenAtSignup123!');

        $result = app(GymNodeReadyNotifier::class)->verifyAndNotify($gym);

        $this->assertSame(GymNodeReadyNotifier::STATUS_SENT, $result['status']);
        $this->assertSame('https://iron-paradise.gyms.software/gym/login', $result['login_url']);

        Mail::assertSent(GymNodeReadyMail::class, function (GymNodeReadyMail $mail) use ($owner): bool {
            $this->assertTrue($mail->hasTo($owner->email));
            $this->assertSame('https://iron-paradise.gyms.software/gym/login', $mail->loginUrl);
            $this->assertSame('ChosenAtSignup123!', $mail->password);
            $this->assertSame('London, United Kingdom', $mail->nodeCity);

            $html = $mail->render();
            $this->assertStringContainsString('https://iron-paradise.gyms.software/gym/login', $html);
            $this->assertStringContainsString($owner->email, $html);
            $this->assertStringContainsString('ChosenAtSignup123!', $html);
            $this->assertStringContainsString('Login link:', $html);
            $this->assertStringContainsString('Username:', $html);
            $this->assertStringContainsString('https://iron-paradise.gyms.software/member/login', $html);
            $this->assertStringContainsString('Iron Paradise is live', $html);

            return true;
        });

        $gym->refresh();
        $this->assertSame('sent', data_get($gym->settings, 'server.owner_email.status'));
        $this->assertNotNull(data_get($gym->settings, 'server.owner_email.sent_at'));
        // The password is only ever kept until this email goes out.
        $this->assertNull(data_get($gym->settings, 'onboarding.signup_credentials'));

        // Running again does not send twice.
        $again = app(GymNodeReadyNotifier::class)->verifyAndNotify($gym);
        $this->assertSame(GymNodeReadyNotifier::STATUS_SKIPPED, $again['status']);
        Mail::assertSent(GymNodeReadyMail::class, 1);
    }

    public function test_notifier_omits_the_password_when_it_no_longer_matches_the_account(): void
    {
        Mail::fake();
        Http::fake(['*' => Http::response('ok', 200)]);

        [$gym, $owner] = $this->gymOnDedicatedNode(password: 'ChosenAtSignup123!');
        $owner->forceFill(['password' => Hash::make('ChangedSince456!')])->save();

        $result = app(GymNodeReadyNotifier::class)->verifyAndNotify($gym);

        $this->assertSame(GymNodeReadyNotifier::STATUS_SENT, $result['status']);
        Mail::assertSent(GymNodeReadyMail::class, function (GymNodeReadyMail $mail): bool {
            $this->assertNull($mail->password);
            $html = $mail->render();
            $this->assertStringContainsString('the one you chose at signup', $html);
            $this->assertStringContainsString('/forgot-password?surface=gym', $html);
            $this->assertStringNotContainsString('ChosenAtSignup123!', $html);

            return true;
        });
    }

    public function test_notifier_waits_while_the_gym_address_is_not_live_yet(): void
    {
        Mail::fake();
        Http::fake(['*' => Http::response('not found', 404)]);

        [$gym] = $this->gymOnDedicatedNode(password: 'ChosenAtSignup123!');

        $result = app(GymNodeReadyNotifier::class)->verifyAndNotify($gym);

        $this->assertSame(GymNodeReadyNotifier::STATUS_WAITING, $result['status']);
        $this->assertStringContainsString('HTTP 404', $result['message']);
        Mail::assertNothingSent();
        $this->assertSame('waiting', data_get($gym->fresh()->settings, 'server.owner_email.status'));
        // The password stays until the email actually goes.
        $this->assertNotNull(data_get($gym->fresh()->settings, 'onboarding.signup_credentials.password_encrypted'));
    }

    public function test_notifier_does_nothing_for_a_gym_on_a_shared_node(): void
    {
        Mail::fake();
        Http::fake(['*' => Http::response('ok', 200)]);

        $node = $this->node('Shared EU', 'https://shared-eu.gyms.software');
        $gym = Gym::factory()->create(['subdomain' => 'shared-gym', 'server_node_id' => $node->id]);
        User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $result = app(GymNodeReadyNotifier::class)->verifyAndNotify($gym);

        $this->assertSame(GymNodeReadyNotifier::STATUS_SKIPPED, $result['status']);
        Mail::assertNothingSent();
    }

    public function test_job_releases_while_waiting_and_marks_failure_after_the_last_try(): void
    {
        Mail::fake();
        Http::fake(['*' => Http::response('nope', 404)]);

        [$gym] = $this->gymOnDedicatedNode();

        $job = Mockery::mock(NotifyGymOwnerNodeReadyJob::class, [(int) $gym->id])->makePartial();
        $job->shouldReceive('attempts')->andReturn(1);
        $job->shouldReceive('release')->once()->with(30);
        $job->handle(app(GymNodeReadyNotifier::class));

        $lastTry = Mockery::mock(NotifyGymOwnerNodeReadyJob::class, [(int) $gym->id])->makePartial();
        $lastTry->shouldReceive('attempts')->andReturn(12);
        $lastTry->shouldNotReceive('release');
        $lastTry->handle(app(GymNodeReadyNotifier::class));

        $this->assertSame('verification_failed', data_get($gym->fresh()->settings, 'server.owner_email.status'));
        Mail::assertNothingSent();
        // The email is never going out, so the kept password goes with it.
        $this->assertNull(data_get($gym->fresh()->settings, 'onboarding.signup_credentials'));
    }

    public function test_finishing_onboarding_onto_the_dedicated_node_queues_the_email_job(): void
    {
        Queue::fake();
        Mail::fake();

        $node = $this->node('Iron Paradise lhr', 'https://lhr-iron-paradise.gyms.software', maxTenants: 1);

        $gym = Gym::factory()->create([
            'name' => 'Iron Paradise',
            'subdomain' => 'iron-paradise',
            'server_node_id' => null,
            'pending_server_node_id' => $node->id,
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => [
                    'domain_email' => ['completed' => true],
                    'address' => ['completed' => true],
                    'server' => ['completed' => true],
                    'plans' => ['completed' => true],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => null,
        ]);

        ServerNodeLaunch::query()->create([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'server_node_id' => $node->id,
            'requested_by_user_id' => $owner->id,
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'progress_percent' => 100,
            'request_payload' => ['vultr_region' => 'lhr'],
        ]);

        // The real migration is heavy; stand in for it but keep the hook that queues the email.
        $migration = Mockery::mock(TenantMigrationService::class);
        $migration->shouldReceive('migrate')
            ->once()
            ->andReturnUsing(function (Gym $gymArg, ServerNode $target): array {
                $gymArg->update(['server_node_id' => $target->id]);
                GymNodeReadyNotifier::queueIfDedicatedNode($gymArg->fresh(), $target);

                return ['success' => true];
            });
        $this->app->instance(TenantMigrationService::class, $migration);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->andReturnNull();
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $this->actingAs($owner)->post(route('owner.onboarding.complete'))->assertRedirect();

        Queue::assertPushed(NotifyGymOwnerNodeReadyJob::class, fn (NotifyGymOwnerNodeReadyJob $job) => $job->gymId === (int) $gym->id);
    }

    public function test_queue_helper_ignores_shared_nodes(): void
    {
        Queue::fake();

        $node = $this->node('Shared EU', 'https://shared-eu.gyms.software');
        $gym = Gym::factory()->create(['server_node_id' => $node->id]);

        $this->assertFalse(GymNodeReadyNotifier::queueIfDedicatedNode($gym, $node));
        Queue::assertNothingPushed();
    }

    /**
     * @return array{0: Gym, 1: User, 2: ServerNode}
     */
    private function gymOnDedicatedNode(?string $password = null): array
    {
        $node = $this->node('Iron Paradise lhr', 'https://lhr-iron-paradise.gyms.software', maxTenants: 1);

        $gym = Gym::factory()->create([
            'name' => 'Iron Paradise',
            'subdomain' => 'iron-paradise',
            'custom_domain' => null,
            'server_node_id' => $node->id,
            'pending_server_node_id' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@iron-paradise.test',
            'password' => Hash::make($password ?? 'Whatever123!'),
        ]);

        if ($password !== null) {
            GymNodeReadyNotifier::rememberSignupPassword($gym, $password);
        }

        ServerNodeLaunch::query()->create([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'server_node_id' => $node->id,
            'requested_by_user_id' => $owner->id,
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'progress_percent' => 100,
            'request_payload' => ['vultr_region' => 'lhr', 'vultr_plan' => 'vc2-1c-1gb'],
        ]);

        return [$gym->fresh(), $owner, $node];
    }

    private function node(string $name, string $url, ?int $maxTenants = null): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => $url,
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => $maxTenants,
        ]);
    }
}
