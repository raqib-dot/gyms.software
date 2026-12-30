const DEFAULT_FOLDER_COUNTS = Object.freeze({
    starred: 0,
    sent: 0,
    drafts: 0,
    junk: 0,
    archive: 0,
});

const PREVIEW_LIMIT = 130;

export const CONVERSATIONS_PER_PAGE = 25;
const MAX_CONVERSATIONS_PER_REQUEST = 100;

// New mail pushes older rows onto the next page, so a page can repeat rows
// that are already listed.
export const appendConversations = <T extends { id: string }>(current: T[], next: T[]): T[] => {
    const seen = new Set(current.map((conversation) => conversation.id));

    return [...current, ...next.filter((conversation) => {
        if (seen.has(conversation.id)) {
            return false;
        }
        seen.add(conversation.id);

        return true;
    })];
};

// The requests that reload every page already on screen, so a refresh does
// not cut the list back to its first page.
export const refreshRequests = (pagesLoaded: number): { page: number; per_page: number }[] => {
    const rows = Math.max(1, pagesLoaded) * CONVERSATIONS_PER_PAGE;
    if (rows <= MAX_CONVERSATIONS_PER_REQUEST) {
        return [{ page: 1, per_page: rows }];
    }

    return Array.from({ length: Math.ceil(rows / MAX_CONVERSATIONS_PER_REQUEST) }, (_, index) => ({
        page: index + 1,
        per_page: MAX_CONVERSATIONS_PER_REQUEST,
    }));
};

const decodeHtmlEntities = (value) => String(value || '')
    .replace(/&nbsp;/gi, ' ')
    .replace(/&amp;/gi, '&')
    .replace(/&lt;/gi, '<')
    .replace(/&gt;/gi, '>')
    .replace(/&quot;/gi, '"')
    .replace(/&#039;/g, "'")
    .replace(/&#39;/g, "'")
    .replace(/&apos;/gi, "'")
    .replace(/&#x([0-9a-f]+);/gi, (_, hex) => {
        const code = Number.parseInt(hex, 16);
        return Number.isFinite(code) ? String.fromCodePoint(code) : ' ';
    })
    .replace(/&#(\d+);/g, (_, decimal) => {
        const code = Number.parseInt(decimal, 10);
        return Number.isFinite(code) ? String.fromCodePoint(code) : ' ';
    });

const stripCssBlocks = (value) => {
    let text = String(value || '');

    for (let index = 0; index < 4; index += 1) {
        const next = text
            .replace(/@(?:media|supports|font-face|keyframes)[^{]*\{(?:[^{}]|\{[^{}]*\})*\}/gi, ' ')
            .replace(/(?:^|\s)(?:[#.]?[a-z0-9_-]+(?:\s+[#.]?[a-z0-9_-]+)*|body|html|table|tbody|thead|tr|td|th|img|a|p|div|span|h[1-6]|\*)\s*\{[^{}]*\}/gi, ' ');

        if (next === text) {
            break;
        }

        text = next;
    }

    return text;
};

const removeHiddenEmailFragments = (value) => String(value || '')
    .replace(
        /<([a-z][a-z0-9:-]*)\b[^>]*\bstyle=(["'])[^"']*(?:display\s*:\s*none|max-height\s*:\s*0|mso-hide\s*:\s*all|visibility\s*:\s*hidden|opacity\s*:\s*0)[^"']*\2[^>]*>[\s\S]*?<\/\1>/gi,
        ' ',
    );

const truncatePreview = (value, limit = PREVIEW_LIMIT) => {
    const text = String(value || '').trim();
    if (text.length <= limit) {
        return text;
    }

    return `${text.slice(0, Math.max(0, limit - 3)).trimEnd()}...`;
};

const looksLikeCssArtifact = (value) => (
    /(?:#outlook|mso-|@media|@font-face|padding\s*:|margin\s*:|font-family\s*:|line-height\s*:|border-collapse\s*:|body\s*\{|html\s*\{|a\s*\{|\}\s*[.#a-z0-9_-]+\s*\{)/i
        .test(String(value || ''))
);

export const cleanEmailPreviewText = (value, limit = PREVIEW_LIMIT) => {
    const raw = String(value || '').trim();
    if (raw === '') {
        return '';
    }

    let text = raw
        .replace(/<!--[\s\S]*?-->/g, ' ')
        .replace(/<head\b[^>]*>[\s\S]*?<\/head>/gi, ' ')
        .replace(/<(script|style|noscript|template)\b[^>]*>[\s\S]*?<\/\1>/gi, ' ');

    text = removeHiddenEmailFragments(text)
        .replace(/<\s*(br\s*\/?|\/p|\/div|\/li|\/tr|\/h[1-6]|\/td|\/th)\s*>/gi, ' ')
        .replace(/<[^>]+>/g, ' ');

    text = stripCssBlocks(text);
    text = decodeHtmlEntities(text)
        .replace(/[\u200B-\u200D\uFEFF]/g, '')
        .replace(/\s+/g, ' ')
        .trim();

    if (looksLikeCssArtifact(text)) {
        text = stripCssBlocks(text)
            .replace(/\b(?:padding|margin|font-family|line-height|border-collapse|font-size|color|background(?:-color)?)\s*:\s*[^.;]+[.;]?/gi, ' ')
            .replace(/[{}]/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    if (looksLikeCssArtifact(text)) {
        return '';
    }

    return truncatePreview(text, limit);
};

export const initialsFor = (value) => {
    const clean = String(value || '').trim();
    if (clean === '') {
        return 'NA';
    }

    const namePart = clean.includes('@') ? clean.split('@')[0] : clean;
    const parts = namePart
        .replace(/[^a-z0-9\s._-]/gi, ' ')
        .split(/[\s._-]+/)
        .filter(Boolean);

    if (parts.length === 0) {
        return clean.slice(0, 2).toUpperCase();
    }

    return parts.slice(0, 2).map((part) => part[0].toUpperCase()).join('');
};

export const plainTextFromHtml = (html) => {
    const raw = String(html || '').trim();
    if (raw === '') {
        return '';
    }

    const text = removeHiddenEmailFragments(raw)
        .replace(/<!--[\s\S]*?-->/g, ' ')
        .replace(/<head\b[^>]*>[\s\S]*?<\/head>/gi, ' ')
        .replace(/<(script|style|noscript|template)\b[^>]*>[\s\S]*?<\/\1>/gi, ' ')
        .replace(/<\s*(br\s*\/?|\/p|\/div|\/li|\/tr|\/h[1-6])\s*>/gi, ' ')
        .replace(/<[^>]+>/g, ' ');

    return decodeHtmlEntities(stripCssBlocks(text))
        .replace(/\s+/g, ' ')
        .trim();
};

const sanitizeInlineStyle = (value) => {
    const safeDeclarations = String(value || '')
        .split(';')
        .map((declaration) => declaration.trim())
        .filter((declaration) => {
            const separator = declaration.indexOf(':');
            if (separator <= 0) {
                return false;
            }

            const property = declaration.slice(0, separator).trim().toLowerCase();
            const styleValue = declaration.slice(separator + 1).trim().toLowerCase();
            if (['behavior', 'position', 'z-index', '-moz-binding'].includes(property)) {
                return false;
            }

            return !/(expression\s*\(|javascript:|url\s*\()/i.test(styleValue);
        });

    return safeDeclarations.join('; ');
};

const RELATIVE_FILE_EXTENSIONS = /\.(?:html?|php\d?|aspx?|jsp|pdf|png|jpe?g|gif|svg|css|js|txt|xml|json)$/i;

/* An email has no base URL, so inside the srcdoc iframe a link written
   without a scheme ("www.example.com") resolves against the admin page.
   Returns the absolute link, or null when the href can't be made absolute. */
export const normalizeEmailLinkHref = (value) => {
    const href = String(value || '').trim();
    if (href === '') {
        return null;
    }

    if (href.startsWith('#')) {
        return href;
    }

    if (href.startsWith('//')) {
        return `https:${href}`;
    }

    const bareHost = href.match(/^((?:[a-z0-9-]+\.)+[a-z]{2,})(?::\d+)?(?:[/?#]|$)/i);
    if (bareHost && !RELATIVE_FILE_EXTENSIONS.test(bareHost[1])) {
        return `https://${href}`;
    }

    if (/^[a-z][a-z0-9+.-]*:/i.test(href)) {
        return href;
    }

    if (/^[^\s@/?#:]+@(?:[a-z0-9-]+\.)+[a-z]{2,}$/i.test(href)) {
        return `mailto:${href}`;
    }

    return null;
};

export const sanitizeEmailHtml = (html) => {
    const raw = String(html || '').trim();
    if (raw === '' || typeof window === 'undefined' || typeof window.DOMParser === 'undefined') {
        return '';
    }

    const parser = new window.DOMParser();
    const documentFragment = parser.parseFromString(raw, 'text/html');
    documentFragment.querySelectorAll('script, style, iframe, object, embed, meta, link, form, input, button').forEach((node) => node.remove());

    documentFragment.body.querySelectorAll('*').forEach((node) => {
        [...node.attributes].forEach((attribute) => {
            const name = attribute.name.toLowerCase();
            const value = attribute.value.trim();
            if (name.startsWith('on')) {
                node.removeAttribute(attribute.name);
                return;
            }

            if (name === 'style') {
                const safeStyle = sanitizeInlineStyle(value);
                if (safeStyle === '') {
                    node.removeAttribute(attribute.name);
                } else {
                    node.setAttribute(attribute.name, safeStyle);
                }
                return;
            }

            if (name === 'srcdoc') {
                node.removeAttribute(attribute.name);
                return;
            }

            if (['href', 'src', 'xlink:href'].includes(name) && /^(?:javascript|vbscript|file|data:text|data:application):/i.test(value)) {
                node.removeAttribute(attribute.name);
            }
        });
    });

    documentFragment.body.querySelectorAll('a[href]').forEach((anchor) => {
        const href = normalizeEmailLinkHref(anchor.getAttribute('href'));
        if (href === null) {
            anchor.removeAttribute('href');
            return;
        }

        anchor.setAttribute('href', href);
        anchor.setAttribute('target', '_blank');
        anchor.setAttribute('rel', 'noopener noreferrer');
    });

    return documentFragment.body.innerHTML;
};

export const buildEmailPreviewSrcDoc = (bodyContent, subject = 'Email message') => {
    const title = decodeHtmlEntities(String(subject || 'Email message'))
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');

    return `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<base target="_blank">
<title>${title}</title>
<style>
/* Render the email at its natural width and scroll when the pane is
   narrower — squeezing fixed-width email tables to fit collapses their
   columns into one-character-per-line rubble. */
html,
body {
  margin: 0 !important;
  padding: 0 !important;
  background: #ffffff !important;
  color: #111827 !important;
  font-family: Arial, Helvetica, sans-serif;
}
body {
  overflow-x: auto !important;
}
*,
*::before,
*::after {
  box-sizing: border-box !important;
}
img,
video {
  max-width: 100% !important;
  height: auto !important;
}
table {
  border-collapse: collapse;
}
a {
  color: #0064E0;
}
p {
  margin: 0 0 13px;
}
p:last-child {
  margin-bottom: 0;
}
.reach-mail-iframe-body {
  min-height: 100%;
  padding: 22px;
  line-height: 1.65;
  font-size: 14px;
}
.reach-mail-iframe-text {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
</head>
<body>
<div class="reach-mail-iframe-body">${String(bodyContent || '')}</div>
</body>
</html>`;
};

export const formatAttachmentSize = (size) => {
    const bytes = Number(size || 0);
    if (!Number.isFinite(bytes) || bytes <= 0) {
        return '0 KB';
    }

    if (bytes < 1024 * 1024) {
        return `${Math.max(1, Math.round(bytes / 1024))} KB`;
    }

    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
};

export const summarizeFolders = (conversations = []) => {
    if (!Array.isArray(conversations) || conversations.length === 0) {
        return {
            inbox: 0,
            ...DEFAULT_FOLDER_COUNTS,
        };
    }

    const inbox = conversations.reduce((total, conversation) => (
        total + Number(conversation?.unreadCount || (conversation?.unread ? 1 : 0) || 0)
    ), 0);

    return {
        inbox,
        starred: conversations.filter((conversation) => conversation?.starred).length,
        sent: conversations.filter((conversation) => String(conversation?.folder || '').toLowerCase() === 'sent').length,
        drafts: conversations.filter((conversation) => String(conversation?.folder || '').toLowerCase() === 'drafts').length,
        junk: conversations.filter((conversation) => String(conversation?.folder || '').toLowerCase() === 'junk').length,
        archive: conversations.filter((conversation) => String(conversation?.folder || '').toLowerCase() === 'archive').length,
    };
};

export const formatMailTime = (value) => {
    if (!value) {
        return '';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return String(value);
    }

    const now = new Date();
    const sameDay = date.toDateString() === now.toDateString();
    if (sameDay) {
        return new Intl.DateTimeFormat(undefined, {
            hour: '2-digit',
            minute: '2-digit',
        }).format(date);
    }

    return new Intl.DateTimeFormat(undefined, {
        month: 'short',
        day: 'numeric',
    }).format(date);
};

export const firstNonEmpty = (...values) => {
    for (const value of values) {
        const normalized = String(value || '').trim();
        if (normalized !== '') {
            return normalized;
        }
    }

    return '';
};

export const getInboxConversations = (conversations = []) => {
    if (!Array.isArray(conversations) || conversations.length === 0) {
        return [];
    }

    return conversations.map((conversation, index) => {
        const customer = firstNonEmpty(
            conversation?.customer,
            conversation?.name,
            conversation?.email,
            conversation?.recipientEmail,
            'Unknown sender',
        );
        const unreadCount = Number(conversation?.unreadCount || 0);

        return {
            ...conversation,
            customer,
            name: firstNonEmpty(conversation?.name, customer),
            initials: firstNonEmpty(conversation?.initials, initialsFor(customer)),
            folder: firstNonEmpty(conversation?.folder, 'inbox').toLowerCase(),
            time: firstNonEmpty(conversation?.time, formatMailTime(conversation?.timestamp)),
            tag: firstNonEmpty(conversation?.tag, unreadCount > 0 ? 'New' : ''),
            unread: Boolean(conversation?.unread ?? unreadCount > 0),
            selected: Boolean(conversation?.selected ?? index === 0),
            status: firstNonEmpty(conversation?.status, 'Open'),
            priority: firstNonEmpty(conversation?.priority, 'Medium'),
        };
    });
};

export const getConversationPreview = (conversation, limit = PREVIEW_LIMIT) => {
    const messages = Array.isArray(conversation?.messages) ? conversation.messages : [];
    const latestMessages = [...messages].reverse();
    const candidates = [
        conversation?.preview,
        ...latestMessages.flatMap((message) => [
            message?.body,
            message?.bodyText,
            message?.htmlBody,
            message?.body_html,
            message?.body_text,
        ]),
        conversation?.recipientEmail,
    ];

    for (const candidate of candidates) {
        const preview = cleanEmailPreviewText(candidate, limit);
        if (preview !== '') {
            return preview;
        }
    }

    return '';
};

export const filterInboxConversations = (conversations = [], folder = 'inbox') => {
    const normalizedFolder = String(folder || 'inbox').trim().toLowerCase();

    if (['inbox', 'all', 'all gyms', 'all templates'].includes(normalizedFolder)) {
        return conversations;
    }

    if (normalizedFolder === 'starred') {
        return conversations.filter((conversation) => conversation.starred || conversation.selected);
    }

    if (['sent', 'drafts', 'junk', 'archive'].includes(normalizedFolder)) {
        return conversations.filter((conversation) => String(conversation.folder || '').toLowerCase() === normalizedFolder);
    }

    const folderAliases = new Map([
        ['premium gyms', ['premium', 'premium fitness', 'kiosk pin']],
        ['onboarding', ['onboarding']],
        ['support', ['support']],
        ['billing & payments', ['billing']],
        ['churn prevention', ['churn', 'cancellation', 'refund']],
        ['leads', ['leads', 'feature request']],
        ['marketing', ['marketing', 'campaign']],
        ['billing', ['billing']],
    ]);
    const needles = folderAliases.get(normalizedFolder) || [normalizedFolder];

    return conversations.filter((conversation) => {
        const haystack = [
            conversation.customer,
            conversation.name,
            conversation.subject,
            conversation.preview,
            conversation.tag,
            conversation.folder,
        ].join(' ').toLowerCase();

        return needles.some((needle) => haystack.includes(needle));
    });
};
