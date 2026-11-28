export interface MergeTagToken {
  type: 'text' | 'tag';
  value: string;
  key?: string;
}

export interface MergeTagDescriptor {
  key: string;
  raw: string;
  label: string;
}

const MERGE_TAG_GLOBAL_RE = /\{\{\s*([A-Za-z0-9_.:-]+)\s*\}\}/g;
const MERGE_TAG_TEST_RE = /\{\{\s*[A-Za-z0-9_.:-]+\s*\}\}/;
const DANGEROUS_TAGS = new Set([
  'SCRIPT',
  'STYLE',
  'NOSCRIPT',
  'TEMPLATE',
  'IFRAME',
  'OBJECT',
  'EMBED',
  'FRAME',
  'FRAMESET',
  'META',
  'LINK',
  'BASE',
]);
const DANGEROUS_URL_ATTRS = new Set([
  'href',
  'src',
  'xlink:href',
  'formaction',
  'poster',
  'action',
]);
const SAFE_URL_PROTOCOLS = new Set([
  'http:',
  'https:',
  'mailto:',
  'tel:',
  'cid:',
  'sms:',
]);

function escapeHtml(value: string): string {
  return value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function humanizeKey(key: string): string {
  return key
    .replace(/[._:-]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim()
    .replace(/\b\w/g, (char) => char.toUpperCase());
}

function extractMergeTagKey(value: unknown): string {
  if (typeof value !== 'string') {
    return '';
  }

  const trimmed = value.trim();
  if (!trimmed) {
    return '';
  }

  const wrapped = trimmed.match(/^\{\{\s*([A-Za-z0-9_.:-]+)\s*\}\}$/);
  return (wrapped?.[1] || trimmed).trim();
}

function isSafeUrl(value: string): boolean {
  const trimmed = value.trim();
  if (!trimmed) {
    return true;
  }

  if (/^(#|\/|\.\.\/|\.\/)/.test(trimmed)) {
    return true;
  }

  try {
    const parsed = new URL(trimmed, 'https://mailcast.local');
    if (parsed.protocol === 'data:') {
      return /^data:image\//i.test(trimmed);
    }

    return SAFE_URL_PROTOCOLS.has(parsed.protocol);
  } catch {
    return false;
  }
}

function isUnsafeStyle(value: string): boolean {
  return /expression\s*\(|javascript\s*:|url\s*\(\s*['"]?\s*javascript\s*:/i.test(value);
}

function sanitizeRenderedDocument(doc: Document): void {
  const elements = Array.from(doc.body.querySelectorAll('*'));

  for (const element of elements) {
    const tagName = element.tagName.toUpperCase();
    if (DANGEROUS_TAGS.has(tagName)) {
      element.remove();
      continue;
    }

    for (const attr of Array.from(element.attributes)) {
      const name = attr.name.toLowerCase();
      const value = attr.value;

      if (name.startsWith('on') || name === 'srcdoc') {
        element.removeAttribute(attr.name);
        continue;
      }

      if (name === 'style' && isUnsafeStyle(value)) {
        element.removeAttribute(attr.name);
        continue;
      }

      if (DANGEROUS_URL_ATTRS.has(name) && !isSafeUrl(value)) {
        element.removeAttribute(attr.name);
      }
    }
  }
}

export function mergeTagToRaw(value: unknown): string {
  const key = extractMergeTagKey(value);
  if (!key) {
    return '';
  }

  return `{{${key}}}`;
}

export function normalizeMergeTagDescriptor(value: unknown): MergeTagDescriptor | null {
  if (typeof value === 'string') {
    const key = extractMergeTagKey(value);
    if (!key) {
      return null;
    }

    return {
      key,
      raw: mergeTagToRaw(key),
      label: humanizeKey(key),
    };
  }

  if (!value || typeof value !== 'object') {
    return null;
  }

  const record = value as Record<string, any>;
  const keySource = record.key ?? record.slug ?? record.tag ?? record.value ?? record.name;
  const key = extractMergeTagKey(typeof keySource === 'string' ? keySource : String(keySource ?? ''));

  if (!key) {
    return null;
  }

  const labelSource = record.label ?? record.name ?? record.title ?? key;
  const label = typeof labelSource === 'string' && labelSource.trim()
    ? labelSource.trim()
    : humanizeKey(key);

  return {
    key,
    raw: mergeTagToRaw(key),
    label,
  };
}

export function tokenizeMergeTags(input: string): MergeTagToken[] {
  const source = input ?? '';
  const tokens: MergeTagToken[] = [];
  let cursor = 0;
  let match: RegExpExecArray | null;

  MERGE_TAG_GLOBAL_RE.lastIndex = 0;

  while ((match = MERGE_TAG_GLOBAL_RE.exec(source)) !== null) {
    if (match.index > cursor) {
      tokens.push({
        type: 'text',
        value: source.slice(cursor, match.index),
      });
    }

    tokens.push({
      type: 'tag',
      value: `{{${match[1]}}}`,
      key: match[1],
    });

    cursor = match.index + match[0].length;
  }

  if (cursor < source.length) {
    tokens.push({
      type: 'text',
      value: source.slice(cursor),
    });
  }

  if (!tokens.length) {
    tokens.push({
      type: 'text',
      value: source,
    });
  }

  return tokens;
}

export function renderMergeTagsInHtml(html: string): string {
  const source = html ?? '';
  if (!source) {
    return '';
  }

  if (typeof DOMParser === 'undefined' || typeof document === 'undefined') {
    return source;
  }

  const parser = new DOMParser();
  const doc = parser.parseFromString(source, 'text/html');
  sanitizeRenderedDocument(doc);
  const walker = doc.createTreeWalker(doc.body, 4);
  const textNodes: Text[] = [];

  while (walker.nextNode()) {
    const node = walker.currentNode as Text;
    const parentTag = node.parentElement?.tagName?.toUpperCase();
    if (!node.nodeValue || !MERGE_TAG_TEST_RE.test(node.nodeValue)) {
      continue;
    }

    if (parentTag && ['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEMPLATE'].includes(parentTag)) {
      continue;
    }

    textNodes.push(node);
  }

  for (const node of textNodes) {
    const parent = node.parentNode;
    if (!parent) {
      continue;
    }

    const fragment = doc.createDocumentFragment();
    const tokens = tokenizeMergeTags(node.nodeValue || '');

    for (const token of tokens) {
      if (token.type === 'text') {
        fragment.appendChild(doc.createTextNode(token.value));
        continue;
      }

      const chip = doc.createElement('span');
      chip.className = 'mc-merge-tag-chip';
      chip.textContent = token.value;
      chip.setAttribute('data-merge-tag', token.key || token.value);
      chip.setAttribute('contenteditable', 'false');
      chip.setAttribute('translate', 'no');
      fragment.appendChild(chip);
    }

    parent.replaceChild(fragment, node);
  }

  return doc.body.innerHTML;
}
