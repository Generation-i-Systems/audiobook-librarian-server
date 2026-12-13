'use strict';

const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { DatabaseSync } = require('node:sqlite');

const SIZES = ['YS', 'YM', 'YL', 'S', 'M', 'L', 'XL', '2XL', '3XL', '4XL'];

const SCHEMA = `
CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS groups (
  id TEXT PRIMARY KEY,
  name TEXT NOT NULL UNIQUE COLLATE NOCASE
);
CREATE TABLE IF NOT EXISTS people (
  id TEXT PRIMARY KEY,
  token TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL UNIQUE COLLATE NOCASE,
  size TEXT NOT NULL,
  group_id TEXT NOT NULL REFERENCES groups(id),
  registered_by TEXT NOT NULL,
  created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS draws (id INTEGER PRIMARY KEY CHECK (id = 1), drawn_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS assignments (
  giver_id TEXT PRIMARY KEY REFERENCES people(id),
  receiver_id TEXT NOT NULL UNIQUE REFERENCES people(id)
);
`;

const DEFAULTS = { title: 'Family T-Shirt Exchange', info: '', open: '1' };

class Store {
  /** @param {string} file path to the SQLite file, or ':memory:' */
  constructor(file) {
    if (file !== ':memory:') {
      fs.mkdirSync(path.dirname(file), { recursive: true });
    }
    this.db = new DatabaseSync(file);
    this.db.exec('PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
    this.db.exec(SCHEMA);
    const seed = this.db.prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)');
    for (const [k, v] of Object.entries(DEFAULTS)) {
      seed.run(k, v);
    }
  }

  close() {
    this.db.close();
  }

  static id() {
    return crypto.randomBytes(6).toString('hex');
  }

  static token() {
    return crypto.randomBytes(16).toString('base64url');
  }

  static clean(value, max) {
    return String(value == null ? '' : value)
      .replace(/[\u0000-\u001f\u007f]/g, ' ')
      .replace(/\s+/g, ' ')
      .trim()
      .slice(0, max);
  }

  transaction(fn) {
    this.db.exec('BEGIN IMMEDIATE');
    try {
      const out = fn();
      this.db.exec('COMMIT');
      return out;
    } catch (err) {
      this.db.exec('ROLLBACK');
      throw err;
    }
  }

  settings() {
    const s = {};
    for (const r of this.db.prepare('SELECT key, value FROM settings').all()) {
      s[r.key] = r.value;
    }
    return { title: s.title, info: s.info, open: s.open === '1' };
  }

  groups() {
    return this.db.prepare('SELECT id, name FROM groups ORDER BY name').all().map((g) => ({ ...g }));
  }

  group(id) {
    const g = this.db.prepare('SELECT id, name FROM groups WHERE id = ?').get(id);
    return g ? { ...g } : null;
  }

  static person(r) {
    return r
      ? {
          id: r.id,
          token: r.token,
          name: r.name,
          size: r.size,
          groupId: r.group_id,
          registeredBy: r.registered_by,
          createdAt: r.created_at,
        }
      : null;
  }

  people() {
    return this.db.prepare('SELECT * FROM people ORDER BY name').all().map(Store.person);
  }

  person(id) {
    return Store.person(this.db.prepare('SELECT * FROM people WHERE id = ?').get(id));
  }

  personByToken(token) {
    return Store.person(this.db.prepare('SELECT * FROM people WHERE token = ?').get(String(token)));
  }

  /** { drawnAt, assignments: {giverId: receiverId} } or null. */
  draw() {
    const d = this.db.prepare('SELECT drawn_at FROM draws WHERE id = 1').get();
    if (!d) {
      return null;
    }
    const assignments = {};
    for (const r of this.db.prepare('SELECT giver_id, receiver_id FROM assignments').all()) {
      assignments[r.giver_id] = r.receiver_id;
    }
    return { at: d.drawn_at, assignments };
  }

  /** Find a group by (case-insensitive) name, or create it. */
  groupByName(name) {
    const clean = Store.clean(name, 60);
    if (!clean) {
      throw new Error('Family group is required.');
    }
    const found = this.db.prepare('SELECT id, name FROM groups WHERE name = ?').get(clean);
    if (found) {
      return { ...found };
    }
    const g = { id: Store.id(), name: clean };
    this.db.prepare('INSERT INTO groups (id, name) VALUES (?, ?)').run(g.id, g.name);
    return g;
  }

  nameTaken(name, exceptId = '') {
    return Boolean(this.db.prepare('SELECT 1 FROM people WHERE name = ? AND id != ?').get(name, exceptId));
  }

  addPerson({ name, size, groupId, groupName, registeredBy }) {
    return this.transaction(() => {
      if (this.draw()) {
        throw new Error('The names have already been drawn.');
      }
      const clean = Store.clean(name, 80);
      if (!clean) {
        throw new Error('Name is required.');
      }
      if (!SIZES.includes(size)) {
        throw new Error('Choose a shirt size.');
      }
      if (this.nameTaken(clean)) {
        throw new Error(`${clean} is already registered.`);
      }
      const group = groupId ? this.group(groupId) : this.groupByName(groupName);
      if (!group) {
        throw new Error('Unknown family group.');
      }
      const person = {
        id: Store.id(),
        token: Store.token(),
        name: clean,
        size,
        groupId: group.id,
        registeredBy,
        createdAt: new Date().toISOString(),
      };
      this.db
        .prepare('INSERT INTO people (id, token, name, size, group_id, registered_by, created_at) VALUES (?,?,?,?,?,?,?)')
        .run(person.id, person.token, person.name, person.size, person.groupId, registeredBy, person.createdAt);
      return person;
    });
  }

  /** Name and size may change after the draw; the group only before it. */
  updatePerson(id, { name, size, groupId, groupName }) {
    return this.transaction(() => {
      const p = this.person(id);
      if (!p) {
        throw new Error('Person not found.');
      }
      if (name !== undefined) {
        const clean = Store.clean(name, 80);
        if (!clean) {
          throw new Error('Name is required.');
        }
        if (this.nameTaken(clean, id)) {
          throw new Error(`${clean} is already registered.`);
        }
        p.name = clean;
      }
      if (size !== undefined) {
        if (!SIZES.includes(size)) {
          throw new Error('Choose a shirt size.');
        }
        p.size = size;
      }
      if (groupId !== undefined || groupName !== undefined) {
        if (this.draw()) {
          throw new Error('Reset the draw before moving someone to another group.');
        }
        const g = groupId ? this.group(groupId) : this.groupByName(groupName);
        if (!g) {
          throw new Error('Unknown family group.');
        }
        p.groupId = g.id;
      }
      this.db.prepare('UPDATE people SET name = ?, size = ?, group_id = ? WHERE id = ?').run(p.name, p.size, p.groupId, id);
      this.pruneGroups();
      return p;
    });
  }

  removePerson(id) {
    this.transaction(() => {
      if (this.draw()) {
        throw new Error('Reset the draw before removing someone.');
      }
      const r = this.db.prepare('DELETE FROM people WHERE id = ?').run(id);
      if (Number(r.changes) === 0) {
        throw new Error('Person not found.');
      }
      this.pruneGroups();
    });
  }

  pruneGroups() {
    this.db.exec('DELETE FROM groups WHERE id NOT IN (SELECT DISTINCT group_id FROM people)');
  }

  renameGroup(id, name) {
    const clean = Store.clean(name, 60);
    if (!this.group(id) || !clean) {
      throw new Error('Group not found or name empty.');
    }
    if (this.db.prepare('SELECT 1 FROM groups WHERE name = ? AND id != ?').get(clean, id)) {
      throw new Error('A group with that name exists. Move people instead.');
    }
    this.db.prepare('UPDATE groups SET name = ? WHERE id = ?').run(clean, id);
  }

  setDraw(assignments) {
    this.transaction(() => {
      if (this.draw()) {
        throw new Error('Already drawn.');
      }
      this.db.prepare('INSERT INTO draws (id, drawn_at) VALUES (1, ?)').run(new Date().toISOString());
      const ins = this.db.prepare('INSERT INTO assignments (giver_id, receiver_id) VALUES (?, ?)');
      for (const [giver, receiver] of Object.entries(assignments)) {
        ins.run(giver, receiver);
      }
    });
  }

  resetDraw() {
    this.transaction(() => {
      this.db.exec('DELETE FROM assignments; DELETE FROM draws;');
    });
  }

  updateSettings({ title, info, open }) {
    const set = this.db.prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    if (title !== undefined) {
      set.run('title', Store.clean(title, 100) || this.settings().title);
    }
    if (info !== undefined) {
      set.run('info', String(info).slice(0, 1000));
    }
    if (open !== undefined) {
      set.run('open', open ? '1' : '0');
    }
  }
}

module.exports = { Store, SIZES };
