'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { drawNames } = require('../lib/draw');

function make(groups) {
  const people = [];
  Object.entries(groups).forEach(([g, n]) => {
    for (let i = 0; i < n; i++) {
      people.push({ id: `${g}${i}`, groupId: g });
    }
  });
  return people;
}

function check(people, result) {
  const byId = Object.fromEntries(people.map((p) => [p.id, p]));
  assert.equal(Object.keys(result).length, people.length);
  assert.equal(new Set(Object.values(result)).size, people.length, 'each person received exactly once');
  for (const [giver, receiver] of Object.entries(result)) {
    assert.notEqual(byId[giver].groupId, byId[receiver].groupId, `${giver} drew own group`);
  }
}

test('everyone gives and receives once and never draws their own group', () => {
  for (const shape of [{ a: 1, b: 1 }, { a: 3, b: 3 }, { a: 4, b: 3, c: 2, d: 1 }, { a: 5, b: 5, c: 5, d: 5, e: 1 }]) {
    for (let run = 0; run < 50; run++) {
      const people = make(shape);
      check(people, drawNames(people));
    }
  }
});

test('singleton groups behave like a plain exchange without self draws', () => {
  const people = make({ a: 1, b: 1, c: 1, d: 1, e: 1 });
  for (let run = 0; run < 100; run++) {
    check(people, drawNames(people));
  }
});

test('rejects when a group is more than half of everyone', () => {
  assert.throws(() => drawNames(make({ a: 4, b: 3 })), /more than half/);
});

test('rejects fewer than two people', () => {
  assert.throws(() => drawNames(make({ a: 1 })), /at least two/);
});

test('results vary between runs', () => {
  const people = make({ a: 3, b: 3, c: 3 });
  const seen = new Set();
  for (let i = 0; i < 30; i++) {
    seen.add(JSON.stringify(drawNames(people)));
  }
  assert.ok(seen.size > 1);
});
