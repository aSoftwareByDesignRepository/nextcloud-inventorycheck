/**
 * Regression: the locations list must actually render.
 *
 * 4d6bd8f renamed `if (!res.data.length)` to `if (!rows.length)` in the
 * locations loader without binding `rows`. The ReferenceError was thrown
 * inside the loader's own `.then` and swallowed by its `.catch`, so the page
 * painted "Could not load this page" / "rows is not defined" instead of the
 * list. Source-level regex contracts cannot see that; this executes app.js
 * in jsdom and asserts the rendered DOM.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { JSDOM } from 'jsdom';

const appRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const appJs = readFileSync(path.join(appRoot, 'js/app.js'), 'utf8');

const SHELL = `<!doctype html><html><head data-requesttoken="test-token"></head><body>
<div id="app-content"
	data-iv-page="locations"
	data-iv-urls='{"api":{"locations":"/index.php/apps/inventorycheck/api/locations"},"pages":{"locations":"/index.php/apps/inventorycheck/locations"}}'>
	<div id="iv-page-actions"></div>
	<div id="iv-page-root" aria-busy="true"></div>
</div>
<div id="iv-toast-region"></div>
<div id="iv-live-region"></div>
<div id="iv-alert-region"></div>
</body></html>`;

function mountLocations(fetchImpl) {
	const dom = new JSDOM(SHELL, {
		url: 'https://inventorycheck.test/apps/inventorycheck/locations',
		runScripts: 'outside-only',
		pretendToBeVisual: true,
	});
	dom.window.fetch = fetchImpl;
	dom.window.eval(appJs);
	return dom;
}

function jsonResponse(payload) {
	return Promise.resolve({
		ok: true,
		status: 200,
		json: () => Promise.resolve(payload),
	});
}

async function waitFor(dom, predicate, label) {
	const deadline = Date.now() + 3000;
	while (Date.now() < deadline) {
		const found = predicate(dom.window.document);
		if (found) return found;
		await new Promise((resolve) => dom.window.setTimeout(resolve, 10));
	}
	assert.fail(`timed out waiting for ${label}`);
}

test('locations list renders API rows instead of the load-error panel', async () => {
	const calls = [];
	const dom = mountLocations((url) => {
		calls.push(String(url));
		return jsonResponse({
			data: [
				{ id: 7, name: 'Main warehouse', code: 'MAIN', kind: 'warehouse', parentId: null, active: true },
			],
		});
	});
	try {
		const doc = dom.window.document;
		const row = await waitFor(dom, (d) => d.querySelector('#iv-locations-list table tbody tr'), 'locations table row');
		assert.match(row.textContent, /Main warehouse/);
		const listText = doc.querySelector('#iv-locations-list').textContent;
		assert.doesNotMatch(listText, /Could not load this page/, 'list must not fall into the error panel');
		assert.doesNotMatch(listText, /rows is not defined/, 'ReferenceError must not leak as load failure');
		assert.equal(calls.length, 1, 'locations list must issue exactly one list request');
	} finally {
		dom.window.close();
	}
});

test('locations empty response renders the empty state, not an error', async () => {
	const dom = mountLocations(() => jsonResponse({ data: [] }));
	try {
		await waitFor(dom, (d) => d.querySelector('#iv-locations-list .iv-empty'), 'locations empty state');
		const listText = dom.window.document.querySelector('#iv-locations-list').textContent;
		assert.match(listText, /No locations yet/);
		assert.doesNotMatch(listText, /Could not load this page/);
	} finally {
		dom.window.close();
	}
});
