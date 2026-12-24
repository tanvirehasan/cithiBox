// The cithiBox server inside the desktop app: a few PHP processes behind one local address.
// PHP's own web server handles one request at a time on Windows, and a sync takes seconds,
// so requests are handed to whichever process is free.
const http = require('node:http');
const net = require('node:net');
const crypto = require('node:crypto');
const path = require('node:path');
const { spawn } = require('node:child_process');

const HEADER = 'x-cithibox-app';
const WORKERS = 6;

const listen = (server, port) => new Promise((ok, fail) => {
  server.once('error', fail);
  server.listen(port, '127.0.0.1', () => { server.off('error', fail); ok(server.address().port); });
});

async function freePort() {
  const s = net.createServer();
  const port = await listen(s, 0);
  await new Promise((r) => { s.close(r); });
  return port;
}

/** Resolves to { origin, secret, stop }. Only requests that carry the secret are answered. */
exports.start = async ({ php, app, data, port, log }) => {
  const secret = crypto.randomBytes(32).toString('hex');
  const workers = [];
  const queue = [];
  let stopping = false;

  const launch = async (w) => {
    w.port = await freePort();
    if (stopping) return;
    const started = Date.now();
    w.proc = spawn(path.join(php, 'php.exe'), [
      '-c', path.join(php, 'php.ini'),
      '-d', `extension_dir=${path.join(php, 'ext')}`,
      '-d', `openssl.cafile=${path.join(php, 'cacert.pem')}`,
      '-S', `127.0.0.1:${w.port}`, '-t', path.join(app, 'public'), path.join(app, 'desktop', 'router.php'),
    ], {
      cwd: app,
      windowsHide: true,
      stdio: ['ignore', 'ignore', 'pipe'],
      env: { SystemRoot: process.env.SystemRoot, TEMP: process.env.TEMP, TMP: process.env.TMP, CB_DATA: data, CB_SECRET: secret, CB_TZ: Intl.DateTimeFormat().resolvedOptions().timeZone },
    });
    w.last = '';
    w.proc.stderr.on('data', (d) => {
      w.last = String(d).slice(-400);
      if (!w.ready && w.last.includes('started')) { w.ready = true; next(); }
    });
    w.proc.on('error', (e) => { w.last = e.message; });
    w.proc.on('close', (code) => {
      w.proc = null;
      w.ready = false;
      if (stopping) return;
      log(`PHP stopped (${code}): ${w.last}`);
      setTimeout(() => launch(w), Date.now() - started < 5000 ? 5000 : 100);
    });
  };

  const next = () => {
    while (queue.length) {
      const w = workers.find((x) => x.ready && !x.busy);
      if (!w) return;
      queue.shift()(w);
    }
  };
  const take = () => new Promise((ok) => {
    queue.push((w) => { w.busy = true; ok(w); });
    next();
  });

  const same = (a) => typeof a === 'string' && a.length === secret.length && crypto.timingSafeEqual(Buffer.from(a), Buffer.from(secret));

  const server = http.createServer(async (req, res) => {
    // Other programs on this computer can reach the port too, so they are turned away here.
    if (!same(req.headers[HEADER])) {
      res.writeHead(403).end();
      return;
    }
    const w = await take();
    let released = false;
    const release = () => { if (!released) { released = true; w.busy = false; next(); } };
    if (res.destroyed) return release();
    const up = http.request({ host: '127.0.0.1', port: w.port, method: req.method, path: req.url, headers: { ...req.headers, connection: 'close' }, agent: false }, (r) => {
      res.writeHead(r.statusCode, r.headers);
      r.pipe(res);
    });
    // Free only when PHP is done with the request, even if the page stopped listening.
    up.on('close', release);
    up.on('error', (e) => {
      log(`request failed: ${e.message}`);
      if (!res.headersSent) res.writeHead(502);
      res.end();
    });
    res.on('close', () => { if (!req.complete) up.destroy(); });
    req.pipe(up);
  });
  server.requestTimeout = 0;

  for (let i = 0; i < WORKERS; i++) {
    const w = { busy: false };
    workers.push(w);
    await launch(w);
  }
  const at = await listen(server, port).catch(() => listen(server, 0)); // the usual port may be taken

  const stop = () => {
    stopping = true;
    server.close();
    server.closeAllConnections();
    for (const w of workers) w.proc?.kill();
  };

  // The first answer creates the mail store, so it also shows whether everything works.
  const status = await new Promise((ok) => {
    http.get({ host: '127.0.0.1', port: at, path: '/api.php?a=boot', headers: { [HEADER]: secret }, timeout: 20000 }, (r) => { r.resume(); ok(r.statusCode); })
      .on('timeout', () => ok(0)).on('error', () => ok(0));
  });
  if (status !== 200) {
    const why = workers.map((w) => w.last).find(Boolean) || 'PHP does not answer';
    stop();
    throw new Error(status ? `cithiBox answered with error ${status}` : why);
  }
  return { origin: `http://localhost:${at}`, secret, stop };
};
exports.HEADER = HEADER;
