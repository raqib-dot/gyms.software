/**
 * Starter and library templates keep merge tags inside image URLs, such as
 * <img src="{{gym_logo_url}}">. Put on the canvas as-is, the browser takes
 * "{{gym_logo_url}}" for a relative URL and requests it from the editor page,
 * which answers 404 or 405 and leaves a broken image.
 *
 * These helpers swap such tokens for their preview values before the HTML
 * reaches the canvas, the same way ImageBlock does for its own src. A token
 * with no usable preview value gets an empty src, which the browser does not
 * request. The raw value is kept in data-mc-token-src so the inline editor
 * can put it back when the HTML is saved: the stored design keeps the token.
 */

export type PreviewLookup = (key: string) => string;

const TOKEN_RE = /\{\{\s*([A-Za-z0-9_.:-]+)\s*\}\}/g;

// A src attribute whose value holds at least one {{token}}.
const TOKENISED_SRC_RE = /(\ssrc\s*=\s*)(["'])([^"']*\{\{[^"']*)\2/gi;

// A src attribute followed by the raw value this file stashed next to it.
const STASHED_SRC_RE = /(\ssrc\s*=\s*)(["'])[^"']*\2(\s+data-mc-token-src\s*=\s*)(["'])([^"']*)\4/gi;

// Only real image locations are put in a src; anything else is left blank.
const USABLE_URL_RE = /^(https?:\/\/|data:image\/|\/)/i;

function escapeAttribute(value: string): string {
  return value
    .replace(/&(?![a-zA-Z]+;|#\d+;|#x[0-9a-fA-F]+;)/g, '&amp;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
}

/**
 * A lookup over the editor's merge tags ({ name, preview_value }).
 */
export function previewLookupFromMergeTags(mergeTags: unknown): PreviewLookup {
  const list = Array.isArray(mergeTags) ? mergeTags : [];

  return (key: string) => {
    const tag = list.find((item: any) => item?.name === key);
    return typeof tag?.preview_value === 'string' ? tag.preview_value.trim() : '';
  };
}

/**
 * The URL with every token swapped for its preview value, or '' when a token
 * has none or the result is not an image location a browser should fetch.
 */
export function resolvePreviewUrl(url: string, lookup: PreviewLookup): string {
  let unresolved = false;

  const resolved = url.replace(TOKEN_RE, (_raw, key: string) => {
    const preview = lookup(key);
    if (preview === '') {
      unresolved = true;
    }
    return preview;
  });

  if (unresolved || !USABLE_URL_RE.test(resolved.trim())) {
    return '';
  }

  return resolved.trim();
}

/**
 * The HTML with tokenised image src values swapped for preview values. The
 * original value is kept in data-mc-token-src.
 */
export function previewImageTokensInHtml(html: string, lookup: PreviewLookup): string {
  if (!html || html.indexOf('{{') === -1) {
    return html || '';
  }

  return html.replace(TOKENISED_SRC_RE, (_match, prefix: string, quote: string, value: string) => {
    const preview = escapeAttribute(resolvePreviewUrl(value, lookup));

    return `${prefix}${quote}${preview}${quote} data-mc-token-src=${quote}${value}${quote}`;
  });
}

/**
 * Undo previewImageTokensInHtml on HTML read back from the inline editor, so
 * the saved design holds the merge tag rather than one gym's preview URL.
 */
export function restoreImageTokensInHtml(html: string): string {
  if (!html || html.indexOf('data-mc-token-src') === -1) {
    return html || '';
  }

  return html.replace(
    STASHED_SRC_RE,
    (_match, prefix: string, quote: string, _sep: string, _rawQuote: string, raw: string) => `${prefix}${quote}${raw}${quote}`,
  );
}
