import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

import { WebSocketServer } from 'ws';

const REFUSED_LOG_INTERVAL_MS = 10 * 60 * 1000;
const REFUSED_LOG_MAX_ORIGINS = 100;
const MAX_TICKET_ORIGINS = 8;
const TICKET_ORIGIN_REFRESH_MS = 24 * 60 * 60 * 1000;

// Must match App\Support\Kiosk\FingerprintReaderUrl in Laravel.
const READER_TICKET_CONTEXT = 'fingerprint-reader.v1';
const PLACEHOLDER_KEYS = new Set(['change-me', 'changeme']);

const TICKET_PROBLEMS = {
  missing: 'the page brought no ticket from the gym\'s site',
  unreadable: 'its ticket is not one this service can read',
  bad_signature: 'its ticket was not made for this address with this PC\'s FINGERPRINT_ENGINE_API_KEY',
  expired: 'its ticket has run out, and no page from there has brought a valid one before',
  no_key: 'this PC cannot check tickets because FINGERPRINT_ENGINE_API_KEY is not set',
};

/**
 * Which web pages may use the fingerprint reader.
 *
 * Any web page open in a browser on this PC can open ws://127.0.0.1:8765. Without this
 * check a stranger's site (or an advert on one) could arm the reader and read the
 * template of whoever touches it next, and keep the reader busy so the kiosk cannot use it.
 * A browser always sends the page's Origin when it opens a WebSocket and a page cannot
 * change it, so that is what is checked. Programs that are not browsers, such as the tray,
 * send no Origin; they are let through only from this PC itself, so a device elsewhere on
 * the gym network cannot skip the check by leaving the header out.
 *
 * A page is allowed when:
 *  - its address carries a ticket from the gym's Laravel site (see readerTicketProblem).
 *    Laravel signs it with the engine API key this PC shares with it, for the host name
 *    the page was served from, so it keeps working when the gym's web address changes
 *    (a custom domain, the offline hub on a LAN address) with nobody touching this PC.
 *    Each such address is remembered in `pinFile`, and a page from one of them whose
 *    ticket has since run out (a kiosk left on one screen for days) is still let in;
 *  - its origin is in `allowedOrigins` (FINGERPRINT_ALLOWED_ORIGINS; `https://*.example.com`
 *    covers every subdomain);
 *  - it is this PC or a development host (localhost, 127.0.0.1, [::1], *.localhost, *.test);
 *  - with no list set, it is the first site that connected, remembered in `pinFile`. That
 *    is for Laravel versions that send no ticket. Once a ticket has shown this PC which
 *    site is the gym's, no other site is taken on trust like that.
 */
export function createOriginGate({
  allowedOrigins = [],
  pinFile = null,
  ticketKey = '',
  logger = console,
  now = () => Date.now(),
} = {}) {
  const patterns = allowedOrigins.map(originPattern).filter(Boolean);
  const saved = readRemembered(pinFile, logger);
  let pinned = saved.pinned;
  let pinnedAt = saved.pinnedAt;
  // Oldest first, so the first key is the one to drop when the list is full.
  const ticketOrigins = saved.ticketOrigins;
  const refusedLoggedAt = new Map();

  const save = () => {
    saveRemembered(pinFile, { pinned, pinnedAt, ticketOrigins }, logger);
  };

  const logRefused = (key, message) => {
    const at = now();
    if (at - (refusedLoggedAt.get(key) ?? -Infinity) < REFUSED_LOG_INTERVAL_MS) {
      return;
    }
    if (refusedLoggedAt.size >= REFUSED_LOG_MAX_ORIGINS) {
      refusedLoggedAt.clear();
    }
    refusedLoggedAt.set(key, at);

    logger.warn(message);
  };

  const rememberTicketOrigin = (origin) => {
    const at = now();
    const last = ticketOrigins.get(origin);
    if (last !== undefined && at - last < TICKET_ORIGIN_REFRESH_MS) {
      return;
    }

    ticketOrigins.delete(origin);
    ticketOrigins.set(origin, at);
    while (ticketOrigins.size > MAX_TICKET_ORIGINS) {
      ticketOrigins.delete(ticketOrigins.keys().next().value);
    }
    save();

    if (last === undefined) {
      logger.log(`Fingerprint reader: pages from ${origin} came with a ticket from the gym's site, so they are answered from now on.`);
    }
  };

  function allows(originHeader, { remoteAddress = null, localAddress = null, ticket = null } = {}) {
    if (originHeader == null || String(originHeader).trim() === '') {
      if (isFromThisPc(remoteAddress, localAddress)) {
        return true;
      }
      const from = String(remoteAddress ?? 'an unknown address').slice(0, 64);
      logRefused(
        `no-origin ${from}`,
        `Refused a fingerprint reader connection from ${from}: it sent no Origin, and only programs on this PC may connect without one.`,
      );
      return false;
    }

    const origin = normalizeOrigin(originHeader);
    if (origin === null) {
      // "null" (a sandboxed frame or a file) or something that is not a web address.
      const shown = String(originHeader).slice(0, 100);
      logRefused(shown, `Refused a fingerprint reader connection from ${shown}: that is not a web address.`);
      return false;
    }

    if (isLocalOrigin(origin)) {
      return true;
    }

    const ticketProblem = readerTicketProblem(ticket, { key: ticketKey, origin, nowMs: now() });
    if (ticketProblem === null) {
      rememberTicketOrigin(origin);
      return true;
    }
    // Made for this address with our key, only old. The page was open longer than a
    // ticket lasts, and an earlier ticket already showed this address is the gym's.
    if (ticketProblem === 'expired' && ticketOrigins.has(origin)) {
      return true;
    }

    if (patterns.some((pattern) => pattern.test(origin))) {
      return true;
    }

    if (patterns.length === 0) {
      if (origin === pinned) {
        return true;
      }

      if (pinned === null && ticketOrigins.size === 0) {
        pinned = origin;
        pinnedAt = new Date(now()).toISOString();
        save();
        logger.log(
          `Fingerprint reader: first used by ${origin}, so from now on it only answers pages from there `
          + 'and pages that bring a ticket from the gym\'s site. Set FINGERPRINT_ALLOWED_ORIGINS in .env to choose the sites yourself.',
        );
        if (ticketProblem !== 'missing') {
          logger.warn(`Fingerprint reader: the page from ${origin} brought a ticket, but ${TICKET_PROBLEMS[ticketProblem]}.`);
        }
        return true;
      }
    }

    logRefused(
      origin,
      `Refused a fingerprint reader connection from ${origin}: ${TICKET_PROBLEMS[ticketProblem] ?? ticketProblem}. `
      + 'Pages from your gym\'s own site bring a ticket signed with the engine API key. If this is your gym\'s site, '
      + 'reload the page and check that FINGERPRINT_ENGINE_API_KEY here matches the gym\'s biometric API key. '
      + 'To let a site in without a ticket, add it to FINGERPRINT_ALLOWED_ORIGINS in .env and restart the service.',
    );
    return false;
  }

  function describe() {
    const parts = [
      usableTicketKey(ticketKey)
        ? 'answers pages that bring a ticket from the gym\'s site'
        : 'cannot check tickets from the gym\'s site (FINGERPRINT_ENGINE_API_KEY is not set)',
    ];
    if (ticketOrigins.size > 0) {
      parts.push(`pages from ${[...ticketOrigins.keys()].join(', ')} (a ticket showed they are the gym's)`);
    }
    if (patterns.length > 0) {
      parts.push(`pages from ${allowedOrigins.join(', ')} (FINGERPRINT_ALLOWED_ORIGINS)`);
    } else if (pinned !== null) {
      parts.push(`pages from ${pinned} (the first site that used it)`);
    } else if (ticketOrigins.size === 0) {
      parts.push('until a ticket arrives, also the first site that connects');
    }

    return parts.join('; ');
  }

  return {
    allows,
    describe,
    get pinned() {
      return pinned;
    },
    get ticketOrigins() {
      return [...ticketOrigins.keys()];
    },
  };
}

/**
 * Why a reader ticket does not let the page from `origin` in, or null when it does.
 *
 * Laravel (App\Support\Kiosk\FingerprintReaderUrl) puts `?ticket=v1.<expires>.<signature>`
 * on the reader address it gives a page. `expires` is a Unix time in seconds and
 * `signature` the unpadded base64url HMAC-SHA256 of
 * `fingerprint-reader.v1|<host name the page was served from>|<expires>`, keyed with the
 * engine API key. It is checked against the host name in the Origin the browser sent, so
 * a ticket copied onto another site gets nowhere.
 *
 * Returns one of: missing, unreadable, no_key, bad_signature, expired. `expired` means the
 * signature was good.
 */
export function readerTicketProblem(ticket, { key, origin, nowMs = Date.now() }) {
  const value = String(ticket ?? '').trim();
  if (value === '') {
    return 'missing';
  }
  if (!usableTicketKey(key)) {
    return 'no_key';
  }

  const match = /^v1\.(\d{1,12})\.([A-Za-z0-9_-]{43})$/.exec(value);
  if (!match) {
    return 'unreadable';
  }

  let host;
  try {
    host = new URL(origin).hostname;
  } catch {
    return 'unreadable';
  }

  const expiresAt = Number(match[1]);
  const expected = Buffer.from(
    crypto.createHmac('sha256', String(key).trim()).update(`${READER_TICKET_CONTEXT}|${host}|${expiresAt}`).digest('base64url'),
  );
  const given = Buffer.from(match[2]);
  if (given.length !== expected.length || !crypto.timingSafeEqual(given, expected)) {
    return 'bad_signature';
  }

  return expiresAt * 1000 < nowMs ? 'expired' : null;
}

/** The `ticket` query parameter of a WebSocket request path, or null. */
export function ticketFromRequestUrl(url) {
  try {
    return new URL(String(url ?? '/'), 'ws://localhost').searchParams.get('ticket');
  } catch {
    return null;
  }
}

/** 127.0.0.0/8 and ::1, also as IPv4-mapped IPv6. */
export function isLoopbackAddress(address) {
  const value = String(address ?? '').trim().toLowerCase();

  return value === '::1' || value.startsWith('127.') || value.startsWith('::ffff:127.');
}

/**
 * Whether a connection comes from this PC: over loopback, or to one of the PC's own
 * addresses from that same address. The tray and KS-Auto's checks connect to
 * FINGERPRINT_SERVICE_HOST, which can be the PC's LAN address.
 */
function isFromThisPc(remoteAddress, localAddress) {
  if (isLoopbackAddress(remoteAddress)) {
    return true;
  }

  const remote = String(remoteAddress ?? '').trim().toLowerCase();

  return remote !== '' && remote === String(localAddress ?? '').trim().toLowerCase();
}

function usableTicketKey(key) {
  const value = String(key ?? '').trim();

  return value !== '' && !PLACEHOLDER_KEYS.has(value.toLowerCase());
}

/**
 * WebSocket bridge used by kiosk browser pages to capture a finger.
 *
 * Messages in:  `{ type: 'ping' | 'check_scanner' | 'capture' }`
 * Messages out: `connected`, `pong`, `scanner_status`, `scanner_ready`, `capture_result`,
 * `capture_error`, `error`
 *
 * A capture sends `scanner_ready` before it waits for a finger, so the kiosk can prompt the
 * member as soon as the reader is armed instead of after a fixed delay.
 *
 * Connections from web pages the origin gate refuses are turned away with HTTP 403 before
 * anything is sent. See createOriginGate.
 */
export function startCaptureBridge({ host, port, scanner, logger = console, originGate = createOriginGate({ logger }) }) {
  return new Promise((resolve, reject) => {
    const wss = new WebSocketServer({
      host,
      port,
      verifyClient: (info, done) => {
        const admitted = originGate.allows(info.req.headers.origin, {
          remoteAddress: info.req.socket?.remoteAddress ?? null,
          localAddress: info.req.socket?.localAddress ?? null,
          ticket: ticketFromRequestUrl(info.req.url),
        });
        if (admitted) {
          done(true);
          return;
        }

        done(false, 403, 'This web page may not use the fingerprint reader.');
      },
    });
    const clients = new Set();

    const onListenError = (error) => reject(error);
    wss.once('error', onListenError);

    wss.once('listening', () => {
      wss.off('error', onListenError);
      wss.on('error', (error) => {
        logger.error('Fingerprint WebSocket server error:', error);
      });

      resolve({
        wss,
        clients,
        close() {
          for (const client of clients) {
            client.close(1000, 'Server shutting down');
          }
          return new Promise((done) => wss.close(() => done()));
        },
      });
    });

    const scannerStatusPayload = (type) => ({
      type,
      ready: scanner.ready,
      scannerReady: scanner.ready,
      mode: scanner.mode,
      reason: scanner.reason,
      timestamp: Date.now(),
    });

    wss.on('connection', (ws, request) => {
      const clientIp = request.socket.remoteAddress;
      logger.log(`✓ New client connected: ${clientIp}`);
      clients.add(ws);

      ws.send(JSON.stringify({
        type: 'connected',
        scannerReady: scanner.ready,
        mode: scanner.mode,
        reason: scanner.reason,
        timestamp: Date.now(),
      }));

      ws.on('message', async (message) => {
        try {
          const data = JSON.parse(message);
          logger.log(`📨 Received: ${data.type}`);

          switch (data.type) {
            case 'ping':
              ws.send(JSON.stringify({ type: 'pong', timestamp: Date.now() }));
              break;

            case 'check_scanner':
              scanner.initialize(true);
              ws.send(JSON.stringify(scannerStatusPayload('scanner_status')));
              break;

            case 'capture':
              try {
                scanner.initialize();
                const readyPayload = scannerStatusPayload('scanner_ready');
                ws.send(JSON.stringify(readyPayload));
                if (!readyPayload.ready) {
                  throw new Error(readyPayload.reason || 'Fingerprint scanner is not ready');
                }

                const result = await scanner.capture();
                ws.send(JSON.stringify({ type: 'capture_result', ...result }));
              } catch (error) {
                ws.send(JSON.stringify({
                  type: 'capture_error',
                  error: error?.error || error?.message || String(error),
                  timestamp: Date.now(),
                }));
              }
              break;

            default:
              ws.send(JSON.stringify({
                type: 'error',
                message: `Unknown message type: ${data.type}`,
              }));
          }
        } catch (error) {
          logger.error('✗ Message handling error:', error);
          ws.send(JSON.stringify({
            type: 'error',
            message: 'Invalid message format',
          }));
        }
      });

      ws.on('close', () => {
        logger.log(`✗ Client disconnected: ${clientIp}`);
        clients.delete(ws);
      });

      ws.on('error', (error) => {
        logger.error('WebSocket error:', error);
        clients.delete(ws);
      });
    });
  });
}

/** Comma separated FINGERPRINT_ALLOWED_ORIGINS into a list. */
export function parseAllowedOrigins(value) {
  return String(value ?? '')
    .split(',')
    .map((entry) => entry.trim())
    .filter((entry) => entry !== '');
}

/** `scheme://host[:port]` in lower case, or null for anything that is not an http(s) origin. */
export function normalizeOrigin(value) {
  try {
    const url = new URL(String(value).trim());
    if (url.protocol !== 'http:' && url.protocol !== 'https:') {
      return null;
    }

    return `${url.protocol}//${url.host}`.toLowerCase();
  } catch {
    return null;
  }
}

function isLocalOrigin(origin) {
  const hostname = new URL(origin).hostname;

  return hostname === 'localhost'
    || hostname === '127.0.0.1'
    || hostname === '[::1]'
    || hostname.endsWith('.localhost')
    || hostname.endsWith('.test');
}

/** One allow-list entry as a matcher. Without a scheme it means https. */
function originPattern(entry) {
  const raw = String(entry).trim().replace(/\/+$/, '');
  if (raw === '') {
    return null;
  }

  const withScheme = raw.includes('://') ? raw : `https://${raw}`;
  const wildcard = withScheme.match(/^(https?):\/\/\*\.(.+)$/i);
  if (wildcard) {
    const rest = normalizeOrigin(`${wildcard[1]}://${wildcard[2]}`);
    if (rest === null) {
      return null;
    }
    const [scheme, host] = rest.split('://');
    const source = `^${escapeRegExp(scheme)}://(?:[a-z0-9-]+\\.)+${escapeRegExp(host)}$`;
    return new RegExp(source);
  }

  const exact = normalizeOrigin(withScheme);
  return exact === null ? null : { test: (origin) => origin === exact };
}

function readRemembered(pinFile, logger) {
  const empty = { pinned: null, pinnedAt: null, ticketOrigins: new Map() };
  if (!pinFile || !fs.existsSync(pinFile)) {
    return empty;
  }

  try {
    const saved = JSON.parse(fs.readFileSync(pinFile, 'utf8')) ?? {};
    const pinned = saved.origin == null ? null : normalizeOrigin(saved.origin);
    const listed = saved.ticket_origins && typeof saved.ticket_origins === 'object' ? saved.ticket_origins : {};
    const seen = Object.entries(listed)
      .map(([origin, at]) => [normalizeOrigin(origin), Date.parse(String(at))])
      .filter(([origin, at]) => origin !== null && Number.isFinite(at))
      .sort((a, b) => a[1] - b[1])
      .slice(-MAX_TICKET_ORIGINS);

    return {
      pinned,
      pinnedAt: pinned !== null && typeof saved.pinned_at === 'string' ? saved.pinned_at : null,
      ticketOrigins: new Map(seen),
    };
  } catch (error) {
    logger.warn(`Could not read ${pinFile}: ${error instanceof Error ? error.message : String(error)}`);
    return empty;
  }
}

function saveRemembered(pinFile, { pinned, pinnedAt, ticketOrigins }, logger) {
  if (!pinFile) {
    return;
  }

  const content = {
    origin: pinned,
    pinned_at: pinned === null ? null : pinnedAt,
    ticket_origins: Object.fromEntries([...ticketOrigins].map(([origin, at]) => [origin, new Date(at).toISOString()])),
  };

  try {
    fs.mkdirSync(path.dirname(pinFile), { recursive: true });
    const temp = `${pinFile}.tmp`;
    fs.writeFileSync(temp, `${JSON.stringify(content, null, 2)}\n`, 'utf8');
    fs.renameSync(temp, pinFile);
  } catch (error) {
    // Still known for as long as the service runs; only a restart forgets it.
    logger.warn(`Could not save ${pinFile}: ${error instanceof Error ? error.message : String(error)}`);
  }
}

function escapeRegExp(value) {
  return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}
