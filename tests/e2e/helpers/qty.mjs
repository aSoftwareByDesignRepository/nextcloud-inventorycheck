// @ts-check
/**
 * Quantity helpers for specs running on the shared dev instance, where
 * fractional quantities (qty_scale=3) may already be enabled one-way by
 * another lane. Specs must derive expectations from the active scale instead
 * of assuming scale 0 (see documentation/inventorycheck/bugs/
 * 20261102-integration-suite-shared-instance-pollution.md addendum).
 */
import { expect } from '@playwright/test'

/**
 * Active quantity scale read from the rendered app shell
 * (`#app-content[data-iv-qty-scale]`, the same attribute js/app.js reads).
 * Requires the InventoryCheck page to be open.
 *
 * @param {import('@playwright/test').Page} page
 * @returns {Promise<number>} 0 = integer quantities, 3 = milli (fractional)
 */
export async function readQtyScale(page) {
	const el = page.locator('#app-content[data-iv-qty-scale]').first()
	await el.waitFor({ state: 'attached', timeout: 20_000 })
	return Number(await el.getAttribute('data-iv-qty-scale')) || 0
}

/**
 * Display quantity on the wire: a plain number at scale 0, a decimal string
 * once fractional quantities are enabled. Asserts the logical value in both
 * representations instead of pinning the scale-0 type.
 *
 * @param {unknown} actual
 * @param {number} expected logical (display) quantity
 * @param {number} scale
 * @param {string} [label]
 */
export function expectWireQty(actual, expected, scale, label = 'qty') {
	if (scale === 3) {
		expect(typeof actual, `${label} wire type at scale 3`).toBe('string')
		expect(Number(actual), label).toBe(expected)
		return
	}
	expect(actual, label).toBe(expected)
}

/**
 * Storage integer for a logical (display) quantity: unchanged at scale 0,
 * milli units (×1000) at scale 3. For endpoints that return raw storage.
 *
 * @param {number} display
 * @param {number} scale
 * @returns {number}
 */
export function storageQty(display, scale) {
	return scale === 3 ? display * 1000 : display
}
