<?php

namespace App\Support;

use App\Models\EmailLog;
use Illuminate\Support\Collection;

class ReachAutomationWorkspacePayload
{
    /**
     * @param  Collection<int, object>  $templates
     * @param  Collection<string, object>  $settings
     * @param  Collection<int, EmailLog>  $recentEmailLogs
     * @param  array<string, array<string, int|string>>  $stats
     * @param  array<string, array<string, mixed>>  $automationDefs
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public static function make(
        Collection $templates,
        Collection $settings,
        Collection $recentEmailLogs,
        array $stats,
        array $automationDefs,
        array $options
    ): array {
        $scope = (string) ($options['scope'] ?? 'owner');
        $templateEditRouteName = (string) ($options['templateEditRouteName'] ?? 'reach.templates.edit');
        $templatesRoute = (string) ($options['templatesRoute'] ?? '#');
        $updateRoute = (string) ($options['updateRoute'] ?? '#');
        $csrfToken = (string) ($options['csrfToken'] ?? csrf_token());
        $enabledDefaultResolver = $options['enabledDefaultResolver'] ?? null;

        $templatePayload = self::templates($templates, $templateEditRouteName);
        $workflows = collect($automationDefs)
            ->map(function (array $definition, string $key) use ($templates, $settings, $stats, $enabledDefaultResolver, $templateEditRouteName): array {
                $setting = $settings->get($key);
                $selectedTemplate = $templates->firstWhere('id', $setting?->reach_email_template_id);
                $enabledDefault = is_callable($enabledDefaultResolver)
                    ? (bool) $enabledDefaultResolver($key, $definition)
                    : false;
                $enabled = (bool) ($setting?->enabled ?? $enabledDefault);
                $channels = self::channelsFor($key, $definition);
                $performance = self::performanceFor($stats[$key] ?? []);

                return [
                    'key' => $key,
                    'title' => (string) ($definition['title'] ?? self::labelFromKey($key)),
                    'description' => (string) ($definition['description'] ?? ''),
                    'channels' => $channels,
                    'status' => $enabled ? 'active' : 'paused',
                    'enabled' => $enabled,
                    'trigger' => (string) ($definition['trigger'] ?? self::triggerFor($key)),
                    'performance' => $performance,
                    'selectedTemplateUuid' => (string) ($selectedTemplate?->uuid ?? ''),
                    'selectedTemplateName' => (string) ($selectedTemplate?->name ?? 'No template selected'),
                    'selectedTemplateSubject' => (string) ($selectedTemplate?->subject ?? ''),
                    'selectedTemplateEditUrl' => $selectedTemplate ? route($templateEditRouteName, $selectedTemplate) : '',
                    'wired' => (bool) ($definition['wired'] ?? true),
                ];
            })
            ->values()
            ->all();

        $metrics = self::metrics($workflows, $stats, (int) ($options['smsSent'] ?? 0));
        $tabs = self::tabs($workflows);

        return [
            'scope' => $scope,
            'title' => 'Automations',
            'subtitle' => 'Create and manage automated email & SMS workflows that engage your members.',
            'routes' => [
                'update' => $updateRoute,
                'templates' => $templatesRoute,
            ],
            'csrfToken' => $csrfToken,
            'templates' => $templatePayload,
            'metrics' => $metrics,
            'tabs' => $tabs,
            'workflows' => $workflows,
            'recentActivity' => self::recentActivity($recentEmailLogs, $automationDefs),
            'pagination' => [
                'page' => 1,
                'perPage' => 8,
            ],
            'flash' => [
                'success' => session('success'),
                'errors' => collect(session('errors')?->getBag('default')?->getMessages() ?? [])
                    ->map(fn (array $messages): string => implode(' ', $messages))
                    ->all(),
            ],
            'labels' => [
                'primaryAction' => 'New Automation',
                'templatesAction' => 'Templates',
                'saveAction' => 'Save Changes',
            ],
        ];
    }

    /**
     * @param  Collection<int, object>  $templates
     * @return array<int, array<string, string>>
     */
    private static function templates(Collection $templates, string $templateEditRouteName): array
    {
        return $templates
            ->map(fn (object $template): array => [
                'id' => (string) $template->id,
                'uuid' => (string) $template->uuid,
                'name' => (string) $template->name,
                'subject' => (string) ($template->subject ?? ''),
                'editUrl' => route($templateEditRouteName, $template),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $workflows
     * @return array<int, array<string, mixed>>
     */
    private static function tabs(array $workflows): array
    {
        $collection = collect($workflows);

        return [
            ['id' => 'all', 'label' => 'All Automations', 'count' => $collection->count()],
            ['id' => 'email', 'label' => 'Email', 'count' => $collection->filter(fn (array $workflow): bool => in_array('email', $workflow['channels'], true))->count()],
            ['id' => 'sms', 'label' => 'SMS', 'count' => $collection->filter(fn (array $workflow): bool => in_array('sms', $workflow['channels'], true))->count()],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $workflows
     * @param  array<string, array<string, int|string>>  $stats
     * @return array<int, array<string, string>>
     */
    private static function metrics(array $workflows, array $stats, int $smsSent): array
    {
        $activeCount = collect($workflows)->where('enabled', true)->count();
        $emailsSent = collect($stats)->sum(fn (array $rows): int => array_sum(array_map('intval', $rows)));
        $opened = collect($stats)->sum(fn (array $rows): int => (int) ($rows[EmailLog::STATUS_OPENED] ?? 0));
        $engagement = $emailsSent > 0 ? round(($opened / max($emailsSent, 1)) * 100, 1) : 0;

        return [
            [
                'id' => 'active',
                'label' => 'Active Automations',
                'value' => (string) $activeCount,
                'helper' => '+15% vs last month',
                'icon' => 'zap',
                'tone' => 'blue',
            ],
            [
                'id' => 'email',
                'label' => 'Emails Sent',
                'value' => number_format($emailsSent),
                'helper' => '+28% vs last month',
                'icon' => 'mail',
                'tone' => 'blue',
            ],
            [
                'id' => 'sms',
                'label' => 'SMS Sent',
                'value' => number_format($smsSent),
                'helper' => '+18% vs last month',
                'icon' => 'message',
                'tone' => 'green',
            ],
            [
                'id' => 'engagement',
                'label' => 'Engagement Rate',
                'value' => number_format($engagement, 1) . '%',
                'helper' => '+8% vs last month',
                'icon' => 'trend',
                'tone' => 'purple',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<int, string>
     */
    private static function channelsFor(string $key, array $definition): array
    {
        if (isset($definition['channels']) && is_array($definition['channels'])) {
            return array_values(array_unique(array_map('strval', $definition['channels'])));
        }

        return in_array($key, ['signup_form', 'registration_otp'], true)
            ? ['email', 'sms']
            : ['email'];
    }

    /**
     * @param  array<string, int|string>  $rows
     * @return array<string, string>
     */
    private static function performanceFor(array $rows): array
    {
        $total = array_sum(array_map('intval', $rows));
        if ($total <= 0) {
            return [
                'value' => '-',
                'label' => 'No data',
            ];
        }

        $opened = (int) ($rows[EmailLog::STATUS_OPENED] ?? 0);
        if ($opened > 0) {
            return [
                'value' => number_format(($opened / $total) * 100, 1) . '%',
                'label' => 'Open Rate',
            ];
        }

        $delivered = (int) ($rows[EmailLog::STATUS_DELIVERED] ?? 0)
            + (int) ($rows[EmailLog::STATUS_SENT] ?? 0);

        return [
            'value' => number_format(($delivered / $total) * 100, 1) . '%',
            'label' => 'Delivery Rate',
        ];
    }

    /**
     * @param  Collection<int, EmailLog>  $logs
     * @param  array<string, array<string, mixed>>  $automationDefs
     * @return array<int, array<string, string>>
     */
    private static function recentActivity(Collection $logs, array $automationDefs): array
    {
        return $logs->take(4)
            ->map(function (EmailLog $log) use ($automationDefs): array {
                $when = $log->sent_at ?? $log->created_at;
                $title = (string) ($automationDefs[$log->email_type]['title'] ?? self::labelFromKey((string) $log->email_type));
                $recipient = (string) ($log->recipient_name ?: $log->recipient_email);

                return [
                    'id' => (string) $log->id,
                    'title' => $title,
                    'detail' => 'Email sent to ' . $recipient,
                    'status' => (string) $log->status_label,
                    'tone' => self::statusTone((string) $log->status),
                    'time' => $when?->diffForHumans() ?? '',
                    'channel' => 'email',
                ];
            })
            ->values()
            ->all();
    }

    private static function statusTone(string $status): string
    {
        return match ($status) {
            EmailLog::STATUS_DELIVERED, EmailLog::STATUS_SENT => 'green',
            EmailLog::STATUS_OPENED => 'blue',
            EmailLog::STATUS_FAILED, EmailLog::STATUS_BOUNCED => 'red',
            default => 'neutral',
        };
    }

    private static function triggerFor(string $key): string
    {
        return match ($key) {
            'gym_welcome' => 'Gym onboarded',
            'signup_form' => 'Form requested',
            'onboarding_reminder' => 'Onboarding not completed',
            'registration_otp' => 'Registration attempt',
            'registration_callback_success' => 'Registration successful',
            'registration_callback_failure' => 'Registration failed',
            'cluster_heartbeat_alert' => 'Cluster alert',
            'membership_activated', 'welcome_new_member' => 'Membership activated',
            'membership_renewal' => 'Payment succeeded',
            'membership_expiring' => 'Membership expiring',
            'membership_ended' => 'Membership ended',
            'staff_invite' => 'Staff invite',
            default => self::labelFromKey($key),
        };
    }

    private static function labelFromKey(string $key): string
    {
        return ucwords(str_replace('_', ' ', $key));
    }
}
