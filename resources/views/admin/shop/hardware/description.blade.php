@extends('layouts.app')

@section('title', 'Product Details')

@section('content')
<div class="w-full space-y-6">
    <div class="flex flex-col gap-3 border-b border-neutral-200 pb-5 dark:border-neutral-800 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <a href="{{ route('admin.shop.hardware.index') }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-neutral-500 transition hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-white">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
                </svg>
                Hardware
            </a>
            <h1 class="mt-3 font-display text-2xl font-bold text-neutral-900 dark:text-white">{{ $product->name }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">Product details</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <span class="rounded-md border border-neutral-200 bg-white px-3 py-2 text-sm font-semibold text-neutral-800 shadow-sm dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-100">
                {{ $product->formattedPrice() }}
            </span>
            @if($product->sku)
                <span class="rounded-md border border-neutral-200 bg-white px-3 py-2 font-mono text-sm text-neutral-500 shadow-sm dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-300">
                    {{ $product->sku }}
                </span>
            @endif
        </div>
    </div>

    @if(session('success'))
        <div class="flex items-center gap-3 rounded-xl border border-secondary-200 bg-secondary-50 px-4 py-3 text-sm text-secondary-800 dark:border-secondary-800/60 dark:bg-secondary-950/20 dark:text-secondary-300">
            <svg class="h-4 w-4 shrink-0 text-secondary-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
            </svg>
            {{ session('success') }}
        </div>
    @endif

    @if(session('warning'))
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/20 dark:text-amber-300">
            {{ session('warning') }}
        </div>
    @endif

    @if($errors->any())
        <div class="rounded-xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-700 dark:border-error-800/60 dark:bg-error-950/20 dark:text-error-300">
            {{ $errors->first() }}
        </div>
    @endif

    <form id="product-description-form" method="POST" action="{{ route('admin.shop.hardware.products.description.update', $product) }}" class="space-y-5">
        @csrf
        @method('PUT')

        <input
            id="editor_state_json"
            type="hidden"
            name="description_editor_state_json"
            value="{{ old('description_editor_state_json', $product->description_editor_state_json ? json_encode($product->description_editor_state_json) : '') }}"
        >
        <textarea id="html" name="description_html" class="hidden">{{ old('description_html', $product->description_html) }}</textarea>

        <div>
            <label class="form-label">Plain fallback description</label>
            <textarea name="description" rows="3" maxlength="5000" class="form-input" placeholder="Plain text shown if rich details are unavailable.">{{ old('description', $product->description) }}</textarea>
        </div>

        <div class="overflow-hidden rounded-2xl border border-neutral-200 bg-white shadow-sm dark:border-neutral-700 dark:bg-neutral-800">
            <div class="flex items-center justify-between gap-3 border-b border-neutral-200 px-5 py-4 dark:border-neutral-700">
                <div>
                    <h2 class="text-sm font-semibold text-neutral-900 dark:text-white">MailCast Editor</h2>
                    <p id="product-description-mailcast-status" class="mt-1 text-xs font-medium text-neutral-500">Loading editor...</p>
                </div>
                <button type="submit" class="btn-primary">Save Details</button>
            </div>
            <div id="product-description-mailcast-alert" class="hidden border-b border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/20 dark:text-amber-300"></div>
            <div class="h-[640px] bg-white dark:bg-neutral-950">
                <div id="product-description-mailcast-editor" class="h-full"></div>
            </div>
        </div>

        <div class="flex items-center justify-end gap-3">
            <a href="{{ route('admin.shop.hardware.index') }}" class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary">Save Details</button>
        </div>
    </form>
</div>
@endsection

@push('scripts')
    @include('reach.templates.partials.mailcast-script', [
        'formId' => 'product-description-form',
        'containerId' => 'product-description-mailcast-editor',
        'statusId' => 'product-description-mailcast-status',
        'alertId' => 'product-description-mailcast-alert',
    ])
@endpush
