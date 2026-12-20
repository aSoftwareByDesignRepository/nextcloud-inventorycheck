// @ts-check
/**
 * Focused r65/r48 license + web-UX proof lane.
 * License mutation feedback uses the real shared license-page UI. POST/DELETE
 * contract responses are faithful InventoryCheck envelopes assembled from live
 * GET /api/license payloads captured while a disposable DB-backed license row
 * is present; invalid-key proof is a real unpatched server mutation attempt.
 */
import { test, expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { mkdirSync, readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { ensureLoggedIn, credsFromEnv, openInventory } from './helpers/auth.mjs'
import { dbSql as dbSqlFromHelper, dbSqlStrict } from './helpers/db.mjs'

const OUT = resolve(
	dirname(fileURLToPath(import.meta.url)),
	'../../../../../.cursor/atlas-farm-v3/artifacts/inventorycheck/craft/web',
)
const LICENSE_CUSTOMER = 'iv-ui-contract'
const CONTRACT_KEY = 'IV2.UI_CONTRACT_SHAPE.DO_NOT_VERIFY'
const fixture = JSON.parse(readFileSync(new URL('../fixtures/license_iv2.json', import.meta.url), 'utf8'))
mkdirSync(OUT, { recursive: true })

function stamp() {
	return new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z')
}

async function shot(page, slug) {
	const file = resolve(OUT, `${slug}-${stamp()}.png`)
	await page.screenshot({ path: file, fullPage: false })
	console.log(`craft: ${file}`)
	return file
}

function db(sql) {
	return dbSqlFromHelper(sql)
}

function licenseFingerprint() {
	return db("SELECT IFNULL(GROUP_CONCAT(CONCAT(customer_id,'|',valid_until,'|',payload_b64,'|',signature_b64) SEPARATOR ';'),'') FROM oc_iv_license_state")
}

function seedContractLicense(validUntil) {
	db(
		`DELETE FROM oc_iv_license_state WHERE customer_id='${LICENSE_CUSTOMER}';`
		+ `INSERT INTO oc_iv_license_state (customer_id,issued_at,valid_until,mobile_seats,scan_devices,bundle,payload_b64,signature_b64,applied_at,applied_by)`
		+ ` VALUES ('${LICENSE_CUSTOMER}','2026-06-10','${validUntil}',5,2,1,'${fixture.payloadB64}','${fixture.signatureB64}',UNIX_TIMESTAMP(),'iv_atlas');`,
	)
}

function clearContractLicense() {
	db(`DELETE FROM oc_iv_license_state WHERE customer_id='${LICENSE_CUSTOMER}'`)
}

/**
 * License state is single-license by design. Park every row before the file's
 * contract legs so their disposable fixture is the effective license, and put
 * the rows back afterwards (a pre-installed license otherwise wins the
 * validity read and the expired-shape leg sees 'valid').
 */
const PARK_TABLE = 'oc_iv_license_state_e2e_bak'

function parkLicenseState() {
	// A crashed earlier run may have left the parked rows behind: restore them
	// first instead of overwriting the backup with an empty table.
	const stale = dbSqlStrict(
		`SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='${PARK_TABLE}'`,
	)
	if (stale !== '0') {
		dbSqlStrict(`INSERT INTO oc_iv_license_state SELECT * FROM ${PARK_TABLE}`)
		dbSqlStrict(`DROP TABLE ${PARK_TABLE}`)
	}
	const before = dbSqlStrict('SELECT COUNT(*) FROM oc_iv_license_state')
	dbSqlStrict(`CREATE TABLE ${PARK_TABLE} AS SELECT * FROM oc_iv_license_state`)
	const parked = dbSqlStrict(`SELECT COUNT(*) FROM ${PARK_TABLE}`)
	if (before !== parked) {
		throw new Error(`license parking count mismatch ${before} != ${parked}`)
	}
	dbSqlStrict('DELETE FROM oc_iv_license_state')
}

function restoreLicenseState() {
	try {
		dbSqlStrict(`INSERT INTO oc_iv_license_state SELECT * FROM ${PARK_TABLE}`)
	} finally {
		dbSqlStrict(`DROP TABLE IF EXISTS ${PARK_TABLE}`)
	}
}

test.beforeAll(parkLicenseState)
test.afterAll(restoreLicenseState)

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const token = window.OC?.requestToken || document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken') || ''
		const res = await fetch(path, {
			method,
			credentials: 'same-origin',
			headers: {
				requesttoken: token,
				...(body ? { 'Content-Type': 'application/json' } : {}),
			},
			body: body ? JSON.stringify(body) : undefined,
		})
		let data = null
		try { data = await res.json() } catch { /* non-json */ }
		return { status: res.status, data }
	}, { method, path, body })
}

async function getLicenseStatus(page) {
	const res = await api(page, 'GET', '/index.php/apps/inventorycheck/api/license')
	expect(res.status, `license status ${JSON.stringify(res.data)}`).toBe(200)
	return res.data
}

async function gotoLicense(page) {
	await openInventory(page, '/apps/inventorycheck/settings/license')
	await expect(page.locator('#iv-license-page')).toBeVisible({ timeout: 30_000 })
}

function expectOk(result, label) {
	expect([200, 201].includes(result.status), `${label}: ${result.status} ${JSON.stringify(result.data)}`).toBeTruthy()
}

async function catalogText(page, msgid) {
	const lang = await page.evaluate(() => (document.documentElement.lang || 'en').split('-')[0])
	let catalog = null
	for (const candidate of [lang, 'en']) {
		try {
			catalog = JSON.parse(readFileSync(new URL(`../../l10n/${candidate}.json`, import.meta.url), 'utf8')).translations
			break
		} catch { /* fall back below */ }
	}
	return catalog?.[msgid] || msgid
}

async function uploadTinyPng(page, movId) {
	return page.evaluate(async (movId) => {
		const token = window.OC?.requestToken || document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken') || ''
		const PNG = 'iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAYAAABzenr0AAAAKklEQVR4nO3OMQ0AIAwEsGv+o+UBBjN41b0DZJmZmdnNzMzMzMzMzPwvA+gAK+RB0g1iAAAAAElFTkSuQmCC'
		const raw = atob(PNG)
		const buf = new Uint8Array(raw.length)
		for (let i = 0; i < raw.length; i++) buf[i] = raw.charCodeAt(i)
		const fd = new FormData()
		fd.append('file', new Blob([buf], { type: 'image/png' }), 'note.png')
		const res = await fetch(`/index.php/apps/inventorycheck/api/movements/${movId}/delivery-note`, {
			method: 'POST', credentials: 'same-origin', headers: { requesttoken: token }, body: fd,
		})
		return { status: res.status, data: await res.json().catch(() => null) }
	}, movId)
}

async function createInventoryFixture(page, tag) {
	const loc = await api(page, 'POST', '/index.php/apps/inventorycheck/api/locations', {
		code: `UX-LOC-${tag}`.slice(0, 32), name: `UX Loc ${tag}`,
	})
	expectOk(loc, 'create location')
	const item = await api(page, 'POST', '/index.php/apps/inventorycheck/api/items', {
		sku: `UX-I-${tag}`.slice(0, 64), name: `UX Item ${tag}`,
	})
	expectOk(item, 'create item')
	const recv = await api(page, 'POST', '/index.php/apps/inventorycheck/api/movements/receive', {
		itemId: item.data.id, locationId: loc.data.id, qty: 2,
	})
	expectOk(recv, 'receive stock')
	const movId = recv.data.movement?.id ?? recv.data.movements?.[0]?.id
	expect(movId).toBeGreaterThan(0)
	return { locId: loc.data.id, itemId: item.data.id, movId }
}

async function cleanupInventory(tag) {
	const like = `%${tag}%`
	db(
		`DELETE l FROM oc_iv_loans l JOIN oc_iv_items i ON l.item_id = i.id WHERE i.sku LIKE '${like}';`
		+ `DELETE m FROM oc_iv_movements m JOIN oc_iv_items i ON m.item_id = i.id WHERE i.sku LIKE '${like}';`
		+ `DELETE b FROM oc_iv_balances b JOIN oc_iv_items i ON b.item_id = i.id WHERE i.sku LIKE '${like}';`
		+ `DELETE FROM oc_iv_items WHERE sku LIKE '${like}';`
		+ `DELETE FROM oc_iv_persons WHERE display_name LIKE '${like}';`
		+ `DELETE FROM oc_iv_locations WHERE code LIKE '${like}';`,
	)
}

test.describe.configure({ mode: 'serial' })

test('license shared UI honors ok envelopes, expired shape, and invalid failure honesty', async ({ page }) => {
	test.skip(!credsFromEnv('ADMIN') && !credsFromEnv('E2E'), 'Requires NC_ADMIN_* or NC_E2E_*')
	test.setTimeout(180_000)
	await ensureLoggedIn(page, 'ADMIN')
	const before = licenseFingerprint()
	await gotoLicense(page)

	// Real server invalid mutation: no success copy, no reload, no persisted row.
	await page.locator('#iv-license-key-input').fill('IV2.not-a-real-key')
	await page.locator('#iv-license-save').click()
	await expect(page.locator('#iv-license-feedback')).toBeVisible({ timeout: 15_000 })
	await expect(page.locator('#iv-license-feedback')).toHaveClass(/iv-license-feedback--error/)
	await page.waitForTimeout(700)
	expect(licenseFingerprint(), 'invalid license attempt persisted state').toBe(before)

	// Capture the app's real response shapes from its live GET endpoint while a
	// disposable license row is present. POST/DELETE UI contract responses below
	// are exactly these shapes plus the controller's {ok:true} mutation envelope.
	seedContractLicense('2099-01-01')
	const validStatus = await getLicenseStatus(page)
	expect(validStatus.license?.state).toBe('valid')
	db(`UPDATE oc_iv_license_state SET valid_until='2026-01-01' WHERE customer_id='${LICENSE_CUSTOMER}'`)
	const expiredStatus = await getLicenseStatus(page)
	expect(expiredStatus.license?.state).toBe('expired')
	clearContractLicense()
	const emptyStatus = await getLicenseStatus(page)
	expect(emptyStatus.license).toBeNull()

	const seen = []
	let mode = 'valid'
	await page.route('**/apps/inventorycheck/api/license', async (route) => {
		const req = route.request()
		const bodyText = req.postData() || ''
		if (req.method() === 'POST' && bodyText.includes(CONTRACT_KEY)) {
			// Keep the server-rendered post-reload surface truthful without weakening
			// the live vendor trust anchor: the disposable row mirrors exactly the
			// contract response the intercepted POST carries.
			seedContractLicense(mode === 'expired' ? '2026-01-01' : '2099-01-01')
			const status = mode === 'expired' ? expiredStatus : validStatus
			const body = { ok: true, ...status }
			seen.push({ method: req.method(), mode, body })
			await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) })
			return
		}
		if (req.method() === 'DELETE' && mode === 'remove') {
			clearContractLicense()
			const body = { ok: true, ...emptyStatus }
			seen.push({ method: req.method(), mode, body })
			await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) })
			return
		}
		await route.continue()
	})

	try {
		await gotoLicense(page)
		await page.locator('#iv-license-key-input').fill(CONTRACT_KEY)
		await page.locator('#iv-license-save').click()
		await expect(page.locator('#iv-license-feedback')).toBeVisible({ timeout: 20_000 })
		await expect(page.locator('#iv-license-feedback')).toHaveClass(/iv-license-feedback--success/)
		expect(seen.at(-1)?.body.license?.state).toBe('valid')

		mode = 'expired'
		await page.locator('#iv-license-key-input').fill(CONTRACT_KEY)
		await page.locator('#iv-license-save').click()
		await expect(page.locator('#iv-license-feedback')).toBeVisible({ timeout: 20_000 })
		await expect(page.locator('#iv-license-feedback')).toHaveClass(/iv-license-feedback--error/)
		expect(seen.at(-1)?.body.license?.state).toBe('expired')

		mode = 'remove'
		await page.locator('#iv-license-clear').click()
		await expect(page.locator('dialog#iv-license-clear-modal')).toBeVisible({ timeout: 10_000 })
		await page.locator('#iv-license-clear-confirm').click()
		await expect(page.locator('#iv-license-feedback')).toBeVisible({ timeout: 20_000 })
		await expect(page.locator('#iv-license-feedback')).toHaveClass(/iv-license-feedback--success/)
		expect(seen.at(-1)?.method).toBe('DELETE')
		expect(seen.at(-1)?.body.license).toBeNull()
	} finally {
		clearContractLicense()
		await page.unroute('**/apps/inventorycheck/api/license').catch(() => {})
	}
})

test('people no-match empty state is honest and clears back to populated registry', async ({ page }) => {
	test.skip(!credsFromEnv('ADMIN') && !credsFromEnv('E2E'), 'Requires NC_ADMIN_* or NC_E2E_*')
	test.setTimeout(180_000)
	const tag = `uxp${Date.now().toString(36)}${Math.random().toString(36).slice(2, 5)}`
	try {
		await ensureLoggedIn(page, 'ADMIN')
		await openInventory(page)
		const person = await api(page, 'POST', '/index.php/apps/inventorycheck/api/persons', {
			displayName: `UX Person ${tag}`,
		})
		expectOk(person, 'create person')

		for (const vp of [
			{ name: 'mobile', width: 375, height: 812 },
			{ name: 'tablet', width: 768, height: 1024 },
			{ name: 'desktop', width: 1280, height: 800 },
		]) {
			await page.setViewportSize({ width: vp.width, height: vp.height })
			await openInventory(page, '/apps/inventorycheck/people')
			const search = page.locator('input[role="searchbox"]')
			await expect(search).toBeVisible({ timeout: 20_000 })
			await expect(page.locator('body')).toContainText(`UX Person ${tag}`)
			await search.fill(`nomatch-${tag}`)
			const empty = page.locator('.iv-empty').last()
			await expect(empty).toBeVisible({ timeout: 20_000 })
			const noMatchCopy = await catalogText(page, 'No matches. Keep typing to refine your search.')
			const firstRunCopy = await catalogText(page, 'No people yet')
			await expect(empty).toContainText(noMatchCopy)
			await expect(empty).not.toContainText(firstRunCopy)
			await expect(empty.locator('button')).toBeVisible()
			await shot(page, `iv-people-empty-search-${vp.name}`)
			await empty.locator('button').click()
			await expect(page.locator('body')).toContainText(`UX Person ${tag}`, { timeout: 20_000 })
		}
	} finally {
		await cleanupInventory(tag)
	}
})

test('delivery-note removal requires cancel-or-danger-confirm and mutates only on confirm', async ({ page }) => {
	test.skip(!credsFromEnv('ADMIN') && !credsFromEnv('E2E'), 'Requires NC_ADMIN_* or NC_E2E_*')
	test.setTimeout(180_000)
	const tag = `uxd${Date.now().toString(36)}${Math.random().toString(36).slice(2, 5)}`
	const browserErrors = []
	page.on('pageerror', (err) => browserErrors.push(String(err && err.message ? err.message : err)))
	page.on('console', (msg) => {
		if (msg.type() === 'error') browserErrors.push(msg.text())
	})
	try {
		await ensureLoggedIn(page, 'ADMIN')
		await openInventory(page)
		const fixture = await createInventoryFixture(page, tag)
		const upload = await uploadTinyPng(page, fixture.movId)
		expectOk(upload, 'upload delivery note')

		await page.setViewportSize({ width: 375, height: 812 })
		await openInventory(page, '/apps/inventorycheck/movements')
		await page.locator('[data-iv-action="delivery-note"]').first().click()
		const dlg = page.locator('.iv-dialog').last()
		await expect(dlg).toBeVisible({ timeout: 15_000 })
		await expect(dlg.locator('.iv-dialog__actions button')).toBeVisible()
		await dlg.locator('[data-iv-action="delivery-note-remove"]').click()
		const cancel = dlg.locator('[data-iv-action="delivery-note-remove-cancel"]')
		const confirm = dlg.locator('[data-iv-action="delivery-note-remove-confirm"]')
		await expect(cancel).toBeVisible()
		await expect(confirm).toBeVisible()
		const fill = await confirm.evaluate((el) => getComputedStyle(el).backgroundColor)
		expect(fill, 'delivery-note confirm must compute a non-transparent danger fill').not.toBe('rgba(0, 0, 0, 0)')
		expect(fill).not.toBe('rgb(0, 130, 201)')
		await shot(page, 'iv-movements-delivery-note-remove-confirm-mobile')
		await cancel.click()
		await expect(cancel).toBeHidden()
		let movement = await api(page, 'GET', `/index.php/apps/inventorycheck/api/movements?itemId=${fixture.itemId}`)
		expect(movement.data.data.find((m) => m.id === fixture.movId)?.hasDeliveryNote, 'cancel leg mutated the note').toBe(true)

		await page.route(`**/apps/inventorycheck/api/movements/${fixture.movId}/delivery-note`, async (route) => {
			if (route.request().method() === 'DELETE') {
				await route.fulfill({
					status: 500,
					contentType: 'application/json',
					body: JSON.stringify({ error: { code: 'forced_failure', message: 'Forced delivery-note failure.' } }),
				})
				return
			}
			await route.continue()
		})
		await dlg.locator('[data-iv-action="delivery-note-remove"]').click()
		await confirm.click()
		const inlineError = dlg.locator('[data-iv-delivery-note-error]')
		await expect(inlineError).toBeVisible({ timeout: 10_000 })
		await expect(inlineError).toHaveText('Forced delivery-note failure.')
		await expect(page.locator('.iv-toast--error').filter({ hasText: 'Forced delivery-note failure.' })).toHaveCount(0)
		await expect(dlg).toBeVisible()
		movement = await api(page, 'GET', `/index.php/apps/inventorycheck/api/movements?itemId=${fixture.itemId}`)
		expect(movement.data.data.find((m) => m.id === fixture.movId)?.hasDeliveryNote, 'failed remove mutated the note').toBe(true)
		expect(browserErrors.filter((line) => /ReferenceError|errRoot/.test(line)), `browser errors: ${browserErrors.join(' | ')}`).toEqual([])
		await shot(page, 'iv-movements-delivery-note-remove-error-mobile')
		await page.unroute(`**/apps/inventorycheck/api/movements/${fixture.movId}/delivery-note`)

		await confirm.click()
		await expect(page.locator('.iv-dialog')).toHaveCount(0, { timeout: 15_000 })
		movement = await api(page, 'GET', `/index.php/apps/inventorycheck/api/movements?itemId=${fixture.itemId}`)
		expect(movement.data.data.find((m) => m.id === fixture.movId)?.hasDeliveryNote, 'confirm leg did not delete the note').toBe(false)
	} finally {
		await cleanupInventory(tag)
	}
})

test('anonymize destructive SPA confirm computes danger fill; cancel and confirm legs differ', async ({ page }) => {
	test.skip(!credsFromEnv('ADMIN') && !credsFromEnv('E2E'), 'Requires NC_ADMIN_* or NC_E2E_*')
	test.setTimeout(180_000)
	const tag = `uxa${Date.now().toString(36)}${Math.random().toString(36).slice(2, 5)}`
	try {
		await ensureLoggedIn(page, 'ADMIN')
		await openInventory(page)
		const person = await api(page, 'POST', '/index.php/apps/inventorycheck/api/persons', {
			displayName: `UX Anon ${tag}`,
		})
		expectOk(person, 'create person')
		const personId = person.data.person.id

		for (const vp of [
			{ name: 'mobile', width: 375, height: 812, act: 'cancel' },
			{ name: 'desktop', width: 1280, height: 800, act: 'confirm' },
		]) {
			await page.setViewportSize({ width: vp.width, height: vp.height })
			await openInventory(page, `/apps/inventorycheck/people/${personId}`)
			await page.locator('#iv-page-actions button').first().click()
			const dlg = page.locator('.iv-dialog').last()
			await expect(dlg).toBeVisible({ timeout: 15_000 })
			const cancel = dlg.locator('.iv-dialog__actions button').first()
			const confirm = dlg.locator('[data-iv-action="dialog-confirm"]')
			await expect(cancel).toBeVisible()
			await expect(confirm).toBeVisible()
			const computed = await confirm.evaluate((el) => {
				const probe = document.createElement('div')
				probe.style.backgroundColor = 'var(--iv-danger-fill, var(--color-element-error))'
				document.body.appendChild(probe)
				const danger = getComputedStyle(probe).backgroundColor
				probe.remove()
				return { actual: getComputedStyle(el).backgroundColor, danger, cls: el.className }
			})
			expect(computed.cls).toContain('iv-btn--danger')
			expect(computed.actual, `danger fill ${computed.actual} != ${computed.danger}`).toBe(computed.danger)
			await shot(page, `iv-person-anonymize-danger-confirm-${vp.name}`)
			if (vp.act === 'cancel') {
				await cancel.click()
				await expect(dlg).toHaveCount(0)
				const afterCancel = await api(page, 'GET', `/index.php/apps/inventorycheck/api/persons/${personId}`)
				expect(afterCancel.data.person.anonymized, 'cancel anonymized the person').toBeFalsy()
			} else {
				await confirm.click()
				await expect(dlg).toHaveCount(0, { timeout: 15_000 })
				await expect.poll(async () => {
					const afterConfirm = await api(page, 'GET', `/index.php/apps/inventorycheck/api/persons/${personId}`)
					return !!afterConfirm.data.person.anonymized
				}, { timeout: 15_000 }).toBe(true)
			}
		}
	} finally {
		await cleanupInventory(tag)
	}
})
