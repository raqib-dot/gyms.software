// @ts-check
// JSDoc typedefs shared across the pos-register React app. No runtime exports.

/**
 * One line in the cart. Built in exactly one place — makeCartLine in
 * store/slices/cart.slice.js — so every line carries every field below,
 * whichever way it reached the cart.
 *
 * @typedef {Object} CartLine
 * @property {string} localLineId            Device-generated UUID; survives sync acks.
 * @property {?(number|string)} productId    Null for a typed-in charge.
 * @property {?(number|string)} catalogItemId
 * @property {?(number|string)} catalogVariantId
 * @property {string} productName
 * @property {string} sku
 * @property {number} quantity
 * @property {number} unitPrice              The shelf price a receipt shows.
 * @property {number} taxRatePercent
 * @property {boolean} priceIncludesTax      True when unitPrice already has the tax inside it.
 * @property {boolean} eligibleForMemberDiscount
 * @property {?number} memberPrice           What a member pays, when the product names one.
 * @property {number} memberDiscountPercentage
 * @property {?{type:'percent'|'amount', value:number}} lineDiscount
 * @property {string} note
 * @property {boolean} requiresSerial
 * @property {string[]} serialNumbers
 * @property {string} serialNumbersText
 * @property {number} addedAt                Epoch ms; 0 for a line restored from storage.
 */

/**
 * @typedef {Object} ProductSnapshot
 * @property {number|string} id
 * @property {string} name
 * @property {number} price
 * @property {string=} image
 * @property {number|string=} category_id
 */

/**
 * @typedef {Object} OfflineEvent
 * @property {string} event_id
 * @property {string} event_type
 * @property {number} sequence_no
 * @property {Object} payload
 * @property {'pending'|'inflight'|'conflict'|'error'} status
 * @property {number} attempts
 */

export {};
