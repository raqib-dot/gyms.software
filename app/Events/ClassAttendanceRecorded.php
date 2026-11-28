<?php

namespace App\Events;

use App\Models\ClassBooking;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ClassAttendanceRecorded
{
    use Dispatchable, SerializesModels;

    /**
     * @param  int|null  $recordedBy  The staff user who marked it, when known.
     *                                 A coach marking their own class is not
     *                                 told about their own taps.
     */
    public function __construct(
        public readonly ClassBooking $booking,
        public readonly string $status,
        public readonly ?int $recordedBy = null
    ) {
    }
}
