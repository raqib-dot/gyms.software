<?php

namespace Tests\Unit;

use App\Support\CsvCell;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CsvCellTest extends TestCase
{
    #[Test]
    public function text_starting_with_a_formula_character_is_prefixed(): void
    {
        $this->assertSame("'=HYPERLINK(\"http://x\")", CsvCell::safe('=HYPERLINK("http://x")'));
        $this->assertSame("'+cmd|' /C calc'!A0", CsvCell::safe("+cmd|' /C calc'!A0"));
        $this->assertSame("'-2+3", CsvCell::safe('-2+3'));
        $this->assertSame("'@SUM(A1)", CsvCell::safe('@SUM(A1)'));
        $this->assertSame("'\t=1+1", CsvCell::safe("\t=1+1"));
        $this->assertSame("'\r=1+1", CsvCell::safe("\r=1+1"));
    }

    #[Test]
    public function ordinary_text_numbers_and_empty_values_are_left_alone(): void
    {
        $this->assertSame('Ada Lovelace', CsvCell::safe('Ada Lovelace'));
        $this->assertSame('a=b', CsvCell::safe('a=b'));
        $this->assertSame('', CsvCell::safe(''));
        $this->assertNull(CsvCell::safe(null));
        $this->assertSame(42, CsvCell::safe(42));
        $this->assertSame(-12.5, CsvCell::safe(-12.5));
        $this->assertSame('-12.50', CsvCell::safe('-12.50'));
        $this->assertSame('-3', CsvCell::safe('-3'));
        $this->assertSame('-', CsvCell::safe('-'));
    }

    #[Test]
    public function signed_values_that_only_look_numeric_to_php_are_still_prefixed(): void
    {
        // is_numeric() passes these, but a spreadsheet would drop the plus
        // sign from a phone number or read "-1e5" as a number.
        $this->assertSame("'+447700900123", CsvCell::safe('+447700900123'));
        $this->assertSame("'+5", CsvCell::safe('+5'));
        $this->assertSame("'-1e5", CsvCell::safe('-1e5'));
        $this->assertSame("'-5 ", CsvCell::safe('-5 '));
    }

    #[Test]
    public function unwrap_reverses_safe_and_nothing_else(): void
    {
        foreach (['=1+1', '+44 7700 900123', '-Ann', '@SUM(A1)', "\t=1", "\r=1", '+447700900123'] as $value) {
            $this->assertSame($value, CsvCell::unwrap((string) CsvCell::safe($value)));
        }

        $this->assertSame("'Sean", CsvCell::unwrap("'Sean"));
        $this->assertSame("O'Brien", CsvCell::unwrap("O'Brien"));
        $this->assertSame("'", CsvCell::unwrap("'"));
        // safe() never prefixes "'=x" (it starts with an apostrophe), so a
        // second apostrophe in front of it is the member's own text.
        $this->assertSame("''=x", CsvCell::unwrap("''=x"));
        $this->assertSame('-12.50', CsvCell::unwrap('-12.50'));
        $this->assertSame('', CsvCell::unwrap(''));
        $this->assertNull(CsvCell::unwrap(null));
    }

    #[Test]
    public function a_row_is_neutralised_cell_by_cell(): void
    {
        $this->assertSame(
            [7, "'=1+1", 'Front desk', '-3.00', null],
            CsvCell::row([7, '=1+1', 'Front desk', '-3.00', null])
        );
    }
}
