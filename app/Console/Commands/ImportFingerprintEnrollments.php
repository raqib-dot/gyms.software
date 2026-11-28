<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class ImportFingerprintEnrollments extends Command
{
    protected $signature = 'biometric:import-fingerprint-enrollments
        {path? : Path to enrollments.json (default: kiosk-service/enrollments.json)}
        {--dry-run : Show what would change without writing to the database}';

    protected $description = 'Import kiosk-service enrollments.json templates into users.biometric_template in MySQL.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $path = $this->argument('path');
        $path = is_string($path) && $path !== ''
            ? $path
            : base_path('kiosk-service/enrollments.json');

        if (!is_file($path)) {
            $this->error("File not found: {$path}");
            return Command::FAILURE;
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            $this->error("Unable to read file: {$path}");
            return Command::FAILURE;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['gyms']) || !is_array($decoded['gyms'])) {
            $this->error('Invalid enrollments.json format (expected { gyms: { ... } }).');
            return Command::FAILURE;
        }

        $updated = 0;
        $skipped = 0;
        $missingUsers = 0;

        foreach ($decoded['gyms'] as $gymId => $gymPayload) {
            if (!is_array($gymPayload) || !isset($gymPayload['users']) || !is_array($gymPayload['users'])) {
                continue;
            }

            foreach ($gymPayload['users'] as $userId => $record) {
                $templates = $record['templates'] ?? null;
                if (!is_array($templates) || count($templates) === 0) {
                    $skipped++;
                    continue;
                }

                $templates = array_values(array_filter(array_map(function ($t) {
                    return is_string($t) ? trim($t) : null;
                }, $templates), fn ($t) => is_string($t) && $t !== ''));

                if (count($templates) === 0) {
                    $skipped++;
                    continue;
                }

                $user = User::withTrashed()->find((int) $userId);
                if (!$user) {
                    $missingUsers++;
                    continue;
                }

                if ((int) $user->gym_id !== (int) $gymId) {
                    $this->warn("Skip user_id={$userId}: user.gym_id={$user->gym_id} does not match gym_id={$gymId} from enrollments.json");
                    $skipped++;
                    continue;
                }

                $enrollmentId = sprintf('enroll:%d:%d', (int) $gymId, (int) $userId);
                $storedTemplates = count($templates) > 1 ? json_encode($templates) : $templates[0];
                $enrolledAt = null;

                if (isset($record['updated_at']) && is_string($record['updated_at']) && $record['updated_at'] !== '') {
                    try {
                        $enrolledAt = \Illuminate\Support\Carbon::parse($record['updated_at']);
                    } catch (\Throwable) {
                        $enrolledAt = null;
                    }
                }

                $updates = [
                    'biometric_template' => $storedTemplates,
                    'fingerprint_id' => $enrollmentId,
                    'fingerprint_enrolled_at' => $enrolledAt ?? now(),
                    'has_biometric_enrolled' => true,
                ];

                $this->line(sprintf(
                    '[%s] gym=%s user=%s templates=%d',
                    $dryRun ? 'dry-run' : 'import',
                    $gymId,
                    $userId,
                    count($templates)
                ));

                if (!$dryRun) {
                    $user->update($updates);
                }

                $updated++;
            }
        }

        $this->info("Done. updated={$updated} skipped={$skipped} missing_users={$missingUsers}");

        return Command::SUCCESS;
    }
}
