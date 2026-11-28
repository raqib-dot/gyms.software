<?php

namespace App\Http\Middleware;

use App\Services\LocaleResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

class SetRequestLocale
{
    public function __construct(
        private readonly LocaleResolver $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $resolved = $this->resolver->resolveWithSource($request);
        $locale = $resolved['locale'];

        App::setLocale($locale);
        Config::set('app.locale', $locale);

        // Persist only an explicit chooser action (?locale=). Stored
        // preferences and locale-prefixed URLs carry themselves; automatic
        // guesses (IP country, Accept-Language, gym default) must never be
        // written back, or the visitor is locked into the guess forever and
        // geo/language detection stops working on later visits.
        if ($resolved['persist']) {
            if ($request->hasSession()) {
                $request->session()->put($this->resolver->sessionKey(), $locale);
            }

            if ((string) $request->cookie($this->resolver->cookieKey(), '') !== $locale) {
                Cookie::queue(cookie()->forever($this->resolver->cookieKey(), $locale));
            }
        }

        return $next($request);
    }
}

