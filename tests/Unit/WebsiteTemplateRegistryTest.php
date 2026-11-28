<?php

namespace Tests\Unit;

use App\Support\Website\WebsiteTemplateRegistry;
use Tests\TestCase;

class WebsiteTemplateRegistryTest extends TestCase
{
    public function test_registry_exposes_all_six_templates(): void
    {
        $templates = app(WebsiteTemplateRegistry::class)->all();

        $this->assertCount(6, $templates);
        $this->assertSame([
            'strength',
            'boutique',
            'yoga',
            'functional',
            'combat',
            'wellness',
        ], array_values(array_map(fn (array $template) => $template['key'], $templates)));

        $this->assertSame('Strength & Conditioning', $templates[0]['name']);
        $this->assertSame('#d6ff3f', $templates[0]['palette']['primary']);
        $this->assertSame('#ffffff', $templates[0]['palette']['secondary']);
        $this->assertSame('#000000', $templates[0]['palette']['surface']);
        $this->assertSame('#ffffff', $templates[0]['palette']['ink']);
        $this->assertSame(
            'Serious Training. Real Results.',
            $templates[0]['headline']
        );
        $this->assertSame([
            'Results-driven training',
            'Day pass access',
            'Coach-led consistency',
        ], $templates[0]['highlights']);
        $this->assertSame(
            'Start With Day Pass',
            data_get($templates[0], 'copy_defaults.memberships.hero.cta_label')
        );
        $this->assertSame(
            'Most popular highlight',
            data_get($templates[0], 'copy_defaults.memberships.hero.chips.2')
        );

        foreach ($templates as $template) {
            $this->assertArrayHasKey('preview_image_path', $template);
            $this->assertIsString($template['preview_image_path']);
            $this->assertStringStartsWith('/images/website-templates/', $template['preview_image_path']);
            $this->assertStringNotContainsString('pexels.com', $template['preview_image_path']);
            $this->assertStringNotContainsString('http://', $template['preview_image_path']);
            $this->assertStringNotContainsString('https://', $template['preview_image_path']);
            $this->assertFileExists(public_path(ltrim($template['preview_image_path'], '/')));

            $this->assertArrayHasKey('supported_pages', $template);
            $this->assertIsArray($template['supported_pages']);
            $this->assertContains('home', $template['supported_pages']);
        }
    }
}
