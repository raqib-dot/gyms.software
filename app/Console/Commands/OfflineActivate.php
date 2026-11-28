<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Offline\OfflineHubClient;
use App\Services\Offline\OfflineMode;
use Illuminate\Console\Command;
use Throwable;

/**
 * Connect this PC to a gym, once, over the internet.
 *
 * Run on the machine in the gym, by the installer or by hand. Everything after
 * this runs on the LAN; this is the only step that needs the outside world.
 */
class OfflineActivate extends Command
{
    protected $signature = 'offline:activate
        {--code= : The three-word activation code, made with offline:hub-code on the gym’s server}
        {--cloud= : The gym’s address, e.g. https://ironparadise.gyms.software}
        {--lan= : What the tablets should call this PC, e.g. http://192.168.1.50}
        {--label= : A name for this PC, shown to the gym}
        {--force : Activate again even though this PC is already connected}';

    protected $description = 'Connect this PC to a gym so it can keep the kiosks running offline';

    public function handle(OfflineMode $mode, OfflineHubClient $client): int
    {
        if (! $mode->isHub()) {
            $this->error('This install is not set up as a hub.');
            $this->line('Set OFFLINE_ROLE=hub in .env first.');

            return self::FAILURE;
        }

        if ($mode->isActivated() && ! $this->option('force')) {
            $this->warn('This PC is already connected to gym #'.$mode->gymId().'.');
            $this->line('Run again with --force to connect it to a different gym.');

            return self::SUCCESS;
        }

        $cloud = $this->option('cloud') ?: $mode->cloudUrl() ?: $this->ask('The gym’s web address');
        $code = $this->option('code') ?: $this->ask('The activation code (three words)');

        if (! is_string($cloud) || $cloud === '' || ! is_string($code) || $code === '') {
            $this->error('Both the gym’s address and an activation code are needed.');

            return self::FAILURE;
        }

        $lan = $this->option('lan') ?: $mode->lanUrl();

        try {
            $result = $client->activate($cloud, $code, array_filter([
                'label' => $this->option('label') ?: $mode->label(),
                'lan_url' => $lan,
                'app_version' => (string) config('app.version', ''),
            ]));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $written = $this->writeEnv([
            'OFFLINE_ROLE' => 'hub',
            'OFFLINE_HUB_UUID' => $result['hub_uuid'],
            'OFFLINE_HUB_TOKEN' => $result['token'],
            'OFFLINE_HUB_GYM_ID' => (string) $result['gym_id'],
            'OFFLINE_CLOUD_URL' => rtrim($cloud, '/'),
        ] + ($lan ? ['OFFLINE_HUB_LAN_URL' => $lan] : []));

        $this->info('Connected to '.($result['gym_name'] ?? 'gym #'.$result['gym_id']).'.');

        if (! $written) {
            // The token is said once and we have just failed to keep it.
            // Putting it on screen is the only way this PC still works.
            $this->newLine();
            $this->error('The settings file could not be written. Add these to .env by hand:');
            $this->line('OFFLINE_ROLE=hub');
            $this->line('OFFLINE_HUB_UUID='.$result['hub_uuid']);
            $this->line('OFFLINE_HUB_TOKEN='.$result['token']);
            $this->line('OFFLINE_HUB_GYM_ID='.$result['gym_id']);
            $this->line('OFFLINE_CLOUD_URL='.rtrim($cloud, '/'));

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('Next: php artisan offline:sync --pull    (this fetches the whole gym and may take a while)');

        return self::SUCCESS;
    }

    /**
     * Put the hub's identity in .env.
     *
     * @param  array<string, string>  $values
     */
    private function writeEnv(array $values): bool
    {
        $path = base_path('.env');

        if (is_file($path) && ! is_writable($path)) {
            return false;
        }

        $contents = is_file($path) ? (string) file_get_contents($path) : '';

        foreach ($values as $key => $value) {
            $line = $key.'='.$this->encodeEnvValue($value);
            $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

            if (preg_match($pattern, $contents) === 1) {
                // Replaced through a callback, not a replacement string. A
                // token is 64 random characters and `$1` in a replacement
                // string is a backreference, which would silently write
                // something other than the token we were given.
                $contents = (string) preg_replace_callback($pattern, static fn () => $line, $contents);

                continue;
            }

            $contents = rtrim($contents, "\r\n")."\n".$line."\n";
        }

        return file_put_contents($path, $contents) !== false;
    }

    /**
     * Quote a value for .env.
     *
     * The charlist holds actual control characters, not backslash + letter.
     * addcslashes escapes every character in the list literally, so a list
     * written '\n\r\t' would contain the letters n, r and t and turn a label
     * like "Front desk" into "F\ron\t desk".
     */
    private function encodeEnvValue(string $value): string
    {
        if ($value === '' || preg_match('/[\s#\'"`]/', $value) === 1) {
            return '"'.addcslashes($value, "\\\"\n\r\t\$").'"';
        }

        return $value;
    }
}
