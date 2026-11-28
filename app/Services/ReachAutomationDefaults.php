<?php

namespace App\Services;

use App\Models\EmailLog;
use App\Models\ReachAutomation;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use Illuminate\Support\Collection;

class ReachAutomationDefaults
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        return [
            EmailLog::TYPE_GYM_WELCOME => [
                'name' => 'Gym welcome email',
                'description' => 'Sent when a software admin sends the welcome email from the gym onboarding screen.',
                'channel' => ReachAutomation::CHANNEL_EMAIL,
                'trigger_event' => 'gym_onboarded',
                'trigger_label' => 'Gym onboarded',
                'is_wired' => true,
                'enabled' => true,
                'status' => ReachAutomation::STATUS_ACTIVE,
            ],
            EmailLog::TYPE_SIGNUP_FORM => [
                'name' => 'Signup form link',
                'description' => 'Sent when a software admin sends the signup form link from the gym onboarding screen.',
                'channel' => ReachAutomation::CHANNEL_BOTH,
                'trigger_event' => 'signup_form_requested',
                'trigger_label' => 'Form submitted',
                'is_wired' => true,
                'enabled' => true,
                'status' => ReachAutomation::STATUS_ACTIVE,
            ],
            EmailLog::TYPE_ONBOARDING_REMINDER => [
                'name' => 'Onboarding reminder',
                'description' => 'Reserved for future automated reminders during onboarding.',
                'channel' => ReachAutomation::CHANNEL_EMAIL,
                'trigger_event' => 'onboarding_not_completed',
                'trigger_label' => 'Onboarding not completed',
                'is_wired' => false,
                'enabled' => false,
                'status' => ReachAutomation::STATUS_DRAFT,
            ],
            'registration_otp' => [
                'name' => 'Registration OTP',
                'description' => 'Template for registration verification code messages.',
                'channel' => ReachAutomation::CHANNEL_BOTH,
                'trigger_event' => 'registration_attempt',
                'trigger_label' => 'Registration attempt',
                'is_wired' => false,
                'enabled' => false,
                'status' => ReachAutomation::STATUS_DRAFT,
            ],
            'registration_callback_success' => [
                'name' => 'Registration callback success',
                'description' => 'Template for successful registration callback confirmations.',
                'channel' => ReachAutomation::CHANNEL_EMAIL,
                'trigger_event' => 'registration_successful',
                'trigger_label' => 'Registration successful',
                'is_wired' => false,
                'enabled' => false,
                'status' => ReachAutomation::STATUS_DRAFT,
            ],
            'registration_callback_failure' => [
                'name' => 'Registration callback failure',
                'description' => 'Template for failed registration callback notifications.',
                'channel' => ReachAutomation::CHANNEL_EMAIL,
                'trigger_event' => 'registration_failed',
                'trigger_label' => 'Registration failed',
                'is_wired' => false,
                'enabled' => false,
                'status' => ReachAutomation::STATUS_DRAFT,
            ],
            'cluster_heartbeat_alert' => [
                'name' => 'Cluster heartbeat alert',
                'description' => 'Template for cluster heartbeat warning and recovery notices.',
                'channel' => ReachAutomation::CHANNEL_EMAIL,
                'trigger_event' => 'cluster_alert',
                'trigger_label' => 'Cluster alert',
                'is_wired' => false,
                'enabled' => false,
                'status' => ReachAutomation::STATUS_DRAFT,
            ],
            'membership_activated' => [
                'name' => 'Membership activated',
                'description' => 'Template for membership and trial activation confirmations.',
                'channel' => ReachAutomation::CHANNEL_EMAIL,
                'trigger_event' => 'membership_activated',
                'trigger_label' => 'Membership activated',
                'is_wired' => false,
                'enabled' => false,
                'status' => ReachAutomation::STATUS_DRAFT,
            ],
        ];
    }

    /**
     * @return Collection<int, ReachAutomation>
     */
    public function ensureSystemAutomations(?int $creatorUserId = null): Collection
    {
        $templateIdsByKey = $this->ensurePlatformEmailTemplates($creatorUserId);
        $definitions = $this->definitions();
        $automations = collect();

        foreach ($definitions as $key => $definition) {
            $setting = ReachAutomationSetting::query()
                ->withoutGlobalScope('gym')
                ->whereNull('gym_id')
                ->where('automation_key', $key)
                ->first();

            $automation = ReachAutomation::query()
                ->withTrashed()
                ->where('key', $key)
                ->first();

            if (! $automation) {
                $automation = new ReachAutomation(['key' => $key]);
                $automation->created_by_user_id = $creatorUserId;
                $automation->enabled = (bool) ($setting?->enabled ?? $definition['enabled']);
                $automation->status = (string) ($definition['status'] ?? ReachAutomation::STATUS_DRAFT);
            } elseif ($automation->trashed()) {
                $automation->restore();
            }

            $templateId = $automation->email_template_id
                ?: $setting?->reach_email_template_id
                ?: ($templateIdsByKey[$key] ?? null);

            $automation->fill([
                'name' => (string) $definition['name'],
                'description' => (string) $definition['description'],
                'channel' => (string) $definition['channel'],
                'trigger_event' => (string) $definition['trigger_event'],
                'email_template_id' => $templateId,
                'is_system' => true,
                'is_wired' => (bool) $definition['is_wired'],
            ]);

            if ($automation->exists) {
                $automation->updated_by_user_id = $creatorUserId ?: $automation->updated_by_user_id;
            }

            $automation->save();
            $this->syncLegacySetting($automation);

            $automations->push($automation->fresh(['emailTemplate', 'smsTemplate']));
        }

        return $automations;
    }

    public function syncLegacySetting(ReachAutomation $automation): void
    {
        if (! $automation->is_system) {
            return;
        }

        ReachAutomationSetting::query()
            ->withoutGlobalScope('gym')
            ->updateOrCreate(
                ['gym_id' => null, 'automation_key' => $automation->key],
                [
                    'enabled' => (bool) $automation->enabled,
                    'reach_email_template_id' => $automation->email_template_id,
                ],
            );
    }

    /**
     * @return array<string, int>
     */
    private function ensurePlatformEmailTemplates(?int $creatorUserId): array
    {
        $idsByKey = [];

        foreach (ReachEmailTemplateLibrary::adminAutomationTemplates() as $definition) {
            $template = $this->syncPlatformAutomationTemplate($definition, $creatorUserId);
            $idsByKey[(string) $definition['automation_key']] = (int) $template->id;
        }

        return $idsByKey;
    }

    /**
     * @param  array{automation_key:string,name:string,subject:string,html:string}  $definition
     */
    private function syncPlatformAutomationTemplate(array $definition, ?int $creatorUserId): ReachEmailTemplate
    {
        $matchingTemplates = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->whereIn('name', ReachEmailTemplateLibrary::templateNameVariants((string) $definition['name']))
            ->orderBy('id')
            ->get();

        $template = $matchingTemplates->firstWhere('name', $definition['name']) ?? $matchingTemplates->first();
        $needsBlockUpgrade = $template instanceof ReachEmailTemplate
            && ReachEmailTemplateLibrary::defaultTemplateNeedsBlockUpgrade(
                $template->gym_id,
                trim((string) ($template->name ?? '')),
                (string) ($template->html ?? ''),
            );

        if (! $template) {
            return ReachEmailTemplate::query()
                ->withoutGlobalScope('gym')
                ->create([
                    'gym_id' => null,
                    'name' => $definition['name'],
                    'subject' => $definition['subject'],
                    'editor_state_json' => null,
                    'html' => $definition['html'],
                    'created_by_user_id' => $creatorUserId,
                ]);
        }

        $updates = [];

        if ((string) $template->name !== (string) $definition['name']) {
            $updates['name'] = $definition['name'];
        }

        if (trim((string) ($template->subject ?? '')) === '') {
            $updates['subject'] = $definition['subject'];
        }

        if ($template->editor_state_json === null || $needsBlockUpgrade) {
            $updates['subject'] = $definition['subject'];
            $updates['html'] = $definition['html'];

            if ($needsBlockUpgrade) {
                $updates['editor_state_json'] = null;
            }
        }

        if ($updates !== []) {
            $template->update($updates);
        }

        return $template;
    }
}
