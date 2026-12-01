// @ts-check
/**
 * Atlas ivc-vis-r43 durable pin — cardless_form_table_hidden_mobile.
 * _shared/check-shell page-patterns forced `min-width: max-content` on
 * every wrapped table ≥769px, freezing tables at intrinsic width: the
 * items table measured 1197px inside a 942px wrap @1280 — the Edit
 * column lived behind horizontal scroll at rest (DS: row actions paint
 * without sideways scrolling; scroll stays only as last resort when
 * summed column min-contents genuinely exceed the card).
 *
 * Pin: every populated .iv-table-wrap keeps scrollWidth <= clientWidth
 * AND every actions cell bbox inside the wrap at 1024/1280/1440 — items
 * (own API fixture, deleted in afterAll) plus spot-checks on the other
 * JS-rendered list surfaces (movements, locations, people).
 */
import { test, expect } from '@playwright/test'
import { credsFromEnv, login } from './helpers/auth.mjs'

const BASE = (process.env.NC_BASE_URL || 'http://localhost:8081').replace(/\/$/, '')
const ITEMS_URL = '/apps/inventorycheck/items'
const RUN = `atlasfit-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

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

async function measureWraps(page) {
	return page.evaluate(() => {
		const out = []
		for (const wrap of document.querySelectorAll('.iv-table-wrap')) {
			const table = wrap.querySelector('table')
			if (!table) continue
			const wrapR = wrap.getBoundingClientRect()
			const outside = [...table.querySelectorAll('td.actions-cell, td.iv-table-actions-col')]
				.filter((td) => td.getBoundingClientRect().right > wrapR.right + 1).length
			out.push({
				overflow: wrap.scrollWidth - wrap.clientWidth,
				outside,
			})
		}
		return out
	})
}

function expectAllFit(measures, label) {
	expect(measures.length, `${label}: at least one rendered table wrap`).toBeGreaterThan(0)
	for (const [i, m] of measures.entries()) {
		expect(m.overflow, `${label} wrap#${i} scrolls past clientWidth`).toBeLessThanOrEqual(1)
		expect(m.outside, `${label} wrap#${i} actions clipped past wrap`).toBe(0)
	}
}

test.describe('list-table actions fit — wraps never hide actions at rest', () => {
	test.skip(!process.env.NC_ADMIN_USER, 'Requires NC_ADMIN_USER / NC_ADMIN_PASS')

	let itemId = null

	test.afterAll(async ({ browser }) => {
		if (itemId == null) return
		const ctx = await browser.newContext({ storageState: process.env.E2E_STORAGE_STATE || 'tests/e2e/.auth/user.json' })
		const pg = await ctx.newPage()
		try {
			await pg.goto(`${BASE}/apps/inventorycheck/items`, { waitUntil: 'domcontentloaded' })
			await api(pg, 'DELETE', `/api/items/${itemId}`)
		} finally {
			await ctx.close()
		}
	})

	test('items table: actions column inside wrap at 1024/1280/1440', async ({ page }) => {
		await login(page, credsFromEnv('ADMIN'))
		await page.goto(ITEMS_URL, { waitUntil: 'domcontentloaded' })
		const created = await api(page, 'POST', '/api/items', {
			sku: `SKU-${RUN}`.slice(0, 64),
			name: `Actions-fit ${RUN}`,
			uom: 'pcs',
		})
		expect([200, 201], 'item fixture creates').toContain(created.status)
		itemId = created.json?.id ?? created.json?.item?.id
		expect(itemId, 'fixture id').toBeTruthy()

		for (const w of [1024, 1280, 1440]) {
			await page.setViewportSize({ width: w, height: 900 })
			await page.reload({ waitUntil: 'domcontentloaded' })
			await expect(page.locator('#iv-page-root table').first()).toBeVisible({ timeout: 30_000 })
			await page.waitForTimeout(250)
			expectAllFit(await measureWraps(page), `items@${w}`)
		}
	})

	for (const slug of ['movements', 'locations', 'people']) {
		test(`${slug} list surface: populated wraps keep actions inside @1280`, async ({ page }) => {
			await login(page, credsFromEnv('ADMIN'))
			await page.setViewportSize({ width: 1280, height: 900 })
			await page.goto(`/apps/inventorycheck/${slug}`, { waitUntil: 'domcontentloaded' })
			const has = await page.locator('#iv-page-root table').first().isVisible({ timeout: 15_000 }).catch(() => false)
			test.skip(!has, `${slug} renders no table (empty state) — nothing to measure`)
			await page.waitForTimeout(250)
			expectAllFit(await measureWraps(page), `${slug}@1280`)
		})
	}
})
