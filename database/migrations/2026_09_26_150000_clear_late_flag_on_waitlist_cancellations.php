<?php

use App\Services\ClassBookingRepairService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Give back the class credit members lost by leaving a waitlist inside
     * the gym's cancellation window.
     *
     * Those cancellations were flagged late, and a late cancellation uses a
     * credit, although the member never had a place. Only rows that were
     * cancelled while still waiting are touched, the flag is only ever
     * cleared, and every row changed is logged. Running it again does
     * nothing. classes:repair-bookings runs the same code by hand.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            app(ClassBookingRepairService::class)->repairWaitlistLateCancellations();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Waitlist late-cancel repair failed during migrate; run classes:repair-bookings by hand.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the old values were wrong.
     */
    public function down(): void
    {
    }
};
