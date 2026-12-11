// @ts-check
/**
 * Lending feature gate (SPEC lending-feature-gate-2026-12-10) — rendered
 * proof in the running app, both configured viewports (1280 + 320):
 *  - settings toggle reflects state; disable refusal shows counts inline
 *  - disabled: People nav / loans card / item loan sections / loan actions
 *    are ABSENT from the DOM; /people deep link → 404 page with escape
 *  - disabled: gated API → 404 lending_disabled (incl. direct POST, no
 *    partial write); person registry + anonymize stay live (AC-5)
 *  - disabled portal (valid token) is byte-identical to enabled bad token
 *    (no feature-state oracle, AC-6)
 *  - re-enable restores the surfaces (AC-13)
 * The gate is always restored to enabled in `finally`.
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
	try { body = JSON.parse(text) } catch { /* html error page */ }
	return { status: res.status(), body, text }
}

async function config(page) {
	const r = await api(page, 'GET', '/api/config')
	expect(r.status, 'GET /api/config').toBe(200)
	return r.body
}

async function settle(page) {
	await page.waitForFunction(
		() => {
			const m = document.querySelector('#iv-main-content')
			return !!m && (m.innerText || '').length > 40
		},
		null,
		{ timeout: 30000 },
	).catch(() => {})
	await page.waitForTimeout(800)
}

test('lending gate: disable hides every surface, portal stays oracle-free, re-enable restores', async ({ page }) => {
	test.skip(!process.env.NC_ADMIN_USER, 'Requires NC_ADMIN_USER / NC_ADMIN_PASS')
	await ensureLoggedIn(page, 'ADMIN')
	await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' })
	await settle(page)

	// Known state: enabled (enable never refuses).
	await api(page, 'POST', '/api/config/lending', { enabled: true })
	expect((await config(page)).lendingEnabled).toBe(true)

	// Portal legs run ANONYMOUS (like a real member link visitor): the
	// shared storage state would make NC's error shell embed per-request
	// user tokens, defeating the identical-body comparison.
	const anon = await pwRequest.newContext({
		baseURL: process.env.NC_BASE_URL || 'http://localhost:8081',
		storageState: { cookies: [], origins: [] },
	})

	// Portal baseline while enabled: bad token body/status. HTML pages
	// embed a per-request CSP nonce + requesttoken, so comparisons are
	// normalized over exactly those randoms (raw equality is impossible
	// even between two identical bad-token requests).
	const norm = (s) => s
		.replace(/nonce="[^"]*"/g, 'nonce=""')
		.replace(/data-requesttoken="[^"]*"/g, 'data-requesttoken=""')
		.replace(/nc_pageLoad=\d+/g, 'nc_pageLoad=0')
		// Asset build stamps can roll when the shared dev instance is
		// touched by another lane between the baseline and the compare.
		.replace(/\?v=[a-f0-9]+/g, '?v=')
	const badToken = 'nope-nope-nope'
	const enabledBad = await anon.get(`${APP}/portal/${badToken}`)
	const enabledBadBody = await enabledBad.text()
	const enabledBadApi = await anon.get(`${APP}/portal/${badToken}/api`)
	const enabledBadApiBody = await enabledBadApi.text()

	// Mint a real member token while enabled (gated later when disabled).
	const portalPerson = await api(page, 'POST', '/api/persons', { displayName: 'Portal Probe' })
	expect(portalPerson.status).toBe(201)
	const issued = await api(page, 'POST', `/api/persons/${portalPerson.body.person.id}/member-token`, {})
	expect(issued.status).toBe(201)
	const validToken = issued.body.token
	const enabledValid = await anon.get(`${APP}/portal/${validToken}`)
	expect(enabledValid.status(), 'valid token works while enabled').toBe(200)
	const normalize = (s) => norm(s).split(validToken).join('<TOKEN>').split(badToken).join('<TOKEN>')

	// Settings page renders the toggle, reflecting enabled state.
	await page.goto(`${APP}/settings/lending`, { waitUntil: 'domcontentloaded' })
	await page.waitForSelector('#iv-lending-enabled', { timeout: 30000 })
	expect(await page.locator('#iv-lending-enabled').isChecked()).toBe(true)

	try {
		const attempt = await api(page, 'POST', '/api/config/lending', { enabled: false })
		if (attempt.status === 409) {
			// Obligations exist (seeded DB): refusal payload + inline UI counts.
			expect(attempt.body.error.code).toBe('lending_has_open_obligations')
			expect(attempt.body.openLoans + attempt.body.openRequests + attempt.body.openReservations)
				.toBeGreaterThan(0)
			await page.locator('#iv-lending-enabled').uncheck()
			await page.getByRole('button', { name: /save lending/i }).click()
			const callout = page.locator('.iv-lending-counts .iv-callout')
			await expect(callout).toBeVisible({ timeout: 15000 })
			await expect(callout).toContainText(/open loan|pending request|active reservation/i)
			expect((await config(page)).lendingEnabled).toBe(true)
			return
		}
		expect(attempt.status, 'disable with zero obligations').toBe(200)
		expect((await config(page)).lendingEnabled).toBe(false)

		// ---- disabled state -------------------------------------------------
		// Settings stays reachable and shows the toggle OFF (re-enable path).
		await page.goto(`${APP}/settings/lending`, { waitUntil: 'domcontentloaded' })
		await page.waitForSelector('#iv-lending-enabled', { timeout: 30000 })
		expect(await page.locator('#iv-lending-enabled').isChecked()).toBe(false)

		// Registry CRUD and anonymize must work right now (AC-5).
		const created = await api(page, 'POST', '/api/persons', { displayName: 'Lending Gate Probe' })
		expect(created.status).toBe(201)
		const probeId = created.body.person.id
		const anonResp = await api(page, 'POST', `/api/persons/${probeId}/anonymize`, {})
		expect(anonResp.status, 'anonymize while disabled (GDPR)').toBe(200)

		// Direct API legs: gated mutations 404 lending_disabled, no write.
		const loanPost = await api(page, 'POST', '/api/loans', { itemId: 1, locationId: 1, personId: probeId, qty: 1 })
		expect(loanPost.status).toBe(404)
		expect(JSON.stringify(loanPost.body)).toContain('lending_disabled')
		const loansGet = await api(page, 'GET', '/api/loans')
		expect(loansGet.status).toBe(404)
		const personsGet = await api(page, 'GET', '/api/persons')
		expect(personsGet.status, 'person registry index stays live').toBe(200)

		// Portal while disabled: bad token == enabled bad token (byte-level
		// modulo nothing — same exception path, same template).
		const disabledBad = await anon.get(`${APP}/portal/${badToken}`)
		expect(disabledBad.status()).toBe(enabledBad.status())
		expect(normalize(await disabledBad.text())).toBe(normalize(enabledBadBody))

		// AC-6 core legs: VALID token while disabled must be indistinguishable
		// from a bad token while enabled — on the shell (show always renders
		// the same 200 page) AND on the data API (uniform 404). Neither may
		// name the feature state.
		const disabledValid = await anon.get(`${APP}/portal/${validToken}`)
		expect(disabledValid.status()).toBe(enabledBad.status())
		const disabledValidBody = await disabledValid.text()
		expect(normalize(disabledValidBody)).toBe(normalize(enabledBadBody))
		expect(disabledValidBody).not.toContain('lending_disabled')
		const disabledValidApi = await anon.get(`${APP}/portal/${validToken}/api`)
		expect(disabledValidApi.status()).toBe(enabledBadApi.status())
		const disabledValidApiBody = await disabledValidApi.text()
		expect(normalize(disabledValidApiBody)).toBe(normalize(enabledBadApiBody))
		expect(disabledValidApiBody).not.toContain('lending_disabled')
		const disabledBadApi = await anon.get(`${APP}/portal/${badToken}/api`)
		expect(disabledBadApi.status()).toBe(enabledBadApi.status())
		expect(normalize(await disabledBadApi.text())).toBe(normalize(enabledBadApiBody))

		// DOM census — dashboard.
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' })
		await settle(page)
		await expect(page.locator('[data-iv-loans-card]')).toHaveCount(0)
		await expect(page.locator('a[href$="/people"]')).toHaveCount(0)
		await expect(page.locator('[data-iv-action^="loan-"]')).toHaveCount(0)

		// DOM census — items list + item detail.
		await page.goto(`${APP}/items`, { waitUntil: 'domcontentloaded' })
		await settle(page)
		await expect(page.locator('[data-iv-action^="loan-"]')).toHaveCount(0)
		const itemsRes = await api(page, 'GET', '/api/items?limit=1')
		const firstItem = itemsRes.body?.data?.[0]
		if (firstItem) {
			await page.goto(`${APP}/items/${firstItem.id}`, { waitUntil: 'domcontentloaded' })
			await settle(page)
			await expect(page.locator('[data-iv-action^="loan-"]')).toHaveCount(0)
			await expect(page.getByRole('heading', { name: /lent out|ausgeliehen/i })).toHaveCount(0)
		}

		// Deep link /people → 404 page with working escape (no dead end).
		await page.goto(`${APP}/people`, { waitUntil: 'domcontentloaded' })
		await expect(page.getByRole('heading', { name: /page not found|seite nicht gefunden/i })).toBeVisible({ timeout: 20000 })
		await expect(page.locator('a[href$="inventorycheck/"]')).toBeVisible()

		// ---- re-enable via the settings UI --------------------------------
		await page.goto(`${APP}/settings/lending`, { waitUntil: 'domcontentloaded' })
		await page.waitForSelector('#iv-lending-enabled', { timeout: 30000 })
		await page.locator('#iv-lending-enabled').check()
		await page.getByRole('button', { name: /save lending/i }).click()
		await expect.poll(async () => (await config(page)).lendingEnabled, { timeout: 20000 }).toBe(true)

		// Surfaces return; portal token minted now works, and the disabled
		// POST above left no loan behind for the probe person.
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' })
		await settle(page)
		await expect(page.locator('a[href$="/people"]').first()).toBeVisible()
		const loansAfter = await api(page, 'GET', `/api/persons/${probeId}/loans`)
		expect(loansAfter.status).toBe(200)
		const probeLoans = loansAfter.body?.open?.length ?? -1
		expect(probeLoans).toBe(0)

		// Revoked-token baseline: identical to disabled-valid (AC-6 twin).
		const revoked = await api(page, 'DELETE', `/api/persons/${portalPerson.body.person.id}/member-token`)
		expect(revoked.status).toBe(200)
		const enabledRevoked = await anon.get(`${APP}/portal/${validToken}`)
		expect(enabledRevoked.status()).toBe(enabledBad.status())
		expect(normalize(await enabledRevoked.text())).toBe(normalize(enabledBadBody))
		const enabledRevokedApi = await anon.get(`${APP}/portal/${validToken}/api`)
		expect(enabledRevokedApi.status()).toBe(enabledBadApi.status())
		expect(normalize(await enabledRevokedApi.text())).toBe(normalize(enabledBadApiBody))
	} finally {
		await api(page, 'POST', '/api/config/lending', { enabled: true }).catch(() => {})
		await anon.dispose().catch(() => {})
	}
})
