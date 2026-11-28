<?php

namespace App\Support;

/**
 * Makes a value safe to write into a CSV export.
 *
 * Excel and Google Sheets run a cell that starts with = + - @ (or a tab or
 * carriage return in front of one) as a formula. Names, emails, notes and
 * addresses in our exports are typed by members, visitors, or anyone who
 * fills in a login form, so a value like =HYPERLINK(...) would run on the
 * machine of the staff member who opens the file. A leading apostrophe makes
 * the spreadsheet show the text instead.
 */
final class CsvCell
{
    private const FORMULA_START = '/^[=+\-@\t\r]/';

    public static function safe(mixed $value): mixed
    {
        // Plain amounts like "-12.50" from number_format, and a lone "-"
        // placeholder, cannot hold a formula, and prefixing them would turn
        // amount columns into text. PHP's is_numeric() is too loose for this:
        // it also passes "+447700900123", which a spreadsheet turns into the
        // number 447700900123 and so loses the phone number's plus sign.
        if (! is_string($value) || strlen($value) < 2 || preg_match('/^-?\d+(\.\d+)?\z/', $value) === 1) {
            return $value;
        }

        return preg_match(self::FORMULA_START, $value) === 1 ? "'" . $value : $value;
    }

    /**
     * Reverses safe() for a cell read back from one of our own exports, so an
     * export that is imported again does not store the apostrophe.
     *
     * Only an apostrophe in front of a formula character is removed, because
     * that is the only kind safe() adds. "'Sean" or "O'Brien" stay as typed.
     */
    public static function unwrap(?string $value): ?string
    {
        if ($value === null || ! str_starts_with($value, "'")) {
            return $value;
        }

        $rest = substr($value, 1);

        return preg_match(self::FORMULA_START, $rest) === 1 ? $rest : $value;
    }

    /**
     * @param  array<int|string, mixed>  $row
     * @return array<int|string, mixed>
     */
    public static function row(array $row): array
    {
        return array_map(self::safe(...), $row);
    }
}
