// @ts-check
/**
 * native_file_input_unstyled / cramped native picker — executed rendered proof
 * for the transfer dropzone that replaces visible native picker chrome. The
 * gate itself is static; this spec proves the real input stays visually hidden
 * and the keyboard-focusable dropzone stays inside its row at narrow and wide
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
		test(`transfer dropzone rendered alignment ${width}`, async ({ page }) => {
			await page.setViewportSize({ width, height: 800 })
			await login(page, creds)
			await page.goto(`${APP}/settings/transfer`, { waitUntil: 'domcontentloaded' })
			const zone = page.locator('#iv-transfer-dropzone')
			const input = page.locator('#iv-transfer-file')
			await expect(zone).toBeVisible({ timeout: 20_000 })
			await expect(input).toBeAttached()
			await zone.scrollIntoViewIfNeeded()
			await zone.focus()
			await page.waitForTimeout(250)

			const metrics = await zone.evaluate((el) => {
				const cs = getComputedStyle(el)
				const row = el.closest('.iv-form-row')
				const rowCs = row ? getComputedStyle(row) : null
				const r = el.getBoundingClientRect()
				const rowRect = row.getBoundingClientRect()
				const fileInput = document.querySelector('#iv-transfer-file')
				const inputCs = fileInput ? getComputedStyle(fileInput) : null
				const inputRect = fileInput ? fileInput.getBoundingClientRect() : null
				return {
					zone: { x: r.x, y: r.y, width: r.width, height: r.height, bottom: r.bottom },
					rowWidth: rowRect.width,
					rowContentWidth: rowRect.width - parseFloat(rowCs.paddingLeft) - parseFloat(rowCs.paddingRight),
					rowX: rowRect.x,
					display: cs.display,
					flexDirection: cs.flexDirection,
					alignItems: cs.alignItems,
					justifyContent: cs.justifyContent,
					boxSizing: cs.boxSizing,
					borderStyle: cs.borderStyle,
					borderWidth: parseFloat(cs.borderWidth),
					borderRadius: parseFloat(cs.borderTopLeftRadius),
					minHeight: parseFloat(cs.minHeight),
					cursor: cs.cursor,
					outlineWidth: parseFloat(cs.outlineWidth),
					outlineStyle: cs.outlineStyle,
					role: el.getAttribute('role'),
					tabIndex: el.tabIndex,
					inputHiddenClass: fileInput ? fileInput.classList.contains('iv-visually-hidden') : false,
					inputTabIndex: fileInput ? fileInput.tabIndex : 99,
					inputRect: inputRect ? { width: inputRect.width, height: inputRect.height } : null,
					inputPosition: inputCs ? inputCs.position : '',
					viewportOverflow: document.documentElement.scrollWidth - window.innerWidth,
				}
			})

			expect(metrics.role).toBe('button')
			expect(metrics.tabIndex).toBe(0)
			expect(metrics.display, 'dropzone uses the app flex alignment recipe').toBe('flex')
			expect(metrics.flexDirection).toBe('column')
			expect(metrics.alignItems, 'upload affordance is horizontally centered').toBe('center')
			expect(metrics.justifyContent, 'upload affordance is vertically centered').toBe('center')
			expect(metrics.boxSizing).toBe('border-box')
			expect(metrics.borderStyle, 'visible dashed drop-zone chrome').toBe('dashed')
			expect(metrics.borderWidth, 'drop-zone chrome border').toBeGreaterThanOrEqual(1)
			expect(metrics.borderRadius, 'dropzone uses family radius').toBeGreaterThanOrEqual(4)
			expect(metrics.minHeight, 'dropzone touch target floor').toBeGreaterThanOrEqual(44)
			expect(metrics.zone.height, 'dropzone stays compact').toBeLessThanOrEqual(160)
			expect(metrics.cursor).toBe('pointer')
			expect(metrics.outlineStyle, 'keyboard focus ring is rendered').toBe('solid')
			expect(metrics.outlineWidth, 'keyboard focus ring width').toBeGreaterThanOrEqual(2)
			expect(metrics.zone.width, 'dropzone fills the form-row content column').toBeGreaterThan(metrics.rowContentWidth - 3)
			expect(metrics.zone.width, 'dropzone does not exceed its form row').toBeLessThanOrEqual(metrics.rowContentWidth + 3)
			expect(metrics.zone.x, 'dropzone starts inside row').toBeGreaterThanOrEqual(metrics.rowX - 1)
			expect(metrics.zone.x + metrics.zone.width, 'dropzone stays inside viewport').toBeLessThanOrEqual(width + 1)
			expect(metrics.viewportOverflow, 'no page-level horizontal overflow').toBeLessThanOrEqual(1)
			expect(metrics.inputHiddenClass, 'native input remains visually hidden behind the dropzone').toBe(true)
			expect(metrics.inputTabIndex, 'native input is not a second tab stop').toBe(-1)
			expect(metrics.inputPosition, 'visually hidden input is removed from normal layout').toBe('absolute')
			expect(metrics.inputRect.width, 'visually hidden input width is clipped to at most 1px').toBeLessThanOrEqual(1)
			expect(metrics.inputRect.height, 'visually hidden input height is clipped to at most 1px').toBeLessThanOrEqual(1)

			const below = await page.locator('#iv-transfer-import-passphrase').boundingBox()
			expect(below, 'passphrase control exists below').toBeTruthy()
			expect(metrics.zone.bottom, 'dropzone does not overlap the next field').toBeLessThanOrEqual(below.y + 1)

			await page.screenshot({
				path: resolve(OUT, `iv-transfer-dropzone-${width}-${stamp()}.png`),
				fullPage: false,
			})
		})
	}
})
