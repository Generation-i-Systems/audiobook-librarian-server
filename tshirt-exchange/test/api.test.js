'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { createApp } = require('../server');
const { Store } = require('../lib/store');

const PASSWORD = 'correct horse';

async function boot() {
  const store = new Store(':memory:');
  const server = createApp({ store, adminPassword: PASSWORD });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${server.address().port}`;
  const call = async (method, url, body, cookie) => {
    const res = await fetch(base + url, {
      method,
      headers: { 'Content-Type': 'application/json', ...(cookie ? { Cookie: cookie } : {}) },
      body: method === 'GET' ? undefined : JSON.stringify(body || {}),
    });
    return { status: res.status, body: await res.json().catch(() => null), headers: res.headers };
  };
  const login = async () => (await call('POST', '/api/admin/login', { password: PASSWORD })).headers.get('set-cookie').split(';')[0];
  const close = () => new Promise((r) => server.close(() => { store.close(); r(); }));
  return { call, login, close, store };
}

const family = { Smith: ['Ann', 'Bob'], Jones: ['Cy', 'Di'], Lee: ['Ed', 'Flo'] };

async function registerAll(call) {
  const tokens = {};
  for (const [group, names] of Object.entries(family)) {
    for (const name of names) {
      const r = await call('POST', '/api/register', { name, size: 'M', groupName: group });
      assert.equal(r.status, 201);
      tokens[name] = r.body.token;
    }
  }
  return tokens;
}

test('full flow: register, draw, nobody draws their own family, admin never sees assignments', async () => {
  const { call, login, close } = await boot();
  try {
    const tokens = await registerAll(call);
    const cookie = await login();
    const state = await call('GET', '/api/admin/state', null, cookie);
    assert.equal(state.body.people.length, 6);
    assert.equal(state.body.groups.length, 3);
    assert.equal(state.body.problem, null);
    assert.ok(!JSON.stringify(state.body).includes('assignments'));

    assert.equal((await call('POST', '/api/admin/draw', {}, cookie)).status, 200);
    assert.equal((await call('POST', '/api/admin/draw', {}, cookie)).status, 409);

    const received = [];
    for (const [group, names] of Object.entries(family)) {
      for (const name of names) {
        const me = await call('GET', `/api/me/${tokens[name]}`);
        assert.equal(me.body.drawn, true);
        assert.ok(me.body.receiver);
        const own = family[group];
        assert.ok(!own.includes(me.body.receiver.name), `${name} drew own family`);
        received.push(me.body.receiver.name);
      }
    }
    assert.deepEqual([...received].sort(), Object.values(family).flat().sort());

    const closed = await call('POST', '/api/register', { name: 'Late', size: 'M', groupName: 'Smith' });
    assert.equal(closed.status, 403);
  } finally {
    await close();
  }
});

test('public state never lists people and admin routes require login', async () => {
  const { call, close } = await boot();
  try {
    await registerAll(call);
    const pub = await call('GET', '/api/public');
    assert.equal(pub.body.count, 6);
    assert.ok(!JSON.stringify(pub.body).includes('Ann'));
    assert.ok(!JSON.stringify(pub.body).includes('token'));
    assert.equal((await call('GET', '/api/admin/state')).status, 401);
    assert.equal((await call('POST', '/api/admin/login', { password: 'nope' })).status, 401);
    assert.equal((await call('POST', '/api/admin/draw')).status, 401);
  } finally {
    await close();
  }
});

test('validation: duplicate names, bad sizes, unknown token, group majority', async () => {
  const { call, login, close } = await boot();
  try {
    assert.equal((await call('POST', '/api/register', { name: 'Ann', size: 'M', groupName: 'Smith' })).status, 201);
    assert.equal((await call('POST', '/api/register', { name: 'ann', size: 'M', groupName: 'Jones' })).status, 400);
    assert.equal((await call('POST', '/api/register', { name: 'Bob', size: 'HUGE', groupName: 'Smith' })).status, 400);
    assert.equal((await call('POST', '/api/register', { name: 'Bob', size: 'M' })).status, 400);
    assert.equal((await call('GET', '/api/me/nope')).status, 404);
    await call('POST', '/api/register', { name: 'Bob', size: 'L', groupName: 'smith' });
    const cookie = await login();
    const s = await call('GET', '/api/admin/state', null, cookie);
    assert.equal(s.body.groups.length, 1, 'group names match case-insensitively');
    assert.match(s.body.problem, /more than half/);
    assert.equal((await call('POST', '/api/admin/draw', {}, cookie)).status, 400);
  } finally {
    await close();
  }
});

test('admin can add, edit and remove; size can change after the draw but not the roster', async () => {
  const { call, login, close } = await boot();
  try {
    const cookie = await login();
    let s = await call('POST', '/api/admin/people', { name: 'Gus', size: 'XL', groupName: 'Kim' }, cookie);
    assert.equal(s.status, 201);
    await call('POST', '/api/admin/people', { name: 'Hal', size: 'S', groupName: 'Park' }, cookie);
    const gus = s.body.people[0];
    assert.equal(gus.registeredBy, 'admin');
    s = await call('PUT', `/api/admin/people/${gus.id}`, { size: '2XL' }, cookie);
    assert.equal(s.body.people.find((p) => p.id === gus.id).size, '2XL');
    await call('POST', '/api/admin/draw', {}, cookie);
    assert.equal((await call('DELETE', `/api/admin/people/${gus.id}`, {}, cookie)).status, 400);
    assert.equal((await call('PUT', `/api/admin/people/${gus.id}`, { groupName: 'Park' }, cookie)).status, 400);
    assert.equal((await call('PUT', `/api/admin/people/${gus.id}`, { size: 'L' }, cookie)).status, 200);
    assert.equal((await call('POST', '/api/admin/reset-draw', {}, cookie)).status, 400);
    assert.equal((await call('POST', '/api/admin/reset-draw', { confirm: 'RESET' }, cookie)).status, 200);
    assert.equal((await call('DELETE', `/api/admin/people/${gus.id}`, {}, cookie)).status, 200);
  } finally {
    await close();
  }
});

test('non-JSON writes are rejected', async () => {
  const { close } = await boot();
  await close();
  const store = new Store(':memory:');
  const server = createApp({ store, adminPassword: PASSWORD });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const res = await fetch(`http://127.0.0.1:${server.address().port}/api/register`, {
    method: 'POST',
    headers: { 'Content-Type': 'text/plain' },
    body: '{}',
  });
  assert.equal(res.status, 415);
  await new Promise((r) => server.close(r));
});

test('serves under a base path, with or without the proxy stripping it', async () => {
  const store = new Store(':memory:');
  const server = createApp({ store, adminPassword: PASSWORD, basePath: 't-shirt-exchange/' });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const root = `http://127.0.0.1:${server.address().port}`;
  const page = await (await fetch(`${root}/t-shirt-exchange/`)).text();
  assert.match(page, /<base href="\/t-shirt-exchange\/">/);
  assert.equal((await fetch(`${root}/t-shirt-exchange/app.css`)).status, 200);
  assert.equal((await fetch(`${root}/t-shirt-exchange/api/public`)).status, 200);
  assert.equal((await fetch(`${root}/api/public`)).status, 200);
  const redirect = await fetch(`${root}/t-shirt-exchange`, { redirect: 'manual' });
  assert.equal(redirect.status, 301);
  assert.equal(redirect.headers.get('location'), '/t-shirt-exchange/');
  const login = await fetch(`${root}/t-shirt-exchange/api/admin/login`, {
    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ password: PASSWORD }),
  });
  assert.match(login.headers.get('set-cookie'), /Path=\/t-shirt-exchange;/);
  await new Promise((r) => server.close(r));
  store.close();
});
