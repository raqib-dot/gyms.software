<?php

namespace Tests\Feature;

use App\Support\Marketing\HeaderNavigation;
use Tests\TestCase;

class MarketingHeaderNavigationTest extends TestCase
{
    public function test_solution_facility_links_use_the_approved_descriptions(): void
    {
        $descriptions = collect(HeaderNavigation::menus('en')['solutions']['groups'])
            ->flatMap(fn (array $group): array => $group['links'])
            ->mapWithKeys(fn (array $link): array => [$link['label'] => $link['description']]);

        $this->assertSame([
            'Gym' => 'Memberships, access and Direct Debits',
            'Fitness Studio' => 'Classes, credits and packages',
            'Yoga' => 'Class passes, drop-ins and bookings',
            'Pilates' => 'Classes, waitlists and packages',
            'PT Studio' => 'Clients, trainers and PT sessions',
            'Boxing Studio' => 'Classes, memberships and PT sessions',
            'Cycling' => 'Ride bookings, capacity and waitlists',
            'Martial Arts' => 'Students, attendance and memberships',
            'Wellness' => 'Appointments, packages and memberships',
        ], $descriptions->only([
            'Gym',
            'Fitness Studio',
            'Yoga',
            'Pilates',
            'PT Studio',
            'Boxing Studio',
            'Cycling',
            'Martial Arts',
            'Wellness',
        ])->all());
    }
}
