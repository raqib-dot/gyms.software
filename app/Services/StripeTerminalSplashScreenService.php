<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\StripeTerminalReader;
use App\Support\Payments\MonochromePng;
use App\Support\Payments\ReaderScreenFromLogo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Stripe\File;
use Stripe\StripeClient;

/**
 * The picture a card reader shows while it waits for the next payment.
 *
 * Stripe does not hold this per reader. It holds it per reader model, inside a
 * Configuration, and a Configuration applies to every reader at a location. A
 * gym has one location, so a picture uploaded here reaches every reader of
 * that model the gym owns, and no other gym's.
 *
 * If the gym already gave its location a Configuration in the Stripe dashboard
 * — for tipping, say — that one is updated rather than replaced, so nothing
 * they set there is lost.
 *
 * Models do not all take the same picture. A WisePad 3 screen shows two
 * colours and reads only a PNG, and Stripe warns that a reader handed
 * something it cannot draw may stop connecting, so that one is reduced to
 * black and white here before it is uploaded.
 *
 * Unless the gym says otherwise, every model shows the gym's logo, drawn here
 * at that model's size. A gym with a light logo gets it on a dark screen; a
 * gym with only its main logo gets that on a white one. The logo follows the
 * gym: a new logo, or a reader of a model the gym had not owned before, puts
 * it on the readers again. A picture the gym uploaded itself is never
 * replaced by the logo, and nor is a model the gym took the logo off.
 */
class StripeTerminalSplashScreenService
{
    /**
     * Where the gym's current pictures are remembered. Stripe only hands back
     * a file id, which says nothing to an owner, so the file name and the date
     * are kept here for the settings page.
     */
    private const SETTING_PATH = 'payments.providers.stripe.terminal.splash_screens';

    /** Stripe's limits: a still picture under 2 MB, a GIF under 4 MB. */
    private const MAX_STILL_BYTES = 2 * 1024 * 1024;

    private const MAX_GIF_BYTES = 4 * 1024 * 1024;

    /** What a model is showing, as remembered in the gym's settings. */
    public const SOURCE_LOGO = 'logo';

    public const SOURCE_UPLOAD = 'upload';

    /** The gym took the picture off, so the logo is not put back on its own. */
    public const SOURCE_NONE = 'none';

    /**
     * Bumped when the way a logo is drawn changes, so every reader showing a
     * logo is drawn again the next time the logo is applied.
     */
    private const LOGO_DRAWING_VERSION = 1;

    /**
     * Where the gyms already due a logo this request are kept. It lives in the
     * container rather than a static, so it goes with the application that
     * will run them and a fresh one never inherits a stale list.
     */
    private const PENDING_LOGO_SYNCS = 'stripe-terminal.pending-logo-syncs';

    public function __construct(
        private readonly StripeMemberBillingService $billing,
        private readonly StripeTerminalService $terminal,
    ) {}

    /**
     * One row per reader model the gym owns that can show its own picture.
     *
     * @return array<int, array{device_type: string, name: string, width: int, height: int, accept: string, rule: string, spec: array<string, string>, formats: array<int, string>, reaches: string, source: string, filename: string, uploaded_at: string, logo_available: bool}>
     */
    public function rowsFor(Gym $gym): array
    {
        $accountId = $this->terminal->connectedAccountId($gym);
        $saved = $this->savedScreens($gym, $accountId);
        $logoAvailable = $this->logoFor($gym) !== null && ReaderScreenFromLogo::available();

        return $this->terminal->availableReaders($gym)
            ->map(static fn (StripeTerminalReader $reader): string => trim((string) $reader->device_type))
            ->unique()
            ->filter(static fn (string $type): bool => StripeTerminalReader::splashScreenFor($type) !== null)
            ->map(function (string $type) use ($saved, $logoAvailable): array {
                $screen = StripeTerminalReader::splashScreenFor($type);

                return [
                    'device_type' => $type,
                    'name' => StripeTerminalReader::modelNameFor($type),
                    'width' => (int) $screen['width'],
                    'height' => (int) $screen['height'],
                    'accept' => $this->acceptAttribute($screen['formats']),
                    'rule' => $this->ruleFor($screen),
                    'spec' => self::specFor($type),
                    'formats' => $screen['formats'],
                    'reaches' => in_array($type, StripeTerminalReader::MOBILE_DEVICE_TYPES, true)
                        // A handheld has no connection of its own, so nothing
                        // reaches it until a tablet next takes hold of it.
                        ? 'The reader picks it up next time a terminal connects to it.'
                        : 'The reader picks it up within 10 minutes.',
                    'source' => $this->sourceOf($saved[$type] ?? null),
                    'filename' => (string) ($saved[$type]['filename'] ?? ''),
                    'uploaded_at' => (string) ($saved[$type]['uploaded_at'] ?? ''),
                    'logo_available' => $logoAvailable,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * What a picture for one model has to be, one line per rule, for the
     * upload form. The server checks the same rules in assertImageFits().
     *
     * @return array{formats: string, size: string, orientation: string, file_size: string, colour: string}
     */
    public static function specFor(string $deviceType): array
    {
        $screen = StripeTerminalReader::splashScreenFor($deviceType);
        if ($screen === null) {
            throw new RuntimeException('That reader model cannot show a custom screen.');
        }

        $names = array_map(strtoupper(...), $screen['formats']);
        $takesGif = in_array('gif', $screen['formats'], true);

        return [
            'formats' => count($names) === 1
                ? $names[0].' only'
                : implode(', ', array_slice($names, 0, -1)).' or '.end($names),
            'size' => sprintf('%d x %d pixels exactly', $screen['width'], $screen['height'])
                .($takesGif ? ' (a GIF can be any size, it is scaled to fit)' : ''),
            'orientation' => $screen['height'] > $screen['width'] ? 'Portrait (taller than wide)' : 'Landscape (wider than tall)',
            'file_size' => $takesGif ? 'Under 2 MB, or under 4 MB for a GIF' : 'Under 2 MB',
            'colour' => $screen['monochrome']
                ? 'Black and white screen. Your picture is turned into black and white, so use bold shapes and dark on light.'
                : 'Full colour',
        ];
    }

    /**
     * The picture rules for every model that can show one, for the guide
     * that sits under the upload rows.
     *
     * @return array<int, array{device_type: string, name: string, spec: array<string, string>}>
     */
    public static function allSpecs(): array
    {
        return array_map(static fn (string $type): array => [
            'device_type' => $type,
            'name' => StripeTerminalReader::modelNameFor($type),
            'spec' => self::specFor($type),
        ], StripeTerminalReader::splashScreenDeviceTypes());
    }

    /**
     * What the file picker offers, so a model that takes only a PNG does not
     * let someone pick a JPG and find out after uploading it.
     *
     * @param  array<int, string>  $formats
     */
    private function acceptAttribute(array $formats): string
    {
        $types = [
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
        ];

        return implode(',', array_map(static fn (string $format): string => $types[$format], $formats));
    }

    /**
     * The one line under a row that says what that model will take.
     *
     * @param  array{width: int, height: int, formats: array<int, string>, monochrome: bool}  $screen
     */
    private function ruleFor(array $screen): string
    {
        $size = $screen['width'].' x '.$screen['height'].' pixels';

        if ($screen['monochrome']) {
            return sprintf('PNG at %s, under 2 MB. This screen shows two colours, so the picture goes on it in black and white.', $size);
        }

        return sprintf('JPG or PNG at %s, under 2 MB. A GIF is scaled to fit and can be up to 4 MB.', $size);
    }

    /**
     * Put a picture on every reader of one model at the gym.
     */
    public function upload(Gym $gym, string $deviceType, UploadedFile $image): void
    {
        $deviceType = trim($deviceType);
        $this->assertImageFits($deviceType, $image);

        [$client, $options, $accountId] = $this->clientFor($gym);
        $locationId = $this->terminal->ensureLocation($gym, $client, $options);

        $reduced = $this->reducedCopy($deviceType, $image);

        try {
            $fileId = $this->uploadFile($client, $options, $reduced ?? (string) $image->getRealPath());
        } finally {
            if ($reduced !== null) {
                @unlink($reduced);
            }
        }

        $this->applyToLocation($gym, $client, $options, $locationId, [
            $deviceType => ['splashscreen' => $fileId],
        ]);

        $saved = $this->savedScreens($gym, $accountId);
        $saved[$deviceType] = [
            'source' => self::SOURCE_UPLOAD,
            'file_id' => $fileId,
            'filename' => mb_substr((string) $image->getClientOriginalName(), 0, 120),
            'uploaded_at' => now()->toIso8601String(),
        ];
        $this->saveScreens($gym, $accountId, $saved);
    }

    /**
     * A two-colour version of the picture on disk, or null for a model whose
     * screen takes the picture as it is.
     *
     * Stripe accepts a colour file for a WisePad 3 without complaint; it is
     * the reader that then cannot draw it, so the reduction happens before
     * Stripe is asked. It goes to a real file rather than memory because the
     * Stripe SDK will only upload from one.
     */
    private function reducedCopy(string $deviceType, UploadedFile $image): ?string
    {
        if (! (StripeTerminalReader::splashScreenFor($deviceType)['monochrome'] ?? false)) {
            return null;
        }

        $original = @file_get_contents((string) $image->getRealPath());
        if ($original === false) {
            throw new RuntimeException('The picture could not be read. Try uploading it again.');
        }

        // Converted before the temporary file exists, so a picture this
        // cannot read leaves nothing behind on the way out.
        return $this->temporaryFile(MonochromePng::convert($original));
    }

    private function temporaryFile(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'splash');
        if ($path === false) {
            throw new RuntimeException('The picture could not be prepared. Try uploading it again.');
        }

        file_put_contents($path, $bytes);

        return $path;
    }

    /**
     * Upload one picture to Stripe as a reader screen and return its file id.
     *
     * @param  array<string, mixed>  $options
     */
    private function uploadFile(StripeClient $client, array $options, string $path): string
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new RuntimeException('The picture could not be read. Try uploading it again.');
        }

        try {
            $file = $client->files->create([
                'purpose' => File::PURPOSE_TERMINAL_READER_SPLASHSCREEN,
                'file' => $handle,
            ], $options);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        return (string) $file->id;
    }

    /**
     * Apply the logo to this gym's readers once the current request is done.
     *
     * It talks to Stripe, so it waits until the page has gone back to whoever
     * changed the logo or added the reader, and a gym that gains three readers
     * in one sync is only drawn for once.
     */
    public static function applyLogoLater(Gym $gym): void
    {
        $gymId = (int) $gym->id;
        $app = app();

        if (! $app->bound(self::PENDING_LOGO_SYNCS)) {
            $app->instance(self::PENDING_LOGO_SYNCS, new \ArrayObject);
        }

        $pending = $app->make(self::PENDING_LOGO_SYNCS);
        if ($gymId <= 0 || isset($pending[$gymId])) {
            return;
        }

        $pending[$gymId] = true;

        $app->terminating(static function () use ($gymId, $pending): void {
            unset($pending[$gymId]);

            $gym = Gym::query()->find($gymId);
            if ($gym === null) {
                return;
            }

            try {
                app(self::class)->applyLogo($gym);
            } catch (\Throwable $e) {
                Log::warning('Could not put the gym logo on its card readers.', [
                    'gym_id' => $gymId,
                    'message' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * Put the gym's logo on each reader model it owns that is not showing a
     * picture of the gym's own choosing, and take a logo off where the gym no
     * longer has one.
     *
     * A model already showing this logo is left alone, so this is safe to run
     * as often as anything changes. $deviceType limits it to one model and,
     * because the gym asked for that model by name, puts the logo on it even
     * over a picture the gym uploaded or after the gym had taken it off.
     *
     * @return int the number of models changed
     */
    public function applyLogo(Gym $gym, ?string $deviceType = null): int
    {
        // Without GD nothing can be drawn, and a logo already on the readers
        // is better left there than taken off because this server lacks it.
        $accountId = $this->terminal->connectedAccountId($gym);
        if ($accountId === '' || ! ReaderScreenFromLogo::available()) {
            return 0;
        }

        $types = $this->terminal->availableReaders($gym)
            ->map(static fn (StripeTerminalReader $reader): string => trim((string) $reader->device_type))
            ->unique()
            ->filter(static fn (string $type): bool => StripeTerminalReader::splashScreenFor($type) !== null)
            ->filter(static fn (string $type): bool => $deviceType === null || $type === trim($deviceType))
            ->values();

        if ($types->isEmpty()) {
            return 0;
        }

        $saved = $this->savedScreens($gym, $accountId);
        $logo = $this->logoFor($gym);

        $changes = [];
        foreach ($types as $type) {
            $source = $this->sourceOf($saved[$type] ?? null);

            if ($deviceType === null && in_array($source, [self::SOURCE_UPLOAD, self::SOURCE_NONE], true)) {
                continue;
            }

            if ($logo === null) {
                // The gym removed its logo, so the readers stop showing it.
                if ($source === self::SOURCE_LOGO) {
                    $changes[$type] = null;
                }

                continue;
            }

            if ($source !== self::SOURCE_LOGO || ($saved[$type]['logo_hash'] ?? '') !== $this->logoHash($logo, $type)) {
                $changes[$type] = $logo;
            }
        }

        if ($changes === []) {
            return 0;
        }

        [$client, $options, $accountId] = $this->clientFor($gym);
        $locationId = $this->terminal->ensureLocation($gym, $client, $options);

        $settings = [];
        foreach ($changes as $type => $change) {
            if ($change === null) {
                $settings[$type] = ['splashscreen' => ''];
                unset($saved[$type]);

                continue;
            }

            $fileId = $this->uploadLogoScreen($client, $options, $type, $change);
            $settings[$type] = ['splashscreen' => $fileId];
            $saved[$type] = [
                'source' => self::SOURCE_LOGO,
                'file_id' => $fileId,
                'filename' => '',
                'logo_hash' => $this->logoHash($change, $type),
                'uploaded_at' => now()->toIso8601String(),
            ];
        }

        $this->applyToLocation($gym, $client, $options, $locationId, $settings);
        $this->saveScreens($gym, $accountId, $saved);

        return count($changes);
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array{bytes: string, dark: bool}  $logo
     */
    private function uploadLogoScreen(StripeClient $client, array $options, string $deviceType, array $logo): string
    {
        $screen = StripeTerminalReader::splashScreenFor($deviceType);
        $png = ReaderScreenFromLogo::draw($logo['bytes'], (int) $screen['width'], (int) $screen['height'], $logo['dark'], $screen['monochrome']);

        // Already two colours; this only puts it in the exact PNG shape the
        // reader asks for.
        if ($screen['monochrome']) {
            $png = MonochromePng::convert($png);
        }

        $path = $this->temporaryFile($png);

        try {
            return $this->uploadFile($client, $options, $path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * The logo a reader screen should carry, and whether it goes on a dark
     * background: the light logo on a dark screen when the gym has one,
     * otherwise its main logo on a white screen. Null when the gym has
     * neither on this server's disk.
     *
     * @return array{bytes: string, dark: bool}|null
     */
    private function logoFor(Gym $gym): ?array
    {
        foreach (['logo_light_path' => true, 'logo_path' => false] as $column => $dark) {
            $path = ltrim((string) ($gym->{$column} ?? ''), '/');

            // Only the gym's own folder, as GymMediaController serves it.
            if ($path === '' || str_contains($path, '..') || ! str_starts_with($path, 'gyms/'.(int) $gym->id.'/')) {
                continue;
            }

            $disk = Storage::disk('local');
            if (! $disk->exists($path)) {
                continue;
            }

            $bytes = (string) $disk->get($path);
            if ($bytes !== '') {
                return ['bytes' => $bytes, 'dark' => $dark];
            }
        }

        return null;
    }

    /**
     * @param  array{bytes: string, dark: bool}  $logo
     */
    private function logoHash(array $logo, string $deviceType): string
    {
        return sha1(implode('|', [
            self::LOGO_DRAWING_VERSION,
            $deviceType,
            $logo['dark'] ? 'dark' : 'light',
            sha1($logo['bytes']),
        ]));
    }

    /**
     * What a remembered screen is. Pictures saved before the logo existed
     * carry no source, and they were all uploads.
     *
     * @param  array<string, string>|null  $screen
     */
    private function sourceOf(?array $screen): string
    {
        if ($screen === null) {
            return '';
        }

        return (string) ($screen['source'] ?? self::SOURCE_UPLOAD);
    }

    /**
     * Take the gym's picture off one model.
     *
     * A picture the gym uploaded gives way to the gym's logo when there is
     * one. Taking the logo itself off goes back to Stripe's own screen, and
     * the logo stays off that model until the gym asks for it again.
     *
     * @return string what the model shows now: SOURCE_LOGO or SOURCE_NONE
     */
    public function remove(Gym $gym, string $deviceType): string
    {
        $deviceType = trim($deviceType);
        if (StripeTerminalReader::splashScreenFor($deviceType) === null) {
            throw new RuntimeException('That reader model cannot show a custom screen.');
        }

        $saved = $this->savedScreens($gym, $this->terminal->connectedAccountId($gym));
        $showing = $this->sourceOf($saved[$deviceType] ?? null);

        if ($showing !== self::SOURCE_LOGO && ReaderScreenFromLogo::available() && $this->logoFor($gym) !== null) {
            $this->applyLogo($gym, $deviceType);

            return self::SOURCE_LOGO;
        }

        [$client, $options, $accountId] = $this->clientFor($gym);
        $locationId = $this->terminal->ensureLocation($gym, $client, $options);

        $location = $client->terminal->locations->retrieve($locationId, [], $options);
        $configurationId = trim((string) ($location->configuration_overrides ?? ''));

        // No configuration means no picture of ours is on the readers, so
        // there is nothing to take off.
        if ($configurationId !== '') {
            $client->terminal->configurations->update($configurationId, [
                $deviceType => ['splashscreen' => ''],
            ], $options);
        }

        $saved = $this->savedScreens($gym, $accountId);
        $saved[$deviceType] = ['source' => self::SOURCE_NONE];
        $this->saveScreens($gym, $accountId, $saved);

        return self::SOURCE_NONE;
    }

    /**
     * Write settings into the location's Configuration, making one if the
     * location has none.
     *
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $settings
     */
    private function applyToLocation(Gym $gym, StripeClient $client, array $options, string $locationId, array $settings): void
    {
        $location = $client->terminal->locations->retrieve($locationId, [], $options);
        $configurationId = trim((string) ($location->configuration_overrides ?? ''));

        if ($configurationId !== '') {
            $client->terminal->configurations->update($configurationId, $settings, $options);

            return;
        }

        $configuration = $client->terminal->configurations->create($settings + [
            'name' => mb_substr((string) $gym->name, 0, 100),
        ], $options);

        $client->terminal->locations->update($locationId, [
            'configuration_overrides' => (string) $configuration->id,
        ], $options);
    }

    /**
     * Refuse a picture Stripe or the reader would refuse, and say which rule
     * it broke.
     *
     * Stripe crops nothing: a JPG or PNG has to be the screen's exact size. A
     * GIF is the exception, which Stripe scales to fit — on the models that
     * take one at all.
     */
    private function assertImageFits(string $deviceType, UploadedFile $image): void
    {
        $size = StripeTerminalReader::splashScreenFor($deviceType);
        if ($size === null) {
            throw new RuntimeException('That reader model cannot show a custom screen.');
        }

        if (! $image->isValid()) {
            throw new RuntimeException('The picture did not upload. Try again.');
        }

        $allowed = array_intersect_key([
            'jpg' => IMAGETYPE_JPEG,
            'png' => IMAGETYPE_PNG,
            'gif' => IMAGETYPE_GIF,
        ], array_flip($size['formats']));

        $details = @getimagesize((string) $image->getRealPath());
        $type = is_array($details) ? (int) ($details[2] ?? 0) : 0;

        if (! in_array($type, $allowed, true)) {
            throw new RuntimeException(sprintf(
                'A %s takes %s. Save the picture in that format and upload it again.',
                StripeTerminalReader::modelNameFor($deviceType),
                $this->formatList($size['formats'])
            ));
        }

        $bytes = (int) $image->getSize();

        if ($type === IMAGETYPE_GIF) {
            if ($bytes >= self::MAX_GIF_BYTES) {
                throw new RuntimeException('A GIF has to be smaller than 4 MB.');
            }

            return;
        }

        if ($bytes >= self::MAX_STILL_BYTES) {
            throw new RuntimeException('A JPG or PNG has to be smaller than 2 MB.');
        }

        if ((int) $details[0] !== $size['width'] || (int) $details[1] !== $size['height']) {
            throw new RuntimeException(sprintf(
                'A %s screen is %d x %d pixels and this picture is %d x %d. Resize it to %d x %d and upload it again.',
                StripeTerminalReader::modelNameFor($deviceType),
                $size['width'],
                $size['height'],
                (int) $details[0],
                (int) $details[1],
                $size['width'],
                $size['height']
            ));
        }
    }

    /**
     * "a PNG", or "a JPG, PNG or GIF".
     *
     * @param  array<int, string>  $formats
     */
    private function formatList(array $formats): string
    {
        $names = array_map(strtoupper(...), $formats);

        if (count($names) === 1) {
            return 'a '.$names[0];
        }

        $last = array_pop($names);

        return 'a '.implode(', ', $names).' or '.$last;
    }

    /**
     * @return array{0: StripeClient, 1: array<string, string>, 2: string}
     */
    private function clientFor(Gym $gym): array
    {
        $credentials = $this->billing->credentialsForGym($gym);
        $accountId = (string) $credentials['connected_account_id'];

        return [
            new StripeClient((string) $credentials['secret']),
            ['stripe_account' => $accountId],
            $accountId,
        ];
    }

    /**
     * The pictures remembered for the gym's current Stripe account. A gym that
     * has moved to another account has none there yet, whatever the old one had.
     *
     * @return array<string, array<string, string>>
     */
    private function savedScreens(Gym $gym, string $accountId): array
    {
        $saved = data_get($gym->settings ?? [], self::SETTING_PATH);

        if (! is_array($saved) || $accountId === '' || (string) ($saved['account_id'] ?? '') !== $accountId) {
            return [];
        }

        return is_array($saved['screens'] ?? null) ? $saved['screens'] : [];
    }

    /**
     * @param  array<string, array<string, string>>  $screens
     */
    private function saveScreens(Gym $gym, string $accountId, array $screens): void
    {
        // ensureLocation() may have saved the gym since it was loaded.
        $gym->refresh();

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, self::SETTING_PATH, [
            'account_id' => $accountId,
            'screens' => $screens,
        ]);
        $gym->forceFill(['settings' => $settings])->save();
    }
}
