<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\BuildsPaginationWindow;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Tests\TestCase;

/**
 * The admin gym and user lists must survive odd query strings: a page past
 * the end, and a search box sent as an array.
 */
class AdminListQueryInputTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    public function test_page_window_stays_small_for_a_page_far_past_the_end(): void
    {
        $builder = new class
        {
            use BuildsPaginationWindow;

            public function window(LengthAwarePaginator $paginator): array
            {
                return $this->paginationWindow($paginator);
            }
        };

        $farPastTheEnd = new LengthAwarePaginator([], 11, 25, 3000000, ['path' => '/admin/gyms']);
        $before = memory_get_usage();
        $pages = $builder->window($farPastTheEnd);

        $this->assertSame([1], array_column($pages, 'page'));
        $this->assertFalse($pages[0]['current']);
        $this->assertLessThan(5 * 1024 * 1024, memory_get_usage() - $before);

        $middle = new LengthAwarePaginator([], 250, 25, 5, ['path' => '/admin/gyms']);
        $this->assertSame([3, 4, 5, 6, 7], array_column($builder->window($middle), 'page'));
        $this->assertSame([false, false, true, false, false], array_column($builder->window($middle), 'current'));

        $empty = new LengthAwarePaginator([], 0, 25, 1, ['path' => '/admin/gyms']);
        $this->assertSame([1], array_column($builder->window($empty), 'page'));
    }

    public function test_gyms_list_does_not_build_a_link_per_missing_page(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        Gym::factory()->create(['subscription_status' => 'active']);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.gyms.index', ['page' => 999]))
            ->assertOk();

        $this->assertSame(1, $response->json('pagination.lastPage'));
        $this->assertLessThanOrEqual(5, count($response->json('pagination.pages')));
    }

    public function test_other_admin_lists_do_not_build_a_link_per_missing_page(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        Gym::factory()->create(['subscription_status' => 'trial', 'created_at' => now()]);

        foreach ([
            route('admin.gyms.new', ['page' => 999]),
            route('admin.users.index', ['page' => 999]),
            route('admin.users.awaiting-approval', ['page' => 999]),
        ] as $url) {
            $this->actingAs($admin)
                ->get($url)
                ->assertOk()
                ->assertDontSee('page=500', false);
        }
    }

    public function test_array_search_does_not_break_the_admin_lists(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        Gym::factory()->create(['subscription_status' => 'active']);

        $this->actingAs($admin)
            ->getJson('/api/super-admin/users?search[]=x')
            ->assertOk();

        foreach ([
            '/admin/gyms?search[]=x',
            '/admin/gyms/new?search[]=x',
            '/admin/gyms/awaiting-onboarding?search[]=x',
            '/admin/users?search[]=x',
            '/admin/users/awaiting-approval?search[]=x',
            '/admin/users/awaiting-approval?q[]=x',
        ] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
    }

    public function test_array_filters_do_not_break_any_admin_list(): void
    {
        // Every filter these lists read, sent as ?key[]=x. Each of these URLs
        // used to answer with a 500 ("Array to string conversion").
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        Gym::factory()->create(['subscription_status' => 'active']);

        foreach ([
            '/admin/billing/gocardless/webhooks?environment[]=x&event_type[]=x&status[]=x',
            '/admin/cluster-sync-jobs?direction[]=x&status[]=x&from[]=x&to[]=x&q[]=x',
            '/admin/cluster-sync-jobs/data?direction[]=x&status[]=x&from[]=x&to[]=x&q[]=x',
            '/admin/email-packages?assigned[]=x&billing[]=x&direction[]=x&quota[]=x&search[]=x&sort[]=x&status[]=x',
            '/admin/email-packages/chart?range[]=x',
            '/admin/email-packages/data?assigned[]=x&billing[]=x&direction[]=x&quota[]=x&search[]=x&sort[]=x&status[]=x',
            '/admin/email-packages/gym-search?q[]=x',
            '/admin/enquiries?assignee[]=x&from[]=x&priority[]=x&search[]=x&status[]=x&to[]=x',
            '/admin/enquiries/data?assignee[]=x&from[]=x&priority[]=x&search[]=x&status[]=x&to[]=x',
            '/admin/enquiries/export?assignee[]=x&from[]=x&priority[]=x&search[]=x&status[]=x&to[]=x',
            '/admin/gyms?custom_domain[]=x&plan[]=x&region[]=x&server[]=x&status[]=x&subscription[]=x',
            '/admin/gyms/awaiting-onboarding?date_range[]=x&sort[]=x&status[]=x',
            '/admin/gyms/new?plan[]=x&region[]=x&sort[]=x&status[]=x',
            '/admin/login-attempts?date_from[]=x&date_to[]=x&email[]=x&ip[]=x&method[]=x&search[]=x&status[]=x&type[]=x',
            '/admin/login-attempts/data?date_from[]=x&date_to[]=x&email[]=x&ip[]=x&method[]=x&search[]=x&status[]=x&type[]=x',
            '/admin/login-attempts/export?date_from[]=x&date_to[]=x&email[]=x&ip[]=x&method[]=x&search[]=x&status[]=x&type[]=x',
            '/admin/mail-history?date_from[]=x&date_to[]=x&dir[]=x&email_type[]=x&recipient_email[]=x&search[]=x&sender_email[]=x&sort[]=x&source_type[]=x&status[]=x',
            '/admin/mail-history/data?date_from[]=x&date_to[]=x&dir[]=x&email_type[]=x&recipient_email[]=x&search[]=x&sender_email[]=x&sort[]=x&source_type[]=x&status[]=x',
            '/admin/mail-history/export?date_from[]=x&date_to[]=x&dir[]=x&email_type[]=x&recipient_email[]=x&search[]=x&sender_email[]=x&sort[]=x&source_type[]=x&status[]=x',
            '/admin/mail-queue?date_from[]=x&date_to[]=x&queue[]=x&search[]=x&state[]=x',
            '/admin/mail-queue/data?date_from[]=x&date_to[]=x&queue[]=x&search[]=x&state[]=x',
            '/admin/packages?billing_interval[]=x&package_type[]=x&search[]=x&status[]=x&visibility[]=x',
            '/admin/reach/automations?automation[]=x&channel[]=x&date_from[]=x&date_to[]=x&search[]=x&status[]=x',
            '/admin/reach/automations/activity?automation[]=x&channel[]=x&search[]=x&status[]=x',
            '/admin/reach/automations/activity/data?automation[]=x&channel[]=x&search[]=x&status[]=x',
            '/admin/reach/automations/data?automation[]=x&channel[]=x&date_from[]=x&date_to[]=x&search[]=x&status[]=x',
            '/admin/reach/campaigns?audience[]=x&date_from[]=x&date_to[]=x&search[]=x&status[]=x&type[]=x',
            '/admin/reach/campaigns/data?audience[]=x&date_from[]=x&date_to[]=x&search[]=x&status[]=x&type[]=x',
            '/admin/reach/conversations?folder[]=x&q[]=x',
            '/admin/reach/send-email/users/search?q[]=x',
            '/admin/reach/sms/users/search?q[]=x',
            '/admin/reports?granularity[]=x&revenue_month[]=x',
            '/admin/reports/data?granularity[]=x&revenue_month[]=x',
            '/admin/reports/errors?node[]=x',
            '/admin/reports/errors/data?node[]=x',
            '/admin/reports/errors/export?file[]=x&node[]=x',
            '/admin/reports/errors/file?file[]=x&node[]=x',
            '/admin/reports/export?granularity[]=x&revenue_month[]=x',
            '/admin/reports/gyms?compare[]=x&node[]=x&range[]=x&region[]=x&search[]=x&sort[]=x&status[]=x',
            '/admin/reports/gyms/data?compare[]=x&node[]=x&range[]=x&region[]=x&search[]=x&sort[]=x&status[]=x',
            '/admin/reports/gyms/export?compare[]=x&node[]=x&range[]=x&region[]=x&search[]=x&sort[]=x&status[]=x',
            '/admin/reports/revenue?compare[]=x&currency[]=x&group[]=x',
            '/admin/reports/revenue/data?compare[]=x&currency[]=x&group[]=x',
            '/admin/reports/revenue/export?compare[]=x&currency[]=x&group[]=x',
            '/admin/reports/schedules?report_key[]=x',
            '/admin/reports/users?range[]=x&role[]=x&sort[]=x&status[]=x',
            '/admin/reports/users/data?range[]=x&role[]=x&sort[]=x&status[]=x',
            '/admin/reports/users/export?range[]=x&role[]=x&sort[]=x&status[]=x',
            '/admin/servers/launches?dir[]=x&q[]=x&server[]=x',
            '/admin/servers/launches/data?dir[]=x&q[]=x&server[]=x',
            '/admin/servers/launches/export?dir[]=x&q[]=x&server[]=x',
            '/admin/settings?tab[]=x',
            '/admin/settings/email/template?key[]=x',
            '/admin/settings/localization/export?locale[]=x',
            '/admin/settings/sms/template?uuid[]=x',
            '/admin/sms-packages?direction[]=x&search[]=x&sort[]=x&status[]=x',
            '/admin/sms-packages/data?direction[]=x&search[]=x&sort[]=x&status[]=x',
            '/admin/support/tickets?assignee[]=x&from[]=x&to[]=x&priority[]=x&productArea[]=x&product_area[]=x&search[]=x&status[]=x',
            '/admin/users?gym_id[]=x&role[]=x&sort[]=x&status[]=x',
            '/admin/users/awaiting-approval?gym_id[]=x&risk[]=x&role[]=x&sort[]=x&status[]=x',
            '/api/super-admin/approvals?gym_id[]=x&risk[]=x&role[]=x&sort[]=x&status[]=x',
            '/api/super-admin/approvals/export?risk[]=x&role[]=x&sort[]=x&status[]=x',
            '/api/super-admin/gyms/awaiting-onboarding?activity[]=x&billing_status[]=x&date_from[]=x&date_to[]=x&domain_status[]=x&plan[]=x&sort[]=x&status[]=x',
            '/api/super-admin/gyms/awaiting-onboarding/export?activity[]=x&billing_status[]=x&domain_status[]=x&plan[]=x&sort[]=x&status[]=x',
            '/api/super-admin/search?q[]=x',
            '/api/super-admin/support-centre?assignee[]=x&from[]=x&to[]=x&priority[]=x&productArea[]=x&product_area[]=x&search[]=x&status[]=x',
            '/api/super-admin/top-gyms?period[]=x&sort[]=x',
            '/api/super-admin/users?direction[]=x&role[]=x&sort[]=x&status[]=x',
            '/api/super-admin/users/export?direction[]=x&role[]=x&sort[]=x&status[]=x',
        ] as $url) {
            $status = $this->actingAs($admin)->get($url)->getStatusCode();

            $this->assertLessThan(500, $status, "{$url} answered {$status}");
        }
    }

    public function test_a_date_that_is_not_a_date_does_not_break_the_reach_lists(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        foreach ([
            '/admin/reach/automations/data?date_from=abc&date_to=not-a-date',
            '/admin/reach/campaigns/data?date_from=abc&date_to=not-a-date',
        ] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
    }

    public function test_plain_filters_still_filter_the_users_api(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        User::factory()->member()->create(['email' => 'member.only@example.test']);

        $emails = collect($this->actingAs($admin)
            ->getJson('/api/super-admin/users?role=software_admin')
            ->assertOk()
            ->json('data'))->pluck('email')->all();

        $this->assertContains($admin->email, $emails);
        $this->assertNotContains('member.only@example.test', $emails);
    }

    public function test_array_role_and_gym_filters_are_ignored_on_the_users_page(): void
    {
        // ?role[]=member used to filter by 'member' (where() took the first
        // element). Like every other filter here, an array now counts as not sent.
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['subscription_status' => 'active']);
        User::factory()->member()->create(['gym_id' => $gym->id]);

        $everyone = $this->actingAs($admin)->get('/admin/users?per_page=100')
            ->assertOk()->viewData('adminUsersPayload')['table']['total'];

        foreach (['/admin/users?per_page=100&role[]=member', '/admin/users?per_page=100&gym_id[]='.$gym->id] as $url) {
            $payload = $this->actingAs($admin)->get($url)->assertOk()->viewData('adminUsersPayload');

            $this->assertSame($everyone, $payload['table']['total'], $url);
        }

        $members = $this->actingAs($admin)->get('/admin/users?per_page=100&role=member')
            ->assertOk()->viewData('adminUsersPayload')['table']['total'];
        $this->assertSame(1, $members);
        $this->assertGreaterThan($members, $everyone);
    }

    public function test_plain_search_still_filters_the_users_api(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null, 'name' => 'Admin Person']);
        User::factory()->create(['name' => 'Zebedee Findable', 'email' => 'zebedee@example.test']);
        User::factory()->create(['name' => 'Someone Else', 'email' => 'else@example.test']);

        $response = $this->actingAs($admin)
            ->getJson('/api/super-admin/users?search=Zebedee')
            ->assertOk();

        $this->assertSame(['zebedee@example.test'], collect($response->json('data'))->pluck('email')->all());
    }
}
