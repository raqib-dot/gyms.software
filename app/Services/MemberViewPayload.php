<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Builds the shared sections of the member view payload used by both the
 * software-admin user page and the gym-staff member page. Context-specific
 * pieces (urls, actions, notices) are added by the calling controller.
 */
class MemberViewPayload
{
    /**
     * @param bool $includePhotoRoute whether the viewer can access the
     *                                staff-only members.photo route (false for software admins)
     */
    public function build(User $member, bool $includePhotoRoute = true): array
    {
        $member->loadMissing([
            'activeMembership.membershipPlan',
            'latestMembership.membershipPlan',
        ]);

        return [
            'member' => $this->memberSection($member, $includePhotoRoute),
            'personal' => $this->personalSection($member),
            'credentials' => $this->credentialsSection($member),
            'attendance' => $this->attendanceSection($member),
            'membership' => $this->membershipSection($member),
            'stats' => $this->statsSection($member),
            'activity' => $this->activitySection($member),
        ];
    }

    public function displayName(User $member): string
    {
        $name = trim((string) ($member->full_name ?? ''));

        return $name !== '' ? $name : (string) $member->name;
    }

    private function memberSection(User $member, bool $includePhotoRoute): array
    {
        $displayName = $this->displayName($member);

        $status = ['label' => 'Active', 'tone' => 'green'];
        if ($member->trashed()) {
            $status = ['label' => 'Deleted', 'tone' => 'red'];
        } elseif (! $member->is_active) {
            $status = ['label' => 'Inactive', 'tone' => 'red'];
        } elseif ($member->approved_at === null && $member->role !== User::ROLE_SOFTWARE_ADMIN) {
            $status = ['label' => 'Pending Approval', 'tone' => 'amber'];
        }

        $memberNumber = trim((string) ($member->member_number ?? ''));

        return [
            'id' => (int) $member->id,
            'name' => $displayName,
            'initials' => $this->initials($member, $displayName),
            'photoUrl' => $this->photoUrl($member, $includePhotoRoute),
            'status' => $status,
            'memberId' => $memberNumber !== '' ? $memberNumber : ('#' . $member->id),
            'idLabel' => $member->role === User::ROLE_MEMBER ? 'Member ID' : 'User ID',
            'memberSince' => $this->formatDate($member->created_at),
            'lastLogin' => $member->last_login_at ? $member->last_login_at->format('d M Y H:i') : 'Never',
            'roleLabel' => (string) $member->role_display,
        ];
    }

    private function personalSection(User $member): array
    {
        $dob = null;
        if ($member->date_of_birth) {
            $dob = $member->date_of_birth->format('d M Y');
            if ($member->age !== null) {
                $dob .= ' (' . $member->age . ' years)';
            }
        }

        $address = trim((string) ($member->full_address ?? ''));
        if ($address === '') {
            $address = trim((string) ($member->address ?? ''));
        }

        $emergency = trim((string) ($member->emergency_contact_name ?? ''));
        $emergencyPhone = trim((string) ($member->emergency_contact_phone ?? ''));
        if ($emergency !== '' && $emergencyPhone !== '') {
            $emergency .= ' — ' . $emergencyPhone;
        } elseif ($emergency === '') {
            $emergency = $emergencyPhone;
        }

        return [
            'fullName' => $this->displayName($member),
            'email' => (string) $member->email,
            'emailVerified' => $member->email_verified_at !== null,
            'phone' => trim((string) ($member->phone ?? '')),
            'phoneVerified' => $member->phone_verified_at !== null,
            'dateOfBirth' => $dob,
            'gender' => trim((string) ($member->gender ?? '')),
            'address' => $address,
            'emergencyContact' => $emergency,
        ];
    }

    private function credentialsSection(User $member): array
    {
        $accountStatus = $member->trashed()
            ? ['label' => 'Deleted', 'tone' => 'red']
            : ($member->is_active
                ? ['label' => 'Active', 'tone' => 'green']
                : ['label' => 'Inactive', 'tone' => 'red']);

        return [
            'pin' => $member->revealed_pin ?: null,
            'hasPin' => $member->pin_code !== null,
            'emailVerified' => $member->email_verified_at !== null,
            'twoFactor' => (bool) $member->has_two_factor,
            'accountStatus' => $accountStatus,
            'role' => (string) $member->role_display,
        ];
    }

    private function attendanceSection(User $member): array
    {
        $days = 90;
        $start = now()->subDays($days - 1)->startOfDay();

        $counts = $member->checkIns()
            ->where('checked_in_at', '>=', $start)
            ->selectRaw('DATE(checked_in_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $start->copy()->addDays($i);
            $key = $date->format('Y-m-d');
            $series[] = [
                'date' => $key,
                'label' => $date->format('M j'),
                'count' => (int) ($counts[$key] ?? 0),
            ];
        }

        $lastCheckIn = $member->checkIns()->max('checked_in_at');

        return [
            'total' => $member->checkIns()->count(),
            'thisMonth' => $member->checkIns()
                ->where('checked_in_at', '>=', now()->startOfMonth())
                ->count(),
            'thisWeek' => $member->checkIns()
                ->where('checked_in_at', '>=', now()->startOfWeek())
                ->count(),
            'lastCheckIn' => $lastCheckIn ? Carbon::parse($lastCheckIn)->format('d M Y H:i') : 'Never',
            'series' => $series,
        ];
    }

    private function membershipSection(User $member): array
    {
        $active = $member->activeMembership;
        $hasActive = $active !== null;

        if ($hasActive) {
            $planName = (string) ($active->membershipPlan?->name ?? 'Membership');
            $daysLeft = $active->renewal_days_left;
            $banner = ['tone' => 'green', 'title' => $planName, 'text' => 'Membership is active.'];
            if (is_int($daysLeft) && $daysLeft < 0) {
                $banner = ['tone' => 'red', 'title' => $planName, 'text' => 'Renewal is overdue.'];
            } elseif ($active->end_date && $active->end_date->lte(now()->addDays(7))) {
                $banner = ['tone' => 'amber', 'title' => $planName, 'text' => 'Membership ends within 7 days.'];
            }

            $rows = [
                'status' => ucfirst((string) $active->status),
                'type' => $planName,
                'startDate' => $this->formatDate($active->start_date),
                'endDate' => $active->end_date ? $this->formatDate($active->end_date) : 'Ongoing',
                'nextRenewal' => $active->renewal_date ? $this->formatDate($active->renewal_date) : null,
                'autoRenew' => $active->auto_renew ? 'Yes' : 'No',
            ];
        } else {
            $banner = [
                'tone' => 'gray',
                'title' => 'No Active Membership',
                'text' => 'Member does not have an active membership.',
            ];
            $rows = [
                'status' => 'No Active Membership',
                'type' => null,
                'startDate' => null,
                'endDate' => null,
                'nextRenewal' => null,
                'autoRenew' => null,
            ];
        }

        return [
            'hasActive' => $hasActive,
            'activeMembershipId' => $active?->id,
            'banner' => $banner,
            'rows' => $rows,
            'history' => $this->membershipHistory($member),
        ];
    }

    private function membershipHistory(User $member): array
    {
        return $member->memberships()
            ->with('membershipPlan')
            ->latest('start_date')
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(function (Membership $membership): array {
                $period = $this->formatDate($membership->start_date);
                $period .= ' — ' . ($membership->end_date ? $this->formatDate($membership->end_date) : 'Ongoing');

                return [
                    'id' => (int) $membership->id,
                    'plan' => (string) ($membership->membershipPlan?->name ?? 'Membership'),
                    'status' => ucwords(str_replace('_', ' ', (string) $membership->status)),
                    'statusTone' => match ((string) $membership->status) {
                        Membership::STATUS_ACTIVE => 'green',
                        Membership::STATUS_PAUSED, Membership::STATUS_AWAITING_RECEPTION_PAYMENT => 'amber',
                        Membership::STATUS_CANCELLED, Membership::STATUS_EXPIRED => 'red',
                        default => 'gray',
                    },
                    'period' => $period,
                    'payment' => (string) $membership->payment_method_display,
                    'price' => $membership->price_paid !== null
                        ? '£' . number_format((float) $membership->price_paid, 2)
                        : null,
                ];
            })
            ->values()
            ->all();
    }

    private function statsSection(User $member): array
    {
        $outstanding = (float) $member->transactions()
            ->whereIn('payment_status', ['pending', 'partial'])
            ->sum('amount_due');

        return [
            'totalCheckIns' => $member->checkIns()->count(),
            'classesBooked' => $member->classBookings()->count(),
            'activeMemberships' => $member->memberships()->where('status', Membership::STATUS_ACTIVE)->count(),
            'transactions' => $member->transactions()->count(),
            'outstanding' => '£' . number_format($outstanding, 2),
        ];
    }

    private function activitySection(User $member): array
    {
        $items = collect();

        AuditLog::query()
            ->where('auditable_type', User::class)
            ->where('auditable_id', $member->id)
            ->latest()
            ->limit(15)
            ->get()
            ->each(function (AuditLog $log) use ($items): void {
                $items->push([
                    'id' => 'audit-' . $log->id,
                    'type' => (string) $log->event,
                    'title' => (string) $log->event_display,
                    'at' => $log->created_at,
                ]);
            });

        if ($member->created_at) {
            $items->push([
                'id' => 'account-created',
                'type' => 'created',
                'title' => 'Account Created',
                'at' => $member->created_at,
            ]);
        }

        if ($member->email_verified_at) {
            $items->push([
                'id' => 'email-verified',
                'type' => 'verified',
                'title' => 'Email Verified',
                'at' => $member->email_verified_at,
            ]);
        }

        if ($member->last_login_at) {
            $items->push([
                'id' => 'last-login',
                'type' => 'login',
                'title' => 'Last Login',
                'at' => $member->last_login_at,
            ]);
        }

        return $items
            ->filter(fn (array $item): bool => $item['at'] !== null)
            ->sortByDesc(fn (array $item) => $item['at'])
            ->values()
            ->map(fn (array $item): array => [
                'id' => $item['id'],
                'type' => $item['type'],
                'title' => $item['title'],
                'time' => Carbon::parse($item['at'])->format('d M Y g:i A'),
            ])
            ->all();
    }

    private function initials(User $member, string $displayName): string
    {
        $first = trim((string) ($member->first_name ?? ''));
        $last = trim((string) ($member->last_name ?? ''));

        if ($first !== '' || $last !== '') {
            return strtoupper(mb_substr($first, 0, 1) . mb_substr($last, 0, 1));
        }

        $parts = preg_split('/\s+/', trim($displayName)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_substr($part, 0, 1);
        }

        return strtoupper($initials !== '' ? $initials : 'M');
    }

    private function photoUrl(User $member, bool $includePhotoRoute): ?string
    {
        if ($includePhotoRoute) {
            $photo = trim((string) ($member->photo_url ?? ''));
            if ($photo !== '') {
                return $photo;
            }
        }

        $avatar = trim((string) ($member->avatar_url ?? ''));

        return $avatar !== '' ? $avatar : null;
    }

    private function formatDate($value): ?string
    {
        if (! $value) {
            return null;
        }

        return Carbon::parse($value)->format('d M Y');
    }
}
