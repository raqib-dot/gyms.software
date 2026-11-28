@props([
    'title' => config('app.name', 'Gyms.Software'),
    'description' => 'Gym management software for memberships, classes, check-ins, payments, and reporting.',
    'keywords' => [],
    'image' => null,
    'logo' => null,
    'url' => null,
    'type' => 'website',
    'twitterCard' => 'summary_large_image',
    'noindex' => false,
    'siteName' => config('app.name', 'Gyms.Software'),
    'ogSiteName' => 'gyms.software',
    'imageAlt' => null,
    'twitterSite' => null,
    'twitterCreator' => null,
    'jsonLd' => null,
    'themeColor' => '#2563eb',
    'alternates' => [],
    'xDefault' => null,
    'faviconPath' => null,
])

@php
    $appName = config('app.name', 'Gyms.Software');
    $resolvedSiteName = trim((string) ($siteName ?? '')) !== '' ? trim((string) $siteName) : $appName;

    $normalizedTitle = trim((string) $title);
    $normalizedTitle = $normalizedTitle !== '' ? $normalizedTitle : $appName;

    $pageTitle = str_contains(strtolower($normalizedTitle), strtolower($resolvedSiteName))
        ? $normalizedTitle
        : $normalizedTitle . ' | ' . $resolvedSiteName;

    $normalizedDescription = trim((string) $description);

    if (is_array($keywords)) {
        $keywordsContent = implode(', ', array_values(array_filter(array_map(
            static fn ($keyword) => trim((string) $keyword),
            $keywords
        ))));
    } else {
        $keywordsContent = implode(', ', array_values(array_filter(array_map(
            static fn ($keyword) => trim((string) $keyword),
            explode(',', (string) $keywords)
        ))));
    }

    $canonicalUrl = match (true) {
        blank($url) => url()->current(),
        str_starts_with((string) $url, 'http://') || str_starts_with((string) $url, 'https://') => (string) $url,
        default => url((string) $url),
    };

    $resolveAbsoluteUrl = static function (mixed $value): ?string {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $candidate = trim($value);
        if (str_starts_with($candidate, 'http://') || str_starts_with($candidate, 'https://')) {
            return $candidate;
        }

        return url($candidate);
    };

    $alternateLinks = [];
    if (is_array($alternates)) {
        foreach ($alternates as $hreflang => $href) {
            if (!is_string($hreflang) || trim($hreflang) === '') {
                continue;
            }

            $resolvedHref = $resolveAbsoluteUrl($href);
            if ($resolvedHref === null) {
                continue;
            }

            $alternateLinks[trim($hreflang)] = $resolvedHref;
        }
    }

    $xDefaultUrl = $resolveAbsoluteUrl($xDefault);

    $withAssetVersion = static function (string $relativePath): string {
        $normalizedPath = ltrim($relativePath, '/');
        $absolutePath = public_path($normalizedPath);
        $version = @filemtime($absolutePath);

        return asset($normalizedPath) . ($version ? ('?v=' . $version) : '');
    };

    $faviconDirectory = trim(trim((string) $faviconPath), '/');
    $faviconAsset = static fn (string $filename): string => $withAssetVersion(
        ($faviconDirectory !== '' ? $faviconDirectory . '/' : '') . $filename
    );

    $resolveMetaAsset = static function (mixed $value, string $defaultRelativePath) use ($withAssetVersion): string {
        if (blank($value)) {
            return $withAssetVersion($defaultRelativePath);
        }

        $assetValue = trim((string) $value);

        if ($assetValue === '') {
            return $withAssetVersion($defaultRelativePath);
        }

        if (str_starts_with($assetValue, 'http://') || str_starts_with($assetValue, 'https://')) {
            return $assetValue;
        }

        return $withAssetVersion($assetValue);
    };

    $ogImage = $resolveMetaAsset($image, 'images/og-banner.jpg');
    $ogLogo = $resolveMetaAsset($logo, 'images/logo-blue.png');

    $secureOgImage = str_starts_with($ogImage, 'http://')
        ? (string) preg_replace('/^http:\/\//i', 'https://', $ogImage)
        : $ogImage;

    $secureOgLogo = str_starts_with($ogLogo, 'http://')
        ? (string) preg_replace('/^http:\/\//i', 'https://', $ogLogo)
        : $ogLogo;

    $resolvedImageAlt = trim((string) ($imageAlt ?? ''));
    $resolvedImageAlt = $resolvedImageAlt !== '' ? $resolvedImageAlt : $pageTitle;

    $ogImageExtension = strtolower(pathinfo((string) parse_url($ogImage, PHP_URL_PATH), PATHINFO_EXTENSION));
    $ogImageMime = match ($ogImageExtension) {
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'svg' => 'image/svg+xml',
        default => 'image/jpeg',
    };

    $jsonLdEntries = [];

    if (is_array($jsonLd)) {
        $jsonLdEntries = array_is_list($jsonLd) ? $jsonLd : [$jsonLd];
    }

    $siteDomain = parse_url((string) config('app.url', ''), PHP_URL_HOST);
    $resolvedOgSiteName = trim((string) ($ogSiteName ?? '')) !== ''
        ? trim((string) $ogSiteName)
        : ($siteDomain ?: 'gyms.software');

    $resolvedTwitterSite = trim((string) ($twitterSite ?? ''));
    $resolvedTwitterCreator = trim((string) ($twitterCreator ?? ''));

@endphp

<title>{{ $pageTitle }}</title>
<meta name="title" content="{{ $pageTitle }}">
<meta name="description" content="{{ $normalizedDescription }}">
@if($keywordsContent !== '')
<meta name="keywords" content="{{ $keywordsContent }}">
@endif
<meta name="author" content="{{ $resolvedSiteName }}">
<meta name="application-name" content="{{ $resolvedSiteName }}">
<meta name="theme-color" content="{{ $themeColor }}">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="canonical" href="{{ $canonicalUrl }}">
@foreach($alternateLinks as $hreflang => $alternateHref)
<link rel="alternate" hreflang="{{ $hreflang }}" href="{{ $alternateHref }}">
@endforeach
@if($xDefaultUrl !== null)
<link rel="alternate" hreflang="x-default" href="{{ $xDefaultUrl }}">
@endif

@if($noindex)
<meta name="robots" content="noindex, nofollow, noarchive">
@else
<meta name="robots" content="index, follow, max-image-preview:large">
@endif

<meta property="og:type" content="{{ $type }}">
<meta property="og:url" content="{{ $canonicalUrl }}">
<meta property="og:title" content="{{ $pageTitle }}">
<meta property="og:description" content="{{ $normalizedDescription }}">
<meta property="og:image" content="{{ $ogImage }}">
<meta property="og:image:secure_url" content="{{ $secureOgImage }}">
<meta property="og:logo" content="{{ $ogLogo }}">
<meta property="og:logo:secure_url" content="{{ $secureOgLogo }}">
<meta property="og:image:type" content="{{ $ogImageMime }}">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="{{ $resolvedImageAlt }}">
<meta property="og:site_name" content="{{ $resolvedOgSiteName }}">
<meta property="og:locale" content="{{ str_replace('_', '-', app()->getLocale()) }}">

<meta name="twitter:card" content="{{ $twitterCard }}">
<meta name="twitter:url" content="{{ $canonicalUrl }}">
<meta name="twitter:title" content="{{ $pageTitle }}">
<meta name="twitter:description" content="{{ $normalizedDescription }}">
<meta name="twitter:image" content="{{ $ogImage }}">
<meta name="twitter:image:alt" content="{{ $resolvedImageAlt }}">
@if($resolvedTwitterSite !== '')
<meta name="twitter:site" content="{{ $resolvedTwitterSite }}">
@endif
@if($resolvedTwitterCreator !== '')
<meta name="twitter:creator" content="{{ $resolvedTwitterCreator }}">
@endif

<link rel="shortcut icon" type="image/png" href="{{ $faviconAsset('favicon-32x32.png') }}">
<link rel="icon" type="image/png" sizes="16x16" href="{{ $faviconAsset('favicon-16x16.png') }}">
<link rel="icon" type="image/png" sizes="32x32" href="{{ $faviconAsset('favicon-32x32.png') }}">
<link rel="icon" type="image/png" sizes="180x180" href="{{ $faviconAsset('favicon-180x180.png') }}">
<link rel="icon" type="image/png" sizes="192x192" href="{{ $faviconAsset('favicon-192x192.png') }}">
<link rel="icon" type="image/png" sizes="512x512" href="{{ $faviconAsset('favicon-512x512.png') }}">
<link rel="apple-touch-icon" sizes="180x180" href="{{ $faviconAsset('favicon-180x180.png') }}">
<link rel="manifest" href="{{ $faviconAsset('site.webmanifest') }}">

{{-- Gym websites put the owner's gym name, address, phone and email in here.
     Passing flags to @json drops Blade's default escaping, so JSON_HEX_TAG must
     stay: it writes < and > as \u003C and \u003E, and a name holding </script>
     can no longer close this tag and add a script of its own. --}}
@if(!empty($jsonLdEntries))
    @foreach($jsonLdEntries as $schema)
        @if(is_array($schema) && !empty($schema))
<script @cspNonce type="application/ld+json">@json($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)</script>
        @endif
    @endforeach
@endif

{{-- Renders only on public marketing and gym website routes; see App\Support\GoogleAnalyticsTag. --}}
<x-google-analytics />
