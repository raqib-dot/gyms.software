<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\StripeTerminalReader;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Putting a gym's own picture on the idle screen of its card readers.
 *
 * Stripe holds the picture per reader model inside a Configuration, and a
 * Configuration reaches every reader at a location. What these tests pin is
 * that the picture lands on the gym's own account and location, that a
 * Configuration the gym already had is updated rather than replaced, and that
 * a picture Stripe would refuse never leaves the building.
 */
class CardReaderSplashScreenTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_splash_screen']);

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_picture_is_uploaded_to_the_gyms_account_and_attached_to_its_location(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);

        $this->stubLocation(configurationId: null);
        $this->stripe->stub('POST', '/v1/files', ['id' => 'file_idle_1', 'object' => 'file']);
        $this->stripe->stub('POST', '/v1/terminal/configurations', ['id' => 'tmc_new_1', 'object' => 'terminal.configuration']);
        $this->stripe->stub('POST', '/v1/terminal/locations/tml_gym_1', ['id' => 'tml_gym_1', 'object' => 'terminal.location']);

        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.screen.store'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_S700,
                'screen_image' => $this->png('idle.png', 1080, 1920),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $file = $this->stripe->assertCalled('POST', '/v1/files');
        $this->assertSame('terminal_reader_splashscreen', $file['params']['purpose'] ?? null);
        $this->assertSame('acct_test_splash', $this->stripe->accountHeaderFor('POST', '/v1/files'));

        $configuration = $this->stripe->assertCalled('POST', '/v1/terminal/configurations');
        $this->assertSame('file_idle_1', $configuration['params']['stripe_s700']['splashscreen'] ?? null);
        $this->assertSame('acct_test_splash', $this->stripe->accountHeaderFor('POST', '/v1/terminal/configurations'));

        $location = $this->stripe->assertCalled('POST', '/v1/terminal/locations/tml_gym_1');
        $this->assertSame('tmc_new_1', $location['params']['configuration_overrides'] ?? null);

        $saved = data_get($gym->fresh()->settings, 'payments.providers.stripe.terminal.splash_screens');
        $this->assertSame('acct_test_splash', $saved['account_id'] ?? null);
        $this->assertSame('idle.png', $saved['screens']['stripe_s700']['filename'] ?? null);

        $this->actingAs($owner)
            ->get(route('settings.kiosk.links.index'))
            ->assertOk()
            ->assertSee('Idle screen picture')
            ->assertSee('1080 x 1920 pixels')
            ->assertSee('idle.png');
    }

    #[Test]
    public function a_configuration_the_gym_already_had_is_updated_not_replaced(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_WISEPOS_E);

        // Set up in the Stripe dashboard, for tipping say. Swapping it for a
        // new one would silently undo whatever the gym configured there.
        $this->stubLocation(configurationId: 'tmc_existing');
        $this->stripe->stub('POST', '/v1/files', ['id' => 'file_idle_2', 'object' => 'file']);
        $this->stripe->stub('POST', '/v1/terminal/configurations/tmc_existing', ['id' => 'tmc_existing', 'object' => 'terminal.configuration']);

        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.screen.store'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_WISEPOS_E,
                'screen_image' => $this->png('desk.png', 720, 1280),
            ])
            ->assertSessionHasNoErrors();

        $update = $this->stripe->assertCalled('POST', '/v1/terminal/configurations/tmc_existing');
        $this->assertSame('file_idle_2', $update['params']['bbpos_wisepos_e']['splashscreen'] ?? null);

        $this->stripe->assertNotCalled('POST', '/v1/terminal/configurations');
        $this->stripe->assertNotCalled('POST', '/v1/terminal/locations/tml_gym_1');
    }

    #[Test]
    public function a_picture_of_the_wrong_size_is_refused_before_stripe_is_asked(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);

        $response = $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.screen.store'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_S700,
                'screen_image' => $this->png('landscape.png', 1920, 1080),
            ]);

        $response->assertSessionHasErrors('screen_image');
        $this->assertStringContainsString('1080 x 1920', (string) session('errors')->first('screen_image'));
        $this->assertSame([], $this->stripe->requests);
    }

    #[Test]
    public function a_gif_of_any_size_is_accepted_because_stripe_scales_it(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);

        $this->stubLocation(configurationId: 'tmc_existing');
        $this->stripe->stub('POST', '/v1/files', ['id' => 'file_gif', 'object' => 'file']);
        $this->stripe->stub('POST', '/v1/terminal/configurations/tmc_existing', ['id' => 'tmc_existing', 'object' => 'terminal.configuration']);

        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.screen.store'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_S700,
                'screen_image' => $this->gif('loop.gif', 400, 300),
            ])
            ->assertSessionHasNoErrors();

        $this->stripe->assertCalled('POST', '/v1/files');
    }

    #[Test]
    public function a_wisepad_3_gets_the_picture_in_the_two_colours_its_screen_can_draw(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_WISEPAD3);

        $this->stubLocation(configurationId: 'tmc_existing');
        $this->stripe->stub('POST', '/v1/files', ['id' => 'file_handheld', 'object' => 'file']);
        $this->stripe->stub('POST', '/v1/terminal/configurations/tmc_existing', ['id' => 'tmc_existing', 'object' => 'terminal.configuration']);

        $uploaded = $this->colourPng('badge.png', 320, 240);
        $sent = $uploaded->get();

        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.screen.store'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
                'screen_image' => $uploaded,
            ])
            ->assertSessionHasNoErrors();

        $update = $this->stripe->assertCalled('POST', '/v1/terminal/configurations/tmc_existing');
        $this->assertSame('file_handheld', $update['params']['bbpos_wisepad3']['splashscreen'] ?? null);

        // Stripe takes the colour picture without complaint; it is the reader
        // that then cannot draw it, so the reduction has to happen first.
        $file = $this->stripe->assertCalled('POST', '/v1/files');
        $delivered = (string) ($file['params']['file'] ?? '');

        $this->assertNotSame($sent, $delivered, 'The colour picture was sent to Stripe untouched.');
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $delivered);

        $header = unpack('Nwidth/Nheight/Cdepth/Ccolour', substr($delivered, 16, 10));
        $this->assertSame([320, 240, 8, 6], array_values($header));
    }

    #[Test]
    public function a_wisepad_3_will_not_take_a_jpg_or_a_gif(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_WISEPAD3);

        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.screen.store'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
                'screen_image' => $this->gif('loop.gif', 320, 240),
            ])
            ->assertSessionHasErrors('screen_image');

        $this->assertStringContainsString('PNG', (string) session('errors')->first('screen_image'));
        $this->assertSame([], $this->stripe->requests);
    }

    #[Test]
    public function a_model_that_cannot_show_a_picture_is_refused(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        // A Chipper 2X has no screen to put anything on.
        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.screen.store'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_CHIPPER2X,
                'screen_image' => $this->png('tiny.png', 320, 240),
            ])
            ->assertSessionHasErrors('screen_image');

        $this->assertSame([], $this->stripe->requests);
    }

    #[Test]
    public function removing_a_picture_clears_it_on_stripe_and_on_the_page(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);

        $settings = $gym->settings ?? [];
        data_set($settings, 'payments.providers.stripe.terminal.splash_screens', [
            'account_id' => 'acct_test_splash',
            'screens' => ['stripe_s700' => ['file_id' => 'file_old', 'filename' => 'old.png', 'uploaded_at' => now()->toIso8601String()]],
        ]);
        $gym->forceFill(['settings' => $settings])->save();

        $this->stubLocation(configurationId: 'tmc_existing');
        $this->stripe->stub('POST', '/v1/terminal/configurations/tmc_existing', ['id' => 'tmc_existing', 'object' => 'terminal.configuration']);

        $this->actingAs($owner)
            ->delete(route('settings.kiosk.card-readers.screen.destroy'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_S700,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $update = $this->stripe->assertCalled('POST', '/v1/terminal/configurations/tmc_existing');
        $this->assertSame('', $update['params']['stripe_s700']['splashscreen'] ?? null);

        // Remembered as taken off, so the gym's logo does not quietly go
        // back on in its place.
        $this->assertSame(
            ['stripe_s700' => ['source' => 'none']],
            data_get($gym->fresh()->settings, 'payments.providers.stripe.terminal.splash_screens.screens')
        );
    }

    #[Test]
    public function only_models_the_gym_owns_and_that_take_a_picture_are_listed(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_VERIFONE_P630, 'tmr_p630');
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_WISEPAD3, 'tmr_wp3');
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_CHIPPER2X, 'tmr_chipper');

        $this->actingAs($owner)
            ->get(route('settings.kiosk.links.index'))
            ->assertOk()
            ->assertSee('Idle screen picture')
            ->assertSee('320 x 480 pixels')
            ->assertSee('320 x 240 pixels')
            // The gym owns no S700, so there is no row to upload one to. (The
            // guide further down still lists its size.)
            ->assertDontSee('data-screen-width="1080"', escape: false)
            // The Chipper is registered too, but it has no screen, so it gets
            // no row either.
            ->assertDontSee('data-screen-name="BBPOS Chipper 2X BT"', escape: false);
    }

    #[Test]
    public function each_row_says_what_that_model_takes_and_when_it_shows_up(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700, 'tmr_s700');
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_WISEPAD3, 'tmr_wp3');

        $this->actingAs($owner)
            ->get(route('settings.kiosk.links.index'))
            ->assertOk()
            // A countertop reader fetches the picture itself.
            ->assertSee('JPG or PNG at 1080 x 1920 pixels, under 2 MB. A GIF is scaled to fit and can be up to 4 MB.')
            ->assertSee('The reader picks it up within 10 minutes.')
            // A handheld only hears about it through the tablet holding it.
            ->assertSee('PNG at 320 x 240 pixels, under 2 MB. This screen shows two colours, so the picture goes on it in black and white.')
            ->assertSee('The reader picks it up next time a terminal connects to it.')
            ->assertSee('accept="image/png"', escape: false);
    }

    #[Test]
    public function each_row_lists_the_file_type_size_and_colour_that_model_takes(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700, 'tmr_s700');
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_WISEPAD3, 'tmr_wp3');

        $this->actingAs($owner)
            ->get(route('settings.kiosk.links.index'))
            ->assertOk()
            ->assertSeeInOrder(['Stripe Reader S700', 'JPG, PNG or GIF', '1080 x 1920 pixels exactly', 'Portrait', 'Under 2 MB, or under 4 MB for a GIF', 'Full colour'])
            ->assertSeeInOrder(['BBPOS WisePad 3', 'PNG only', '320 x 240 pixels exactly', 'Landscape', 'Black and white screen'])
            ->assertSee('data-screen-width="1080"', escape: false)
            ->assertSee('data-screen-formats="png"', escape: false);
    }

    #[Test]
    public function the_guide_lists_every_model_that_takes_a_picture_even_ones_the_gym_does_not_own(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->get(route('settings.kiosk.links.index'))
            ->assertOk()
            ->assertSee('Idle screen picture sizes for every reader model')
            ->assertSeeInOrder(['Stripe Reader S700', '1080 x 1920 pixels exactly'])
            ->assertSeeInOrder(['Verifone M425', '1280 x 700 pixels exactly', 'Landscape'])
            ->assertSeeInOrder(['BBPOS WisePad 3', 'PNG only', '320 x 240 pixels exactly']);
    }

    #[Test]
    public function staff_who_cannot_manage_the_gym_cannot_change_the_picture(): void
    {
        $gym = $this->createStripeReadyGym();
        $member = User::factory()->create(['gym_id' => $gym->id]);

        $this->actingAs($member)
            ->post(route('settings.kiosk.card-readers.screen.store'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_S700,
                'screen_image' => $this->png('idle.png', 1080, 1920),
            ])
            ->assertForbidden();

        $this->assertSame([], $this->stripe->requests);
    }

    private function stubLocation(?string $configurationId): void
    {
        $this->stripe->stub('GET', '/v1/terminal/locations/tml_gym_1', array_filter([
            'id' => 'tml_gym_1',
            'object' => 'terminal.location',
            'configuration_overrides' => $configurationId,
        ]));
    }

    /**
     * A PNG that is only a header. Nothing here decodes pixels — the size is
     * read from the header — and the local PHP has no GD to draw a real one.
     */
    private function png(string $name, int $width, int $height): UploadedFile
    {
        $ihdr = 'IHDR'.pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0);
        $bytes = "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    /**
     * A PNG with pixels in it, dark down the left and light down the right.
     * A model whose picture gets reduced to two colours needs a real one:
     * there is nothing in a header to reduce.
     */
    private function colourPng(string $name, int $width, int $height): UploadedFile
    {
        $raw = '';
        for ($y = 0; $y < $height; $y++) {
            $raw .= "\x00";
            for ($x = 0; $x < $width; $x++) {
                $raw .= $x < intdiv($width, 2) ? "\x20\x28\x33\xff" : "\xf2\xf4\xf8\xff";
            }
        }

        $chunk = static fn (string $type, string $body): string => pack('N', strlen($body)).$type.$body.pack('N', crc32($type.$body));

        $bytes = "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress($raw, 9))
            .$chunk('IEND', '');

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function gif(string $name, int $width, int $height): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, 'GIF89a'.pack('vv', $width, $height)."\x00\x00\x00;");
    }

    private function createReader(Gym $gym, string $deviceType, string $readerId = 'tmr_splash_1'): StripeTerminalReader
    {
        $reader = new StripeTerminalReader;
        $reader->forceFill([
            'gym_id' => $gym->id,
            'stripe_reader_id' => $readerId,
            'stripe_location_id' => 'tml_gym_1',
            'stripe_account_id' => 'acct_test_splash',
            'label' => 'Front desk',
            'device_type' => $deviceType,
            'serial_number' => 'SER-'.$readerId,
            'status' => 'online',
            'livemode' => false,
        ])->save();

        return $reader;
    }

    private function createStripeReadyGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'splash-screen-'.uniqid(),
            'name' => 'Kiosk package',
            'description' => 'Kiosk package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true, 'kiosk_pin' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'country' => 'GB',
            'address_line_1' => '1 Test Street',
            'city' => 'Leeds',
            'postcode' => 'LS1 1AA',
            'settings' => [
                'payments' => ['providers' => ['stripe' => ['terminal' => ['location_id' => 'tml_gym_1']]]],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_splash',
            'access_token' => 'sk_test_connected_account',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ],
        ]);

        return $gym;
    }
}
