<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

trait ReadsScalarQueryInput
{
    /**
     * A query-string value that must be plain text, such as a search box.
     *
     * Anyone can send ?search[]=x, which arrives as an array. Casting that to
     * a string or dropping it into a LIKE pattern raises "Array to string
     * conversion" and the list answers with a 500, so anything that is not a
     * plain value is treated as not sent.
     */
    private function scalarInput(Request $request, string $key, string $default = ''): string
    {
        $value = $request->input($key);

        return is_string($value) || is_int($value) || is_float($value)
            ? (string) $value
            : $default;
    }

    /**
     * A query-string date, or null when it is missing, not plain text, or not
     * a date. $request->date() throws on ?date_to[]=x and on ?date_to=abc,
     * which turned a mistyped link into a 500.
     */
    private function scalarDateInput(Request $request, string $key): ?Carbon
    {
        $value = trim($this->scalarInput($request, $key));
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
