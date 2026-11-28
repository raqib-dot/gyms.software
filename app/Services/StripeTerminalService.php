<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\StripeTerminalReader;
use App\Support\Payments\PaymentProviderCountryEligibility;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * Registering and keeping track of a gym's card readers.
 *
 * Everything here runs against the gym's own Stripe account, not the platform's,
 * because gym charges are direct charges — with direct charges the locations and
 * the readers belong to the connected account, and every call carries its id.
 *
 * Taking money on a reader is a separate job; this class only gets a reader onto
 * the account and keeps the local list honest. See StripeTerminalPaymentService.
 */
class StripeTerminalService
{
    /**
     * Where a gym's Terminal location id is kept. Stripe will not list
     * locations by anything we know, so losing this id means making a second
     * location rather than finding the first.
     */
    private const LOCATION_SETTING_PATH = 'payments.providers.stripe.terminal.location_id';

    public function __construct(
        private readonly StripeMemberBillingService $billing,
    ) {}

    /**
     * The readers a gym can actually use right now.
     *
     * Readers registered against a Stripe account the gym has since replaced
     * are left in the table but never offered: their ids mean nothing on the
     * new account, and a payment addressed to one would fail at the till.
     */
    public function availableReaders(Gym $gym): Collection
    {
        $accountId = $this->connectedAccountId($gym);
        if ($accountId === '') {
            return collect();
        }

        return StripeTerminalReader::query()
            ->where('gym_id', (int) $gym->id)
            ->active()
            ->where('stripe_account_id', $accountId)
            ->orderBy('label')
            ->get();
    }

    /**
     * The gym's connected account id, or '' when Stripe is not usable for it.
     */
    public function connectedAccountId(Gym $gym): string
    {
        try {
            return trim((string) $this->billing->credentialsForGym($gym)['connected_account_id']);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Register the reader whose screen is showing this pairing code.
     *
     * The code is generated per attempt and expires, so a gym that mistypes it
     * has to generate another one — Stripe's own error is passed through rather
     * than reworded, because it is the only thing that says which happened.
     */
    public function registerReader(Gym $gym, string $registrationCode, string $label): StripeTerminalReader
    {
        $code = trim($registrationCode);
        if ($code === '') {
            throw new RuntimeException('Enter the pairing code shown on the reader.');
        }

        $credentials = $this->billing->credentialsForGym($gym);
        $accountId = (string) $credentials['connected_account_id'];
        $client = new StripeClient((string) $credentials['secret']);
        $options = ['stripe_account' => $accountId];

        $locationId = $this->ensureLocation($gym, $client, $options);

        $reader = $client->terminal->readers->create([
            'registration_code' => $code,
            'location' => $locationId,
            'label' => $this->normalizeLabel($label, $code),
            'metadata' => [
                'gym_id' => (string) $gym->id,
            ],
        ], $options);

        return $this->storeReader($gym, $accountId, $reader);
    }

    /**
     * Add a Bluetooth reader from Settings, before any tablet has met it.
     *
     * Stripe has nothing to register here: it learns about a handheld the first
     * time a tablet connects to it. What the gym gives us is the model and the
     * serial number printed on the reader, and that is enough to name it and
     * put it next to a terminal. The tablet at that terminal is then told which
     * serial to look for, so it pairs with this reader and not with whichever
     * one happens to be switched on nearby.
     */
    public function addBluetoothReader(Gym $gym, string $deviceType, string $serialNumber, string $label): StripeTerminalReader
    {
        if (StripeTerminalReader::connectionFor($deviceType) !== StripeTerminalReader::CONNECTION_BLUETOOTH) {
            throw new RuntimeException('That model registers with a pairing code, not a serial number.');
        }

        // Readers report their serial in capitals with no spaces, and the
        // tablet compares it character for character before it charges a card.
        $serial = strtoupper((string) preg_replace('/\s+/', '', $serialNumber));
        if ($serial === '') {
            throw new RuntimeException('Enter the serial number printed on the reader.');
        }

        return $this->registerMobileReader($gym, [
            'serial_number' => $serial,
            'device_type' => $deviceType,
            'label' => $label,
            'seen_by_tablet' => false,
            // Typed by a person on the settings page, so it is the name —
            // whatever the row happens to be called already.
            'named_by_gym' => true,
        ]);
    }

    /**
     * Record a Bluetooth reader a till or kiosk has just connected to.
     *
     * There is no pairing code for one of these. The device advertises itself
     * over Bluetooth, somebody picks it on the tablet, the Terminal SDK there
     * attaches it to the gym's location — and only then does Stripe have a
     * reader at all. So the tablet reports it here afterwards, and the serial
     * is the identity: it is the one thing known at every stage, and the one
     * thing the till later checks to be sure it is charging the device in its
     * own room rather than one in another.
     *
     * @param  array{serial_number: string, device_type?: string, label?: string, stripe_reader_id?: string, stripe_location_id?: string, seen_by_tablet?: bool, named_by_gym?: bool, allow_create?: bool}  $reported
     */
    /**
     * Write down what the tablet holding a handheld says it is doing.
     *
     * No Stripe call: Stripe knows nothing about a Bluetooth reader beyond the
     * row it made when the tablet first attached it to a location, and reports
     * every handheld as offline for ever after. The tablet is the only witness
     * to pairing and to the compulsory firmware update a first pairing pulls
     * down, and this is where its word is kept so the Terminals page can show
     * it.
     *
     * Matched on serial, because that is a handheld's identity — it may have
     * no Stripe id at all until the first connection succeeds.
     *
     * @param  array{serial_number?: string, state?: string, update_progress?: int|null}  $reported
     */
    public function recordHandheldState(Gym $gym, array $reported): ?StripeTerminalReader
    {
        $serial = trim((string) ($reported['serial_number'] ?? ''));
        if ($serial === '') {
            return null;
        }

        $state = trim((string) ($reported['state'] ?? ''));
        $allowed = [
            StripeTerminalReader::PAIRING_STATE_PAIRING,
            StripeTerminalReader::PAIRING_STATE_UPDATING,
            StripeTerminalReader::PAIRING_STATE_CONNECTED,
        ];

        $reader = StripeTerminalReader::query()
            ->where('gym_id', (int) $gym->id)
            ->where('serial_number', $serial)
            ->whereNull('archived_at')
            ->first();

        if (! $reader instanceof StripeTerminalReader) {
            return null;
        }

        // An unknown state means "nothing is happening" rather than an error:
        // the tablet has gone quiet or let the reader go, and the page should
        // fall back to what Stripe knows.
        $state = in_array($state, $allowed, true) ? $state : null;

        $progress = $reported['update_progress'] ?? null;
        $progress = $state === StripeTerminalReader::PAIRING_STATE_UPDATING && $progress !== null
            ? max(0, min(100, (int) $progress))
            : null;

        $reader->forceFill([
            'pairing_state' => $state,
            'update_progress' => $progress,
            'heard_from_at' => now(),
        ])->save();

        return $reader;
    }

    public function registerMobileReader(Gym $gym, array $reported): StripeTerminalReader
    {
        // Settings stores a typed serial in capitals with no spaces, so a
        // reported one is folded the same way before it is looked up. Without
        // this, "match the serial the gym entered" would come down to how the
        // SDK happened to capitalise it.
        $serial = strtoupper((string) preg_replace('/\s+/', '', (string) ($reported['serial_number'] ?? '')));
        if ($serial === '') {
            throw new RuntimeException('The till did not say which reader it connected to.');
        }

        $accountId = $this->connectedAccountId($gym);
        if ($accountId === '') {
            throw new RuntimeException('Connect Stripe for this gym before registering a card reader.');
        }

        $reader = StripeTerminalReader::query()
            ->where('gym_id', (int) $gym->id)
            ->where('stripe_account_id', $accountId)
            ->where('serial_number', $serial)
            ->first();

        // The tablet speaks the SDK's names for a model and the table holds
        // the API's, so translate before comparing anything.
        $deviceType = StripeTerminalReader::normalizeDeviceType((string) ($reported['device_type'] ?? ''));

        // The gym already said which model this serial is when it added the
        // reader in Settings. A tablet naming a model this code has never
        // heard of — a newer SDK, a renamed enum — must not overrule that and
        // turn a working handheld into one nothing can charge.
        if ($reader instanceof StripeTerminalReader
            && $reader->isMobile()
            && ! in_array($deviceType, StripeTerminalReader::MOBILE_DEVICE_TYPES, true)
            && StripeTerminalReader::connectionFor($deviceType) === null) {
            $deviceType = (string) $reader->device_type;
        }

        if ($deviceType !== '' && ! in_array($deviceType, StripeTerminalReader::MOBILE_DEVICE_TYPES, true)) {
            // A countertop reader recorded this way would get a row with no
            // Stripe id and then never take a payment, because nothing would
            // push an amount to it. Its pairing code is the path that works.
            throw new RuntimeException('That reader talks to Stripe over the internet. Register it with the pairing code on its screen instead.');
        }

        $label = trim((string) ($reported['label'] ?? ''));
        $readerId = trim((string) ($reported['stripe_reader_id'] ?? ''));
        $locationId = trim((string) ($reported['stripe_location_id'] ?? ''));

        $attributes = [
            'stripe_account_id' => $accountId,
            'stripe_reader_id' => $readerId !== '' ? $readerId : null,
            'stripe_location_id' => $locationId !== '' ? $locationId : null,
            'device_type' => $deviceType !== '' ? $deviceType : StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
            // Stripe reports nothing about a reader it is not talking to, and
            // no status reads better than a wrong one.
            'status' => null,
            'last_synced_at' => now(),
            'archived_at' => null,
        ];

        // Only a tablet has seen the reader. A serial typed into Settings has
        // been seen by nobody yet.
        if (($reported['seen_by_tablet'] ?? true) === true) {
            $attributes['last_seen_at'] = now();
        }

        // Removing a reader archives its row rather than deleting it, so a
        // removed reader is still found by the lookup above — and the
        // attributes below clear archived_at. That meant a tablet reporting
        // the reader it had connected to put a removed one straight back on
        // the gym's card readers: remove it, open the app, watch it reappear.
        //
        // Refusing to create a row was never enough on its own, because for a
        // reader that had been there before there was no row to create.
        if ($reader instanceof StripeTerminalReader
            && ($reported['allow_create'] ?? true) !== true
            && $reader->isArchived()) {
            throw new RuntimeException(
                'This card reader has been removed from the gym\'s card readers. Add it again in Settings to use it.'
            );
        }

        if ($reader instanceof StripeTerminalReader) {
            // Reconnecting the same device must not rename it. The name is the
            // gym's, and a till that pairs again on Monday morning has no
            // business replacing it.
            //
            // A tablet only ever echoes back the name this site gave it when
            // it was told which reader to pair with, so there is nothing to
            // learn from it about a reader that already has a name — and a
            // tablet still holding an old one would otherwise undo a rename
            // the gym had just made. It is worth having only for a row that
            // has no name at all.
            //
            // A person typing a name on the settings page is the opposite
            // case, and it took the same refusal. A sync makes a row for a
            // reader Stripe already knows and, having nothing else to call it,
            // names it whatever Stripe invented — "Testmode Reader" on a test
            // account. Adding that reader by serial afterwards found that row,
            // saw a name that was not blank, and threw away the one the gym
            // had just typed. So the gym filled in a name and watched the page
            // call it "Testmode Reader" instead.
            $namedByGym = ($reported['named_by_gym'] ?? false) === true;

            if ($label !== '' && ($namedByGym || trim((string) $reader->label) === '')) {
                $attributes['label'] = mb_substr($label, 0, 80);
            }

            // Nor should a reconnect throw away an id or a location Stripe has
            // already issued, which is what a till on an older build sends.
            if ($readerId === '') {
                unset($attributes['stripe_reader_id']);
            }

            if ($locationId === '') {
                unset($attributes['stripe_location_id']);
            }

            $reader->forceFill($attributes)->save();

            return $reader->refresh();
        }

        // A tablet reporting a reader it has connected to is not permission to
        // own one. The gym enters a handheld in Settings by its serial and
        // puts it next to a terminal; that is the record, and this only ever
        // matches it. Letting a tablet create the row instead meant any reader
        // switched on nearby added itself to the gym's card readers, which is
        // the opposite of a list the gym controls.
        if (($reported['allow_create'] ?? true) !== true) {
            throw new RuntimeException(
                'This card reader is not in the gym\'s card readers. Add it in Settings with the serial number printed on it, and assign it to this terminal.'
            );
        }

        $reader = new StripeTerminalReader;
        $reader->forceFill($attributes + [
            'gym_id' => (int) $gym->id,
            'serial_number' => $serial,
            'label' => $label !== '' ? mb_substr($label, 0, 80) : $serial,
            'livemode' => $this->accountIsLive($gym),
        ])->save();

        return $reader->refresh();
    }

    /**
     * The gym's Terminal location id, making one if it has none.
     *
     * A Bluetooth reader is attached to a location by the SDK at the moment it
     * connects, so the till has to be handed this alongside its connection
     * token. Every other caller gets the location as a side effect of
     * registering a reader from a pairing code.
     */
    public function locationIdFor(Gym $gym): string
    {
        $credentials = $this->billing->credentialsForGym($gym);
        $client = new StripeClient((string) $credentials['secret']);

        return $this->ensureLocation($gym, $client, [
            'stripe_account' => (string) $credentials['connected_account_id'],
        ]);
    }

    /**
     * Whether the gym's Stripe keys are live ones.
     *
     * A reader row records the mode it was registered in, so a gym can find
     * its rehearsal payments afterwards and clear them out. For a Bluetooth
     * reader there is no Stripe object to read that off, so it comes from the
     * key instead.
     */
    private function accountIsLive(Gym $gym): bool
    {
        try {
            $secret = (string) $this->billing->credentialsForGym($gym)['secret'];
        } catch (\Throwable) {
            return false;
        }

        return str_starts_with($secret, 'sk_live_') || str_starts_with($secret, 'rk_live_');
    }

    /**
     * Re-read every reader on the account and make the local list match.
     *
     * Readers the gym removed in the Stripe dashboard are archived rather than
     * deleted, so a kiosk still pointed at one can say which reader went away.
     */
    public function syncReaders(Gym $gym): Collection
    {
        $credentials = $this->billing->credentialsForGym($gym);
        $accountId = (string) $credentials['connected_account_id'];
        $client = new StripeClient((string) $credentials['secret']);
        $options = ['stripe_account' => $accountId];

        $seen = [];

        foreach ($client->terminal->readers->all(['limit' => 100], $options)->autoPagingIterator() as $reader) {
            $stored = $this->storeReader($gym, $accountId, $reader);
            $seen[] = $stored->stripe_reader_id;
        }

        StripeTerminalReader::query()
            ->where('gym_id', (int) $gym->id)
            ->where('stripe_account_id', $accountId)
            ->whereNull('archived_at')
            // A row with no Stripe id is a Bluetooth reader a till has paired
            // but Stripe has not issued an id for yet. It cannot be in a list
            // it does not appear in, and archiving it would take the reader
            // off the till that is standing next to it.
            ->whereNotNull('stripe_reader_id')
            ->when($seen !== [], fn ($query) => $query->whereNotIn('stripe_reader_id', $seen))
            ->update(['archived_at' => now()]);

        return $this->availableReaders($gym);
    }

    /**
     * How long a reader status from Stripe may be shown before it is read again.
     *
     * A reader's status only changes here when somebody syncs, so an S700
     * that lost its network kept showing "Online" until a person pressed the
     * button. The Terminals page re-reads it at most this often while open.
     */
    public const STATUS_REFRESH_SECONDS = 30;

    /**
     * After this long without a successful read from Stripe, a stored
     * "online" is too old to repeat and the page stops claiming it.
     */
    public const STATUS_TRUST_SECONDS = 120;

    /**
     * Re-read the gym's readers from Stripe if nobody has in the last half
     * minute. Returns whether a read was made and succeeded.
     *
     * A failure is logged and swallowed: this is only keeping a status pill
     * current, and a page must not break because Stripe was slow.
     */
    public function refreshStatusesIfStale(Gym $gym): bool
    {
        if ($this->connectedAccountId($gym) === '') {
            return false;
        }

        // One read per gym per window, however many tabs are polling.
        if (! Cache::add('stripe-terminal:status-refresh:'.(int) $gym->id, true, self::STATUS_REFRESH_SECONDS)) {
            return false;
        }

        try {
            $this->syncReaders($gym);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Could not refresh card reader statuses from Stripe.', [
                'gym_id' => (int) $gym->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Read one reader back from Stripe, for a status the owner asked for.
     *
     * A reader Stripe no longer has is archived here too: the owner pressing
     * "check" on a device somebody unregistered elsewhere should be told so.
     */
    public function refreshReader(StripeTerminalReader $reader): StripeTerminalReader
    {
        $gym = $reader->gym;
        if (! $gym instanceof Gym) {
            throw new RuntimeException('This reader is not attached to a gym.');
        }

        // A Bluetooth reader Stripe has not issued an id for is not something
        // Stripe can be asked about. What the gym wants to know about one of
        // those — is it charged, is it in range — only the till can answer.
        if (trim((string) $reader->stripe_reader_id) === '') {
            return $reader;
        }

        $credentials = $this->billing->credentialsForGym($gym);
        $client = new StripeClient((string) $credentials['secret']);

        try {
            $fresh = $client->terminal->readers->retrieve((string) $reader->stripe_reader_id, [], [
                'stripe_account' => (string) $credentials['connected_account_id'],
            ]);
        } catch (ApiErrorException $e) {
            if ($e->getHttpStatus() === 404) {
                $reader->forceFill(['archived_at' => now()])->save();

                return $reader->refresh();
            }

            throw $e;
        }

        return $this->storeReader($gym, (string) $credentials['connected_account_id'], $fresh);
    }

    /**
     * Take a reader out of service and off the Stripe account.
     *
     * A Stripe-side failure does not stop the local archive: the gym asked for
     * the reader to stop being offered, and leaving it listed because a delete
     * call failed would keep pushing payments at a device they have unplugged.
     */
    public function archiveReader(StripeTerminalReader $reader): void
    {
        $gym = $reader->gym;

        // Nothing to remove from Stripe for a Bluetooth reader it never issued
        // an id for. Archiving the row is the whole job.
        if ($gym instanceof Gym && trim((string) $reader->stripe_reader_id) !== '') {
            try {
                $credentials = $this->billing->credentialsForGym($gym);
                $client = new StripeClient((string) $credentials['secret']);
                $client->terminal->readers->delete((string) $reader->stripe_reader_id, [], [
                    'stripe_account' => (string) $credentials['connected_account_id'],
                ]);
            } catch (\Throwable $e) {
                Log::warning('Could not remove a card reader from Stripe; archiving it locally anyway.', [
                    'gym_id' => (int) $reader->gym_id,
                    'stripe_reader_id' => (string) $reader->stripe_reader_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $reader->forceFill(['archived_at' => now()])->save();
    }

    /**
     * The gym's Terminal location, making one from its address if it has none.
     *
     * Stripe requires a location before a reader can be registered, and will
     * not let a location change country afterwards, so the gym address is read
     * fresh each time a location is created rather than cached anywhere.
     *
     * @param  array<string, mixed>  $options
     */
    public function ensureLocation(Gym $gym, StripeClient $client, array $options): string
    {
        $existing = trim((string) data_get($gym->settings ?? [], self::LOCATION_SETTING_PATH, ''));

        if ($existing !== '') {
            try {
                $location = $client->terminal->locations->retrieve($existing, [], $options);

                return (string) $location->id;
            } catch (ApiErrorException $e) {
                if ($e->getHttpStatus() !== 404) {
                    throw $e;
                }

                // Fall through and make a new one: the saved id belongs to an
                // account this gym no longer uses, or was deleted in Stripe.
            }
        }

        // Stripe wants a postal address for the location the reader lives at,
        // and these two are the parts it will not accept a blank for. Name the
        // page and the field: an owner told only to "add the address" has to
        // come and ask which of six settings screens means them.
        $country = (string) app(PaymentProviderCountryEligibility::class)->normalizeCountryCode($gym->country);
        if ($country === '') {
            throw new RuntimeException('Set the gym Country under Gym information in Settings > General, then register the reader.');
        }

        $line1 = trim((string) ($gym->address_line_1 ?? ''));
        if ($line1 === '') {
            throw new RuntimeException('Add the gym Address under Gym information in Settings > General, then register the reader.');
        }

        $address = array_filter([
            'line1' => $line1,
            'line2' => trim((string) ($gym->address_line_2 ?? '')),
            'city' => trim((string) ($gym->city ?? '')),
            'state' => trim((string) ($gym->county ?? '')),
            'postal_code' => trim((string) ($gym->postcode ?? '')),
            'country' => $country,
        ], static fn ($value): bool => $value !== '');

        $location = $client->terminal->locations->create([
            'display_name' => (string) $gym->name,
            'address' => $address,
            'metadata' => ['gym_id' => (string) $gym->id],
        ], $options);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, self::LOCATION_SETTING_PATH, (string) $location->id);
        $gym->forceFill(['settings' => $settings])->save();

        return (string) $location->id;
    }

    /**
     * Write what Stripe just told us about a reader into the local row.
     */
    private function storeReader(Gym $gym, string $accountId, object $reader): StripeTerminalReader
    {
        $location = $reader->location ?? null;
        $locationId = is_object($location) ? (string) ($location->id ?? '') : (string) ($location ?? '');

        // Stripe reports this one in milliseconds, unlike every other timestamp
        // it sends, so it cannot go through the usual seconds conversion.
        $lastSeenMs = $reader->last_seen_at ?? null;
        $serial = trim((string) ($reader->serial_number ?? ''));

        // A Bluetooth reader is registered by the till, under its serial, before
        // Stripe has an id for it. When Stripe then hands us that id, it has to
        // land on the row the gym has already named and assigned to a terminal
        // — not on a second row beside it.
        $row = StripeTerminalReader::query()
            ->where('gym_id', (int) $gym->id)
            ->where('stripe_reader_id', (string) $reader->id)
            ->first();

        if (! $row instanceof StripeTerminalReader && $serial !== '') {
            $row = StripeTerminalReader::query()
                ->where('gym_id', (int) $gym->id)
                ->where('stripe_account_id', $accountId)
                ->where('serial_number', $serial)
                ->whereNull('stripe_reader_id')
                ->first();
        }

        $row ??= new StripeTerminalReader;

        $attributes = [
            'gym_id' => (int) $gym->id,
            'stripe_reader_id' => (string) $reader->id,
            'stripe_account_id' => $accountId,
            'stripe_location_id' => $locationId !== '' ? $locationId : null,
            'device_type' => (string) ($reader->device_type ?? ''),
            // '' is not a serial — it is what Stripe sending none looked like.
            // Left as an empty string, two nameless readers read as one device.
            'serial_number' => $serial !== '' ? $serial : null,
            'status' => (string) ($reader->status ?? ''),
            'last_seen_at' => is_numeric($lastSeenMs) ? now()->setTimestamp((int) ((int) $lastSeenMs / 1000)) : null,
            'last_synced_at' => now(),
            'livemode' => (bool) ($reader->livemode ?? false),
            'archived_at' => null,
        ];

        // Who owns a reader's name depends on how it was named.
        //
        // A countertop reader is registered through Stripe with the name the
        // gym typed, so Stripe's label IS that name and a sync keeps the two
        // in step. A handheld is not: the gym names it here, by serial, before
        // Stripe has heard of it, and Stripe then invents a label of its own
        // the moment a tablet attaches it to a location — "Testmode Reader" on
        // a test account. That is not blank, so it used to sail past the guard
        // here and rename a reader the gym had called "front till".
        //
        // For a handheld the gym's name wins. Stripe's is only good for
        // filling a blank.
        $stripeLabel = trim((string) ($reader->label ?? ''));
        $ourLabel = trim((string) $row->label);
        $isHandheld = in_array(
            trim((string) ($reader->device_type ?? '')),
            StripeTerminalReader::MOBILE_DEVICE_TYPES,
            true
        );

        if ($ourLabel === '') {
            $attributes['label'] = $stripeLabel;
        } elseif (! $isHandheld && $stripeLabel !== '') {
            $attributes['label'] = $stripeLabel;
        }

        $row->forceFill($attributes)->save();

        return $row->refresh();
    }

    /**
     * Stripe falls back to the pairing code when no label is given, which reads
     * as noise on a settings page. A gym that skipped the name gets the code.
     */
    private function normalizeLabel(string $label, string $registrationCode): string
    {
        $trimmed = trim($label);

        return $trimmed !== '' ? mb_substr($trimmed, 0, 80) : $registrationCode;
    }
}
