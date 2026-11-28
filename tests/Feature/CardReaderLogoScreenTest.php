<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\StripeTerminalReader;
use App\Models\User;
use App\Services\StripeTerminalSplashScreenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * The gym's logo on the idle screen of its card readers, without anybody
 * uploading a picture per model.
 *
 * What these pin: the logo is drawn at each model's exact size, the light logo
 * goes on a dark screen and the main logo on a white one, a WisePad 3 gets it
 * in two colours, and a picture the gym chose itself is never replaced.
 */
#[RequiresPhpExtension('gd')]
class CardReaderLogoScreenTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_logo_screen']);
        Storage::fake('local');

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function the_main_logo_goes_on_an_s700_on_a_white_screen_at_its_exact_size(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);
        $this->giveLogo($gym, 'logo_path', [200, 20, 20]);
        $this->stubStripe();

        $changed = app(StripeTerminalSplashScreenService::class)->applyLogo($gym->fresh());

        $this->assertSame(1, $changed);
        $screen = $this->sentPicture();
        $this->assertSame([1080, 1920], [imagesx($screen), imagesy($screen)]);
        $this->assertSame([255, 255, 255], $this->colourAt($screen, 5, 5), 'The screen behind the main logo should be white.');
        $this->assertSame([200, 20, 20], $this->colourAt($screen, 540, 960), 'The logo should sit in the middle of the screen.');

        $update = $this->stripe->assertCalled('POST', '/v1/terminal/configurations/tmc_existing');
        $this->assertSame('file_logo', $update['params']['stripe_s700']['splashscreen'] ?? null);

        $saved = data_get($gym->fresh()->settings, 'payments.providers.stripe.terminal.splash_screens.screens.stripe_s700');
        $this->assertSame('logo', $saved['source'] ?? null);
    }

    #[Test]
    public function the_light_logo_goes_on_a_dark_screen_when_the_gym_has_one(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);
        $this->giveLogo($gym, 'logo_path', [20, 20, 200]);
        $this->giveLogo($gym, 'logo_light_path', [240, 240, 240]);
        $this->stubStripe();

        app(StripeTerminalSplashScreenService::class)->applyLogo($gym->fresh());

        $screen = $this->sentPicture();
        $this->assertSame([17, 17, 17], $this->colourAt($screen, 5, 5), 'The screen behind the light logo should be dark.');
        $this->assertSame([240, 240, 240], $this->colourAt($screen, 540, 960), 'The light logo, not the main one, should be on it.');
    }

    #[Test]
    public function a_wisepad_3_gets_the_logo_in_two_colours_at_its_size(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_WISEPAD3);
        // A light brand blue, brighter than half-way. The half-way rule an
        // uploaded picture gets would turn it white and leave a blank screen.
        $this->giveLogo($gym, 'logo_path', [100, 180, 255]);
        $this->stubStripe();

        app(StripeTerminalSplashScreenService::class)->applyLogo($gym->fresh());

        $delivered = (string) ($this->stripe->assertCalled('POST', '/v1/files')['params']['file'] ?? '');
        $header = unpack('Nwidth/Nheight/Cdepth/Ccolour', substr($delivered, 16, 10));
        $this->assertSame([320, 240, 8, 6], array_values($header));

        $screen = imagecreatefromstring($delivered);
        $this->assertSame([255, 255, 255], $this->colourAt($screen, 2, 2));
        $this->assertSame([0, 0, 0], $this->colourAt($screen, 160, 120), 'The logo should come out black, however light its colour.');

        $update = $this->stripe->assertCalled('POST', '/v1/terminal/configurations/tmc_existing');
        $this->assertSame('file_logo', $update['params']['bbpos_wisepad3']['splashscreen'] ?? null);
    }

    #[Test]
    public function changing_the_logo_puts_it_on_the_readers_after_the_request(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);
        $this->stubStripe();

        $this->giveLogo($gym, 'logo_path', [200, 20, 20]);
        $this->assertSame([], $this->stripe->requestsFor('POST', '/v1/files'), 'Stripe should not be asked while the page is still saving.');

        $this->app->terminate();

        $this->stripe->assertCalled('POST', '/v1/files');
        $this->stripe->assertCalled('POST', '/v1/terminal/configurations/tmc_existing');
    }

    #[Test]
    public function enrolling_a_reader_puts_the_logo_on_it(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->giveLogo($gym, 'logo_path', [200, 20, 20]);
        $this->app->terminate();
        $this->stubStripe();

        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);
        $this->app->terminate();

        $update = $this->stripe->assertCalled('POST', '/v1/terminal/configurations/tmc_existing');
        $this->assertSame('file_logo', $update['params']['stripe_s700']['splashscreen'] ?? null);
    }

    #[Test]
    public function enrolling_a_reader_that_had_been_removed_puts_the_logo_back_on(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_WISEPAD3);
        $reader->forceFill(['archived_at' => now()])->save();
        $this->giveLogo($gym, 'logo_path', [200, 20, 20]);
        $this->app->terminate();
        $this->stubStripe();
        $this->assertSame([], $this->stripe->requestsFor('POST', '/v1/files'), 'A gym with no active reader has nothing to draw for.');

        $reader->forceFill(['archived_at' => null])->save();
        $this->app->terminate();

        $update = $this->stripe->assertCalled('POST', '/v1/terminal/configurations/tmc_existing');
        $this->assertSame('file_logo', $update['params']['bbpos_wisepad3']['splashscreen'] ?? null);
    }

    #[Test]
    public function a_logo_already_on_the_readers_is_not_sent_again(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);
        $this->giveLogo($gym, 'logo_path', [200, 20, 20]);
        $this->stubStripe();

        $service = app(StripeTerminalSplashScreenService::class);
        $this->assertSame(1, $service->applyLogo($gym->fresh()));
        $this->assertSame(0, $service->applyLogo($gym->fresh()));

        $this->assertCount(1, $this->stripe->requestsFor('POST', '/v1/files'));
    }

    #[Test]
    public function a_picture_the_gym_uploaded_is_not_replaced_by_the_logo(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);
        $this->rememberScreens($gym, ['stripe_s700' => ['source' => 'upload', 'file_id' => 'file_own', 'filename' => 'own.png', 'uploaded_at' => now()->toIso8601String()]]);
        $this->giveLogo($gym, 'logo_path', [200, 20, 20]);
        $this->stubStripe();

        $this->assertSame(0, app(StripeTerminalSplashScreenService::class)->applyLogo($gym->fresh()));

        $this->assertSame([], $this->stripe->requests);
    }

    #[Test]
    public function removing_an_uploaded_picture_goes_back_to_the_logo(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);
        $this->rememberScreens($gym, ['stripe_s700' => ['file_id' => 'file_own', 'filename' => 'own.png', 'uploaded_at' => now()->toIso8601String()]]);
        $this->giveLogo($gym, 'logo_path', [200, 20, 20]);
        $this->stubStripe();

        $this->actingAs($owner)
            ->delete(route('settings.kiosk.card-readers.screen.destroy'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_S700,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'goes back to your gym logo'));

        $update = $this->stripe->assertCalled('POST', '/v1/terminal/configurations/tmc_existing');
        $this->assertSame('file_logo', $update['params']['stripe_s700']['splashscreen'] ?? null);
    }

    #[Test]
    public function removing_the_logo_from_a_model_keeps_it_off_until_the_gym_asks_for_it(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);
        $this->giveLogo($gym, 'logo_path', [200, 20, 20]);
        $this->stubStripe();

        $service = app(StripeTerminalSplashScreenService::class);
        $service->applyLogo($gym->fresh());

        $this->actingAs($owner)
            ->delete(route('settings.kiosk.card-readers.screen.destroy'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_S700,
            ])
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'standard Stripe screen'));

        $this->giveLogo($gym->fresh(), 'logo_path', [20, 200, 20], 'new-logo.png');
        $this->assertSame(0, $service->applyLogo($gym->fresh()), 'A new logo should not go back on a model the gym took it off.');

        $this->actingAs($owner)
            ->get(route('settings.kiosk.links.index'))
            ->assertOk()
            ->assertSee('Standard Stripe screen')
            ->assertSee('Use gym logo');

        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.screen.logo'), [
                'screen_model' => StripeTerminalReader::DEVICE_TYPE_S700,
            ])
            ->assertSessionHas('success');

        $saved = data_get($gym->fresh()->settings, 'payments.providers.stripe.terminal.splash_screens.screens.stripe_s700');
        $this->assertSame('logo', $saved['source'] ?? null);
    }

    #[Test]
    public function the_daily_command_puts_the_logo_on_readers_set_up_before_it(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);
        $this->giveLogo($gym, 'logo_path', [200, 20, 20]);
        $this->stubStripe();

        $this->artisan('card-readers:apply-logo')->assertSuccessful();
        $this->stripe->assertCalled('POST', '/v1/files');

        // Nothing changed since, so a second run sends nothing.
        $this->artisan('card-readers:apply-logo')->assertSuccessful();
        $this->assertCount(1, $this->stripe->requestsFor('POST', '/v1/files'));
    }

    #[Test]
    public function a_gym_without_a_logo_is_left_on_the_standard_screen(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);

        $this->assertSame(0, app(StripeTerminalSplashScreenService::class)->applyLogo($gym->fresh()));
        $this->assertSame([], $this->stripe->requests);
    }

    #[Test]
    public function taking_the_gyms_logo_away_takes_it_off_the_readers(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createReader($gym, StripeTerminalReader::DEVICE_TYPE_S700);
        $this->giveLogo($gym, 'logo_path', [200, 20, 20]);
        $this->stubStripe();

        $service = app(StripeTerminalSplashScreenService::class);
        $service->applyLogo($gym->fresh());

        $gym = $gym->fresh();
        $gym->forceFill(['logo_path' => null])->save();
        $this->assertSame(1, $service->applyLogo($gym->fresh()));

        $update = $this->stripe->assertCalled('POST', '/v1/terminal/configurations/tmc_existing');
        $this->assertSame('', $update['params']['stripe_s700']['splashscreen'] ?? null);
    }

    private function stubStripe(): void
    {
        $this->stripe->stub('GET', '/v1/terminal/locations/tml_gym_1', [
            'id' => 'tml_gym_1',
            'object' => 'terminal.location',
            'configuration_overrides' => 'tmc_existing',
        ]);
        $this->stripe->stub('POST', '/v1/files', ['id' => 'file_logo', 'object' => 'file']);
        $this->stripe->stub('POST', '/v1/terminal/configurations/tmc_existing', ['id' => 'tmc_existing', 'object' => 'terminal.configuration']);
    }

    /**
     * A 300 x 100 logo in one solid colour, on a see-through background
     * border so the drawing has transparency to deal with.
     *
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    private function giveLogo(Gym $gym, string $column, array $rgb, string $name = 'logo.png'): void
    {
        $image = imagecreatetruecolor(300, 100);
        imagesavealpha($image, true);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 10, 10, 289, 89, imagecolorallocate($image, ...$rgb));

        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        $path = "gyms/{$gym->id}/".($column === 'logo_light_path' ? 'light-' : '').$name;
        Storage::disk('local')->put($path, $bytes);
        $gym->forceFill([$column => $path])->save();
    }

    private function sentPicture(): \GdImage
    {
        $file = $this->stripe->assertCalled('POST', '/v1/files');
        $bytes = (string) ($file['params']['file'] ?? '');
        $this->assertSame('terminal_reader_splashscreen', $file['params']['purpose'] ?? null);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $bytes);

        return imagecreatefromstring($bytes);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function colourAt(\GdImage $image, int $x, int $y): array
    {
        $colour = imagecolorsforindex($image, imagecolorat($image, $x, $y));

        return [$colour['red'], $colour['green'], $colour['blue']];
    }

    /**
     * @param  array<string, array<string, string>>  $screens
     */
    private function rememberScreens(Gym $gym, array $screens): void
    {
        $settings = $gym->fresh()->settings ?? [];
        data_set($settings, 'payments.providers.stripe.terminal.splash_screens', [
            'account_id' => 'acct_test_logo',
            'screens' => $screens,
        ]);
        $gym->forceFill(['settings' => $settings])->save();
    }

    private function createReader(Gym $gym, string $deviceType, string $readerId = 'tmr_logo_1'): StripeTerminalReader
    {
        $reader = new StripeTerminalReader;
        $reader->forceFill([
            'gym_id' => $gym->id,
            'stripe_reader_id' => $readerId,
            'stripe_location_id' => 'tml_gym_1',
            'stripe_account_id' => 'acct_test_logo',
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
            'code' => 'logo-screen-'.uniqid(),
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
            'provider_account_id' => 'acct_test_logo',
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
