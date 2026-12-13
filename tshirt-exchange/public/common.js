'use strict';

async function api(method, url, body) {
  const res = await fetch(url, {
    method,
    headers: { 'Content-Type': 'application/json' },
    body: method === 'GET' ? undefined : JSON.stringify(body || {}),
    credentials: 'same-origin',
  });
  let data = {};
  try { data = await res.json(); } catch (e) { /* non-JSON error */ }
  if (!res.ok) {
    const err = new Error(data.error || `Request failed (${res.status})`);
    err.status = res.status;
    throw err;
  }
  return data;
}

function el(tag, props, ...kids) {
  const n = document.createElement(tag);
  Object.assign(n, props || {});
  for (const k of kids) {
    n.append(k);
  }
  return n;
}

function showMsg(node, text, kind) {
  node.textContent = text || '';
  node.className = text ? `msg show ${kind || 'error'}` : 'msg';
}

function fillSizes(select, sizes, selected) {
  select.replaceChildren(...sizes.map((s) => el('option', { value: s, textContent: s, selected: s === selected })));
}

function sizeLabel(s) {
  return s.startsWith('Y') ? `Youth ${s.slice(1)}` : s;
}
