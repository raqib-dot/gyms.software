@extends('emails.layouts.platform')

@php
    $ownerName = trim((string) ($owner->first_name ?? $owner->name ?? 'there'));
@endphp

@section('title')
Welcome
@endsection

@section('preheader')
Congratulations {{ $ownerName }}. {{ $gym->name }} is now activated.
@endsection

@section('eyebrow')
Activation Complete
@endsection

@section('heading')
Welcome to your new growth engine
@endsection

@section('intro')
Congratulations {{ $ownerName }}. {{ $gym->name }} is now activated.
@endsection

@section('content')
@include('emails.partials.gym-owner-welcome-content')
@endsection
