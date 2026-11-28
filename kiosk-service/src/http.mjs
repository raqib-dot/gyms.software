export function sendJson(response, status, payload) {
  const body = JSON.stringify(payload);
  response.writeHead(status, {
    'Content-Type': 'application/json',
    'Content-Length': Buffer.byteLength(body),
  });
  response.end(body);
}

/**
 * Read and parse a JSON request body of at most `limitBytes`.
 *
 * A body over the limit rejects with `statusCode` 413. The rest of it is read and thrown
 * away rather than the socket being destroyed, so the caller can still answer 413 and the
 * client sees why, instead of a connection reset it cannot tell from a crash.
 */
export function readJsonBody(request, limitBytes = 32_768) {
  return new Promise((resolve, reject) => {
    let total = 0;
    let tooLarge = false;
    const chunks = [];

    request.on('data', (chunk) => {
      total += chunk.length;

      if (tooLarge) {
        // Draining is for an ordinary body that is a bit too big. Something still sending
        // at twice the limit is cut off.
        if (total > limitBytes * 2) {
          request.destroy();
        }
        return;
      }

      if (total > limitBytes) {
        tooLarge = true;
        chunks.length = 0;
        const error = new Error('Request body too large.');
        error.statusCode = 413;
        reject(error);
        return;
      }
      chunks.push(chunk);
    });

    request.on('end', () => {
      if (tooLarge) {
        return;
      }

      const raw = Buffer.concat(chunks).toString('utf8');
      if (!raw) {
        resolve({});
        return;
      }

      try {
        resolve(JSON.parse(raw));
      } catch {
        reject(new Error('Invalid JSON body.'));
      }
    });

    request.on('error', reject);
  });
}

/** `server.listen` as a promise that rejects on bind errors such as EADDRINUSE. */
export function listenAsync(server, port, host) {
  return new Promise((resolve, reject) => {
    const onError = (error) => {
      server.off('listening', onListening);
      reject(error);
    };
    const onListening = () => {
      server.off('error', onError);
      resolve(server);
    };

    server.once('error', onError);
    server.once('listening', onListening);
    server.listen(port, host);
  });
}

export function closeAsync(server) {
  return new Promise((resolve) => {
    server.close(() => resolve());
  });
}
