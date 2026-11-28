@extends('layouts.public')

@section('title', 'Domain owner')

@section('seo')
    <x-seo-meta
        title="Domain owner | Gyms Software"
        description="Domain owner notice for gyms.software."
        :url="url('/domainowner')"
        :noindex="true"
    />
@endsection

@section('content')
<div class="mk-shell mk-legal-page min-h-screen" data-marketing-page="true">
    <section class="mk-section mk-legal-hero" data-reveal>
        <div class="mk-legal-container">
            <h1 class="text-4xl sm:text-5xl font-extrabold tracking-tighter">FAO: Spaceship Security - i4i</h1>
        </div>
    </section>
</div>
@endsection
