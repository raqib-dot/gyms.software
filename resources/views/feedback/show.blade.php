@extends('layouts.app')

@section('title', 'Feedback Details')

@section('page-header')
    <a href="{{ route('feedback.index') }}" class="btn btn-secondary">
        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
        </svg>
        Back to List
    </a>
@endsection

@section('content')
<div class="max-w-4xl mx-auto space-y-6">
    <!-- Feedback Card -->
    <div class="card">
        <div class="card-header">
            <div class="flex items-center gap-3">
                <!-- Rating Circle -->
                @if($feedback->rating)
                    <div class="flex items-center justify-center w-14 h-14 rounded-full 
                        {{ $feedback->rating >= 4 ? 'bg-emerald-100 text-emerald-700' : ($feedback->rating >= 3 ? 'bg-amber-100 text-amber-700' : 'bg-rose-100 text-rose-700') }}">
                        <span class="text-2xl font-bold">{{ $feedback->rating }}</span>
                    </div>
                @endif
                
                <div>
                    <div class="flex items-center gap-2 mb-1">
                        <span class="badge badge-{{ ['facility' => 'info', 'staff' => 'primary', 'classes' => 'secondary', 'equipment' => 'warning', 'cleanliness' => 'success', 'general' => 'secondary'][$feedback->category] ?? 'secondary' }} capitalize">
                            {{ $feedback->category }}
                        </span>
                        <span class="badge badge-{{ ['pending' => 'warning', 'responded' => 'info', 'resolved' => 'success', 'archived' => 'secondary'][$feedback->status] ?? 'secondary' }} capitalize">
                            {{ $feedback->status }}
                        </span>
                    </div>
                    <p class="text-sm text-slate-500 dark:text-slate-400">
                        Submitted {{ $feedback->created_at->format('F j, Y \a\t g:i A') }}
                    </p>
                </div>
            </div>

            <!-- Stars Rating -->
            @if($feedback->rating)
                <div class="flex text-amber-400">
                    @for ($i = 1; $i <= 5; $i++)
                        @if ($i <= $feedback->rating)
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" viewBox="0 0 20 20" fill="currentColor">
                                <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z" />
                            </svg>
                        @else
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6 text-gray-300" viewBox="0 0 20 20" fill="currentColor">
                                <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z" />
                            </svg>
                        @endif
                    @endfor
                </div>
            @endif
        </div>

        <div class="card-body">
            <!-- Member Info -->
            <div class="flex items-center gap-4 mb-6 p-4 rounded-xl bg-slate-50 dark:bg-slate-800/50">
                <div class="w-12 h-12 rounded-full bg-blue-100 dark:bg-blue-900/30 flex items-center justify-center">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6 text-blue-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                    </svg>
                </div>
                <div>
                    <p class="font-medium">
                        @if($feedback->user)
                            {{ $feedback->user->full_name }}
                        @elseif($feedback->anonymous)
                            Anonymous Submission
                        @else
                            Guest
                        @endif
                    </p>
                    @if($feedback->user)
                        <p class="text-sm text-slate-500 dark:text-slate-400">{{ $feedback->user->email }}</p>
                    @endif
                </div>
                @if($feedback->user)
                    <a href="{{ route('members.show', $feedback->user) }}" class="ml-auto btn btn-secondary btn-sm">
                        View Profile
                    </a>
                @endif
            </div>

            <!-- Feedback Comment -->
            <div class="mb-6">
                <h3 class="text-sm font-medium text-slate-500 dark:text-slate-400 mb-2">Feedback</h3>
                <div class="p-4 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900">
                    <p class="text-base leading-relaxed whitespace-pre-wrap">{{ $feedback->comment }}</p>
                </div>
            </div>

            <!-- Response Section -->
            @if($feedback->response)
                <div class="mb-6">
                    <h3 class="text-sm font-medium text-slate-500 dark:text-slate-400 mb-2">Response</h3>
                    <div class="p-4 rounded-xl border border-emerald-200 dark:border-emerald-900/50 bg-emerald-50 dark:bg-emerald-950/20">
                        <p class="text-base leading-relaxed whitespace-pre-wrap mb-3">{{ $feedback->response }}</p>
                        <div class="flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                            @if($feedback->responder)
                                <span>Responded by {{ $feedback->responder->full_name }}</span>
                                <span>•</span>
                            @endif
                            <span>{{ $feedback->responded_at?->format('F j, Y \a\t g:i A') }}</span>
                        </div>
                    </div>
                </div>
            @endif

            <!-- Sentiment Analysis -->
            @if($feedback->sentiment)
                <div class="p-4 rounded-xl bg-slate-50 dark:bg-slate-800/50">
                    <h3 class="text-sm font-medium mb-3">Sentiment Analysis</h3>
                    <div class="flex items-center gap-4">
                        <div class="flex items-center gap-2">
                            @if($feedback->sentiment === 'positive')
                                <div class="w-10 h-10 rounded-full bg-emerald-100 dark:bg-emerald-900/30 flex items-center justify-center">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.828 14.828a4 4 0 01-5.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                </div>
                                <span class="font-medium text-emerald-600">Positive</span>
                            @elseif($feedback->sentiment === 'negative')
                                <div class="w-10 h-10 rounded-full bg-rose-100 dark:bg-rose-900/30 flex items-center justify-center">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6 text-rose-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.172 16.172a4 4 0 015.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                </div>
                                <span class="font-medium text-rose-600">Negative</span>
                            @else
                                <div class="w-10 h-10 rounded-full bg-amber-100 dark:bg-amber-900/30 flex items-center justify-center">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                </div>
                                <span class="font-medium text-amber-600">Neutral</span>
                            @endif
                        </div>
                        @if($feedback->sentiment_score)
                            <div class="flex-1 max-w-xs">
                                <div class="flex justify-between text-sm text-slate-500 dark:text-slate-400 mb-1">
                                    <span>Confidence</span>
                                    <span>{{ number_format($feedback->sentiment_score * 100, 0) }}%</span>
                                </div>
                                <div class="h-2 rounded-full bg-slate-200 dark:bg-slate-700 overflow-hidden">
                                    <div class="h-full rounded-full
                                        {{ $feedback->sentiment === 'positive' ? 'bg-emerald-500' : ($feedback->sentiment === 'negative' ? 'bg-rose-500' : 'bg-amber-500') }}"
                                        style="width: {{ $feedback->sentiment_score * 100 }}%"></div>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </div>

    <!-- Response Form -->
    @if(!$feedback->response && $feedback->status !== 'archived')
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Respond to Feedback</h3>
            </div>
            <form action="{{ route('feedback.respond', $feedback) }}" method="POST">
                @csrf
                <div class="card-body">
                    <div class="space-y-2">
                        <label for="response" class="form-label">Your Response</label>
                        <textarea 
                            name="response" 
                            id="response" 
                            rows="5" 
                            class="form-input @error('response') border-error @enderror"
                            placeholder="Write a response to this feedback..."
                            required
                        >{{ old('response') }}</textarea>
                        @error('response')
                            <p class="form-error">{{ $message }}</p>
                        @enderror
                        <p class="text-sm text-slate-500 dark:text-slate-400 mt-2">
                            This response will be recorded and can be shared with the member if needed.
                        </p>
                    </div>
                </div>
                <div class="card-footer flex justify-end gap-3">
                    <button type="submit" class="btn btn-primary">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6" />
                        </svg>
                        Submit Response
                    </button>
                </div>
            </form>
        </div>
    @endif

    <!-- Actions Card -->
    <div class="card">
        <div class="card-header">
            <h3 class="card-title">Actions</h3>
        </div>
        <div class="card-body">
            <div class="flex flex-wrap gap-3">
                @if($feedback->status !== 'resolved')
                    <form action="{{ route('feedback.resolve', $feedback) }}" method="POST" class="inline">
                        @csrf
                        @method('PATCH')
                        <button type="submit" class="btn btn-primary">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            Mark as Resolved
                        </button>
                    </form>
                @endif

                @if($feedback->status !== 'archived')
                    <form action="{{ route('feedback.archive', $feedback) }}" method="POST" class="inline">
                        @csrf
                        @method('PATCH')
                        <button type="submit" class="btn btn-secondary">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4" />
                            </svg>
                            Archive
                        </button>
                    </form>
                @endif

                @can('delete', $feedback)
                <form action="{{ route('feedback.destroy', $feedback) }}" method="POST" class="inline"
                    data-confirm="Are you sure you want to delete this feedback? This action cannot be undone.">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-danger">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                        </svg>
                        Delete
                    </button>
                </form>
                @endcan
            </div>
        </div>
    </div>

    <!-- Metadata -->
    <div class="card">
        <div class="card-header">
            <h3 class="card-title">Details</h3>
        </div>
        <div class="card-body">
            <dl class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <dt class="text-sm text-slate-500 dark:text-slate-400">Feedback ID</dt>
                    <dd class="font-mono text-sm">{{ $feedback->id }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-slate-500 dark:text-slate-400">Submitted</dt>
                    <dd>{{ $feedback->created_at->format('F j, Y \a\t g:i A') }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-slate-500 dark:text-slate-400">Category</dt>
                    <dd class="capitalize">{{ $feedback->category }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-slate-500 dark:text-slate-400">Status</dt>
                    <dd class="capitalize">{{ $feedback->status }}</dd>
                </div>
                @if($feedback->resolved_at)
                    <div>
                        <dt class="text-sm text-slate-500 dark:text-slate-400">Resolved At</dt>
                        <dd>{{ $feedback->resolved_at->format('F j, Y \a\t g:i A') }}</dd>
                    </div>
                @endif
                @if($feedback->source)
                    <div>
                        <dt class="text-sm text-slate-500 dark:text-slate-400">Source</dt>
                        <dd class="capitalize">{{ $feedback->source }}</dd>
                    </div>
                @endif
            </dl>
        </div>
    </div>
</div>
@endsection