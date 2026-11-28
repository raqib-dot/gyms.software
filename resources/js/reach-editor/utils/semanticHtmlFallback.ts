const FALLBACK_STYLES: Record<string, Record<string, string>> = {
  wrap: {
    'max-width': '600px',
    margin: '0 auto',
    padding: '24px 12px',
  },
  card: {
    background: '#ffffff',
    border: '1px solid #e5e7eb',
    'border-radius': '16px',
    padding: '24px',
    'box-shadow': '0 1px 2px rgba(15,23,42,0.08)',
  },
  header: {
    background: 'linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%)',
    padding: '20px',
    'border-radius': '12px',
    'margin-bottom': '12px',
  },
  eyebrow: {
    'font-size': '12px',
    'text-transform': 'uppercase',
    'letter-spacing': '0.08em',
    color: '#bfdbfe',
    'margin-bottom': '8px',
    'font-weight': '600',
  },
  title: {
    'font-size': '30px',
    'line-height': '1.2',
    'font-weight': '700',
    color: '#ffffff',
  },
  content: {
    'font-size': '16px',
    'line-height': '1.6',
    color: '#111827',
  },
  footer: {
    'margin-top': '20px',
    'font-size': '12px',
    color: '#6b7280',
    'text-align': 'center',
  },
  btn: {
    display: 'inline-block',
    background: '#3b82f6',
    color: '#ffffff',
    padding: '12px 20px',
    'border-radius': '8px',
    'text-decoration': 'none',
    'font-weight': '600',
  },
};

const SEMANTIC_CLASSES = Object.keys(FALLBACK_STYLES);

export function applySemanticHtmlFallback(html: string): string {
  if (!html || typeof window === 'undefined' || typeof DOMParser === 'undefined') {
    return html;
  }

  const hasAnySemanticClass = SEMANTIC_CLASSES.some((className) => {
    const classPattern = new RegExp(`\\b${escapeRegExp(className)}\\b`, 'i');
    return classPattern.test(html);
  });

  if (!hasAnySemanticClass) {
    return html;
  }

  let doc: Document;
  try {
    const parser = new DOMParser();
    doc = parser.parseFromString(`<div id="mc-semantic-root">${html}</div>`, 'text/html');
  } catch {
    return html;
  }

  const root = doc.getElementById('mc-semantic-root');
  if (!root) {
    return html;
  }

  for (const className of SEMANTIC_CLASSES) {
    const classRulePattern = new RegExp(`\\.${escapeRegExp(className)}(?=[^A-Za-z0-9_-]|$)`, 'i');
    if (classRulePattern.test(html)) {
      continue;
    }

    const declarations = FALLBACK_STYLES[className];
    const nodes = root.querySelectorAll<HTMLElement>(`.${className}`);

    nodes.forEach((node) => {
      if (className === 'btn') {
        applyButtonFallback(node, declarations);
      } else {
        applyInlineStyleFallback(node, declarations);
      }
    });
  }

  return root.innerHTML;
}

function applyButtonFallback(element: HTMLElement, declarations: Record<string, string>) {
  const hasBackground = hasCssProperty(element.getAttribute('style') || '', 'background')
    || hasCssProperty(element.getAttribute('style') || '', 'background-color');

  if (hasBackground) {
    applyInlineStyleFallback(element, declarations);
    return;
  }

  const existingColor = extractCssProperty(element.getAttribute('style') || '', 'color').toLowerCase().replace(/\s+/g, '');
  const forceColorWhite = existingColor === ''
    || existingColor === '#3b82f6'
    || existingColor === 'rgb(59,130,246)'
    || existingColor === 'rgba(59,130,246,1)';

  applyInlineStyleFallback(element, declarations, forceColorWhite ? new Set(['color']) : undefined);
}

function applyInlineStyleFallback(
  element: HTMLElement,
  declarations: Record<string, string>,
  forceProperties?: Set<string>,
) {
  const parsed = parseInlineStyle(element.getAttribute('style') || '');

  for (const [property, value] of Object.entries(declarations)) {
    const key = property.toLowerCase();
    if (!parsed.has(key) || forceProperties?.has(key)) {
      parsed.set(key, value);
    }
  }

  element.setAttribute('style', buildInlineStyle(parsed));
}

function parseInlineStyle(style: string): Map<string, string> {
  const result = new Map<string, string>();
  style.split(';').forEach((segment) => {
    const [rawProperty, rawValue] = segment.split(':', 2);
    const property = (rawProperty || '').trim().toLowerCase();
    const value = (rawValue || '').trim();
    if (!property || !value) {
      return;
    }
    result.set(property, value);
  });
  return result;
}

function buildInlineStyle(styleMap: Map<string, string>): string {
  return Array.from(styleMap.entries())
    .map(([property, value]) => `${property}: ${value}`)
    .join('; ')
    .trim()
    .replace(/;?$/, ';');
}

function hasCssProperty(style: string, property: string): boolean {
  return extractCssProperty(style, property) !== '';
}

function extractCssProperty(style: string, property: string): string {
  const pattern = new RegExp(`(?:^|;)\\s*${escapeRegExp(property)}\\s*:\\s*([^;]+)`, 'i');
  const match = style.match(pattern);
  return match?.[1]?.trim() || '';
}

function escapeRegExp(value: string): string {
  return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}
