'use strict';

const crypto = require('node:crypto');

function shuffle(items) {
  const a = items.slice();
  for (let i = a.length - 1; i > 0; i--) {
    const j = crypto.randomInt(i + 1);
    [a[i], a[j]] = [a[j], a[i]];
  }
  return a;
}

/**
 * Pair every person with exactly one receiver outside their own group.
 * Everybody gives once and receives once. Returns { giverId: receiverId }.
 * Throws an Error with a human readable message when no pairing exists.
 */
function drawNames(people) {
  if (people.length < 2) {
    throw new Error('Need at least two people to draw.');
  }
  const counts = new Map();
  for (const p of people) {
    counts.set(p.groupId, (counts.get(p.groupId) || 0) + 1);
  }
  for (const [groupId, n] of counts) {
    if (n * 2 > people.length) {
      const name = people.find((p) => p.groupId === groupId);
      throw new Error(
        `Group "${name ? name.groupName || groupId : groupId}" has ${n} of ${people.length} people. ` +
          'No group may be more than half of everyone, or its members would have to draw each other.'
      );
    }
  }

  // Most constrained givers first (largest groups), receivers tried in random order.
  const givers = shuffle(people).sort((a, b) => counts.get(b.groupId) - counts.get(a.groupId));
  const taken = new Set();
  const result = {};

  function place(i) {
    if (i === givers.length) {
      return true;
    }
    const giver = givers[i];
    for (const receiver of shuffle(people)) {
      if (receiver.groupId === giver.groupId || taken.has(receiver.id)) {
        continue;
      }
      taken.add(receiver.id);
      result[giver.id] = receiver.id;
      if (place(i + 1)) {
        return true;
      }
      taken.delete(receiver.id);
      delete result[giver.id];
    }
    return false;
  }

  if (!place(0)) {
    throw new Error('No valid pairing exists with these groups.');
  }
  return result;
}

module.exports = { drawNames };
