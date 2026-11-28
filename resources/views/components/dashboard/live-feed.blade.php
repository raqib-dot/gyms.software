@props(['activity' => []])

<div class="bg-white rounded-xl overflow-hidden border border-neutral-200"
     style="box-shadow: rgba(19, 19, 22, 0.7) 0px 1px 5px -4px, rgba(34, 42, 53, 0.08) 0px 0px 0px 1px, rgba(34, 42, 53, 0.05) 0px 4px 8px 0px;">
    <div class="p-6 border-b border-neutral-100">
        <div class="flex items-center justify-between">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-lg bg-neutral-900 flex items-center justify-center"
                     style="box-shadow: rgba(255,255,255,0.15) 0px 2px 0px inset;">
                    <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                </div>
                <h3 class="text-lg font-semibold text-neutral-900">Live Activity Feed</h3>
            </div>
            <div class="flex items-center gap-4">
                <a href="{{ route('dashboard.activity') }}" class="text-sm font-medium text-neutral-600 hover:text-neutral-900">
                    History
                </a>
                <span class="relative flex h-2 w-2">
                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                    <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                </span>
                <span class="text-sm text-gray-500 dark:text-gray-400 font-medium">Live</span>
            </div>
        </div>
    </div>
    <div id="live-feed-container" class="max-h-96 overflow-y-auto">
        <div id="live-feed-list" class="divide-y divide-neutral-100">
            @forelse($activity as $event)
            @php
                /** @var \App\Models\CheckIn $checkIn */
                $checkIn = $event['check_in'];
                $type = (string) ($event['event_type'] ?? 'check_in');
                $eventAt = $event['event_at'] ?? ($checkIn->checked_in_at ?? $checkIn->created_at);

                $user = $checkIn->user;
                $name = $user?->full_name
                    ?? ($checkIn->is_guest ? ($checkIn->guest_name ?? 'Guest') : 'Unknown');

                if ($user?->first_name || $user?->last_name) {
                    $firstInitial = $user?->first_name ? mb_substr($user->first_name, 0, 1) : 'G';
                    $lastInitial = $user?->last_name ? mb_substr($user->last_name, 0, 1) : '';
                    $initials = trim($firstInitial . $lastInitial);
                } else {
                    $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
                    $firstInitial = isset($parts[0]) && $parts[0] !== '' ? mb_substr($parts[0], 0, 1) : 'G';
                    $lastInitial = isset($parts[1]) && $parts[1] !== '' ? mb_substr($parts[1], 0, 1) : '';
                    $initials = trim($firstInitial . $lastInitial);
                }

                // A sign-in the front desk stopped is not a failure by the member.
                $onHold = $checkIn->isHeldAtDeskAttempt() || $checkIn->desk_hold_state === \App\Models\CheckIn::HOLD_ON;
                $holdReleased = $checkIn->desk_hold_state === \App\Models\CheckIn::HOLD_RELEASED;
                $holdNote = $checkIn->desk_hold_note;

                $badgeClasses = match (true) {
                    $onHold => 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-300',
                    $holdReleased => 'bg-[#15803d] text-[#fb923c]',
                    $type === 'failed_check_in' => 'bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300',
                    $type === 'check_out' => 'bg-slate-100 text-slate-700 dark:bg-slate-700/40 dark:text-slate-200',
                    default => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-400',
                };
                $badgeLabel = match (true) {
                    $onHold => 'ON HOLD CANNOT EXIT',
                    $holdReleased => 'HOLD RELEASED',
                    $type === 'failed_check_in' => 'Failed',
                    $type === 'check_out' => 'Checked out',
                    default => 'Checked in',
                };

                $viewer = auth()->user();
                $canSeeWebcam = $viewer && ($viewer->isSoftwareAdmin() || $viewer->canManageGym());
                $webcamCaptureUrl = ($canSeeWebcam && $checkIn->webcamCapture)
                    ? route('webcam-captures.image', $checkIn->webcamCapture, false)
                    : null;
            @endphp
            <div class="p-5 hover:bg-neutral-50 transition-colors duration-200 group animate-fade-in">
                <div class="flex items-start gap-4">
                    <div class="w-10 h-10 rounded-full overflow-hidden bg-neutral-200 border border-neutral-200 flex items-center justify-center text-neutral-700 text-sm font-semibold flex-shrink-0 {{ $webcamCaptureUrl ? 'cursor-pointer' : '' }}" @if($webcamCaptureUrl) data-webcam-url="{{ $webcamCaptureUrl }}" data-webcam-name="{{ $name }}" @endif>
                        @if($webcamCaptureUrl)
                            <img src="{{ $webcamCaptureUrl }}" alt="{{ $name }}" class="w-full h-full object-cover" loading="lazy">
                        @else
                            {{ $initials !== '' ? $initials : '?' }}
                        @endif
                    </div>
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2 mb-1">
                            <p class="text-sm font-semibold text-neutral-900 truncate">
                                {{ $name }}
                            </p>
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full {{ $badgeClasses }}">
                                {{ $badgeLabel }}
                            </span>
                        </div>
                        @if($holdNote)
                            <p class="text-xs font-semibold text-amber-700 dark:text-amber-300">{{ $holdNote }}</p>
                        @endif
                        <p class="text-xs text-neutral-500 flex items-center gap-2">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                            </svg>
                            {{ $eventAt?->diffForHumans() ?? '' }}
                            @if($checkIn->check_in_method)
                            <span class="text-gray-300 dark:text-gray-600">•</span>
                            <span class="capitalize">{{ str_replace('_', ' ', $checkIn->check_in_method) }}</span>
                            @endif
                            @if($type === 'failed_check_in' && !$onHold && $checkIn->failure_reason_display)
                                <span class="text-gray-300 dark:text-gray-600">•</span>
                                <span class="text-rose-600 dark:text-rose-300">{{ $checkIn->failure_reason_display }}</span>
                            @endif
                        </p>
                    </div>
                </div>
            </div>
            @empty
            <div class="p-12 text-center">
                <div class="w-16 h-16 mx-auto rounded-full bg-neutral-100 border border-neutral-200 flex items-center justify-center mb-4">
                    <svg class="w-8 h-8 text-neutral-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                </div>
                <p class="text-neutral-500 font-medium">No recent activity</p>
                <p class="text-sm text-neutral-400 mt-1">Check-ins will appear here as they happen</p>
            </div>
            @endforelse
        </div>
    </div>
</div>

@push('scripts')
<script @cspNonce>
document.addEventListener('DOMContentLoaded', () => {
    const liveFeedList = document.getElementById('live-feed-list');
    const liveFeedContainer = document.getElementById('live-feed-container');

    if (!liveFeedList) return;

    function badgeFor(type, isHeld, holdReleased) {
        if (isHeld) {
            return { label: 'ON HOLD CANNOT EXIT', classes: 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-300' };
        }

        if (holdReleased) {
            return { label: 'HOLD RELEASED', classes: 'bg-[#15803d] text-[#fb923c]' };
        }

        switch (type) {
            case 'failed_check_in':
                return { label: 'Failed', classes: 'bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300' };
            case 'check_out':
                return { label: 'Checked out', classes: 'bg-slate-100 text-slate-700 dark:bg-slate-700/40 dark:text-slate-200' };
            default:
                return { label: 'Checked in', classes: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-400' };
        }
    }

    function renderActivityItem(item) {
        const badge = badgeFor(item.event_type, item.is_held, item.hold_released);
        const el = document.createElement('div');
        el.className = 'p-5 hover:bg-gray-50 dark:hover:bg-gray-700/50 transition-all duration-300 group animate-fade-in';

        const methodHtml = item.method
            ? `<span class="text-gray-300 dark:text-gray-600">•</span><span class="capitalize">${String(item.method).replaceAll('_', ' ')}</span>`
            : '';

        const noteHtml = item.hold_note
            ? `<p class="text-xs font-semibold text-amber-700 dark:text-amber-300">${item.hold_note}</p>`
            : '';

        const reasonHtml = (item.event_type === 'failed_check_in' && !item.is_held && item.failure_reason)
            ? `<span class="text-gray-300 dark:text-gray-600">•</span><span class="text-rose-600 dark:text-rose-300">${item.failure_reason}</span>`
            : '';

        const avatarHtml = item.webcam_capture_url
            ? `<img src="${item.webcam_capture_url}" alt="${item.name || 'Member'}" class="w-full h-full object-cover" loading="lazy">`
            : `${item.initials || '?'}`;

        el.innerHTML = `
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full overflow-hidden bg-neutral-200 border border-neutral-200 flex items-center justify-center text-neutral-700 text-sm font-semibold flex-shrink-0 ${item.webcam_capture_url ? 'cursor-pointer' : ''}" ${item.webcam_capture_url ? `data-webcam-url="${item.webcam_capture_url}" data-webcam-name="${item.name || 'Member'}"` : ''}>
                    ${avatarHtml}
                </div>
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2 mb-1">
                        <p class="text-sm font-semibold text-gray-900 dark:text-white truncate">
                            ${item.name || 'Unknown'}
                        </p>
                        <span class="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full ${badge.classes}">
                            ${badge.label}
                        </span>
                    </div>
                    ${noteHtml}
                    <p class="text-xs text-gray-500 dark:text-gray-400 flex items-center gap-2">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                        ${item.relative || ''}
                        ${methodHtml}
                        ${reasonHtml}
                    </p>
                </div>
            </div>
        `;

        return el;
    }

    async function refreshLiveFeed() {
        try {
            const response = await fetch('/dashboard/recent-check-ins?include_failed=1&include_checkouts=1', {
                headers: { 'Accept': 'application/json' },
            });

            if (!response.ok) {
                return;
            }

            const payload = await response.json();
            if (!payload || !payload.success || !Array.isArray(payload.data)) {
                return;
            }

            liveFeedList.innerHTML = '';
            for (const item of payload.data) {
                liveFeedList.appendChild(renderActivityItem(item));
            }
        } catch (e) {
            // Best-effort refresh; keep the last rendered list.
        }
    }

    refreshLiveFeed();
    setInterval(refreshLiveFeed, 15000);

    const modal = document.getElementById('webcam-modal');
    const modalImg = document.getElementById('webcam-modal-img');
    const modalTitle = document.getElementById('webcam-modal-title');

    function openWebcamModal({ url, name }) {
        if (!modal || !modalImg) return;
        modalImg.src = url;
        modalImg.alt = name || 'Webcam capture';
        if (modalTitle) modalTitle.textContent = name || 'Webcam capture';
        modal.classList.remove('hidden');
        // Prevent background scroll while modal is open.
        try { document.body.style.overflow = 'hidden'; } catch (e) {}
    }

    function closeWebcamModal() {
        if (!modal || !modalImg) return;
        modal.classList.add('hidden');
        modalImg.src = '';
        try { document.body.style.overflow = ''; } catch (e) {}
    }

    liveFeedList.addEventListener('click', (e) => {
        const el = e.target.closest('[data-webcam-url]');
        if (!el) return;
        openWebcamModal({
            url: el.getAttribute('data-webcam-url'),
            name: el.getAttribute('data-webcam-name') || '',
        });
    });

    document.getElementById('webcam-modal-close')?.addEventListener('click', closeWebcamModal);

    // Close when clicking outside the card.
    modal?.addEventListener('click', (e) => {
        const card = e.target.closest('#webcam-modal-card');
        if (!card) {
            closeWebcamModal();
        }
    });

    // Close on Escape.
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
            closeWebcamModal();
        }
    });

    // Listen for real-time check-in events
    if (typeof Echo !== 'undefined') {
        Echo.private('gym.{{ auth()->user()->gym_id }}')
            .listen('MemberCheckedIn', (e) => {
                refreshLiveFeed();
            })
            .listen('ClassAttendanceRecorded', (e) => {
                // Handle class attendance if needed
                if (e.attendance && e.attendance.check_in) {
                    refreshLiveFeed();
                }
            });
    }
});
</script>
@endpush

<!-- Webcam capture modal (shared by initial render + AJAX refresh items) -->
<div id="webcam-modal" class="fixed inset-0 bg-black/70 hidden z-50 p-4 sm:p-6">
    <div class="h-full w-full flex items-center justify-center">
        <div id="webcam-modal-card" class="bg-white dark:bg-gray-900 rounded-2xl shadow-xl max-w-4xl w-full max-h-[90vh] overflow-hidden flex flex-col">
            <div class="flex items-center justify-between px-5 py-4 border-b border-gray-200 dark:border-gray-800 flex-shrink-0">
                <div class="text-sm font-semibold text-gray-900 dark:text-white" id="webcam-modal-title">Webcam capture</div>
                <button type="button" id="webcam-modal-close" class="text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
            <div class="bg-black flex-1 overflow-auto">
                <img id="webcam-modal-img" src="" alt="Webcam capture" class="w-full h-auto object-contain" />
            </div>
        </div>
    </div>
</div>

<style>
@keyframes fade-in {
    from { opacity: 0; transform: translateY(-10px); }
    to { opacity: 1; transform: translateY(0); }
}
.animate-fade-in {
    animation: fade-in 0.5s ease-out;
}
</style>
