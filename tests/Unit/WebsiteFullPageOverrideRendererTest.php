<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Support\CspNonce;
use App\Support\Website\WebsiteFullPageOverrideRenderer;
use Tests\TestCase;

class WebsiteFullPageOverrideRendererTest extends TestCase
{
    public function test_saved_template_stylesheets_follow_the_current_asset_build(): void
    {
        $gym = new Gym(['settings' => ['website' => ['page_overrides' => ['home' => [
            'enabled' => true,
            'html' => '<!DOCTYPE html><html><head><link rel="preload" as="style" href="https://old-gym.example/build/assets/app-old123.css"><link rel="stylesheet" href="https://old-gym.example/build/assets/app-old123.css"><link rel="stylesheet" href="https://fonts.example/custom.css"><link rel="modulepreload" href="/build/assets/app-old123.js"></head><body><h1>My gym</h1></body></html>',
        ]]]]]);

        $html = app(WebsiteFullPageOverrideRenderer::class)->responseFor($gym, 'home')->getContent();
        $this->assertStringNotContainsString('app-old123', $html);
        $this->assertStringContainsString(e(app(\Illuminate\Foundation\Vite::class)->asset('resources/css/app.css')), $html);
        $this->assertStringContainsString('https://fonts.example/custom.css', $html);
    }

    public function test_saved_pages_receive_fresh_trusted_runtime_after_owner_scripts_are_removed(): void
    {
        $gym = new Gym(['settings' => ['website' => ['template_key' => 'strength', 'page_overrides' => ['home' => [
            'enabled' => true,
            'html' => '<!DOCTYPE html><html><head><title>Edited gym</title></head><body><h1 data-strength-reveal>Owner headline</h1><button data-strength-menu-toggle>Menu</button><script nonce="stale">ownerAttack()</script></body></html>',
        ]]]]]);

        $renderer = app(WebsiteFullPageOverrideRenderer::class);
        $first = $renderer->responseFor($gym, 'home')->getContent();
        $this->assertStringNotContainsString('ownerAttack', $first);
        $this->assertStringNotContainsString('nonce="stale"', $first);
        $this->assertStringContainsString('data-website-template-runtime', $first);
        $this->assertStringContainsString("item.classList.add('is-visible')", $first);
        $this->assertStringContainsString("toggle.addEventListener('click'", $first);
        $this->assertStringContainsString('nonce="'.app(CspNonce::class)->value().'"', $first);
        $this->assertLessThan(strpos($first, '</body>'), strpos($first, 'data-website-template-runtime'));

        $gym->settings = ['website' => ['page_overrides' => ['home' => ['enabled' => true, 'html' => $first]]]];
        app(CspNonce::class)->renew();
        $second = $renderer->responseFor($gym, 'home')->getContent();
        $this->assertSame(1, substr_count($second, 'data-website-template-runtime'));
        $this->assertStringContainsString('Owner headline', $second);
        $this->assertStringContainsString('nonce="'.app(CspNonce::class)->value().'"', $second);
    }
}
