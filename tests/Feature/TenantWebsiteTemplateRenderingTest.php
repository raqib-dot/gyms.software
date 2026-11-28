<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TenantWebsiteTemplateRenderingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
        ]);
    }

    public function test_published_tenant_root_renders_selected_template_homepage(): void
    {
        $package = $this->createWebsitePackage();

        Gym::factory()->create([
            'subdomain' => 'ironshift',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Iron Shift Athletics',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $this->followingRedirects()
            ->get('http://ironshift.gyms.software/')
            ->assertOk()
            ->assertSee('data-public-shell="tenant-website"', false)
            ->assertSee('data-public-nav="tenant-website"', false)
            ->assertSee('data-public-footer="tenant-website"', false)
            ->assertSee('data-template-key="strength"', false)
            ->assertSee('data-strength-cinema="home"', false)
            ->assertSeeText('Iron Shift Athletics')
            ->assertSee('--brand-primary: #d6ff3f', false)
            ->assertSee('--brand-secondary: #ffffff', false)
            ->assertSee('--brand-accent: #d6ff3f', false)
            ->assertSee('aria-label="Powered by gyms.software"', false)
            ->assertDontSee('<strong>Powered by gyms.software</strong>', false)
            ->assertDontSeeText('Tenant website root');
    }

    public function test_strength_template_header_uses_mobile_safe_menu_layout(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'mobilemenu',
            'name' => 'I4I GYM',
        ]);

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly Access',
            'price' => 30,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $response = $this->followingRedirects()
            ->get('http://mobilemenu.gyms.software/')
            ->assertOk()
            ->assertSee('data-public-nav-menu="strength-simple-nav"', false)
            ->assertSeeText('Join Now')
            ->assertSeeText('Login')
            ->assertDontSeeText('Member Login')
            ->assertSee('data-strength-member-login="header"', false)
            ->assertSee('data-strength-member-login="footer"', false)
            ->assertSee('href="/gym/login"', false)
            ->assertSeeText('Home')
            ->assertSeeText('Facilities')
            ->assertSee('href="/en/facilities"', false)
            ->assertSee('data-strength-nav-link="desktop-facilities"', false)
            ->assertSee('data-strength-nav-link="mobile-facilities"', false)
            ->assertSeeText('Memberships')
            ->assertSeeText('Contact')
            ->assertSee('data-strength-premium-nav', false)
            ->assertSee('max-w-[84rem]', false)
            ->assertSee('min-[1180px]:grid-cols-[minmax(0,260px)_minmax(0,1fr)_auto]', false)
            ->assertSee('data-strength-desktop-nav', false)
            ->assertSee('gap-x-7', false)
            ->assertSee('min-[1180px]:flex', false)
            ->assertSee('min-[1180px]:hidden', false)
            ->assertSee('data-strength-cta-group', false)
            ->assertSee('data-strength-header-join', false)
            ->assertSee('data-strength-mobile-menu', false)
            ->assertSee('data-strength-mobile-panel', false)
            ->assertSee('fixed inset-0', false)
            ->assertSee('data-strength-member-login="mobile"', false)
            ->assertSee('data-strength-mobile-join', false)
            ->assertSee('data-strength-mobile-language', false)
            ->assertSee('data-strength-mobile-language class="border-t border-white/[0.08] pb-1 pt-5"', false)
            ->assertSee('data-strength-desktop-language', false)
            ->assertSee('id="tenant-language-switcher-desktop"', false)
            ->assertSee('id="tenant-language-switcher-mobile"', false)
            ->assertDontSee('data-strength-language-toolbar', false)
            ->assertDontSee('justify-end px-5 py-2', false)
            ->assertDontSee('fixed right-5 top-4 z-50', false)
            ->assertDontSee('href="/classes"', false)
            ->assertDontSee('px-5 py-4 pr-32', false);

        $content = $response->getContent();
        $initialsLogo = $this->strengthBrandLogoOpeningTag($content, 'initials');

        $document = new \DOMDocument;
        @$document->loadHTML($content);
        $xpath = new \DOMXPath($document);
        $this->assertSame(0, $xpath->query('//header//*[@id="strength-mobile-menu"]')->length,
            'The blurred header must not contain the fixed menu: it constrains the panel to the header height.');
        $this->assertSame(1, $xpath->query('//*[@id="strength-mobile-menu"][@role="dialog"][@aria-modal="true"]')->length);
        $this->assertStringNotContainsString("\xEF\xBB\xBF", $content,
            'A byte-order mark rendered before the header adds an empty line on mobile.');

        $this->assertStringNotContainsString('border', $initialsLogo);
        $this->assertStringNotContainsString('group-hover:border', $initialsLogo);
        $this->assertLessThan(strpos($content, 'data-strength-nav-link="desktop-facilities"'), strpos($content, 'data-strength-nav-link="desktop-home"'));
        $this->assertLessThan(strpos($content, 'data-strength-nav-link="desktop-memberships"'), strpos($content, 'data-strength-nav-link="desktop-facilities"'));
        $this->assertLessThan(strpos($content, 'data-strength-nav-link="desktop-contact"'), strpos($content, 'data-strength-nav-link="desktop-memberships"'));
    }

    public function test_strength_template_header_uses_uploaded_logo_with_configured_dimensions(): void
    {
        $package = $this->createWebsitePackage();

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'strengthlogo',
            'name' => 'Strength Logo Club',
            'settings' => [
                'website' => [
                    'template_key' => 'strength',
                    'logo' => [
                        'strength' => [
                            'width' => 96,
                            'height' => 52,
                        ],
                    ],
                ],
            ],
        ]);
        $gym->forceFill(['logo_path' => "gyms/{$gym->id}/logo.png"])->save();
        $gym = $gym->fresh();

        $response = $this->followingRedirects()
            ->get('http://strengthlogo.gyms.software/')
            ->assertOk()
            ->assertSee('data-strength-brand-logo="image"', false)
            ->assertSee('style="width: 96px;"', false)
            ->assertSee('style="max-height: 52px;"', false)
            ->assertSee('alt="Strength Logo Club logo"', false)
            ->assertSee($gym->public_logo_url, false)
            ->assertDontSee('data-strength-brand-logo="initials"', false);

        $nav = $this->tenantNavigationFragment($response->getContent());
        $logo = $this->strengthBrandLogoOpeningTag($response->getContent(), 'image');

        $this->assertStringNotContainsString('border', $logo);
        $this->assertStringNotContainsString('group-hover:border', $logo);
        $this->assertLessThan(strpos($nav, 'Strength Logo Club'), strpos($nav, 'data-strength-brand-logo="image"'));
        $this->assertStringContainsString('data-strength-brand-name', $nav);
    }

    public function test_strength_template_header_logo_keeps_its_own_height_up_to_the_maximum(): void
    {
        $package = $this->createWebsitePackage();

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'strengthbiglogo',
            'name' => 'Strength Big Logo Club',
            'settings' => [
                'website' => [
                    'template_key' => 'strength',
                    'logo' => [
                        'strength' => [
                            'width' => 165,
                            'height' => 150,
                        ],
                    ],
                ],
            ],
        ]);
        $gym->forceFill(['logo_path' => "gyms/{$gym->id}/logo.png"])->save();

        $response = $this->followingRedirects()
            ->get('http://strengthbiglogo.gyms.software/')
            ->assertOk();

        $logo = $this->strengthBrandLogoOpeningTag($response->getContent(), 'image');
        $this->assertStringContainsString('style="width: 165px;"', $logo);
        // No fixed height on the box: a logo shorter than the maximum keeps its own height.
        $this->assertStringNotContainsString('height:', $logo);

        $nav = $this->tenantNavigationFragment($response->getContent());
        $imageStart = strpos($nav, '<img', strpos($nav, 'data-strength-brand-logo="image"'));
        $image = substr($nav, $imageStart, strpos($nav, '>', $imageStart) - $imageStart);

        $this->assertStringContainsString('h-auto', $image);
        $this->assertStringContainsString('object-contain', $image);
        $this->assertStringContainsString('style="max-height: 150px;"', $image);

        // A logo that wide stands on its own; the name beside it would be cut to a few letters.
        $this->assertStringNotContainsString('data-strength-brand-name', $nav);
        $this->assertStringContainsString('alt="Strength Big Logo Club logo"', $nav);
    }

    public function test_strength_header_uses_the_light_logo_when_the_gym_has_one(): void
    {
        $package = $this->createWebsitePackage();

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'strengthlightlogo',
            'name' => 'Strength Light Logo Club',
            'settings' => ['website' => ['template_key' => 'strength']],
        ]);
        $gym->forceFill([
            'logo_path' => "gyms/{$gym->id}/club-dark.png",
            'logo_light_path' => "gyms/{$gym->id}/club-light.png",
        ])->save();
        $gym = $gym->fresh();

        $response = $this->followingRedirects()
            ->get('http://strengthlightlogo.gyms.software/')
            ->assertOk();

        $nav = $this->tenantNavigationFragment($response->getContent());

        // The header is black: the light logo goes there, never the dark one.
        $this->assertStringContainsString(e($gym->public_light_logo_url), $nav);
        $this->assertStringContainsString('/public-logo-light', $gym->public_light_logo_url);
        $this->assertStringNotContainsString(e($gym->public_logo_url), $nav);
    }

    public function test_tenant_homepage_nav_shows_dashboard_for_pre_onboarding_gym_owner(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'ownerpreview',
            'name' => 'Owner Preview Gym',
        ]);

        $owner = $this->createPreOnboardingGymOwner($gym);

        $response = $this->actingAs($owner)
            ->followingRedirects()
            ->get('http://ownerpreview.gyms.software/')
            ->assertOk()
            ->assertSee('data-public-nav="tenant-website"', false)
            ->assertSee('data-tenant-owner-dashboard-link="desktop"', false)
            ->assertSee('data-tenant-owner-dashboard-link="mobile-menu"', false)
            ->assertSee('href="/dashboard"', false)
            ->assertSeeText('Dashboard')
            ->assertDontSee('data-strength-member-login="header"', false)
            ->assertDontSee('data-strength-member-login="mobile"', false)
            ->assertDontSee('href="/gym/login"', false);

        $nav = $this->tenantNavigationFragment($response->getContent());

        $this->assertStringContainsString('bg-blue-600', $nav);
    }

    public function test_boutique_tenant_homepage_nav_shows_dashboard_for_pre_onboarding_gym_owner(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'ownerboutique',
            'name' => 'Owner Boutique Gym',
            'settings' => [
                'website' => [
                    'template_key' => 'boutique',
                ],
            ],
        ]);

        $owner = $this->createPreOnboardingGymOwner($gym);

        $response = $this->actingAs($owner)
            ->followingRedirects()
            ->get('http://ownerboutique.gyms.software/')
            ->assertOk()
            ->assertSee('data-public-nav="tenant-website"', false)
            ->assertSee('data-tenant-owner-dashboard-link="desktop"', false)
            ->assertSee('data-tenant-owner-dashboard-link="mobile"', false)
            ->assertSee('data-tenant-owner-dashboard-link="mobile-menu"', false)
            ->assertSee('href="/dashboard"', false)
            ->assertSeeText('Dashboard')
            ->assertDontSee('href="/gym/login"', false);

        $nav = $this->tenantNavigationFragment($response->getContent());

        $this->assertStringContainsString('bg-blue-600', $nav);
        $this->assertStringNotContainsString('data-boutique-login-link', $nav);
        $this->assertStringNotContainsString('data-boutique-mobile-login-shortcut', $nav);
        $this->assertStringNotContainsString('data-boutique-mobile-login-link', $nav);
    }

    public function test_boutique_template_uses_meta_store_inspired_default_design(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'metaboutique',
            'name' => 'Meta Boutique Studio',
            'email' => 'hello@metaboutique.test',
            'phone' => '01234 567890',
            'opening_hours' => [
                'monday' => ['open' => '06:00', 'close' => '22:00', 'closed' => false],
            ],
            'settings' => [
                'website' => [
                    'template_key' => 'boutique',
                ],
            ],
        ]);

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Studio Unlimited',
            'price' => 79,
            'is_visible' => true,
            'is_active' => true,
            'is_featured' => true,
            'badge_text' => 'Featured',
        ]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Sculpt Flow',
            'short_description' => 'Low-impact strength in a polished studio setting.',
            'is_visible' => true,
            'is_active' => true,
        ]);

        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->addDay()->setTime(7, 30),
            'ends_at' => now()->addDay()->setTime(8, 15),
            'status' => 'scheduled',
        ]);

        $this->followingRedirects()
            ->get('http://metaboutique.gyms.software/')
            ->assertOk()
            ->assertSee('data-boutique-meta-store="home"', false)
            ->assertSee('data-boutique-nav="storefront"', false)
            ->assertSee('data-boutique-nav-surface="flex-fitness-white"', false)
            ->assertSee('data-boutique-nav-link="home"', false)
            ->assertSee('data-boutique-nav-link="facilities"', false)
            ->assertSee('data-boutique-nav-link="memberships"', false)
            ->assertSee('data-boutique-nav-link="classes"', false)
            ->assertSee('data-boutique-nav-link="contact"', false)
            ->assertSee('href="/en/facilities"', false)
            ->assertDontSee('data-boutique-nav-link="coaching"', false)
            ->assertDontSee('data-boutique-nav-link="about"', false)
            ->assertSee('data-boutique-product-hero', false)
            ->assertSee('data-boutique-pill-cta', false)
            ->assertSeeText('Apply for Membership')
            ->assertSeeText('Book a Private Tour')
            ->assertDontSeeText('Join Now')
            ->assertSee('data-boutique-alternating-surface', false)
            ->assertSee('#0064E0', false)
            ->assertSeeText('Expert coaching.')
            ->assertSeeText('Real accountability.')
            ->assertSeeText('Results you can see.')
            ->assertSeeText('Limited Membership')
            ->assertSeeText('The Boutique Experience')
            ->assertSeeText('not just a gym.')
            ->assertSeeText('Your first 30 days')
            ->assertSeeText('A clear process.')
            ->assertSeeText('Opening Hours')
            ->assertDontSee('boutique-classes-preview', false)
            ->assertDontSeeText('Hotel club training')
            ->assertDontSeeText('Concierge-level touchpoints throughout');

        $homeContent = $this->followingRedirects()
            ->get('http://metaboutique.gyms.software/')
            ->getContent();
        $this->assertLessThan(strpos($homeContent, 'data-boutique-nav-link="facilities"'), strpos($homeContent, 'data-boutique-nav-link="home"'));
        $this->assertLessThan(strpos($homeContent, 'data-boutique-nav-link="memberships"'), strpos($homeContent, 'data-boutique-nav-link="facilities"'));
        $this->assertLessThan(strpos($homeContent, 'data-boutique-nav-link="classes"'), strpos($homeContent, 'data-boutique-nav-link="memberships"'));
        $this->assertLessThan(strpos($homeContent, 'data-boutique-nav-link="contact"'), strpos($homeContent, 'data-boutique-nav-link="classes"'));
        $this->assertLessThan(strpos($homeContent, 'data-boutique-login-link'), strpos($homeContent, 'data-boutique-nav-link="contact"'));
        $this->assertLessThan(strpos($homeContent, 'data-boutique-pill-cta'), strpos($homeContent, 'data-boutique-login-link'));
        $this->assertLessThan(strpos($homeContent, 'tenant-language-switcher-boutique'), strpos($homeContent, 'data-boutique-pill-cta'));

        $this->get('http://metaboutique.gyms.software/en/facilities')
            ->assertOk()
            ->assertSee('data-boutique-meta-store="facilities"', false)
            ->assertSee('data-page-identity="boutique-facilities-gallery"', false)
            ->assertSeeText('Facilities');

        $this->get('http://metaboutique.gyms.software/en/classes')
            ->assertOk()
            ->assertSeeText('Classes')
            ->assertSeeText('Sculpt Flow');

        $this->get('http://metaboutique.gyms.software/en/memberships')
            ->assertOk()
            ->assertSee('data-boutique-meta-store="memberships"', false)
            ->assertSee('data-boutique-pricing-gallery', false)
            ->assertSee('data-boutique-membership-card', false)
            ->assertSeeText('Studio Unlimited');

        $this->get('http://metaboutique.gyms.software/en/contact')
            ->assertOk()
            ->assertSee('data-boutique-meta-store="contact"', false)
            ->assertSee('data-boutique-contact-card', false)
            ->assertSeeText('hello@metaboutique.test');
    }

    public function test_boutique_template_lists_every_opening_day_on_the_contact_page_and_in_the_footer(): void
    {
        $weekday = ['open' => '06:00', 'close' => '22:00', 'closed' => false];

        $this->createPublishedWebsiteGym($this->createWebsitePackage(), [
            'subdomain' => 'hoursboutique',
            'name' => 'Hours Boutique Studio',
            'opening_hours' => [
                'monday' => $weekday,
                'tuesday' => $weekday,
                'wednesday' => $weekday,
                'thursday' => $weekday,
                'friday' => $weekday,
                'saturday' => ['open' => '08:00', 'close' => '14:00', 'closed' => false],
                'sunday' => ['open' => null, 'close' => null, 'closed' => true],
            ],
            'settings' => ['website' => ['template_key' => 'boutique']],
        ]);

        $contact = $this->get('http://hoursboutique.gyms.software/en/contact')
            ->assertOk()
            ->assertSeeText('Monday: 06:00 - 22:00')
            ->assertSeeText('Friday: 06:00 - 22:00')
            ->assertSeeText('Saturday: 08:00 - 14:00')
            ->assertSeeText('Sunday: Closed')
            ->assertDontSeeText('Mon - Fri')
            ->assertDontSeeText('Sat - Sun')
            ->getContent();

        $this->assertSame(7, substr_count($contact, 'data-boutique-contact-hours-row'));
        // The footer is on every page and used to stop at Wednesday.
        $this->assertSame(7, substr_count($contact, 'data-boutique-footer-hours-row'));
    }

    public function test_boutique_template_publishes_no_opening_hours_or_access_claims_the_gym_never_entered(): void
    {
        $this->createPublishedWebsiteGym($this->createWebsitePackage(), [
            'subdomain' => 'nohoursboutique',
            'name' => 'No Hours Boutique Studio',
            'email' => 'hello@nohoursboutique.test',
            'opening_hours' => null,
            'settings' => ['website' => ['template_key' => 'boutique']],
        ]);

        $this->get('http://nohoursboutique.gyms.software/en/contact')
            ->assertOk()
            ->assertSeeText('hello@nohoursboutique.test')
            ->assertDontSeeText('Opening Hours')
            ->assertDontSeeText('6:00am')
            ->assertDontSeeText('6am - 10pm')
            ->assertDontSeeText('Mon - Fri')
            ->assertDontSeeText('On-site parking')
            ->assertDontSeeText('Step-free access');
    }

    public function test_boutique_home_membership_preview_rotates_through_all_visible_plans(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'rotatingboutique',
            'name' => 'Rotating Boutique Studio',
            'settings' => [
                'website' => [
                    'template_key' => 'boutique',
                ],
            ],
        ]);

        foreach ([
            ['Monthly Membership (Gents)', 30, 'monthly', true, 1],
            ['Monthly Membership (Ladies)', 35, 'monthly', false, 2],
            ['Annual Performance Membership', 300, 'yearly', false, 3],
        ] as [$name, $price, $billingPeriod, $isFeatured, $displayOrder]) {
            MembershipPlan::factory()->create([
                'gym_id' => $gym->id,
                'name' => $name,
                'description' => "Premium access for {$name}.",
                'price' => $price,
                'billing_period' => $billingPeriod,
                'features' => [
                    "{$name} coaching review",
                    "{$name} member booking",
                ],
                'is_visible' => true,
                'is_active' => true,
                'is_featured' => $isFeatured,
                'display_order' => $displayOrder,
            ]);
        }

        $this->followingRedirects()
            ->get('http://rotatingboutique.gyms.software/')
            ->assertOk()
            ->assertSee('data-boutique-plan-rotator', false)
            ->assertSee('data-rotation-delay="3300"', false)
            ->assertSee('data-boutique-plan-rotator-data', false)
            ->assertSee('data-plan-name', false)
            ->assertSee('data-plan-price', false)
            ->assertSee('data-plan-features', false)
            ->assertSee('data-plan-panel', false)
            ->assertSee('data-plan-control="previous"', false)
            ->assertSee('data-plan-control="next"', false)
            ->assertSee('data-plan-dot="0"', false)
            ->assertSee('data-plan-dot="1"', false)
            ->assertSee('data-plan-dot="2"', false)
            ->assertSee('aria-label="Show Monthly Membership (Ladies)"', false)
            ->assertSee('aria-current="true"', false)
            ->assertSee('updateDots', false)
            ->assertSee('Monthly Membership (Gents)', false)
            ->assertSee('Monthly Membership (Ladies)', false)
            ->assertSee('Annual Performance Membership', false)
            ->assertSee('Class access', false);
    }

    public function test_strength_template_static_copy_reads_like_a_gym_website(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'strengthcopy',
            'name' => 'I4I GYM',
            'email' => 'hello@strengthcopy.test',
            'address_line_1' => 'Unit 60A Camp Hill Ind Est',
            'address_line_2' => 'John Kempe Way',
            'city' => 'Birmingham',
            'postcode' => 'B12 0HU',
            'country' => 'GB',
            'settings' => [
                'website' => [
                    'template_key' => 'strength',
                ],
            ],
        ]);

        // This gym charges women and men differently, so its two pairs of plans
        // say who they are for. The template reads that field, not the name.
        foreach ([
            ['Monthly Membership (Gents)', 30, 'monthly', 'Full gym access for consistent training.', 'men'],
            ['Monthly Membership (Ladies)', 25, 'monthly', 'Ladies-only access with full equipment.', 'women'],
            ['Annual Membership (Ladies)', 250, 'yearly', 'Save with year-round ladies-only access.', 'women'],
            ['Annual Membership (Gents)', 300, 'yearly', 'Save with year-round gym access.', 'men'],
            ['Weekly Pass', 10, 'weekly', 'Flexible weekly access for short stays.', 'anyone'],
            ['Single Session Pass', 5, 'per_session', 'Try the gym with one-day access.', 'anyone'],
        ] as $index => [$name, $price, $billingPeriod, $description, $audience]) {
            MembershipPlan::factory()->create([
                'gym_id' => $gym->id,
                'name' => $name,
                'description' => $description,
                'price' => $price,
                'billing_period' => $billingPeriod,
                'commitment_type' => $billingPeriod === 'per_session' ? 'one_off' : 'rolling',
                'audience' => $audience,
                'is_featured' => $name === 'Monthly Membership (Ladies)',
                'display_order' => $index,
                'is_visible' => true,
                'is_active' => true,
            ]);
        }

        $this->followingRedirects()
            ->get('http://strengthcopy.gyms.software/')
            ->assertOk()
            ->assertSeeText('I4I GYM')
            ->assertSeeText('RESULTS-DRIVEN STRENGTH GYM')
            ->assertSeeText('Serious Training.')
            ->assertSeeText('Real Results.')
            ->assertSeeText('Built for people who actually want results: coached strength, hard conditioning, and a training floor that keeps you consistent.')
            // Hero: eyebrow pill, split headline, both CTAs, three feature items.
            ->assertSeeText('Start Your Journey')
            ->assertSeeText('View Programs')
            ->assertSee('data-strength-hero-proof', false)
            ->assertSeeText('Expert Coaches')
            ->assertSeeText('Qualified & experienced')
            ->assertSeeText('Tailored Programs')
            ->assertSeeText('Built for your goals')
            ->assertSeeText('Supportive Community')
            ->assertSeeText('Train together. Grow together.')
            // Hero pillar card.
            ->assertSee('data-strength-hero-pillars', false)
            ->assertSeeText('Discipline')
            ->assertSeeText('Stay focused')
            ->assertSeeText('Focus')
            ->assertSeeText('Block out distractions')
            ->assertSeeText('Consistency')
            ->assertSeeText('Show up daily')
            ->assertSeeText('Success')
            ->assertSeeText('Be unstoppable')
            // Values bar.
            ->assertSee('data-strength-values', false)
            ->assertSee('data-strength-value-cell', false)
            ->assertSeeText('Results Focused')
            ->assertSeeText('We focus on real progress and lasting results.')
            ->assertSeeText('Stronger Together')
            ->assertSeeText('A community that motivates and supports you.')
            ->assertSeeText('Flexible Access')
            ->assertSeeText('Train with your schedule with flexible options.')
            ->assertSeeText('Wellness Driven')
            ->assertSeeText('It is more than physical. We care about you.')
            // Programs panel — "Programs" is the facilities page on this template.
            ->assertSee('data-strength-programs', false)
            ->assertSeeText('Programs for you')
            ->assertSeeText('Find the session that fits your')
            ->assertSeeText('goal.')
            ->assertSeeText('Explore Programs')
            ->assertSee('href="/en/facilities"', false)
            ->assertDontSee('href="/en/classes"', false)
            // Membership grid — every visible plan, real prices and billing.
            ->assertSee('data-strength-plan-grid', false)
            ->assertSeeText('Membership')
            ->assertSeeText('Worth Every Rep')
            ->assertSeeText('Monthly Membership (Gents)')
            ->assertSeeText('£30.00')
            ->assertSeeText('/ monthly')
            ->assertSeeText('Weekly Pass')
            ->assertSeeText('£10.00')
            ->assertSeeText('/ weekly')
            ->assertSeeText('Single Session Pass')
            ->assertSeeText('£5.00')
            ->assertSeeText('/ one-off')
            ->assertSeeText('Choose Plan')
            // Location bar.
            ->assertSeeText('Visit I4I Gym')
            ->assertSeeText('Unit 60A Camp Hill Ind Est, John Kempe Way, Birmingham, B12 0HU, GB')
            ->assertSeeText('Get Directions')
            // Closing CTA — the copy names the gym's own city.
            ->assertSee('data-strength-final-day-pass', false)
            ->assertSeeText('Ready to Transform?')
            ->assertSeeText('Start Today.')
            ->assertSeeText('Join Birmingham’s most committed training community.')
            ->assertSeeText('Join Now')
            ->assertSeeText('It is quick & easy')
            ->assertSeeText('All Levels')
            ->assertSeeText('Beginners welcome')
            ->assertSeeText('No Excuses')
            ->assertSeeText('Just results')
            ->assertSeeText('Start My Journey')
            // Footer.
            ->assertSeeText('Explore')
            ->assertSeeText('Contact')
            ->assertSee('data-strength-footer-social', false)
            ->assertSee('&copy;', false)
            // Sections the mockup replaced must be gone.
            ->assertDontSee('data-strength-stats-bar', false)
            ->assertDontSee('data-strength-purpose-strip', false)
            ->assertDontSee('data-strength-premium-membership', false)
            ->assertDontSee('data-strength-culture-strip', false)
            ->assertDontSeeText('Train With Purpose')
            ->assertDontSeeText('Premium Access')
            ->assertDontSeeText('All access. No limits. Just results.')
            ->assertDontSeeText('Book a Session')
            // No member-review source exists, so the homepage shows no reviews.
            ->assertDontSee('data-review-stars', false)
            ->assertDontSeeText('Best progress I have made in years.')
            ->assertDontSeeText('Member review');

        $membershipsResponse = $this->followingRedirects()
            ->get('http://strengthcopy.gyms.software/memberships');

        $membershipsResponse
            ->assertOk()
            ->assertSee('data-strength-memberships-hero', false)
            ->assertSee('data-strength-pricing-grid', false)
            ->assertSee('data-strength-benefits-grid', false)
            ->assertSee('data-strength-social-proof', false)
            ->assertSee('data-strength-day-pass-cta', false)
            ->assertSee('data-strength-offer-section', false)
            ->assertSee('data-strength-final-cta', false)
            ->assertSee('data-strength-hero-stats-strip', false)
            ->assertSee('data-strength-membership-stat-icon', false)
            ->assertSee('data-strength-plan-icon', false)
            ->assertSee('data-strength-price-line', false)
            ->assertSee('data-strength-price-amount', false)
            ->assertSee('data-strength-price-sub', false)
            ->assertSee('data-strength-benefit-strip', false)
            ->assertSee('data-strength-day-pass-primary', false)
            ->assertSee('data-strength-final-cta-row', false)
            ->assertSeeText('Flexible')
            ->assertSeeText('Built Around You')
            ->assertSee('text-[var(--strength-accent)]', false)
            ->assertSeeText('Choose a plan, start with confidence, and train with clear next steps from day one.')
            ->assertSeeText('Start With Day Pass')
            ->assertSeeText('View Plans')
            ->assertSeeText('For every goal')
            ->assertSeeText('Train on your terms')
            ->assertSeeText('got your back')
            ->assertSeeText('Memberships Made Simple.')
            ->assertSeeText('No contracts buried in small print. Clear plans, premium access, real results.')
            ->assertSee('href="#day-pass"', false)
            ->assertSee('id="day-pass"', false)
            ->assertSee('href="#plans"', false)
            ->assertSee('id="plans"', false)
            ->assertDontSee('#strength-plans', false)
            ->assertDontSee('#day-pass-cta', false)
            ->assertSeeText('Most Popular')
            ->assertSeeText('Best value for consistent training')
            ->assertSeeText('Expert Coached Support')
            ->assertSeeText('Train with purpose, not guesswork.')
            ->assertSeeText('Flexible Access')
            ->assertSeeText('Choose the level that fits your schedule.')
            ->assertSeeText('Clear & Simple Billing')
            ->assertSeeText('Straightforward prices. No hidden fees.')
            ->assertSeeText('Focused on Progress')
            ->assertSeeText('Build strength with structure.')
            ->assertSeeText('4.9 / 5 from 500+ members')
            ->assertSeeText('Try it risk-free')
            ->assertSeeText('Start With a Day Pass')
            ->assertSeeText('Just results.')
            ->assertSeeText('Experience the floor, meet the coaching team, and feel the training before committing to a membership.')
            ->assertSeeText('Start With Day Pass')
            ->assertSeeText('Compare Plans')
            ->assertSeeText('Train Today on a Day Pass.')
            ->assertSeeText('Get unlimited access, feel the environment, and see why members stay.')
            ->assertSeeText('Visit')
            ->assertSeeText('All')
            ->assertSeeText('Equipment')
            ->assertSeeText('Commitment')
            ->assertDontSee('data-strength-trial-form', false)
            ->assertDontSee('name="full_name"', false)
            ->assertDontSee('name="email"', false)
            ->assertDontSeeText('Request your free trial')
            ->assertDontSeeText('Pick the membership that keeps you consistent.')
            ->assertDontSeeText('Simple options. Serious training.')
            ->assertDontSeeText('Premium restraint, fast decisions.');

        $this->assertSame(3, substr_count($membershipsResponse->getContent(), 'Start With Day Pass'));

        $this->followingRedirects()
            ->get('http://strengthcopy.gyms.software/contact')
            ->assertOk()
            ->assertSee('data-strength-contact-options', false)
            ->assertSee('data-strength-contact-form', false)
            ->assertSee('data-strength-contact-location', false)
            ->assertSee('data-strength-contact-final-cta', false)
            ->assertSeeText('Get in Touch.')
            ->assertSeeText("Questions about memberships, training, or getting started? We'll get back to you quickly.", false)
            ->assertSeeText('Call Us')
            ->assertSeeText('Speak directly with the team')
            ->assertSeeText('Visit the Gym')
            ->assertSeeText('See the space and meet us')
            ->assertSeeText('Send a Message')
            ->assertSeeText("We'll reply within 24 hours", false)
            ->assertSee('name="full_name"', false)
            ->assertSee('name="email"', false)
            ->assertSee('name="phone"', false)
            ->assertSee('name="message"', false)
            ->assertSee('type="hidden" name="subject"', false)
            ->assertSeeText('We usually respond within 24 hours.')
            ->assertSeeText('What can we help with?')
            ->assertSeeText('Membership Questions')
            ->assertSeeText('Training & Coaching')
            ->assertSeeText('Facilities & Access')
            ->assertSeeText('Find Us')
            ->assertSeeText('Open 24/7')
            ->assertSeeText('Unit 60A Camp Hill Ind Est, John Kempe Way, Birmingham, B12 0HU, GB')
            ->assertSeeText('Get Directions')
            ->assertSeeText('Try the Gym First')
            ->assertSeeText('Start with a day pass and experience it properly.')
            ->assertSeeText('Start With a Day Pass')
            ->assertDontSeeText('Visit I4I GYM')
            ->assertDontSeeText('Plan your first visit.')
            ->assertDontSeeText('Subject')
            ->assertDontSeeText('Everything a serious member needs before arrival.')
            ->assertDontSeeText('Make arrival feel deliberate.');
    }

    public function test_strength_template_homepage_memberships_grid_renders_every_visible_plan(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'strengthplans',
            'name' => 'I4I GYM',
            'settings' => [
                'website' => [
                    'template_key' => 'strength',
                ],
            ],
        ]);

        foreach ([
            ['Monthly', 0.01, 'monthly'],
            ['Weekly Membership', 0.02, 'weekly'],
            ['Day Session', 0.03, 'per_session'],
            ['Student Strength', 19.99, 'monthly'],
            ['Couples Training', 44.99, 'monthly'],
            ['Annual Performance', 399.00, 'yearly'],
        ] as $index => [$name, $price, $billingPeriod]) {
            MembershipPlan::factory()->create([
                'gym_id' => $gym->id,
                'name' => $name,
                'price' => $price,
                'billing_period' => $billingPeriod,
                'commitment_type' => $billingPeriod === 'per_session' ? 'one_off' : 'rolling',
                'is_featured' => $index === 0,
                'display_order' => $index,
                'is_visible' => true,
                'is_active' => true,
            ]);
        }

        $this->followingRedirects()
            ->get('http://strengthplans.gyms.software/')
            ->assertOk()
            ->assertSee('data-strength-plan-grid', false)
            ->assertSee('data-strength-membership-card', false)
            // Three across on desktop, stacking down to one, per the mockup.
            ->assertSee('md:grid-cols-2', false)
            ->assertSee('lg:grid-cols-3', false)
            // The featured plan is the single light card.
            ->assertSee('data-featured="true"', false)
            ->assertSee('data-featured="false"', false)
            ->assertSeeText('Monthly')
            ->assertSeeText('Weekly Membership')
            ->assertSeeText('Day Session')
            ->assertSeeText('Student Strength')
            ->assertSeeText('Couples Training')
            ->assertSeeText('Annual Performance');
    }

    public function test_published_tenant_homepage_renders_sanitized_owner_custom_html_sections(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'customhtml',
            'name' => 'Custom HTML Gym',
            'settings' => [
                'website' => [
                    'template_key' => 'strength',
                    'custom_sections' => [
                        'home' => [
                            'enabled' => true,
                            'html' => '<section><h2>Trial week</h2><p>Coached small groups.</p><script>alert(1)</script><a href="javascript:alert(1)" onclick="bad()">Join</a></section>',
                        ],
                    ],
                ],
            ],
        ]);

        $this->get('http://customhtml.gyms.software/')
            ->assertOk()
            ->assertSee('data-owner-custom-section="home"', false)
            ->assertSeeText('Trial week')
            ->assertSeeText('Coached small groups.')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('onclick', false)
            ->assertDontSee('javascript:', false);
    }

    public function test_published_tenant_page_can_render_owner_full_page_override(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'fulloverride',
            'name' => 'Full Override Gym',
            'settings' => [
                'website' => [
                    'template_key' => 'strength',
                    'page_overrides' => [
                        'home' => [
                            'enabled' => true,
                            'html' => '<main class="owner-homepage"><h1>Owner full page home</h1><p>Everything on this page came from the editor.</p><script>alert(1)</script><a href="javascript:alert(1)">Unsafe</a></main>',
                        ],
                    ],
                ],
            ],
        ]);

        $this->get('http://fulloverride.gyms.software/')
            ->assertOk()
            ->assertSee('data-owner-full-page-override="home"', false)
            ->assertSee('class="owner-homepage"', false)
            ->assertSeeText('Owner full page home')
            ->assertSeeText('Everything on this page came from the editor.')
            ->assertDontSee('data-template-key="strength"', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('javascript:', false);
    }

    public function test_disabled_full_page_override_falls_back_to_template_defaults(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'restoredpage',
            'name' => 'Restored Page Gym',
            'settings' => [
                'website' => [
                    'template_key' => 'strength',
                    'page_overrides' => [
                        'home' => [
                            'enabled' => false,
                            'html' => '<main><h1>Should not render</h1></main>',
                        ],
                    ],
                ],
            ],
        ]);

        $this->get('http://restoredpage.gyms.software/')
            ->assertOk()
            ->assertSee('data-template-key="strength"', false)
            ->assertSeeText('Restored Page Gym')
            ->assertDontSeeText('Should not render');
    }

    public function test_draft_tenant_still_uses_holding_page(): void
    {
        $package = $this->createWebsitePackage();

        Gym::factory()->create([
            'subdomain' => 'draftmode',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Draft Mode Fitness',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'draft',
                    'template_key' => 'boutique',
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $this->get('http://draftmode.gyms.software/')
            ->assertOk()
            ->assertSeeText('The new home of Draft Mode Fitness')
            ->assertDontSee('data-template-key=', false);
    }

    public function test_published_tenant_with_unknown_template_falls_back_to_safe_default_template(): void
    {
        $package = $this->createWebsitePackage();

        Gym::factory()->create([
            'subdomain' => 'fallbackfit',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Fallback Fitness',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'unknown-template',
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $this->get('http://fallbackfit.gyms.software/')
            ->assertOk()
            ->assertSee('data-template-key="strength"', false)
            ->assertSeeText('Fallback Fitness');
    }

    public function test_template_homepage_uses_existing_gym_class_and_membership_data(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'autodata',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Auto Data Athletics',
            'description' => 'Purpose-built coaching, classes, and memberships for committed members.',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'functional',
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Unlimited Performance',
            'description' => 'Open gym and coached classes all month.',
            'price' => 89,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Engine Room',
            'short_description' => 'Intervals, sleds, and coaching blocks.',
            'is_visible' => true,
            'is_active' => true,
            'is_featured' => true,
        ]);

        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->addDay()->setTime(18, 30),
            'ends_at' => now()->addDay()->setTime(19, 30),
            'status' => 'scheduled',
        ]);

        $this->get('http://autodata.gyms.software/')
            ->assertOk()
            ->assertSeeText('Auto Data Athletics')
            ->assertSeeText('Unlimited Performance')
            ->assertSeeText('Engine Room');
    }

    public function test_light_hero_overrides_replace_only_requested_fields(): void
    {
        $package = $this->createWebsitePackage();

        Gym::factory()->create([
            'subdomain' => 'narrowoverride',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Narrow Override Club',
            'description' => 'Gym-derived description should remain in place when only the heading changes.',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'wellness',
                    'overrides' => [
                        'hero' => [
                            'heading' => 'A calmer premium welcome',
                        ],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $this->get('http://narrowoverride.gyms.software/')
            ->assertOk()
            ->assertSeeText('A calmer premium welcome')
            ->assertSeeText('Gym-derived description should remain in place when only the heading changes.')
            ->assertSeeText('Start training');
    }

    public function test_published_tenant_can_render_classes_memberships_and_contact_pages(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'publicpages',
            'name' => 'Public Pages Fitness',
            'email' => 'hello@publicpages.test',
            'phone' => '01234 567890',
            'address_line_1' => '10 High Street',
            'city' => 'Leeds',
            'postcode' => 'LS1 1AA',
            'country' => 'UK',
            'opening_hours' => [
                'monday' => ['open' => '06:00', 'close' => '22:00', 'closed' => false],
            ],
        ]);

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Unlimited Plus',
            'description' => 'Unlimited training access.',
            'price' => 79,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Conditioning Lab',
            'short_description' => 'Intervals and coached finishers.',
            'is_visible' => true,
            'is_active' => true,
            'is_featured' => true,
        ]);

        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->addDay()->setTime(18, 0),
            'ends_at' => now()->addDay()->setTime(19, 0),
            'status' => 'scheduled',
            'location' => 'Studio One',
        ]);

        $home = $this->followingRedirects()
            ->get('http://publicpages.gyms.software/');

        $home->assertOk();
        $home->assertDontSee('href="/en/classes"', false);
        $home->assertSee('href="/en/facilities"', false);
        $home->assertSee('href="/en/memberships"', false);
        $home->assertSee('href="/en/contact"', false);

        $this->followingRedirects()
            ->get('http://publicpages.gyms.software/facilities')
            ->assertOk()
            ->assertSee('data-public-shell="tenant-website"', false)
            ->assertSee('data-page-key="facilities"', false)
            ->assertSee('data-page-identity="strength-facilities-floor"', false)
            ->assertSeeText('Facilities')
            ->assertSeeText('Built for serious training')
            ->assertSeeText('Strength Floor')
            ->assertSeeText('Conditioning Zone')
            ->assertSeeText('Member Access');

        $this->followingRedirects()
            ->get('http://publicpages.gyms.software/classes')
            ->assertOk()
            ->assertSee('data-public-shell="tenant-website"', false)
            ->assertSee('data-public-nav="tenant-website"', false)
            ->assertSee('data-page-key="classes"', false)
            ->assertSee('data-page-identity="strength-classes-powerblock"', false)
            ->assertSee('data-strength-cinema="classes"', false)
            ->assertSee('data-schedule-rail="mobile"', false)
            ->assertSee('data-schedule-grid="desktop"', false)
            ->assertSeeText('Conditioning Lab')
            ->assertSeeText('Studio One');

        $this->followingRedirects()
            ->get('http://publicpages.gyms.software/memberships')
            ->assertOk()
            ->assertSee('data-public-shell="tenant-website"', false)
            ->assertSee('data-public-footer="tenant-website"', false)
            ->assertSee('data-page-key="memberships"', false)
            ->assertSee('data-page-identity="strength-memberships-platform"', false)
            ->assertSee('data-strength-cinema="memberships"', false)
            ->assertSee('data-featured-plan="most-popular"', false)
            ->assertSeeText('Unlimited Plus')
            ->assertSeeText('Unlimited training access.');

        $this->followingRedirects()
            ->get('http://publicpages.gyms.software/contact')
            ->assertOk()
            ->assertSee('data-public-shell="tenant-website"', false)
            ->assertSee('data-page-key="contact"', false)
            ->assertSee('data-page-identity="strength-contact-compound"', false)
            ->assertSee('data-strength-cinema="contact"', false)
            ->assertSee('data-strength-contact-options', false)
            ->assertSee('data-strength-contact-form', false)
            ->assertSee('data-strength-contact-location', false)
            ->assertSeeText('Get in Touch.')
            ->assertSeeText('Call Us')
            ->assertSeeText('Visit the Gym')
            ->assertSeeText('Send a Message')
            ->assertSeeText('hello@publicpages.test')
            ->assertSeeText('01234 567890')
            ->assertSeeText('10 High Street');
    }

    public function test_public_pages_resolve_catalog_and_library_media_assignments(): void
    {
        Storage::fake('public');

        $package = $this->createWebsitePackage();
        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'assignedmedia',
            'name' => 'Assigned Media Club',
            'email' => 'hello@assigned.test',
            'phone' => '01234 567890',
            'address_line_1' => '10 High Street',
            'city' => 'Leeds',
            'postcode' => 'LS1 1AA',
            'country' => 'UK',
        ]);

        $libraryPath = "website/{$gym->id}/library/visit-shot.jpg";
        Storage::disk('public')->put($libraryPath, 'placeholder-image');

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'website.media.library', [[
            'id' => 'upload-visit-shot',
            'source' => 'upload',
            'original_name' => 'visit-shot.jpg',
            'mime_type' => 'image/jpeg',
            'width' => 1600,
            'height' => 900,
            'orientation' => 'landscape',
            'path' => $libraryPath,
            'preview_url' => Storage::disk('public')->url($libraryPath),
        ]]);
        data_set($settings, 'website.media.assignments', [
            'home.hero.primary' => [
                'source' => 'catalog',
                'asset_id' => 'strength-gallery-01',
            ],
            'contact.hero.primary' => [
                'source' => 'library',
                'asset_id' => 'upload-visit-shot',
            ],
        ]);

        $gym->settings = $settings;
        $gym->save();

        $this->followingRedirects()
            ->get('http://assignedmedia.gyms.software/')
            ->assertOk()
            ->assertSee('/images/website-gallery/strength/gallery-01.jpg', false)
            ->assertDontSee('/images/website-templates/strength-hero.jpg', false);

        $this->followingRedirects()
            ->get('http://assignedmedia.gyms.software/contact')
            ->assertOk()
            ->assertSee(Storage::disk('public')->url($libraryPath), false);
    }

    public function test_public_pages_resolve_secondary_catalog_media_assignments(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'secondaryslots',
            'name' => 'Secondary Slots Barbell Club',
            'email' => 'hello@secondaryslots.test',
            'phone' => '01234 555666',
            'address_line_1' => '5 Foundry Yard',
            'city' => 'Leeds',
            'postcode' => 'LS1 2AB',
            'country' => 'UK',
            'opening_hours' => [
                'monday' => ['open' => '06:00', 'close' => '22:00', 'closed' => false],
            ],
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                    'media' => [
                        'assignments' => [
                            'home.story.secondary' => [
                                'source' => 'catalog',
                                'asset_id' => 'strength-gallery-04',
                            ],
                            'classes.schedule.support' => [
                                'source' => 'catalog',
                                'asset_id' => 'strength-gallery-05',
                            ],
                            'memberships.feature.secondary' => [
                                'source' => 'catalog',
                                'asset_id' => 'strength-gallery-06',
                            ],
                            'contact.visit.secondary' => [
                                'source' => 'catalog',
                                'asset_id' => 'strength-gallery-07',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Platform Access',
            'description' => 'Unlimited training access.',
            'price' => 89,
            // The secondary membership image belongs to the day-pass offer.
            'billing_period' => 'per_session',
            'commitment_type' => 'one_off',
            'auto_renew' => false,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Barbell Method',
            'short_description' => 'Structured strength progressions.',
            'is_visible' => true,
            'is_active' => true,
        ]);

        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->addDay()->setTime(18, 30),
            'ends_at' => now()->addDay()->setTime(19, 30),
            'status' => 'scheduled',
        ]);

        $this->followingRedirects()
            ->get('http://secondaryslots.gyms.software/')
            ->assertOk()
            ->assertSee('/images/website-gallery/strength/gallery-04.jpg', false);

        $this->followingRedirects()
            ->get('http://secondaryslots.gyms.software/classes')
            ->assertOk()
            ->assertSee('/images/website-gallery/strength/gallery-05.jpg', false);

        $this->followingRedirects()
            ->get('http://secondaryslots.gyms.software/memberships')
            ->assertOk()
            ->assertSee('/images/website-gallery/strength/gallery-06.jpg', false);

        $this->followingRedirects()
            ->get('http://secondaryslots.gyms.software/contact')
            ->assertOk()
            ->assertSee('/images/website-gallery/strength/gallery-07.jpg', false);
    }

    public function test_memberships_page_renders_every_visible_website_plan(): void
    {
        $package = $this->createWebsitePackage();

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'fullpricing',
            'name' => 'Full Pricing Club',
        ]);

        // This gym charges women and men differently, so its two pairs of plans
        // say who they are for. The template reads that field, not the name.
        foreach ([
            ['Monthly Membership (Gents)', 30, 'monthly', 'rolling', false, 'men'],
            ['Monthly Membership (Ladies)', 25, 'monthly', 'rolling', true, 'women'],
            ['Annual Membership (Ladies)', 250, 'yearly', 'rolling', false, 'women'],
            ['Annual Membership (Gents)', 300, 'yearly', 'rolling', false, 'men'],
            ['Weekly Pass', 10, 'weekly', 'rolling', false, 'anyone'],
            ['Single Session Pass', 5, 'per_session', 'one_off', false, 'anyone'],
        ] as $index => [$name, $price, $billingPeriod, $commitmentType, $isFeatured, $audience]) {
            MembershipPlan::factory()->create([
                'gym_id' => $gym->id,
                'name' => $name,
                'price' => $price,
                'billing_period' => $billingPeriod,
                'commitment_type' => $commitmentType,
                'audience' => $audience,
                'minimum_contract_months' => null,
                // The cards below say 24/7, which only a 24/7 plan may claim.
                'has_24_7_access' => true,
                'auto_renew' => $billingPeriod !== 'per_session',
                'is_featured' => $isFeatured,
                'display_order' => $index,
                'is_visible' => true,
                'is_active' => true,
            ]);
        }

        $response = $this->followingRedirects()
            ->get('http://fullpricing.gyms.software/memberships');

        $response
            ->assertOk()
            ->assertSeeText('6 Plans')
            ->assertSee('data-strength-pricing-grid', false)
            ->assertSee('lg:grid-cols-3', false)
            ->assertSee('sm:grid-cols-2', false)
            ->assertSee('lg:py-32', false)
            ->assertSee('min-h-[32rem]', false)
            ->assertSee('bg-[linear-gradient(180deg,#111_0%,#0a0a0a_100%)]', false)
            ->assertSee('border-white/[0.06]', false)
            ->assertSee('shadow-[0_18px_55px_rgba(0,0,0,0.55)]', false)
            ->assertSee('hover:-translate-y-[6px]', false)
            ->assertSee('hover:shadow-[0_28px_75px_rgba(0,0,0,0.72),0_0_28px_rgba(var(--strength-accent-rgb),0.08)]', false)
            ->assertSee('border-[var(--strength-accent)]', false)
            ->assertSee('data-strength-featured-halo', false)
            ->assertSee('data-strength-featured-badge', false)
            ->assertSee('shadow-[0_0_0_2px_rgba(var(--strength-accent-rgb),0.68),0_0_70px_rgba(var(--strength-accent-rgb),0.38),0_35px_120px_rgba(0,0,0,0.72)]', false)
            ->assertSee('z-20', false)
            ->assertSee('data-strength-price-amount', false)
            ->assertSee('text-[clamp(2.25rem,6vw,5.25rem)]', false)
            ->assertSee('data-strength-price-sub', false)
            ->assertSee('whitespace-nowrap', false)
            ->assertSee('mt-6 flex-1', false)
            ->assertSee('data-strength-plan-billing', false)
            ->assertDontSee('data-strength-plan-contract-note', false)
            ->assertSee('data-strength-plan-benefit', false)
            ->assertSee('lg:scale-[1.08]', false)
            ->assertSee('min-h-12', false)
            ->assertSee('rounded-[10px]', false)
            ->assertSee('bg-[var(--strength-accent)]', false)
            ->assertSee('hover:shadow-[0_0_15px_rgba(var(--strength-accent-rgb),0.4)]', false)
            ->assertSee('data-strength-benefit-strip', false)
            ->assertSee('lg:py-20', false)
            ->assertSee('data-strength-social-proof', false)
            ->assertSee('lg:py-28', false)
            ->assertSee('data-strength-day-pass-cta', false)
            ->assertSee('lg:py-16', false)
            ->assertSeeText('£30')
            ->assertSeeText('£25')
            ->assertSeeText('£250')
            ->assertSeeText('£300')
            ->assertSeeText('£10')
            ->assertSeeText('£5')
            ->assertSeeText('per month')
            ->assertSeeText('Billed monthly')
            ->assertSeeText('per year')
            ->assertSeeText('Billed annually')
            ->assertSeeText('Billed weekly')
            ->assertDontSeeText('Pay once')
            ->assertDontSee('data-strength-monthly-equivalent', false)
            ->assertDontSeeText('Built for monthly consistency')
            ->assertSeeText('Monthly Membership (Gents)')
            ->assertSeeText('Monthly Membership (Ladies)')
            ->assertSeeText('Annual Membership (Ladies)')
            ->assertSeeText('Annual Membership (Gents)')
            ->assertSeeText('Weekly Pass')
            ->assertSeeText('Single Session Pass')
            ->assertSeeText('24/7 women-only gym access')
            ->assertSeeText('24/7 men-only gym access')
            ->assertSeeText('Premium strength equipment')
            ->assertSeeText('Cancel anytime')
            ->assertSeeText('No contract')
            ->assertSeeText('Save versus monthly')
            ->assertSeeText('Flexible week-by-week access')
            ->assertSeeText('One-day access')
            ->assertSeeText('All equipment')
            ->assertDontSeeText('£25.00')
            ->assertDontSeeText('Billed every monthly')
            ->assertDontSeeText('Billed every yearly')
            ->assertDontSeeText('Billed every weekly')
            ->assertDontSeeText('Rolling membership (cancel anytime)')
            ->assertDontSeeText('One-off payment')
            ->assertDontSeeText('No long-term commitment')
            ->assertDontSeeText('No long-term contract')
            ->assertDontSeeText('Year-round training access')
            ->assertDontSeeText('Perfect for try-outs')
            ->assertDontSeeText('Unlimited access to all equipment')
            ->assertDontSeeText('Join online in minutes');

        $this->assertSame(6, substr_count($response->getContent(), 'data-strength-pricing-card'));
        $this->assertSame(18, substr_count($response->getContent(), 'data-strength-plan-benefit'));
        $this->assertSame(1, substr_count($response->getContent(), 'data-featured-plan="most-popular"'));
    }

    public function test_memberships_page_labels_quarterly_six_monthly_and_interval_billing(): void
    {
        $package = $this->createWebsitePackage();

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'cycles',
            'name' => 'Billing Cycle Club',
        ]);

        foreach ([
            ['3 Months', 70, 'quarterly', 1],
            ['6 Months', 140, 'bi_annual', 1],
            ['Year Paid Monthly x12', 250, 'monthly', 12],
            ['Fortnightly', 18, 'weekly', 2],
        ] as $index => [$name, $price, $billingPeriod, $interval]) {
            MembershipPlan::factory()->create([
                'gym_id' => $gym->id,
                'name' => $name,
                'price' => $price,
                'billing_period' => $billingPeriod,
                'billing_interval' => $interval,
                'commitment_type' => 'rolling',
                'audience' => 'anyone',
                'minimum_contract_months' => null,
                'auto_renew' => true,
                'is_featured' => false,
                'display_order' => $index,
                'is_visible' => true,
                'is_active' => true,
            ]);
        }

        $this->followingRedirects()
            ->get('http://cycles.gyms.software/memberships')
            ->assertOk()
            ->assertSeeText('per 3 months')
            ->assertSeeText('Billed every 3 months')
            ->assertSeeText('per 6 months')
            ->assertSeeText('Billed every 6 months')
            ->assertSeeText('6 months of training')
            ->assertSeeText('Billed annually')
            ->assertSeeText('per 2 weeks')
            ->assertSeeText('Billed every 2 weeks')
            ->assertDontSeeText('per quarterly')
            ->assertDontSeeText('per bi annual')
            ->assertDontSeeText('One-day access');
    }

    public function test_strength_site_does_not_offer_day_passes_when_weekly_is_the_shortest_public_plan(): void
    {
        $gym = $this->createPublishedWebsiteGym($this->createWebsitePackage(), [
            'subdomain' => 'weeklyminimum',
            'name' => 'Weekly Minimum Gym',
        ]);

        foreach ([
            ['Weekly Pass', 'weekly', true, true],
            ['Monthly Membership', 'monthly', true, true],
            ['Hidden Day Pass', 'per_session', false, true],
            ['Inactive Day Pass', 'per_session', true, false],
        ] as [$name, $billingPeriod, $isVisible, $isActive]) {
            MembershipPlan::factory()->create([
                'gym_id' => $gym->id,
                'name' => $name,
                'description' => '',
                'billing_period' => $billingPeriod,
                'commitment_type' => $billingPeriod === 'per_session' ? 'one_off' : 'rolling',
                'is_visible' => $isVisible,
                'is_active' => $isActive,
            ]);
        }

        foreach (['memberships', 'contact', ''] as $page) {
            $response = $this->followingRedirects()
                ->get('http://weeklyminimum.gyms.software/'.$page)
                ->assertOk()
                ->assertDontSeeText('Day Pass')
                ->assertDontSeeText('day pass')
                ->assertDontSee('#day-pass', false);

            if ($page === 'memberships') {
                $response
                    ->assertSeeText('Weekly Pass')
                    ->assertSeeText('per week')
                    ->assertSeeText('Choose Your Membership')
                    ->assertSee('href="#plans"', false)
                    ->assertDontSee('data-strength-day-pass-cta', false)
                    ->assertDontSeeText('Try it risk-free')
                    ->assertDontSeeText('No commitment.');
            }
        }
    }

    public function test_yearly_plan_named_pass_is_not_treated_as_a_day_pass(): void
    {
        $package = $this->createWebsitePackage();

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'yearpass',
            'name' => 'Year Pass Club',
        ]);

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Year Pass',
            'price' => 240,
            'billing_period' => 'yearly',
            'commitment_type' => 'rolling',
            'audience' => 'anyone',
            'minimum_contract_months' => null,
            'auto_renew' => true,
            'is_featured' => false,
            'display_order' => 0,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $this->followingRedirects()
            ->get('http://yearpass.gyms.software/memberships')
            ->assertOk()
            ->assertSeeText('Year Pass')
            ->assertSeeText('Save versus monthly')
            ->assertDontSeeText('One-day access');
    }

    public function test_strength_plan_cards_state_the_minimum_contract_instead_of_cancel_anytime(): void
    {
        $gym = $this->createPublishedWebsiteGym($this->createWebsitePackage(), [
            'subdomain' => 'contractterms',
            'name' => 'Contract Terms Gym',
        ]);

        foreach ([
            ['Monthly Membership', 'monthly', 12, 'anyone'],
            ['Ladies Membership', 'monthly', 3, 'women'],
            ['Weekly Saver', 'weekly', 6, 'anyone'],
        ] as $index => [$name, $billingPeriod, $minimumMonths, $audience]) {
            MembershipPlan::factory()->create([
                'gym_id' => $gym->id,
                'name' => $name,
                'billing_period' => $billingPeriod,
                'commitment_type' => 'contract',
                'minimum_contract_months' => $minimumMonths,
                'audience' => $audience,
                'has_24_7_access' => false,
                'display_order' => $index,
                'is_visible' => true,
                'is_active' => true,
            ]);
        }

        // The gym closes at night and none of these plans sells 24/7 access,
        // so no card may promise it, and none of them can be left at will.
        $response = $this->followingRedirects()
            ->get('http://contractterms.gyms.software/memberships')
            ->assertOk()
            ->assertSee('<span>Minimum 12-month contract</span>', false)
            ->assertSee('<span>Minimum 3-month contract</span>', false)
            ->assertSee('<span>Minimum 6-month contract</span>', false)
            ->assertSee('<span>Gym access</span>', false)
            ->assertSee('<span>Women-only gym access</span>', false)
            ->assertDontSee('<span>Cancel anytime</span>', false)
            ->assertDontSee('<span>No contract</span>', false)
            ->assertDontSeeText('24/7');

        $this->assertSame(9, substr_count($response->getContent(), 'data-strength-plan-benefit'));
    }

    public function test_strength_plan_cards_promise_24_7_access_only_where_members_get_it(): void
    {
        $package = $this->createWebsitePackage();

        $plan = fn (Gym $gym, array $attributes = []): MembershipPlan => MembershipPlan::factory()->create(array_replace([
            'gym_id' => $gym->id,
            'name' => 'Monthly Membership',
            'billing_period' => 'monthly',
            'commitment_type' => 'rolling',
            'minimum_contract_months' => null,
            'audience' => 'anyone',
            'has_24_7_access' => false,
            'is_visible' => true,
            'is_active' => true,
        ], $attributes));

        $plan($this->createPublishedWebsiteGym($package, ['subdomain' => 'dayhours', 'name' => 'Day Hours Gym']));
        $plan($this->createPublishedWebsiteGym($package, ['subdomain' => 'keyfob', 'name' => 'Key Fob Gym']), ['has_24_7_access' => true]);
        $plan($this->createPublishedWebsiteGym($package, [
            'subdomain' => 'neverclosed',
            'name' => 'Never Closed Gym',
            'settings' => ['general' => ['open_24_hours' => true]],
        ]));

        $this->followingRedirects()
            ->get('http://dayhours.gyms.software/memberships')
            ->assertOk()
            ->assertSee('<span>Gym access</span>', false)
            ->assertSee('<span>Cancel anytime</span>', false)
            ->assertDontSeeText('24/7');

        foreach (['keyfob', 'neverclosed'] as $subdomain) {
            $this->followingRedirects()
                ->get("http://{$subdomain}.gyms.software/memberships")
                ->assertOk()
                ->assertSee('<span>24/7 gym access</span>', false)
                ->assertSee('<span>Cancel anytime</span>', false);
        }
    }

    public function test_disabled_public_page_returns_not_found_and_is_hidden_from_navigation(): void
    {
        $package = $this->createWebsitePackage();

        $gym = $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'navhidden',
            'name' => 'Navigation Hidden Fitness',
            'settings' => [
                'website' => [
                    'pages' => [
                        'memberships' => ['enabled' => false],
                    ],
                ],
            ],
        ]);

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Elite Access',
            'price' => 99,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $this->get('http://navhidden.gyms.software/')
            ->assertOk()
            ->assertDontSee('href="/memberships"', false);

        $this->get('http://navhidden.gyms.software/memberships')
            ->assertNotFound();
    }

    public function test_public_page_with_missing_required_data_returns_not_found_and_is_hidden_from_navigation(): void
    {
        $package = $this->createWebsitePackage([
            'classes_enabled' => true,
        ]);

        $this->createPublishedWebsiteGym($package, [
            'subdomain' => 'noclasses',
            'name' => 'No Classes Studio',
        ]);

        $this->get('http://noclasses.gyms.software/')
            ->assertOk()
            ->assertDontSee('href="/classes"', false);

        $this->get('http://noclasses.gyms.software/classes')
            ->assertNotFound();
    }

    public function test_each_template_renders_its_own_visual_identity_marker(): void
    {
        $markers = [
            'strength' => 'data-template-identity="strength-plate"',
            'boutique' => 'data-template-identity="boutique-editorial"',
            'yoga' => 'data-template-identity="yoga-breath"',
            'functional' => 'data-template-identity="functional-grid"',
            'combat' => 'data-template-identity="combat-canvas"',
            'wellness' => 'data-template-identity="wellness-reserve"',
        ];

        foreach ($markers as $templateKey => $marker) {
            $package = $this->createWebsitePackage([
                'classes_enabled' => true,
            ]);

            $gym = $this->createPublishedWebsiteGym($package, [
                'subdomain' => $templateKey.'-studio',
                'name' => ucfirst($templateKey).' Studio',
                'settings' => [
                    'website' => [
                        'template_key' => $templateKey,
                    ],
                ],
            ]);

            MembershipPlan::factory()->create([
                'gym_id' => $gym->id,
                'name' => ucfirst($templateKey).' Plan',
                'price' => 55,
                'is_visible' => true,
                'is_active' => true,
            ]);

            $gymClass = GymClass::factory()->create([
                'gym_id' => $gym->id,
                'name' => ucfirst($templateKey).' Class',
                'is_visible' => true,
                'is_active' => true,
            ]);

            ClassSchedule::factory()->create([
                'gym_id' => $gym->id,
                'gym_class_id' => $gymClass->id,
                'starts_at' => now()->addDay()->setTime(9, 0),
                'ends_at' => now()->addDay()->setTime(10, 0),
                'status' => 'scheduled',
            ]);

            $this->get("http://{$templateKey}-studio.gyms.software/")
                ->assertOk()
                ->assertSee($marker, false);
        }
    }

    public function test_each_template_uses_template_specific_inner_page_markers(): void
    {
        $markers = [
            'strength' => [
                'classes' => 'data-page-identity="strength-classes-powerblock"',
                'memberships' => 'data-page-identity="strength-memberships-platform"',
                'contact' => 'data-page-identity="strength-contact-compound"',
            ],
            'boutique' => [
                'facilities' => 'data-page-identity="boutique-facilities-gallery"',
                'memberships' => 'data-page-identity="boutique-memberships-atelier"',
                'contact' => 'data-page-identity="boutique-contact-concierge"',
            ],
            'yoga' => [
                'classes' => 'data-page-identity="yoga-classes-flow"',
                'memberships' => 'data-page-identity="yoga-memberships-practice"',
                'contact' => 'data-page-identity="yoga-contact-sanctuary"',
            ],
            'functional' => [
                'classes' => 'data-page-identity="functional-classes-circuit"',
                'memberships' => 'data-page-identity="functional-memberships-lab"',
                'contact' => 'data-page-identity="functional-contact-huddle"',
            ],
            'combat' => [
                'classes' => 'data-page-identity="combat-classes-fightcard"',
                'memberships' => 'data-page-identity="combat-memberships-guard"',
                'contact' => 'data-page-identity="combat-contact-corner"',
            ],
            'wellness' => [
                'classes' => 'data-page-identity="wellness-classes-club"',
                'memberships' => 'data-page-identity="wellness-memberships-reserve"',
                'contact' => 'data-page-identity="wellness-contact-lounge"',
            ],
        ];

        foreach ($markers as $templateKey => $templateMarkers) {
            $package = $this->createWebsitePackage([
                'classes_enabled' => true,
            ]);

            $gym = $this->createPublishedWebsiteGym($package, [
                'subdomain' => $templateKey.'-pages',
                'name' => ucfirst($templateKey).' Pages',
                'email' => "{$templateKey}@pages.test",
                'phone' => '01234 567890',
                'address_line_1' => '10 High Street',
                'city' => 'Leeds',
                'postcode' => 'LS1 1AA',
                'country' => 'UK',
                'settings' => [
                    'website' => [
                        'template_key' => $templateKey,
                    ],
                ],
            ]);

            MembershipPlan::factory()->create([
                'gym_id' => $gym->id,
                'name' => ucfirst($templateKey).' Plan',
                'price' => 65,
                'is_visible' => true,
                'is_active' => true,
                'is_featured' => true,
                'badge_text' => 'Most Popular',
            ]);

            $gymClass = GymClass::factory()->create([
                'gym_id' => $gym->id,
                'name' => ucfirst($templateKey).' Class',
                'is_visible' => true,
                'is_active' => true,
            ]);

            ClassSchedule::factory()->create([
                'gym_id' => $gym->id,
                'gym_class_id' => $gymClass->id,
                'starts_at' => now()->addDay()->setTime(9, 0),
                'ends_at' => now()->addDay()->setTime(10, 0),
                'status' => 'scheduled',
                'location' => 'Studio One',
            ]);

            if ($templateKey === 'boutique') {
                $this->get("http://{$templateKey}-pages.gyms.software/facilities")
                    ->assertOk()
                    ->assertSee($templateMarkers['facilities'], false);
            }

            $this->get("http://{$templateKey}-pages.gyms.software/classes")
                ->assertOk()
                ->assertSee(
                    $templateKey === 'boutique'
                        ? 'data-page-identity="boutique-classes-performance"'
                        : $templateMarkers['classes'],
                    false
                );

            $this->get("http://{$templateKey}-pages.gyms.software/memberships")
                ->assertOk()
                ->assertSee($templateMarkers['memberships'], false)
                ->assertSee('data-featured-plan="most-popular"', false);

            $this->get("http://{$templateKey}-pages.gyms.software/contact")
                ->assertOk()
                ->assertSee($templateMarkers['contact'], false);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createPublishedWebsiteGym(GymPackage $package, array $attributes = []): Gym
    {
        $settings = array_replace_recursive([
            'website' => [
                'status' => 'published',
                'template_key' => 'strength',
                'pages' => [
                    'home' => ['enabled' => true],
                    'classes' => ['enabled' => true],
                    'memberships' => ['enabled' => true],
                    'contact' => ['enabled' => true],
                ],
            ],
            'package_assignment' => [
                'gym_package_id' => $package->id,
                'effective_package_id' => $package->id,
            ],
        ], (array) ($attributes['settings'] ?? []));

        unset($attributes['settings']);

        return Gym::factory()->create(array_replace([
            'subdomain' => 'websitegym',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Website Gym',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => $settings,
        ], $attributes));
    }

    /**
     * @param  array<string, bool>  $features
     */
    private function createWebsitePackage(array $features = []): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'website-gallery-'.str()->lower((string) str()->uuid()),
            'name' => 'Website Gallery',
            'description' => 'Website-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => array_merge([
                'website_enabled' => true,
            ], $features),
            'limits' => [],
        ]);
    }

    private function createPreOnboardingGymOwner(Gym $gym): User
    {
        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'approved_at' => now(),
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
        ]);
    }

    private function tenantNavigationFragment(string $html): string
    {
        $navStart = strpos($html, 'data-public-nav="tenant-website"');
        $this->assertNotFalse($navStart, 'Expected tenant website navigation to render.');

        $headerStart = strrpos(substr($html, 0, $navStart), '<header');
        $this->assertNotFalse($headerStart, 'Expected tenant website navigation header start.');

        $headerEnd = strpos($html, '</header>', $navStart);
        $this->assertNotFalse($headerEnd, 'Expected tenant website navigation header end.');

        return substr($html, $headerStart, $headerEnd + strlen('</header>') - $headerStart);
    }

    private function strengthBrandLogoOpeningTag(string $html, string $variant): string
    {
        $nav = $this->tenantNavigationFragment($html);
        $logoStart = strpos($nav, 'data-strength-brand-logo="'.$variant.'"');
        $this->assertNotFalse($logoStart, "Expected {$variant} strength logo marker to render.");

        $logoEnd = strpos($nav, '>', $logoStart);
        $this->assertNotFalse($logoEnd, "Expected {$variant} strength logo opening tag to close.");

        return substr($nav, $logoStart, $logoEnd - $logoStart);
    }
}
