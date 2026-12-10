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
 * C1: one-time, irreversible ×1000 rescale of every stored quantity column
 * so the ledger can represent up to 3 decimal places.
 *
 * Guarded by an exclusive lock plus a re-check of the persisted scale after
 * acquiring it (double-checked locking), so two concurrent enable calls —
 * or a retry after a slow request — can never multiply the ledger twice.
 * Quantity writers share the same lock key through QtyScaleWriteGuard; bulk
 * restore/transfer paths are excluded through the upgrade-backup lock.
 * There is deliberately no disable path: once columns are rescaled,
 * reversing it would require re-deriving whether stored precision was real
 * or an artefact of the scale, which is not safely invertible.
 */
class QtyScaleService
{
	private const LOCK_ATTEMPTS = 40;
	private const LOCK_RETRY_US = 25_000;

	/**
	 * Complete quantity-column census rescaled on enable. Money/minor-unit
	 * columns and counters are deliberately absent; NULLs stay NULL because
	 * arithmetic on NULL is NULL.
	 *
	 * @var array<string, list<string>>
	 */
	public const QUANTITY_TABLE_COLUMNS = [
		'iv_balances' => ['qty'],
		'iv_movements' => ['qty_delta', 'qty_after'],
		'iv_items' => ['reorder_level', 'target_stock', 'order_pack_qty', 'on_order_qty', 'repair_qty'],
		'iv_cc_line' => ['system_qty', 'qty_counted'],
		'iv_item_suppliers' => ['pack_qty'],
		'iv_order_sheet_lines' => ['qty', 'received_qty'],
		'iv_kit_lines' => ['qty'],
		'iv_loans' => ['qty', 'qty_returned'],
		'iv_loan_requests' => ['qty'],
		'iv_reservations' => ['qty'],
	];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly IConfig $config,
		private readonly ILockingProvider $locking,
	) {
	}

	/**
	 * @return array{qtyScale: int, changed: bool}
	 */
	public function enableFractional(): array
	{
		if (QtyScale::current($this->config) === QtyScale::SCALE_MILLI) {
			return ['qtyScale' => QtyScale::SCALE_MILLI, 'changed' => false];
		}

		$this->acquireMigrationLocks();
		try {
			// Re-check inside the lock: a concurrent request may have
			// finished the migration while we were waiting for it — never
			// double-migrate the ledger.
			if (QtyScale::current($this->config) === QtyScale::SCALE_MILLI) {
				return ['qtyScale' => QtyScale::SCALE_MILLI, 'changed' => false];
			}

			$this->db->beginTransaction();
			try {
				$prefix = (string)$this->config->getSystemValue('dbtableprefix', 'oc_');
				foreach (self::QUANTITY_TABLE_COLUMNS as $table => $columns) {
					if ($this->db->tableExists($table)) {
						$this->multiply($prefix, $table, $columns);
					}
				}
				$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, (string)QtyScale::SCALE_MILLI);
				$this->db->commit();
			} catch (\Throwable $e) {
				if ($this->db->inTransaction()) {
					$this->db->rollBack();
				}
				throw $e;
			}

			return ['qtyScale' => QtyScale::SCALE_MILLI, 'changed' => true];
		} finally {
			$this->locking->releaseLock(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE);
			$this->locking->releaseLock(QtyScaleWriteGuard::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** @param list<string> $columns */
	private function multiply(string $prefix, string $table, array $columns): void
	{
		$sets = implode(', ', array_map(
			static fn (string $c): string => $c . ' = ' . $c . ' * ' . QtyScale::FACTOR,
			$columns,
		));
		$this->db->executeStatement('UPDATE ' . $prefix . $table . ' SET ' . $sets);
	}

	private function acquireMigrationLocks(): void
	{
		// Quantity writers share QtyScaleWriteGuard::LOCK_KEY. Backup restore and
		// config transfer instead share UpgradeBackupService::LOCK_KEY. The
		// migration must exclude both families; no writer takes these locks in
		// the reverse order, so this fixed order cannot deadlock.
		$this->acquireExclusive(QtyScaleWriteGuard::LOCK_KEY);
		try {
			$this->acquireExclusive(UpgradeBackupService::LOCK_KEY);
		} catch (\Throwable $e) {
			$this->locking->releaseLock(QtyScaleWriteGuard::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE);
			throw $e;
		}
	}

	private function acquireExclusive(string $key): void
	{
		for ($i = 0; $i < self::LOCK_ATTEMPTS; $i++) {
			try {
				$this->locking->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
				if (!$this->locking->isLocked($key, ILockingProvider::LOCK_EXCLUSIVE)) {
					// NoopLockingProvider (filelocking.enabled=false) cannot isolate
					// conversion+write from the table rescale. Refuse the irreversible
					// migration instead of silently accepting a mixed-scale ledger.
					$this->locking->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
					throw new ConflictException('qty_scale_locking_unavailable');
				}
				return;
			} catch (LockedException) {
				usleep(self::LOCK_RETRY_US);
			}
		}
		throw new ConflictException('qty_scale_migration_in_progress');
	}
}
