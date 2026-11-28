<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SidebarNavigationVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function ownerSidebarNav(string $html): array
    {
        $this->assertSame(
            1,
            preg_match('/<script[^>]*id="owner-sidebar-nav-props"[^>]*>(.*?)<\/script>/s', $html, $matches),
            'Owner sidebar nav JSON payload not found in page.'
        );

        $nav = json_decode(html_entity_decode($matches[1]), true);
        $this->assertIsArray($nav);

        return $nav;
    }

    /**
     * @return list<string>
     */
    private function sectionHrefs(array $nav, string $key): array
    {
        foreach ($nav as $section) {
            if (($section['key'] ?? null) === $key) {
                return array_map(
                    static fn (array $item): string => $item['href'] ?? '',
                    $section['items'] ?? []
                );
            }
        }

        $this->fail("Sidebar section [{$key}] not found in the owner nav payload.");
    }

    #[Test]
    public function software_admin_dashboard_renders_admin_sidebar_navigation(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get('/dashboard');

        $response->assertOk();
        $response->assertSee('id="sidebar"', false);
        $response->assertSee('All Gyms');
        $response->assertSee('System Settings');
        $response->assertSee('Login Attempts');
        $response->assertSeeTextInOrder([
            'MAIN',
            'Dashboard',
            'Support Tickets',
            'GYMS',
            'All Gyms',
            'All Users',
            'New Gyms',
            'Awaiting Onboarding',
            'Awaiting Approval',
            'BILLING',
            'Gym Packages',
            'Addons',
            'Email Packages',
            'SMS Packages',
            'Platform Billing',
            'SHOP',
            'Hardware',
            'Orders',
            'REACH',
            'Conversations',
            'Campaigns',
            'Automations',
            'Templates',
            'Push Notifications',
            'Send Email',
            'Send SMS',
            'REPORTS',
            'System Reports',
            'Revenue Reports',
            'Server Reports',
            'Error Reports',
            'INFRASTRUCTURE',
            'Server Nodes',
            'Sync Queue',
            'Login Attempts',
            'Email History',
            'Email Queue',
            'SETTINGS',
            'System Settings',
            'Integrations',
        ]);
    }

    #[Test]
    public function admin_shell_uses_large_breakpoint_for_persistent_sidebar_layout(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get('/dashboard');

        $response->assertOk();

        $html = (string) $response->getContent();

        // The topbar toggle buttons now render client-side in the React
        // app-header island, so only the server-rendered sidebar shell and
        // overlay can be asserted here.
        // The class list may carry more classes after app-sidebar.
        $this->assertMatchesRegularExpression('/<aside class="app-sidebar[ "]/', $html);
        $this->assertStringContainsString('z-40 lg:hidden hidden', $html);
        $this->assertStringContainsString('@media (min-width: 1024px)', $html);
        $this->assertStringNotContainsString('sm:translate-x-0 sm:transition-none', $html);
        $this->assertStringNotContainsString('z-40 sm:hidden hidden', $html);
        $this->assertStringNotContainsString('hover:bg-neutral-50 sm:hidden', $html);
        $this->assertStringNotContainsString('hover:bg-neutral-50 sm:inline-flex', $html);
        $this->assertStringNotContainsString('@media (min-width: 640px)', $html);
    }

    #[Test]
    public function gym_owner_with_active_plan_renders_owner_sidebar_navigation(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'OWNER-NAV',
            'name' => 'Owner Nav Package',
            'description' => 'Package used to verify owner sidebar navigation',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk_pos_enabled' => true,
                'reports_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'reach_enabled' => true,
                'website_enabled' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get('/settings/gym');

        $response->assertOk();
        $response->assertSee('id="sidebar"', false);
        $response->assertSee('Monitoring');
        $response->assertSee('All Members');
        $response->assertSee('Conversations');
        $response->assertSee('Push Notifications');
        $response->assertSee('Reports');
        $response->assertSee('Hardware');
        $response->assertSee('Email Credits');
        $response->assertSee('SMS Credits');
        $response->assertSee('Settings');
        $response->assertSee('Integrations');
        $response->assertSee('GoCardless');
        $response->assertSee('Terminals');
        $response->assertSee('Website');
        $response->assertSee('Member Support');
        $response->assertSee('Feedback');
        $response->assertDontSee('Help Centre');
        $response->assertDontSee('Help & Guides');
        $response->assertDontSee('/help-centre', false);
        $response->assertSeeTextInOrder([
            'Main',
            'Dashboard',
            'Monitoring',
            'Members',
            'All Members',
            'Staff',
            'Classes',
            'Classes',
            'Trainers',
            'Schedule',
            'Finance',
            'Plans',
            'Payments',
            'GoCardless',
            'Communications',
            'Conversations',
            'Campaigns',
            'Automations',
            'Templates',
            'Push Notifications',
            'Reports',
            'Reports',
            'Website',
            'Website Editor',
            'Classic Editor',
            'Preview Website',
            'Terminals',
            'Terminals',
            'Kiosk App Download',
            'Shop',
            'Hardware',
            'Email Credits',
            'SMS Credits',
            'Gym Settings',
            'Overview',
            'General',
            'Member Payments',
            'Notifications',
            // Labels with an ampersand (Access & Security, Data & Maintenance,
            // Plan & Subscription) are JSON-escaped as & in the island
            // payload, so ordered-text matching can't see them; the href
            // assertions below pin them instead.
            'Localization',
            'Integrations',
            'Platform',
            'Support',
            'Member Support',
            'Feedback',
        ]);
        // The owner sidebar is a React island, so link targets live in the JSON
        // props payload rather than in server-rendered anchors.
        $nav = $this->ownerSidebarNav($response->getContent());

        $this->assertContains(route('dashboard.monitoring'), $this->sectionHrefs($nav, 'main'));
        $this->assertContains(route('settings.staff'), $this->sectionHrefs($nav, 'members'));
        $this->assertContains(url('/reach/conversations'), $this->sectionHrefs($nav, 'communication'));

        // Direct Debit member management sits with the rest of the money work.
        $this->assertSame([
            route('memberships.index'),
            route('payments.index'),
            route('gym.payments.gocardless-members.index'),
        ], $this->sectionHrefs($nav, 'finance'));

        // The preview is the public site without the dashboard, so only it
        // opens in a new tab.
        $this->assertSame([
            route('settings.website'),
            route('settings.website.classic'),
            route('settings.website.preview'),
        ], $this->sectionHrefs($nav, 'website'));
        $websiteSection = collect($nav)->firstWhere('key', 'website');
        $this->assertSame(
            ['Website Editor', 'Classic Editor', 'Preview Website'],
            array_column($websiteSection['items'], 'label'),
        );
        $this->assertSame(
            [false, false, true],
            array_map(fn (array $item): bool => (bool) ($item['newTab'] ?? false), $websiteSection['items']),
        );

        // Pairing a terminal and downloading its app share one section.
        $this->assertSame([
            route('settings.kiosk.links.index'),
            route('kiosk-app.index'),
        ], $this->sectionHrefs($nav, 'terminals'));

        $this->assertSame([
            route('addons.hardware.index'),
            route('addons.email.index'),
            route('addons.sms.index'),
        ], $this->sectionHrefs($nav, 'addons'));

        // Gym Settings is flat — no "More settings" drawer — and mirrors the
        // tab strip on the settings pages themselves.
        $this->assertSame([
            route('settings.index'),
            route('settings.gym'),
            route('settings.payments'),
            route('settings.notifications'),
            route('settings.access'),
            route('settings.localization'),
            route('settings.integrations'),
            route('settings.database-cleanup'),
        ], $this->sectionHrefs($nav, 'settings'));

        // The platform subscription lives in its own section.
        $this->assertSame([route('settings.billing')], $this->sectionHrefs($nav, 'platform'));

        $this->assertSame([
            route('gym.support.members.index'),
            route('feedback.index'),
            route('support-tickets.index'),
        ], $this->sectionHrefs($nav, 'support'));

        $response->assertDontSee(route('settings.integrations').'#access-control-integrations', false);

        $settingsHub = $this->actingAs($owner)->get(route('settings.index'));

        $settingsHub->assertOk();
        $settingsHub->assertSee('Gym Settings');
        $settingsHub->assertDontSee('Templates, content overrides, and publish state');
        $settingsHub->assertDontSee('Terminal links and per-terminal behavior');
        $settingsHub->assertDontSee('Manage staff members and roles');
        $settingsHub->assertDontSee('Kiosk POS setup and licenses');
    }

    #[Test]
    public function gym_owner_without_a_current_plan_gets_the_trimmed_sidebar_navigation(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'none',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get('/dashboard');

        $response->assertOk();

        $nav = $this->ownerSidebarNav($response->getContent());

        $this->assertSame(
            ['main', 'settings', 'support'],
            array_column($nav, 'key')
        );
        $this->assertSame(
            [route('dashboard'), route('dashboard.monitoring')],
            $this->sectionHrefs($nav, 'main')
        );
        $this->assertSame([url('/settings')], $this->sectionHrefs($nav, 'settings'));
        $this->assertSame(
            [route('gym.support.members.index'), route('feedback.index')],
            $this->sectionHrefs($nav, 'support')
        );
    }

    #[Test]
    public function onboarding_gym_owner_only_gets_the_signup_flow_sidebar_navigation(): void
    {
        $gym = Gym::factory()->create();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
        ]);

        $response = $this->actingAs($owner)->get(route('owner.onboarding.show'));

        $response->assertOk();

        $nav = $this->ownerSidebarNav($response->getContent());

        $this->assertSame(['main', 'communication'], array_column($nav, 'key'));
        $this->assertSame([route('dashboard')], $this->sectionHrefs($nav, 'main'));
        $this->assertSame(
            [route('support-tickets.index'), route('gym.support.members.index')],
            $this->sectionHrefs($nav, 'communication')
        );
    }
}
