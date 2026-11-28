// @ts-check
import React, { useEffect, useMemo, useState, useRef } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { Elements, PaymentElement, useStripe, useElements } from '@stripe/react-stripe-js';
import { loadStripe } from '@stripe/stripe-js';
import { useStore } from '../hooks/useStore.js';
import { selectCartTotals } from '../store/slices/cart.slice.js';
import { postJson } from '../services/api.js';
import { formatMoney } from '../util/money.js';

const cardOnlyPaymentElementOptions = {
    wallets: { applePay: 'never', googlePay: 'never', link: 'never' },
};

function stripeConnectOptions(connectedAccountId) {
    const accountId = String(connectedAccountId || '').trim();
    return accountId.startsWith('acct_') ? { stripeAccount: accountId } : undefined;
}

const stripePromiseCache = new Map();
function getStripePromise(publishableKey, connectedAccountId) {
    const accountId = String(connectedAccountId || '').trim();
    const cacheKey = `${publishableKey}::${accountId}`;

    if (!stripePromiseCache.has(cacheKey) && publishableKey) {
        stripePromiseCache.set(cacheKey, loadStripe(publishableKey, stripeConnectOptions(connectedAccountId)));
    }

    return stripePromiseCache.get(cacheKey) || null;
}

export default function StripeWebCheckoutPanel() {
    const stripeConfig = useStore(useShallow((s) => s.bootstrap.config?.stripe));
    const registerId = useStore((s) => s.bootstrap.config?.registerId);
    const sessionId = useStore((s) => s.bootstrap.config?.posRegisterSessionId);
    const totals = useStore(useShallow(selectCartTotals));
    // Cashier-entered tip baked into the intent amount. Without this
    // the customer is charged the pre-tip total online too.
    const tipAmount = useStore((s) => Number(s.checkout?.tipAmount || 0));
    const grandTotal = Math.round((Number(totals.total || 0) + tipAmount) * 100) / 100;
    const cartId = useStore((s) => s.cart.cartId);

    const [intent, setIntent] = useState(null);
    const [intentError, setIntentError] = useState(null);
    const [creatingIntent, setCreatingIntent] = useState(false);
    // The charge amount the CURRENT intent was created for. When the tip/total
    // changes we must create a fresh intent for the new amount — otherwise the
    // customer is charged the stale amount while the button (and the recorded
    // sale) show the new one. A plain "create once" guard silently kept the old
    // amount.
    const createdForRef = useRef(null);

    const publishableKey = stripeConfig?.publishableKey || '';
    const connectedAccountId = intent?.connectedAccountId || '';
    const stripePromise = useMemo(() => getStripePromise(publishableKey, connectedAccountId), [publishableKey, connectedAccountId]);

    useEffect(() => {
        if (!stripeConfig?.intentUrl) {
            setIntentError('Stripe is not configured for this business.');
            return undefined;
        }
        if (grandTotal <= 0) {
            setIntentError('Cart total must be greater than zero.');
            return undefined;
        }
        // Already have a fresh intent for exactly this amount — keep it.
        if (createdForRef.current === grandTotal && intent?.clientSecret) {
            return undefined;
        }

        let cancelled = false;
        createdForRef.current = grandTotal;
        setIntent(null);
        setIntentError(null);
        setCreatingIntent(true);
        postJson(stripeConfig.intentUrl, {
            amount: grandTotal,
            pos_register_id: registerId,
            pos_register_session_id: sessionId,
            // Include the tip in the fingerprint so editing the tip
            // before swiping invalidates a stale intent.
            cart_fingerprint: `${cartId}-${grandTotal}`,
        })
            .then((res) => {
                if (cancelled) return;
                setIntent({
                    id: res?.payment_intent_id || res?.id || res?.payment_intent?.id,
                    clientSecret: res?.client_secret || res?.payment_intent?.client_secret,
                    connectedAccountId: res?.connected_account_id || res?.payment_intent?.connected_account_id || '',
                });
                setCreatingIntent(false);
            })
            .catch((err) => {
                if (cancelled) return;
                // Let the operator retry after a transient failure instead of
                // bricking the panel until checkout is reopened.
                createdForRef.current = null;
                setIntentError(err?.message || 'Could not create payment intent.');
                setCreatingIntent(false);
            });

        return () => {
            cancelled = true;
        };
    }, [stripeConfig, grandTotal, registerId, sessionId, cartId, intent?.clientSecret]);

    if (!publishableKey) {
        return <div className="pos-react-modal__error" role="alert">Stripe is not configured. Switch to cash for this sale.</div>;
    }
    if (creatingIntent) return <p className="pos-react-modal__lede">Initialising card payment…</p>;
    if (intentError) return <div className="pos-react-modal__error" role="alert">{intentError}</div>;
    if (!intent?.clientSecret || !stripePromise) return null;

    const options = { clientSecret: intent.clientSecret, appearance: { theme: 'flat' } };

    return (
        <Elements stripe={stripePromise} options={options} key={`${intent.clientSecret}:${connectedAccountId}`}>
            <StripeWebConfirmForm intentId={intent.id} />
        </Elements>
    );
}

function StripeWebConfirmForm({ intentId }) {
    const stripe = useStripe();
    const elements = useElements();
    const totals = useStore(useShallow(selectCartTotals));
    const tipAmount = useStore((s) => Number(s.checkout?.tipAmount || 0));
    const grandTotal = Math.round((Number(totals.total || 0) + tipAmount) * 100) / 100;
    const completeCardSale = useStore((s) => s.checkout.completeCardSale);
    const finalizeSale = useStore((s) => s.checkout.finalizeSale);

    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    // Set once Stripe has taken the money. From then on the button records
    // the sale against this payment and never charges the card again.
    const [charged, setCharged] = useState(false);

    const recordSale = async () => {
        setBusy(true);
        setError(null);
        try {
            await completeCardSale(intentId);
        } catch (err) {
            setError(`The card was charged ${formatMoney(grandTotal)}, but the sale was not recorded: ${err?.message || 'the server refused it.'} Do not take the card again.`);
        }
        setBusy(false);
    };

    const confirm = async () => {
        if (charged) {
            await recordSale();
            return;
        }
        if (!stripe || !elements) return;
        setBusy(true);
        setError(null);
        const result = await stripe.confirmPayment({
            elements,
            confirmParams: { return_url: window.location.href },
            redirect: 'if_required',
        });
        if (result.error) {
            setError(result.error.message || 'Card was declined.');
            setBusy(false);
            return;
        }
        const status = result?.paymentIntent?.status;
        if (status !== 'succeeded' && status !== 'requires_capture') {
            setError(`Unexpected payment status: ${status}`);
            setBusy(false);
            return;
        }
        setCharged(true);
        await recordSale();
    };

    return (
        <div className="pos-react-stripe-web">
            <PaymentElement options={cardOnlyPaymentElementOptions} />
            {error && <div className="pos-react-modal__error" role="alert">{error}</div>}
            <button
                type="button"
                className="pos-react-btn pos-react-btn--primary pos-react-stripe-web__pay"
                onClick={confirm}
                disabled={!stripe || !elements || busy}
            >
                {busy ? 'Processing…' : (charged ? 'Try recording the sale again' : `Charge ${formatMoney(grandTotal)}`)}
            </button>
        </div>
    );
}
