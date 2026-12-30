import assert from 'node:assert/strict';

import {
    appendConversations,
    refreshRequests,
    filterInboxConversations,
    formatAttachmentSize,
    buildEmailPreviewSrcDoc,
    getConversationPreview,
    getInboxConversations,
    initialsFor,
    normalizeEmailLinkHref,
    plainTextFromHtml,
    summarizeFolders,
} from '../../resources/js/reach-mail/utils.ts';

assert.equal(initialsFor('Premium Fitness'), 'PF');
assert.equal(initialsFor('john@example.com'), 'J');
assert.equal(plainTextFromHtml('<p>Hello<br>Team</p>'), 'Hello Team');
const emailSrcDoc = buildEmailPreviewSrcDoc('<table width="1200"><tr><td><img src="https://example.com/a.png"></td></tr></table>');
assert.ok(emailSrcDoc.includes('<base target="_blank">'));
assert.ok(emailSrcDoc.includes('overflow-x: auto !important'));
assert.ok(emailSrcDoc.includes('max-width: 100% !important'));
assert.ok(emailSrcDoc.includes('<table width="1200"'));
assert.equal(
    plainTextFromHtml('<head><style>#outlook a { padding:0; }</style></head><p>Hello&nbsp;Team</p>'),
    'Hello Team',
);
assert.equal(normalizeEmailLinkHref('www.gyminsider.nl'), 'https://www.gyminsider.nl');
assert.equal(normalizeEmailLinkHref('gyminsider.nl/artikel/72204?ref=mail'), 'https://gyminsider.nl/artikel/72204?ref=mail');
assert.equal(normalizeEmailLinkHref('www.example.com:8080/path'), 'https://www.example.com:8080/path');
assert.equal(normalizeEmailLinkHref('//cdn.example.com/a'), 'https://cdn.example.com/a');
assert.equal(normalizeEmailLinkHref('https://example.com/a'), 'https://example.com/a');
assert.equal(normalizeEmailLinkHref('mailto:madelon@example.nl'), 'mailto:madelon@example.nl');
assert.equal(normalizeEmailLinkHref('tel:+31642566428'), 'tel:+31642566428');
assert.equal(normalizeEmailLinkHref('first.last@example.nl'), 'mailto:first.last@example.nl');
assert.equal(normalizeEmailLinkHref('#section'), '#section');
assert.equal(normalizeEmailLinkHref('/unsubscribe'), null);
assert.equal(normalizeEmailLinkHref('page.html'), null);
assert.equal(normalizeEmailLinkHref('offers/summer'), null);
assert.equal(normalizeEmailLinkHref(''), null);
assert.equal(formatAttachmentSize(1258291), '1.2 MB');
assert.deepEqual(getInboxConversations([]), []);
assert.equal(getInboxConversations([{ customer: 'Premium Fitness' }])[0].customer, 'Premium Fitness');
assert.equal(getInboxConversations([{ customer: 'Premium Fitness' }])[0].selected, true);
assert.equal(
    getConversationPreview({
        preview: '#outlook a { padding:0; } body { margin:0; padding:0; }',
        messages: [{
            body: '',
            htmlBody: '<html><head><style>body { margin:0; }</style></head><body><p>Advance your AWS expertise with Training &amp; Certification resources.</p></body></html>',
        }],
    }),
    'Advance your AWS expertise with Training & Certification resources.',
);
assert.ok(getConversationPreview({ preview: '<style>body{margin:0}</style><p>Hello</p>' }).length <= 130);
assert.equal(filterInboxConversations(getInboxConversations([{ customer: 'Billing Team', folder: 'billing' }]), 'billing')[0].customer, 'Billing Team');
assert.deepEqual(
    summarizeFolders([{ unreadCount: 2 }, { unreadCount: 3 }, { unreadCount: 0 }]),
    {
        inbox: 5,
        starred: 0,
        sent: 0,
        drafts: 0,
        junk: 0,
        archive: 0,
    },
);
assert.equal(summarizeFolders([]).inbox, 0);

assert.deepEqual(
    appendConversations([{ id: '3' }, { id: '2' }], [{ id: '2' }, { id: '1' }]).map(({ id }) => id),
    ['3', '2', '1'],
);
assert.deepEqual(refreshRequests(0), [{ page: 1, per_page: 25 }]);
assert.deepEqual(refreshRequests(3), [{ page: 1, per_page: 75 }]);
assert.deepEqual(refreshRequests(5), [{ page: 1, per_page: 100 }, { page: 2, per_page: 100 }]);
