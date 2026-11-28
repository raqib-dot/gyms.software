import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../resources/js/monitoring-station/index.jsx', import.meta.url), 'utf8');
const css = readFileSync(new URL('../../resources/css/monitoring-station.css', import.meta.url), 'utf8');
const liveFeed = readFileSync(new URL('../../resources/views/components/dashboard/live-feed.blade.php', import.meta.url), 'utf8');

test('holding is the only decision the desk can take', () => {
  const actionsStart = source.indexOf('<div className="ms-actions">');
  assert.notEqual(actionsStart, -1);
  const actions = source.slice(actionsStart, source.indexOf('</div>', source.indexOf('View member')));

  assert.match(actions, /Hold at desk/);
  assert.match(actions, /Release hold/);
  assert.doesNotMatch(actions, /Confirm entry/);
  assert.doesNotMatch(actions, /Deny entry/);
  assert.doesNotMatch(source, /onDecide\(entry, 'confirmed'\)/);
  assert.doesNotMatch(source, /onDecide\(entry, 'denied'\)/);
});

test('holding asks the desk why, and sends the note with the decision', () => {
  assert.match(source, /const \[holdFormOpen, setHoldFormOpen\] = useState\(false\);/);
  assert.match(source, /Why are they being held\?/);
  assert.match(source, /onDecide\(entry, 'held', holdNote\)/);
  assert.match(source, /const decide = async \(entry, decision, note = ''\)/);
  assert.match(source, /JSON\.stringify\(note\.trim\(\) !== '' \? \{ decision, note: note\.trim\(\) \} : \{ decision \}\)/);
  assert.match(css, /\.ms-hold-form \{/);
});

test('the feed tags a held entry and flips it to released', () => {
  assert.match(source, /held: \{ label: 'ON HOLD CANNOT EXIT', tone: 'warn' \},/);
  assert.match(source, /released: \{ label: 'HOLD RELEASED', tone: 'release' \},/);
  // Green background, orange text — badge, status chip and both release buttons.
  assert.match(css, /--ms-release: #15803d;/);
  assert.match(css, /--ms-release-text: #fb923c;/);
  assert.match(css, /\.ms-badge-release \{ background: var\(--ms-release\); color: var\(--ms-release-text\); \}/);
  assert.match(css, /\.ms-status-release \{ background: var\(--ms-release\); color: var\(--ms-release-text\); \}/);
  assert.match(css, /\.ms-btn-release \{\s*background: var\(--ms-release\);\s*color: var\(--ms-release-text\);/);
});

test('the note staff left shows on the entry', () => {
  assert.match(source, /\{entry\.hold_note \? \(/);
  assert.match(source, /<span className="ms-feed-note">\{entry\.hold_note\}<\/span>/);
  assert.match(source, /const note = entry\.hold_note \?\? entry\.failure_reason;/);
  assert.match(css, /\.ms-feed-note \{/);

  // Dashboard live activity feed says the same thing.
  assert.match(liveFeed, /\$onHold => 'ON HOLD CANNOT EXIT',/);
  assert.match(liveFeed, /\$holdReleased => 'HOLD RELEASED',/);
  assert.match(liveFeed, /bg-\[#15803d\] text-\[#fb923c\]/);
  assert.match(liveFeed, /\$holdNote = \$checkIn->desk_hold_note;/);
  assert.match(liveFeed, /function badgeFor\(type, isHeld, holdReleased\)/);
});

test('nothing queues photos for review any more', () => {
  assert.doesNotMatch(source, /needs_review/);
  assert.doesNotMatch(source, /Need review/);
  assert.doesNotMatch(source, /'review'/);
  assert.doesNotMatch(source, /capture\.reviewed/);
  assert.match(source, /\{stats\.on_hold \?\? 0\}/);
  assert.match(source, /<div className="ms-tile-label">On hold<\/div>/);
});

test('the kiosk stops a held member with a clear message', () => {
  const kiosk = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

  assert.match(kiosk, /const DeskHoldNotice = /);
  assert.match(kiosk, /data-kiosk-desk-hold="true"/);
  assert.match(kiosk, /Please see the front desk before you sign in\./);
  assert.match(kiosk, /Please see the front desk before you sign out\./);
  assert.match(kiosk, /data\.success === false && data\.failure_reason === 'held_at_desk'/);
  assert.match(kiosk, /errorPayload\?\.failure_reason === 'held_at_desk'/);
  // Sign-in, the sign-out landing, and the class screen each render it.
  assert.equal(kiosk.match(/<DeskHoldNotice /g).length, 3);
});
