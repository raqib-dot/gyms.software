<?php

namespace App\Services;

use App\Models\Gym;
use App\Support\MemberPortal\MemberPortalUrl;
use Illuminate\Support\Facades\Storage;

class EmailBranding
{
    public function forView(array $data): array
    {
        // Blade also supplies its view factory and framework internals. Only
        // application data can identify the sender of this particular email.
        $context = array_intersect_key($data, array_flip([
            '__laravel_notification', '__laravel_mailable',
            GymMailSenderResolver::FORCE_PLATFORM_DATA_KEY,
            'gym', 'ticket', 'payment', 'membership', 'booking', 'invitation',
            'notifiable', 'member', 'owner', 'gym_id',
        ]));

        return $this->forGym(app(GymMailSenderResolver::class)->gymForBranding($context));
    }

    public function forGym(?Gym $gym): array
    {
        if ($gym === null) {
            $home = rtrim((string) config('app.url', 'https://gyms.software'), '/');

            return [
                'platform' => true,
                'name' => (string) config('app.name', 'Gyms Software'),
                'homeUrl' => $home,
                'logoUrl' => $home.'/images/logo-white.png',
                'logoPath' => is_file(public_path('images/logo-white.png')) ? public_path('images/logo-white.png') : null,
                'logoOnWhite' => false,
            ];
        }

        $lightLogo = trim((string) $gym->logo_light_path) !== '';
        $storedPath = ltrim((string) ($lightLogo ? $gym->logo_light_path : $gym->logo_path), '/');
        $logoPath = null;
        // Gym assets live on the local disk. Keep the same path/tenant guards as
        // InlineEmailImageService; a missing local asset can use its public URL.
        if ($storedPath !== '' && ! str_contains($storedPath, '..')
            && ! str_contains($storedPath, '\\')
            && (! preg_match('#^gyms/(\d+)/#', $storedPath, $matches) || (int) $matches[1] === (int) $gym->id)
            && Storage::disk('local')->exists($storedPath)) {
            $logoPath = Storage::disk('local')->path($storedPath);
        }

        return [
            'platform' => false,
            'name' => trim((string) $gym->name) ?: 'Your gym',
            'homeUrl' => MemberPortalUrl::path($gym, '/'),
            'logoUrl' => $gym->public_light_logo_url,
            'logoPath' => $logoPath,
            'logoOnWhite' => ! $lightLogo,
        ];
    }
}
