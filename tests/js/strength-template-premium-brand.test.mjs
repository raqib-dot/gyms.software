import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const homeSource = readFileSync(new URL('../../resources/views/tenant/templates/strength/home.blade.php', import.meta.url), 'utf8');
const membershipsSource = readFileSync(new URL('../../resources/views/tenant/templates/strength/memberships.blade.php', import.meta.url), 'utf8');
const facilitiesSource = readFileSync(new URL('../../resources/views/tenant/templates/strength/facilities.blade.php', import.meta.url), 'utf8');
const footerSource = readFileSync(new URL('../../resources/views/components/tenant/website/footer.blade.php', import.meta.url), 'utf8');
const navSource = readFileSync(new URL('../../resources/views/components/tenant/website/nav.blade.php', import.meta.url), 'utf8');

test('strength homepage follows the mockup section order on real data', () => {
  // Hero with grain overlay, media and proof row, then pillars, values bar,
  // programs, the membership grid and the closing day-pass CTA.
  assert.match(homeSource, /data-strength-premium-hero/);
  assert.match(homeSource, /data-strength-hero-grain/);
  assert.match(homeSource, /data-strength-hero-media/);
  assert.match(homeSource, /data-strength-hero-proof/);
  assert.match(homeSource, /data-strength-hero-pillars/);
  assert.match(homeSource, /data-strength-values/);
  assert.match(homeSource, /data-strength-programs/);
  assert.match(homeSource, /data-strength-plan-grid/);
  assert.match(homeSource, /data-strength-membership-card/);
  assert.match(homeSource, /data-strength-final-day-pass/);
  assert.match(homeSource, /data-strength-mobile-join-bar/);

  const order = [
    'data-strength-premium-hero',
    'data-strength-values',
    'data-strength-programs',
    'data-strength-plan-grid',
    'data-strength-final-day-pass',
  ].map((marker) => homeSource.indexOf(marker));
  assert.deepEqual(order, [...order].sort((a, b) => a - b), 'homepage sections are out of mockup order');
});

test('strength memberships use premium plan psychology without monthly value boxes', () => {
  assert.match(membershipsSource, /data-strength-plan-persona/);
  assert.doesNotMatch(membershipsSource, /data-strength-monthly-equivalent/);
  assert.match(membershipsSource, /Built For Consistency/);
  assert.match(membershipsSource, /Transformation Plan/);
  assert.match(membershipsSource, /Best Value/);
});

test('strength facilities and footer sell the premium brand experience', () => {
  assert.match(facilitiesSource, /data-strength-luxury-facilities/);
  assert.match(facilitiesSource, /data-strength-atmosphere-gallery/);
  assert.match(facilitiesSource, /Recovery-ready environment/);
  assert.match(facilitiesSource, /Designed like a performance club/);

  // Footer per the mockup: mission + socials, then explore / membership /
  // contact columns, with the member login living in the membership column.
  assert.match(footerSource, /data-strength-premium-footer/);
  assert.match(footerSource, /data-strength-footer-mission/);
  assert.match(footerSource, /data-strength-footer-social="instagram"/);
  assert.match(footerSource, /data-strength-footer-column="explore"/);
  assert.match(footerSource, /data-strength-footer-column="membership"/);
  assert.match(footerSource, /data-strength-footer-column="contact"/);
  assert.match(footerSource, /data-strength-member-login="footer"/);
  assert.doesNotMatch(footerSource, /data-strength-footer-visual-feed/, 'the visual feed was dropped with the mockup footer');
});

test('strength header uses a controlled premium responsive layout', () => {
  assert.match(navSource, /data-strength-premium-nav/);
  assert.match(navSource, /max-w-\[84rem\]/);
  assert.match(navSource, /min-\[1180px\]:grid-cols-\[minmax\(0,260px\)_minmax\(0,1fr\)_auto\]/);
  assert.match(navSource, /data-strength-brand-subtitle/);
  assert.match(navSource, /hidden[^"]*sm:block/);
  assert.match(navSource, /data-strength-desktop-nav/);
  assert.match(navSource, /min-\[1180px\]:flex/);
  assert.match(navSource, /data-strength-cta-group/);
  assert.match(navSource, /data-strength-header-join/);
  assert.match(navSource, /min-h-\[44px\]/);
  assert.match(navSource, /data-strength-mobile-panel/);
  assert.match(navSource, /fixed inset-0/);
  assert.match(navSource, /data-tenant-owner-dashboard-link="mobile-menu"/);
});
