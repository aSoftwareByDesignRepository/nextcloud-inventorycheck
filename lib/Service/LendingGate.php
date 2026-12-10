<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Service;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Exception\NotFoundException;
use OCP\IDBConnection;
use OCP\IConfig;

/**
 * Org-level on/off for custody/lending (SPEC lending-feature-gate-2026-12-10).
 *
 * Absent key => enabled (default-on): upgrades and fresh installs keep the
 * flagship feature. Reads are committed (no appconfig blob cache) and never
 * request-memoized — a toggle must take effect on the very next read, even in
 * the same request (bug 20261014 stale-read class).
 */
class LendingGate
{
	public const KEY_ENABLED = 'lending_enabled';

	public function __construct(
		private readonly IConfig $config,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * Committed read — see ProductLookupService::committedAppValue for the
	 * stale-blob-cache rationale. One indexed row read, no memoization.
	 */
	private function committedAppValue(string $key, string $default): string
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('configvalue')
			->from('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter($key)));
		$value = $qb->executeQuery()->fetchOne();
		return $value === false ? $default : (string)$value;
	}

	/** Committed write — last writer wins, no stale-snapshot skip (see ProductLookupService). */
	private function setCommittedAppValue(string $key, string $value): void
	{
		$update = $this->db->getQueryBuilder();
		$update->update('appconfig')
			->set('configvalue', $update->createNamedParameter($value))
			->where($update->expr()->eq('appid', $update->createNamedParameter(Application::APP_ID)))
			->andWhere($update->expr()->eq('configkey', $update->createNamedParameter($key)));
		$affected = $update->executeStatement();
		if ($affected > 0) {
			return;
		}
		try {
			$insert = $this->db->getQueryBuilder();
			$insert->insert('appconfig')
				->values([
					'appid' => $insert->createNamedParameter(Application::APP_ID),
					'configkey' => $insert->createNamedParameter($key),
					'configvalue' => $insert->createNamedParameter($value),
				]);
			$insert->executeStatement();
		} catch (\Throwable) {
			// Concurrent insert — row exists; force the final value.
			$retry = $this->db->getQueryBuilder();
			$retry->update('appconfig')
				->set('configvalue', $retry->createNamedParameter($value))
				->where($retry->expr()->eq('appid', $retry->createNamedParameter(Application::APP_ID)))
				->andWhere($retry->expr()->eq('configkey', $retry->createNamedParameter($key)));
			$retry->executeStatement();
		}
	}

	/** Absent => enabled (default-on). Never memoized. */
	public function isEnabled(): bool
	{
		return $this->committedAppValue(self::KEY_ENABLED, '1') === '1';
	}

	/** @throws NotFoundException when lending is disabled */
	public function requireEnabled(): void
	{
		if (!$this->isEnabled()) {
			throw new NotFoundException('lending_disabled');
		}
	}

	public function setEnabled(bool $enabled): void
	{
		$this->setCommittedAppValue(self::KEY_ENABLED, $enabled ? '1' : '0');
	}
}
