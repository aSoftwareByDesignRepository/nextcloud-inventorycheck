import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const appJs = readFileSync(new URL('../../js/app.js', import.meta.url), 'utf8');

test('AC-10/NN-08: repair filter button is deferred out of the DOM until meta', () => {
	// The factory stores the button but does not hand it to el() — the items
	// filter panel must stay footprint-free on installs without flagged items.
	assert.match(appJs, /repairToggleBtn = repairBtn;[\s\S]{0,240}return null;/);
});

test('AC-10: load() inserts/removes the option from the server meta', () => {
	assert.match(appJs, /iv-items-filter-panel/);
	assert.match(appJs, /res\.hasRepairFlagged/);
	assert.match(appJs, /repairToggleBtn\.isConnected/);
	assert.match(appJs, /repairToggleBtn\.remove\(\)/);
	assert.match(appJs, /needsRepairOnly = false;/);
});

test('AC-10: filter applies client-side over loaded rows only when toggled', () => {
	assert.match(appJs, /rows = rows\.filter\(function \(r\) \{ return Number\(r\.repairQty \|\| 0\) > 0; \}\);/);
});

test('AC-21: repair note renders via text nodes, never innerHTML', () => {
	// Banner + dialogs compose user-controlled values into text: slots.
	assert.match(appJs, /text: tr\('\{qty\} flagged for repair\./);
	assert.match(appJs, /text: tr\('Currently flagged: \{qty\}'/);
	assert.doesNotMatch(appJs, /innerHTML[^;\n]*(repairNote|damageNote)/);
});

test('AC-13/AC-14: checkout warn exists only when flagged, submit unchanged', () => {
	assert.match(appJs, /if \(item && item\.needsRepair\) \{[\s\S]{0,320}flagged needs repair — still lendable/);
	assert.doesNotMatch(appJs, /needsRepair[\s\S]{0,120}disabled\s*=\s*true/);
});

test('FM-04: non-OK checkin toast names the consequence', () => {
	assert.match(appJs, /Checked in — item flagged needs repair\./);
});

test('AC-12: loan condition column collapses defaults to an em dash', () => {
	assert.match(appJs, /\{ key: 'condition', label: tr\('Condition'\)/);
	assert.match(appJs, /if \(outIsDefault && inIsDefault && !hasNote\) return '—';/);
});

test('AC-12/MH-09: condition values render localized labels, never raw enum codes', () => {
	assert.match(appJs, /conditionLabels = \{ ok: tr\('OK'\), used: tr\('Used'\), defect: tr\('Defect'\), damaged: tr\('Damaged'\) \}/);
	assert.match(appJs, /conditionLabel\(inn\)/);
	// Damage-note marker carries a screen-reader text explanation (never symbol-only).
	assert.match(appJs, /className: 'iv-sr-only', text: ' \(' \+ tr\('Damage note'\)/);
});

test('AC-7/AC-20: repair dialogs keep field errors inline and stay open', () => {
	assert.match(appJs, /repair_qty_exceeded: tr\('You cannot mark more units as repaired/);
	const dialogs = appJs.split('applyFieldErrors(body, err.details, err.message)').length - 1;
	assert.ok(dialogs >= 5, `expected field-error handling in repair + sibling dialogs, saw ${dialogs}`);
	assert.match(appJs, /if \(!applyFieldErrors\(body, err\.details, err\.message\)\) toast\(err\.message, true\);\s+return false;/);
});
