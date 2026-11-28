<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Services\ReachEmailPersonalization;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReachEmailPersonalizationGymLogoTest extends TestCase
{
    #[Test]
    public function it_prefers_the_public_gym_logo_url_for_email_tokens(): void
    {
        $gym = new Gym([
            'name' => 'i4i Gym',
            'slug' => 'i4i-gym',
            'logo_path' => 'gyms/123/logo.png',
        ]);
        $gym->updated_at = now();

        $tokens = ReachEmailPersonalization::tokensForAutomation($gym, null, null);

        $this->assertSame($gym->public_logo_url, $tokens['gym_logo_url']);
    }

    #[Test]
    public function it_falls_back_to_the_platform_logo_when_the_gym_has_no_uploaded_logo(): void
    {
        config(['app.url' => 'https://app.example.test']);

        $gym = new Gym([
            'name' => 'i4i Gym',
            'slug' => 'i4i-gym',
            'logo_path' => null,
        ]);

        $tokens = ReachEmailPersonalization::tokensForAutomation($gym, null, null);

        $this->assertSame('https://app.example.test/images/logo-black.png', $tokens['gym_logo_url']);
    }
}
