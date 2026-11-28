<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PricingPageLocalizationTest extends TestCase
{
    #[Test]
    public function every_pricing_text_node_is_translated_apart_from_tier_names_and_amounts(): void
    {
        $catalog = require lang_path('en/pricing-page.php');
        $lines = [];
        foreach (\Illuminate\Support\Arr::dot($catalog) as $key => $value) {
            $lines['pricing-page.'.$key] = 'LOCALIZED_'.str_replace('.', '_', $key);
        }
        app('translator')->addLines($lines, 'de');
        app()->setLocale('de');

        $html = view('plans', ['publicMarketingPackages' => collect()])->render();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($document);
        $fixedLabels = [
            'Basic', 'Scale', 'Pro',
            // The currency switcher lists every supported platform currency.
            'GBP', 'EUR', 'USD', 'CAD', 'AED', 'AUD', 'NZD', 'SGD', 'HKD', 'INR',
            '£', '€', '$', 'CA$', 'A$', 'NZ$', 'S$', 'HK$', '₹',
        ];

        foreach ($xpath->query('//main//text()[normalize-space()]') as $node) {
            $text = trim($node->textContent);
            if (str_starts_with($text, 'LOCALIZED_') || in_array($text, $fixedLabels, true)) {
                continue;
            }
            $this->assertMatchesRegularExpression('/^[\d\s.,$£€✓—]+$/u', $text, 'Untranslated pricing copy: '.$text);
        }
        foreach ($xpath->query('//main//*[@aria-label]/@aria-label') as $label) {
            $this->assertStringStartsWith('LOCALIZED_', $label->nodeValue);
        }
    }

    #[Test]
    public function pricing_renders_localized_copy_metadata_and_billing_labels(): void
    {
        app('translator')->addLines([
            'pricing-page.hero_heading' => 'PLAN WÄHLEN',
            'pricing-page.hero_description' => 'ALLE FUNKTIONEN',
            'pricing-page.meta.title' => 'PREISE AB :price',
            'pricing-page.meta.description' => 'PREISVERGLEICH :price',
            'pricing-page.meta.schema_description' => 'SOFTWARE PREISE',
            'pricing-page.plans.basic.summary' => 'BASIS PAKET',
            'pricing-page.features.members' => 'MITGLIEDER LIMIT',
            'pricing-page.billing.monthly' => 'MONATLICH ZAHLEN',
            'pricing-page.billing.annual' => 'JÄHRLICH',
            'pricing-page.billing.monthly_cadence' => '/MONAT',
            'pricing-page.billing.annual_cadence' => '/MONAT (JÄHRLICH)',
            'pricing-page.billing.save' => ':percent% SPAREN',
            'pricing-page.addons.monthly_label' => 'ZUSATZ :price/MONAT',
            'pricing-page.faq.trial_question' => 'WARUM :price?',
            'pricing-page.included' => 'ENTHALTEN',
            'pricing-page.not_included' => 'NICHT ENTHALTEN',
            'pricing-page.trial.description' => 'TEST FÜR :price',
        ], 'de');
        app()->setLocale('de');

        $html = view('plans', ['publicMarketingPackages' => collect()])->render();

        foreach ([
            'PLAN WÄHLEN', 'ALLE FUNKTIONEN', 'PREISE AB $68', 'PREISVERGLEICH $68',
            'SOFTWARE PREISE', 'BASIS PAKET', 'MITGLIEDER LIMIT', 'MONATLICH ZAHLEN',
            'JÄHRLICH', '16% SPAREN', 'ZUSATZ $99/MONAT', 'WARUM $13.99?',
            'aria-label="ENTHALTEN"', 'aria-label="NICHT ENTHALTEN"', 'TEST FÜR $13.99',
        ] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }

        $this->assertStringContainsString('data-monthly="68" data-annual="56.67"', $html);
        $this->assertStringContainsString('data-billing-cadence', $html);
        $this->assertStringNotContainsString("includes('talk to sales')", $html);
        $this->assertStringNotContainsString("? '/mo (billed yearly)' : '/month'", $html);
    }

    #[Test]
    public function catalogue_limits_and_standard_descriptions_use_translations_without_changing_custom_copy(): void
    {
        app('translator')->addLines([
            'pricing-page.plans.basic.catalogue_summary' => 'STANDARD BESCHREIBUNG',
            'pricing-page.bullets.members' => ':count MITGLIEDER',
            'pricing-page.bullets.emails' => ':count E-MAILS',
            'pricing-page.bullets.kiosk' => ':count TERMINAL',
            'pricing-page.bullets.kiosks' => ':count TERMINALS',
            'pricing-page.unlimited' => 'UNBEGRENZT',
            'pricing-page.talk_to_sales' => 'VERTRIEB KONTAKTIEREN',
        ], 'de');
        app()->setLocale('de');

        $basic = $this->package('basic', 'Essential tools for small gyms.', 100, 1);
        $custom = $this->package('custom', 'Individuell konfiguriert', 0, 2);
        $html = view('plans', ['publicMarketingPackages' => collect([$basic, $custom])])->render();

        foreach (['STANDARD BESCHREIBUNG', 'Individuell konfiguriert', '123 MITGLIEDER', 'UNBEGRENZT E-MAILS', '1 TERMINAL', '2 TERMINALS', 'VERTRIEB KONTAKTIEREN'] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }
        $this->assertSame(1, substr_count($html, ' data-billing-cadence'));
        $this->assertStringContainsString('data-monthly="100" data-annual="80"', $html);
    }

    private function package(string $code, string $description, int $price, int $kiosks): GymPackage
    {
        $package = new GymPackage;
        $package->forceFill([
            'id' => $code === 'basic' ? 801 : 802,
            'code' => $code,
            'name' => ucfirst($code),
            'description' => $description,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => $price,
            'annual_price' => $price * 12 * 0.8,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true, 'kiosk_signin_register_enabled' => true],
            'limits' => ['max_members' => 123, 'monthly_email_limit' => null, 'kiosk_licenses' => $kiosks],
        ]);

        return $package;
    }
}
