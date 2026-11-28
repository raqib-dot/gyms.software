<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\ReachCampaignMail;
use App\Models\GymInvitation;
use App\Models\ReachEmailTemplate;
use App\Models\User;
use App\Services\EmailNotificationSettingsService;
use App\Services\GymMailSenderResolver;
use App\Services\ReachEmailPersonalization;
use App\Services\ReachEmailTemplateLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Admin → Gyms → Invite Gym (an item in the sidebar's GYMS menu).
 *
 * Sends a platform Reach template to someone who does not have a gym yet.
 * Its {{invite_url}} opens /register for that address, even while public
 * signups are closed.
 */
class AdminGymInvitationController extends Controller
{
    public function options(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $default = $this->ensureInvitationTemplate($request);

        $templates = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->orderBy('name')
            ->get(['uuid', 'name', 'subject']);

        return response()->json([
            'templates' => $templates->map(fn (ReachEmailTemplate $template): array => [
                'uuid' => (string) $template->uuid,
                'name' => (string) $template->name,
                'subject' => (string) ($template->subject ?? ''),
            ])->values(),
            'defaultTemplateUuid' => $default?->uuid,
            'expiresInDays' => GymInvitation::LIFETIME_DAYS,
            'templatesUrl' => route('admin.reach.templates.index'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'gym_name' => ['nullable', 'string', 'max:150'],
            'template_uuid' => ['required', 'string', 'max:64'],
        ]);

        // The mailer drops a switched-off email without an error, so check
        // the same switches first or the dialog would say it was sent.
        $switchedOff = app(EmailNotificationSettingsService::class)->blockReason(ReachCampaignMail::class);

        if ($switchedOff !== null) {
            return response()->json([
                'message' => $switchedOff === 'outbound_disabled'
                    ? 'Nothing was sent. The email service is switched off. Turn it on in System Settings → Email, then send again.'
                    : 'Nothing was sent. Marketing Emails is switched off, and that switch covers invitations. Turn it on in System Settings → Email, then send again.',
            ], 422);
        }

        $email = strtolower(trim((string) $validated['email']));
        $contactName = trim((string) ($validated['contact_name'] ?? ''));
        $gymName = trim((string) ($validated['gym_name'] ?? ''));

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('uuid', $validated['template_uuid'])
            ->first();

        if (! $template || trim((string) $template->html) === '') {
            return $this->fail('template_uuid', 'Pick a template that has some content.');
        }

        $this->refreshOriginalInvitationTemplate($template);

        $ownerExists = User::query()
            ->withoutGlobalScopes()
            ->where('role', 'gym_owner')
            ->where('email', $email)
            ->whereNull('deleted_at')
            ->exists();

        if ($ownerExists) {
            return $this->fail('email', 'This email address already belongs to a gym owner.');
        }

        $token = Str::random(48);
        $expiresAt = now()->addDays(GymInvitation::LIFETIME_DAYS);
        $tokens = $this->tokens($request, $email, $contactName, $gymName, $token, $expiresAt);

        $unfilled = ReachEmailPersonalization::unfilledTags(
            array_keys($tokens),
            (string) $template->subject,
            (string) $template->html,
        );

        if ($unfilled !== []) {
            return $this->fail(
                'template_uuid',
                'This template uses tags an invitation cannot fill: '.implode(', ', $unfilled)
                    .'. Pick another template, or remove those tags in Reach → Templates.'
            );
        }

        $invitation = GymInvitation::create([
            'email' => $email,
            'contact_name' => $contactName !== '' ? $contactName : null,
            'gym_name' => $gymName !== '' ? $gymName : null,
            'token_hash' => GymInvitation::hashToken($token),
            'reach_email_template_id' => $template->id,
            'invited_by_user_id' => $request->user()?->id,
            'expires_at' => $expiresAt,
        ]);

        $subject = ReachEmailPersonalization::renderSubject(
            subject: $template->subject,
            tokens: $tokens,
            fallback: 'You’re invited to '.$tokens['platform_name'],
            default: 'You’re invited to '.$tokens['platform_name'],
        );
        $html = ReachEmailPersonalization::renderHtml((string) $template->html, $tokens);

        try {
            // From the platform, so the reply goes to us.
            Mail::to($email, $contactName !== '' ? $contactName : null)
                ->send((new ReachCampaignMail($subject, $html, $tokens['unsubscribe_url']))
                    ->with(GymMailSenderResolver::FORCE_PLATFORM_DATA_KEY, true));
        } catch (\Throwable $e) {
            $invitation->delete();

            Log::warning('Gym invitation email failed', [
                'email' => $email,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'The email could not be sent: '.$e->getMessage(),
            ], 502);
        }

        $invitation->forceFill(['sent_at' => now()])->save();

        return response()->json([
            'message' => "Invitation sent to {$email}.",
            'invitation' => [
                'uuid' => $invitation->uuid,
                'email' => $invitation->email,
                'expires_at' => $invitation->expires_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function tokens(
        Request $request,
        string $email,
        string $contactName,
        string $gymName,
        string $token,
        \DateTimeInterface $expiresAt,
    ): array {
        $platformName = (string) config('app.name', 'Gyms Software');
        $inviteUrl = route('register.invite', ['token' => $token]);
        $firstName = trim((string) Str::before($contactName, ' '));
        $adminName = trim((string) ($request->user()?->name ?? ''));

        return [
            'owner_first_name' => $firstName !== '' ? $firstName : 'there',
            'owner_full_name' => $contactName !== '' ? $contactName : 'there',
            'gym_name' => $gymName !== '' ? $gymName : 'your gym',
            'platform_name' => $platformName,
            'invite_url' => $inviteUrl,
            'invite_email' => $email,
            'invite_expires_at' => $expiresAt->format('F j, Y'),
            'invited_by_name' => $adminName !== '' ? $adminName : $platformName,
            'action_url' => $inviteUrl,
            'gym_logo_url' => rtrim((string) config('app.url'), '/').'/images/logo-black.png',
            'platform_logo_light_url' => rtrim((string) config('app.url'), '/').'/images/logo-white.png',
            'platform_logo_dark_url' => rtrim((string) config('app.url'), '/').'/images/logo-black.png',
            'accent_color' => '#2563eb',
            'year' => (string) now()->year,
            'unsubscribe_url' => URL::temporarySignedRoute('email.unsubscribe', now()->addYear(), [
                'email' => $email,
                'scope' => 'platform',
                'campaign' => 'gym-invitation',
            ]),
        ];
    }

    /**
     * The starter invitation email, created the first time anyone opens the
     * dialog so there is always one to pick.
     */
    private function ensureInvitationTemplate(Request $request): ?ReachEmailTemplate
    {
        $definition = ReachEmailTemplateLibrary::gymInvitationTemplate();

        $existing = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->whereIn('name', ReachEmailTemplateLibrary::templateNameVariants($definition['name']))
            ->orderBy('id')
            ->first();

        if ($existing) {
            $this->refreshOriginalInvitationTemplate($existing);

            return $existing;
        }

        return ReachEmailTemplate::create([
            'gym_id' => null,
            'name' => $definition['name'],
            'subject' => $definition['subject'],
            'editor_state_json' => null,
            'html' => $definition['html'],
            'created_by_user_id' => $request->user()?->id,
        ]);
    }

    private function refreshOriginalInvitationTemplate(ReachEmailTemplate $template): void
    {
        if ($template->gym_id === null
            && $template->name === ReachEmailTemplateLibrary::GYM_INVITATION_TEMPLATE_NAME
            && $template->editor_state_json === null
            && ReachEmailTemplateLibrary::isOriginalGymInvitationHtml((string) $template->html)) {
            $template->update(['html' => ReachEmailTemplateLibrary::gymInvitationTemplate()['html']]);
        }
    }

    private function fail(string $field, string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isSoftwareAdmin(), 403);
    }
}
