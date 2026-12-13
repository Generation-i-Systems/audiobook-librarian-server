'use strict';

const $ = (id) => document.getElementById(id);
const API = `/api/me/${location.pathname.split('/').pop()}`;

function render(s) {
  document.title = s.title;
  $('title').textContent = s.title;
  $('who').textContent = s.name;
  $('grp').textContent = s.groupName;
  $('info').textContent = s.info;
  $('name').value = s.name;
  fillSizes($('size'), s.sizes, s.size);
  $('waiting').classList.toggle('hidden', s.drawn);
  $('result').classList.toggle('hidden', !s.drawn || !s.receiver);
  if (s.receiver) {
    $('rname').textContent = s.receiver.name;
    $('rsize').textContent = sizeLabel(s.receiver.size);
  }
}

$('save').addEventListener('click', async () => {
  try {
    render(await api('PUT', API, { name: $('name').value, size: $('size').value }));
    showMsg($('msg'), 'Saved.', 'ok');
  } catch (err) {
    showMsg($('msg'), err.message);
  }
});

api('GET', API).then(render).catch((e) => {
  document.querySelector('main').replaceChildren(el('p', { textContent: e.message }));
});
// Refresh the result when the organizer runs the draw.
setInterval(() => api('GET', API).then((s) => { if (s.drawn) { render(s); } }).catch(() => {}), 60000);
