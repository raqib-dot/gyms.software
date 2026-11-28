import fs from 'node:fs/promises';
import path from 'node:path';
import { chromium } from 'playwright';

const BASE_URL = process.env.CAPTURE_BASE_URL ?? 'https://gyms.software';
const USERNAME = process.env.CAPTURE_USERNAME ?? '';
const PASSWORD = process.env.CAPTURE_PASSWORD ?? '';
const CAPTURE_DIR = path.resolve(process.cwd(), 'output/playwright/help-centre-owner-docs');
const PUBLISH_DIR = path.resolve(process.cwd(), 'public/images/help-centre/owner-docs');

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const toAbsolute = (urlPath) => (urlPath.startsWith('http') ? urlPath : new URL(urlPath, BASE_URL).toString());

async function ensureOutputDir() {
  await fs.mkdir(CAPTURE_DIR, { recursive: true });
  await fs.mkdir(PUBLISH_DIR, { recursive: true });
}

async function clearHighlights(page) {
  await page.evaluate(() => {
    document.querySelectorAll('[data-doc-highlight="1"]').forEach((el) => {
      el.removeAttribute('data-doc-highlight');
      el.style.outline = '';
      el.style.boxShadow = '';
      el.style.borderRadius = '';
      el.style.transition = '';
    });
  });
}

async function applyHighlights(page, selectors = []) {
  if (!Array.isArray(selectors) || selectors.length === 0) {
    return;
  }

  await page.evaluate((items) => {
    for (const selector of items) {
      const nodes = document.querySelectorAll(selector);
      nodes.forEach((node) => {
        node.setAttribute('data-doc-highlight', '1');
        node.style.outline = '3px solid #ff5a36';
        node.style.boxShadow = '0 0 0 4px rgba(255, 90, 54, 0.3)';
        node.style.borderRadius = '8px';
        node.style.transition = 'outline 120ms ease';
      });
    }
  }, selectors);
}

async function goto(page, urlPath, waitForSelector) {
  await page.goto(toAbsolute(urlPath), { waitUntil: 'domcontentloaded' });
  if (waitForSelector) {
    await page.waitForSelector(waitForSelector, { timeout: 20000 });
  }
  await sleep(500);
}

async function captureLocator(page, {
  fileName,
  locator,
  highlightSelectors = [],
  clipPadding = 0,
}) {
  const target = typeof locator === 'string' ? page.locator(locator).first() : locator.first();

  await clearHighlights(page);
  await target.waitFor({ state: 'visible', timeout: 20000 });
  await target.scrollIntoViewIfNeeded();
  await sleep(250);
  await applyHighlights(page, highlightSelectors);
  await sleep(250);

  const outPath = path.join(CAPTURE_DIR, fileName);

  if (clipPadding > 0) {
    const box = await target.boundingBox();
    if (!box) {
      throw new Error(`Unable to compute clipping box for ${fileName}`);
    }

    const x = Math.max(0, box.x - clipPadding);
    const y = Math.max(0, box.y - clipPadding);
    const width = box.width + clipPadding * 2;
    const height = box.height + clipPadding * 2;

    await page.screenshot({
      path: outPath,
      type: 'png',
      clip: { x, y, width, height },
      animations: 'disabled',
    });
  } else {
    await target.screenshot({
      path: outPath,
      type: 'png',
      animations: 'disabled',
    });
  }

  await clearHighlights(page);
  return outPath;
}

async function publishScreenshots(capturedPaths) {
  for (const capturedPath of capturedPaths) {
    const fileName = path.basename(capturedPath);
    const targetPath = path.join(PUBLISH_DIR, fileName);
    await fs.copyFile(capturedPath, targetPath);
  }
}

async function openTerminalCard(page, titleText) {
  const card = page.locator('details.kiosk-terminal-card').filter({ hasText: titleText }).first();
  await card.waitFor({ state: 'visible', timeout: 20000 });
  await card.evaluate((el) => {
    el.setAttribute('open', 'open');
  });
  await sleep(250);
  return card;
}

async function run() {
  if (!USERNAME || !PASSWORD) {
    throw new Error(
      'Missing credentials. Set CAPTURE_USERNAME and CAPTURE_PASSWORD before running this script.',
    );
  }

  await ensureOutputDir();

  const browser = await chromium.launch({
    headless: true,
  });

  const context = await browser.newContext({
    viewport: { width: 1600, height: 1200 },
  });

  const page = await context.newPage();
  const generated = [];

  try {
    await goto(page, '/login', 'input[name="email"]');
    await page.locator('input[name="email"]').fill(USERNAME);
    await page.locator('input[name="password"]').fill(PASSWORD);
    await page.getByRole('button', { name: /sign in/i }).click();
    await page.waitForURL('**/dashboard', { timeout: 20000 });
    await page.waitForSelector('#sidebar', { timeout: 20000 });

    generated.push(await captureLocator(page, {
      fileName: 'dashboard-sidebar-navigation.png',
      locator: '#sidebar',
      highlightSelectors: [
        '#sidebar a[href$="/help-centre"]',
        '#sidebar a[href$="/feedback"]',
      ],
    }));

    generated.push(await captureLocator(page, {
      fileName: 'dashboard-overview.png',
      locator: '#modern-dashboard-root',
      highlightSelectors: [
        '#modern-dashboard-root a[href*="/members"]',
        '#modern-dashboard-root a[href*="/dashboard/activity"]',
      ],
      clipPadding: 8,
    }));

    await goto(page, '/members', 'table');
    generated.push(await captureLocator(page, {
      fileName: 'members-directory.png',
      locator: 'main .space-y-6',
      highlightSelectors: [
        'a[href$="/members/create"]',
        'input[name="search"]',
        'select[name="status"]',
      ],
      clipPadding: 8,
    }));

    const firstMemberHref = await page.locator('tbody a[href*="/members/"]').first().getAttribute('href');
    if (!firstMemberHref) {
      throw new Error('No member row was found to continue captures.');
    }

    const firstMemberUrl = new URL(firstMemberHref, BASE_URL);
    const firstMemberPath = firstMemberUrl.pathname;

    await goto(page, '/members/create', '#membership_plan_id');
    generated.push(await captureLocator(page, {
      fileName: 'member-create-membership-assignment.png',
      locator: 'div.bg-white:has(#membership_plan_id)',
      highlightSelectors: ['#membership_plan_id'],
      clipPadding: 6,
    }));

    await goto(page, firstMemberPath, 'h1');
    generated.push(await captureLocator(page, {
      fileName: 'member-profile-signin-qr.png',
      locator: 'div.bg-white:has(h2:has-text("Sign-in QR Code"))',
      highlightSelectors: [
        '#member-sign-in-qr-payload',
        'form[action*="regenerate-qr"] button',
      ],
      clipPadding: 6,
    }));

    generated.push(await captureLocator(page, {
      fileName: 'member-profile-quick-actions.png',
      locator: 'div.bg-white:has(h2:has-text("Quick Actions"))',
      highlightSelectors: ['form[action*="send-credentials-email"] button'],
      clipPadding: 6,
    }));

    await goto(page, `${firstMemberPath}/edit`, '#first_name');
    generated.push(await captureLocator(page, {
      fileName: 'member-edit-membership-plan.png',
      locator: 'div.bg-white:has(h2:has-text("Membership"))',
      highlightSelectors: ['#membership_plan_id'],
      clipPadding: 6,
    }));

    generated.push(await captureLocator(page, {
      fileName: 'member-edit-fingerprint.png',
      locator: 'div.bg-white:has(h2:has-text("Fingerprint"))',
      highlightSelectors: ['#member-fingerprint-scan-btn', '#member-fingerprint-clear-btn'],
      clipPadding: 6,
    }));

    generated.push(await captureLocator(page, {
      fileName: 'member-edit-pin-management.png',
      locator: 'div.bg-white:has(h2:has-text("Access Credentials"))',
      highlightSelectors: ['#generate-pin-btn'],
      clipPadding: 6,
    }));

    await goto(page, '/settings', 'h1');
    generated.push(await captureLocator(page, {
      fileName: 'settings-overview.png',
      locator: 'main .grid',
      highlightSelectors: [
        'a[href$="/settings/kiosk/links"]',
        'a[href$="/settings/integrations"]',
        'a[href$="/settings/billing"]',
      ],
      clipPadding: 6,
    }));

    await goto(page, '/settings/kiosk/links', 'details.kiosk-terminal-card');

    const signInCard = await openTerminalCard(page, 'Sign-in & Registration Terminal');
    generated.push(await captureLocator(page, {
      fileName: 'terminal-signin-summary.png',
      locator: signInCard.locator('summary'),
      highlightSelectors: [
        'details.kiosk-terminal-card summary button[type="submit"]',
      ],
      clipPadding: 6,
    }));

    generated.push(await captureLocator(page, {
      fileName: 'terminal-signin-authentication-options.png',
      locator: signInCard.locator('form.kiosk-settings-form').first(),
      highlightSelectors: [
        'input[name="check_in_methods[]"]',
        'input[name="registration_require_email_otp"]',
      ],
      clipPadding: 8,
    }));

    const signOutCard = await openTerminalCard(page, 'Sign-out Terminal');
    generated.push(await captureLocator(page, {
      fileName: 'terminal-signout-summary.png',
      locator: signOutCard.locator('summary'),
      highlightSelectors: ['details.kiosk-terminal-card summary .kiosk-issue-btn'],
      clipPadding: 6,
    }));

    const registrationCard = await openTerminalCard(page, 'Registration Terminal');
    generated.push(await captureLocator(page, {
      fileName: 'terminal-registration-summary.png',
      locator: registrationCard.locator('summary'),
      highlightSelectors: ['details.kiosk-terminal-card summary .kiosk-issue-btn'],
      clipPadding: 6,
    }));

    const classesCard = await openTerminalCard(page, 'Classes Terminal');
    generated.push(await captureLocator(page, {
      fileName: 'terminal-classes-summary.png',
      locator: classesCard.locator('summary'),
      highlightSelectors: ['details.kiosk-terminal-card summary .kiosk-license-card'],
      clipPadding: 6,
    }));

    const posCard = await openTerminalCard(page, 'POS Terminal');
    generated.push(await captureLocator(page, {
      fileName: 'terminal-pos-summary.png',
      locator: posCard.locator('summary'),
      highlightSelectors: ['details.kiosk-terminal-card summary .kiosk-license-card'],
      clipPadding: 6,
    }));

    await goto(page, '/settings/integrations', 'form[action*="integrations/biometric"]');
    generated.push(await captureLocator(page, {
      fileName: 'integrations-biometric-engine.png',
      locator: 'div.bg-white:has(h3:has-text("Fingerprint / Biometric Engine"))',
      highlightSelectors: [
        'input[name="biometric_url"]',
        'input[name="biometric_api_key"]',
        'form[action*="integrations/biometric"] button[type="submit"]',
      ],
      clipPadding: 6,
    }));

    await goto(page, '/settings/billing', 'h1');
    generated.push(await captureLocator(page, {
      fileName: 'billing-plan-comparison.png',
      locator: 'main div:has(h3:has-text("Plan comparison"))',
      highlightSelectors: ['table'],
      clipPadding: 6,
    }));

    generated.push(await captureLocator(page, {
      fileName: 'billing-upgrade-paths.png',
      locator: 'main div:has(h3:has-text("Upgrade paths"))',
      highlightSelectors: ['button'],
      clipPadding: 6,
    }));

    await goto(page, '/dashboard/activity', '#activity-station-root');
    generated.push(await captureLocator(page, {
      fileName: 'activity-current-signin-verification.png',
      locator: 'article:has(h2:has-text("Current Sign-In Verification"))',
      highlightSelectors: ['[data-signin-slot="current_sign_in"]'],
      clipPadding: 6,
    }));

    generated.push(await captureLocator(page, {
      fileName: 'activity-live-signin-history.png',
      locator: 'article:has(h2:has-text("Recent Sign-In History"))',
      highlightSelectors: ['#activity-live-events'],
      clipPadding: 6,
    }));

    generated.push(await captureLocator(page, {
      fileName: 'activity-previous-signin.png',
      locator: 'article:has(h2:has-text("Previous Sign-In"))',
      highlightSelectors: ['[data-signin-slot="last_sign_in"]'],
      clipPadding: 6,
    }));

    await publishScreenshots(generated);

    const manifestPath = path.join(CAPTURE_DIR, 'capture-manifest.json');
    const publishedManifestPath = path.join(PUBLISH_DIR, 'capture-manifest.json');
    const manifestPayload = {
      generated_at: new Date().toISOString(),
      files: generated.map((filePath) => path.basename(filePath)),
    };

    await fs.writeFile(
      manifestPath,
      JSON.stringify(manifestPayload, null, 2),
      'utf8',
    );
    await fs.writeFile(
      publishedManifestPath,
      JSON.stringify(manifestPayload, null, 2),
      'utf8',
    );

    console.log(`Captured ${generated.length} screenshots.`);
    console.log(`Capture directory: ${CAPTURE_DIR}`);
    console.log(`Published directory: ${PUBLISH_DIR}`);
    console.log(`Manifest: ${manifestPath}`);
  } finally {
    await context.close();
    await browser.close();
  }
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
