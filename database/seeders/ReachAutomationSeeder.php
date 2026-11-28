<?php

namespace Database\Seeders;

use App\Services\ReachAutomationDefaults;
use Illuminate\Database\Seeder;

class ReachAutomationSeeder extends Seeder
{
    public function run(): void
    {
        app(ReachAutomationDefaults::class)->ensureSystemAutomations();
    }
}
