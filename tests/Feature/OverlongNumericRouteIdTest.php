<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\PosRegister;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * An id in the address that is too long to be a PHP int is a page that does
 * not exist (404), not a server error from an int-typed controller action.
 */
class OverlongNumericRouteIdTest extends TestCase
{
    use RefreshDatabase;

    private const TOO_LONG = ['9223372036854775808', '99999999999999999999'];

    #[Test]
    public function pos_pages_answer_not_found_for_an_id_too_long_to_be_a_number(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Till package',
            'description' => 'Till package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['epos' => true],
            'limits' => [],
        ]);
        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => User::ROLE_GYM_OWNER]);

        foreach (self::TOO_LONG as $id) {
            $this->actingAs($owner)->get('/pos/products/'.$id.'/edit')->assertNotFound();
            $this->actingAs($owner)->get('/pos/products/'.$id.'/image')->assertNotFound();
            $this->actingAs($owner)->getJson('/pos/register/'.$id.'/print-jobs')->assertNotFound();
            $this->actingAs($owner)->postJson('/pos/products/'.$id, ['name' => 'Flapjack'])->assertNotFound();
            $this->actingAs($owner)->postJson('/pos/settings/registers/'.$id, ['name' => 'Front'])->assertNotFound();
        }

        // An id that fits still reaches the page, which then finds no product.
        $this->actingAs($owner)->get('/pos/products/999999999999999999/edit')->assertNotFound();

        // And a real till is still found.
        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);
        $this->actingAs($owner)->getJson('/pos/register/'.$till->id.'/print-jobs')->assertOk();
    }

    #[Test]
    public function admin_pages_answer_not_found_for_an_id_too_long_to_be_a_number(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        foreach (self::TOO_LONG as $id) {
            $this->actingAs($admin)->get('/admin/login-attempts/'.$id)->assertNotFound();
            $this->actingAs($admin)->get('/admin/mail-history/'.$id)->assertNotFound();
            $this->actingAs($admin)->postJson('/admin/mail-queue/jobs/'.$id.'/release')->assertNotFound();
        }
    }

    #[Test]
    public function no_route_hands_an_overlong_number_to_an_int_typed_action(): void
    {
        $open = [];

        foreach (Route::getRoutes() as $route) {
            /** @var RoutingRoute $route */
            $uses = $route->getAction('uses');
            if (! is_string($uses) || ! str_contains($uses, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $uses, 2);
            if (! method_exists($class, $method)) {
                continue;
            }

            foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (! $type instanceof ReflectionNamedType || $type->getName() !== 'int') {
                    continue;
                }
                if (! in_array($parameter->getName(), $route->parameterNames(), true)) {
                    continue;
                }

                $pattern = $route->wheres[$parameter->getName()] ?? '[^/]+';
                if (preg_match('#^(?:'.$pattern.')$#', self::TOO_LONG[1]) === 1) {
                    $open[] = implode('|', $route->methods()).' '.$route->uri().' {'.$parameter->getName().'}';
                }
            }
        }

        $this->assertSame([], $open, 'These routes pass any run of digits to an int parameter.');
    }
}
