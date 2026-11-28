@extends('emails.layouts.branded')

@section('title')
{{ $subjectLine }}
@endsection

@section('preheader')
{{ $subjectLine }}
@endsection

@section('eyebrow')
{{ $gym->name }}
@endsection

@section('heading')
Message from {{ $gym->name }}
@endsection

@section('intro')
{{ $subjectLine }}
@endsection

@section('content')
<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#526176;">
    Hi {{ $member->first_name ?: 'there' }},
</p>

<div style="border:1px solid #e3e9f1;border-radius:12px;padding:14px 16px;background:#f8fafc;font-size:14px;line-height:1.7;color:#172b4d;">
    {!! nl2br(e($messageBody)) !!}
</div>
@endsection
