<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ data_get($supportPayload, 'meta.title', __('member_portal.support.cases_title')) }}</title>
    <meta name="robots" content="noindex, nofollow, noarchive">
    <link rel="canonical" href="{{ request()->fullUrl() }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800&display=swap" rel="stylesheet" />
    @vite('resources/js/member-portal-support/index.jsx')
</head>
<body data-member-portal-shell="support">
    <div id="member-portal-support-root"></div>

    <script @cspNonce type="application/json" id="member-portal-support-props">
        @json($supportPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div style="padding: 2rem; font-family: sans-serif;">
            <h1>{{ data_get($supportPayload, 'case.subject', __('member_portal.support.cases_title')) }}</h1>
            <p>This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
</body>
</html>
