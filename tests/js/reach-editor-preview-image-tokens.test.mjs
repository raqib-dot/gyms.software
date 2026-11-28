// The Reach editor canvas renders a template's HTML with v-html. The starter
// templates carry <img src="{{gym_logo_url}}">, which the browser took for a
// relative URL and requested from the editor page: GET
// /reach/campaigns/%7B%7Bgym_logo_url%7D%7D answered 405 and the logo showed
// broken. HtmlBlock.vue and TextBlock.vue now swap such tokens for their
// preview values on the canvas, and put the raw token back before saving.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

import {
    previewImageTokensInHtml,
    previewLookupFromMergeTags,
    resolvePreviewUrl,
    restoreImageTokensInHtml,
} from '../../resources/js/reach-editor/utils/previewImageTokens.ts';

const mergeTags = [
    { name: 'gym_logo_url', value: '{{gym_logo_url}}', preview_value: 'https://ironparadise.gyms.software/storage/logo.png' },
    { name: 'gym_name', value: '{{gym_name}}', preview_value: 'Iron Paradise' },
    { name: 'empty_logo', value: '{{empty_logo}}', preview_value: '' },
];
const lookup = previewLookupFromMergeTags(mergeTags);

const starter = '<table><tr><td><img src="{{gym_logo_url}}" alt="{{gym_name}}" width="120"></td></tr></table>';

test('a tokenised image src gets its preview URL on the canvas', () => {
    const html = previewImageTokensInHtml(starter, lookup);

    assert.match(html, /src="https:\/\/ironparadise\.gyms\.software\/storage\/logo\.png"/);
    assert.doesNotMatch(html, /\ssrc="\{\{/);
    assert.match(html, /data-mc-token-src="\{\{gym_logo_url\}\}"/);
    // Text and non-src attributes are left for the merge-tag chips.
    assert.match(html, /alt="\{\{gym_name\}\}"/);
});

test('a token with no preview value leaves an empty src, which the browser never requests', () => {
    const html = previewImageTokensInHtml('<img src="{{empty_logo}}">', lookup);
    assert.match(html, /src=""/);

    const unknown = previewImageTokensInHtml("<img src='{{not_a_tag}}'>", lookup);
    assert.match(unknown, /src=''/);
});

test('only image locations are put in a src', () => {
    const risky = previewLookupFromMergeTags([{ name: 'x', preview_value: 'javascript:alert(1)' }]);
    assert.equal(resolvePreviewUrl('{{x}}', risky), '');
    assert.equal(resolvePreviewUrl('{{gym_logo_url}}', lookup), 'https://ironparadise.gyms.software/storage/logo.png');
});

test('HTML without tokenised images is returned unchanged', () => {
    const html = '<p>Hello {{gym_name}}</p><img src="https://example.com/a.png">';
    assert.equal(previewImageTokensInHtml(html, lookup), html);
    assert.equal(restoreImageTokensInHtml(html), html);
});

test('saving from the inline editor puts the merge tag back', () => {
    const previewed = previewImageTokensInHtml(starter, lookup);
    assert.equal(restoreImageTokensInHtml(previewed), starter);

    const blank = previewImageTokensInHtml('<img src="{{empty_logo}}">', lookup);
    assert.equal(restoreImageTokensInHtml(blank), '<img src="{{empty_logo}}">');
});

test('the HTML and text blocks run their canvas HTML through the preview swap', () => {
    for (const file of ['HtmlBlock.vue', 'TextBlock.vue']) {
        const source = readFileSync(resolve('resources/js/reach-editor/components/blocks', file), 'utf8');
        assert.match(source, /previewImageTokensInHtml\(/, `${file} should swap image tokens`);
        assert.match(source, /restoreImageTokensInHtml\(editorEl\.value\.innerHTML\)/, `${file} should restore tokens on save`);
        assert.match(source, /innerHTML = withPreviewImages\(/, `${file} should not put raw image tokens in the editor`);
    }
});
