<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Gym;
use App\Models\KioskLink;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

$gymIdArg = $argv[1] ?? '1';
$gymId = ctype_digit((string) $gymIdArg) ? (int) $gymIdArg : 1;

$rawToken = $argv[2] ?? 'DEV_KIOSK_POS_2026_02_03_GYM_1';
$shortCode = $argv[3] ?? 'DEVPOS2026';
$outFile = $argv[4] ?? (__DIR__ . '/../.tmp-kiosk-pos-token.txt');

$gym = Gym::query()->find($gymId);
if (!$gym) {
    $gym = Gym::query()->orderBy('id')->first();
}

if (!$gym) {
    fwrite(STDERR, "No gyms found in DB\n");
    exit(1);
}

$staff = User::query()
    ->where('gym_id', $gym->id)
    ->whereIn('role', ['gym_owner', 'gym_admin', 'gym_trainer', 'software_admin'])
    ->orderBy('id')
    ->first();

$staffId = $staff?->id;

$rawToken = trim($rawToken);
if ($rawToken === '') {
    fwrite(STDERR, "Token cannot be empty\n");
    exit(1);
}

$hash = hash('sha256', $rawToken);

// Revoke any existing active POS token for this gym so resolution is deterministic.
KioskLink::query()
    ->where('gym_id', $gym->id)
    ->where('type', KioskLink::TYPE_POS)
    ->whereNull('revoked_at')
    ->update(['revoked_at' => now()]);

$attrs = [
    'gym_id' => $gym->id,
    'type' => KioskLink::TYPE_POS,
    'token_hash' => $hash,
    'token_encrypted' => Crypt::encryptString($rawToken),
    'token_prefix' => substr($rawToken, 0, 12),
    'last_used_at' => null,
    'revoked_at' => null,
    'created_by' => $staffId,
];

if (Schema::hasColumn('kiosk_links', 'short_code')) {
    $attrs['short_code'] = strtoupper(trim($shortCode));
}

$link = KioskLink::updateOrCreate(['token_hash' => $hash], $attrs);

file_put_contents($outFile, $rawToken);

echo json_encode([
    'gym_id' => $gym->id,
    'gym_name' => $gym->name,
    'gym_package_id' => $gym->gym_package_id,
    'epos_feature_enabled' => $gym->hasFeature('epos'),
    'staff_id' => $staffId,
    'token' => $rawToken,
    'short_code' => $link->short_code ?? null,
    'kiosk_pos_url' => "/kiosk/{$rawToken}/pos",
], JSON_UNESCAPED_SLASHES) . PHP_EOL;
