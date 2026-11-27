const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');

function setup() {
  const element = (name, value = '') => ({
    name, value, defaultValue: value, events: {},
    addEventListener(event, callback) { this.events[event] = callback; },
  });
  const fields = Object.fromEntries(['staff_no', 'name', 'post', 'unit', '_token', 'department'].map((key) => [key, element(key)]));
  fields._token.value = 'csrf-test';
  fields.department.value = 'BGN';
  const status = { textContent: 'Hint' };
  const form = element('form');
  form.elements = { namedItem: (name) => fields[name] };
  form.querySelector = () => status;
  fields.staff_no.form = form;
  const timers = new Map();
  const requests = [];
  let next = 0;
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../public/app.js'), 'utf8'), {
    document: { querySelector: () => null, querySelectorAll: () => [fields.staff_no] },
    setTimeout: (callback) => { timers.set(++next, callback); return next; },
    clearTimeout: (id) => timers.delete(id),
    AbortController, URLSearchParams,
    fetch: (url, options) => new Promise((resolve) => requests.push({ url, options, resolve })),
  });
  return {
    fields, status, form, requests,
    type(value) { fields.staff_no.value = value; fields.staff_no.events.input(); },
    start() { const [id, callback] = timers.entries().next().value; timers.delete(id); return callback(); },
    respond(index, profile) { requests[index].resolve({ ok: true, json: async () => ({ profile }) }); },
  };
}

test('fills saved profile, sends CSRF, clears old automatic fields and keeps manual edits', async () => {
  const h = setup();
  h.type('00123');
  const done = h.start();
  assert.equal(h.requests[0].url, '/kakitangan');
  assert.equal(h.requests[0].options.body.get('_token'), 'csrf-test');
  h.respond(0, { name: 'Nama A', post: 'Pegawai', unit: 'Unit A' });
  await done;
  assert.equal(h.fields.name.value, 'Nama A');
  assert.equal(h.fields.post.value, 'Pegawai');
  h.fields.unit.value = 'Manual';
  h.fields.unit.events.input();
  h.type('456');
  assert.equal(h.fields.name.value, '');
  assert.equal(h.fields.post.value, '');
  assert.equal(h.fields.unit.value, 'Manual');
});

test('discards stale responses and does not overwrite typing during a request', async () => {
  const h = setup();
  h.type('123');
  const first = h.start();
  h.type('456');
  const second = h.start();
  h.fields.name.value = 'Manual';
  h.fields.name.events.input();
  h.respond(1, { name: 'Nama B', post: 'Post B', unit: '' });
  await second;
  h.respond(0, { name: 'Nama A', post: 'Post A', unit: '' });
  await first;
  assert.equal(h.fields.name.value, 'Manual');
  assert.equal(h.fields.post.value, 'Post B');
});

test('unknown numbers allow manual entry; resetting the dialog invalidates pending responses', async () => {
  const h = setup();
  h.type('123');
  const first = h.start();
  h.respond(0, null);
  await first;
  assert.match(h.status.textContent, /Tiada padanan/);
  h.type('456');
  const second = h.start();
  h.form.events.reset();
  h.respond(1, { name: 'Nama A', post: '', unit: '' });
  await second;
  assert.equal(h.fields.name.value, '');
  assert.equal(h.status.textContent, 'Hint');
});
