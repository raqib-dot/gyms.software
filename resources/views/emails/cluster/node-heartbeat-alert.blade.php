@extends('emails.layouts.platform')

@php
    $type = (string) ($alertType ?? $this->alertType ?? 'initial');
    $label = match ($type) {
        'recovery' => 'RECOVERY',
        'reminder' => 'REMINDER',
        default => 'ALERT',
    };
@endphp

@section('title')
[{{ $label }}] Cluster Node Heartbeat
@endsection

@section('preheader')
[{{ $label }}] Cluster Node Heartbeat
@endsection

@section('eyebrow')
Platform operations
@endsection

@section('heading')
[{{ $label }}] Cluster Node Heartbeat
@endsection

@section('content')
<div style="font-size:14px;line-height:1.75;color:#526176;">
    <p><strong>Node:</strong> {{ $node->name }} ({{ $node->uuid }})</p>
    <p><strong>URL:</strong> {{ $node->url }}</p>
    <p><strong>Region:</strong> {{ $node->region ?: 'n/a' }}</p>
    <p><strong>Current health status:</strong> {{ $node->health_status }}</p>
    <p><strong>Last heartbeat:</strong> {{ $node->last_heartbeat_at?->toIso8601String() ?: 'never' }}</p>
    <p><strong>Outage started:</strong> {{ $startedAt->toIso8601String() }}</p>
    @if($detectedAt)
    <p><strong>Event time:</strong> {{ $detectedAt->toIso8601String() }}</p>
    @endif

    @if($type === 'recovery')
    <p>The node has resumed heartbeats. Reminder emails are now stopped.</p>
    @else
    <p>The node is considered unreachable based on heartbeat freshness.</p>
    @endif
</div>
@endsection
