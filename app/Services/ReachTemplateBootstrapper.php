<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use Illuminate\Support\Collection;

class ReachTemplateBootstrapper
{
    public function ensureForGym(Gym $gym, ?int $creatorUserId = null): void
    {
        $this->ensureStarterTemplates($gym, $creatorUserId);
        $this->ensureAutomationTemplates($gym, $creatorUserId);
    }

    /**
     * @return Collection<int, ReachEmailTemplate>
     */
    public function templatesForGym(Gym $gym): Collection
    {
        return ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gym->id)
            ->orderBy('name')
            ->get();
    }

    public function ensureStarterTemplates(Gym $gym, ?int $creatorUserId = null): void
    {
        foreach (ReachEmailTemplateLibrary::starterTemplates() as $definition) {
            $template = $this->findTemplateForDefinition($gym, $definition);

            if (!$template) {
                ReachEmailTemplate::create([
                    'gym_id' => $gym->id,
                    'name' => $definition['name'],
                    'subject' => $definition['subject'],
                    'editor_state_json' => null,
                    'html' => $definition['html'],
                    'created_by_user_id' => $creatorUserId,
                ]);

                continue;
            }

            $this->syncExistingTemplateWithDefinition($template, $definition);
        }
    }

    public function ensureAutomationTemplates(Gym $gym, ?int $creatorUserId = null): void
    {
        foreach (ReachEmailTemplateLibrary::gymAutomationTemplates() as $definition) {
            $template = $this->findTemplateForDefinition($gym, $definition);

            if (!$template) {
                $template = ReachEmailTemplate::create([
                    'gym_id' => $gym->id,
                    'name' => $definition['name'],
                    'subject' => $definition['subject'],
                    'editor_state_json' => null,
                    'html' => $definition['html'],
                    'created_by_user_id' => $creatorUserId,
                ]);
            } else {
                $this->syncExistingTemplateWithDefinition($template, $definition);
            }

            $setting = ReachAutomationSetting::query()
                ->withoutGlobalScope('gym')
                ->where('gym_id', $gym->id)
                ->where('automation_key', $definition['automation_key'])
                ->first();

            if (!$setting) {
                ReachAutomationSetting::create([
                    'gym_id' => $gym->id,
                    'automation_key' => $definition['automation_key'],
                    'enabled' => true,
                    'reach_email_template_id' => $template->id,
                ]);

                continue;
            }

            if (!$setting->reach_email_template_id) {
                $setting->update([
                    'reach_email_template_id' => $template->id,
                ]);
            }
        }
    }

    /**
     * @param  array{name:string,subject:string,html:string}  $definition
     */
    private function findTemplateForDefinition(Gym $gym, array $definition): ?ReachEmailTemplate
    {
        $matchingTemplates = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gym->id)
            ->whereIn('name', ReachEmailTemplateLibrary::templateNameVariants((string) $definition['name']))
            ->orderBy('id')
            ->get();

        return $matchingTemplates->firstWhere('name', $definition['name']) ?? $matchingTemplates->first();
    }

    /**
     * @param  array{name:string,subject:string,html:string}  $definition
     */
    private function syncExistingTemplateWithDefinition(ReachEmailTemplate $template, array $definition): void
    {
        $updates = [];

        if ((string) $template->name !== (string) $definition['name']) {
            $updates['name'] = $definition['name'];
        }

        if (trim((string) ($template->subject ?? '')) === '') {
            $updates['subject'] = $definition['subject'];
        }

        if ($template->editor_state_json === null) {
            $updates['subject'] = $definition['subject'];
            $updates['html'] = $definition['html'];
        }

        if ($updates !== []) {
            $template->update($updates);
        }
    }
}
