<script data-website-template-runtime @cspNonce>
    // Saved pages have no owner JavaScript. Reveal generic template content
    // even when the original app bundle is no longer part of the document.
    document.querySelectorAll('[data-reveal]').forEach((item) => item.classList.add('is-visible'));
    // Template source was rendered in the owner's editor session. The server
    // already swaps the owner's CSRF tokens for this visitor's on forms that
    // post back to this site (WebsiteFullPageOverrideRenderer). Here the
    // platform locale form also gets this page's public return URL.
    document.querySelectorAll('[data-language-switcher]').forEach((select) => {
        const form = select.form;
        if (!form || form.getAttribute('action') !== @json(route('locale.update', absolute: false)) || form.method.toLowerCase() !== 'post') return;
        const token = form.elements.namedItem('_token');
        const redirect = form.elements.namedItem('redirect_to');
        if (token) token.value = @json(csrf_token());
        if (redirect) redirect.value = @json(request()->getRequestUri());
    });
</script>
@include('tenant.templates.partials.strength-navigation-script')
@include('tenant.templates.partials.boutique-navigation-script')
@include('tenant.templates.partials.strength-reveal-script')
@include('tenant.templates.partials.language-switcher-script')
