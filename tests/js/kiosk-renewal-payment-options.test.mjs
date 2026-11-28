import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const source = read('resources/js/kiosk/index.tsx');
const controller = read('app/Http/Controllers/KioskController.php');
const surface = read('resources/css/kiosk-surface.css');
const kit = read('resources/design-system/ui_kits/kiosk/kiosk.css');

test('cash-only renewal shows only a blue pay-at-reception action and a gym cash notice', () => {
  const renewalStart = source.indexOf('const RenewalPanel = ({');
  const renewalSource = source.slice(renewalStart, source.indexOf('const AccessScreen', renewalStart));

  assert.notEqual(renewalStart, -1);
  assert.match(renewalSource, /const renewalPaymentOptions =/);
  assert.match(renewalSource, /const cardPaymentEnabled =/);
  assert.match(renewalSource, /const payAtReceptionEnabled =/);
  assert.match(renewalSource, /const cashOnlyRenewal = gymTakesPaymentAtReception && !cardPaymentEnabled && !cardReaderEnabled;/);
  assert.match(renewalSource, /\{gymName\} only accepts cash payments\./);

  const actionsStart = renewalSource.indexOf('<div className="kiosk-renewal-actions">');
  assert.notEqual(actionsStart, -1);
  const cashOnlyStart = renewalSource.indexOf('cashOnlyRenewal ? (', actionsStart);
  const cashOnlyBranch = renewalSource.slice(cashOnlyStart, renewalSource.indexOf(') : (', cashOnlyStart));
  assert.match(cashOnlyBranch, /className="kiosk-renewal-pay" onClick=\{payAtReception\}/);
  assert.doesNotMatch(cashOnlyBranch, /startCardPayment|startCardReaderPayment/);
});

test('renewal panel includes a show plans view for member plan selection', () => {
  const renewalStart = source.indexOf('const RenewalPanel = ({');
  const renewalSource = source.slice(renewalStart, source.indexOf('const AccessScreen', renewalStart));

  assert.notEqual(renewalStart, -1);
  assert.match(renewalSource, /const renewalPlanOptions = renewal\.renewal_plan_options;/);
  assert.match(renewalSource, /Array\.isArray\(renewalPlanOptions\?\.plans\)/);
  assert.match(renewalSource, /const \[showPlans, setShowPlans\] = useState\(false\);/);
  assert.match(renewalSource, /Show plans/);
  assert.match(renewalSource, /showPlans \? \(/);
  assert.match(renewalSource, /plans\.map\(\(plan: AnyRecord\)/);
  assert.match(renewalSource, /setPlanId\(String\(plan\.id\)\)/);
  assert.match(renewalSource, /formatCurrency\(plan\.price, plan\.currency \|\| 'GBP'\)/);
  assert.doesNotMatch(renewalSource, /<select value=\{planId\}/);
});

test('React renewal required popup follows the light mockup', () => {
  const renewalStart = source.indexOf('const RenewalPanel = ({');
  const renewalSource = source.slice(renewalStart, source.indexOf('const AccessScreen', renewalStart));

  assert.notEqual(renewalStart, -1);
  // Text and pay buttons on the left, the chosen plan and the plan list toggle
  // on the right, and the card widens once the plans are open.
  assert.match(renewalSource, /className=\{`kiosk-renewal-card\$\{showPlans \? ' is-expanded' : ''\}`\}/);
  assert.match(renewalSource, /className=\{`kiosk-renewal-top\$\{showRenewalAside \? '' : ' is-single'\}`\}/);
  assert.match(renewalSource, /<div className="kiosk-renewal-main">/);
  assert.match(renewalSource, /<div className="kiosk-renewal-aside">/);
  assert.match(renewalSource, /'Renewal required'/);
  assert.match(renewalSource, /'Time to renew'/);
  assert.match(renewalSource, /Membership needs attention/);
  assert.doesNotMatch(renewalSource, /renewal\.member\?\.name \|\| 'Membership needs attention'/);
  assert.match(renewalSource, />Selected plan</);
  assert.match(renewalSource, /Selected: \{selectedPlan\.name\}/);
  assert.match(renewalSource, /className="kiosk-renewal-plan-grid"/);

  // The wording the gym asked for. A missed payment keeps the server's line,
  // which names the amount and the date.
  assert.match(renewalSource, /'You do not have valid membership\. Please select a plan and pay\.'/);
  assert.match(renewalSource, /const renewalMessage = paymentFailed && renewal\.message\s*\? String\(renewal\.message\)/);
  assert.doesNotMatch(source, /Your month is up/);
  assert.doesNotMatch(controller, /is up\. Pay now to carry on\./);
  assert.match(controller, /protected function kioskRenewalMessage\(Membership \$membership, string \$failedAmountLabel, \?string \$amountDueLabel = null\): \?string\s*\{\s*if \(! \$membership->isPastDue\(\)\) \{\s*return null;/);

  // The sign-in screen's overlay is the mockup's light ground, not the old
  // dark blur.
  const overlayStart = source.indexOf('<div className="kiosk-renewal-overlay">');
  assert.notEqual(overlayStart, -1);
  assert.match(source.slice(overlayStart, overlayStart + 260), /<div className="kiosk-renewal-scroll">\s*<RenewalPanel payload=\{payload\} renewal=\{renewal\} onDone=\{onRenewalDone\}/);

  for (const css of [surface, kit]) {
    assert.match(css, /\.kiosk-renewal-overlay \{/);
    assert.match(css, /\.kiosk-renewal-overlay::before \{ width: 76vmax;/);
    assert.match(css, /\.kiosk-renewal-card \{/);
    assert.match(css, /\.kiosk-renewal-card\.is-expanded \{/);
    assert.match(css, /\.kiosk-renewal-pay \{/);
    assert.match(css, /\.kiosk-renewal-aside::before \{/);
    assert.match(css, /\.kiosk-renewal-toggle \{/);
    assert.match(css, /\.kiosk-renewal-option\.is-selected \{/);
  }
});

test('Pay now takes the money on the card reader assigned to the terminal', () => {
  const renewalStart = source.indexOf('const RenewalPanel = ({');
  const renewalSource = source.slice(renewalStart, source.indexOf('const AccessScreen', renewalStart));

  assert.notEqual(renewalStart, -1);
  // One pay button, as on the mockup. With a reader it pushes the amount to
  // the reader; only a terminal without one opens the card form on screen.
  assert.match(renewalSource, /\{cardReaderEnabled \|\| cardPaymentEnabled \? \(/);
  assert.match(renewalSource, /onClick=\{cardReaderEnabled \? startCardReaderPayment : startCardPayment\}/);
  assert.match(renewalSource, /data-kiosk-pay-with=\{cardReaderEnabled \? 'card-reader' : 'screen'\}/);
  assert.equal((renewalSource.match(/\bPay now\b/g) || []).length, 1);
  assert.doesNotMatch(renewalSource, /Pay on screen|Pay on the card reader/);

  // The reader payment settles the renewal itself, against the reader.
  assert.match(renewalSource, /await cardReader\.start\(\{\s*purpose: 'renewal',/);
  assert.match(renewalSource, /requestJson\(payload, '\/check-in\/renewal\/complete', \{\s*provider: 'stripe_reader',/);
  assert.match(renewalSource, /<CardReaderPrompt\s/);
});

test('React renewal plan selection survives returning to the same membership renewal', () => {
  const renewalStart = source.indexOf('const RenewalPanel = ({');
  const renewalSource = source.slice(renewalStart, source.indexOf('const AccessScreen', renewalStart));

  assert.notEqual(renewalStart, -1);
  assert.match(renewalSource, /const renewalPlanSelectionKey = membershipId/);
  assert.match(renewalSource, /window\.sessionStorage\.getItem\(renewalPlanSelectionKey\)/);
  assert.match(renewalSource, /const validStoredRenewalPlanId =/);
  assert.match(renewalSource, /validStoredRenewalPlanId\s*\|\|\s*renewal\.membership_plan_id/);
  assert.match(renewalSource, /window\.sessionStorage\.setItem\(renewalPlanSelectionKey, String\(plan\.id\)\);/);
});

