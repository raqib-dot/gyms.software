<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\OfflineHub;
use App\Models\OfflineHubEvent;
use App\Models\User;
use App\Services\Offline\OfflineHubActivationService;
use App\Services\Offline\OfflineMirrorApplier;
use App\Services\Offline\OfflineOutboxRecorder;
use App\Services\Offline\OfflineSyncService;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The PC in the gym has an app key of its own, never the server's.
 *
 * PINs are stored encrypted with the local key, so they have to cross in a
 * form both ends can read, or every PIN typed at a kiosk on the PC is
 * refused. QR codes name members by row id, which differs between the two,
 * so a code from the server must be refused on the PC. And a PC that is
 * stolen or replaced has to be stoppable.
 */
class OfflineHubPinsAndCodesTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private string $cloudKey;

    private string $hubKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
        $this->cloudKey = 'base64:'.base64_encode(random_bytes(32));
        $this->hubKey = 'base64:'.base64_encode(random_bytes(32));

        $this->actAsCloud();
    }

    #[Test]
    public function a_pin_pulled_from_the_server_works_on_the_pc(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();

        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage('24680'),
        ]);
        DB::table('users')->update(['updated_at' => now()->subMinutes(10)]);

        $row = collect(
            $this->hubHeaders($hub, $token)
                ->getJson('/api/offline/sync/pull?table=users&limit=500')
                ->assertOk()
                ->json('rows')
        )->firstWhere('uuid', $member->uuid);

        $this->assertStringStartsWith('offline-pin:v1:', $row['pin_code']);
        $this->assertStringNotContainsString('24680', $row['pin_code']);

        $this->actAsHub($hub, $token);

        // What the PC held before: the server's ciphertext, which its own key
        // cannot open, so the PIN matched nobody.
        $this->assertNull(User::findByPin((int) $this->gym->id, '24680'));

        app(OfflineMirrorApplier::class)->apply('users', [$row]);

        $this->assertSame((int) $member->id, (int) User::findByPin((int) $this->gym->id, '24680')?->id);
    }

    #[Test]
    public function a_pin_sealed_for_another_pc_leaves_the_members_pin_alone(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();

        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage('24680'),
        ]);
        DB::table('users')->update(['updated_at' => now()->subMinutes(10)]);

        $row = collect(
            $this->hubHeaders($hub, $token)->getJson('/api/offline/sync/pull?table=users&limit=500')->json('rows')
        )->firstWhere('uuid', $member->uuid);

        $this->actAsHub($hub, 'some-other-token');
        DB::table('users')->where('id', $member->id)->update(['pin_code' => User::encodePinForStorage('11223')]);

        app(OfflineMirrorApplier::class)->apply('users', [$row]);

        $this->assertSame((int) $member->id, (int) User::findByPin((int) $this->gym->id, '11223')?->id);
    }

    #[Test]
    public function a_pin_given_to_a_member_who_joined_on_the_pc_works_on_the_server(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();

        [$op, $uuid] = $this->registrationMadeOnThePc($hub, $token, '97531');

        $this->assertStringStartsWith('offline-pin:v1:', $op['row']['pin_code']);

        $this->actAsCloud();
        $this->pushRegistration($hub, $token, $op);

        $this->assertSame($uuid, User::findByPin((int) $this->gym->id, '97531')?->uuid);
    }

    #[Test]
    public function a_pin_the_server_gave_someone_else_during_the_outage_is_not_shared(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();

        $deskMember = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage('13579'),
        ]);

        [$op, $uuid] = $this->registrationMadeOnThePc($hub, $token, '13579');

        $this->actAsCloud();
        $this->pushRegistration($hub, $token, $op);

        // The new member lands without a PIN, and the PIN still signs in
        // the member who had it here.
        $this->assertNull(DB::table('users')->where('uuid', $uuid)->value('pin_code'));
        $this->assertSame((int) $deskMember->id, (int) User::findByPin((int) $this->gym->id, '13579')?->id);
    }

    #[Test]
    public function a_qr_code_from_the_server_is_refused_on_the_pc_even_with_the_same_key(): void
    {
        $member = User::factory()->member()->create(['gym_id' => $this->gym->id]);
        $code = MemberQrPayload::build((int) $member->id, (int) $this->gym->id);

        $this->assertNotNull(MemberQrPayload::decode($code));

        // Somebody copied the server's key onto the PC. The server's member
        // id means somebody else there, so the code must still not work.
        config(['offline.role' => 'hub']);

        $this->assertNull(MemberQrPayload::decode($code));

        $madeOnThePc = MemberQrPayload::build((int) $member->id, (int) $this->gym->id);
        $this->assertSame((int) $member->id, MemberQrPayload::decode($madeOnThePc)['member_id'] ?? null);
    }

    #[Test]
    public function staff_can_make_a_code_that_connects_a_pc(): void
    {
        $this->assertSame(0, Artisan::call('offline:hub-code', ['gym' => (string) $this->gym->id, '--label' => 'Front desk PC']));

        preg_match('/Activation code for .+: ([a-z]+ [a-z]+ [a-z]+)/', Artisan::output(), $matches);
        $this->assertNotEmpty($matches[1] ?? null, 'No code was printed.');

        $this->postJson('/api/offline/hubs/activate', ['code' => $matches[1]])->assertOk();

        $this->assertSame('Front desk PC', OfflineHub::query()->withoutGlobalScopes()->where('gym_id', $this->gym->id)->value('label'));
    }

    #[Test]
    public function a_stopped_pc_cannot_fetch_members_any_more(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();

        $this->hubHeaders($hub, $token)->getJson('/api/offline/sync/pull?table=users')->assertOk();

        $this->artisan('offline:hub-revoke', ['hub' => $hub->uuid, '--force' => true])->assertSuccessful();

        $this->assertSame(OfflineHub::STATUS_REVOKED, $hub->fresh()->status);
        $this->hubHeaders($hub, $token)->getJson('/api/offline/sync/pull?table=users')->assertStatus(401);
    }

    #[Test]
    public function a_heartbeat_cannot_point_the_kiosks_at_something_that_is_not_a_web_address(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();

        foreach (['javascript:alert(1)', 'http://user:secret@192.168.1.99', 'ftp://192.168.1.99', 'http://127.0.0.1:8080'] as $bad) {
            $this->hubHeaders($hub, $token)->postJson('/api/offline/hubs/heartbeat', ['lan_url' => $bad])->assertOk();
            $this->assertSame('http://192.168.1.50', $hub->fresh()->lan_url, $bad);
        }

        $this->hubHeaders($hub, $token)->postJson('/api/offline/hubs/heartbeat', ['lan_url' => 'http://192.168.1.60/'])->assertOk();
        $this->assertSame('http://192.168.1.60', $hub->fresh()->lan_url);
    }

    // ─────────────────────────────────────────────────────────────────────

    /**
     * A kiosk registration as the PC queues it, and the member's uuid. The
     * row is then removed, since both ends share one database here and on
     * the server it has not landed yet.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function registrationMadeOnThePc(OfflineHub $hub, string $token, string $pin): array
    {
        $this->actAsHub($hub, $token);

        $joiner = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'member_number' => 'PC-'.Str::upper(Str::random(6)),
            'pin_code' => User::encodePinForStorage($pin),
        ]);

        $op = app(OfflineOutboxRecorder::class)->upsert($joiner);
        DB::table('users')->where('id', $joiner->id)->delete();

        return [$op, (string) $joiner->uuid];
    }

    /** @param  array<string, mixed>  $op */
    private function pushRegistration(OfflineHub $hub, string $token, array $op): void
    {
        $eventId = (string) Str::uuid();

        $this->hubHeaders($hub, $token)->postJson('/api/offline/sync/push', [
            'events' => [[
                'event_id' => $eventId,
                'event_type' => OfflineHubEvent::TYPE_MEMBER_REGISTERED,
                'sequence_no' => 1,
                'ops' => [$op],
            ]],
        ])->assertOk()->assertJsonPath("acks.{$eventId}.status", OfflineHubEvent::STATUS_APPLIED);
    }

    /** @return array{hub: OfflineHub, token: string} */
    private function activate(): array
    {
        $activation = app(OfflineHubActivationService::class);
        $result = $activation->redeem($activation->issueCode($this->gym)['code'], ['lan_url' => 'http://192.168.1.50']);

        return ['hub' => $result['hub'], 'token' => $result['token']];
    }

    private function hubHeaders(OfflineHub $hub, string $token): self
    {
        return $this->withHeaders([
            'X-Offline-Hub' => $hub->uuid,
            'X-Offline-Token' => $token,
        ]);
    }

    private function actAsCloud(): void
    {
        config([
            'offline.role' => 'cloud',
            'offline.hub.uuid' => null,
            'offline.hub.token' => null,
            'offline.hub.gym_id' => null,
        ]);

        $this->useAppKey($this->cloudKey);
    }

    private function actAsHub(OfflineHub $hub, string $token): void
    {
        config([
            'offline.role' => 'hub',
            'offline.hub.uuid' => $hub->uuid,
            'offline.hub.token' => $token,
            'offline.hub.gym_id' => (int) $this->gym->id,
        ]);

        $this->useAppKey($this->hubKey);
    }

    private function useAppKey(string $key): void
    {
        config(['app.key' => $key, 'app.previous_keys' => []]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }
}
