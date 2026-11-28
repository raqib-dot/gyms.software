import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import test from 'node:test';

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const icons = read('resources/js/kiosk/icons.ts');
const kiosk = read('resources/js/kiosk/index.tsx');
const keyboard = read('resources/js/kiosk/keyboard.tsx');
const vite = read('vite.config.js');

const pinned = [...icons.matchAll(/lucide-react\/dist\/esm\/icons\/([a-z0-9-]+\.js)/g)].map(([, f]) => f);

test('the kiosk imports its icons from its own barrel, never lucide-react', () => {
  // The lucide-react barrel drags the whole shared 635-icon chunk onto the
  // kiosk's boot path; the deep-import barrel keeps it to the ~39 it uses.
  assert.ok(pinned.length >= 30, `expected the kiosk icon barrel to pin its icons, found ${pinned.length}`);
  assert.doesNotMatch(kiosk, /from 'lucide-react'/);
  assert.doesNotMatch(keyboard, /from 'lucide-react'/);
  // vite.config.js reads icons.ts to build the kiosk icon chunk — the rule
  // and the barrel must stay wired together.
  assert.match(vite, /resources\/js\/kiosk\/icons\.ts/);
  assert.match(vite, /lucide-kiosk-icons/);
});

test('every pinned icon module is the canonical file, not an alias', () => {
  // lucide renames icons by demoting the old file to a one-line re-export of
  // the new canonical (help-circle -> circle-question-mark, home -> house,
  // loader-2 -> loader-circle...). An alias still RESOLVES, so the build
  // passes — but the canonical it re-exports falls outside the chunk rule
  // and silently chains the kiosk back onto the full shared icon chunk.
  // If this fails after a lucide upgrade, repoint the import in icons.ts at
  // the module the alias re-exports.
  for (const file of pinned) {
    const path = new URL(`../../node_modules/lucide-react/dist/esm/icons/${file}`, import.meta.url);
    assert.ok(existsSync(path), `${file} no longer exists in lucide-react`);
    const source = readFileSync(path, 'utf8');
    assert.match(
      source,
      /createLucideIcon\(/,
      `${file} is an alias re-export now, not a canonical icon module — repoint icons.ts at ${source.match(/from '\.\/([a-z0-9-]+\.js)'/)?.[1] ?? 'its canonical module'}`
    );
  }
});
