@extends('layouts.app')

@section('title', 'Email Campaigns')

@section('content')
<div class="space-y-6">

    {{-- ── PAGE HEADER ─────────────────────────────────────────────────── --}}
    <div class="app-page-head">
        <div>
            <h1 class="app-page-title">Email Campaigns</h1>
            <p class="app-page-sub">Create one-off emails and send them to member segments.</p>
        </div>
        <div class="flex shrink-0 items-center gap-2">
            <a href="{{ route('reach.templates.index') }}" class="app-btn app-btn-secondary">Templates</a>
            <a href="{{ route('reach.campaigns.create') }}" class="app-btn app-btn-primary">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/>
                </svg>
                New Campaign
            </a>
        </div>
    </div>

    {{-- ── FILTER BAR ──────────────────────────────────────────────────── --}}
    <div class="app-filter-bar">
        <div class="app-filter-search">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11A6 6 0 1 1 5 11a6 6 0 0 1 12 0z"/>
            </svg>
            <input class="app-filter-input" type="text" placeholder="Search campaigns…" aria-label="Search campaigns">
        </div>
    </div>

    {{-- ── CAMPAIGN CARDS ──────────────────────────────────────────────── --}}
    @forelse($campaigns as $campaign)
        @php
            $statusPillClass = match($campaign->status ?? 'draft') {
                'sent'      => 'is-sent',
                'sending'   => 'is-sent',
                'scheduled' => 'is-sched',
                'failed'    => 'is-draft',
                default     => 'is-draft',
            };
            $statusLabel = match($campaign->status ?? 'draft') {
                'sent'      => '● Active',
                'sending'   => '● Sending',
                'scheduled' => 'Scheduled',
                'failed'    => 'Failed',
                default     => 'Draft',
            };
        @endphp
        <div class="app-campaign-grid">
            <div class="app-campaign">
                <div class="app-campaign-top">
                    <span class="app-campaign-channel">
                        <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                        </svg>
                        email
                    </span>
                    <span class="app-campaign-pill {{ $statusPillClass }}">{{ $statusLabel }}</span>
                </div>
                <div>
                    <div class="app-campaign-name">{{ $campaign->name ?: 'Untitled campaign' }}</div>
                    <div class="app-campaign-meta">
                        {{ $audiences[$campaign->segment_key] ?? $campaign->segment_key }}
                        @if($campaign->subject) · {{ $campaign->subject }} @endif
                    </div>
                </div>
                <div class="app-campaign-stats">
                    <div>
                        <div class="app-campaign-stat-v">{{ number_format($campaign->sent_count ?? 0) }}</div>
                        <div class="app-campaign-stat-l">Sent</div>
                    </div>
                    <div>
                        <div class="app-campaign-stat-v">
                            @if(($campaign->sent_count ?? 0) > 0)
                                {{ round(($campaign->open_count ?? 0) / $campaign->sent_count * 100) }}%
                            @else
                                —
                            @endif
                        </div>
                        <div class="app-campaign-stat-l">Opens</div>
                    </div>
                    <div>
                        <div class="app-campaign-stat-v">
                            @if(($campaign->open_count ?? 0) > 0)
                                {{ round(($campaign->click_count ?? 0) / $campaign->open_count * 100) }}%
                            @else
                                —
                            @endif
                        </div>
                        <div class="app-campaign-stat-l">CTR</div>
                    </div>
                </div>
                <div class="app-campaign-foot">
                    <span>{{ ucfirst($campaign->status ?? 'draft') }}</span>
                    <a href="{{ route('reach.campaigns.edit', $campaign) }}" style="display:inline-flex;align-items:center;gap:4px;color:#1d4ed8;font-weight:700;">
                        Edit
                        <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 17L17 7M7 7h10v10"/>
                        </svg>
                    </a>
                </div>
            </div>
        </div>
    @empty
        <div class="app-empty">
            <p class="app-empty-title">No campaigns yet</p>
            <p class="app-empty-sub">Create a draft campaign to start reaching your members.</p>
        </div>
    @endforelse

    @if(isset($campaigns) && method_exists($campaigns, 'hasPages') && $campaigns->hasPages())
        <div>
            {{ $campaigns->links() }}
        </div>
    @endif

</div>
@endsection
