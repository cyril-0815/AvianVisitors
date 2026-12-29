#!/usr/bin/env node
'use strict';

/* ?view=today: the sheet for the screen in the picture frame. The layout
   rule is a pure function fenced in apt.js and lifted out here; the query
   is lifted out of the API and run against a real SQLite database when
   this node has one. */

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const repo = path.join(__dirname, '..');
const read = (...p) => fs.readFileSync(path.join(repo, ...p), 'utf8').replace(/\r\n/g, '\n');
const apt = read('avian', 'frontend', 'apt.js');
const api = read('avian', 'api', 'birdnet-api.php');

/* ---- the grid fills a fixed area, whatever the number of birds ---- */
const from = apt.indexOf('// >>> today-grid');
const to = apt.indexOf('// <<< today-grid');
assert(from !== -1 && to > from, 'apt.js still fences todayGrid()');
const box = {};
vm.runInNewContext(apt.slice(from, to), box);
let last = Infinity;
for (let n = 1; n <= 60; n++) {
  const g = box.todayGrid(n, 990, 610, 1);
  assert(g.cols * g.rows >= n, n + ' birds all get a cell');
  assert(g.cellW * g.cols <= 990.001 && g.cellH * g.rows <= 610.001, n + ' birds stay inside the area');
  assert(g.pic > 0 && g.pic + g.font * 3.4 <= g.cellH, n + ' birds: picture and text fit the cell');
  assert(g.size <= last + 1e-9, 'one bird more never makes the birds larger (' + n + ')');
  last = g.size;
}
assert.strictEqual(box.todayGrid(2, 990, 610, 1).cols, 2, 'two birds stand side by side');
assert.strictEqual(box.todayGrid(8, 990, 610, 1).cols, 4, 'eight birds stand in two rows of four');

/* ---- the day starts at 00:00, not 24 hours ago ---- */
const caseFrom = api.indexOf("case 'today'");
assert(caseFrom !== -1, 'the API serves action=today');
const body = api.slice(caseFrom, api.indexOf("case 'windowcounts'", caseFrom));
assert(body.indexOf('windowClause') === -1, 'action=today does not use a rolling window');
const sql = body.slice(body.indexOf('"SELECT'), body.indexOf('[\':d\''))
  .match(/"([^"]*)"/g).map((s) => s.slice(1, -1)).join('');
let DatabaseSync = null;
try { ({ DatabaseSync } = require('node:sqlite')); } catch (e) { /* older node */ }
if (DatabaseSync) {
  const db = new DatabaseSync(':memory:');
  db.exec('CREATE TABLE detections (Date TEXT, Time TEXT, Sci_Name TEXT, Com_Name TEXT)');
  const put = db.prepare('INSERT INTO detections VALUES (?, ?, ?, ?)');
  [['2026-12-28', '23:59:59', 'Strix aluco'], ['2026-12-28', '18:00:00', 'Pica pica'],
    ['2026-12-29', '00:00:00', 'Corvus corax'], ['2026-12-29', '08:10:00', 'Pica pica'],
    ['2026-12-29', '09:30:00', 'Pica pica'], ['2026-12-29', '09:00:00', 'Parus major']]
    .forEach((r) => put.run(r[0], r[1], r[2], r[2]));
  const out = db.prepare(sql).all({ ':d': '2026-12-29' }).map((r) => [r.sci, r.n, r.last_seen.slice(11, 16)]);
  assert.deepStrictEqual(out, [['Pica pica', 2, '09:30'], ['Parus major', 1, '09:00'], ['Corvus corax', 1, '00:00']],
    'only the calendar day counts, latest bird first');
}

/* ---- wiring ---- */
assert(/if \(TODAY_VIEW\) return refreshToday\(\);/.test(apt), 'the poll fetches the today sheet only');
assert(/qsParam\('safetop'\)/.test(apt), 'apt.js reads ?safetop=');
process.stdout.write('today view: ok\n');
