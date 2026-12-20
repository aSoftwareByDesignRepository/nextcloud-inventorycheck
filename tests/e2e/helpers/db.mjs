/**
 * Shared MariaDB access for e2e specs.
 *
 * The specs need to seed/backdate/clean rows the API cannot express (e.g.
 * created_at = 1 for the dead-stock window). They used to hardcode
 * `-pnextcloud_password`, which silently broke when the dev instance's DB
 * password changed: every dbSql() returned '' and tests failed downstream
 * ("backdated item appears as dead stock", journal head 0) or left residue
 * behind because teardown never ran.
 *
 * Credentials are read from the mariadb container's own environment, so the
 * helper cannot drift from the running instance. SQL is passed as an env
 * value (execFile, no outer shell) and expanded quoted by the inner shell.
 */
import { execFileSync } from 'node:child_process'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

// helpers -> e2e -> tests -> inventorycheck -> apps (docker compose walks up
// to nextcloud/docker-compose.yml from here)
const COMPOSE_CWD = resolve(dirname(fileURLToPath(import.meta.url)), '../../../..')

const INNER = 'exec mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" -N -B -e "$IV_SQL"'

/** Run SQL; returns trimmed stdout, or '' on any failure (callers decide). */
export function dbSql(sql) {
	try {
		return execFileSync('docker', [
			'compose', 'exec', '-T', '-e', `IV_SQL=${sql}`, 'mariadb',
			'sh', '-c', INNER,
		], { cwd: COMPOSE_CWD, encoding: 'utf8', timeout: 60_000 }).trim()
	} catch {
		return ''
	}
}

/** Run SQL that must succeed; throws with the real DB error otherwise. */
export function dbSqlStrict(sql) {
	return execFileSync('docker', [
		'compose', 'exec', '-T', '-e', `IV_SQL=${sql}`, 'mariadb',
		'sh', '-c', INNER,
	], { cwd: COMPOSE_CWD, encoding: 'utf8', timeout: 60_000 }).trim()
}
