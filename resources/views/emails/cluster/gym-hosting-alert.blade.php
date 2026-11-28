@extends('emails.layouts.platform')

@section('title')
Gyms not billed on node {{ $node->name }}
@endsection

@section('preheader')
Gyms not billed on node {{ $node->name }}
@endsection

@section('eyebrow')
Platform operations
@endsection

@section('heading')
Gyms not billed on node {{ $node->name }}
@endsection

@section('content')
<div style="font-size:14px;line-height:1.75;color:#526176;">
    <p><strong>Node:</strong> {{ $node->name }} ({{ $node->uuid }})</p>
    <p><strong>URL:</strong> {{ $node->url }}</p>

    <p>This node holds the gyms below, but it does not bill them, because their host records do not match this node. Each line says why. No renewals are charged for them here and no reminders go out from here. If the node the admin names holds an old copy of a gym, that copy may be billing from out-of-date memberships.</p>

    <ul>
    @foreach($gyms as $gym)
        <li>
            <strong>{{ $gym['name'] ?? $gym['uuid'] ?? '' }}</strong> ({{ $gym['uuid'] ?? '' }}): {{ $gym['problem'] ?? 'not billed on this node' }}.
            @if(! empty($gym['since']))
                Seen since {{ $gym['since'] }}.
            @endif
        </li>
    @endforeach
    </ul>

    <p>Nothing was changed. Run <code>php artisan cluster:audit-gym-hosting</code> on the admin node to see which node each gym's members use, then fix the gym's host record by hand.</p>

    <p>You get this email once a day while the problem lasts.</p>
</div>
@endsection
