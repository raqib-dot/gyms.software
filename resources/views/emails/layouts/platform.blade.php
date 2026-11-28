@extends('emails.layouts.branded')

@php
    $emailBrand = app(\App\Services\EmailBranding::class)->forGym(null);
@endphp
