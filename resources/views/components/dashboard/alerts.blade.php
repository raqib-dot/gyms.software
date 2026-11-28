@props(['alerts' => []])

@if(count($alerts) > 0)
<div class="space-y-4">
    @foreach($alerts as $alert)
    <div class="bg-{{ $alert['type'] ?? 'amber' }}-50 dark:bg-{{ $alert['type'] ?? 'amber' }}-900/20 border border-{{ $alert['type'] ?? 'amber' }}-200 dark:border-{{ $alert['type'] ?? 'amber' }}-800/30 rounded-xl p-4">
        <div class="flex items-start gap-3">
            <div class="flex-shrink-0">
                @if(($alert['type'] ?? 'warning') === 'error')
                <svg class="w-5 h-5 text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z"/>
                </svg>
                @elseif(($alert['type'] ?? 'warning') === 'success')
                <svg class="w-5 h-5 text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                @else
                <svg class="w-5 h-5 text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z"/>
                </svg>
                @endif
            </div>
            <div class="flex-1 min-w-0">
                <h4 class="text-sm font-semibold text-{{ $alert['type'] ?? 'amber' }}-800 dark:text-{{ $alert['type'] ?? 'amber' }}-200">
                    {{ $alert['title'] ?? 'Alert' }}
                </h4>
                <p class="text-sm text-{{ $alert['type'] ?? 'amber' }}-700 dark:text-{{ $alert['type'] ?? 'amber' }}-300 mt-1">
                    {{ $alert['message'] ?? '' }}
                </p>
                @if(isset($alert['timestamp']))
                <p class="text-xs text-{{ $alert['type'] ?? 'amber' }}-600 dark:text-{{ $alert['type'] ?? 'amber' }}-400 mt-2">
                    {{ $alert['timestamp']->diffForHumans() }}
                </p>
                @endif
            </div>
            <button type="button" class="flex-shrink-0 text-{{ $alert['type'] ?? 'amber' }}-400 hover:text-{{ $alert['type'] ?? 'amber' }}-600 dark:hover:text-{{ $alert['type'] ?? 'amber' }}-300 transition-colors" data-dismiss=".space-y-4 > div">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        </div>
    </div>
    @endforeach
</div>
@endif

@push('scripts')
<script @cspNonce>
document.addEventListener('DOMContentLoaded', () => {
    const alertsContainer = document.querySelector('.space-y-4');

    if (!alertsContainer) return;

    // Function to add new alert
    function addAlert(alert) {
        const alertElement = document.createElement('div');
        const type = alert.type || 'warning';
        const typeClasses = {
            error: 'red',
            success: 'emerald',
            warning: 'amber',
            info: 'blue'
        };
        const color = typeClasses[type] || 'amber';

        alertElement.className = `bg-${color}-50 dark:bg-${color}-900/20 border border-${color}-200 dark:border-${color}-800/30 rounded-xl p-4 animate-fade-in`;
        alertElement.innerHTML = `
            <div class="flex items-start gap-3">
                <div class="flex-shrink-0">
                    ${type === 'error' ? `
                        <svg class="w-5 h-5 text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z"/>
                        </svg>
                    ` : type === 'success' ? `
                        <svg class="w-5 h-5 text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                    ` : `
                        <svg class="w-5 h-5 text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z"/>
                        </svg>
                    `}
                </div>
                <div class="flex-1 min-w-0">
                    <h4 class="text-sm font-semibold text-${color}-800 dark:text-${color}-200">
                        ${alert.title || 'Alert'}
                    </h4>
                    <p class="text-sm text-${color}-700 dark:text-${color}-300 mt-1">
                        ${alert.message || ''}
                    </p>
                    <p class="text-xs text-${color}-600 dark:text-${color}-400 mt-2">
                        just now
                    </p>
                </div>
                <button type="button" class="flex-shrink-0 text-${color}-400 hover:text-${color}-600 dark:hover:text-${color}-300 transition-colors" data-dismiss=".space-y-4 > div">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
        `;

        // Insert at the top
        alertsContainer.insertBefore(alertElement, alertsContainer.firstChild);

        // Auto-remove after 10 seconds
        setTimeout(() => {
            if (alertElement.parentNode) {
                alertElement.remove();
            }
        }, 10000);
    }

    // Listen for real-time alert events
    if (typeof Echo !== 'undefined') {
        Echo.private('gym.{{ auth()->user()->gym_id }}')
            .listen('PaymentFailed', (e) => {
                addAlert({
                    type: 'error',
                    title: 'Payment Failed',
                    message: `Payment failed for ${e.payment?.user?.full_name || 'a user'}. Amount: £${e.payment?.amount || 'N/A'}`
                });
            })
            .listen('CheckInException', (e) => {
                addAlert({
                    type: 'warning',
                    title: 'Check-in Failed',
                    message: `Failed check-in attempt: ${e.exception?.message || 'Unknown error'}`
                });
            })
            .listen('MembershipExpiring', (e) => {
                addAlert({
                    type: 'warning',
                    title: 'Membership Expiring',
                    message: `Membership for ${e.membership?.user?.full_name || 'a member'} expires soon.`
                });
            })
            .listen('TransactionCompleted', (e) => {
                if (e.transaction?.payment_status === 'failed') {
                    addAlert({
                        type: 'error',
                        title: 'Transaction Failed',
                        message: `Transaction #${e.transaction?.id || 'N/A'} failed.`
                    });
                }
            });
    }
});
</script>
@endpush
