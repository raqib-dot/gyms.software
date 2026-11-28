<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Marketing\FooterNavigation;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MarketingMegaMenuTest extends TestCase
{
    #[Test]
    public function desktop_and_mobile_menus_share_all_localized_footer_destinations(): void
    {
        foreach (['en', 'fr'] as $locale) {
            app()->setLocale($locale);
            $xpath = $this->navigation();
            $footer = collect(FooterNavigation::groups($locale))->keyBy('title');

            foreach (['solutions' => ['Solutions'], 'platform' => ['Features'], 'resources' => ['Resources', 'Company']] as $key => $titles) {
                $expected = collect($titles)->flatMap(fn ($title) => $footer[$title]['links'])->all();
                foreach (['data-mk-desktop-menu', 'data-mk-mobile-menu'] as $attribute) {
                    $menus = $xpath->query('//details[@'.$attribute.'="'.$key.'"]');
                    $this->assertCount(1, $menus);
                    $links = $xpath->query('.//a[@data-mk-page-link]', $menus->item(0));
                    $actual = [];
                    foreach ($links as $link) {
                        $actual[] = ['label' => $link->getAttribute('data-mk-page-link'), 'href' => $link->getAttribute('href')];
                    }
                    $this->assertSame($expected, $actual);
                }
            }

            $ids = [];
            foreach ($xpath->query('//*[@id]') as $element) {
                $ids[] = $element->getAttribute('id');
            }
            $this->assertSame($ids, array_values(array_unique($ids)), 'Menu controls need unique ids.');
        }
    }

    #[Test]
    public function menu_demo_buttons_respect_closed_registration(): void
    {
        app()->instance(SignupAvailabilityService::class, new class extends SignupAvailabilityService {
            public function isOpen(): bool { return false; }
            public function closedMessage(): string { return 'Registration returns soon'; }
        });
        $xpath = $this->navigation();
        $this->assertCount(3, $xpath->query('//details[@data-mk-desktop-menu]'));
        $this->assertCount(0, $xpath->query('//a[@href="'.route('register').'"]'));
    }

    private function navigation(): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.view('marketing.partials.navigation')->render(), LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
