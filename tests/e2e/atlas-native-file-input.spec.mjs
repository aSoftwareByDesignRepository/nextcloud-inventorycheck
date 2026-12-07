// @ts-check
/**
 * native_file_input_unstyled / cramped native picker — executed rendered proof
 * for the visible transfer-file input. The gate itself is static; this spec
 * proves the donor ::file-selector-button rule actually wins over NC core in
 * the browser and that the control stays inside its row at narrow and wide
 * geometry.
 */
import { test, expect } from '@playwright/test'
import { mkdirSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { login, credsFromEnv } from './helpers/auth.mjs'

const APP = '/index.php/apps/inventorycheck'
const OUT = resolve(
	dirname(fileURLToPath(import.meta.url)),
	'../../../../../.cursor/atlas-farm-v3/artifacts/inventorycheck/craft/web',
)
const creds = credsFromEnv('ADMIN') || credsFromEnv('E2E')
mkdirSync(OUT, { recursive: true })

function stamp() {
	return new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z')
}

test.describe('native file input styling', () => {
	test.skip(!creds, 'no NC_ADMIN_*/NC_E2E_* creds')

	for (const width of [320, 1280]) {
		test(`transfer file input rendered alignment ${width}`, async ({ page }) => {
			await page.setViewportSize({ width, height: 800 })
			await login(page, creds)
			await page.goto(`${APP}/settings/transfer`, { waitUntil: 'domcontentloaded' })
			const input = page.locator('#iv-transfer-file')
			await expect(input).toBeVisible({ timeout: 20_000 })
			await input.scrollIntoViewIfNeeded()
			await page.waitForTimeout(250)

			const metrics = await input.evaluate((el) => {
				const cs = getComputedStyle(el)
				const pseudo = getComputedStyle(el, '::file-selector-button')
				const row = el.closest('.iv-form-row')
				const rowCs = row ? getComputedStyle(row) : null
				const r = el.getBoundingClientRect()
				const rowRect = row.getBoundingClientRect()
				return {
					input: { x: r.x, y: r.y, width: r.width, height: r.height, bottom: r.bottom },
					rowWidth: rowRect.width,
					rowContentWidth: rowRect.width - parseFloat(rowCs.paddingLeft) - parseFloat(rowCs.paddingRight),
					rowX: rowRect.x,
					display: cs.display,
					alignItems: cs.alignItems,
					boxSizing: cs.boxSizing,
					borderStyle: cs.borderStyle,
					pseudo: {
						minHeight: parseFloat(pseudo.minHeight),
						paddingInlineStart: parseFloat(pseudo.paddingInlineStart),
						paddingInlineEnd: parseFloat(pseudo.paddingInlineEnd),
						borderWidth: parseFloat(pseudo.borderWidth),
						borderRadius: parseFloat(pseudo.borderTopLeftRadius),
						fontWeight: Number(pseudo.fontWeight),
						cursor: pseudo.cursor,
					},
					viewportOverflow: document.documentElement.scrollWidth - window.innerWidth,
				}
			})

			expect(metrics.display, 'file input uses the app flex alignment recipe').toBe('inline-flex')
			expect(metrics.alignItems, 'picker button and filename are vertically centered').toBe('center')
			expect(metrics.boxSizing).toBe('border-box')
			expect(metrics.borderStyle, 'visible drop-zone chrome').not.toBe('none')
			expect(metrics.input.height, '44px touch floor').toBeGreaterThanOrEqual(44)
			expect(metrics.input.height, 'input stays one compact row').toBeLessThanOrEqual(64)
			expect(metrics.input.width, 'input fills the form-row content column').toBeGreaterThan(metrics.rowContentWidth - 3)
			expect(metrics.input.width, 'input does not exceed its form row').toBeLessThanOrEqual(metrics.rowContentWidth + 3)
			expect(metrics.input.x, 'input starts inside row').toBeGreaterThanOrEqual(metrics.rowX - 1)
			expect(metrics.input.x + metrics.input.width, 'input stays inside viewport').toBeLessThanOrEqual(width + 1)
			expect(metrics.viewportOverflow, 'no page-level horizontal overflow').toBeLessThanOrEqual(1)

			expect(metrics.pseudo.minHeight, 'native picker button inherits the 44px recipe').toBeGreaterThanOrEqual(44)
			expect(metrics.pseudo.paddingInlineStart, 'picker has real inline padding').toBeGreaterThanOrEqual(10)
			expect(metrics.pseudo.borderWidth, 'picker has button chrome border').toBeGreaterThanOrEqual(1)
			expect(metrics.pseudo.borderRadius, 'picker uses family radius').toBeGreaterThanOrEqual(4)
			expect(metrics.pseudo.fontWeight, 'picker label matches action-button weight').toBeGreaterThanOrEqual(600)
			expect(metrics.pseudo.cursor).toBe('pointer')

			const below = await page.locator('#iv-transfer-import-passphrase').boundingBox()
			expect(below, 'passphrase control exists below').toBeTruthy()
			expect(metrics.input.bottom, 'file input does not overlap the next field').toBeLessThanOrEqual(below.y + 1)

			await page.screenshot({
				path: resolve(OUT, `iv-native-file-input-${width}-${stamp()}.png`),
				fullPage: false,
			})
		})
	}
})
