// The CSP allows no 'unsafe-inline' scripts, so onclick/onsubmit/onerror
// attributes in Blade never run. Views declare these small behaviours as data
// attributes instead and this module handles them for every page.

// <form data-confirm="Are you sure?">, or on one submit button when only that button needs asking.
document.addEventListener('submit', (event) => {
    const message = event.submitter?.dataset.confirm
        ?? (event.target instanceof HTMLFormElement ? event.target.dataset.confirm : undefined);
    if (message && !window.confirm(message)) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}, true);

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) {
        return;
    }

    // <button data-dismiss> removes its parent; data-dismiss=".selector" removes the closest match.
    const dismiss = event.target.closest('[data-dismiss]');
    if (dismiss) {
        const selector = dismiss.dataset.dismiss;
        (selector ? dismiss.closest(selector) : dismiss.parentElement)?.remove();
        return;
    }

    // <button data-password-toggle="password"> shows/hides that input; swaps [data-eye]/[data-eye-off] icons.
    const passwordToggle = event.target.closest('[data-password-toggle]');
    if (passwordToggle) {
        const input = document.getElementById(passwordToggle.dataset.passwordToggle);
        if (!input) {
            return;
        }
        const showing = input.type === 'text';
        input.type = showing ? 'password' : 'text';
        passwordToggle.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
        passwordToggle.querySelector('[data-eye]')?.classList.toggle('hidden', !showing);
        passwordToggle.querySelector('[data-eye-off]')?.classList.toggle('hidden', showing);
        return;
    }

    // <div data-focus="input-id"> focuses that input when clicked.
    const focus = event.target.closest('[data-focus]');
    if (focus) {
        document.getElementById(focus.dataset.focus)?.focus();
    }
});

// <img data-fallback-next> hides itself and shows its next sibling if it fails to load.
const showImageFallback = (img) => {
    img.style.display = 'none';
    if (img.nextElementSibling instanceof HTMLElement) {
        img.nextElementSibling.style.display = 'flex';
    }
};

document.addEventListener('error', (event) => {
    if (event.target instanceof HTMLImageElement && event.target.hasAttribute('data-fallback-next')) {
        showImageFallback(event.target);
    }
}, true);

// Module scripts run after parsing, so an image may already have failed.
document.querySelectorAll('img[data-fallback-next]').forEach((img) => {
    if (img.complete) {
        img.decode().catch(() => showImageFallback(img));
    }
});
