// @ts-check
/**
 * Self-seeded license fixture for specs that need the seat/device/status
 * surfaces. The shared lab's installed test license can disappear (another
 * lane's park/restore, a crashed cleanup), so a spec seeds the signed fixture
 * also used by license-webux-proof when no license is effective, and removes
 * only the rows it created afterwards.
 */
import { readFileSync } from 'node:fs'
import { dbSql, dbSqlStrict } from './db.mjs'

const fixture = JSON.parse(
	readFileSync(new URL('../../fixtures/license_iv2.json', import.meta.url), 'utf8'),
)
const CUSTOMER = 'iv-e2e-seed'

/**
 * Ensure an effective license exists (and, when `uid` is given, a seat row for
 * that user). Returns an async cleanup that removes only what this call
 * created.
 *
 * @param {string | null} [uid] seat owner for mobile-route legs
 * @returns {() => Promise<void>}
 */
export function ensureLicenseFixture(uid = null) {
	let seededLicense = false
	let seededSeat = false
	if (Number(dbSqlStrict('SELECT COUNT(*) FROM oc_iv_license_state')) === 0) {
		dbSql(
			'INSERT INTO oc_iv_license_state (customer_id,issued_at,valid_until,mobile_seats,scan_devices,bundle,payload_b64,signature_b64,applied_at,applied_by)'
			+ ` VALUES ('${CUSTOMER}','2026-06-10','2099-01-01',5,2,1,'${fixture.payloadB64}','${fixture.signatureB64}',UNIX_TIMESTAMP(),'iv_atlas');`,
		)
		seededLicense = true
	}
	if (uid) {
		const seats = Number(
			dbSqlStrict(`SELECT COUNT(*) FROM oc_iv_mobile_seats WHERE uid='${uid}'`),
		)
		if (seats === 0) {
			dbSql(
				`INSERT INTO oc_iv_mobile_seats (uid, assigned_at, assigned_by) VALUES ('${uid}', UNIX_TIMESTAMP(), 'iv_atlas');`,
			)
			seededSeat = true
		}
	}
	return async () => {
		if (seededSeat && uid) {
			dbSql(`DELETE FROM oc_iv_mobile_seats WHERE uid='${uid}';`)
		}
		if (seededLicense) {
			dbSql(`DELETE FROM oc_iv_license_state WHERE customer_id='${CUSTOMER}';`)
		}
	}
}
