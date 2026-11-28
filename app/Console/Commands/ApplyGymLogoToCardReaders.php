<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\StripeTerminalReader;
use App\Services\StripeTerminalSplashScreenService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Put each gym's logo on the idle screen of its card readers.
 *
 * The logo normally goes on by itself when it changes or a new reader model
 * arrives. This catches the rest: gyms whose readers were set up before the
 * logo was drawn for them, and a reader added somewhere the request never
 * finished. A model already showing the logo is not sent again, so it is
 * cheap to run every day.
 */
class ApplyGymLogoToCardReaders extends Command
{
    protected $signature = 'card-readers:apply-logo
        {--gym= : Only this gym id}';

    protected $description = "Put each gym's logo on its card readers' idle screens where it is not there yet.";

    public function handle(StripeTerminalSplashScreenService $screens): int
    {
        if (! Schema::hasTable('stripe_terminal_readers')) {
            $this->info('There are no card readers on this node.');

            return self::SUCCESS;
        }

        $gymIds = StripeTerminalReader::query()
            ->withoutGlobalScopes()
            ->active()
            ->when($this->option('gym'), fn ($query, $gymId) => $query->where('gym_id', (int) $gymId))
            ->distinct()
            ->pluck('gym_id');

        $changed = 0;
        $failed = 0;

        foreach (Gym::query()->whereIn('id', $gymIds)->get() as $gym) {
            try {
                $count = $screens->applyLogo($gym);
            } catch (Throwable $e) {
                $failed++;
                $this->warn(sprintf('Gym %d (%s): %s', $gym->id, $gym->name, $e->getMessage()));

                continue;
            }

            if ($count > 0) {
                $changed++;
                $this->line(sprintf('Gym %d (%s): logo put on %d reader model(s).', $gym->id, $gym->name, $count));
            }
        }

        $this->info(sprintf('%d of %d gym(s) with card readers had their logo put on.', $changed, $gymIds->count()));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
