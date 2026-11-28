<?php

namespace App\Support\Website;

use App\Models\Gym;
use App\Models\User;
use App\Services\LocaleResolver;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Response;
use Illuminate\Support\ViewErrorBag;

final class WebsiteFullPageOverrideRenderer
{
    /**
     * The contact enquiry endpoint, with or without a locale prefix.
     */
    private const ENQUIRY_PATH = '#^/(?:[a-z]{2,3}(?:[-_][a-z0-9]{2,8})?/)?contact/enquiry/?$#i';

    public function __construct(
        private readonly WebsiteFullPageHtmlSanitizer $sanitizer,
    ) {}

    public function responseFor(Gym $gym, string $page, bool $noindex = false): ?Response
    {
        $html = $this->htmlFor($gym, $page);

        if ($html === null) {
            return null;
        }

        $savedAsFullDocument = $this->isFullDocument($html);
        $document = $this->refreshTemplateStylesheet($this->documentFor($html, $page, $this->headTags()));
        $document = $this->refreshCsrfTokens($document);
        $document = $this->withFlashNotice($document);
        // The saved copy was rendered on the owner's settings page, in the
        // owner's session and language. Give each visitor their own view.
        $document = $this->withThisPageUrl($document);
        $document = $this->withVisitorLoginLinks($document, $gym);
        $document = $this->withVisitorLocale($document, $savedAsFullDocument);
        // Owner scripts are always removed. Reattach only our own template
        // behavior, with this request's CSP nonce, after the saved DOM exists.
        $runtime = view('tenant.templates.partials.saved-page-runtime')->render();
        $bodyEnd = strripos($document, '</body>');
        $document = $bodyEnd === false
            ? $document.$runtime
            : substr_replace($document, $runtime, $bodyEnd, 0);

        $response = response($document)
            ->header('Content-Type', 'text/html; charset=UTF-8');

        if ($noindex) {
            $response->header('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    public function htmlFor(Gym $gym, string $page): ?string
    {
        $override = data_get($gym->settings, "website.page_overrides.{$page}", []);

        if (! (bool) data_get($override, 'enabled', false)) {
            return null;
        }

        $html = $this->sanitizer->sanitize((string) data_get($override, 'html', ''));

        return $html !== '' ? $html : null;
    }

    /**
     * Tags an owner's page carries in its head. The Google Analytics component
     * renders nothing outside the public website routes, so the editor preview
     * gets no tag.
     */
    private function headTags(): string
    {
        return trim(view('components.google-analytics')->render());
    }

    public function refreshTemplateStylesheet(string $document): string
    {
        // Saved template HTML contains a fingerprinted filename. Deployments
        // replace that build, so resolve our stylesheet again on every render.
        // This runs after sanitization, which normalizes attributes to quotes.
        return preg_replace_callback('/<link\b[^>]*>/i', function (array $tag): string {
            if (preg_match('/\shref="([^"]+)"/i', $tag[0], $href, PREG_OFFSET_CAPTURE) !== 1) {
                return $tag[0];
            }

            $path = parse_url(html_entity_decode($href[1][0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), PHP_URL_PATH);
            if (! is_string($path) || preg_match('#^/build/assets/app-[a-zA-Z0-9_-]+\.css$#', $path) !== 1) {
                return $tag[0];
            }

            return substr_replace($tag[0], e(app(Vite::class)->asset('resources/css/app.css')), $href[1][1], strlen($href[1][0]));
        }, $document) ?? $document;
    }

    /**
     * The saved HTML was rendered in the owner's editor session, so every
     * `_token` field in it holds the owner's CSRF token. Left alone, that
     * token is published to every visitor and each enquiry fails with 419.
     * Clear every token first, then give this visitor's token only to forms
     * that post to one of our own public endpoints (see publicFormTarget).
     * This runs after sanitization, which normalizes attributes to quotes.
     */
    private function refreshCsrfTokens(string $document): string
    {
        $document = preg_replace_callback(
            '/<input\b[^>]*>/i',
            fn (array $tag): string => $this->withTokenValue($tag[0], ''),
            $document
        ) ?? $document;

        $token = csrf_token();
        if (! is_string($token) || $token === '') {
            return $document;
        }

        return preg_replace_callback('/(<form\b[^>]*>)(.*?)(<\/form\s*>)/is', function (array $form) use ($token): string {
            // A form inside this match would make it unclear which form owns
            // the token field, so it gets nothing.
            if ($this->publicFormTarget($form[1]) === null || preg_match('/<form\b/i', $form[2]) === 1) {
                return $form[0];
            }

            $body = preg_replace_callback(
                '/<input\b[^>]*>/i',
                fn (array $tag): string => $this->withTokenValue($tag[0], $token),
                $form[2]
            ) ?? $form[2];

            if (preg_match(self::ENQUIRY_PATH, (string) $this->publicFormTarget($form[1])) === 1) {
                $body = $this->withOldEnquiryInput($body);
            }

            return $this->withCurrentLocaleEnquiryAction($form[1]).$body.$form[3];
        }, $document) ?? $document;
    }

    /**
     * After a refused enquiry the visitor comes back to this static form. Put
     * back what they typed, or they have to write the whole message again.
     * Hidden fields keep the owner's value and the token is never touched.
     */
    private function withOldEnquiryInput(string $formBody): string
    {
        if (! request()->hasSession()) {
            return $formBody;
        }

        $old = request()->session()->getOldInput();
        if (! is_array($old) || $old === []) {
            return $formBody;
        }

        $formBody = preg_replace_callback('/<input\b[^>]*>/i', function (array $tag) use ($old): string {
            $input = $tag[0];
            if (preg_match('/\sname="([^"]+)"/i', $input, $name) !== 1 || $name[1] === '_token' || ! array_key_exists($name[1], $old)) {
                return $input;
            }

            $value = $old[$name[1]];
            $type = preg_match('/\stype="([^"]*)"/i', $input, $typeMatch) === 1 ? strtolower(trim($typeMatch[1])) : 'text';

            if ($type === 'checkbox') {
                if (! is_scalar($value) || ! (bool) $value || preg_match('/\schecked(?=[\s=\/>])/i', $input) === 1) {
                    return $input;
                }

                return preg_replace('/\s*\/?>$/', ' checked>', $input, 1) ?? $input;
            }

            if (! in_array($type, ['text', 'email', 'tel', 'search', 'url', 'number'], true) || ! is_string($value)) {
                return $input;
            }

            $input = preg_replace('/\svalue="[^"]*"/i', '', $input) ?? $input;
            $attribute = ' value="'.e($value).'">';

            // A callback, so a "$1" or backslash the visitor typed is not
            // read as a regex back-reference.
            return preg_replace_callback('/\s*\/?>$/', fn (): string => $attribute, $input, 1) ?? $input;
        }, $formBody) ?? $formBody;

        return preg_replace_callback('/(<textarea\b[^>]*>)(.*?)(<\/textarea\s*>)/is', function (array $area) use ($old): string {
            if (preg_match('/\sname="([^"]+)"/i', $area[1], $name) !== 1 || ! is_string($old[$name[1]] ?? null)) {
                return $area[0];
            }

            return $area[1].e($old[$name[1]]).$area[3];
        }, $formBody) ?? $formBody;
    }

    /**
     * A saved form keeps the locale the owner edited in, such as
     * /en/contact/enquiry, so a visitor reading /fr/contact would be sent
     * back to the English page after sending. Point it at this page's locale.
     */
    private function withCurrentLocaleEnquiryAction(string $formTag): string
    {
        if (preg_match(self::ENQUIRY_PATH, (string) $this->publicFormTarget($formTag)) !== 1) {
            return $formTag;
        }

        $resolver = app(LocaleResolver::class);
        $locale = $resolver->normalizeToSupported(request()->route('locale'));
        if ($locale === null) {
            return $formTag;
        }

        $action = '/'.$resolver->toUrlSegment($locale).'/contact/enquiry';

        return preg_replace('/\saction="[^"]*"/i', ' action="'.e($action).'"', $formTag, 1) ?? $formTag;
    }

    /**
     * Shows the enquiry confirmation or the reasons it was refused. A saved
     * page is static HTML, so without this the visitor sees the same empty
     * form after sending and is likely to send it again.
     */
    private function withFlashNotice(string $document): string
    {
        if (! request()->hasSession()) {
            return $document;
        }

        $session = request()->session();
        $errors = $session->get('errors');
        $messages = $errors instanceof ViewErrorBag ? $errors->all() : [];
        $error = $session->get('error');
        if (is_string($error) && trim($error) !== '') {
            array_unshift($messages, $error);
        }
        $success = $session->get('success');

        if ($messages !== []) {
            $notice = '<div role="alert" data-saved-page-notice="error" style="margin:0 0 1rem;padding:.75rem 1rem;border-radius:.5rem;border:1px solid #fca5a5;background:#fef2f2;color:#7f1d1d;">'
                .'<ul style="margin:0;padding-left:1.25rem;">'
                .implode('', array_map(fn ($message): string => '<li>'.e((string) $message).'</li>', array_unique($messages)))
                .'</ul></div>';
        } elseif (is_string($success) && trim($success) !== '') {
            $notice = '<div role="status" data-saved-page-notice="success" style="margin:0 0 1rem;padding:.75rem 1rem;border-radius:.5rem;border:1px solid #86efac;background:#f0fdf4;color:#14532d;">'
                .e($success)
                .'</div>';
        } else {
            return $document;
        }

        // Next to the enquiry form, where the visitor is looking. A page
        // without one gets it at the top of the body.
        if (preg_match_all('/<form\b[^>]*>/i', $document, $forms, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($forms[0] as [$formTag, $offset]) {
                if (preg_match(self::ENQUIRY_PATH, (string) $this->publicFormTarget($formTag)) === 1) {
                    return substr_replace($document, $notice, $offset, 0);
                }
            }
        }

        if (preg_match('/<body\b[^>]*>/i', $document, $body, PREG_OFFSET_CAPTURE) === 1) {
            return substr_replace($document, $notice, $body[0][1] + strlen($body[0][0]), 0);
        }

        return $notice.$document;
    }

    /**
     * The canonical link and share URLs were written while the page was
     * rendered for the editor, so they name /settings/website: a sign-in page
     * that robots.txt closes to crawlers. Search engines then read every saved
     * page as a copy of it, and shared links preview the sign-in page. Point
     * them at the page being served, as the live template does.
     * This runs after sanitization, which normalizes attributes to quotes.
     */
    private function withThisPageUrl(string $document): string
    {
        $url = url()->current();

        $document = preg_replace_callback('/<link\b[^>]*>/i', function (array $tag) use ($url): string {
            return preg_match('/\srel="[^"]*\bcanonical\b[^"]*"/i', $tag[0]) === 1
                ? $this->withAttributeValue($tag[0], 'href', $url)
                : $tag[0];
        }, $document) ?? $document;

        return preg_replace_callback('/<meta\b[^>]*>/i', function (array $tag) use ($url): string {
            return preg_match('/\s(?:property="og:url"|name="twitter:url")/i', $tag[0]) === 1
                ? $this->withAttributeValue($tag[0], 'content', $url)
                : $tag[0];
        }, $document) ?? $document;
    }

    /**
     * An owner's editor session renders the owner's Dashboard button where a
     * visitor gets the Login link, in the header, the mobile menu and the
     * footer. Every visitor is served this copy, so members would have no way
     * to sign in from the website. Swap each one back for the Login link the
     * live template shows a visitor in that spot. The gym's own owner keeps
     * the Dashboard button, as on the live template.
     */
    private function withVisitorLoginLinks(string $document, Gym $gym): string
    {
        if ($this->viewerIsGymOwner($gym)) {
            return $document;
        }

        $template = $this->savedTemplateKey($document, $gym);

        return preg_replace_callback(
            '/<a\b([^>]*)\sdata-tenant-owner-dashboard-link(?:="([^"]*)")?([^>]*)>.*?<\/a\s*>/is',
            function (array $link) use ($template): string {
                $decode = static fn (string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $savedClass = preg_match('/\sclass="([^"]*)"/i', $link[1].($link[3] ?? ''), $match) === 1
                    ? $decode($match[1])
                    : '';

                return trim(view('tenant.templates.partials.saved-page-login-link', [
                    'template' => $template,
                    'position' => $decode((string) ($link[2] ?? '')),
                    // Only used when the spot is not one the templates have.
                    'savedClass' => $savedClass,
                ])->render());
            },
            $document
        ) ?? $document;
    }

    private function viewerIsGymOwner(Gym $gym): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $user->isGymOwner()
            && (int) $user->gym_id === (int) $gym->getKey();
    }

    /**
     * Which template the page was saved from. The saved markup says so itself;
     * the gym's current template is only a fallback, since the owner may have
     * switched templates since saving.
     */
    private function savedTemplateKey(string $document, Gym $gym): string
    {
        if (preg_match('/\sdata-strength-premium-(?:nav|footer)\b/i', $document) === 1) {
            return 'strength';
        }

        if (preg_match('/\sdata-boutique-nav\b/i', $document) === 1) {
            return 'boutique';
        }

        return (string) data_get($gym->settings, 'website.template_key', '');
    }

    /**
     * The saved copy keeps the language it was edited in: its links go to
     * /en/... and the language menu has English selected. A visitor reading
     * /fr would land back on English pages at every click, and could not pick
     * English in the menu to get there on purpose. Links in the page's own
     * language follow the visitor's instead, and the menu shows it.
     */
    private function withVisitorLocale(string $document, bool $savedAsFullDocument): string
    {
        $resolver = app(LocaleResolver::class);
        $current = $resolver->normalizeToSupported(request()->route('locale'))
            ?? $resolver->normalizeToSupported(app()->getLocale());
        if ($current === null) {
            return $document;
        }

        $savedSegment = $this->savedLocaleSegment($document, $savedAsFullDocument, $resolver);
        $currentSegment = $resolver->toUrlSegment($current);

        if ($savedSegment !== null && $savedSegment !== $currentSegment) {
            $pattern = '#(\shref=")/'.preg_quote($savedSegment, '#').'(?=[/?"\#])#i';
            $document = preg_replace_callback('/<a\b[^>]*>/i', function (array $tag) use ($pattern, $currentSegment): string {
                // A link marked with its language (hreflang or lang) was
                // pointed at that language on purpose, such as "English
                // version". It keeps going there.
                if (preg_match('/\s(?:hreflang|lang)="/i', $tag[0]) === 1) {
                    return $tag[0];
                }

                return preg_replace_callback($pattern, fn (array $href): string => $href[1].'/'.$currentSegment, $tag[0], 1) ?? $tag[0];
            }, $document) ?? $document;
        }

        return preg_replace_callback('/(<select\b[^>]*\sdata-language-switcher\b[^>]*>)(.*?)(<\/select\s*>)/is', function (array $select) use ($current): string {
            $options = preg_replace_callback('/<option\b[^>]*>/i', function (array $option) use ($current): string {
                $tag = preg_replace('/\sselected(?:="[^"]*")?(?=[\s\/>])/i', '', $option[0]) ?? $option[0];
                $value = preg_match('/\svalue="([^"]*)"/i', $tag, $match) === 1
                    ? str_replace('-', '_', html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                    : null;

                return $value !== null && strcasecmp($value, $current) === 0
                    ? (preg_replace('/\s*\/?>$/', ' selected>', $tag, 1) ?? $tag)
                    : $tag;
            }, $select[2]) ?? $select[2];

            return $select[1].$options.$select[3];
        }, $document) ?? $document;
    }

    /**
     * The language the saved page's links were built in, as its URL segment,
     * or null when that cannot be told. A whole saved page says so in <html
     * lang>, which the editor page sets. A saved fragment is wrapped in a
     * stand-in document whose lang means nothing, so the prefix its own links
     * use decides instead, and only when they all use the same one.
     */
    private function savedLocaleSegment(string $document, bool $savedAsFullDocument, LocaleResolver $resolver): ?string
    {
        if ($savedAsFullDocument && preg_match('/<html\b[^>]*\slang="([^"]*)"/i', $document, $lang) === 1) {
            $locale = $resolver->normalizeToSupported(html_entity_decode($lang[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return $locale !== null ? $resolver->toUrlSegment($locale) : null;
        }

        $supported = array_map('strtolower', $resolver->supportedLocaleSegments());
        $found = [];
        preg_match_all('/<a\b[^>]*>/i', $document, $anchors);
        foreach ($anchors[0] as $anchor) {
            if (preg_match('/\s(?:hreflang|lang)="/i', $anchor) === 1
                || preg_match('#\shref="/([a-z]{2,3}(?:-[a-z0-9]{2,8})?)(?=[/?"\#])#i', $anchor, $prefix) !== 1) {
                continue;
            }

            $segment = strtolower($prefix[1]);
            if (in_array($segment, $supported, true)) {
                $found[$segment] = true;
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    /**
     * Sets one attribute of a tag, adding it when the tag does not have it.
     */
    private function withAttributeValue(string $tag, string $name, string $value): string
    {
        $attribute = ' '.$name.'="'.e($value).'"';
        $pattern = '/\s'.preg_quote($name, '/').'="[^"]*"/i';

        // A callback, so a "$1" or backslash in the URL is not read as a
        // back-reference.
        if (preg_match($pattern, $tag) === 1) {
            return preg_replace_callback($pattern, fn (): string => $attribute, $tag, 1) ?? $tag;
        }

        return preg_replace_callback('/\s*\/?>$/', fn (): string => $attribute.'>', $tag, 1) ?? $tag;
    }

    private function withTokenValue(string $input, string $value): string
    {
        if (preg_match('/\sname="_token"/i', $input) !== 1) {
            return $input;
        }

        $input = preg_replace('/\svalue="[^"]*"/i', '', $input) ?? $input;

        return preg_replace('/\s*\/?>$/', ' value="'.e($value).'">', $input, 1) ?? $input;
    }

    /**
     * The path a saved POST form submits to, when that is one of the public
     * endpoints a visitor may use: the contact enquiry and the language
     * switch. Anything else returns null and gets no token. Owners can write
     * any form, and on the admin node one session covers every gym's host, so
     * a same-host rule alone would let a button on gym B's page send a signed-in
     * visitor's valid token to a staff action such as /logout or a delete.
     */
    private function publicFormTarget(string $formTag): ?string
    {
        if (preg_match('/\smethod="([^"]*)"/i', $formTag, $method) !== 1 || strtolower(trim($method[1])) !== 'post') {
            return null;
        }

        // No action means "post to this page", which is not an endpoint we allow.
        if (preg_match('/\saction="([^"]*)"/i', $formTag, $action) !== 1) {
            return null;
        }

        // Clean the URL the way browsers do before reading it: they drop tabs
        // and line breaks anywhere and spaces or control characters at either
        // end, so "/<tab>/evil.example" is really //evil.example. Browsers also
        // read a backslash as a slash, so "/\evil.example" is another host.
        $url = html_entity_decode($action[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $url = trim(str_replace(["\t", "\n", "\r"], '', $url), "\x00..\x20");
        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }

        $url = str_replace('\\', '/', $url);
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }

        if (isset($parts['scheme']) || isset($parts['host'])) {
            $request = request();
            $sameSite = in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                && strcasecmp((string) ($parts['host'] ?? ''), $request->getHost()) === 0
                && (! isset($parts['port']) || (int) $parts['port'] === (int) $request->getPort());
            if (! $sameSite) {
                return null;
            }
        } elseif (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');

        return preg_match(self::ENQUIRY_PATH, $path) === 1 || $path === route('locale.update', absolute: false)
            ? $path
            : null;
    }

    private function isFullDocument(string $html): bool
    {
        return preg_match('/^\s*(<!doctype|<html)/i', $html) === 1;
    }

    private function documentFor(string $html, string $page, string $headTags): string
    {
        if ($this->isFullDocument($html)) {
            return $this->insertHeadTags($html, $headTags);
        }

        $page = htmlspecialchars($page, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Custom website page</title>
{$headTags}
</head>
<body data-owner-full-page-override="{$page}">
{$html}
</body>
</html>
HTML;
    }

    /**
     * Puts tags at the end of the owner's <head>. A document without a head
     * gets them straight after <body>, or failing that after <html>.
     */
    private function insertHeadTags(string $document, string $headTags): string
    {
        if ($headTags === '') {
            return $document;
        }

        if (preg_match('/<\/head\s*>/i', $document, $match, PREG_OFFSET_CAPTURE) === 1) {
            return substr_replace($document, $headTags, $match[0][1], 0);
        }

        foreach (['/<body\b[^>]*>/i', '/<html\b[^>]*>/i'] as $openingTag) {
            if (preg_match($openingTag, $document, $match, PREG_OFFSET_CAPTURE) === 1) {
                return substr_replace($document, $headTags, $match[0][1] + strlen($match[0][0]), 0);
            }
        }

        return $headTags.$document;
    }
}
