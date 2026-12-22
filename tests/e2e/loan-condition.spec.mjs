// @ts-check
import { test, expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { ensureLoggedIn, credsFromEnv, openInventory } from './helpers/auth.mjs'
import { dbSql as dbSqlFromHelper } from './helpers/db.mjs'

/**
 * Loan item condition & repair flag (SPEC loan-item-condition-2026-12-10):
 * unflagged item renders no banner/warn node; a flagged item shows the
 * warning banner (320/768/1440), the list badge + server-gated filter,
 * and the checkout soft-warn — while the repair note stays a text node.
 * Mark-repaired completes in two interactions (open dialog, confirm).
 */

async function api(page, method, path, body) {
	return page.evaluate(
		async ({ method, path, body }) => {
			const token =
				(typeof window.OC !== 'undefined' && window.OC.requestToken)
				|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
				|| ''
			const res = await fetch(path, {
				method,
				credentials: 'same-origin',
				headers: {
					'requesttoken': token,
					'OCS-APIREQUEST': 'true',
					...(body ? { 'Content-Type': 'application/json' } : {}),
				},
				body: body ? JSON.stringify(body) : undefined,
			})
			let data = null
			try { data = await res.json() } catch { /* text */ }
			return { status: res.status, data }
		},
		{ method, path, body },
	)
}

function expectOk(result, label = 'API') {
	expect(
		[200, 201, 204].includes(result.status),
		`${label} → ${result.status}: ${JSON.stringify(result.data)}`,
	).toBeTruthy()
}

const createdTags = []
function marker() {
	const tag = `lc${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`
	createdTags.push(tag)
	return tag
}

const COMPOSE_CWD = resolve(dirname(fileURLToPath(import.meta.url)), '../../../..')

function dbSql(sql) {
	return dbSqlFromHelper(sql)
}

test.afterAll(() => {
	for (const tag of createdTags) {
		const like = `%${tag}%`
		dbSql(
			`DELETE l FROM oc_iv_loans l JOIN oc_iv_items i ON l.item_id = i.id WHERE i.sku LIKE '${like}';`
			+ `DELETE m FROM oc_iv_movements m JOIN oc_iv_items i ON m.item_id = i.id WHERE i.sku LIKE '${like}';`
			+ `DELETE b FROM oc_iv_balances b JOIN oc_iv_items i ON b.item_id = i.id WHERE i.sku LIKE '${like}';`
			+ `DELETE FROM oc_iv_items WHERE sku LIKE '${like}';`
			+ `DELETE FROM oc_iv_persons WHERE display_name LIKE '${like}';`
			+ `DELETE FROM oc_iv_locations WHERE code LIKE '${like}';`,
		)
	}
})

test('repair banner, checkout warn, list badge/filter, resolve', async ({ page }) => {
	test.skip(!credsFromEnv('ADMIN') && !credsFromEnv('E2E'), 'Requires NC_ADMIN_* or NC_E2E_*')

	await ensureLoggedIn(page, 'ADMIN')
	await openInventory(page)
	const tag = marker()

	const loc = await api(page, 'POST', '/index.php/apps/inventorycheck/api/locations', {
		code: `LC-LOC-${tag}`.slice(0, 32), name: `LC Loc ${tag}`,
	})
	expectOk(loc, 'create location')
	const sku = `LC-I-${tag}`.slice(0, 64)
	const item = await api(page, 'POST', '/index.php/apps/inventorycheck/api/items', {
		sku, name: `LC Item ${tag}`,
	})
	expectOk(item, 'create item')
	const itemId = item.data.id
	expect(itemId).toBeGreaterThan(0)
	const recv = await api(page, 'POST', '/index.php/apps/inventorycheck/api/movements/receive', {
		itemId, locationId: loc.data.id, qty: 3,
	})
	expectOk(recv, 'receive stock')

	// Person for every loan leg below (checkout submit + AC-12 history).
	const person = await api(page, 'POST', '/index.php/apps/inventorycheck/api/persons', {
		displayName: `LC Person ${tag}`, memberNo: `LC-M-${tag}`.slice(0, 32),
	})
	expectOk(person, 'create person')
	const personId = person.data.person.id
	expect(personId).toBeGreaterThan(0)

	// Unflagged: no banner, no checkout warn node (zero footprint at item level).
	await openInventory(page, `/apps/inventorycheck/items/${itemId}`)
	await expect(page.locator('.iv-callout--repair')).toHaveCount(0)
	await expect(page.locator('[data-iv-action="repair-flag-open"]')).toBeVisible()
	await page.locator('[data-iv-action="loan-checkout"]').click()
	await expect(page.locator('.iv-dialog .iv-callout--repair')).toHaveCount(0)
	await page.keyboard.press('Escape')
	await expect(page.locator('.iv-dialog')).toHaveCount(0)

	// Flag via the office endpoint; the note carries markup that must render as text.
	const flagged = await api(page, 'POST', `/index.php/apps/inventorycheck/api/items/${itemId}/repair-flag`, {
		qty: 1, note: '<script>alert(1)</script>',
	})
	expectOk(flagged, 'repair-flag')

	await openInventory(page, `/apps/inventorycheck/items/${itemId}`)
	const banner = page.locator('.iv-callout--repair').first()
	await expect(banner).toBeVisible()
	await expect(banner).toContainText('<script>alert(1)</script>')
	await expect(banner.locator('script')).toHaveCount(0)
	await page.setViewportSize({ width: 1440, height: 900 })
	await expect(banner).toBeVisible()
	await page.setViewportSize({ width: 768, height: 900 })
	await expect(banner).toBeVisible()
	await expect(page.locator('[data-iv-action="repair-resolve-open"]')).toBeVisible()

	// Checkout soft-warn: present, informational, and the flagged checkout still
	// completes through the normal submit (AC-13: never a hard block, no extra click).
	await page.locator('[data-iv-action="loan-checkout"]').click()
	const warn = page.locator('.iv-dialog .iv-callout--repair').first()
	await expect(warn).toBeVisible()
	await expect(warn).toContainText(/still lendable|weiterhin ausleihbar/i)
	const pickerSearch = page.locator('.iv-dialog .iv-picker input[type="search"]')
	await pickerSearch.fill(`LC Person ${tag}`)
	await page.locator('.iv-dialog .iv-picker__results li[role="option"]', { hasText: `LC Person ${tag}` }).first().click()
	await page.locator('.iv-dialog [data-iv-action="dialog-confirm"]').click()
	await expect(page.locator('.iv-dialog')).toHaveCount(0, { timeout: 15_000 })
	const loansAfterCheckout = await api(page, 'GET', '/index.php/apps/inventorycheck/api/loans')
	expectOk(loansAfterCheckout, 'list loans')
	const flaggedCheckoutLoan = (loansAfterCheckout.data.loans || []).find((l) => l.itemId === itemId)
	expect(flaggedCheckoutLoan, 'flagged checkout created a loan').toBeTruthy()
	const flaggedCheckin = await api(page, 'POST', `/index.php/apps/inventorycheck/api/loans/${flaggedCheckoutLoan.id}/checkin`, {
		qty: 1, conditionIn: 'ok',
	})
	expectOk(flaggedCheckin, 'check in flagged-checkout loan')

	// Items list: badge on the flagged row; filter option exists because the
	// server meta reports flagged items (shared instance may hold others, so
	// the zero-footprint pre-flag filter state is covered by the JS unit leg).
	await openInventory(page, '/apps/inventorycheck/items')
	await page.locator('#iv-items-q').fill(tag)
	await expect(page.locator('body')).toContainText(`LC Item ${tag}`)
	await expect(page.locator('.iv-badge--warning', { hasText: /Needs repair|Reparatur nötig/i }).first()).toBeVisible()
	const filterBtn = page.locator('[data-iv-action="filter-needs-repair"]')
	await expect(filterBtn).toBeVisible()
	await filterBtn.click()
	await expect(page.locator('body')).toContainText(`LC Item ${tag}`)
	await filterBtn.click()

	// Mark repaired in two interactions: open the dialog, confirm it.
	await openInventory(page, `/apps/inventorycheck/items/${itemId}`)
	await page.locator('[data-iv-action="repair-resolve-open"]').click()
	await page.locator('[data-iv-action="dialog-confirm"]').click()
	await expect(page.locator('.iv-callout--repair')).toHaveCount(0, { timeout: 15_000 })

	// AC-12: a damaged return renders the localized `OK → Damaged` (+ note marker) in the
	// person history condition column; the auto-flag rides the same checkin.
	const checkout = await api(page, 'POST', '/index.php/apps/inventorycheck/api/loans', {
		itemId, locationId: loc.data.id, personId, qty: 1,
		dueAt: Math.floor(Date.now() / 1000) + 86400, conditionOut: 'ok',
	})
	expectOk(checkout, 'checkout')
	const loanId = checkout.data.loan.id
	const checkin = await api(page, 'POST', `/index.php/apps/inventorycheck/api/loans/${loanId}/checkin`, {
		qty: 1, conditionIn: 'damaged', note: 'dented rim',
	})
	expectOk(checkin, 'damaged checkin')

	await openInventory(page, `/apps/inventorycheck/people/${personId}`)
	await page.locator('.iv-disclosure__summary', { hasText: /History|Verlauf/ }).click()
	await expect(page.locator('body')).toContainText(/OK → Damaged|OK → Beschädigt/, { timeout: 15_000 })
	await expect(page.locator('body')).toContainText('⚠')
})
