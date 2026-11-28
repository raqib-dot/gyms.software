import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import WebSocket from 'ws';

import { createScanner } from '../src/fingerprint/scanner.mjs';
import {
  createOriginGate,
  parseAllowedOrigins,
  readerTicketProblem,
  startCaptureBridge,
} from '../src/fingerprint/websocket.mjs';

const silent = { log() {}, info() {}, warn() {}, error() {}, debug() {} };

const ENGINE_KEY = 'pc-engine-key-7f3a9c';

/** A ticket as Laravel's FingerprintReaderUrl makes one. */
function ticketFor(host, expiresAt, key = ENGINE_KEY) {
  const signature = crypto.createHmac('sha256', key).update(`fingerprint-reader.v1|${host}|${expiresAt}`).digest('base64url');

  return `v1.${expiresAt}.${signature}`;
}

/** Open a socket as a page from `origin` would. Resolves with the first message, or the refusal. */
function connectFrom(port, origin, ticket = null) {
  return new Promise((resolve) => {
    const url = ticket === null ? `ws://127.0.0.1:${port}` : `ws://127.0.0.1:${port}/?ticket=${encodeURIComponent(ticket)}`;
    const ws = new WebSocket(url, origin ? { origin } : {});
    ws.once('message', (raw) => {
      ws.close();
      resolve({ accepted: true, message: JSON.parse(raw) });
    });
    ws.once('unexpected-response', (request, response) => {
      resolve({ accepted: false, status: response.statusCode });
    });
    ws.once('error', () => {});
  });
}

function fakeScanner({ ready = true, onCapture = () => {} } = {}) {
  return {
    initialize() {},
    capture: async () => {
      onCapture();
      return { success: true, template: '1,2,3', quality: 85, mode: 'simulation' };
    },
    ready,
    mode: ready ? 'simulation' : 'unavailable',
    reason: ready ? null : 'No scanner found',
  };
}

async function captureMessages(scanner, until) {
  const bridge = await startCaptureBridge({ host: '127.0.0.1', port: 0, scanner, logger: silent });
  const ws = new WebSocket(`ws://127.0.0.1:${bridge.wss.address().port}`);
  const messages = [];

  try {
    await new Promise((resolve, reject) => {
      ws.on('error', reject);
      ws.on('message', (raw) => {
        const message = JSON.parse(raw);
        messages.push(message);
        if (message.type === 'connected') {
          ws.send(JSON.stringify({ type: 'capture' }));
        }
        if (message.type === until) {
          resolve();
        }
      });
    });
  } finally {
    ws.close();
    await bridge.close();
  }

  return messages;
}

test('capture sends scanner_ready before it waits for a finger', async () => {
  const order = [];
  const scanner = fakeScanner({ onCapture: () => order.push('capture') });

  const messages = await captureMessages(scanner, 'capture_result');
  const ready = messages.find((message) => message.type === 'scanner_ready');

  assert.deepEqual(messages.map((message) => message.type), ['connected', 'scanner_ready', 'capture_result']);
  assert.equal(ready.ready, true);
  assert.equal(ready.scannerReady, true);
  assert.equal(ready.mode, 'simulation');
  assert.deepEqual(order, ['capture']);
});

test('capture on a scanner that is not ready reports it and does not capture', async () => {
  let captured = false;
  const scanner = fakeScanner({ ready: false, onCapture: () => { captured = true; } });

  const messages = await captureMessages(scanner, 'capture_error');

  assert.deepEqual(messages.map((message) => message.type), ['connected', 'scanner_ready', 'capture_error']);
  assert.equal(messages[1].ready, false);
  assert.equal(messages[2].error, 'No scanner found');
  assert.equal(captured, false);
});

test('a web page on a site that is not allowed cannot use the reader', async () => {
  const originGate = createOriginGate({ allowedOrigins: parseAllowedOrigins('https://flexfitness.gym.example, https://*.gym.example'), logger: silent });
  const bridge = await startCaptureBridge({ host: '127.0.0.1', port: 0, scanner: fakeScanner(), logger: silent, originGate });
  const port = bridge.wss.address().port;

  try {
    const stranger = await connectFrom(port, 'https://ads.example.net');
    assert.deepEqual(stranger, { accepted: false, status: 403 });

    const sandboxed = await connectFrom(port, 'null');
    assert.equal(sandboxed.accepted, false);

    const gym = await connectFrom(port, 'https://flexfitness.gym.example');
    assert.equal(gym.accepted, true);
    assert.equal(gym.message.type, 'connected');

    const otherSubdomain = await connectFrom(port, 'https://ironparadise.gym.example');
    assert.equal(otherSubdomain.accepted, true);

    // The tray and other programs on the PC send no Origin; a browser always does.
    assert.equal((await connectFrom(port, null)).accepted, true);

    // Development hosts on this PC.
    assert.equal((await connectFrom(port, 'http://ironparadise.localhost:8010')).accepted, true);
  } finally {
    await bridge.close();
  }
});

test('with no list set, the first site to connect is the only one answered, even after a restart', async () => {
  const pinFile = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'fp-origin-')), 'fingerprint-origin.json');

  const first = await startCaptureBridge({
    host: '127.0.0.1',
    port: 0,
    scanner: fakeScanner(),
    logger: silent,
    originGate: createOriginGate({ pinFile, logger: silent }),
  });
  try {
    const port = first.wss.address().port;
    assert.equal((await connectFrom(port, 'https://flexfitness.gym.example')).accepted, true);
    assert.deepEqual(await connectFrom(port, 'https://evil.example.net'), { accepted: false, status: 403 });
    assert.equal((await connectFrom(port, 'https://flexfitness.gym.example')).accepted, true);
  } finally {
    await first.close();
  }

  const restarted = await startCaptureBridge({
    host: '127.0.0.1',
    port: 0,
    scanner: fakeScanner(),
    logger: silent,
    originGate: createOriginGate({ pinFile, logger: silent }),
  });
  try {
    const port = restarted.wss.address().port;
    assert.deepEqual(await connectFrom(port, 'https://evil.example.net'), { accepted: false, status: 403 });
    assert.equal((await connectFrom(port, 'https://flexfitness.gym.example')).accepted, true);
  } finally {
    await restarted.close();
  }

  // Setting the list replaces the remembered site.
  const listed = createOriginGate({ allowedOrigins: ['https://flexfitnessgym.example'], pinFile, logger: silent });
  assert.equal(listed.allows('https://flexfitnessgym.example'), true);
  assert.equal(listed.allows('https://flexfitness.gym.example'), false);
});

test('a gym that moves to a new web address keeps its reader through the ticket its pages bring', async () => {
  // Flex Fitness, 2026-09-21: a custom domain was set and every page moved to it. The
  // reader had remembered the old address, so fingerprint sign-in stopped at the door.
  const pinFile = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'fp-origin-')), 'fingerprint-origin.json');
  let clock = Date.parse('2026-09-21T06:00:00Z');
  const gate = () => createOriginGate({ pinFile, ticketKey: ENGINE_KEY, logger: silent, now: () => clock });
  const inAWeek = Math.floor(clock / 1000) + 7 * 24 * 60 * 60;

  const before = await startCaptureBridge({ host: '127.0.0.1', port: 0, scanner: fakeScanner(), logger: silent, originGate: gate() });
  try {
    const port = before.wss.address().port;
    // An older Laravel sent no ticket: the first site is remembered as before.
    assert.equal((await connectFrom(port, 'https://flexfitness.gym.example')).accepted, true);

    // The gym's pages now come from its own domain. Without a ticket that is a stranger...
    assert.deepEqual(await connectFrom(port, 'https://flexfitnessgym.example'), { accepted: false, status: 403 });

    // ...but the ticket Laravel puts on the reader address lets it straight in.
    const ticket = ticketFor('flexfitnessgym.example', inAWeek);
    const moved = await connectFrom(port, 'https://flexfitnessgym.example', ticket);
    assert.equal(moved.accepted, true);
    assert.equal(moved.message.type, 'connected');

    // The ticket is no use to any other site, and one signed with another key is refused.
    assert.deepEqual(await connectFrom(port, 'https://evil.example.net', ticket), { accepted: false, status: 403 });
    assert.deepEqual(
      await connectFrom(port, 'https://flexfitnessgym.example', ticketFor('flexfitnessgym.example', inAWeek, 'another-key')),
      { accepted: false, status: 403 },
    );
  } finally {
    await before.close();
  }

  // Two weeks on, after a restart, a kiosk page left on one screen still has the old
  // ticket. The address was shown to be the gym's, so it keeps working.
  clock += 14 * 24 * 60 * 60 * 1000;
  const later = await startCaptureBridge({ host: '127.0.0.1', port: 0, scanner: fakeScanner(), logger: silent, originGate: gate() });
  try {
    const port = later.wss.address().port;
    assert.equal((await connectFrom(port, 'https://flexfitnessgym.example', ticketFor('flexfitnessgym.example', inAWeek))).accepted, true);
    // An out-of-date ticket does not introduce an address the PC has not seen a good ticket from.
    assert.deepEqual(
      await connectFrom(port, 'https://other.gym.example', ticketFor('other.gym.example', inAWeek)),
      { accepted: false, status: 403 },
    );
  } finally {
    await later.close();
  }

  const saved = JSON.parse(fs.readFileSync(pinFile, 'utf8'));
  assert.equal(saved.origin, 'https://flexfitness.gym.example');
  assert.deepEqual(Object.keys(saved.ticket_origins), ['https://flexfitnessgym.example']);
});

test('a ticket gets past an allow-list that still names the old address', () => {
  const clock = Date.parse('2026-09-27T12:00:00Z');
  const listed = createOriginGate({
    allowedOrigins: ['https://flexfitness.gym.example'],
    ticketKey: ENGINE_KEY,
    logger: silent,
    now: () => clock,
  });
  const ticket = ticketFor('flexfitnessgym.example', Math.floor(clock / 1000) + 3600);

  assert.equal(listed.allows('https://flexfitnessgym.example'), false);
  assert.equal(listed.allows('https://flexfitnessgym.example', { ticket }), true);
  assert.equal(listed.allows('https://flexfitness.gym.example'), true);
});

test('once a ticket has shown which site is the gym\'s, no other site is taken on trust', () => {
  const clock = Date.parse('2026-09-27T12:00:00Z');
  const gate = createOriginGate({ ticketKey: ENGINE_KEY, logger: silent, now: () => clock });

  assert.equal(gate.allows('https://flexfitnessgym.example', { ticket: ticketFor('flexfitnessgym.example', Math.floor(clock / 1000) + 3600) }), true);
  assert.equal(gate.allows('https://ads.example.net'), false);
  assert.equal(gate.pinned, null);
});

test('tickets signed with the example key are not trusted', () => {
  const clock = Date.parse('2026-09-27T12:00:00Z');
  const expiresAt = Math.floor(clock / 1000) + 3600;

  for (const key of ['', 'change-me', 'CHANGE-ME', 'changeme']) {
    assert.equal(
      readerTicketProblem(ticketFor('flexfitnessgym.example', expiresAt, key || 'x'), { key, origin: 'https://flexfitnessgym.example', nowMs: clock }),
      'no_key',
    );
  }
});

test('the reader accepts the ticket Laravel makes for the same key, host and expiry', () => {
  // The same values as FingerprintReaderUrlTest in the Laravel tests.
  const ticket = 'v1.1790000000.l5xkQcZPIkFA_MZa6gZHoEpTK0pQN1bSlgwAjcer5n8';
  const options = { key: ENGINE_KEY, nowMs: 1_789_990_000_000 };

  assert.equal(readerTicketProblem(ticket, { ...options, origin: 'https://flexfitnessgym.example' }), null);
  assert.equal(readerTicketProblem(ticket, { ...options, origin: 'http://FlexFitnessGym.example:8080' }), null);
  assert.equal(readerTicketProblem(ticket, { ...options, origin: 'https://flexfitness.gym.example' }), 'bad_signature');
  assert.equal(readerTicketProblem(ticket, { ...options, origin: 'https://flexfitnessgym.example', nowMs: 1_790_000_001_000 }), 'expired');
  assert.equal(readerTicketProblem('v1.1790000000.short', { ...options, origin: 'https://flexfitnessgym.example' }), 'unreadable');
  assert.equal(readerTicketProblem(null, { ...options, origin: 'https://flexfitnessgym.example' }), 'missing');
});

test('a program elsewhere on the network cannot skip the check by sending no Origin', async () => {
  const gate = createOriginGate({ logger: silent });

  // Anything on the gym network, guest Wi-Fi included, when the reader listens on 0.0.0.0.
  assert.equal(gate.allows(undefined, { remoteAddress: '192.168.1.50' }), false);
  assert.equal(gate.allows('', { remoteAddress: '::ffff:192.168.1.50' }), false);
  assert.equal(gate.allows(undefined), false);

  assert.equal(gate.allows(undefined, { remoteAddress: '192.168.1.50', localAddress: '192.168.1.10' }), false);

  // The tray and KS-Auto's checks run on this PC, over loopback or to the PC's own LAN address.
  for (const address of ['127.0.0.1', '::1', '::ffff:127.0.0.1']) {
    assert.equal(gate.allows(undefined, { remoteAddress: address }), true, address);
  }
  assert.equal(gate.allows(undefined, { remoteAddress: '192.168.1.10', localAddress: '192.168.1.10' }), true);

  // The bridge hands the gate the caller's address and the ticket from the path.
  const seen = [];
  const bridge = await startCaptureBridge({
    host: '127.0.0.1',
    port: 0,
    scanner: fakeScanner(),
    logger: silent,
    originGate: {
      allows(origin, context) {
        seen.push({ origin, ...context });
        return false;
      },
    },
  });
  try {
    const port = bridge.wss.address().port;
    assert.deepEqual(await connectFrom(port, null, 'v1.1.abc'), { accepted: false, status: 403 });
  } finally {
    await bridge.close();
  }
  assert.equal(seen.length, 1);
  assert.equal(seen[0].origin, undefined);
  assert.match(seen[0].remoteAddress, /^(127\.0\.0\.1|::ffff:127\.0\.0\.1)$/);
  assert.equal(seen[0].localAddress, seen[0].remoteAddress);
  assert.equal(seen[0].ticket, 'v1.1.abc');
});

test('check_scanner while a capture waits for a finger does not touch the reader', async () => {
  // The addon's initialize blocks the main thread until a capture in progress lets go of
  // the reader, which froze turnstile unlocks and identify for up to the capture timeout.
  let initializeCalls = 0;
  let finishCapture;
  const addon = {
    initialize() {
      initializeCalls += 1;
      return { devices: [{ product: 'U.are.U 4500' }] };
    },
    captureFmd() {
      return new Promise((resolve) => {
        finishCapture = () => resolve({ fmd: Buffer.alloc(64, 7), quality: 90 });
      });
    },
    verifyFmd: () => null,
  };
  const scanner = createScanner({
    env: { DPUDD_PATH: os.tmpdir() },
    logger: silent,
    addonPath: 'fake-addon.node',
    loadAddon: () => addon,
  });
  scanner.initialize();
  assert.equal(initializeCalls, 1);

  const bridge = await startCaptureBridge({ host: '127.0.0.1', port: 0, scanner, logger: silent });
  const port = bridge.wss.address().port;
  const kiosk = new WebSocket(`ws://127.0.0.1:${port}`);
  let staff = null;

  try {
    const captured = new Promise((resolve) => {
      kiosk.on('message', (raw) => {
        const message = JSON.parse(raw);
        if (message.type === 'connected') {
          kiosk.send(JSON.stringify({ type: 'capture' }));
        }
        if (message.type === 'capture_result') {
          resolve(message);
        }
      });
    });

    // Wait until the kiosk's capture is waiting on the reader.
    while (typeof finishCapture !== 'function') {
      await new Promise((resolve) => setTimeout(resolve, 5));
    }

    // A second page opens, as a member's edit page does, and asks about the reader.
    staff = new WebSocket(`ws://127.0.0.1:${port}`);
    const status = await new Promise((resolve) => {
      staff.on('message', (raw) => {
        const message = JSON.parse(raw);
        if (message.type === 'connected') {
          staff.send(JSON.stringify({ type: 'check_scanner' }));
        }
        if (message.type === 'scanner_status') {
          resolve(message);
        }
      });
    });

    assert.equal(status.ready, true);
    assert.equal(status.mode, 'hardware');
    assert.equal(initializeCalls, 1, 'initialize ran while a capture held the reader');

    finishCapture();
    const result = await captured;
    assert.equal(result.mode, 'hardware');

    // Once the capture is over, a forced check reaches the reader again.
    scanner.initialize(true);
    assert.equal(initializeCalls, 2);
  } finally {
    kiosk.close();
    staff?.close();
    await bridge.close();
  }
});
