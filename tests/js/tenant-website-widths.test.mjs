import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const layoutSource = readFileSync(new URL('../../resources/views/tenant/templates/layout.blade.php', import.meta.url), 'utf8');

test('tenant gym websites use 1440px outer and 1400px content widths on desktop', () => {
  assert.match(layoutSource, /--tenant-website-outer-width:\s*1440px;/);
  assert.match(layoutSource, /--tenant-website-content-width:\s*1400px;/);
  assert.match(layoutSource, /data-tenant-website-outer/);
  assert.match(layoutSource, /max-w-\[1440px\]/);
  assert.match(layoutSource, /\[data-public-shell="tenant-website"\]\s+:is\(/);

  for (const selector of [
    '.max-w-\\[72rem\\]',
    '.max-w-\\[75rem\\]',
    '.max-w-\\[78rem\\]',
    '.max-w-\\[82rem\\]',
    '.max-w-\\[90rem\\]',
    '.max-w-\\[92rem\\]',
    '.max-w-6xl',
  ]) {
    assert.ok(
      layoutSource.includes(selector),
      `Expected tenant website desktop content width override to include ${selector}`,
    );
  }

  assert.match(layoutSource, /max-width:\s*var\(--tenant-website-content-width\);/);
});
