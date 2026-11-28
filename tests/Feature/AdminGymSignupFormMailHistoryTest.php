<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminGymSignupFormMailHistoryTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function signup_form_send_logs_a_single_mail_history_entry_for_the_notification_path(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('queue.default', 'database');
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');
        app(MailManager::class)->forgetMailers();

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create(['name' => 'Alpha Gym']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@example.com',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.gyms.onboarding', $gym))
            ->post(route('admin.gyms.send-signup-form', $gym))
            ->assertRedirect(route('admin.gyms.onboarding', $gym));

        Artisan::call('queue:work', [
            '--once' => true,
            '--queue' => 'default',
        ]);

        $subject = 'Action required: complete your ' . $gym->name . ' setup';

        $logs = EmailLog::query()
            ->where('gym_id', $gym->id)
            ->where('recipient_email', $owner->email)
            ->where('subject', $subject)
            ->orderBy('id')
            ->get();

        $this->assertCount(1, $logs);

        $log = $logs->first();
        $this->assertNotNull($log);
        $this->assertSame(EmailLog::TYPE_SIGNUP_FORM, $log->email_type);
        $this->assertSame(EmailLog::SOURCE_NOTIFICATION, $log->source_type);
        $this->assertSame(EmailLog::STATUS_SENT, $log->status);
    }
}
