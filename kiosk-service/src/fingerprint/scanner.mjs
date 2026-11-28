import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';

import { APP_ROOT, envFlag, envFloat, envString } from '../env.mjs';

const require = createRequire(import.meta.url);

export const DEFAULT_ADDON_PATH = path.join(APP_ROOT, 'build', 'Release', 'dpudd-addon.node');
export const DEFAULT_SDK_PATH = 'C:\\Program Files\\DigitalPersona\\Bin';
const DEFAULT_MIN_QUALITY = 40;
const DEFAULT_CAPTURE_TIMEOUT_MS = 15000;

// In simulation mode templates must be stable enough across captures to match each other.
const SIMULATION_TEMPLATE_LENGTH = 256;

/**
 * Wraps the DigitalPersona native addon (build/Release/dpudd-addon.node).
 *
 * Without the addon the scanner reports itself as not ready, unless
 * FINGERPRINT_SERVICE_SIMULATION=true, which fakes captures for development.
 */
export function createScanner({
  env = process.env,
  logger = console,
  addonPath = DEFAULT_ADDON_PATH,
  loadAddon = (file) => require(file),
} = {}) {
  const simulation = envFlag('FINGERPRINT_SERVICE_SIMULATION', false, env);
  const sdkPath = envString('DPUDD_PATH', DEFAULT_SDK_PATH, env);
  const minQuality = envFloat('FINGERPRINT_MIN_QUALITY', DEFAULT_MIN_QUALITY, env);
  const simulationBaseTemplate = simulation ? randomTemplate() : null;

  let addon = null;
  let ready = false;
  let reason = null;
  let capturesInFlight = 0;

  /** Load the addon and query devices. Pass force=true to re-check after a hot-plug. */
  function initialize(force = false) {
    if (!force && addon && ready) {
      return;
    }

    // The addon's initialize runs on the main thread and waits for the same lock a capture
    // holds while it waits for a finger. Calling it now would freeze the whole service,
    // turnstile unlocks and identify included, until that finger arrives or the capture
    // times out. A capture in progress already shows the reader is there, so keep the
    // status we have.
    if (capturesInFlight > 0) {
      return;
    }

    try {
      logger.log(`Looking for Digital Persona SDK at: ${sdkPath}`);

      if (!fs.existsSync(sdkPath)) {
        logger.warn('⚠️  Digital Persona SDK not found.');
        logger.warn('   Install SDK and set DPUDD_PATH environment variable.');
        ready = false;
        addon = null;
        reason = `Digital Persona SDK not found at ${sdkPath}. Install the SDK and/or set DPUDD_PATH.`;
        return;
      }

      try {
        addon = loadAddon(addonPath);

        const init = addon.initialize();
        const devices = Array.isArray(init?.devices) ? init.devices : [];
        const wbfDevices = devices.filter((device) => typeof device?.product === 'string' && device.product.includes('(WBF)'));
        if (wbfDevices.length > 0) {
          logger.warn('⚠️  Fingerprint reader detected, but it is using a WBF (Windows Biometric Framework) driver.');
          logger.warn('   DPFPDD capture commonly fails in WBF mode (Windows Hello driver stack).');
          logger.warn('   Fix: uninstall the WBF driver and install the legacy *non-WBF* DigitalPersona driver (see README), then reboot.');
          ready = false;
          addon = null;
          reason = 'Reader detected but using WBF (Windows Hello) driver; install legacy non-WBF DigitalPersona driver and reboot.';
          return;
        }

        ready = devices.length > 0;
        reason = ready ? null : 'No URU 4500 devices detected by dpudd-addon.';
        logger.log(`✓ dpudd-addon loaded. devices=${devices.length}`);
        return;
      } catch (error) {
        addon = null;
        logger.warn('⚠️  Hardware SDK wrapper not loaded (dpudd-addon missing or build failed).');
        logger.warn('   Scanner will be reported as NOT ready unless FINGERPRINT_SERVICE_SIMULATION=true.');
        logger.warn('   Details:', messageOf(error));
        reason = `dpudd-addon not loaded (missing or build failed). Details: ${messageOf(error)}`;
      }

      ready = simulation;
      if (ready) {
        reason = 'Simulation mode enabled (FINGERPRINT_SERVICE_SIMULATION=true).';
      }
    } catch (error) {
      logger.error('✗ Scanner initialization failed:', messageOf(error));
      ready = false;
      addon = null;
      reason = `Scanner initialization failed: ${messageOf(error)}`;
    }
  }

  /** Capture one finger. Resolves `{ success, template, quality, timestamp, mode }`. */
  function capture(timeoutMs = DEFAULT_CAPTURE_TIMEOUT_MS) {
    return new Promise((resolve, reject) => {
      if (!addon) {
        if (!simulation) {
          reject(new Error('Fingerprint scanner is not ready'));
          return;
        }

        logger.log('📷 Capturing fingerprint (simulation mode)');

        setTimeout(() => {
          const template = (simulationBaseTemplate || randomTemplate()).map((value) => {
            const variation = Math.floor(Math.random() * 11) - 5;
            return Math.max(0, Math.min(255, value + variation));
          });

          resolve({
            success: true,
            template: template.join(','),
            quality: 85,
            timestamp: Date.now(),
            mode: 'simulation',
          });
        }, 1500);
        return;
      }

      logger.log('📷 Capturing fingerprint from URU 4500...');

      capturesInFlight += 1;
      let pending;
      try {
        pending = Promise.resolve(addon.captureFmd(timeoutMs));
      } catch (error) {
        pending = Promise.reject(error);
      }

      pending
        .finally(() => {
          capturesInFlight -= 1;
        })
        .then((data) => {
          const fmd = data?.fmd;
          if (!fmd) {
            reject(new Error('Capture returned no FMD'));
            return;
          }

          const quality = data?.quality ?? 0;
          if (quality < minQuality) {
            reject(new Error(`Scan quality too low (${quality}/100) - please clean the sensor and try again.`));
            return;
          }

          resolve({
            success: true,
            template: Buffer.from(fmd).toString('base64'),
            quality,
            score: data?.score ?? null,
            timestamp: Date.now(),
            mode: 'hardware',
          });
        })
        .catch((error) => {
          reject(new Error(messageOf(error)));
        });
    });
  }

  /** SDK feature comparison, or null when the addon is not loaded. */
  function verifyFmd(enrolledBuffer, probeBuffer) {
    if (typeof addon?.verifyFmd !== 'function') {
      return null;
    }

    return addon.verifyFmd(enrolledBuffer, probeBuffer);
  }

  return {
    initialize,
    capture,
    verifyFmd,
    simulation,
    get hardware() {
      return addon !== null;
    },
    get ready() {
      return addon !== null || ready;
    },
    get mode() {
      if (addon) {
        return 'hardware';
      }

      return ready ? 'simulation' : 'unavailable';
    },
    get reason() {
      return reason;
    },
    get version() {
      return addon?.version ?? null;
    },
  };
}

function randomTemplate() {
  return Array.from({ length: SIMULATION_TEMPLATE_LENGTH }, () => Math.floor(Math.random() * 256));
}

function messageOf(error) {
  return error instanceof Error ? error.message : String(error?.message ?? error);
}
