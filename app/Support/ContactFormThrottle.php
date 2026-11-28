<?php

namespace App\Support;

use App\Services\LocaleResolver;
use Illuminate\Http\Request;

/**
 * Lets the contact-form rate limiter count only messages that were actually
 * accepted. A submission refused for a missing field or a failed security
 * check sends nothing, so it must not use up the sender's one message a
 * minute: they fix it and send again straight away.
 */
final class ContactFormThrottle
{
    private const ACCEPTED = 'contact_form.accepted';

    /**
     * Called by a controller once the message is stored and on its way.
     */
    public static function markAccepted(): void
    {
        request()->attributes->set(self::ACCEPTED, true);
    }

    public static function wasAccepted(Request $request): bool
    {
        return $request->attributes->get(self::ACCEPTED) === true;
    }

    /**
     * The language of the page the form was sent from, so the visitor goes
     * back to that page and reads the answer in that language. The prefixed
     * routes carry it. The unprefixed /contact/enquiry does not, and a /de/
     * prefix is never saved to the session, so without this a German visitor
     * would land on the gym's default language. Only a page on this same host
     * counts, so another site cannot pick the language through its Referer.
     */
    public static function pageLocale(Request $request): ?string
    {
        $resolver = app(LocaleResolver::class);

        $routeLocale = $resolver->normalizeToSupported($request->route('locale'));
        if ($routeLocale !== null) {
            return $routeLocale;
        }

        // The Referer, or else the last page this visitor opened on the site.
        $parts = parse_url((string) url()->previous());
        if (! is_array($parts) || strcasecmp((string) ($parts['host'] ?? ''), $request->getHost()) !== 0) {
            return null;
        }

        $segment = strtolower(explode('/', ltrim((string) ($parts['path'] ?? ''), '/'), 2)[0]);
        if (! in_array($segment, $resolver->supportedLocaleSegments(), true)) {
            return null;
        }

        return $resolver->normalizeToSupported($segment);
    }
}
