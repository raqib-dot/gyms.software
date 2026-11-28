<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\MemberBillingProfile;
use App\Models\MembershipPlan;
use App\Models\PosRegister;
use App\Models\User;
use App\Services\GymPackageCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A query-string value sent as an array (?q[]=x) is treated as not sent.
 *
 * These pages cast the value straight to a string, which raised "Array to
 * string conversion" and answered with a 500. Two of them need no login.
 */
class ArrayQueryParametersTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://arrayquerygym.gyms.software';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        config([
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    #[Test]
    public function the_public_checkout_pages_ignore_array_values(): void
    {
        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);
        config(['cluster.node_role' => 'client']);

        $gym = $this->gym(['website_enabled' => true], [
            'subdomain' => 'arrayquerygym',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'memberships' => ['enabled' => true],
                    ],
                ],
                'payments' => ['providers' => ['cash' => ['enabled' => true]]],
            ],
        ]);
        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Day Pass',
            'price' => 20,
            'billing_period' => 'per_session',
            'auto_renew' => false,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $this->get(self::HOST.'/en/memberships/checkout?handoff[]=x&retry_intent[]=x')
            ->assertOk();

        $this->get(self::HOST.'/en/memberships/checkout/return?intent[]=x&status[]=x&session_id[]=x&token[]=x')
            ->assertNotFound();
    }

    #[Test]
    public function the_kiosk_till_lookups_ignore_array_values(): void
    {
        config(['cluster.node_role' => 'admin']);

        $gym = $this->gym(['kiosk' => true, 'epos' => true]);
        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'settings' => ['enabled' => true],
        ]);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret()];

        $this->getJson('/api/kiosk/'.$link->token().'/pos/search-member?q[]=x', $headers)
            ->assertOk()
            ->assertExactJson([]);

        $this->getJson('/api/kiosk/'.$link->token().'/pos/barcode?barcode[]=x', $headers)
            ->assertNotFound();
    }

    #[Test]
    public function the_staff_till_ignores_array_values(): void
    {
        $gym = $this->gym(['epos' => true]);
        $owner = $this->owner($gym);
        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        foreach ([
            'orders/hub?status[]=x&sort[]=x&channel[]=x&payment[]=x&window[]=x&mine[]=x',
            'orders/hub/counts?channel[]=x&payment[]=x&window[]=x&mine[]=x',
            'orders/by-customer?q[]=x',
            'customers/search?q[]=x',
            'print-jobs?status[]=x',
            'reports/z-report?date[]=x',
        ] as $path) {
            $response = $this->actingAs($owner)->getJson('/pos/register/'.$till->id.'/'.$path);

            $this->assertSame(200, $response->getStatusCode(), $path);
        }
    }

    #[Test]
    public function the_report_pages_and_exports_ignore_array_values(): void
    {
        $owner = $this->owner($this->gym(['reports_enabled' => true]));
        $filters = 'preset[]=x&from[]=x&to[]=x&method[]=x&category[]=x&location[]=x&scope[]=x'
            .'&currency[]=x&instructor[]=x&trainer[]=x&plan[]=x&status[]=x';

        foreach ([
            '/reports/export/overview',
            '/reports/export/revenue',
            '/reports/export/memberships',
            '/reports/export/attendance',
            '/reports/export/classes',
            '/reports/revenue/data',
            '/reports/attendance/data',
            '/reports/classes/data',
        ] as $path) {
            $response = $this->actingAs($owner)->get($path.'?'.$filters);

            $this->assertSame(200, $response->getStatusCode(), $path);
        }
    }

    #[Test]
    public function the_reach_inbox_ignores_array_values(): void
    {
        $owner = $this->owner($this->gym(['reach_enabled' => true, 'reach' => true]));

        $this->actingAs($owner)
            ->get(route('reach.conversations.index').'?q[]=a&folder[]=x')
            ->assertOk();
    }

    #[Test]
    public function the_website_default_source_ignores_an_array_template_key(): void
    {
        $owner = $this->owner($this->gym(['website_enabled' => true], [
            'settings' => ['website' => ['template_key' => 'strength']],
        ]));

        $this->actingAs($owner)
            ->getJson(route('settings.website.default-source', ['page' => 'home']).'?template_key[]=x')
            ->assertOk()
            ->assertJsonPath('template_key', 'strength');
    }

    #[Test]
    public function the_gocardless_member_page_ignores_array_values(): void
    {
        $gym = $this->gym([]);
        $owner = $this->owner($gym);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
        ]);

        foreach (['show.data', 'show.export'] as $name) {
            $this->actingAs($owner)
                ->get(route('gym.payments.gocardless-members.'.$name, ['profile' => $profile->id])
                    .'?search[]=x&range[]=x&statuses[][]=x&page[]=x&per_page[]=x')
                ->assertOk();
        }

        foreach (['data', 'export'] as $name) {
            $this->actingAs($owner)
                ->get(route('gym.payments.gocardless-members.'.$name)
                    .'?filter[]=x&search[]=x&from[]=x&to[]=x&statuses[][]=x&sort[]=x&dir[]=x&page[]=x')
                ->assertOk();
        }
    }

    /**
     * @param  array<string, mixed>  $features
     * @param  array<string, mixed>  $attributes
     */
    private function gym(array $features, array $attributes = []): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'array-query-'.strtolower(Str::random(8)),
            'name' => 'Array query package',
            'description' => 'Array query package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => [],
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPackageById')->zeroOrMoreTimes()
            ->andReturnUsing(fn ($id) => GymPackage::query()->find($id));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        return Gym::factory()->create(array_replace_recursive([
            'is_active' => true,
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ], $attributes));
    }

    private function owner(Gym $gym): User
    {
        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
