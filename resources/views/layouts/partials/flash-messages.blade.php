{{-- Flash Messages --}}

{{--
    NOTE:
    These messages are rendered inline on the page (not inside the fixed #toast-container).
    We use our existing `.alert` component styles from resources/css/app.css, and add a
    flex layout here so icons/text/close buttons align consistently.
--}}

@if(session('status') && !session('success') && !session('info'))
    <div class="alert alert-info mb-4 flex items-start gap-3" role="alert">
        <svg class="mt-0.5 w-5 h-5 text-blue-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <div class="min-w-0 flex-1">
            <p>{{ session('status') }}</p>
        </div>
        <button type="button" class="ml-auto self-start text-neutral-500 hover:text-neutral-700" data-dismiss>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
        </button>
    </div>
@endif

@if(session('message') && !session('success') && !session('info'))
    <div class="alert alert-info mb-4 flex items-start gap-3" role="alert">
        <svg class="mt-0.5 w-5 h-5 text-blue-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <div class="min-w-0 flex-1">
            <p>{{ session('message') }}</p>
        </div>
        <button type="button" class="ml-auto self-start text-neutral-500 hover:text-neutral-700" data-dismiss>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
        </button>
    </div>
@endif

@if(session('success'))
    <div class="alert alert-success mb-4 flex items-start gap-3" role="alert">
        <svg class="mt-0.5 w-5 h-5 text-secondary-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
        </svg>
        <div class="min-w-0 flex-1">
            <p>{{ session('success') }}</p>
        </div>
        <button type="button" class="ml-auto self-start text-neutral-500 hover:text-neutral-700" data-dismiss>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
        </button>
    </div>
@endif

@if(session('error'))
    <div class="alert alert-error mb-4 flex items-start gap-3" role="alert">
        <svg class="mt-0.5 w-5 h-5 text-error-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <div class="min-w-0 flex-1">
            <p>{{ session('error') }}</p>
        </div>
        <button type="button" class="ml-auto self-start text-neutral-500 hover:text-neutral-700" data-dismiss>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
        </button>
    </div>
@endif

@if(session('warning'))
    <div class="alert alert-warning mb-4 flex items-start gap-3" role="alert">
        <svg class="mt-0.5 w-5 h-5 text-warning-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
        </svg>
        <div class="min-w-0 flex-1">
            <p>{{ session('warning') }}</p>
        </div>
        <button type="button" class="ml-auto self-start text-neutral-500 hover:text-neutral-700" data-dismiss>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
        </button>
    </div>
@endif

@if(session('info'))
    <div class="alert alert-info mb-4 flex items-start gap-3" role="alert">
        <svg class="mt-0.5 w-5 h-5 text-blue-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <div class="min-w-0 flex-1">
            <p>{{ session('info') }}</p>
        </div>
        <button type="button" class="ml-auto self-start text-neutral-500 hover:text-neutral-700" data-dismiss>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
        </button>
    </div>
@endif

{{-- Validation Errors --}}
@php
    $validationErrors = $errors ?? session('errors');
@endphp
@if($validationErrors && method_exists($validationErrors, 'any') && $validationErrors->any())
    <div class="alert alert-error mb-4 flex items-start gap-3" role="alert">
        <svg class="mt-0.5 w-5 h-5 text-error-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <div class="min-w-0 flex-1">
            <p class="font-semibold">Please fix the following errors:</p>
            <ul class="mt-1 list-disc list-inside">
                @foreach($validationErrors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
        <button type="button" class="ml-auto self-start text-neutral-500 hover:text-neutral-700" data-dismiss>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
        </button>
    </div>
@endif
