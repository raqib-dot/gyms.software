<?php

namespace App\Services;

use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailTemplate;
use App\Models\User;
use App\Support\ReachAutomationCatalog;
use Illuminate\Support\Collection;

/**
 * Builds the payload for the React Email Templates page (/reach/templates).
 *
 * Every column is read from a table the app already writes to. Templates come
 * from reach_email_templates, what a template is wired to comes from
 * reach_automation_settings, campaigns built from a template come from
 * reach_email_campaigns.source_template_id, and send counts come from
 * email_logs. Nothing here reports opens or clicks: the app does not track
 * either, so the page does not show them.
 */
class ReachTemplatesPayload
{
    /** Rows per page the footer offers. The first is the default. */
    private const PER_PAGE_OPTIONS = [10, 25, 50, 100];

    /**
     * Category per starter template, keyed by the library name with dashes
     * normalised. A template the gym wrote itself takes its category from the
     * word before the dash in its own name, so "Offer — Summer" reads as Offer.
     */
    private const LIBRARY_CATEGORIES = [
        'Welcome - New member' => 'welcome',
        'Membership - Renewal successful' => 'membership',
        'Membership - Expiring soon' => 'membership',
        'Membership - Ended' => 'membership',
        'Announcement - General update' => 'announcement',
        'Automation - Staff invitation' => 'automation',
    ];

    /** Categories the tabs and the dropdown list, in order. */
    private const CATEGORIES = [
        'welcome' => 'Welcome',
        'membership' => 'Membership',
        'announcement' => 'Announcement',
        'automation' => 'Automation',
        'custom' => 'Custom',
    ];

    /** What kind of template this is, worked out from how it is used. */
    private const TYPES = [
        'automated' => 'Automated',
        'starter' => 'Starter',
        'custom' => 'Custom',
    ];

    /** Status keys, in the order the dropdown lists them. */
    private const STATUSES = [
        'live' => 'In use',
        'paused' => 'Paused',
        'ready' => 'Ready',
    ];

    /** Sort options, in the order the dropdown lists them. */
    private const SORTS = [
        'recent' => 'Recently updated',
        'oldest' => 'Least recently updated',
        'name' => 'Name A–Z',
        'used' => 'Most used',
    ];

    /** Email statuses that mean the message left the building. */
    private const DELIVERED_STATUSES = [
        EmailLog::STATUS_SENT,
        EmailLog::STATUS_DELIVERED,
        EmailLog::STATUS_OPENED,
    ];

    /**
     * The full first-paint payload.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function build(User $viewer, array $query = []): array
    {
        $gym = Gym::query()->findOrFail((int) $viewer->gym_id);
        $rows = $this->rows((int) $gym->id);

        return [
            'meta' => [
                'title' => 'Email Templates',
                'subtitle' => 'Reusable email designs you can load into a campaign or hand to an automation.',
                'gym_name' => (string) $gym->name,
            ],
            'routes' => [
                'index' => route('reach.templates.index'),
                'data' => route('reach.templates.data'),
                'create' => route('reach.templates.create'),
                'update_starters' => route('reach.templates.update-starters'),
                'install_starters' => route('reach.templates.install-starters'),
                'campaigns' => route('reach.campaigns.index'),
                'automations' => route('reach.automations.index'),
            ],
            'csrf' => csrf_token(),
            'permissions' => [
                'manage' => $viewer->isGymOwner() || $viewer->isSoftwareAdmin(),
            ],
            'board' => $this->board($rows, $query),
        ];
    }

    /**
     * The slice behind the search box, the tabs, the filters and the pager.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function table(User $viewer, array $query = []): array
    {
        return $this->board($this->rows((int) $viewer->gym_id), $query);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function board(Collection $rows, array $query): array
    {
        $filters = $this->filters($query);
        $matched = $this->sort($this->search($rows, $filters), $filters['sort'])->values();

        $total = $matched->count();
        $perPage = (int) $filters['per_page'];
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, (int) $filters['page']), $lastPage);
        $filters['page'] = $page;

        $visible = $matched->slice(($page - 1) * $perPage, $perPage)->values();

        return [
            'filters' => $filters,
            'metrics' => $this->metrics($rows),
            'options' => [
                'categories' => $this->categoryOptions($rows),
                'types' => $this->typeOptions($rows),
                'statuses' => $this->options(self::STATUSES),
                'sorts' => $this->options(self::SORTS),
                'per_page' => self::PER_PAGE_OPTIONS,
            ],
            'tabs' => $this->tabs($rows),
            'templates' => $visible->all(),
            'pagination' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'from' => $total === 0 ? 0 : (($page - 1) * $perPage) + 1,
                'to' => $total === 0 ? 0 : min($total, $page * $perPage),
            ],
            'total' => $rows->count(),
        ];
    }

    // =====================================================================
    // Rows
    // =====================================================================

    /**
     * Every template this gym has, with what it is wired to and what it has
     * been used for already worked out.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(int $gymId): Collection
    {
        $templates = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->with(['creator:id,first_name,last_name', 'editor:id,first_name,last_name'])
            ->orderByDesc('updated_at')
            ->get();

        if ($templates->isEmpty()) {
            return collect();
        }

        $ids = $templates->pluck('id')->map(fn ($id) => (int) $id)->all();

        $automations = $this->automations($gymId, $ids);
        $campaigns = $this->campaignCounts($gymId, $ids);
        $sends = $this->sendCounts($gymId, $automations);

        return $templates
            ->map(fn (ReachEmailTemplate $template) => $this->row(
                $template,
                $automations[$template->id] ?? [],
                (int) ($campaigns[$template->id] ?? 0),
                (int) ($sends[$template->id] ?? 0),
            ))
            ->values();
    }

    /**
     * @param  array<int, array{key: string, title: string, enabled: bool}>  $automations
     * @return array<string, mixed>
     */
    private function row(ReachEmailTemplate $template, array $automations, int $campaigns, int $sends): array
    {
        $name = trim((string) $template->name);
        $canonical = ReachEmailTemplateLibrary::canonicalTemplateName($name);
        $isLibrary = ReachEmailTemplateLibrary::defaultDefinitionForTemplateScope(
            (int) $template->gym_id,
            $name
        ) !== null;

        $wired = $automations !== [];
        $liveAutomation = collect($automations)->contains(fn (array $row) => $row['enabled']);

        $typeKey = $wired ? 'automated' : ($isLibrary ? 'starter' : 'custom');
        $statusKey = ($liveAutomation || $campaigns > 0) ? 'live' : ($wired ? 'paused' : 'ready');

        $editor = $template->editor ?? null;

        return [
            'id' => (int) $template->id,
            'uuid' => (string) $template->uuid,
            'name' => $name,
            'subject' => trim((string) ($template->subject ?? '')) ?: 'No subject line yet',
            'category' => $this->category($canonical),
            'type' => [
                'key' => $typeKey,
                'label' => self::TYPES[$typeKey],
            ],
            'status' => [
                'key' => $statusKey,
                'label' => self::STATUSES[$statusKey],
                'tone' => match ($statusKey) {
                    'live' => 'good',
                    'paused' => 'warn',
                    default => 'neutral',
                },
            ],
            'usage' => [
                'campaigns' => $campaigns,
                'automations' => array_values($automations),
                'sends' => $sends,
                'value' => number_format($campaigns),
                'unit' => $campaigns === 1 ? 'campaign' : 'campaigns',
                'note' => $this->usageNote($automations, $sends),
            ],
            'updated' => [
                'date' => $template->updated_at?->format('j M Y'),
                'relative' => $template->updated_at?->diffForHumans(),
                'iso' => $template->updated_at?->toIso8601String(),
                'by' => $editor ? $this->personName($editor) : null,
            ],
            'is_library' => $isLibrary,
            'can_delete' => ! $isLibrary && ! $wired && $campaigns === 0,
            'urls' => [
                'edit' => route('reach.templates.edit', $template),
                'preview' => route('reach.templates.preview', $template),
                'duplicate' => route('reach.templates.duplicate', $template),
                'delete' => route('reach.templates.destroy', $template),
                'campaign' => route('reach.campaigns.create', ['template' => $template->uuid]),
            ],
        ];
    }

    /**
     * @return array{key: string, label: string}
     */
    private function category(string $canonicalName): array
    {
        $key = self::LIBRARY_CATEGORIES[$canonicalName] ?? null;

        if ($key === null) {
            $prefix = str_contains($canonicalName, ' - ')
                ? mb_strtolower(trim(explode(' - ', $canonicalName)[0]))
                : '';

            $key = isset(self::CATEGORIES[$prefix]) ? $prefix : 'custom';
        }

        return ['key' => $key, 'label' => self::CATEGORIES[$key]];
    }

    /**
     * The line under the campaign count: what the template is wired to, and how
     * many emails have actually gone out through it.
     *
     * @param  array<int, array{key: string, title: string, enabled: bool}>  $automations
     */
    private function usageNote(array $automations, int $sends): ?string
    {
        $parts = [];

        if ($automations !== []) {
            $parts[] = count($automations) === 1
                ? $automations[0]['title']
                : count($automations).' automations';
        }

        if ($sends > 0) {
            $parts[] = number_format($sends).' sent';
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    // =====================================================================
    // What each template is wired to and used for
    // =====================================================================

    /**
     * Automations pointing at each template, with the title the Automations
     * page uses for the same key.
     *
     * @param  array<int, int>  $templateIds
     * @return array<int, array<int, array{key: string, title: string, enabled: bool}>>
     */
    private function automations(int $gymId, array $templateIds): array
    {
        $titles = ReachAutomationCatalog::gymTitles();

        $settings = ReachAutomationSetting::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->whereIn('reach_email_template_id', $templateIds)
            ->get(['automation_key', 'enabled', 'reach_email_template_id']);

        $wired = [];

        foreach ($settings as $setting) {
            $key = (string) $setting->automation_key;

            if (! isset($titles[$key])) {
                continue;
            }

            $wired[(int) $setting->reach_email_template_id][] = [
                'key' => $key,
                'title' => $titles[$key],
                'enabled' => (bool) $setting->enabled,
            ];
        }

        return $wired;
    }

    /**
     * Campaigns built from each template. Campaigns created before the page
     * started recording this link count as zero rather than as a guess.
     *
     * @param  array<int, int>  $templateIds
     * @return array<int, int>
     */
    private function campaignCounts(int $gymId, array $templateIds): array
    {
        return ReachEmailCampaign::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->whereIn('source_template_id', $templateIds)
            ->selectRaw('source_template_id, COUNT(*) as total')
            ->groupBy('source_template_id')
            ->pluck('total', 'source_template_id')
            ->mapWithKeys(fn ($count, $templateId) => [(int) $templateId => (int) $count])
            ->all();
    }

    /**
     * Emails that have gone out through the automations a template is wired to.
     *
     * @param  array<int, array<int, array{key: string, title: string, enabled: bool}>>  $automations
     * @return array<int, int>
     */
    private function sendCounts(int $gymId, array $automations): array
    {
        if ($automations === []) {
            return [];
        }

        $keys = collect($automations)
            ->flatten(1)
            ->pluck('key')
            ->unique()
            ->values()
            ->all();

        $byKey = EmailLog::query()
            ->where('gym_id', $gymId)
            ->whereIn('email_type', $keys)
            ->whereIn('status', self::DELIVERED_STATUSES)
            ->selectRaw('email_type, COUNT(*) as total')
            ->groupBy('email_type')
            ->pluck('total', 'email_type')
            ->all();

        $sends = [];

        foreach ($automations as $templateId => $rows) {
            $sends[(int) $templateId] = array_sum(array_map(
                fn (array $row) => (int) ($byKey[$row['key']] ?? 0),
                $rows
            ));
        }

        return $sends;
    }

    // =====================================================================
    // Filters, tabs and metrics
    // =====================================================================

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function filters(array $input): array
    {
        $category = mb_strtolower(trim((string) ($input['category'] ?? '')));
        $type = mb_strtolower(trim((string) ($input['type'] ?? '')));
        $status = mb_strtolower(trim((string) ($input['status'] ?? '')));
        $sort = mb_strtolower(trim((string) ($input['sort'] ?? '')));
        $perPage = (int) ($input['per_page'] ?? self::PER_PAGE_OPTIONS[0]);

        return [
            'search' => trim((string) ($input['search'] ?? '')),
            'category' => isset(self::CATEGORIES[$category]) ? $category : '',
            'type' => isset(self::TYPES[$type]) ? $type : '',
            'status' => isset(self::STATUSES[$status]) ? $status : '',
            'sort' => isset(self::SORTS[$sort]) ? $sort : 'recent',
            'page' => max(1, (int) ($input['page'] ?? 1)),
            'per_page' => in_array($perPage, self::PER_PAGE_OPTIONS, true)
                ? $perPage
                : self::PER_PAGE_OPTIONS[0],
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function search(Collection $rows, array $filters): Collection
    {
        $term = mb_strtolower((string) $filters['search']);

        return $rows->filter(function (array $row) use ($filters, $term) {
            if ($filters['category'] !== '' && $row['category']['key'] !== $filters['category']) {
                return false;
            }

            if ($filters['type'] !== '' && $row['type']['key'] !== $filters['type']) {
                return false;
            }

            if ($filters['status'] !== '' && $row['status']['key'] !== $filters['status']) {
                return false;
            }

            if ($term === '') {
                return true;
            }

            $haystack = mb_strtolower($row['name'].' '.$row['subject'].' '.$row['category']['label']);

            return str_contains($haystack, $term);
        });
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function sort(Collection $rows, string $sort): Collection
    {
        return match ($sort) {
            'oldest' => $rows->sortBy(fn (array $row) => $row['updated']['iso'] ?? '')->values(),
            'name' => $rows->sortBy(fn (array $row) => mb_strtolower($row['name']))->values(),
            'used' => $rows->sortByDesc(fn (array $row) => [
                $row['usage']['campaigns'],
                $row['usage']['sends'],
            ])->values(),
            default => $rows->sortByDesc(fn (array $row) => $row['updated']['iso'] ?? '')->values(),
        };
    }

    /**
     * The row of tabs above the table: every category this gym actually has,
     * with how many templates sit in it.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array{key: string, label: string, count: int}>
     */
    private function tabs(Collection $rows): array
    {
        $counts = $rows->countBy(fn (array $row) => $row['category']['key']);

        $tabs = [[
            'key' => '',
            'label' => 'All templates',
            'count' => $rows->count(),
        ]];

        foreach (self::CATEGORIES as $key => $label) {
            $count = (int) $counts->get($key, 0);

            if ($count > 0) {
                $tabs[] = ['key' => $key, 'label' => $label, 'count' => $count];
            }
        }

        return $tabs;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function metrics(Collection $rows): array
    {
        $total = $rows->count();
        $inUse = $rows->where('status.key', 'live')->count();
        $categories = $rows->pluck('category.key')->unique()->count();
        $custom = $rows->where('type.key', 'custom')->count();
        $latest = $rows->sortByDesc(fn (array $row) => $row['updated']['iso'] ?? '')->first();

        return [
            [
                'key' => 'total',
                'label' => 'Total templates',
                'value' => number_format($total),
                'foot' => $total === 1 ? 'One email design saved' : 'Email designs saved',
            ],
            [
                'key' => 'in_use',
                'label' => 'In use',
                'value' => number_format($inUse),
                'foot' => 'Sent by an automation or a campaign',
            ],
            [
                'key' => 'categories',
                'label' => 'Categories',
                'value' => number_format($categories),
                'foot' => 'Taken from template names',
            ],
            [
                'key' => 'custom',
                'label' => 'Built by you',
                'value' => number_format($custom),
                'foot' => $custom === 0 ? 'All of these came with the gym' : 'Not from the starter set',
            ],
            [
                'key' => 'updated',
                'label' => 'Last edit',
                'value' => $latest['updated']['relative'] ?? '—',
                'foot' => $latest['name'] ?? 'Nothing saved yet',
            ],
        ];
    }

    /**
     * Only the categories this gym has templates in, so the dropdown never
     * offers a filter that returns nothing.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array{value: string, label: string}>
     */
    private function categoryOptions(Collection $rows): array
    {
        $used = $rows->pluck('category.key')->unique()->all();

        return collect(self::CATEGORIES)
            ->filter(fn (string $label, string $key) => in_array($key, $used, true))
            ->map(fn (string $label, string $key) => ['value' => $key, 'label' => $label])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array{value: string, label: string}>
     */
    private function typeOptions(Collection $rows): array
    {
        $used = $rows->pluck('type.key')->unique()->all();

        return collect(self::TYPES)
            ->filter(fn (string $label, string $key) => in_array($key, $used, true))
            ->map(fn (string $label, string $key) => ['value' => $key, 'label' => $label])
            ->values()
            ->all();
    }

    // =====================================================================
    // Small helpers
    // =====================================================================

    /**
     * @param  array<string, string>  $map
     * @return array<int, array{value: string, label: string}>
     */
    private function options(array $map): array
    {
        $options = [];

        foreach ($map as $value => $label) {
            $options[] = ['value' => (string) $value, 'label' => $label];
        }

        return $options;
    }

    private function personName(User $user): ?string
    {
        $name = trim((string) $user->first_name.' '.(string) $user->last_name);

        return $name !== '' ? $name : null;
    }
}
