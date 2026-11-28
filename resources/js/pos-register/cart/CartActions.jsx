// @ts-check
import React, { useState } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { selectCartTotals } from '../store/slices/cart.slice.js';
import { postJson } from '../services/api.js';
import { formatMoney } from '../util/money.js';
import { heldBillItems, holdNeedsMember } from '../store/slices/orderHub.slice.js';

/**
 * Footer buttons on the cart panel: Hold (server sync endpoint), Clear,
 * Pay (opens the checkout modal). Recall opens the held-bills drawer.
 */
export default function CartActions({ onOpenRecall }) {
    const lines = useStore((s) => s.cart.lines);
    const cartId = useStore((s) => s.cart.cartId);
    const customerId = useStore((s) => s.cart.customerId);
    const holdSaleId = useStore((s) => s.cart.holdSaleId);
    const renewMembershipId = useStore((s) => s.cart.renewMembershipId);
    const discount = useStore(useShallow((s) => s.cart.discount));
    const salesChannelCode = useStore((s) => s.cart.salesChannelCode);
    const orderNoteDraft = useStore((s) => s.cart.orderNoteDraft);
    const registerId = useStore((s) => s.bootstrap.config?.registerId);
    const totals = useStore(useShallow(selectCartTotals));
    const clearCart = useStore((s) => s.cart.clearCart);
    const reset = useStore((s) => s.cart.reset);
    const openForMethod = useStore((s) => s.checkout.openForMethod);
    const openCustomer = useStore((s) => s.customer?.openModal);
    const toast = useStore((s) => s.ui.toast);
    const online = useStore((s) => s.offline.online);

    const [holdBusy, setHoldBusy] = useState(false);

    const isEmpty = lines.length === 0;
    // Hold requires a synchronous POST — the EventProcessor only acts on
    // sale.checkout events, so offline holds would silently fall on the
    // floor. Cash checkout still works offline via the queued outbox.
    const holdDisabled = isEmpty || holdBusy || !online;

    /**
     * Hold the cart so the cashier can park it and serve someone else.
     * The bill is recalled from the Order Hub when the customer comes
     * back to pay.
     */
    async function holdSale() {
        if (holdDisabled) return;
        if (!online) {
            toast('warning', 'Hold needs an internet connection. Take payment via cash to keep working offline.');
            return;
        }
        if (holdNeedsMember(lines, customerId)) {
            toast('warning', 'Choose the member this membership is for, then hold the bill.', 5000);
            openCustomer?.();
            return;
        }
        setHoldBusy(true);
        try {
            const payload = {
                cart_id: cartId,
                items: heldBillItems(lines),
                discount,
                customer_id: customerId,
                // Parked with the bill so it is still a renewal when it is
                // recalled, not a second membership.
                renew_membership_id: renewMembershipId,
                hold_sale_id: holdSaleId,
                order_context: {
                    sales_channel_code: salesChannelCode,
                    note: orderNoteDraft,
                },
            };
            const res = await postJson(`/pos/register/${registerId}/orders/hold`, payload);
            const newSaleId = res?.sale?.id;
            toast('success', `Bill held (#${newSaleId || '?'}).`);
            reset();
        } catch (err) {
            // Kiosk-mode tabs hit the owner-auth route and surface 401/419
            // here. The cashier sees a misleading "CSRF" message — clarify
            // what's actually happening so they don't think a token expired.
            const isAuthFailure = err?.status === 401 || err?.status === 403 || err?.status === 419;
            const msg = isAuthFailure
                ? 'Hold is owner-mode only on this register. Sign in as the register owner to hold bills.'
                : (err?.message || 'Failed to hold bill.');
            toast('error', msg);
        } finally {
            setHoldBusy(false);
        }
    }

    return (
        <div className="pos-react-cart__actions">
            <button
                type="button"
                className="pos-react-cart__action pos-react-cart__action--secondary"
                onClick={onOpenRecall}
            >
                Recall
            </button>
            <button
                type="button"
                className="pos-react-cart__action pos-react-cart__action--secondary"
                onClick={clearCart}
                disabled={isEmpty}
            >
                Clear
            </button>
            {/* Plain secondary button — the pos-react-cart__hold-btn class only
                squared off the right corners so Hold could butt against the
                second button that used to sit beside it. */}
            <button
                type="button"
                className="pos-react-cart__action pos-react-cart__action--secondary"
                onClick={() => holdSale()}
                disabled={holdDisabled}
                title={!online
                    ? 'Hold needs internet — take payment to keep working offline'
                    : 'Hold this bill — the customer can pay later'}
            >
                {holdBusy ? 'Holding…' : !online ? 'Hold (online)' : 'Hold'}
            </button>
            <button
                type="button"
                className="pos-react-cart__action pos-react-cart__action--primary"
                onClick={() => openForMethod()}
                disabled={isEmpty}
            >
                Pay {formatMoney(totals.total)}
            </button>
        </div>
    );
}
