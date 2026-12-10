<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Service;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Exception\ConflictException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Shared-side participant in the one-way quantity-scale migration.
 *
 * Writers must enter before converting a display quantity and stay inside
 * until the database transaction that persists the converted value commits or
 * rolls back. QtyScaleService takes the same key exclusively while rescaling
 * the ledger, so an enabled migration cannot interleave with a conversion+
 * write that still believes quantities are integers.
 */
class QtyScaleWriteGuard
{
	public const LOCK_KEY = 'inventorycheck/qty_scale';
	private const LOCK_ATTEMPTS = 80;
	private const LOCK_RETRY_US = 25_000;

	private int $depth = 0;

	public function __construct(
		private readonly ILockingProvider $locking,
		private readonly ?IDBConnection $db = null,
		private readonly ?IConfig $config = null,
	) {
	}

	public function enter(): void
	{
		if ($this->depth > 0) {
			$this->depth++;
			return;
		}

		for ($attempt = 0; $attempt < self::LOCK_ATTEMPTS; $attempt++) {
			try {
				$this->locking->acquireLock(
					self::LOCK_KEY,
					ILockingProvider::LOCK_SHARED,
					'inventorycheck quantity write',
				);
				$this->depth = 1;
				try {
					$this->refreshQtyScaleAfterGateEntry();
				} catch (\Throwable $e) {
					$this->depth = 0;
					$this->locking->releaseLock(self::LOCK_KEY, ILockingProvider::LOCK_SHARED);
					throw $e;
				}
				return;
			} catch (LockedException) {
				usleep(self::LOCK_RETRY_US);
			}
		}

		throw new ConflictException(
			'qty_scale_migration_in_progress',
			'quantity scale migration in progress', // l10n-ok — internal detail; the error envelope renders a localized message mapped by error code
		);
	}

	public function exit(): void
	{
		if ($this->depth <= 0) {
			return;
		}
		$this->depth--;
		if ($this->depth === 0) {
			$this->locking->releaseLock(self::LOCK_KEY, ILockingProvider::LOCK_SHARED);
		}
	}

	/**
	 * The request/process may have loaded appconfig before it blocked on the
	 * migration gate. Re-read the scale after entering the shared critical
	 * section and repair the process-local config cache if it is stale; while
	 * this shared lock is held no migration can commit a newer value.
	 */
	private function refreshQtyScaleAfterGateEntry(): void
	{
		if ($this->db === null || $this->config === null) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('configvalue')
			->from('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter(QtyScale::KEY)));
		$row = $qb->executeQuery()->fetch();
		$fresh = is_array($row) && (string)$row['configvalue'] === '3' ? '3' : '0';
		$cached = $this->config->getAppValue(Application::APP_ID, QtyScale::KEY, '0');
		$cachedCanonical = $cached === '3' ? '3' : '0';
		if ($cachedCanonical !== $fresh) {
			$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, $fresh);
		}
	}

	/**
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public function run(callable $callback): mixed
	{
		$this->enter();
		try {
			return $callback();
		} finally {
			$this->exit();
		}
	}
}
