@extends('layouts.app')

@section('title', 'Database Cleanup')

@section('content')
<div class="space-y-6">
    <div class="app-page-head">
        <div>
            <h1 class="app-page-title">Database Cleanup</h1>
            <p class="app-page-sub">Maintenance tools for keeping your database and fingerprint engine in sync.</p>
        </div>
        <a href="{{ route('settings.index') }}" class="app-btn app-btn-secondary">Back to Settings</a>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <!-- Fingerprint Engine Cleanup -->
        <div class="app-card !p-0 overflow-hidden">
            <div class="px-6 py-4 border-b border-neutral-100 dark:border-neutral-700">
                <h3 class="text-base font-semibold text-neutral-900 dark:text-white">Fingerprint Enrollments Cleanup</h3>
            </div>
            <div class="p-6 space-y-4">
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    If a member is deleted from the database, the fingerprint engine can still have an enrollment for their old
                    user ID. That can cause fingerprint check-in to return a user ID that no longer exists.
                </p>

                <div class="text-sm text-gray-500 dark:text-gray-400">
                    <div><span class="font-medium">Gym:</span> {{ $gym->name }} (ID: {{ $gym->id }})</div>
                    <div><span class="font-medium">Soft-deleted users:</span> {{ $deletedUsersCount }}</div>
                </div>

                <form method="POST" action="{{ route('settings.database-cleanup.biometric') }}"
                      data-confirm="This will remove fingerprint enrollments for user IDs that no longer exist in the database for this gym. Continue?">
                    @csrf
                    <button type="submit" class="btn-danger">
                        Clean up fingerprint enrollments
                    </button>
                </form>

                <div class="pt-4 border-t border-gray-200 dark:border-gray-700">
                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        <span class="font-medium">Danger zone:</span> Reset all fingerprint enrollments for this gym.
                        This will clear the engine’s enrollments for Gym ID {{ $gym->id }} and members will need to re-enroll.
                    </p>

                    <form method="POST" action="{{ route('settings.database-cleanup.biometric.reset') }}"
                          class="mt-3"
                          data-confirm="This will RESET all fingerprint enrollments for this gym (Gym ID {{ $gym->id }}). Members will need to re-enroll fingerprints. Continue?">
                        @csrf
                        <button type="submit" class="btn-danger">
                            Reset fingerprint enrollments
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- App Database Cleanup -->
        <div class="app-card !p-0 overflow-hidden">
            <div class="px-6 py-4 border-b border-neutral-100 dark:border-neutral-700">
                <h3 class="text-base font-semibold text-neutral-900 dark:text-white">App Database Cleanup</h3>
            </div>
            <div class="p-6 space-y-4">
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    Permanently delete records that were previously soft-deleted and are older than a retention window.
                    This cannot be undone.
                </p>

                <form method="POST" action="{{ route('settings.database-cleanup.run') }}"
                      data-confirm="This will permanently delete soft-deleted records older than the chosen retention period for this gym. Continue?">
                    @csrf

                    <div class="flex items-center gap-3">
                        <label for="retention_days" class="text-sm font-medium text-gray-700 dark:text-gray-200">Retention (days)</label>
                        <input id="retention_days" name="retention_days" type="number" min="1" max="3650" value="30" class="form-input w-32" />
                    </div>

                    <button type="submit" class="btn-danger mt-4">
                        Run database cleanup
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
