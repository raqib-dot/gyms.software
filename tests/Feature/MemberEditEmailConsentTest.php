<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\User;
use App\Support\EmailConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The staff member edit page posts both email consent boxes on every save.
 * A save changes email consent only when staff changed a box, so the record
 * of when and where the member agreed survives, and a page opened before the
 * member opted out in the portal cannot opt them back in.
 */
class MemberEditEmailConsentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
    }

    public function test_saving_another_field_keeps_the_stored_consent_record(): void
    {
        [$owner, $member] = $this->createOwnerAndMember();

        $form = $this->actingAs($owner)->get(route('members.edit', $member))->viewData('memberEditPayload')['form'];
        $this->assertTrue($form['marketing_consent']);

        $this->actingAs($owner)->put(route('members.update', $member), $this->pagePost($member, $form, [
            'emergency_contact_name' => 'Sam Carter',
        ]))->assertRedirect();

        $member->refresh();
        $this->assertSame('Sam Carter', $member->emergency_contact_name);
        $this->assertTrue($member->notification_preferences['transactional_opt_in']);
        $this->assertTrue($member->notification_preferences['marketing_opt_in']);
        $this->assertSame('website_checkout', $member->notification_preferences['email_consent_source']);
        $this->assertSame('2026-01-10T09:00:00.000000Z', $member->notification_preferences['email_consent_collected_at']);
    }

    public function test_a_page_opened_before_the_member_opted_out_does_not_opt_them_back_in(): void
    {
        [$owner, $member] = $this->createOwnerAndMember();

        // Staff open the page while marketing emails are on.
        $form = $this->actingAs($owner)->get(route('members.edit', $member))->viewData('memberEditPayload')['form'];
        $this->assertTrue($form['marketing_consent']);

        // The member turns marketing updates and email notifications off in
        // the portal while the page is open (MemberProfileController::updatePreferences).
        $portal = EmailConsent::mergePreferences(
            existing: $member->notification_preferences,
            transactional: false,
            marketing: false,
            source: 'member_portal_profile',
        );
        $portal[EmailConsent::MEMBER_EMAIL_OPT_OUT] = true;
        $member->update(['notification_preferences' => $portal]);

        // Staff save an unrelated change with both boxes still ticked.
        $this->travelTo(now()->addMinutes(5));
        $this->actingAs($owner)->put(route('members.update', $member), $this->pagePost($member, $form, [
            'emergency_contact_name' => 'Alex Carter',
        ]))->assertRedirect();

        $member->refresh();
        $this->assertSame('Alex Carter', $member->emergency_contact_name);
        $this->assertFalse($member->notification_preferences['marketing_opt_in']);
        $this->assertFalse($member->notification_preferences['transactional_opt_in']);
        $this->assertSame('member_portal_profile', $member->notification_preferences['email_consent_source']);
        $this->assertSame($portal['email_consent_collected_at'], $member->notification_preferences['email_consent_collected_at']);
    }

    public function test_staff_changing_the_marketing_box_is_saved_and_dated(): void
    {
        $this->freezeTime();
        [$owner, $member] = $this->createOwnerAndMember();

        $form = $this->actingAs($owner)->get(route('members.edit', $member))->viewData('memberEditPayload')['form'];

        $this->actingAs($owner)->put(route('members.update', $member), $this->pagePost($member, $form, [
            'marketing_consent' => '0',
        ]))->assertRedirect();

        $member->refresh();
        $this->assertFalse($member->notification_preferences['marketing_opt_in']);
        $this->assertTrue($member->notification_preferences['transactional_opt_in']);
        $this->assertSame('admin_member_update', $member->notification_preferences['email_consent_source']);
        $this->assertSame(now()->toISOString(), $member->notification_preferences['email_consent_collected_at']);

        // Ticking it again on a freshly opened page turns marketing back on.
        $form = $this->actingAs($owner)->get(route('members.edit', $member))->viewData('memberEditPayload')['form'];
        $this->assertFalse($form['marketing_consent']);

        $this->actingAs($owner)->put(route('members.update', $member), $this->pagePost($member, $form, [
            'marketing_consent' => '1',
        ]))->assertRedirect();

        $this->assertTrue($member->fresh()->notification_preferences['marketing_opt_in']);
    }

    public function test_a_post_without_the_shown_values_changes_consent_only_when_it_differs_from_the_record(): void
    {
        [$owner, $member] = $this->createOwnerAndMember();

        $base = [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'transactional_consent' => '1',
        ];

        $this->actingAs($owner)->put(route('members.update', $member), $base + ['marketing_consent' => '1'])->assertRedirect();
        $this->assertSame('website_checkout', $member->fresh()->notification_preferences['email_consent_source']);

        $this->actingAs($owner)->put(route('members.update', $member), $base + ['marketing_consent' => '0'])->assertRedirect();
        $member->refresh();
        $this->assertFalse($member->notification_preferences['marketing_opt_in']);
        $this->assertSame('admin_member_update', $member->notification_preferences['email_consent_source']);
    }

    public function test_the_page_posts_what_each_email_box_showed(): void
    {
        $app = (string) file_get_contents(resource_path('js/members-edit/MemberEditApp.jsx'));

        $this->assertStringContainsString("data.append('transactional_consent_shown', payload?.form?.transactional_consent ? '1' : '0');", $app);
        $this->assertStringContainsString("data.append('marketing_consent_shown', payload?.form?.marketing_consent ? '1' : '0');", $app);
    }

    /**
     * What MemberEditApp.jsx posts: each consent box as it stands now, and as
     * the page showed it when it opened.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function pagePost(User $member, array $form, array $changes = []): array
    {
        return array_merge([
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'phone' => $member->phone,
            'sms_consent_given' => $form['sms_consent_given'] ? '1' : '0',
            'sms_consent_shown' => $form['sms_consent_given'] ? '1' : '0',
            'transactional_consent' => '1',
            'transactional_consent_shown' => $form['transactional_consent'] ? '1' : '0',
            'marketing_consent' => $form['marketing_consent'] ? '1' : '0',
            'marketing_consent_shown' => $form['marketing_consent'] ? '1' : '0',
        ], $changes);
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function createOwnerAndMember(): array
    {
        $gym = Gym::factory()->subscribed()->create();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'notification_preferences' => [
                'transactional_opt_in' => true,
                'marketing_opt_in' => true,
                'email_consent_source' => 'website_checkout',
                'email_consent_collected_at' => '2026-01-10T09:00:00.000000Z',
            ],
        ]);

        return [$owner, $member];
    }
}
