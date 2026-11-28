import fs from 'node:fs/promises';
import path from 'node:path';
import { chromium } from 'playwright';

const BASE_URL = process.env.CAPTURE_BASE_URL ?? 'https://gyms.software';

const pickEnv = (keys) => {
  for (const key of keys) {
    const value = process.env[key];
    if (value && String(value).trim().length > 0) {
      return String(value).trim();
    }
  }

  return '';
};

const USERNAME = pickEnv([
  'CAPTURE_USERNAME',
  'GYM_SOFTWARE_USERNAME',
  'IRON_PARADISE_USERNAME',
]);

const PASSWORD = pickEnv([
  'CAPTURE_PASSWORD',
  'GYM_SOFTWARE_PASSWORD',
  'IRON_PARADISE_PASSWORD',
]);

const DOCS_ROOT = path.resolve(process.cwd(), 'docs/gym-owner-knowledge-base');
const IMAGE_ROOT = path.join(DOCS_ROOT, 'assets/images');
const MANIFEST_ROOT = path.join(DOCS_ROOT, 'assets/manifests');
const SCREENSHOT_MANIFEST_PATH = path.join(MANIFEST_ROOT, 'screenshot-manifest.json');
const DEEP_LINK_MANIFEST_PATH = path.join(MANIFEST_ROOT, 'deep-link-map.json');

const IMAGE_CATEGORIES = [
  'overview',
  'getting-started',
  'member-management',
  'terminal-guides',
  'authentication-access',
  'how-to',
];

const deepLinks = {
  dashboard: '/dashboard',
  'dashboard-activity': '/dashboard/activity',
  'members-index': '/members',
  'members-create': '/members/create',
  'members-show-pattern': '/members/{member-id}',
  'members-edit-pattern': '/members/{member-id}/edit',
  'classes-index': '/classes',
  'classes-trainers': '/classes/trainers',
  'classes-schedule': '/classes/schedule',
  'finance-plans': '/memberships',
  'reports-index': '/reports',
  'communication-help-centre': '/help-centre',
  'communication-owner-docs': '/help-centre/docs',
  'communication-feedback': '/feedback',
  'settings-index': '/settings',
  'settings-gym': '/settings/gym',
  'settings-billing': '/settings/billing',
  'settings-terminals': '/settings/kiosk/links',
  'settings-notifications': '/settings/notifications',
  'settings-staff': '/settings/staff',
  'settings-integrations': '/settings/integrations',
  'settings-pos-terminal': '/settings/kiosk/links#pos-terminal',
  'terminal-signin': '/settings/kiosk/links#signin-and-registration-terminal',
  'terminal-signout': '/settings/kiosk/links#signout-terminal',
  'terminal-registration': '/settings/kiosk/links#registration-terminal',
  'terminal-classes': '/settings/kiosk/links#classes-terminal',
  'terminal-pos': '/settings/kiosk/links#pos-terminal',
  'authentication-terminal-methods': '/settings/kiosk/links',
  'authentication-biometric-integration': '/settings/integrations',
  'billing-upgrade': '/settings/billing',
  'help-centre-docs': '/help-centre/docs',
};

const screenshotManifest = [];
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const toAbsolute = (urlPath) => (urlPath.startsWith('http') ? urlPath : new URL(urlPath, BASE_URL).toString());

async function ensureOutputDirs() {
  await fs.mkdir(DOCS_ROOT, { recursive: true });
  await fs.mkdir(MANIFEST_ROOT, { recursive: true });

  for (const category of IMAGE_CATEGORIES) {
    await fs.mkdir(path.join(IMAGE_ROOT, category), { recursive: true });
  }
}

async function writeDeepLinkManifest() {
  await fs.writeFile(
    DEEP_LINK_MANIFEST_PATH,
    JSON.stringify(deepLinks, null, 2),
    'utf8',
  );
}

async function writeScreenshotManifest() {
  const payload = {
    generated_at: new Date().toISOString(),
    base_url: BASE_URL,
    screenshot_count: screenshotManifest.length,
    screenshots: screenshotManifest,
  };

  await fs.writeFile(
    SCREENSHOT_MANIFEST_PATH,
    JSON.stringify(payload, null, 2),
    'utf8',
  );
}

async function clearDecorators(page) {
  await page.evaluate(() => {
    const styleReset = (node, keys) => {
      for (const key of keys) {
        node.style[key] = '';
      }
    };

    const highlightNodes = document.querySelectorAll('[data-doc-highlight="1"]');
    highlightNodes.forEach((node) => {
      node.removeAttribute('data-doc-highlight');
      styleReset(node, [
        'border',
        'outline',
        'boxShadow',
        'borderRadius',
        'padding',
        'transition',
      ]);
    });

    const redactionNodes = document.querySelectorAll('[data-doc-redaction="1"]');
    redactionNodes.forEach((node) => {
      node.removeAttribute('data-doc-redaction');
      styleReset(node, [
        'filter',
        'color',
        'textShadow',
        'background',
      ]);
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
        node.style.border = '2px solid #ff7a59';
        node.style.borderRadius = '8px';
        node.style.padding = '4px';
        node.style.boxShadow = '0 0 0 3px rgba(255, 122, 89, 0.2)';
        node.style.transition = 'all 120ms ease';
      });
    }
  }, selectors);
}

async function applyRedactions(page, selectors = []) {
  if (!Array.isArray(selectors) || selectors.length === 0) {
    return;
  }

  await page.evaluate((items) => {
    for (const selector of items) {
      const nodes = document.querySelectorAll(selector);
      nodes.forEach((node) => {
        node.setAttribute('data-doc-redaction', '1');
        node.style.filter = 'blur(6px)';
        node.style.color = 'transparent';
        node.style.textShadow = '0 0 8px rgba(15, 23, 42, 0.35)';
        node.style.background = 'rgba(241, 245, 249, 0.75)';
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

function registerScreenshot({
  id,
  category,
  fileName,
  deepLinkKey,
  description,
}) {
  screenshotManifest.push({
    id,
    category,
    path: `assets/images/${category}/${fileName}`,
    deep_link_key: deepLinkKey,
    deep_link: deepLinks[deepLinkKey] ?? null,
    description,
  });
}

async function captureLocator(page, {
  id,
  category,
  fileName,
  deepLinkKey,
  description,
  locator,
  highlightSelectors = [],
  redactionSelectors = [],
  clipPadding = 0,
}) {
  const target = typeof locator === 'string' ? page.locator(locator).first() : locator.first();

  await clearDecorators(page);
  await target.waitFor({ state: 'visible', timeout: 20000 });
  await target.scrollIntoViewIfNeeded();
  await sleep(250);

  await applyRedactions(page, redactionSelectors);
  await applyHighlights(page, highlightSelectors);
  await sleep(250);

  const outPath = path.join(IMAGE_ROOT, category, fileName);

  if (clipPadding > 0) {
    const box = await target.boundingBox();
    if (!box) {
      throw new Error(`Unable to compute clip bounds for ${fileName}`);
    }

    const x = Math.max(0, box.x - clipPadding);
    const y = Math.max(0, box.y - clipPadding);
    const width = box.width + (clipPadding * 2);
    const height = box.height + (clipPadding * 2);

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

  registerScreenshot({
    id,
    category,
    fileName,
    deepLinkKey,
    description,
  });

  await clearDecorators(page);
}

async function openTerminalCard(page, titleText) {
  const card = page.locator('details.kiosk-terminal-card').filter({ hasText: titleText }).first();
  await card.waitFor({ state: 'visible', timeout: 20000 });
  await card.evaluate((node) => {
    node.setAttribute('open', 'open');
  });
  await sleep(250);
  return card;
}

async function run() {
  if (!USERNAME || !PASSWORD) {
    throw new Error(
      'Missing credentials. Set CAPTURE_USERNAME/CAPTURE_PASSWORD (or GYM_SOFTWARE_* / IRON_PARADISE_* variants).',
    );
  }

  await ensureOutputDirs();
  await writeDeepLinkManifest();

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({
    viewport: { width: 1600, height: 1200 },
  });
  const page = await context.newPage();

  try {
    await goto(page, '/login', 'input[name="email"]');
    await page.locator('input[name="email"]').fill(USERNAME);
    await page.locator('input[name="password"]').fill(PASSWORD);
    await page.getByRole('button', { name: /sign in/i }).click();
    await page.waitForURL('**/dashboard', { timeout: 20000 });
    await page.waitForSelector('#sidebar', { timeout: 20000 });

    await captureLocator(page, {
      id: 'overview-sidebar-navigation',
      category: 'overview',
      fileName: 'sidebar-navigation.png',
      deepLinkKey: 'dashboard',
      description: 'Sidebar map with owner navigation sections highlighted.',
      locator: '#sidebar',
      highlightSelectors: [
        '#sidebar a[href$="/dashboard"]',
        '#sidebar a[href$="/dashboard/activity"]',
        '#sidebar a[href$="/members"]',
        '#sidebar a[href$="/classes"]',
        '#sidebar a[href$="/memberships"]',
        '#sidebar a[href$="/reports"]',
        '#sidebar a[href$="/help-centre"]',
        '#sidebar a[href$="/feedback"]',
        '#sidebar a[href$="/settings/kiosk/links"]',
        '#sidebar a[href$="/settings"]',
      ],
    });

    await captureLocator(page, {
      id: 'getting-started-dashboard-overview',
      category: 'getting-started',
      fileName: 'dashboard-overview.png',
      deepLinkKey: 'dashboard',
      description: 'Dashboard orientation with quick action links highlighted.',
      locator: '#modern-dashboard-root',
      highlightSelectors: [
        '#modern-dashboard-root a[href*="/members"]',
        '#modern-dashboard-root a[href*="/dashboard/activity"]',
        '#modern-dashboard-root a[href*="/settings/kiosk/links"]',
      ],
      clipPadding: 8,
    });

    await goto(page, deepLinks['settings-index'], 'main');
    await captureLocator(page, {
      id: 'getting-started-settings-setup-hub',
      category: 'getting-started',
      fileName: 'settings-setup-hub.png',
      deepLinkKey: 'settings-index',
      description: 'Settings setup hub cards for core owner configuration.',
      locator: 'main .grid',
      highlightSelectors: [
        'a[href$="/settings/gym"]',
        'a[href$="/settings/billing"]',
        'a[href$="/settings/kiosk/links"]',
        'a[href$="/settings/notifications"]',
        'a[href$="/settings/staff"]',
        'a[href$="/settings/integrations"]',
      ],
      clipPadding: 6,
    });

    await goto(page, deepLinks['members-index'], 'table');
    await captureLocator(page, {
      id: 'member-management-members-directory',
      category: 'member-management',
      fileName: 'members-directory.png',
      deepLinkKey: 'members-index',
      description: 'Members directory with controls highlighted and sensitive cells obfuscated.',
      locator: 'main .space-y-6',
      highlightSelectors: [
        'a[href$="/members/create"]',
        'input[name="search"]',
        'select[name="status"]',
      ],
      redactionSelectors: [
        'tbody td:nth-child(2)',
        'tbody td:nth-child(3)',
        'tbody td:nth-child(4)',
      ],
      clipPadding: 8,
    });

    const firstMemberHref = await page.locator('tbody a[href*="/members/"]').first().getAttribute('href');
    if (!firstMemberHref) {
      throw new Error('No member row found to continue member and how-to captures.');
    }

    const firstMemberPath = new URL(firstMemberHref, BASE_URL).pathname;

    await goto(page, deepLinks['members-create'], '#membership_plan_id');
    await captureLocator(page, {
      id: 'member-management-member-create-plan-selector',
      category: 'member-management',
      fileName: 'member-create-plan-selector.png',
      deepLinkKey: 'members-create',
      description: 'Membership plan selector in create member workflow.',
      locator: 'div.bg-white:has(#membership_plan_id)',
      highlightSelectors: ['#membership_plan_id'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'howto-access-plan-step-1-member-create-plan',
      category: 'how-to',
      fileName: 'access-plan-step-1-member-create-plan.png',
      deepLinkKey: 'members-create',
      description: 'How-to step 1: choose plan during member creation.',
      locator: 'div.bg-white:has(#membership_plan_id)',
      highlightSelectors: ['#membership_plan_id'],
      clipPadding: 6,
    });

    await goto(page, firstMemberPath, 'h1');
    await captureLocator(page, {
      id: 'member-management-member-profile-qr-card',
      category: 'member-management',
      fileName: 'member-profile-qr-card.png',
      deepLinkKey: 'members-show-pattern',
      description: 'Member profile Sign-in QR code block.',
      locator: 'div.bg-white:has(h2:has-text("Sign-in QR Code"))',
      highlightSelectors: [
        '#member-sign-in-qr-payload',
        'form[action*="regenerate-qr"] button',
      ],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'member-management-member-profile-quick-actions',
      category: 'member-management',
      fileName: 'member-profile-quick-actions.png',
      deepLinkKey: 'members-show-pattern',
      description: 'Member quick actions including credential email.',
      locator: 'div.bg-white:has(h2:has-text("Quick Actions"))',
      highlightSelectors: ['form[action*="send-credentials-email"] button'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'howto-qr-step-2-member-qr-card',
      category: 'how-to',
      fileName: 'qr-step-2-member-qr-card.png',
      deepLinkKey: 'members-show-pattern',
      description: 'How-to QR step 2: member QR card.',
      locator: 'div.bg-white:has(h2:has-text("Sign-in QR Code"))',
      highlightSelectors: [
        '#member-sign-in-qr-payload',
        'form[action*="regenerate-qr"] button',
      ],
      clipPadding: 6,
    });

    await goto(page, `${firstMemberPath}/edit`, '#first_name');
    await captureLocator(page, {
      id: 'member-management-member-edit-membership-card',
      category: 'member-management',
      fileName: 'member-edit-membership-card.png',
      deepLinkKey: 'members-edit-pattern',
      description: 'Member edit membership section for plan assignment.',
      locator: 'div.bg-white:has(h2:has-text("Membership"))',
      highlightSelectors: ['#membership_plan_id'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'member-management-member-edit-fingerprint-card',
      category: 'member-management',
      fileName: 'member-edit-fingerprint-card.png',
      deepLinkKey: 'members-edit-pattern',
      description: 'Member fingerprint enrollment section.',
      locator: 'div.bg-white:has(h2:has-text("Fingerprint"))',
      highlightSelectors: ['#member-fingerprint-scan-btn', '#member-fingerprint-clear-btn'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'member-management-member-edit-pin-management',
      category: 'member-management',
      fileName: 'member-edit-pin-management.png',
      deepLinkKey: 'members-edit-pattern',
      description: 'PIN generation and reset controls.',
      locator: 'div.bg-white:has(h2:has-text("Access Credentials"))',
      highlightSelectors: ['#generate-pin-btn'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'howto-access-plan-step-2-member-edit-plan',
      category: 'how-to',
      fileName: 'access-plan-step-2-member-edit-plan.png',
      deepLinkKey: 'members-edit-pattern',
      description: 'How-to access plan step 2: update member plan.',
      locator: 'div.bg-white:has(h2:has-text("Membership"))',
      highlightSelectors: ['#membership_plan_id'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'howto-fingerprint-step-4-member-enrollment',
      category: 'how-to',
      fileName: 'fingerprint-step-4-member-enrollment.png',
      deepLinkKey: 'members-edit-pattern',
      description: 'How-to fingerprint step 4: enroll member fingerprint.',
      locator: 'div.bg-white:has(h2:has-text("Fingerprint"))',
      highlightSelectors: ['#member-fingerprint-scan-btn', '#member-fingerprint-clear-btn'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'howto-troubleshoot-step-3-member-pin-reset',
      category: 'how-to',
      fileName: 'troubleshoot-step-3-member-pin-reset.png',
      deepLinkKey: 'members-edit-pattern',
      description: 'How-to troubleshooting step 3: regenerate member PIN.',
      locator: 'div.bg-white:has(h2:has-text("Access Credentials"))',
      highlightSelectors: ['#generate-pin-btn'],
      clipPadding: 6,
    });

    await goto(page, deepLinks['settings-terminals'], 'details.kiosk-terminal-card');

    const signInCard = await openTerminalCard(page, 'Sign-in & Registration Terminal');
    await captureLocator(page, {
      id: 'terminal-guides-signin-summary',
      category: 'terminal-guides',
      fileName: 'terminal-signin-summary.png',
      deepLinkKey: 'terminal-signin',
      description: 'Sign-in & registration terminal license card.',
      locator: signInCard.locator('summary'),
      highlightSelectors: ['details.kiosk-terminal-card summary button[type="submit"]'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'terminal-guides-signin-auth-options',
      category: 'terminal-guides',
      fileName: 'terminal-signin-auth-options.png',
      deepLinkKey: 'authentication-terminal-methods',
      description: 'Authentication options for Sign-in terminal.',
      locator: signInCard.locator('form.kiosk-settings-form').first(),
      highlightSelectors: [
        'input[name="check_in_methods[]"]',
        'input[name="registration_require_email_otp"]',
      ],
      clipPadding: 8,
    });

    await captureLocator(page, {
      id: 'howto-qr-step-3-terminal-auth-options',
      category: 'how-to',
      fileName: 'qr-step-3-terminal-auth-options.png',
      deepLinkKey: 'authentication-terminal-methods',
      description: 'How-to QR step 3: terminal authentication options.',
      locator: signInCard.locator('form.kiosk-settings-form').first(),
      highlightSelectors: ['input[name="check_in_methods[]"]'],
      clipPadding: 8,
    });

    await captureLocator(page, {
      id: 'howto-fingerprint-step-3-terminal-auth-options',
      category: 'how-to',
      fileName: 'fingerprint-step-3-terminal-auth-options.png',
      deepLinkKey: 'authentication-terminal-methods',
      description: 'How-to fingerprint step 3: enable fingerprint method.',
      locator: signInCard.locator('form.kiosk-settings-form').first(),
      highlightSelectors: ['input[name="check_in_methods[]"]'],
      clipPadding: 8,
    });

    const signOutCard = await openTerminalCard(page, 'Sign-out Terminal');
    await captureLocator(page, {
      id: 'terminal-guides-signout-summary',
      category: 'terminal-guides',
      fileName: 'terminal-signout-summary.png',
      deepLinkKey: 'terminal-signout',
      description: 'Sign-out terminal setup card.',
      locator: signOutCard.locator('summary'),
      highlightSelectors: ['details.kiosk-terminal-card summary .kiosk-issue-btn'],
      clipPadding: 6,
    });

    const registrationCard = await openTerminalCard(page, 'Registration Terminal');
    await captureLocator(page, {
      id: 'terminal-guides-registration-summary',
      category: 'terminal-guides',
      fileName: 'terminal-registration-summary.png',
      deepLinkKey: 'terminal-registration',
      description: 'Registration terminal setup card.',
      locator: registrationCard.locator('summary'),
      highlightSelectors: ['details.kiosk-terminal-card summary .kiosk-issue-btn'],
      clipPadding: 6,
    });

    const classesCard = await openTerminalCard(page, 'Classes Terminal');
    await captureLocator(page, {
      id: 'terminal-guides-classes-summary',
      category: 'terminal-guides',
      fileName: 'terminal-classes-summary.png',
      deepLinkKey: 'terminal-classes',
      description: 'Classes terminal setup card.',
      locator: classesCard.locator('summary'),
      highlightSelectors: ['details.kiosk-terminal-card summary .kiosk-license-card'],
      clipPadding: 6,
    });

    const posCard = await openTerminalCard(page, 'POS Terminal');
    await captureLocator(page, {
      id: 'terminal-guides-pos-summary',
      category: 'terminal-guides',
      fileName: 'terminal-pos-summary.png',
      deepLinkKey: 'terminal-pos',
      description: 'POS terminal setup card.',
      locator: posCard.locator('summary'),
      highlightSelectors: ['details.kiosk-terminal-card summary .kiosk-license-card'],
      clipPadding: 6,
    });

    await goto(page, deepLinks['members-index'], 'table');
    await captureLocator(page, {
      id: 'howto-qr-step-1-members-directory',
      category: 'how-to',
      fileName: 'qr-step-1-members-directory.png',
      deepLinkKey: 'members-index',
      description: 'How-to QR step 1: member directory entry point.',
      locator: 'main .space-y-6',
      highlightSelectors: ['tbody a[href*="/members/"]'],
      redactionSelectors: [
        'tbody td:nth-child(2)',
        'tbody td:nth-child(3)',
        'tbody td:nth-child(4)',
      ],
      clipPadding: 8,
    });

    await captureLocator(page, {
      id: 'howto-access-plan-step-3-members-directory-plan-column',
      category: 'how-to',
      fileName: 'access-plan-step-3-members-directory-plan-column.png',
      deepLinkKey: 'members-index',
      description: 'How-to access plan step 3: verify assigned plan column.',
      locator: 'main .space-y-6',
      highlightSelectors: ['table thead th', 'tbody td:nth-child(4)'],
      redactionSelectors: [
        'tbody td:nth-child(2)',
        'tbody td:nth-child(3)',
      ],
      clipPadding: 8,
    });

    await goto(page, deepLinks['settings-integrations'], 'form[action*="integrations/biometric"]');
    await captureLocator(page, {
      id: 'authentication-access-biometric-integration',
      category: 'authentication-access',
      fileName: 'integrations-biometric-engine.png',
      deepLinkKey: 'authentication-biometric-integration',
      description: 'Biometric engine integration form.',
      locator: 'div.bg-white:has(h3:has-text("Fingerprint / Biometric Engine"))',
      highlightSelectors: [
        'input[name="biometric_url"]',
        'input[name="biometric_api_key"]',
        'form[action*="integrations/biometric"] button[type="submit"]',
      ],
      redactionSelectors: ['input[name="biometric_api_key"]'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'howto-fingerprint-step-2-biometric-integration',
      category: 'how-to',
      fileName: 'fingerprint-step-2-biometric-integration.png',
      deepLinkKey: 'authentication-biometric-integration',
      description: 'How-to fingerprint step 2: biometric integration settings.',
      locator: 'div.bg-white:has(h3:has-text("Fingerprint / Biometric Engine"))',
      highlightSelectors: [
        'input[name="biometric_url"]',
        'input[name="biometric_api_key"]',
      ],
      redactionSelectors: ['input[name="biometric_api_key"]'],
      clipPadding: 6,
    });

    await goto(page, deepLinks['settings-billing'], 'h1');
    await captureLocator(page, {
      id: 'authentication-access-billing-plan-comparison',
      category: 'authentication-access',
      fileName: 'billing-plan-comparison.png',
      deepLinkKey: 'billing-upgrade',
      description: 'Billing plan comparison for biometric feature availability.',
      locator: 'main div:has(h3:has-text("Plan comparison"))',
      highlightSelectors: ['table'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'authentication-access-billing-upgrade-paths',
      category: 'authentication-access',
      fileName: 'billing-upgrade-paths.png',
      deepLinkKey: 'billing-upgrade',
      description: 'Billing upgrade path options.',
      locator: 'main div:has(h3:has-text("Upgrade paths"))',
      highlightSelectors: ['button'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'howto-fingerprint-step-1-billing-plan-comparison',
      category: 'how-to',
      fileName: 'fingerprint-step-1-billing-plan-comparison.png',
      deepLinkKey: 'billing-upgrade',
      description: 'How-to fingerprint step 1: verify subscription feature support.',
      locator: 'main div:has(h3:has-text("Plan comparison"))',
      highlightSelectors: ['table'],
      clipPadding: 6,
    });

    await goto(page, deepLinks['dashboard-activity'], '#activity-station-root');
    await captureLocator(page, {
      id: 'authentication-access-activity-current-signin',
      category: 'authentication-access',
      fileName: 'activity-current-signin.png',
      deepLinkKey: 'dashboard-activity',
      description: 'Current Sign-In Verification panel.',
      locator: 'article:has(h2:has-text("Current Sign-In Verification"))',
      highlightSelectors: ['[data-signin-slot="current_sign_in"]'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'authentication-access-activity-live-signin-history',
      category: 'authentication-access',
      fileName: 'activity-live-signin-history.png',
      deepLinkKey: 'dashboard-activity',
      description: 'Live sign-in history panel for troubleshooting.',
      locator: 'article:has(h2:has-text("Recent Sign-In History"))',
      highlightSelectors: ['#activity-live-events'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'authentication-access-activity-previous-signin',
      category: 'authentication-access',
      fileName: 'activity-previous-signin.png',
      deepLinkKey: 'dashboard-activity',
      description: 'Previous Sign-In panel for desk verification.',
      locator: 'article:has(h2:has-text("Previous Sign-In"))',
      highlightSelectors: ['[data-signin-slot="last_sign_in"]'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'howto-troubleshoot-step-1-current-signin',
      category: 'how-to',
      fileName: 'troubleshoot-step-1-current-signin.png',
      deepLinkKey: 'dashboard-activity',
      description: 'How-to troubleshooting step 1: current sign-in verification.',
      locator: 'article:has(h2:has-text("Current Sign-In Verification"))',
      highlightSelectors: ['[data-signin-slot="current_sign_in"]'],
      clipPadding: 6,
    });

    await captureLocator(page, {
      id: 'howto-troubleshoot-step-2-live-history',
      category: 'how-to',
      fileName: 'troubleshoot-step-2-live-history.png',
      deepLinkKey: 'dashboard-activity',
      description: 'How-to troubleshooting step 2: review sign-in history.',
      locator: 'article:has(h2:has-text("Recent Sign-In History"))',
      highlightSelectors: ['#activity-live-events'],
      clipPadding: 6,
    });

    await writeScreenshotManifest();

    console.log(`Captured ${screenshotManifest.length} screenshots.`);
    console.log(`Deep link manifest: ${DEEP_LINK_MANIFEST_PATH}`);
    console.log(`Screenshot manifest: ${SCREENSHOT_MANIFEST_PATH}`);
  } finally {
    await context.close();
    await browser.close();
  }
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
