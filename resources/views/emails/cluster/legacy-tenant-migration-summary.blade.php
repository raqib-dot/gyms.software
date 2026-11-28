@extends('emails.layouts.platform')

@section('title')
Legacy Tenant Migration Summary
@endsection

@section('preheader')
Legacy Tenant Migration Summary
@endsection

@section('eyebrow')
Platform operations
@endsection

@section('heading')
Legacy Tenant Migration Summary
@endsection

@section('content')
<div style="font-size:14px;line-height:1.75;color:#526176;">
    <p><strong>Total candidates:</strong> {{ $totalCandidates }}</p>
    <p><strong>Migrated:</strong> {{ $migratedCount }}</p>
    <p><strong>Failed:</strong> {{ $failedCount }}</p>

    @if(!empty($rows))
        <h3>Details</h3>
        <table cellpadding="8" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;border:1px solid #e3e9f1;font-size:12px;line-height:1.5;overflow-wrap:anywhere;">
            <thead style="background:#eff6ff;color:#10233f;">
                <tr>
                    <th align="left" style="vertical-align:top;">Gym ID</th>
                    <th align="left" style="vertical-align:top;">Gym Name</th>
                    <th align="left" style="vertical-align:top;">Target Node</th>
                    <th align="left" style="vertical-align:top;">Status</th>
                    <th align="left" style="vertical-align:top;">Message</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $row)
                    <tr>
                        <td style="border-top:1px solid #e3e9f1;vertical-align:top;">{{ $row['gym_id'] ?? '-' }}</td>
                        <td style="border-top:1px solid #e3e9f1;vertical-align:top;">{{ $row['gym_name'] ?? '-' }}</td>
                        <td style="border-top:1px solid #e3e9f1;vertical-align:top;">{{ $row['target_node'] ?? '-' }}</td>
                        <td style="border-top:1px solid #e3e9f1;vertical-align:top;">{{ $row['status'] ?? '-' }}</td>
                        <td style="border-top:1px solid #e3e9f1;vertical-align:top;">{{ $row['message'] ?? '-' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
