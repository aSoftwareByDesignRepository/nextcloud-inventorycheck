// @ts-check
/**
 * Lending gate — settings 409 inline-counts branch (AC-8/AC-14 rendered leg).
 * Manufactures one pending loan request via the member portal, then drives
 * the settings toggle: the save must be refused and the counts callout must
 * render inline, with the gate still enabled. Cleans up after itself
 * (declines the request, revokes the token, anonymizes the probe person).
 */
import { expect, request as pwRequest, test } from '@playwright/test'
import { ensureLoggedIn } from './helpers/auth.mjs'

const APP = '/apps/inventorycheck'

async function api(page, method, path, data) {
	const token = await page.evaluate(() => window.OC?.requestToken || '')
	const res = await page.request.fetch(`${APP}${path}`, {
		method,
		headers: { requesttoken: token, Accept: 'application/json' },
		data,
	})
	const text = await res.text()
	let body = null
	try { body = JSON.parse(text) } catch { /* html */ }
	return { status: res.status(), body }
}

test('lending gate: settings save refused inline while a request is pending', async ({ page }) => {
	test.skip(!process.env.NC_ADMIN_USER, 'Requires NC_ADMIN_USER / NC_ADMIN_PASS')
	await ensureLoggedIn(page, 'ADMIN')
	await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' })
	await page.waitForSelector('#iv-main-content', { timeout: 30000 }).catch(() => {})

	await api(page, 'POST', '/api/config/lending', { enabled: true })

	const items = await api(page, 'GET', '/api/items?limit=1')
	const itemId = items.body?.data?.[0]?.id
	test.skip(!itemId, 'Needs at least one item to manufacture an obligation')

	const person = await api(page, 'POST', '/api/persons', { displayName: 'Gate 409 Probe' })
	expect(person.status).toBe(201)
	const issued = await api(page, 'POST', `/api/persons/${person.body.person.id}/member-token`, {})
	expect(issued.status).toBe(201)

	const anon = await pwRequest.newContext({
		baseURL: process.env.NC_BASE_URL || 'http://localhost:8081',
		storageState: { cookies: [], origins: [] },
	})
	let requestId = null
	try {
		const now = Math.floor(Date.now() / 1000)
		const submitted = await anon.post(`${APP}/portal/${issued.body.token}/requests`, {
			data: { itemId, qty: 1, wantedFrom: now, wantedTo: now + 7 * 86400 },
		})
		expect(submitted.status(), 'portal request created').toBe(201)
		requestId = (await submitted.json())?.request?.id
		expect(requestId).toBeTruthy()

		// API refusal first: exact counts in the 409 payload.
		const refused = await api(page, 'POST', '/api/config/lending', { enabled: false })
		expect(refused.status).toBe(409)
		expect(refused.body.error.code).toBe('lending_has_open_obligations')
		expect(refused.body.openRequests).toBeGreaterThanOrEqual(1)

		// Rendered leg: settings toggle → inline counts callout, gate stays on.
		await page.goto(`${APP}/settings/lending`, { waitUntil: 'domcontentloaded' })
		await page.waitForSelector('#iv-lending-enabled', { timeout: 30000 })
		await page.locator('#iv-lending-enabled').uncheck()
		await page.getByRole('button', { name: /save lending/i }).click()
		const callout = page.locator('.iv-lending-counts .iv-callout')
		await expect(callout).toBeVisible({ timeout: 15000 })
		await expect(callout).toContainText(/pending request/i)
		const cfg = await api(page, 'GET', '/api/config')
		expect(cfg.body.lendingEnabled).toBe(true)
	} finally {
		if (requestId) {
			await api(page, 'POST', `/api/loan-requests/${requestId}/decline`, { note: 'e2e cleanup' }).catch(() => {})
		}
		await api(page, 'DELETE', `/api/persons/${person.body.person.id}/member-token`).catch(() => {})
		await api(page, 'POST', `/api/persons/${person.body.person.id}/anonymize`, {}).catch(() => {})
		await api(page, 'POST', '/api/config/lending', { enabled: true }).catch(() => {})
		await anon.dispose().catch(() => {})
	}
})
