<?php

namespace App\Http\Controllers\MemberPortal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\LocaleResolver;
use App\Services\MemberProfilePayload;
use App\Services\RemoteGymOwnerPasswordSyncService;
use App\Support\EmailConsent;
use App\Support\MemberFilePaths;
use App\Support\PublicAvatarFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MemberProfileController extends Controller
{
    public function __construct(private readonly MemberProfilePayload $payload) {}

    public function show(Request $request): View
    {
        return view('member-portal.profile', [
            'profilePayload' => $this->payload->build($request->user()),
        ]);
    }

    /**
     * The signed-in member's own photo, taken at the kiosk or added by staff.
     * It is on the private disk, and the staff route for it sends members
     * away, so the profile showed a broken picture without this.
     */
    public function photo(Request $request): StreamedResponse
    {
        $member = $request->user();

        // photo_path can come from a CSV import: only a file in this gym's
        // member photo folder is served, never another gym's.
        $path = MemberFilePaths::memberPhoto(is_string($member->photo_path) ? $member->photo_path : null, $member->gym_id);
        $disk = Storage::disk('local');

        abort_if($path === null || ! $disk->exists($path), 404);

        $contentType = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return $disk->response($path, null, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function updateDetails(Request $request): JsonResponse
    {
        $member = $request->user();

        // The platform admin stores gender as lowercase "male"/"female", so a
        // page opened on such a member posts that spelling back.
        $submittedGender = $request->input('gender');
        if (is_string($submittedGender) && User::formGender($submittedGender) !== null) {
            $request->merge(['gender' => User::formGender($submittedGender)]);
        }

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'address_line_1' => ['nullable', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'county' => ['nullable', 'string', 'max:100'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
        ]);

        // A gender this page has no option for (support can record "other")
        // shows as blank and comes back blank. Leave it as it is.
        if (($validated['gender'] ?? null) === null && $member->hasGenderOutsideForms()) {
            unset($validated['gender']);
        }

        $validated['name'] = trim($validated['first_name'] . ' ' . $validated['last_name']);

        $member->update($validated);

        return response()->json([
            'message' => __('member_portal.profile.details_saved'),
            'payload' => $this->payload->build($member->fresh()),
        ]);
    }

    public function updateContact(Request $request): JsonResponse
    {
        $member = $request->user();

        $validated = $request->validate([
            'phone' => ['nullable', 'string', 'max:20'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:100'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
        ]);

        // A new number loses its verified mark (see User::boot), and the gym
        // stops texting until staff check it. Say so, or the member is left
        // wondering why the gym's texts stopped.
        $wasGettingTexts = $member->hasVerifiedPhone()
            && $member->hasSmsConsent()
            && !$member->hasSmsOptedOut();

        $member->update($validated);
        $textsPaused = $wasGettingTexts && !$member->hasVerifiedPhone();

        return response()->json([
            'message' => __($textsPaused ? 'member_portal.profile.contact_saved_phone_check' : 'member_portal.profile.contact_saved'),
            'payload' => $this->payload->build($member->fresh()),
        ]);
    }

    public function updatePreferences(Request $request, LocaleResolver $localeResolver): JsonResponse
    {
        $member = $request->user();

        $request->validate([
            'email_notifications' => ['required', 'boolean'],
            'sms_alerts' => ['required', 'boolean'],
            'marketing_updates' => ['required', 'boolean'],
            'preferred_language' => ['nullable', 'string', 'max:10'],
        ]);

        $preferences = EmailConsent::mergePreferences(
            existing: is_array($member->notification_preferences) ? $member->notification_preferences : [],
            transactional: $request->boolean('email_notifications'),
            marketing: $request->boolean('marketing_updates'),
            source: 'member_portal_profile',
        );
        // The switch used to be saved and then read by nothing, so members
        // who turned it off kept getting the emails. The notifications that
        // honour it check this marker (EmailConsent::memberTurnedOffOptionalEmails).
        $preferences[EmailConsent::MEMBER_EMAIL_OPT_OUT] = !$request->boolean('email_notifications');

        $updates = [
            'notification_preferences' => $preferences,
        ];

        if ($request->boolean('sms_alerts')) {
            $updates['sms_consent_given_at'] = $member->sms_consent_given_at ?? now();
            $updates['sms_opted_out_at'] = null;
        } else {
            $updates['sms_opted_out_at'] = $member->sms_opted_out_at ?? now();
        }

        $locale = null;
        if ($request->filled('preferred_language')) {
            $locale = $localeResolver->normalizeToSupported((string) $request->input('preferred_language'));
            if ($locale === null) {
                return response()->json([
                    'message' => __('validation.in', ['attribute' => 'language']),
                ], 422);
            }

            $updates['preferred_language'] = $locale;
        }

        $member->update($updates);

        // Apply the language right away, the same way the locale switcher does,
        // so the next page load renders in the chosen language.
        if ($locale !== null) {
            App::setLocale($locale);
            if ($request->hasSession()) {
                $request->session()->put($localeResolver->sessionKey(), $locale);
            }
            Cookie::queue(cookie()->forever($localeResolver->cookieKey(), $locale));
        }

        return response()->json([
            'message' => __('member_portal.profile.preferences_saved'),
            'payload' => $this->payload->build($member->fresh()),
        ]);
    }

    public function updatePhoto(Request $request): JsonResponse
    {
        $member = $request->user();

        // The page shows these under the photo button. Laravel's own wording
        // ("must not be greater than 2048 kilobytes") means nothing to a
        // member holding a normal phone photo. A file bigger than the server
        // takes arrives as a failed upload, so that gets the same message.
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'photo.max' => __('member_portal.profile.photo_too_large'),
            'photo.uploaded' => __('member_portal.profile.photo_too_large'),
            'photo.image' => __('member_portal.profile.photo_wrong_type'),
            'photo.mimes' => __('member_portal.profile.photo_wrong_type'),
        ]);

        $previousPath = $member->avatar_path;
        $path = $request->file('photo')->store('avatars', 'public');
        $member->update(['avatar_path' => $path]);

        // Pictures are public to anyone with the link, so the one the member
        // just replaced must not stay online.
        if (is_string($previousPath) && $previousPath !== $path) {
            PublicAvatarFile::deleteUnlessShared($previousPath, $member->getConnectionName());
        }

        return response()->json([
            'message' => __('member_portal.profile.photo_saved'),
            'payload' => $this->payload->build($member->fresh()),
        ]);
    }

    /**
     * Members are already signed in (with a temporary password when the
     * change is forced), so only the new password is asked for.
     */
    public function updatePassword(Request $request, RemoteGymOwnerPasswordSyncService $passwordSync): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $member = $request->user();
        $previousPasswordHash = (string) ($member->getAttributes()['password'] ?? '');
        $previousMustChange = (bool) ($member->must_change_password ?? false);

        $member->update([
            'password' => Hash::make($validated['password']),
            'must_change_password' => false,
        ]);

        // Members never sync to remote nodes (the service skips non-owners),
        // but keep the same guard the other password flows use.
        $syncResult = $passwordSync->syncFromAdminNode($member->fresh(), (string) $validated['password']);
        if (!($syncResult['success'] ?? false)) {
            if ($previousPasswordHash !== '') {
                $member->forceFill([
                    'password' => $previousPasswordHash,
                    'must_change_password' => $previousMustChange,
                ])->save();
            }

            return response()->json([
                'message' => __('member_portal.profile.password_sync_failed'),
            ], 422);
        }

        // Whoever knew the old password is signed out, remembered devices too.
        app(\App\Services\ClusterSessionLogoutService::class)->signOutOtherDevices($request, $member);

        return response()->json([
            'message' => __('member_portal.password.updated_successfully'),
        ]);
    }
}
