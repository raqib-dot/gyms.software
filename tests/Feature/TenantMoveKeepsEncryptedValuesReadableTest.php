<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\User;
use App\Services\TenantMigrationService;
use App\Services\TenantMoveSecrets;
use App\Services\TwoFactorAuthenticationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every node has an app key of its own. A gym moved to another node must
 * still have working member PINs, two-factor and payment tokens there.
 */
class TenantMoveKeepsEncryptedValuesReadableTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '48213';

    private const RECOVERY_CODES = ['ABCD-EFGH', 'JKLM-NPQR'];

    private string $twoFactorSecret = '';

    private string $kioskToken = '';

    private string $kioskSecret = '';

    #[Test]
    public function values_exported_by_a_node_are_readable_after_import_under_another_app_key(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = $this->gymWithEncryptedValues();

        $export = $this->postJson('/api/internal/tenants/export-single-db-package', ['gym_uuid' => $gym->uuid]);
        $export->assertOk();

        $this->importUnderAnotherAppKey($gym, (string) $export->json('package_encoding'), (string) $export->json('package_data'));

        $this->assertEncryptedValuesReadable($gym);
    }

    #[Test]
    public function values_exported_by_the_admin_node_are_readable_after_import_under_another_app_key(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = $this->gymWithEncryptedValues();

        $exportLocal = new \ReflectionMethod(TenantMigrationService::class, 'exportSingleDbPackageLocal');
        $export = $exportLocal->invoke(app(TenantMigrationService::class), $gym);
        $this->assertTrue($export['success'] ?? false, (string) ($export['message'] ?? ''));

        $this->importUnderAnotherAppKey($gym, (string) $export['package_encoding'], (string) $export['package_data']);

        $this->assertEncryptedValuesReadable($gym);
    }

    #[Test]
    public function a_package_from_a_node_on_an_older_build_still_imports(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = $this->gymWithEncryptedValues();

        $export = $this->postJson('/api/internal/tenants/export-single-db-package', ['gym_uuid' => $gym->uuid]);
        $export->assertOk();

        // An older build sends the stored values only.
        $package = json_decode((string) gzdecode(base64_decode((string) $export->json('package_data'), true)), true, 512, JSON_THROW_ON_ERROR);
        foreach ($package['users'] as $i => $row) {
            unset($package['users'][$i][TenantMoveSecrets::READABLE]);
        }
        foreach ($package['tables'] as $table => $rows) {
            foreach ($rows as $i => $row) {
                unset($package['tables'][$table][$i][TenantMoveSecrets::READABLE]);
            }
        }

        $this->postJson('/api/internal/tenants/import-single-db-package', [
            'gym' => ['uuid' => $gym->uuid, 'name' => $gym->name],
            'package_encoding' => 'json',
            'package_data' => json_encode($package, JSON_THROW_ON_ERROR),
        ])->assertOk()->assertJson(['success' => true]);

        // Same app key here, so the stored values copied as they are still open.
        $this->assertEncryptedValuesReadable($gym);
    }

    private function gymWithEncryptedValues(): Gym
    {
        $gym = Gym::factory()->create();

        User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'is_active' => true,
            'email' => 'member@move.example.test',
            'pin_code' => User::encodePinForStorage(self::PIN),
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'email' => 'owner@move.example.test',
        ]);

        $this->twoFactorSecret = app(TwoFactorAuthenticationService::class)->enable($owner);
        $owner->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => encrypt(json_encode(self::RECOVERY_CODES)),
        ])->save();

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'OR000MOVE',
            'access_token' => 'sandbox_access_token_move',
            'refresh_token' => 'sandbox_refresh_token_move',
        ]);

        $link = KioskLink::rotateForGym($gym->id, 'check_in');
        $this->kioskToken = (string) $link->token();
        $this->kioskSecret = (string) $link->secret();
        $this->assertNotSame('', $this->kioskToken);

        return $gym;
    }

    private function importUnderAnotherAppKey(Gym $gym, string $encoding, string $data): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');

        $this->postJson('/api/internal/tenants/import-single-db-package', [
            'gym' => ['uuid' => $gym->uuid, 'name' => $gym->name],
            'package_encoding' => $encoding,
            'package_data' => $data,
        ])->assertOk()->assertJson(['success' => true]);
    }

    private function assertEncryptedValuesReadable(Gym $gym): void
    {
        $member = User::query()->where('email', 'member@move.example.test')->firstOrFail();
        $this->assertSame($member->id, User::findByPin($gym->id, self::PIN)?->id, 'The member PIN is refused after the move.');

        $owner = User::query()->where('email', 'owner@move.example.test')->firstOrFail();
        $twoFactor = app(TwoFactorAuthenticationService::class);
        $this->assertSame($this->twoFactorSecret, $twoFactor->getSecret($owner));
        $this->assertSame(self::RECOVERY_CODES, $twoFactor->getRecoveryCodes($owner));

        $connection = GymPaymentConnection::query()->where('gym_id', $gym->id)->firstOrFail();
        $this->assertSame('sandbox_access_token_move', $connection->access_token);
        $this->assertSame('sandbox_refresh_token_move', $connection->refresh_token);

        $link = KioskLink::query()->where('gym_id', $gym->id)->whereNull('revoked_at')->firstOrFail();
        $this->assertSame($this->kioskToken, $link->token());
        $this->assertSame($this->kioskSecret, $link->secret());
    }
}
