// A receipt number as the server will write it. GymReceiptSettings::receiptPrefix
// keeps only A-Z, 0-9 and "-" in the prefix and uses RCP when nothing is left,
// and ReceiptNumberService::format pads the number to four digits after a dash.
// The example in the settings form must match what members will really see.
export const receiptNumberExample = (prefix, number = 1) => {
    const cleaned = String(prefix ?? '').trim().toUpperCase().replace(/[^A-Z0-9-]/g, '') || 'RCP';
    const digits = String(Math.max(1, Number.parseInt(number, 10) || 1)).padStart(4, '0');

    return cleaned.endsWith('-') ? `${cleaned}${digits}` : `${cleaned}-${digits}`;
};
