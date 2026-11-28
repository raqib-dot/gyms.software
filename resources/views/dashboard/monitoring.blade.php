@extends('layouts.app')

@section('title', 'Live Monitoring')

@section('content')

<div id="monitoring-station-root" class="app-page"></div>

<script @cspNonce id="monitoring-station-data" type="application/json">
{!! json_encode($monitoringPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!}
</script>

@endsection
