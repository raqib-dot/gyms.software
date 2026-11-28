# Mega Menu Descriptions Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the nine Solutions mega-menu facility descriptions with the approved copy.

**Architecture:** Keep the copy in the existing `HeaderNavigation` mapping, which already feeds the shared navigation views. Add one focused feature test that converts the Solutions links into a title-to-description map and compares all nine requested values exactly.

**Tech Stack:** PHP 8, Laravel, PHPUnit

## Global Constraints

- Change only the descriptions for Gym, Fitness Studio, Yoga, Pilates, PT Studio, Boxing Studio, Cycling, Martial Arts, and Wellness.
- Preserve titles, icons, destinations, grouping, responsive behavior, and all other navigation copy.
- Use the supplied capitalization and punctuation exactly.

---

### Task 1: Update and verify facility descriptions

**Files:**
- Create: `tests/Feature/MarketingHeaderNavigationTest.php`
- Modify: `app/Support/Marketing/HeaderNavigation.php:20-28`

**Interfaces:**
- Consumes: `App\Support\Marketing\HeaderNavigation::menus(string $locale): array`
- Produces: the existing Solutions-link payload with the approved `description` values; no new public API

- [ ] **Step 1: Write the failing test**

```php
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
```

- [ ] **Step 2: Run the focused test to verify it fails**

Run: `php artisan test tests/Feature/MarketingHeaderNavigationTest.php --no-coverage`

Expected: FAIL because the current facility descriptions differ from the approved mapping.

- [ ] **Step 3: Apply the minimal production change**

Replace the existing nine entries in `$details` with:

```php
'Gym' => ['weights', 'Memberships, access and Direct Debits'],
'Fitness Studio' => ['grid', 'Classes, credits and packages'],
'Yoga' => ['sun', 'Class passes, drop-ins and bookings'],
'Pilates' => ['activity', 'Classes, waitlists and packages'],
'PT Studio' => ['users', 'Clients, trainers and PT sessions'],
'Boxing Studio' => ['weights', 'Classes, memberships and PT sessions'],
'Cycling' => ['activity', 'Ride bookings, capacity and waitlists'],
'Martial Arts' => ['shield', 'Students, attendance and memberships'],
'Wellness' => ['heart', 'Appointments, packages and memberships'],
```

- [ ] **Step 4: Run focused and related tests**

Run: `php artisan test tests/Feature/MarketingHeaderNavigationTest.php tests/Feature/GymSolutionsPageTest.php tests/Feature/FitnessSolutionsPageTest.php tests/Feature/YogaSolutionsPageTest.php tests/Feature/PilatesSolutionsPageTest.php tests/Feature/PersonalTrainerSolutionsPageTest.php tests/Feature/BoxingSolutionsPageTest.php tests/Feature/CyclingSolutionsPageTest.php tests/Feature/MartialArtsSolutionsPageTest.php tests/Feature/WellnessSolutionsPageTest.php --no-coverage`

Expected: PASS with no failures or warnings.

- [ ] **Step 5: Commit the implementation**

```bash
git add tests/Feature/MarketingHeaderNavigationTest.php app/Support/Marketing/HeaderNavigation.php
git commit -m "fix: update mega menu descriptions"
```
