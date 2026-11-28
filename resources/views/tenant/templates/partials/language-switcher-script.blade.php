<script @cspNonce>
            if (!window.__languageSwitcherBound) {
                window.__languageSwitcherBound = true;
                document.addEventListener('change', function (event) {
                    var select = event.target;
                    if (select instanceof HTMLSelectElement && select.hasAttribute('data-language-switcher') && select.form) {
                        select.form.submit();
                    }
                });
            }
        </script>
