<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\ReachEmailCampaign;
use App\Models\Setting;
use App\Models\User;
use App\Services\SmsNotificationSettingsService;
use App\Services\SmsSendingPolicyService;
use App\Services\TwilioService;
use App\Support\SmsPhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminReachSmsController extends Controller
{
    use ReadsScalarQueryInput;

    public function __construct(
        private readonly TwilioService $twilio,
        private readonly SmsNotificationSettingsService $notificationSettings,
        private readonly SmsSendingPolicyService $sendingPolicy,
    ) {
    }

    public function index(Request $request): View
    {
        $this->authorize('viewAny', ReachEmailCampaign::class);

        return view('admin.reach.sms.index', [
            'sender' => trim((string) Setting::get('services.twilio.platform_sender', config('services.twilio.platform_sender', ''))),
            'messagingServiceSid' => trim((string) Setting::get('services.twilio.platform_messaging_service_sid', config('services.twilio.platform_messaging_service_sid', ''))),
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ReachEmailCampaign::class);

        $q = trim($this->scalarInput($request, 'q', ''));

        if (strlen($q) < 2) {
            return response()->json([]);
        }

        $users = User::query()
            ->withoutGlobalScope('gym')
            ->where(function ($query) use ($q) {
                $query->where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%");
            })
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            // Platform texts go only to people who said yes to texts and have
            // not opted out since, so no one else can be picked.
            ->whereNotNull('sms_consent_given_at')
            ->whereNull('sms_opted_out_at')
            ->where(fn (Builder $query) => $this->whereTextChoicesAreKeptHere($query))
            ->orderBy('name')
            ->limit(15)
            ->get(['id', 'name', 'email', 'phone', 'role']);

        return response()->json($users->map(fn ($u) => [
            'id' => $u->id,
            'name' => (string) ($u->name ?? $u->email),
            'email' => (string) ($u->email ?? ''),
            'phone' => (string) $u->phone,
            'role' => (string) ($u->role ?? ''),
        ]));
    }

    public function send(Request $request): RedirectResponse
    {
        $this->authorize('viewAny', ReachEmailCampaign::class);

        if (! $this->notificationSettings->enabled('platform_broadcasts')) {
            return back()
                ->withInput()
                ->withErrors(['body' => 'Platform Broadcasts are switched off in System Settings → SMS.']);
        }

        // Quiet hours are clock times in the platform's time zone. Read in
        // UTC (the app's own zone), a 21:00 start let texts go out until
        // 22:00 all summer.
        if ($this->sendingPolicy->inQuietHours(now($this->platformTimezone()))) {
            return back()
                ->withInput()
                ->withErrors(['body' => sprintf(
                    'Quiet hours are on (%s to %s). Broadcast SMS can be sent again after %s.',
                    $this->sendingPolicy->quietHoursFrom(),
                    $this->sendingPolicy->quietHoursTo(),
                    $this->sendingPolicy->quietHoursTo(),
                )]);
        }

        $messagingServiceSid = trim((string) Setting::get('services.twilio.platform_messaging_service_sid', config('services.twilio.platform_messaging_service_sid', '')));
        $sender = trim((string) Setting::get('services.twilio.platform_sender', config('services.twilio.platform_sender', '')));

        if ($messagingServiceSid === '' && $sender === '') {
            return back()
                ->withInput()
                ->withErrors(['from' => 'No SMS sender configured. Set TWILIO_PLATFORM_MESSAGING_SERVICE_SID or TWILIO_PLATFORM_SENDER in your environment.']);
        }

        $validated = $request->validate([
            'recipient_ids' => ['required', 'array', 'min:1', 'max:50'],
            'recipient_ids.*' => ['required', 'integer', 'exists:users,id'],
            'body' => ['required', 'string', 'max:1600'],
        ]);

        $recipients = User::query()
            ->withoutGlobalScope('gym')
            ->with(['gym' => fn ($query) => $query->withoutGlobalScopes()])
            ->whereIn('id', $validated['recipient_ids'])
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->get(['id', 'name', 'phone', 'gym_id', 'sms_consent_given_at', 'sms_opted_out_at']);

        if ($recipients->isEmpty()) {
            return back()->withErrors(['recipient_ids' => 'No valid recipients with a phone number found.'])->withInput();
        }

        // Messaging Service SID takes priority — Twilio handles alpha sender + fallback routing per country.
        $sendOptions = $messagingServiceSid !== ''
            ? ['messagingServiceSid' => $messagingServiceSid]
            : ['from' => $sender];

        $gymsHostedHere = Gym::query()
            ->hostedOnThisNode()
            ->whereIn('id', $recipients->pluck('gym_id')->filter()->unique()->values())
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $sent = 0;
        $failed = 0;
        $otherServer = 0;
        $noConsent = 0;
        $badNumber = 0;
        $quietHours = 0;
        foreach ($recipients as $recipient) {
            // See whereTextChoicesAreKeptHere(): the copy here of someone
            // whose gym runs on another server can still say yes to texts
            // after they said no there.
            if ($recipient->gym_id !== null && ! in_array((int) $recipient->gym_id, $gymsHostedHere, true)) {
                $otherServer++;

                continue;
            }

            // Checked again here, not only in the search: a person can opt
            // out (reply STOP to their gym, or switch texts off in the member
            // portal) after they were picked. Twilio's own STOP block only
            // covers the gym's number, not the platform sender.
            if (! $recipient->hasSmsConsent() || $recipient->hasSmsOptedOut()) {
                $noConsent++;

                continue;
            }

            // Numbers are stored as typed ("07700 900123"). Twilio needs
            // +447700900123, so read it with the gym's country, as gym texts do.
            $region = SmsPhoneNumber::needsRegion($recipient->phone) ? $recipient->smsPhoneRegion() : null;
            $toNumber = SmsPhoneNumber::toE164($recipient->phone, $region);
            if ($toNumber === null) {
                $badNumber++;

                continue;
            }

            if ($this->sendingPolicy->inQuietHours(now($this->recipientTimezone($recipient)))) {
                $quietHours++;

                continue;
            }

            try {
                $this->twilio->sendMessage($toNumber, $validated['body'], $sendOptions);
                $sent++;
            } catch (\Throwable) {
                $failed++;
            }
        }

        $message = "SMS sent to {$sent} recipient" . ($sent === 1 ? '' : 's') . '.';
        if ($failed > 0) {
            $message .= " {$failed} failed.";
        }
        if ($otherServer > 0) {
            $message .= " {$otherServer} not sent because their gym runs on another server, so their text choices cannot be checked here.";
        }
        if ($noConsent > 0) {
            $message .= " {$noConsent} not sent because they have not agreed to texts or have opted out.";
        }
        if ($badNumber > 0) {
            $message .= " {$badNumber} not sent because their phone number cannot get texts.";
        }
        if ($quietHours > 0) {
            $message .= " {$quietHours} not sent because it is quiet hours where they are.";
        }

        return redirect()
            ->route('admin.reach.sms.index')
            ->with('success', $message);
    }

    /**
     * Only people whose yes or no to texts is kept on this node: no gym, or
     * a gym this node runs. A gym moved to a client node leaves a copy of its
     * people here that nothing updates, so a member who later replied STOP or
     * switched texts off there still looks agreed here. Twilio's STOP block
     * does not cover the platform sender, so they would be texted anyway.
     *
     * @param  Builder<User>  $users
     */
    private function whereTextChoicesAreKeptHere(Builder $users): void
    {
        $users->whereNull('gym_id')
            ->orWhereIn('gym_id', Gym::query()->hostedOnThisNode()->select('id'));
    }

    /**
     * The platform's own time zone: the default for new gyms, set under
     * Localization. The app itself runs in UTC.
     */
    private function platformTimezone(): string
    {
        return $this->validTimezone(Setting::get('localization.timezone.default_gym', 'Europe/London')) ?? 'Europe/London';
    }

    /**
     * Quiet hours mean night time where the person is: their gym's time
     * zone, or the platform's when they have no gym.
     */
    private function recipientTimezone(User $recipient): string
    {
        return $this->validTimezone($recipient->gym?->timezone) ?? $this->platformTimezone();
    }

    private function validTimezone(mixed $timezone): ?string
    {
        $timezone = trim((string) $timezone);
        if ($timezone === '') {
            return null;
        }

        try {
            new \DateTimeZone($timezone);
        } catch (\Throwable) {
            return null;
        }

        return $timezone;
    }
}
