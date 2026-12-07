// @ts-check
/**
 * Responsive card content geometry regression pin.
 * responsive_card_content_geometry: iv-table--responsive cells must wrap,
 * shrink, and keep badges/children inside their cards at phone widths while
 * desktop action cells remain visible.
 */
import { test, expect } from '@playwright/test'
import { existsSync, mkdirSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { credsFromEnv, ensureLoggedIn } from './helpers/auth.mjs'

const BASE = (process.env.NC_BASE_URL || 'http://localhost:8081').replace(/\/$/, '')
const RUN = `ivgeo${Date.now().toString(36)}${Math.random().toString(36).slice(2, 5)}`
const CRAFT = resolve(dirname(fileURLToPath(import.meta.url)), '../../../../../.cursor/atlas-farm-v3/artifacts/inventorycheck/craft/web')
const creds = credsFromEnv('ADMIN') || credsFromEnv('E2E')
const AUTH_STATE = process.env.E2E_STORAGE_STATE || resolve(dirname(fileURLToPath(import.meta.url)), '.auth/user.json')
const canAuth = Boolean(creds) || existsSync(AUTH_STATE)

function stamp() {
	return new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z')
}

async function settleLayout(page) {
	await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))))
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

async function measureItemRow(row) {
	return row.evaluate((tr) => {
		const wrap = tr.closest('.iv-table-wrap')
		const wrapR = wrap.getBoundingClientRect()
		const rowR = tr.getBoundingClientRect()
		const cells = [...tr.querySelectorAll('td')].map((td) => {
			const r = td.getBoundingClientRect()
			const cs = getComputedStyle(td)
			let childrenOutside = 0
			for (const child of td.children) {
				const cr = child.getBoundingClientRect()
				if (cr.right > r.right + 1 || cr.left < r.left - 1) childrenOutside++
			}
			return {
				left: r.left,
				right: r.right,
				display: cs.display,
				flexWrap: cs.flexWrap,
				minWidth: cs.minWidth,
				whiteSpace: cs.whiteSpace,
				overflowWrap: cs.overflowWrap,
				childrenOutside,
			}
		})
		const badges = [...tr.querySelectorAll('.iv-badge')].map((badge) => {
			const r = badge.getBoundingClientRect()
			const cs = getComputedStyle(badge)
			return {
				left: r.left,
				right: r.right,
				width: r.width,
				whiteSpace: cs.whiteSpace,
				overflowWrap: cs.overflowWrap,
				outsideRow: r.right > rowR.right + 1 || r.left < rowR.left - 1,
			}
		})
		const actions = [...tr.querySelectorAll('td.actions-cell button, td.actions-cell a')].map((el) => {
			const r = el.getBoundingClientRect()
			return { right: r.right, outsideWrap: r.right > wrapR.right + 1 }
		})
		return {
			viewport: window.innerWidth,
			documentOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
			wrapOverflow: wrap.scrollWidth - wrap.clientWidth,
			wrapRight: wrapR.right,
			rowRight: rowR.right,
			rowOutsideWrap: rowR.right > wrapR.right + 1 || rowR.left < wrapR.left - 1,
			cells,
			badges,
			actions,
		}
	})
}

test.describe('atlas responsive geometry', () => {
	test.skip(!canAuth, 'Requires an authenticated storage state or NC_ADMIN_USER / NC_ADMIN_PASS')

	let itemId = null

	test.afterAll(async ({ browser }) => {
		if (itemId == null) return
		const ctx = await browser.newContext({ storageState: AUTH_STATE })
		const page = await ctx.newPage()
		try {
			await page.goto(`${BASE}/apps/inventorycheck/items`, { waitUntil: 'domcontentloaded' })
			await api(page, 'DELETE', `/api/items/${itemId}`)
		} finally {
			await ctx.close()
		}
	})

	test('iv-table responsive cards wrap long text, badges, and actions inside 320-1280px geometry', async ({ page }) => {
		test.setTimeout(120_000)
		await ensureLoggedIn(page, 'ADMIN')
		await page.goto(`${BASE}/apps/inventorycheck/items`, { waitUntil: 'domcontentloaded' })
		const sku = `IVGEO-${RUN}-ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789`.slice(0, 64)
		const name = `Geometry ${RUN} Lagereinheit` + 'X'.repeat(96)
		const created = await api(page, 'POST', '/api/items', { sku, name, uom: 'pcs' })
		expect([200, 201], `fixture create status ${JSON.stringify(created.json).slice(0, 180)}`).toContain(created.status)
		itemId = created.json?.id ?? created.json?.item?.id
		expect(itemId, 'fixture id').toBeTruthy()
		const deactivated = await api(page, 'PUT', `/api/items/${itemId}`, { active: false })
		expect(deactivated.status, 'fixture deactivates so badge + reactivate action render').toBe(200)

		await page.goto(`${BASE}/apps/inventorycheck/items`, { waitUntil: 'domcontentloaded' })
		const search = page.locator('#iv-items-q')
		await expect(search).toBeVisible({ timeout: 30_000 })
		const listResp = page.waitForResponse((r) => r.request().method() === 'GET'
			&& r.url().includes('/api/items')
			&& decodeURIComponent(r.url()).includes(`q=${sku}`))
		await search.fill(sku)
		expect((await listResp).status(), 'filtered items load completes before geometry measurement').toBe(200)
		const row = page.locator('#iv-items-list table.iv-table--responsive tbody tr', { hasText: sku }).first()
		await expect(row).toBeVisible({ timeout: 30_000 })
		await expect(row.locator('.iv-badge').first()).toBeVisible()

		mkdirSync(CRAFT, { recursive: true })
		const ts = stamp()
		for (const width of [320, 375, 768, 1024, 1280]) {
			await page.setViewportSize({ width, height: 900 })
			await page.waitForTimeout(150)
			await expect(row).toBeVisible()
			// Resize can rebuild the responsive table; scroll the currently attached
			// row directly instead of using Playwright's stability-gated scroll action.
			await page.evaluate((needle) => {
				const current = [...document.querySelectorAll('#iv-items-list table.iv-table--responsive tbody tr')]
					.find((tr) => tr.textContent.includes(needle))
				current?.scrollIntoView({ block: 'center', inline: 'nearest' })
			}, sku)
			await settleLayout(page)
			const m = await measureItemRow(row)
			expect(m.documentOverflow, `document horizontal overflow @${width}`).toBeLessThanOrEqual(1)
			expect(m.wrapOverflow, `table wrap horizontal overflow @${width}`).toBeLessThanOrEqual(1)
			expect(m.rowOutsideWrap, `card row escapes wrap @${width}`).toBe(false)
			for (const [idx, cell] of m.cells.entries()) {
				expect(cell.childrenOutside, `cell ${idx} child escapes its cell @${width}`).toBe(0)
			}
			for (const [idx, badge] of m.badges.entries()) {
				expect(badge.outsideRow, `badge ${idx} escapes row @${width}`).toBe(false)
			}
			if (width <= 768) {
				const contentCell = m.cells.find((c) => c.flexWrap === 'wrap') || m.cells[0]
				expect(contentCell.display, `card cell display @${width}`).toMatch(/flex|block/)
				expect(contentCell.minWidth, `card cell shrink permission @${width}`).toBe('0px')
				expect(contentCell.whiteSpace, `card cell wrapping @${width}`).toBe('normal')
				expect(contentCell.overflowWrap, `card cell break-word @${width}`).toBe('break-word')
				expect(m.badges.length, `badge present @${width}`).toBeGreaterThan(0)
				expect(m.badges[0].whiteSpace, `badge can wrap inside its pill @${width}`).toBe('normal')
				expect(m.badges[0].overflowWrap, `badge break-word @${width}`).toBe('break-word')
			} else {
				expect(m.actions.length, `desktop actions present @${width}`).toBeGreaterThan(0)
				expect(m.actions.filter((a) => a.outsideWrap).length, `desktop actions inside wrap @${width}`).toBe(0)
			}
			await page.screenshot({ path: resolve(CRAFT, `iv-responsive-card-geometry-${width}-${ts}.png`), fullPage: false })
		}
	})

})
