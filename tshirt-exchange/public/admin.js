'use strict';

const NEW = '__new__';
const $ = (id) => document.getElementById(id);
let state = null;

function groupSelect(selected, withNew) {
  const s = el('select');
  for (const g of state.groups) {
    s.append(el('option', { value: g.id, textContent: g.name, selected: g.id === selected }));
  }
  if (withNew) {
    s.append(el('option', { value: NEW, textContent: '+ New group…' }));
  }
  return s;
}

async function act(fn) {
  showMsg($('msg'), '');
  try {
    state = await fn();
    render();
  } catch (err) {
    if (err.status === 401) {
      showApp(false);
    }
    showMsg($('msg'), err.message);
  }
}

function showApp(on) {
  $('login').classList.toggle('hidden', on);
  $('app').classList.toggle('hidden', !on);
}

function render() {
  const s = state;
  const drawn = Boolean(s.drawn);
  showApp(true);
  $('signup').textContent = location.origin + '/';
  $('openState').textContent = s.settings.open ? 'open' : 'closed';
  $('toggleOpen').textContent = s.settings.open ? 'Close registration' : 'Open registration';
  if (document.activeElement !== $('stitle')) { $('stitle').value = s.settings.title; }
  if (document.activeElement !== $('sinfo')) { $('sinfo').value = s.settings.info; }
  fillSizes($('asize'), s.sizes);
  const ag = $('agroup');
  const keep = ag.value;
  ag.replaceChildren(...groupSelect('', true).children);
  if (keep) { ag.value = keep; }
  $('anew').classList.toggle('hidden', ag.value !== NEW && s.groups.length > 0);
  $('n').textContent = s.people.length;
  $('tally').replaceChildren(...s.sizes.filter((z) => s.tally[z]).map((z) => el('span', { textContent: `${sizeLabel(z)}: ${s.tally[z]}` })));

  $('rows').replaceChildren(...s.people.map((p) => {
    const name = el('input', { value: p.name, maxlength: 80 });
    const size = el('select');
    fillSizes(size, s.sizes, p.size);
    const grp = groupSelect(p.groupId, true);
    grp.disabled = drawn;
    const link = `${location.origin}/me/${p.token}`;
    const copy = el('button', { className: 'secondary', textContent: 'Copy link' });
    copy.onclick = async () => {
      try { await navigator.clipboard.writeText(link); copy.textContent = 'Copied'; } catch (e) { prompt('Copy this link', link); }
    };
    const save = el('button', { className: 'secondary', textContent: 'Save' });
    save.onclick = () => {
      const body = { name: name.value, size: size.value };
      if (!drawn) {
        if (grp.value === NEW) {
          body.groupName = window.prompt('New group name');
          if (!body.groupName) { return; }
        } else {
          body.groupId = grp.value;
        }
      }
      act(() => api('PUT', `/api/admin/people/${p.id}`, body));
    };
    const del = el('button', { className: 'danger', textContent: 'Remove', disabled: drawn });
    del.onclick = () => { if (window.confirm(`Remove ${p.name}?`)) { act(() => api('DELETE', `/api/admin/people/${p.id}`)); } };
    return el('tr', {}, el('td', {}, name), el('td', {}, size), el('td', {}, grp), el('td', {}, copy),
      el('td', {}, save, ' ', del));
  }));

  $('groups').replaceChildren(...s.groups.map((g) => {
    const input = el('input', { value: g.name, maxlength: 60 });
    const b = el('button', { className: 'secondary', textContent: 'Rename' });
    b.onclick = () => act(() => api('PUT', `/api/admin/groups/${g.id}`, { name: input.value }));
    return el('div', { className: 'row' }, input, el('span', { className: 'muted', textContent: `${g.count} people` }), b);
  }));

  $('drawInfo').textContent = drawn
    ? `Names were drawn ${new Date(s.drawn).toLocaleString()}. Registration is closed.`
    : (s.problem || 'Ready to draw. Everyone is matched with someone outside their own family group.');
  $('draw').disabled = drawn || Boolean(s.problem);
  $('draw').classList.toggle('hidden', drawn);
  $('reset').classList.toggle('hidden', !drawn);
}

$('loginForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  try {
    await api('POST', '/api/admin/login', { password: $('pw').value });
    $('pw').value = '';
    await act(() => api('GET', '/api/admin/state'));
  } catch (err) { showMsg($('msg'), err.message); }
});
$('agroup').addEventListener('change', () => $('anew').classList.toggle('hidden', $('agroup').value !== NEW));
$('add').onclick = () => {
  const g = $('agroup').value;
  act(() => api('POST', '/api/admin/people', {
    name: $('aname').value, size: $('asize').value,
    groupId: g && g !== NEW ? g : undefined, groupName: g === NEW || !g ? $('anew').value : undefined,
  }).then((r) => { $('aname').value = ''; $('anew').value = ''; return r; }));
};
$('toggleOpen').onclick = () => act(() => api('PUT', '/api/admin/settings', { open: !state.settings.open }));
$('saveSettings').onclick = () => act(() => api('PUT', '/api/admin/settings', { title: $('stitle').value, info: $('sinfo').value }));
$('draw').onclick = () => { if (window.confirm('Draw the names now? Registration will close.')) { act(() => api('POST', '/api/admin/draw')); } };
$('reset').onclick = () => {
  if (window.confirm('Discard the draw? Everyone will be re-matched next time and earlier results are lost.')) {
    act(() => api('POST', '/api/admin/reset-draw', { confirm: 'RESET' }));
  }
};
$('logout').onclick = async () => { await api('POST', '/api/admin/logout'); state = null; showApp(false); };

api('GET', '/api/admin/state').then((s) => { state = s; render(); }).catch(() => showApp(false));
