<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\OfflineHub;
use App\Services\Offline\OfflineHubActivationService;
use App\Services\Offline\OfflineMode;
use Illuminate\Console\Command;

/**
 * Make the code a gym's PC needs to connect for offline mode.
 *
 * Run on the server that hosts the gym. The code is kept in this server's
 * cache, so the PC must be pointed at this same server when it activates.
 * There is no page for this yet; until there is, platform staff run it and
 * read the three words to whoever is at the PC.
 */
class OfflineHubCode extends Command
{
    protected $signature = 'offline:hub-code
        {gym : The gym’s id or uuid}
        {--label= : A name for the PC, shown by offline:status}';

    protected $description = 'Make a one-time code that connects a gym’s PC for offline mode';

    public function handle(OfflineMode $mode, OfflineHubActivationService $activation): int
    {
        if ($mode->isHub()) {
            $this->error('Run this on the gym’s server, not on the PC in the gym.');

            return self::FAILURE;
        }

        $gym = $this->resolveGym((string) $this->argument('gym'));

        if (! $gym instanceof Gym) {
            $this->error('No gym matches "'.$this->argument('gym').'".');

            return self::FAILURE;
        }

        $label = trim((string) ($this->option('label') ?? ''));
        $code = $activation->issueCode($gym, $label === '' ? null : $label);

        $this->info('Activation code for '.$gym->name.': '.$code['display']);
        $this->line('It works once, for '.OfflineHubActivationService::CODE_TTL_MINUTES.' minutes.');
        $this->line('On the PC: php artisan offline:activate --code="'.$code['display'].'"');

        $connected = OfflineHub::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('status', OfflineHub::STATUS_ACTIVE)
            ->get();

        if ($connected->isNotEmpty()) {
            // A new PC does not switch the old one off. If it is being
            // replaced, the old one still holds a copy of every member.
            $this->newLine();
            $this->warn('This gym already has '.$connected->count().' PC(s) connected:');

            foreach ($connected as $hub) {
                $this->line('  '.$hub->uuid.'  '.($hub->label ?? 'no name').'  last heard '.($hub->last_seen_at?->diffForHumans() ?? 'never'));
            }

            $this->line('If one is being replaced, stop it with: php artisan offline:hub-revoke <id>');
        }

        return self::SUCCESS;
    }

    private function resolveGym(string $identifier): ?Gym
    {
        $identifier = trim($identifier);

        if ($identifier === '') {
            return null;
        }

        if (ctype_digit($identifier)) {
            return Gym::query()->find((int) $identifier);
        }

        return Gym::query()->where('uuid', $identifier)->first();
    }
}
