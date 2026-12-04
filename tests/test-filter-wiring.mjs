/**
 * Every filter chip's checkbox re-filters the guide when it changes.
 *
 * The chips in the filter bar flip a hidden checkbox and fire `input` on it.
 * The guide only re-filters for checkboxes listed in `inputsToWatch` in
 * rivian-tires.js. The Saved chip was never listed (2.14.0 to 2.18.4), so
 * tapping it lit the chip and left every tire on screen. This pins the two
 * lists together.
 *
 * Run with:  node tests/test-filter-wiring.mjs
 * Exit code 0 = all tests passed, 1 = one or more failures.
 */

import { readFileSync } from 'node:fs';

const root = new URL('..', import.meta.url);
const template = readFileSync(new URL('frontend/templates/tire-guide.php', root), 'utf8');
const script = readFileSync(new URL('frontend/js/rivian-tires.js', root), 'utf8');

const checkboxes = [...template.matchAll(/<input[^>]*type="checkbox"[^>]*id="([^"]+)"[^>]*class="rtg-fcheckbox"/g)].map(m => m[1]);
const watchedBlock = (script.match(/const inputsToWatch = \[([\s\S]*?)\];/) || [])[1] || '';
const watched = new Set([...watchedBlock.matchAll(/id:\s*"([^"]+)"/g)].map(m => m[1]));

let failed = 0;
if (checkboxes.length === 0) {
  console.error('FAIL: no filter checkboxes found in the template');
  failed++;
}
for (const id of checkboxes) {
  if (watched.has(id)) {
    console.log(`ok   ${id} re-filters the guide`);
  } else {
    console.error(`FAIL ${id} is a filter chip but rivian-tires.js does not listen to it`);
    failed++;
  }
}
if (failed) process.exit(1);
console.log(`\n${checkboxes.length} filter checkboxes wired.`);
