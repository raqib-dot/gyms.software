<?php

namespace Tests\Feature;

use App\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GymNumericNameSlugTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_gym_named_with_digits_only_does_not_resolve_to_the_gym_with_that_id(): void
    {
        $existing = Gym::factory()->create();

        // Created the way the admin form does it: a name and no slug.
        $created = Gym::factory()->create([
            'name' => (string) $existing->id,
            'slug' => null,
        ]);

        $this->assertFalse(ctype_digit((string) $created->slug));

        $resolved = (new Gym)->resolveRouteBinding($created->getRouteKey());

        $this->assertNotNull($resolved);
        $this->assertTrue($resolved->is($created));
        $this->assertStringEndsWith('/'.$created->slug, route('admin.gyms.show', $created));
    }

    public function test_a_name_that_slugifies_to_digits_gets_a_slug_that_is_not_a_number(): void
    {
        $first = Gym::factory()->create(['name' => '24/7', 'slug' => null]);
        $second = Gym::factory()->create(['name' => '24/7', 'slug' => null]);

        $this->assertSame('gym-247', $first->slug);
        $this->assertSame('gym-247-2', $second->slug);
    }

    public function test_numeric_ids_still_resolve_and_ordinary_names_keep_their_slug(): void
    {
        $gym = Gym::factory()->create(['name' => 'Iron Works 24', 'slug' => null]);

        $this->assertSame('iron-works-24', $gym->slug);
        $this->assertTrue((new Gym)->resolveRouteBinding((string) $gym->id)->is($gym));
    }
}
