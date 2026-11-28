@once
<script @cspNonce>
document.addEventListener('DOMContentLoaded', function () {
    if (window.__hardwareCartReady) return;
    window.__hardwareCartReady = true;

    const storageKey = 'hardware.cart.v1';
    const storage = (() => {
        try {
            return window.localStorage;
        } catch (e) {
            return null;
        }
    })();

    const readStoredCart = () => {
        if (!storage) return new Map();

        try {
            const raw = storage.getItem(storageKey);
            const parsed = raw ? JSON.parse(raw) : [];

            return Array.isArray(parsed)
                ? parsed.reduce((cart, item) => {
                    const normalised = normaliseItem(item);
                    if (normalised) cart.set(normalised.id, normalised);

                    return cart;
                }, new Map())
                : new Map();
        } catch (e) {
            return new Map();
        }
    };

    const writeStoredCart = (cart) => {
        if (!storage) return;

        try {
            if (cart.size === 0) {
                storage.removeItem(storageKey);
                return;
            }

            storage.setItem(storageKey, JSON.stringify(Array.from(cart.values())));
        } catch (e) {
            // Ignore storage failures so the visible cart can still work.
        }
    };

    function normaliseItem(value) {
        const id = String(value?.id || '').trim();
        const quantity = Math.min(Math.max(Number.parseInt(value?.quantity || 1, 10), 1), 99);
        const price = Number(value?.price || 0);

        if (!id || !Number.isFinite(price) || !Number.isFinite(quantity)) {
            return null;
        }

        const image = String(value?.image || '').trim();

        return {
            id,
            name: String(value?.name || 'Hardware item'),
            sku: String(value?.sku || ''),
            price: Math.max(price, 0),
            currency: String(value?.currency || 'GBP').toUpperCase(),
            quantity,
            // Only same-site or https pictures are shown in the cart.
            image: /^(https?:\/\/|\/)/i.test(image) ? image : '',
        };
    }

    const thumbSvg = '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" /></svg>';
    const removeSvg = '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>';

    const formatMoney = (amount, currency) => {
        try {
            return new Intl.NumberFormat('en-GB', { style: 'currency', currency: currency || 'GBP' }).format(amount);
        } catch (e) {
            return String.fromCharCode(163) + amount.toFixed(2);
        }
    };

    const escapeHtml = (value) => String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');

    const cart = readStoredCart();

    document.querySelectorAll('[data-hardware-cart][data-cart-clear-on-load="1"]').forEach(() => {
        cart.clear();
        writeStoredCart(cart);
    });

    const updateCartBadges = () => {
        const itemCount = Array.from(cart.values()).reduce((sum, item) => sum + item.quantity, 0);
        const label = itemCount === 1 ? 'item' : 'items';

        document.querySelectorAll('[data-cart-global-count]').forEach((badge) => {
            badge.textContent = itemCount;
        });

        document.querySelectorAll('[data-cart-global-count-label], [data-cart-count-label]').forEach((badge) => {
            badge.textContent = label;
        });

        document.querySelectorAll('[data-cart-count]').forEach((badge) => {
            badge.textContent = itemCount;
        });
    };

    const syncFields = (fields) => {
        fields.innerHTML = '';
        Array.from(cart.values()).forEach((item, index) => {
            [['id', item.id], ['quantity', item.quantity]].forEach(([key, value]) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = `items[${index}][${key}]`;
                input.value = value;
                fields.appendChild(input);
            });
        });
    };

    const renderCartForms = () => {
        const items = Array.from(cart.values());
        const subtotal = items.reduce((sum, item) => sum + (item.price * item.quantity), 0);
        const currency = items[0]?.currency || 'GBP';

        updateCartBadges();

        document.querySelectorAll('[data-hardware-cart]').forEach((root) => {
            const lines = root.querySelector('[data-cart-lines]');
            const fields = root.querySelector('[data-cart-fields]');
            const empty = root.querySelector('[data-cart-empty]');
            const total = root.querySelector('[data-cart-total]');
            const submit = root.querySelector('[data-cart-submit]');
            const clear = root.querySelector('[data-cart-clear]');

            if (!lines || !fields || !empty || !total || !submit || !clear) {
                return;
            }

            total.textContent = formatMoney(subtotal, currency);
            root.querySelectorAll('[data-cart-subtotal]').forEach((node) => {
                node.textContent = formatMoney(subtotal, currency);
            });
            empty.classList.toggle('hidden', items.length > 0);
            root.querySelectorAll('[data-cart-when-filled]').forEach((node) => {
                node.classList.toggle('hidden', items.length === 0);
            });
            submit.disabled = items.length === 0;
            clear.disabled = items.length === 0;

            lines.innerHTML = items.map((item) => `
                <div class="app-hwcart-line" data-cart-line="${escapeHtml(item.id)}">
                    <div class="app-hwcart-thumb">
                        ${item.image ? `<img src="${escapeHtml(item.image)}" alt="" loading="lazy">` : thumbSvg}
                    </div>
                    <div class="min-w-0">
                        <p class="app-hwcart-name">${escapeHtml(item.name)}</p>
                        ${item.sku ? `<p class="app-hwcart-sku">${escapeHtml(item.sku)}</p>` : ''}
                        <p class="app-hwcart-unit">${formatMoney(item.price, item.currency)} each</p>
                    </div>
                    <div class="app-hwcart-line-side">
                        <p class="app-hwcart-line-price">${formatMoney(item.price * item.quantity, item.currency)}</p>
                        <div class="app-hwcart-line-tools">
                            <div class="app-hwcart-qty" role="group" aria-label="Quantity of ${escapeHtml(item.name)}">
                                <button type="button" data-cart-decrement="${escapeHtml(item.id)}" aria-label="Decrease ${escapeHtml(item.name)}">&minus;</button>
                                <span class="app-hwcart-qty-v">${item.quantity}</span>
                                <button type="button" data-cart-increment="${escapeHtml(item.id)}" aria-label="Increase ${escapeHtml(item.name)}" ${item.quantity >= 99 ? 'disabled' : ''}>+</button>
                            </div>
                            <button type="button" class="app-hwcart-remove" data-cart-remove="${escapeHtml(item.id)}">${removeSvg}Remove</button>
                        </div>
                    </div>
                </div>
            `).join('');

            syncFields(fields);
        });
    };

    const persistAndRender = () => {
        writeStoredCart(cart);
        renderCartForms();
    };

    document.querySelectorAll('[data-cart-add]').forEach((button) => {
        button.addEventListener('click', () => {
            const item = normaliseItem({
                id: button.dataset.productId,
                name: button.dataset.productName,
                sku: button.dataset.productSku,
                price: button.dataset.productPrice,
                currency: button.dataset.productCurrency,
                image: button.dataset.productImage,
                quantity: 1,
            });

            if (!item) return;

            const existing = cart.get(item.id);
            if (existing) {
                existing.quantity = Math.min(existing.quantity + 1, 99);
            } else {
                cart.set(item.id, item);
            }

            persistAndRender();

            if (button.dataset.cartRedirect) {
                window.location.href = button.dataset.cartRedirect;
            }
        });
    });

    document.querySelectorAll('[data-cart-lines]').forEach((lines) => {
        lines.addEventListener('click', (event) => {
            const button = event.target.closest('button');
            if (!button) return;

            const increment = button.dataset.cartIncrement;
            const decrement = button.dataset.cartDecrement;
            const remove = button.dataset.cartRemove;
            const id = String(increment || decrement || remove || '');
            const item = cart.get(id);
            if (!item) return;

            if (increment) item.quantity = Math.min(item.quantity + 1, 99);
            if (decrement) item.quantity -= 1;
            if (remove || item.quantity < 1) cart.delete(id);

            persistAndRender();
        });
    });

    document.querySelectorAll('[data-cart-clear]').forEach((clear) => {
        clear.addEventListener('click', () => {
            cart.clear();
            persistAndRender();
        });
    });

    document.querySelectorAll('[data-cart-form]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (cart.size === 0) {
                event.preventDefault();
                return;
            }

            const fields = form.querySelector('[data-cart-fields]');
            if (fields) syncFields(fields);

            // The order is saved and the owner goes straight to Stripe, so
            // the cart is emptied now rather than on a page that may never load.
            cart.clear();
            writeStoredCart(cart);
        });
    });

    renderCartForms();
});
</script>
@endonce
