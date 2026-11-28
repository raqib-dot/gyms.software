<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PlansPagePresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The 2026_09_16 reprice migration seeds the basic/scale/pro catalogue
        // rows at migrate time; these tests create their own package rows with
        // those codes.
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();
    }

    #[Test]
    public function public_pricing_route_is_available_and_legacy_plans_redirects(): void
    {
        $this->seedAdminNode();

        $this->get('/pricing')->assertRedirect('/en/pricing');

        $response = $this->get('/en/pricing');

        $response->assertOk();
        $response->assertSeeText('Pick the plan that fits the gym you run today.');
        $response->assertSeeText('Scale');
        $response->assertSee('data-monthly="337"', false);
        $response->assertSeeText('Most popular');

        $this->get('/plans')->assertRedirect('/en/pricing');
    }

    #[Test]
    public function pricing_page_renders_the_current_sections_and_plan_cards(): void
    {
        $html = view('plans', [
            'publicMarketingPackages' => collect(),
        ])->render();

        foreach (['Basic', 'Scale', 'Pro'] as $plan) {
            $this->assertStringContainsString('pr-tier-name">'.$plan.'</div>', $html);
        }

        // The retired tiers no longer appear as plan cards.
        foreach (['Starter', 'Growth', 'Business'] as $retired) {
            $this->assertStringNotContainsString('pr-tier-name">'.$retired.'</div>', $html);
        }

        foreach (['68', '337', '567'] as $price) {
            $this->assertStringContainsString('data-monthly="'.$price.'"', $html);
        }

        foreach ([
            'Pick the plan that fits the gym you run today.',
            'Pay Monthly',
            'Annual',
            // Yearly billing is exactly ten monthly payments (680/3370/5670),
            // a 16.67% saving, rounded down so the badge never promises more
            // than the plan saves. The homepage shows the same figure.
            'Save 16%',
            'No long-term contracts',
            'Plan comparison',
            'Questions before',
            'you sign up.',
            '14-day trial',
            'Pick a plan.',
            'Run it on real members for 14 days.',
        ] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }

        // The hero must not promise what the comparison table says a plan lacks:
        // Basic has no classes and no tier includes SMS or automations.
        $this->assertStringContainsString('Higher tiers add classes, more kiosks and fingerprint access.', $html);
        $this->assertStringNotContainsString('SMS marketing, automations', $html);

        foreach (['Members', 'Email Sends / Month', 'Kiosks Included', 'POS', 'API Access'] as $feature) {
            $this->assertStringContainsString($feature, $html);
        }

        $this->assertStringContainsString('data-feature-row="max-active-members"', $html);
        $this->assertStringContainsString('data-feature-row="api-access"', $html);
        $this->assertStringNotContainsString('Add More Power When You Need It', $html);
        $this->assertStringNotContainsString('Add to Any Plan', $html);
    }

    #[Test]
    public function pricing_page_renders_the_requested_member_email_website_and_kiosk_limits(): void
    {
        $html = view('plans', [
            'publicMarketingPackages' => collect(),
        ])->render();

        $membersRow = $this->featureRow($html, 'data-feature-row="max-active-members"');
        foreach (['100', '1,500', '10,000'] as $value) {
            $this->assertStringContainsString($value, $membersRow);
        }

        $emailRow = $this->featureRow($html, 'data-feature-row="email-sends"');
        foreach (['500', '5,500', '30,000'] as $value) {
            $this->assertStringContainsString($value, $emailRow);
        }
        $this->assertStringNotContainsString('Transactional Only', $emailRow);
        $this->assertStringNotContainsString('No Marketing Reach Add-on', $emailRow);

        foreach (['website-builder', 'byod', 'pre-built-templates'] as $rowId) {
            $row = $this->featureRow($html, 'data-feature-row="'.$rowId.'"');
            $this->assertSame(2, substr_count($row, 'aria-label="Included"'));
        }

        $kiosksRow = $this->featureRow($html, 'data-feature-row="kiosks-included"');
        $this->assertMatchesRegularExpression('/<td>\s*1\s*<\/td>/', $kiosksRow);
        $this->assertMatchesRegularExpression('/<td>\s*8\s*<\/td>/', $kiosksRow);
        $this->assertMatchesRegularExpression('/<td>\s*20\s*<\/td>/', $kiosksRow);
        $this->assertStringNotContainsString('Sign In', $kiosksRow);

        $availableKiosksRow = $this->featureRow($html, 'data-feature-row="available-kiosks"');
        foreach (['Sign-in &amp; Registration Terminal', 'Sign-out Terminal', 'Registration Terminal', 'Classes Terminal', 'POS Terminal'] as $terminal) {
            $this->assertStringContainsString($terminal, $availableKiosksRow);
        }

        $this->assertStringNotContainsString('data-feature-row="additional-kiosks"', $html);
        $this->assertStringNotContainsString('$29/month/kiosk', $html);
    }

    #[Test]
    public function pricing_page_renders_classes_trainers_and_reports_limits(): void
    {
        $html = view('plans', [
            'publicMarketingPackages' => collect(),
        ])->render();

        $classesRow = $this->featureRow($html, 'data-feature-row="classes"');
        $this->assertMatchesRegularExpression('/<td>\s*30\s*<\/td>/', $classesRow);
        $this->assertMatchesRegularExpression('/<td>\s*250\s*<\/td>/', $classesRow);
        $this->assertStringContainsString('Unlimited', $classesRow);

        $trainersRow = $this->featureRow($html, 'data-feature-row="trainers"');
        $this->assertMatchesRegularExpression('/<td>\s*3\s*<\/td>/', $trainersRow);
        $this->assertMatchesRegularExpression('/<td>\s*25\s*<\/td>/', $trainersRow);
        $this->assertStringContainsString('Unlimited', $trainersRow);

        $staffAccountsRow = $this->featureRow($html, 'data-feature-row="staff-accounts"');
        $this->assertMatchesRegularExpression('/<td>\s*3\s*<\/td>/', $staffAccountsRow);
        $this->assertMatchesRegularExpression('/<td>\s*25\s*<\/td>/', $staffAccountsRow);
        $this->assertStringContainsString('Unlimited', $staffAccountsRow);

        $reportsRow = $this->featureRow($html, 'data-feature-row="reports"');
        $this->assertSame(3, substr_count($reportsRow, 'aria-label="Included"'));
    }

    #[Test]
    public function pricing_page_renders_pos_access_control_and_api_rules(): void
    {
        $html = view('plans', [
            'publicMarketingPackages' => collect(),
        ])->render();

        $posRow = $this->featureRow($html, 'data-feature-row="pos"');
        $this->assertSame(1, substr_count($posRow, '>Add-on - $99/month<'));
        $this->assertSame(2, substr_count($posRow, 'aria-label="Included"'));

        $this->assertStringNotContainsString('data-feature-row="smart-call-system"', $html);
        $this->assertStringNotContainsString('Smart Call System', $html);
        $this->assertStringNotContainsString('Add-on - $79/mo + usage', $html);

        $pinRow = $this->featureRow($html, 'data-feature-row="pin-access"');
        $this->assertSame(3, substr_count($pinRow, 'aria-label="Included"'));

        $qrRow = $this->featureRow($html, 'data-feature-row="qr-access"');
        $this->assertSame(1, substr_count($qrRow, '>Add-on - $22/month<'));
        $this->assertSame(1, substr_count($qrRow, 'data-annual="Add-on - $22/year"'));
        $this->assertSame(2, substr_count($qrRow, 'aria-label="Included"'));

        $fingerprintRow = $this->featureRow($html, 'data-feature-row="fingerprint-access"');
        $this->assertSame(1, substr_count($fingerprintRow, '>Add-on - $22/month<'));
        $this->assertSame(2, substr_count($fingerprintRow, 'aria-label="Included"'));

        $rfidRow = $this->featureRow($html, 'data-feature-row="rfid-access"');
        $this->assertSame(1, substr_count($rfidRow, '>Add-on - $22/month<'));
        $this->assertSame(2, substr_count($rfidRow, 'aria-label="Included"'));

        $apiRow = $this->featureRow($html, 'data-feature-row="api-access"');
        // API access ships with Pro; Scale is offered it as an add-on.
        $this->assertSame(1, substr_count($apiRow, '>Available as an add-on<'));
        $this->assertSame(1, substr_count($apiRow, 'aria-label="Included"'));
        $this->assertSame(1, substr_count($apiRow, '<span class="pr-dash" aria-label="Not included">&mdash;</span>'));

        $this->assertStringNotContainsString('Advanced Access Methods', $html);
        $this->assertStringNotContainsString('QR + Fingerprint + RFID', $html);
    }

    #[Test]
    public function pricing_page_uses_configured_package_addon_prices(): void
    {
        // Add-on prices live in the package_addons catalogue table (the
        // legacy services.package_addons.* settings only apply where that
        // table does not exist).
        foreach ([
            'extra_kiosk' => 3100,
            'pos' => 10100,
            'qr_access' => 4100,
            'fingerprint_access' => 5100,
            'rfid_access' => 5200,
            'branded_app' => 15100,
        ] as $key => $unitAmountPence) {
            PackageAddon::query()->where('key', $key)->update(['unit_amount_pence' => $unitAmountPence]);
        }

        $html = view('plans', [
            'publicMarketingPackages' => collect(),
        ])->render();

        $this->assertStringNotContainsString('data-feature-row="additional-kiosks"', $html);
        $this->assertSame(1, substr_count($this->featureRow($html, 'data-feature-row="pos"'), '>Add-on - $101/month<'));
        $this->assertSame(1, substr_count($this->featureRow($html, 'data-feature-row="qr-access"'), '>Add-on - $41/month<'));
        $this->assertSame(1, substr_count($this->featureRow($html, 'data-feature-row="fingerprint-access"'), '>Add-on - $51/month<'));
        $this->assertSame(1, substr_count($this->featureRow($html, 'data-feature-row="rfid-access"'), '>Add-on - $52/month<'));
        $this->assertStringNotContainsString('data-feature-row="branded-mobile-app"', $html);
    }

    #[Test]
    public function fallback_plan_cards_keep_the_platform_currency_they_are_priced_in(): void
    {
        // The hardcoded list the page falls back to when the catalogue is
        // empty is quoted in the platform currency. A visitor resolved to GBP
        // must not see those amounts relabelled with a pound sign — nothing
        // converted them, and the add-on rows underneath are USD.
        $html = view('plans', [
            'publicMarketingPackages' => collect(),
            'pricingCurrency' => 'GBP',
        ])->render();

        $this->assertStringContainsString('<span class="pr-tier-price-currency">$</span>', $html);
        $this->assertStringNotContainsString('<span class="pr-tier-price-currency">£</span>', $html);
        $this->assertStringContainsString('data-monthly="68"', $html);
        // The from-price now lives in the page title and description.
        $this->assertStringContainsString('From $68/month', $html);
    }

    #[Test]
    public function annual_saving_badge_is_read_off_the_configured_annual_prices(): void
    {
        $twentyOff = new GymPackage;
        $twentyOff->forceFill([
            'id' => 401,
            'code' => 'basic',
            'name' => 'Fifth Off',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 100.00,
            'annual_price' => 960.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $tenOff = new GymPackage;
        $tenOff->forceFill([
            'id' => 402,
            'code' => 'growth',
            'name' => 'Tenth Off',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 200.00,
            'annual_price' => 2160.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $html = view('plans', [
            'publicMarketingPackages' => collect([$twentyOff, $tenOff]),
        ])->render();

        // The two plans save different amounts, so the badge cannot claim one
        // figure for both, and the cards quote the real per-month equivalent.
        $this->assertStringContainsString('Save up to 20%', $html);
        $this->assertStringContainsString('data-annual="80"', $html);
        $this->assertStringContainsString('data-annual="180"', $html);

        // A catalogue with no annual price offers no saving to advertise.
        $noAnnual = new GymPackage;
        $noAnnual->forceFill([
            'id' => 403,
            'code' => 'basic',
            'name' => 'Monthly Only',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 100.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $monthlyOnlyHtml = view('plans', [
            'publicMarketingPackages' => collect([$noAnnual]),
        ])->render();

        $this->assertStringNotContainsString('pr-save-pill', $monthlyOnlyHtml);
        $this->assertStringContainsString('data-annual="100"', $monthlyOnlyHtml);
    }

    #[Test]
    public function pricing_page_uses_mockup_navigation_and_gym_login_surface(): void
    {
        $html = view('plans', [
            'publicMarketingPackages' => collect(),
        ])->render();

        foreach (['Solutions', 'Platform', 'Pricing', 'Resources'] as $label) {
            // Top-level items render as mega-menu triggers (or links) — either
            // way the label closes the element.
            $this->assertStringContainsString('>'.$label.'<', $html);
        }
        $this->assertStringNotContainsString('class="mk-nav-link">About</a>', $html);

        $this->assertSame(2, substr_count($html, 'href="'.route('gym.login').'"'));
        $this->assertSame(0, substr_count($html, 'href="'.route('login').'"'));
        $this->assertStringContainsString('Start 14-Day Trial', $html);
        $this->assertStringNotContainsString('Book a Growth Demo', $html);
        $this->assertStringContainsString('data-theme="light"', $html);
        $this->assertStringContainsString('id="marketing-language-switcher"', $html);
        $this->assertStringContainsString('data-theme-choice="dark"', $html);
        $this->assertStringContainsString('data-theme-choice="light"', $html);
        $this->assertStringNotContainsString('marketing-pricing-language-switcher', $html);
    }

    #[Test]
    public function pricing_page_uses_backend_package_values_for_public_matrix(): void
    {
        $starter = new GymPackage;
        $starter->forceFill([
            'id' => 301,
            'code' => 'basic',
            'name' => 'Backend Basic',
            'description' => 'Basic tier from admin',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 61.00,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk_signin_register_enabled' => true,
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => false,
                'access_qr' => false,
                'fingerprint' => false,
                'kiosk_rfid' => false,
                'reports_enabled' => false,
                'reach_enabled' => false,
                'website_enabled' => false,
            ],
            'limits' => [
                'max_members' => 123,
                'monthly_email_limit' => 777,
                'max_classes' => 0,
                'max_trainers' => 0,
                'max_staff_seats' => 4,
                'kiosk_licenses' => 1,
            ],
        ]);

        $elite = new GymPackage;
        $elite->forceFill([
            'id' => 302,
            'code' => 'scale',
            'name' => 'Backend Scale',
            'description' => 'Scale tier from admin',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 333.00,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_pos_enabled' => true,
                'kiosk_qr_code' => true,
                'fingerprint' => true,
                'kiosk_rfid' => true,
                'reports_enabled' => true,
                'reach_enabled' => true,
                'website_enabled' => true,
            ],
            'limits' => [
                'max_members' => 888,
                'monthly_email_limit' => 4444,
                'max_classes' => 100,
                'max_trainers' => 10,
                'max_staff_seats' => 12,
                'kiosk_licenses' => 9,
                'kiosk_pos_licenses' => 1,
            ],
        ]);

        $html = view('plans', [
            'publicMarketingPackages' => collect([$starter, $elite]),
        ])->render();

        $this->assertStringContainsString('Backend Basic', $html);
        $this->assertStringContainsString('Backend Scale', $html);
        $this->assertStringContainsString('href="'.route('register', ['package' => $starter->id]).'"', $html);
        $this->assertStringContainsString('href="'.route('register', ['package' => $elite->id]).'"', $html);
        $this->assertStringContainsString('data-monthly="61"', $html);
        $this->assertStringContainsString('data-monthly="333"', $html);

        $memberCells = $this->featureCells($html, 'data-feature-row="max-active-members"');
        $this->assertStringContainsString('123', $memberCells[0]);
        $this->assertStringContainsString('888', $memberCells[1]);

        $emailCells = $this->featureCells($html, 'data-feature-row="email-sends"');
        $this->assertStringContainsString('777', $emailCells[0]);
        $this->assertStringContainsString('4,444', $emailCells[1]);

        $kioskCells = $this->featureCells($html, 'data-feature-row="kiosks-included"');
        $this->assertStringContainsString('1', $kioskCells[0]);
        $this->assertStringContainsString('9', $kioskCells[1]);

        $classCells = $this->featureCells($html, 'data-feature-row="classes"');
        $this->assertStringContainsString('aria-label="Not included"', $classCells[0]);
        $this->assertStringContainsString('100', $classCells[1]);

        $trainerCells = $this->featureCells($html, 'data-feature-row="trainers"');
        $this->assertStringContainsString('aria-label="Not included"', $trainerCells[0]);
        $this->assertStringContainsString('10', $trainerCells[1]);

        $staffCells = $this->featureCells($html, 'data-feature-row="staff-accounts"');
        $this->assertStringContainsString('4', $staffCells[0]);
        $this->assertStringContainsString('12', $staffCells[1]);

        $reportCells = $this->featureCells($html, 'data-feature-row="reports"');
        $this->assertStringContainsString('aria-label="Not included"', $reportCells[0]);
        $this->assertStringContainsString('aria-label="Included"', $reportCells[1]);

        $posCells = $this->featureCells($html, 'data-feature-row="pos"');
        $this->assertStringContainsString('>Add-on - $99/month<', $posCells[0]);
        $this->assertStringContainsString('aria-label="Included"', $posCells[1]);

        $qrCells = $this->featureCells($html, 'data-feature-row="qr-access"');
        $this->assertStringContainsString('>Add-on - $22/month<', $qrCells[0]);
        $this->assertStringContainsString('aria-label="Included"', $qrCells[1]);
        $this->assertStringContainsString('Most popular', $html);
    }

    private function seedAdminNode(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'plans-page-test-admin',
        ]);

        ServerNode::query()->create([
            'uuid' => 'plans-page-test-admin',
            'name' => 'Plans Page Test Admin',
            'url' => 'http://127.0.0.1',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => 100,
        ]);
    }

    private function featureRow(string $html, string $marker): string
    {
        $rowStart = strpos($html, $marker);
        $this->assertNotFalse($rowStart, "Feature row marker [{$marker}] was not rendered.");

        $rowStart = strrpos(substr($html, 0, $rowStart), '<tr');
        $this->assertNotFalse($rowStart, "Feature row start for [{$marker}] was not found.");

        $rowEnd = strpos($html, '</tr>', $rowStart);
        $this->assertNotFalse($rowEnd, "Feature row end for [{$marker}] was not found.");

        return substr($html, $rowStart, $rowEnd + strlen('</tr>') - $rowStart);
    }

    /**
     * @return list<string>
     */
    private function featureCells(string $html, string $marker): array
    {
        $row = $this->featureRow($html, $marker);
        preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row, $matches);

        $this->assertGreaterThanOrEqual(2, count($matches[1]), "Feature row [{$marker}] did not include backend plan cells.");

        return array_values($matches[1]);
    }
}
