import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

// The kiosk rules moved out of app.css into the partials the kiosk-only
// stylesheet is built from; read those so this test does not care which
// partial a rule ended up in.
const css = ['kiosk-surface.css', 'foundation.css', 'app.css']
    .map((file) => readFileSync(new URL(`../../resources/css/${file}`, import.meta.url), 'utf8'))
    .join('\n');

test('React kiosk uses a professional Android-first screen font stack', () => {
  assert.match(css, /#kiosk-react-root\s*\{/);
  assert.match(css, /--font-kiosk:[^;]*Roboto[^;]*Noto Sans[^;]*Segoe UI[^;]*Inter/i);
  assert.match(css, /#kiosk-react-root\s+:where\(h1,\s*h2,\s*h3,\s*h4,\s*h5,\s*h6,\s*label,\s*button,\s*input,\s*select,\s*textarea,\s*option\):not\(\.font-mono\)/);
  assert.match(css, /#kiosk-react-root\s+:where\(input::placeholder,\s*textarea::placeholder\)/);
  assert.match(css, /#kiosk-react-root\s+\.font-mono\s*\{/);
});
