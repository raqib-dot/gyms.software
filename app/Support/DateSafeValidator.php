<?php

namespace App\Support;

use Illuminate\Validation\Validator;
use TypeError;

/**
 * The stock validator treats a date it cannot read as "no date", but only
 * when Carbon throws an Exception. A JSON number too big to be a timestamp,
 * or an array in the field a rule compares against ("after:start_time"),
 * makes Carbon throw a TypeError instead, so every before/after rule in the
 * app answered 500 for them. Here the comparison fails like any other.
 */
class DateSafeValidator extends Validator
{
    protected function compareDates($attribute, $value, $parameters, $operator)
    {
        try {
            return parent::compareDates($attribute, $value, $parameters, $operator);
        } catch (TypeError) {
            return false;
        }
    }
}
