let catalogNode;
let catalog = {};

/** Translate rendered text while leaving React elements and application values intact. */
export function t(value, replacements = {}) {
    if (Array.isArray(value)) return value.map(item => t(item, replacements));
    if (typeof value !== 'string') return value;

    // Modules may be evaluated before the server-rendered JSON script exists.
    const node = typeof document === 'undefined' ? null : document.getElementById('marketing-ui-translations');
    if (node && node !== catalogNode) {
        try {
            const parsed = JSON.parse(node.textContent);
            catalog = parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
            catalogNode = node;
        } catch {
            // Keep the original text usable if a catalog is incomplete or malformed.
            catalog = {};
        }
    }

    const key = value.trim();
    const translated = node && Object.prototype.hasOwnProperty.call(catalog, key) && typeof catalog[key] === 'string'
        ? value.slice(0, value.length - value.trimStart().length) + catalog[key] + value.slice(value.trimEnd().length)
        : value;

    return translated.replace(/:([A-Za-z][A-Za-z0-9_]*)/g, (placeholder, name) =>
        Object.prototype.hasOwnProperty.call(replacements, name) ? String(replacements[name]) : placeholder);
}
