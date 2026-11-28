<?php

namespace App\Support\Marketing;

use App\Services\LocaleResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

final class LocaleNavigation
{
    /** @return array<string, string> Canonical locale codes mapped to same-page URLs. */
    public static function urls(Request $request, LocaleResolver $resolver): array
    {
        $route = $request->route();
        $name = (string) $route?->getName();
        $localizedName = str_ends_with($name, '.localized') ? $name : $name.'.localized';
        if (! Route::has($localizedName)) {
            $localizedName = 'home.localized';
        }

        $query = $request->query();
        unset($query[config('localization.explicit_query_key', 'locale')], $query['_token']);
        $pathParameters = array_intersect_key(
            $route?->parameters() ?? [],
            array_flip(Route::getRoutes()->getByName($localizedName)->parameterNames()),
        );
        $parameters = array_merge($query, $pathParameters);

        $urls = [];
        foreach ($resolver->supportedLocales() as $locale) {
            $urls[$locale] = route($localizedName, array_merge($parameters, [
                'locale' => $resolver->toUrlSegment($locale),
            ]), false);
        }

        return $urls;
    }
}
