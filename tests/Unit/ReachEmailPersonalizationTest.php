<?php

namespace Tests\Unit;

use App\Services\ReachEmailPersonalization;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ReachEmailPersonalizationTest extends TestCase
{
    #[Test]
    public function render_subject_prefers_the_rendered_subject_when_present(): void
    {
        $subject = ReachEmailPersonalization::renderSubject(
            subject: 'Welcome to {{gym_name}}',
            tokens: ['gym_name' => 'i4i Gym'],
            fallback: 'Fallback name',
            default: 'Default subject',
        );

        $this->assertSame('Welcome to i4i Gym', $subject);
    }

    #[Test]
    public function render_subject_falls_back_when_the_rendered_subject_is_blank(): void
    {
        $subject = ReachEmailPersonalization::renderSubject(
            subject: '{{member_full_name}}',
            tokens: [
                'member_full_name' => '',
                'gym_name' => 'i4i Gym',
            ],
            fallback: 'Welcome to {{gym_name}}',
            default: 'Default subject',
        );

        $this->assertSame('Welcome to i4i Gym', $subject);
    }

    #[Test]
    public function render_subject_uses_the_default_when_subject_and_fallback_are_blank(): void
    {
        $subject = ReachEmailPersonalization::renderSubject(
            subject: '   ',
            tokens: [],
            fallback: null,
            default: 'Gym notification',
        );

        $this->assertSame('Gym notification', $subject);
    }
}
