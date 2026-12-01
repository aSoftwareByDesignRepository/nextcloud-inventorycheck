// @ts-check
/**
 * Atlas ivc-vis-r43 probe (one-shot): cardless_form_table_hidden_mobile.
 * Agent token table + items table pushed their actions column behind
 * horizontal scroll at rest — measured 792>620 and 1197>942 @1280px.
 * Post-heal assert: every populated wrap keeps scrollWidth<=clientWidth
 * AND each actions cell bbox inside the wrap at 1024/1280/1440, with a
 * 375px card-mode sanity shot.
 *
 * Run: node tests/e2e/_atlas_table_fit_probe.mjs
 * Requires: tests/e2e/.auth/user.json, NC_ADMIN_USER/PASS not needed —
 * uses session requesttoken for API fixtures.
 */
import { chromium } from 'playwright'
import { execSync } from 'child_process'
import { mkdirSync } from 'fs'
import { resolve, dirname } from 'path'
import { fileURLToPath } from 'url'

const BASE = process.env.NC_BASE_URL || 'http://localhost:8081'
const TAG = `atlas-fit-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`
const APP_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const CRAFT = resolve(APP_ROOT, '../../../.cursor/atlas-farm-v3/artifacts/inventorycheck/craft/web')
const AUTH = resolve(APP_ROOT, 'tests/e2e/.auth/user.json')
const SEAT_TAG = 'iv-fit-probe'

function db(sql) {
	return execSync(
		`docker exec nextcloud-mariadb mariadb -u nextcloud -pnextcloud_password nextcloud -N -e "${sql}"`,
		{ encoding: 'utf8' },
	).trim()
}

async function api(page, method, path, body) {
	const { rt, url } = await page.evaluate((p) => ({
		rt: window.OC?.requestToken || '',
		url: window.OC?.generateUrl ? window.OC.generateUrl(`/apps/inventorycheck${p}`) : `/index.php/apps/inventorycheck${p}`,
	}), path)
	const res = await page.request.fetch(url.startsWith('http') ? url : `${BASE}${url}`, {
		method,
		headers: { requesttoken: rt, 'Content-Type': 'application/json' },
		data: body,
	})
	return { status: res.status(), json: await res.json().catch(() => ({})) }
}

async function measure(page) {
	return page.evaluate(() => {
		const out = []
		for (const wrap of document.querySelectorAll('.iv-table-wrap, .iv-agent-tablewrap')) {
			const table = wrap.querySelector('table')
			if (!table) continue
			const wr = wrap.getBoundingClientRect()
			const tr = table.getBoundingClientRect()
			const cells = []
			for (const td of table.querySelectorAll('td.iv-row-actions, td.actions-cell')) {
				const r = td.getBoundingClientRect()
				cells.push({ left: Math.round(r.left), right: Math.round(r.right) })
			}
			// meta_pill_overlap (ivc-vis-r44): a nowrap badge wider than its
			// clamped td paints over the neighbour column — wrap.scrollWidth
			// is blind to intra-table glyph collisions, so every scope pill's
			// bbox must stay inside its own cell's bbox.
			let pillsOutside = 0
			let pillCells = 0
			for (const td of table.querySelectorAll('td.iv-agent-scopes-cell')) {
				const tdr = td.getBoundingClientRect()
				pillCells++
				for (const pill of td.querySelectorAll('.iv-agent-scope')) {
					const pr = pill.getBoundingClientRect()
					if (pr.right > tdr.right + 1 || pr.left < tdr.left - 1) pillsOutside++
				}
			}
			out.push({
				id: table.id || table.className,
				wrapCW: wrap.clientWidth,
				wrapSW: wrap.scrollWidth,
				tableW: Math.round(tr.width),
				overflow: wrap.scrollWidth - wrap.clientWidth,
				actionsOutside: cells.filter((c) => c.right > wr.right + 1).length,
				actionsCells: cells.length,
				pillsOutside,
				pillCells,
			})
		}
		return out
	})
}

const browser = await chromium.launch({ headless: true })
const context = await browser.newContext({ storageState: AUTH, viewport: { width: 1280, height: 900 } })
const page = await context.newPage()
const result = { tag: TAG, legs: {} }

try {
	// seat gate for session mint
	if (!db("SELECT id FROM oc_iv_mobile_seats WHERE uid='iv_atlas'")) {
		db(`INSERT INTO oc_iv_mobile_seats (uid,assigned_at,assigned_by) VALUES ('iv_atlas',UNIX_TIMESTAMP(),'${SEAT_TAG}')`)
	}

	// ── agent table fixture ─────────────────────────────────────────
	await page.goto(`${BASE}/apps/inventorycheck/settings/agent`, { waitUntil: 'domcontentloaded' })
	await page.locator('#iv-agent-access').waitFor({ state: 'visible', timeout: 30000 })
	const mint = await api(page, 'POST', '/agent/v1/tokens', { label: `${TAG}-tok`, preset: 'act' })
	result.legs.agent_mint = mint.status
	if (mint.status !== 201) result.legs.agent_mint_body = JSON.stringify(mint.json).slice(0, 400)
	await page.reload({ waitUntil: 'domcontentloaded' })
	await page.locator('#iv-agent-tbody tr').first().waitFor({ state: 'visible', timeout: 20000 })

	for (const w of [1024, 1280, 1440]) {
		await page.setViewportSize({ width: w, height: 900 })
		await page.waitForTimeout(350)
		result.legs[`agent@${w}`] = await measure(page)
	}

	mkdirSync(CRAFT, { recursive: true })
	const ts = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z')
	await page.setViewportSize({ width: 1280, height: 900 })
	await page.waitForTimeout(200)
	await page.locator('.iv-agent-tablewrap').first().screenshot({ path: `${CRAFT}/iv-agent-table-fit-1280-${ts}.png` })
	await page.screenshot({ path: `${CRAFT}/iv-agent-page-1280-${ts}.png` })
	await page.setViewportSize({ width: 375, height: 800 })
	await page.waitForTimeout(350)
	result.legs['agent@375'] = await measure(page)
	await page.locator('.iv-agent-tablewrap').first().screenshot({ path: `${CRAFT}/iv-agent-table-cards-375-${ts}.png` })

	// ── items table fixture ─────────────────────────────────────────
	const item = await api(page, 'POST', '/api/items', { sku: `SKU-${TAG}`, name: `Fit probe ${TAG}`, uom: 'pcs' })
	result.legs.item_create = item.status
	if (item.status !== 201 && item.status !== 200) result.legs.item_body = JSON.stringify(item.json).slice(0, 400)
	const itemId = item.json?.id ?? item.json?.item?.id
	result.itemId = itemId

	for (const w of [1024, 1280, 1440]) {
		await page.setViewportSize({ width: w, height: 900 })
		await page.goto(`${BASE}/apps/inventorycheck/items`, { waitUntil: 'domcontentloaded' })
		await page.locator('#iv-page-root table').first().waitFor({ state: 'visible', timeout: 30000 })
		await page.waitForTimeout(350)
		result.legs[`items@${w}`] = await measure(page)
	}
	await page.setViewportSize({ width: 1280, height: 900 })
	await page.goto(`${BASE}/apps/inventorycheck/items`, { waitUntil: 'domcontentloaded' })
	await page.locator('#iv-page-root table').first().waitFor({ state: 'visible', timeout: 30000 })
	await page.waitForTimeout(200)
	await page.screenshot({ path: `${CRAFT}/iv-items-table-fit-1280-${ts}.png` })
	await page.locator('.iv-table-wrap').first().screenshot({ path: `${CRAFT}/iv-items-table-el-1280-${ts}.png` })

	// spot-check other list surfaces
	for (const [slug, sel] of [['movements', 'table'], ['locations', 'table'], ['people', 'table']]) {
		await page.goto(`${BASE}/apps/inventorycheck/${slug}`, { waitUntil: 'domcontentloaded' })
		const has = await page.locator(`#iv-page-root ${sel}`).first().isVisible({ timeout: 15000 }).catch(() => false)
		if (has) {
			await page.waitForTimeout(250)
			result.legs[`${slug}@1280`] = await measure(page)
		} else {
			result.legs[`${slug}@1280`] = 'no table rendered (empty state)'
		}
	}

	if (itemId) {
		const del = await api(page, 'DELETE', `/api/items/${itemId}`)
		result.legs.item_delete = del.status
	}
} finally {
	try {
		db(`DELETE FROM oc_iv_agent_tokens WHERE label LIKE '${TAG}%'`)
		db(`DELETE FROM oc_iv_mobile_seats WHERE assigned_by='${SEAT_TAG}'`)
	} catch { /* best-effort */ }
	await browser.close()
}

let bad = 0
for (const [leg, rows] of Object.entries(result.legs)) {
	if (!Array.isArray(rows)) continue
	for (const r of rows) {
		if (r.overflow > 1 || r.actionsOutside > 0 || r.pillsOutside > 0) {
			bad++
			console.log(`FAIL ${leg}: ${JSON.stringify(r)}`)
		}
	}
}
result.pass = bad === 0 && result.legs.agent_mint === 201
console.log(JSON.stringify(result, null, 2))
process.exit(result.pass ? 0 : 1)
