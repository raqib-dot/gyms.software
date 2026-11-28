<?php

namespace App\Http\Controllers\Reach;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use App\Services\ReachTemplateBootstrapper;
use App\Support\ReachAutomationCatalog;
use App\Support\ReachAutomationWorkspacePayload;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AutomationController extends Controller
{
    public function index(Request $request, ReachTemplateBootstrapper $bootstrapper): View
    {
        $automationDefs = self::automationDefinitions();
        $gym = $request->user()?->gym;
        if ($gym) {
            $bootstrapper->ensureAutomationTemplates($gym, $request->user()?->id);
        }

        $templates = ReachEmailTemplate::query()
            ->orderBy('name')
            ->get(['id', 'uuid', 'name', 'subject']);

        $settings = ReachAutomationSetting::query()
            ->whereIn('automation_key', array_keys($automationDefs))
            ->get()
            ->keyBy('automation_key');

        $automatedTypes = array_keys($automationDefs);
        $recentEmailLogs = EmailLog::query()
            ->whereIn('email_type', $automatedTypes)
            ->when($gym, fn ($query) => $query->where('gym_id', $gym->id), fn ($query) => $query->whereRaw('1 = 0'))
            ->with(['gym', 'user'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $stats = EmailLog::query()
            ->whereIn('email_type', $automatedTypes)
            ->when($gym, fn ($query) => $query->where('gym_id', $gym->id), fn ($query) => $query->whereRaw('1 = 0'))
            ->selectRaw('email_type, status, COUNT(*) as cnt')
            ->groupBy('email_type', 'status')
            ->get()
            ->groupBy('email_type')
            ->map(fn ($rows) => $rows->pluck('cnt', 'status')->all())
            ->all();

        $reachAutomationsPayload = ReachAutomationWorkspacePayload::make(
            $templates,
            $settings,
            $recentEmailLogs,
            $stats,
            $automationDefs,
            [
                'scope' => 'owner',
                'updateRoute' => route('reach.automations.update'),
                'templatesRoute' => route('reach.templates.index'),
                'templateEditRouteName' => 'reach.templates.edit',
                'csrfToken' => csrf_token(),
            ]
        );

        return view('reach.automations.index', [
            'templates' => $templates,
            'automationDefs' => $automationDefs,
            'settings' => $settings,
            'recentEmailLogs' => $recentEmailLogs,
            'stats' => $stats,
            'reachAutomationsPayload' => $reachAutomationsPayload,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $automationDefs = self::automationDefinitions();

        $data = $request->input('automations', []);
        if (!is_array($data)) {
            $data = [];
        }

        foreach (array_keys($automationDefs) as $key) {
            $enabled = (bool) data_get($data, "{$key}.enabled", false);
            $templateUuid = data_get($data, "{$key}.template_uuid");
            $templateUuid = is_string($templateUuid) ? trim($templateUuid) : '';

            $templateId = null;
            if ($templateUuid !== '') {
                $template = ReachEmailTemplate::query()->where('uuid', $templateUuid)->first();
                if (!$template) {
                    throw ValidationException::withMessages([
                        "automations.{$key}.template_uuid" => 'Selected template was not found.',
                    ]);
                }
                $templateId = $template->id;
            }

            ReachAutomationSetting::updateOrCreate(
                ['automation_key' => $key],
                [
                    'enabled' => $enabled,
                    'reach_email_template_id' => $templateId,
                ]
            );
        }

        return back()->with('success', 'Automation settings saved.');
    }

    private static function automationDefinitions(): array
    {
        return ReachAutomationCatalog::gymDefinitions();
    }
}
