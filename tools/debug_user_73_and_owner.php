<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';

/** @var Kernel $kernel */
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$emails = ['ironparadise@gym.software'];

$users = User::withTrashed()
    ->whereIn('email', $emails)
    ->orWhere('id', 73)
    ->orderBy('id')
    ->get(['id', 'email', 'role', 'gym_id', 'is_active', 'approved_at', 'deleted_at', 'created_at', 'updated_at']);

$rows = $users->map(function (User $u): array {
    return [
        'id' => $u->id,
        'email' => $u->email,
        'role' => $u->role,
        'gym_id_raw' => $u->getAttributes()['gym_id'] ?? null,
        'gym_id_prop' => $u->gym_id,
        'gym_relation_exists' => $u->gym()->exists(),
        'is_active' => $u->is_active,
        'approved_at' => (string) $u->approved_at,
        'deleted_at' => (string) $u->deleted_at,
        'created_at' => (string) $u->created_at,
        'updated_at' => (string) $u->updated_at,
    ];
})->values()->all();

echo json_encode(['users' => $rows], JSON_PRETTY_PRINT) . PHP_EOL;
