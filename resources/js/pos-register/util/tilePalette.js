// @ts-check

/**
 * Client-side mirror of BootstrapService::tilePaletteFor. The server already
 * ships `tile_palette` per product, but old snapshots (cache or first paint
 * before the React bundle re-fetches) can be missing it. Having the same
 * deterministic palette here keeps the grid coloured even in that window,
 * and gives us a way to colour chips that don't carry a palette directly
 * (e.g. a category chip that hashes to the same bucket as the products
 * under it).
 *
 * Index function: crc32(strtolower(name)) % palette.length. Matches the
 * server byte-for-byte, so a category tile lands on the same colour
 * wherever it is rendered.
 */

const PALETTE = [
    { accent: '#0064E0', light_bg: '#DBEAFE', light_text: '#1D4ED8', light_sub: '#1E3A8A', dark_bg: '#1D4ED8', dark_text: '#FFFFFF', dark_sub: '#BFDBFE' },
    { accent: '#0F766E', light_bg: '#CCFBF1', light_text: '#0F766E', light_sub: '#115E59', dark_bg: '#115E59', dark_text: '#FFFFFF', dark_sub: '#99F6E4' },
    { accent: '#7C3AED', light_bg: '#EDE9FE', light_text: '#6D28D9', light_sub: '#5B21B6', dark_bg: '#5B21B6', dark_text: '#FFFFFF', dark_sub: '#DDD6FE' },
    { accent: '#EA580C', light_bg: '#FFEDD5', light_text: '#C2410C', light_sub: '#9A3412', dark_bg: '#C2410C', dark_text: '#FFFFFF', dark_sub: '#FED7AA' },
    { accent: '#CA8A04', light_bg: '#FEF3C7', light_text: '#A16207', light_sub: '#92400E', dark_bg: '#A16207', dark_text: '#FFFFFF', dark_sub: '#FDE68A' },
    { accent: '#64748B', light_bg: '#E2E8F0', light_text: '#334155', light_sub: '#475569', dark_bg: '#334155', dark_text: '#FFFFFF', dark_sub: '#CBD5E1' },
    { accent: '#DB2777', light_bg: '#FCE7F3', light_text: '#BE185D', light_sub: '#9D174D', dark_bg: '#9D174D', dark_text: '#FFFFFF', dark_sub: '#FBCFE8' },
    { accent: '#A78BFA', light_bg: '#F3E8FF', light_text: '#6D28D9', light_sub: '#5B21B6', dark_bg: '#6D28D9', dark_text: '#FFFFFF', dark_sub: '#DDD6FE' },
];

// CRC32 of the lowercase name string. Standard polynomial 0xEDB88320,
// matches PHP's crc32() output exactly (which the server uses).
const CRC_TABLE = (() => {
    const t = new Uint32Array(256);
    for (let n = 0; n < 256; n++) {
        let c = n;
        for (let k = 0; k < 8; k++) {
            c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1);
        }
        t[n] = c >>> 0;
    }
    return t;
})();

function crc32(str) {
    let c = 0xFFFFFFFF;
    for (let i = 0; i < str.length; i++) {
        c = CRC_TABLE[(c ^ str.charCodeAt(i)) & 0xFF] ^ (c >>> 8);
    }
    return ((c ^ 0xFFFFFFFF) >>> 0);
}

/**
 * Resolve a palette entry for a given name. Never returns null — empty /
 * missing names land on the first palette slot, same as the server.
 *
 * @param {string|null|undefined} name
 * @returns {{accent:string,light_bg:string,light_text:string,light_sub:string,dark_bg:string,dark_text:string,dark_sub:string}}
 */
export function tilePaletteFor(name) {
    const clean = String(name ?? '').trim().toLowerCase();
    if (!clean) return PALETTE[0];
    const idx = crc32(clean) % PALETTE.length;
    return PALETTE[idx];
}
