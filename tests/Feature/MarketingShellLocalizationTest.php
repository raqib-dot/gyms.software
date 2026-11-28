<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class MarketingShellLocalizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag);
        app()->instance(SignupAvailabilityService::class, new class extends SignupAvailabilityService
        {
            public function isOpen(): bool
            {
                return true;
            }

            public function closedMessage(): string
            {
                return 'Registration will reopen soon';
            }
        });
        app()->setLocale('fr');
    }

    public function test_navigation_translates_visible_copy_without_changing_menu_identity(): void
    {
        $this->translations([
            'Primary navigation' => 'Navigation principale',
            'HOME' => 'ACCUEIL',
            'Gym' => 'Salle de sport',
            'Memberships, access and Direct Debits' => 'Abonnements et accès',
            'Open menu' => 'Ouvrir le menu',
            'Language' => 'Langue',
            'Dark' => 'Sombre',
        ]);
        $xpath = $this->xpath(view('marketing.partials.navigation')->render());

        $this->assertCount(1, $xpath->query('//nav[@aria-label="Navigation principale"]'));
        $this->assertCount(1, $xpath->query('//button[@data-mk-nav-toggle and @aria-label="Ouvrir le menu"]'));
        $this->assertCount(2, $xpath->query('//select[@data-language-navigation and @aria-label="Langue"]'));
        $this->assertCount(2, $xpath->query('//button[@data-theme-choice="dark" and text()="Sombre"]'));
        $gymLinks = $xpath->query('//a[@data-mk-page-link="Gym"]');
        $this->assertCount(2, $gymLinks);
        foreach ($gymLinks as $link) {
            $this->assertStringContainsString('Salle de sport', $link->textContent);
            $this->assertStringEndsWith('/fr/solutions/gyms', $link->getAttribute('href'));
        }
        $this->assertStringContainsString('Abonnements et accès', $gymLinks->item(0)->textContent);
    }

    public function test_footer_translates_labels_and_accessibility_text(): void
    {
        $this->translations([
            'Home' => 'Accueil',
            'Features' => 'Fonctionnalités',
            'Multi Location' => 'Plusieurs sites',
            'All-in-one gym management software.' => 'Gérez votre salle au même endroit.',
            'All rights reserved.' => 'Tous droits réservés.',
        ]);
        $html = view('marketing.partials.footer')->render();
        $xpath = $this->xpath($html);

        $this->assertCount(1, $xpath->query('//a[@title="Accueil" and @aria-label="Accueil"]'));
        $this->assertCount(1, $xpath->query('//h4[text()="Fonctionnalités"]'));
        $this->assertStringContainsString('Plusieurs sites', $html);
        $this->assertStringContainsString('Gérez votre salle au même endroit.', $html);
        $this->assertStringContainsString('Tous droits réservés.', $html);
        $this->assertStringContainsString('/fr/features/multi-location', $html);
    }

    public function test_solutions_overview_localizes_payload_metadata_and_fallback_with_stable_ids(): void
    {
        $this->translations([
            'Gym' => 'Salle de sport',
            'Members training with battle ropes in a modern gym' => 'Membres dans une salle moderne',
            'Solutions for Every Fitness Business | Gyms Software' => 'Solutions pour votre salle | Gyms Software',
            'Software solutions for every fitness business' => 'Des logiciels pour votre activité',
            'Independent gyms' => 'Salles indépendantes',
            'Explore solutions' => 'Découvrir les solutions',
        ]);
        $html = view('marketing.solutions')->render();
        $xpath = $this->xpath($html);
        $payload = json_decode($xpath->query('//script[@id="marketing-solutions-props"]')->item(0)->textContent, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('gym', $payload['solutions'][0]['id']);
        $this->assertSame('Salle de sport', $payload['solutions'][0]['title']);
        $this->assertSame('Membres dans une salle moderne', $payload['solutions'][0]['imageAlt']);
        $this->assertStringEndsWith('/fr/solutions/gyms', $payload['solutions'][0]['url']);
        $this->assertStringContainsString('Solutions pour votre salle | Gyms Software', $html);
        $this->assertStringContainsString('Des logiciels pour votre activité', $html);
        $this->assertCount(1, $xpath->query('//article[@id="solution-independent-gyms"]//h3[text()="Salles indépendantes"]'));
        $this->assertStringContainsString('Découvrir les solutions', $html);
    }

    private function translations(array $text): void
    {
        app('translator')->addLines(['marketing-shell.text' => $text], 'fr');
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
