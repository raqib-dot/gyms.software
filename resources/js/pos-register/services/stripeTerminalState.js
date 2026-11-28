export function formatStripeTerminalStatus(status = '') {
    const normalized = String(status || '').trim().toLowerCase();
    switch (normalized) {
        case 'requires_payment_method':
            return 'Waiting for card';
        case 'requires_confirmation':
            return 'Confirming payment';
        case 'processing':
            return 'Processing payment';
        case 'requires_capture':
            return 'Authorised';
        case 'succeeded':
            return 'Payment approved';
        case 'canceled':
            return 'Cancelled';
        default:
            return normalized === '' ? 'In progress' : normalized.replace(/_/g, ' ');
    }
}

/**
 * Whether the tip may change in this phase of a reader payment. The reader is
 * sent its amount once, when the payment is started, so while it holds one the
 * tip must stay as it is: 'reader' while the reader is being started, waits
 * for the card or is being cancelled, 'charged' once the card has paid, null
 * when no amount is out on the reader (idle, busy, cancelled, failed).
 */
export function terminalTipLockForPhase(phase = '') {
    const normalized = String(phase || '');
    if (normalized === 'succeeded') return 'charged';
    return ['starting', 'waiting', 'canceling'].includes(normalized) ? 'reader' : null;
}

function humanTerminalText(value = '') {
    return String(value || '').trim().toLowerCase().replace(/_/g, ' ');
}

function readerLabel(payload = {}) {
    return String(payload?.reader?.label || payload?.reader_label || '').trim();
}

function readerStateText(payload = {}) {
    const type = humanTerminalText(payload?.reader_action_type);
    const status = humanTerminalText(payload?.reader_action_status);
    const text = [type, status].filter(Boolean).join(' ');

    return text ? `Reader state: ${text}` : '';
}

function actionFailureText(payload = {}) {
    const message = String(payload?.reader_action_failure_message || '').trim();
    if (message !== '') {
        return message;
    }

    return humanTerminalText(payload?.reader_action_failure_code);
}

function joinDetailParts(parts = []) {
    return parts
        .map((part) => String(part || '').trim())
        .filter(Boolean)
        .reduce((carry, part) => {
            if (carry === '') {
                return part;
            }

            return /[.!?]$/.test(carry) ? `${carry} ${part}` : `${carry}. ${part}`;
        }, '');
}

function terminalApprovalText(payload = {}) {
    const amountReceived = Number(payload?.amount_received || 0);
    if (!Number.isFinite(amountReceived) || amountReceived <= 0) {
        return 'Terminal approved';
    }

    const currency = String(payload?.currency || 'GBP').trim().toUpperCase() || 'GBP';

    return `Terminal approved ${currency} ${(amountReceived / 100).toFixed(2)}`;
}

function hasReaderCancel(payload = {}) {
    const haystack = [
        payload?.reader_action_status,
        payload?.reader_action_failure_code,
        payload?.reader_action_failure_message,
    ].map((part) => String(part || '').toLowerCase()).join(' ');

    return haystack.includes('cancel');
}

function cancelledStatusText(payload = {}) {
    const label = readerLabel(payload);

    return label ? `Cancelled on ${label}` : 'Cancelled';
}

export function interpretTerminalPaymentPoll(payload = {}) {
    const status = String(payload?.status || '').trim().toLowerCase();
    const readerActionType = String(payload?.reader_action_type || '').trim().toLowerCase();
    const readerActionStatus = String(payload?.reader_action_status || '').trim().toLowerCase();
    const processingOnReader = readerActionType === 'process_payment_intent'
        && ['in_progress', 'pending'].includes(readerActionStatus);
    const detailText = readerStateText(payload);

    if (status === 'succeeded') {
        return {
            outcome: 'succeeded',
            statusText: formatStripeTerminalStatus(status),
            detailText: terminalApprovalText(payload),
            tone: 'success',
        };
    }

    if (status === 'requires_capture') {
        return {
            outcome: 'failed',
            statusText: formatStripeTerminalStatus(status),
            detailText: joinDetailParts(['PaymentIntent state: requires capture', detailText]),
            tone: 'warning',
        };
    }

    if (status === 'canceled') {
        return {
            outcome: 'failed',
            statusText: formatStripeTerminalStatus(status),
            detailText: joinDetailParts(['PaymentIntent state: canceled', detailText]),
            tone: 'error',
        };
    }

    if (status === 'requires_payment_method' && !processingOnReader && readerActionType !== '') {
        const failureText = actionFailureText(payload);
        const cancelled = hasReaderCancel(payload);

        return {
            outcome: 'failed',
            statusText: cancelled ? cancelledStatusText(payload) : 'Payment not completed',
            detailText: joinDetailParts([failureText, detailText]),
            tone: 'error',
        };
    }

    // Mobile (Bluetooth) readers collect via the till's Terminal SDK, so the
    // poll payload never carries reader_action_* fields — a card decline is
    // only visible as last_payment_error on the intent itself.
    const lastPaymentError = String(payload?.last_payment_error_message || payload?.last_payment_error_code || '').trim();
    if (status === 'requires_payment_method' && readerActionType === '' && lastPaymentError !== '') {
        return {
            outcome: 'failed',
            statusText: 'Payment not completed',
            detailText: joinDetailParts([
                String(payload?.last_payment_error_message || '').trim() || humanTerminalText(payload?.last_payment_error_code),
                detailText,
            ]),
            tone: 'error',
        };
    }

    return {
        outcome: 'pending',
        statusText: formatStripeTerminalStatus(status),
        detailText,
        tone: 'ready',
    };
}
