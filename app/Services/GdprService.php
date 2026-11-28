<?php

namespace App\Services;

use App\Models\User;
use App\Models\Gym;
use App\Models\CheckIn;
use App\Models\Payment;
use App\Models\ClassBooking;
use App\Models\Membership;
use App\Models\Feedback;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Carbon\Carbon;

/**
 * GDPR Compliance Service
 * 
 * Per spec: GDPR compliance requirements
 * - Right to access: Export all personal data
 * - Right to erasure: Anonymize personal data (can't delete for financial records)
 * - Data retention: Keep anonymized financial records per legal requirements
 */
class GdprService
{
    /**
     * Export all personal data for a user (GDPR Data Subject Access Request).
     *
     * @return array{success: bool, file_path: ?string, data: array}
     */
    public function exportUserData(User $user): array
    {
        Log::info('GdprService: Starting data export', ['user_id' => $user->id]);

        $data = [
            'export_date' => now()->toIso8601String(),
            'user' => $this->getUserPersonalData($user),
            'memberships' => $this->getMembershipData($user),
            'check_ins' => $this->getCheckInData($user),
            'payments' => $this->getPaymentData($user),
            'class_bookings' => $this->getClassBookingData($user),
            'transactions' => $this->getTransactionData($user),
            'feedback' => $this->getFeedbackData($user),
        ];

        // Generate JSON file
        $filename = "gdpr-export-{$user->id}-" . now()->format('Y-m-d-His') . '.json';
        $filePath = "gdpr-exports/{$filename}";

        Storage::disk('local')->put($filePath, json_encode($data, JSON_PRETTY_PRINT));

        Log::info('GdprService: Data export completed', [
            'user_id' => $user->id,
            'file_path' => $filePath,
        ]);

        return [
            'success' => true,
            'file_path' => $filePath,
            'data' => $data,
        ];
    }

    /**
     * Anonymize user data (Right to Erasure / Right to be Forgotten).
     * 
     * Note: Financial records are kept but anonymized per legal requirements.
     */
    public function anonymizeUser(User $user, string $reason = 'User requested erasure'): array
    {
        Log::info('GdprService: Starting user anonymization', [
            'user_id' => $user->id,
            'reason' => $reason,
        ]);

        $anonymizedId = 'ANON-' . Str::random(10);
        $result = ['anonymized_records' => []];

        DB::transaction(function () use ($user, $anonymizedId, &$result) {
            // Anonymize check-ins (keep for attendance metrics)
            $checkInCount = CheckIn::where('user_id', $user->id)->update([
                'guest_name' => null,
                'guest_phone' => null,
                'validation_message' => 'GDPR Anonymized',
                'override_reason' => null,
            ]);
            $result['anonymized_records']['check_ins'] = $checkInCount;

            // Anonymize feedback (keep for improvement tracking)
            $feedbackCount = Feedback::where('user_id', $user->id)->update([
                'contact_email' => null,
                'contact_phone' => null,
                'message' => '[GDPR Anonymized] ' . now()->toDateString(),
            ]);
            $result['anonymized_records']['feedback'] = $feedbackCount;

            // Keep payment records but remove personal notes
            $paymentCount = Payment::where('user_id', $user->id)->update([
                'notes' => 'GDPR Anonymized',
            ]);
            $result['anonymized_records']['payments'] = $paymentCount;

            // Anonymize transactions
            $transactionCount = Transaction::where('user_id', $user->id)->update([
                'notes' => 'GDPR Anonymized',
            ]);
            $result['anonymized_records']['transactions'] = $transactionCount;

            // Keep class bookings but remove notes
            $bookingCount = ClassBooking::where('user_id', $user->id)->update([
                'notes' => null,
            ]);
            $result['anonymized_records']['class_bookings'] = $bookingCount;

            // Anonymize user profile
            $user->update([
                'first_name' => 'Anonymized',
                'last_name' => 'User',
                'email' => "{$anonymizedId}@anonymized.local",
                'phone' => null,
                'address' => null,
                'emergency_contact_name' => null,
                'emergency_contact_phone' => null,
                'medical_notes' => null,
                'notes' => 'GDPR Anonymized: ' . now()->toIso8601String(),
                'photo_url' => null,
                'date_of_birth' => null,
                'password' => bcrypt(Str::random(32)), // Invalidate password
                'remember_token' => null,
                'two_factor_secret' => null,
                'two_factor_confirmed_at' => null,
                'email_verified_at' => null,
                'is_active' => false,
                'anonymized_at' => now(),
                'anonymized_reason' => 'GDPR erasure request',
            ]);

            // Cancel any active memberships
            Membership::where('user_id', $user->id)
                ->whereNull('cancelled_at')
                ->update([
                    'cancelled_at' => now(),
                    'cancellation_reason' => 'GDPR erasure request',
                ]);
        });

        // Create audit log entry
        if (class_exists(\App\Models\AuditLog::class)) {
            \App\Models\AuditLog::create([
                'gym_id' => $user->gym_id,
                'user_id' => $user->id,
                'auditable_type' => User::class,
                'auditable_id' => $user->id,
                'event' => 'gdpr_anonymized',
                'old_values' => ['email' => '[REDACTED]'],
                'new_values' => ['anonymized_id' => $anonymizedId],
                'ip_address' => request()->ip(),
                'user_agent' => 'System: GdprService',
            ]);
        }

        Log::info('GdprService: User anonymization completed', [
            'user_id' => $user->id,
            'anonymized_id' => $anonymizedId,
            'result' => $result,
        ]);

        return array_merge($result, [
            'success' => true,
            'anonymized_id' => $anonymizedId,
        ]);
    }

    /**
     * Get user's personal profile data.
     */
    protected function getUserPersonalData(User $user): array
    {
        return [
            'id' => $user->id,
            'uuid' => $user->uuid,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'phone' => $user->phone,
            'address' => $user->address,
            'date_of_birth' => $user->date_of_birth?->format('Y-m-d'),
            'emergency_contact_name' => $user->emergency_contact_name,
            'emergency_contact_phone' => $user->emergency_contact_phone,
            'created_at' => $user->created_at?->toIso8601String(),
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
        ];
    }

    /**
     * Get user's membership history.
     */
    protected function getMembershipData(User $user): array
    {
        return Membership::where('user_id', $user->id)
            ->with('plan:id,name')
            ->get()
            ->map(fn ($m) => [
                'plan_name' => $m->plan?->name,
                'status' => $m->status,
                'start_date' => $m->start_date?->format('Y-m-d'),
                'end_date' => $m->end_date?->format('Y-m-d'),
                'created_at' => $m->created_at?->toIso8601String(),
            ])
            ->toArray();
    }

    /**
     * Get user's check-in history.
     */
    protected function getCheckInData(User $user): array
    {
        return CheckIn::where('user_id', $user->id)
            ->get()
            ->map(fn ($c) => [
                'checked_in_at' => $c->checked_in_at?->toIso8601String(),
                'checked_out_at' => $c->checked_out_at?->toIso8601String(),
                'check_in_method' => $c->check_in_method,
                'location' => $c->location,
            ])
            ->toArray();
    }

    /**
     * Get user's payment history.
     */
    protected function getPaymentData(User $user): array
    {
        return Payment::where('user_id', $user->id)
            ->get()
            ->map(fn ($p) => [
                'amount' => $p->amount,
                'currency' => $p->currency,
                'status' => $p->status,
                'payment_method' => $p->payment_method,
                'created_at' => $p->created_at?->toIso8601String(),
            ])
            ->toArray();
    }

    /**
     * Get user's class booking history.
     */
    protected function getClassBookingData(User $user): array
    {
        return ClassBooking::where('user_id', $user->id)
            ->with('schedule.gymClass:id,name')
            ->get()
            ->map(fn ($b) => [
                'class_name' => $b->schedule?->gymClass?->name,
                'scheduled_date' => $b->schedule?->starts_at?->format('Y-m-d H:i'),
                'status' => $b->status,
                'booked_at' => $b->created_at?->toIso8601String(),
            ])
            ->toArray();
    }

    /**
     * Get user's transaction history.
     */
    protected function getTransactionData(User $user): array
    {
        return Transaction::where('user_id', $user->id)
            ->with('items.product:id,name')
            ->get()
            ->map(fn ($t) => [
                'total' => $t->total,
                'currency' => $t->currency,
                'items' => $t->items->map(fn ($i) => [
                    'product' => $i->product?->name,
                    'quantity' => $i->quantity,
                    'price' => $i->price,
                ])->toArray(),
                'created_at' => $t->created_at?->toIso8601String(),
            ])
            ->toArray();
    }

    /**
     * Get user's feedback submissions.
     */
    protected function getFeedbackData(User $user): array
    {
        return Feedback::where('user_id', $user->id)
            ->get()
            ->map(fn ($f) => [
                'type' => $f->type,
                'rating' => $f->rating,
                'message' => $f->message,
                'created_at' => $f->created_at?->toIso8601String(),
            ])
            ->toArray();
    }

    /**
     * Schedule automatic data cleanup for inactive anonymized users.
     * Run this periodically to clean up very old anonymized data.
     */
    public function cleanupOldAnonymizedData(int $retentionYears = 7): int
    {
        $threshold = now()->subYears($retentionYears);
        $count = 0;

        // Only delete truly old anonymized users (after financial record retention period)
        User::where('anonymized_at', '<', $threshold)
            ->whereNotNull('anonymized_at')
            ->chunk(100, function ($users) use (&$count) {
                foreach ($users as $user) {
                    // Delete related data that's past retention
                    CheckIn::where('user_id', $user->id)->delete();
                    ClassBooking::where('user_id', $user->id)->delete();
                    Feedback::where('user_id', $user->id)->delete();
                    
                    // Note: Keep payments and transactions for legal requirements
                    
                    $user->delete();
                    $count++;
                }
            });

        Log::info('GdprService: Cleaned up old anonymized data', [
            'deleted_count' => $count,
            'retention_years' => $retentionYears,
        ]);

        return $count;
    }
}