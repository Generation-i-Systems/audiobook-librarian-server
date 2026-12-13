'use strict';

const NEW = '__new__';
const $ = (id) => document.getElementById(id);

async function load() {
  const s = await api('GET', 'api/public');
  document.title = s.title;
  $('title').textContent = s.title;
  $('info').textContent = s.info;
  $('count').textContent = s.count;
  fillSizes($('size'), s.sizes);
  $('group').replaceChildren(
    el('option', { value: '', textContent: 'Choose…' }),
    ...s.groups.map((g) => el('option', { value: g.id, textContent: g.name })),
    el('option', { value: NEW, textContent: '+ My family isn’t listed' })
  );
  if (!s.open) {
    $('formCard').classList.add('hidden');
    $('closedCard').classList.remove('hidden');
    $('closedText').textContent = s.drawn
      ? 'Names have been drawn. Use your private link to see who you got.'
      : 'Sign-ups are closed.';
  }
}

$('group').addEventListener('change', () => {
  $('newGroupWrap').classList.toggle('hidden', $('group').value !== NEW);
  $('newGroup').required = $('group').value === NEW;
});

$('form').addEventListener('submit', async (e) => {
  e.preventDefault();
  showMsg($('msg'), '');
  const g = $('group').value;
  if (!g) {
    showMsg($('msg'), 'Choose your family group.');
    return;
  }
  try {
    const r = await api('POST', 'api/register', {
      name: $('name').value,
      size: $('size').value,
      groupId: g === NEW ? undefined : g,
      groupName: g === NEW ? $('newGroup').value : undefined,
    });
    const url = new URL(`me/${r.token}`, document.baseURI).href;
    $('mylink').textContent = url;
    $('mylinkA').href = url;
    $('formCard').classList.add('hidden');
    $('doneCard').classList.remove('hidden');
  } catch (err) {
    showMsg($('msg'), err.message);
  }
});

load().catch((e) => showMsg($('msg'), e.message));
