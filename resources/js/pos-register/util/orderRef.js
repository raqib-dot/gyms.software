// @ts-check
/**
 * Customer-facing order number for the Order Hub, kept in step with the
 * server's own display rule (receipt_number → external_order_reference → id).
 * A daily-resetting `receipt_number` wins, so the till shows the SAME "#100"
 * the receipt shows instead of the raw sale id.
 *
 * `external_order_reference` is only surfaced for sales that arrived with a
 * reference of their own; bills held at the till have none, so it stays gated
 * behind `payAtCounter` and their display does not change.
 *
 * @param {{receipt_number?: any, external_order_reference?: any, id?: any, sale_id?: any}} sale
 * @param {{payAtCounter?: boolean}} [opts]
 * @returns {string} e.g. "#100"
 */
export function orderRefLabel(sale, { payAtCounter = false } = {}) {
    const receipt = String(sale?.receipt_number ?? '').trim();
    const external = String(sale?.external_order_reference ?? '').trim();
    const id = String(sale?.id ?? sale?.sale_id ?? '').trim();
    const value = receipt || (payAtCounter ? external : '') || id;
    return `#${value.replace(/^#+/, '')}`;
}
