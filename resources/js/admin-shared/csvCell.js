/**
 * Makes a value safe to write into a CSV built in the browser. Mirrors
 * App\Support\CsvCell::safe, which the server exports use.
 *
 * Excel and Google Sheets run a cell that starts with = + - @ (or a tab or
 * carriage return in front of one) as a formula. Gym names, emails and ticket
 * subjects are typed by whoever signs up, so a value like =HYPERLINK(...)
 * would run on the machine of the admin who opens the file. A leading
 * apostrophe makes the spreadsheet show the text instead.
 */
const FORMULA_START = /^[=+\-@\t\r]/;
const PLAIN_NUMBER = /^-?\d+(\.\d+)?$/;

export const csvCell = (value) => {
    // Plain amounts like "-12.50" and a lone "-" placeholder cannot hold a
    // formula, and prefixing them would turn amount columns into text.
    if (typeof value !== 'string' || value.length < 2 || PLAIN_NUMBER.test(value)) {
        return value;
    }

    return FORMULA_START.test(value) ? `'${value}` : value;
};
