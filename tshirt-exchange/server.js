'use strict';

const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { Store, SIZES } = require('./lib/store');
const { drawNames } = require('./lib/draw');

const PUBLIC_DIR = path.join(__dirname, 'public');
const MIME = { '.html': 'text/html; charset=utf-8', '.css': 'text/css; charset=utf-8', '.js': 'text/javascript; charset=utf-8' };
const SESSION_MS = 12 * 3600 * 1000;

function safeEqual(a, b) {
  const ha = crypto.createHash('sha256').update(String(a)).digest();
  const hb = crypto.createHash('sha256').update(String(b)).digest();
  return crypto.timingSafeEqual(ha, hb);
}

function createApp({ store, adminPassword, trustProxy = false, basePath = '' }) {
  if (!adminPassword) {
    throw new Error('ADMIN_PASSWORD is required.');
  }
  const trimmed = basePath.replace(/^\/+|\/+$/g, '');
  const base = trimmed ? `/${trimmed}` : '';
  const sessions = new Map();
  const hits = new Map(); // "bucket:ip" -> [timestamps]

  function limited(bucket, ip, max, windowMs) {
    const key = `${bucket}:${ip}`;
    const now = Date.now();
    const recent = (hits.get(key) || []).filter((t) => now - t < windowMs);
    recent.push(now);
    hits.set(key, recent);
    return recent.length > max;
  }

  function clientIp(req) {
    if (trustProxy && req.headers['x-forwarded-for']) {
      return String(req.headers['x-forwarded-for']).split(',')[0].trim();
    }
    return req.socket.remoteAddress || '';
  }

  function send(res, status, body, headers = {}) {
    const isJson = typeof body !== 'string' && !Buffer.isBuffer(body);
    res.writeHead(status, {
      'Content-Type': isJson ? 'application/json; charset=utf-8' : 'text/plain; charset=utf-8',
      'Cache-Control': 'no-store',
      'X-Content-Type-Options': 'nosniff',
      'Referrer-Policy': 'no-referrer',
      ...headers,
    });
    res.end(isJson ? JSON.stringify(body) : body);
  }

  function readBody(req) {
    return new Promise((resolve, reject) => {
      let size = 0;
      const chunks = [];
      req.on('data', (c) => {
        size += c.length;
        if (size > 20000) {
          reject(Object.assign(new Error('Request too large.'), { status: 413 }));
          req.destroy();
          return;
        }
        chunks.push(c);
      });
      req.on('end', () => {
        if (!chunks.length) {
          resolve({});
          return;
        }
        try {
          const v = JSON.parse(Buffer.concat(chunks).toString('utf8'));
          resolve(v && typeof v === 'object' ? v : {});
        } catch {
          reject(Object.assign(new Error('Invalid JSON.'), { status: 400 }));
        }
      });
      req.on('error', reject);
    });
  }

  function isAdmin(req) {
    const m = /(?:^|;\s*)sess=([A-Za-z0-9_-]+)/.exec(req.headers.cookie || '');
    const exp = m ? sessions.get(m[1]) : null;
    if (!exp || exp < Date.now()) {
      if (m) {
        sessions.delete(m[1]);
      }
      return false;
    }
    return true;
  }

  const groupName = (id) => (store.group(id) || { name: '' }).name;

  function publicState() {
    const settings = store.settings();
    const drawn = Boolean(store.draw());
    return {
      title: settings.title,
      info: settings.info,
      open: settings.open && !drawn,
      drawn,
      sizes: SIZES,
      groups: store.groups(),
      count: store.people().length,
    };
  }

  function meState(p) {
    const settings = store.settings();
    const draw = store.draw();
    const out = {
      name: p.name,
      size: p.size,
      groupName: groupName(p.groupId),
      title: settings.title,
      info: settings.info,
      drawn: Boolean(draw),
      sizes: SIZES,
      receiver: null,
    };
    if (draw) {
      const r = store.person(draw.assignments[p.id]);
      if (r) {
        out.receiver = { name: r.name, size: r.size };
      }
    }
    return out;
  }

  function adminState() {
    const people = store.people();
    const groups = store.groups();
    const draw = store.draw();
    const tally = {};
    for (const p of people) {
      tally[p.size] = (tally[p.size] || 0) + 1;
    }
    const counts = {};
    for (const p of people) {
      counts[p.groupId] = (counts[p.groupId] || 0) + 1;
    }
    let problem = null;
    if (people.length < 2) {
      problem = 'Need at least two people.';
    } else {
      const big = groups.find((g) => (counts[g.id] || 0) * 2 > people.length);
      if (big) {
        problem = `"${big.name}" is more than half of everyone; its members would have to draw each other.`;
      }
    }
    return {
      settings: store.settings(),
      sizes: SIZES,
      drawn: draw ? draw.at : null,
      problem,
      tally,
      groups: groups.map((g) => ({ id: g.id, name: g.name, count: counts[g.id] || 0 })),
      people: people.map((p) => ({
        id: p.id,
        name: p.name,
        size: p.size,
        groupId: p.groupId,
        groupName: groupName(p.groupId),
        token: p.token,
        registeredBy: p.registeredBy,
        createdAt: p.createdAt,
      })),
    };
  }

  async function api(req, res, url) {
    const method = req.method;
    const parts = url.pathname.split('/').filter(Boolean).slice(1); // drop "api"
    const ip = clientIp(req);
    if (method !== 'GET' && !String(req.headers['content-type'] || '').startsWith('application/json')) {
      return send(res, 415, { error: 'JSON required.' });
    }
    const body = method === 'GET' ? {} : await readBody(req);

    if (method === 'GET' && parts[0] === 'public') {
      return send(res, 200, publicState());
    }
    if (method === 'POST' && parts[0] === 'register') {
      if (limited('register', ip, 15, 600000)) {
        return send(res, 429, { error: 'Too many sign-ups from this connection. Try again later.' });
      }
      if (!store.settings().open || store.draw()) {
        return send(res, 403, { error: 'Registration is closed.' });
      }
      const p = store.addPerson({
        name: body.name,
        size: body.size,
        groupId: body.groupId || undefined,
        groupName: body.groupName,
        registeredBy: 'self',
      });
      return send(res, 201, { token: p.token });
    }
    if (parts[0] === 'me' && parts[1]) {
      if (limited('me', ip, 120, 600000)) {
        return send(res, 429, { error: 'Slow down.' });
      }
      const p = store.personByToken(parts[1]);
      if (!p) {
        return send(res, 404, { error: 'This link is not valid.' });
      }
      if (method === 'GET') {
        return send(res, 200, meState(p));
      }
      if (method === 'PUT') {
        store.updatePerson(p.id, { name: body.name, size: body.size });
        return send(res, 200, meState(p));
      }
    }

    if (parts[0] === 'admin') {
      if (method === 'POST' && parts[1] === 'login') {
        if (limited('login', ip, 8, 600000)) {
          return send(res, 429, { error: 'Too many attempts. Wait ten minutes.' });
        }
        if (!safeEqual(body.password || '', adminPassword)) {
          return send(res, 401, { error: 'Wrong password.' });
        }
        const sid = crypto.randomBytes(24).toString('base64url');
        sessions.set(sid, Date.now() + SESSION_MS);
        return send(res, 200, { ok: true }, {
          'Set-Cookie': `sess=${sid}; HttpOnly; SameSite=Strict; Path=${base || '/'}; Max-Age=${SESSION_MS / 1000}`,
        });
      }
      if (!isAdmin(req)) {
        return send(res, 401, { error: 'Sign in required.' });
      }
      if (method === 'POST' && parts[1] === 'logout') {
        sessions.clear();
        return send(res, 200, { ok: true }, { 'Set-Cookie': `sess=; HttpOnly; SameSite=Strict; Path=${base || '/'}; Max-Age=0` });
      }
      if (method === 'GET' && parts[1] === 'state') {
        return send(res, 200, adminState());
      }
      if (method === 'POST' && parts[1] === 'people') {
        store.addPerson({
          name: body.name,
          size: body.size,
          groupId: body.groupId || undefined,
          groupName: body.groupName,
          registeredBy: 'admin',
        });
        return send(res, 201, adminState());
      }
      if (method === 'PUT' && parts[1] === 'people' && parts[2]) {
        store.updatePerson(parts[2], {
          name: body.name,
          size: body.size,
          groupId: body.groupId || undefined,
          groupName: body.groupName,
        });
        return send(res, 200, adminState());
      }
      if (method === 'DELETE' && parts[1] === 'people' && parts[2]) {
        store.removePerson(parts[2]);
        return send(res, 200, adminState());
      }
      if (method === 'PUT' && parts[1] === 'groups' && parts[2]) {
        store.renameGroup(parts[2], body.name);
        return send(res, 200, adminState());
      }
      if (method === 'PUT' && parts[1] === 'settings') {
        store.updateSettings(body);
        return send(res, 200, adminState());
      }
      if (method === 'POST' && parts[1] === 'draw') {
        if (store.draw()) {
          return send(res, 409, { error: 'Already drawn. Reset first to draw again.' });
        }
        const people = store.people().map((p) => ({ id: p.id, groupId: p.groupId, groupName: groupName(p.groupId) }));
        store.setDraw(drawNames(people));
        return send(res, 200, adminState());
      }
      if (method === 'POST' && parts[1] === 'reset-draw') {
        if (body.confirm !== 'RESET') {
          return send(res, 400, { error: 'Send {"confirm":"RESET"} to discard the draw.' });
        }
        store.resetDraw();
        return send(res, 200, adminState());
      }
    }
    return send(res, 404, { error: 'Not found.' });
  }

  function staticFile(res, name) {
    const file = path.join(PUBLIC_DIR, name);
    if (!file.startsWith(PUBLIC_DIR + path.sep) || !fs.existsSync(file)) {
      return send(res, 404, 'Not found');
    }
    const ext = path.extname(file);
    const html = ext === '.html' ? fs.readFileSync(file, 'utf8').replace(/__BASE__/g, `${base}/`) : null;
    res.writeHead(200, {
      'Content-Type': MIME[ext] || 'application/octet-stream',
      'Cache-Control': ext === '.html' ? 'no-store' : 'no-cache',
      'X-Content-Type-Options': 'nosniff',
      'Referrer-Policy': 'no-referrer',
      'Content-Security-Policy': "default-src 'self'; style-src 'self'; script-src 'self'; frame-ancestors 'none'",
    });
    if (html !== null) {
      return res.end(html);
    }
    return fs.createReadStream(file).pipe(res);
  }

  return http.createServer(async (req, res) => {
    try {
      const url = new URL(req.url, 'http://x');
      if (url.pathname === '/up') {
        return send(res, 200, 'ok');
      }
      // Accept the prefix (proxy passes the full path) or no prefix (proxy strips it).
      if (base && url.pathname === base) {
        res.writeHead(301, { Location: `${base}/` });
        return res.end();
      }
      if (base && url.pathname.startsWith(`${base}/`)) {
        url.pathname = url.pathname.slice(base.length);
      }
      if (url.pathname.startsWith('/api/')) {
        return await api(req, res, url);
      }
      if (req.method !== 'GET') {
        return send(res, 405, 'Method not allowed');
      }
      if (url.pathname === '/') {
        return staticFile(res, 'index.html');
      }
      if (url.pathname === '/admin') {
        return staticFile(res, 'admin.html');
      }
      if (/^\/me\/[A-Za-z0-9_-]+$/.test(url.pathname)) {
        return staticFile(res, 'me.html');
      }
      if (/^\/[a-z0-9-]+\.(css|js)$/.test(url.pathname)) {
        return staticFile(res, url.pathname.slice(1));
      }
      return send(res, 404, 'Not found');
    } catch (err) {
      const status = err.status || 400;
      return send(res, status, { error: status === 400 ? err.message : 'Request failed.' });
    }
  });
}

if (require.main === module) {
  const port = Number(process.env.PORT || 3000);
  const dataFile = process.env.DATA_FILE || path.join(__dirname, 'data', 'exchange.sqlite');
  const app = createApp({
    store: new Store(dataFile),
    adminPassword: process.env.ADMIN_PASSWORD,
    trustProxy: process.env.TRUST_PROXY === '1',
    basePath: process.env.BASE_PATH || '',
  });
  app.listen(port, process.env.HOST || '0.0.0.0', () => {
    console.log(`T-shirt exchange listening on :${port}, data in ${dataFile}`);
  });
}

module.exports = { createApp };
