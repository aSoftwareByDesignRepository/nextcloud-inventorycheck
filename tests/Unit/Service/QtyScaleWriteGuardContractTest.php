<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * Architecture tripwire for the one-way quantity-scale transition. The race
 * is not fixed by the migration transaction alone: conversion and persistence
 * must share one lock domain across HTTP, public facade, CLI, jobs, transfer,
 * and restore entrypoints. These source assertions fail when a future mutator
 * bypasses that protocol instead of rediscovering the corruption in production.
 */
final class QtyScaleWriteGuardContractTest extends TestCase
{
	private function src(string $path): string
	{
		$file = dirname(__DIR__, 3) . '/' . $path;
		self::assertFileExists($file);
		return (string)file_get_contents($file);
	}

	public function testMiddlewareParticipatesForMutatingHttpAndReleasesAfterRender(): void
	{
		$middleware = $this->src('lib/Middleware/AppAccessMiddleware.php');
		self::assertStringContainsString('private readonly ?QtyScaleWriteGuard $qtyWriteGuard', $middleware);
		self::assertStringContainsString('$this->qtyWriteGuard?->enter();', $middleware);
		self::assertStringContainsString('$methodName === \'saveFractional\'', $middleware);
		self::assertStringContainsString('beforeOutput(Controller $controller', $middleware);
		self::assertMatchesRegularExpression('/finally \{\s*\$this->releaseQtyScaleWriteGate\(\);\s*\}/s', $middleware);
		self::assertLessThan(
			strpos($middleware, "str_contains(\$class, 'MobileController')"),
			strpos($middleware, 'isQuantityWriteParticipant($methodName)'),
			'the mobile device-token surface must also enter the write gate',
		);

		$app = $this->src('lib/AppInfo/Application.php');
		self::assertStringContainsString('registerService(QtyScaleWriteGuard::class', $app);
		self::assertMatchesRegularExpression('/new QtyScaleWriteGuard\([\s\S]*?ILockingProvider::class[\s\S]*?IDBConnection::class[\s\S]*?IConfig::class/', $app);
		self::assertMatchesRegularExpression('/new AppAccessMiddleware\([\s\S]*?\$c->get\(QtyScaleWriteGuard::class\)/', $app);
	}

	public function testMigrationExcludesWritersAndBulkRestoreOrTransfer(): void
	{
		$service = $this->src('lib/Service/QtyScaleService.php');
		$qtyPos = strpos($service, 'acquireExclusive(QtyScaleWriteGuard::LOCK_KEY)');
		$backupPos = strpos($service, 'acquireExclusive(UpgradeBackupService::LOCK_KEY)');
		self::assertNotFalse($qtyPos);
		self::assertNotFalse($backupPos);
		self::assertLessThan($backupPos, $qtyPos, 'fixed lock order is qty-scale then backup/transfer');
		self::assertStringContainsString('releaseLock(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE)', $service);
		self::assertStringContainsString('releaseLock(QtyScaleWriteGuard::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE)', $service);

		$guard = (string)file_get_contents(dirname(__DIR__, 3) . '/lib/Service/QtyScaleWriteGuard.php');
		self::assertStringContainsString('refreshQtyScaleAfterGateEntry();', $guard);
		self::assertStringContainsString("->from('appconfig')", $guard);
		self::assertStringContainsString('setAppValue(Application::APP_ID, QtyScale::KEY, $fresh)', $guard);
	}

	public function testLedgerTransactionOwnerAndPublicFacadeStayInsideGate(): void
	{
		$movement = $this->src('lib/Service/MovementService.php');
		self::assertStringContainsString('private readonly ?QtyScaleWriteGuard $qtyWriteGuard', $movement);
		self::assertStringContainsString('$this->qtyWriteGuard->run($runner)', $movement);
		self::assertStringContainsString('The outer transaction owner (HTTP middleware, facade, import, or', $movement);

		$facade = $this->src('lib/Public/StockIssueFacade.php');
		$enter = strpos($facade, '$this->qtyWriteGuard?->enter();');
		$convert = strpos($facade, 'QtyScale::toStorage($this->config');
		$finally = strpos($facade, '$this->qtyWriteGuard?->exit();');
		self::assertNotFalse($enter);
		self::assertNotFalse($convert);
		self::assertNotFalse($finally);
		self::assertLessThan($convert, $enter, 'facade display→storage conversion must occur inside the gate');
		self::assertLessThan($finally, $convert, 'facade gate must span conversion and posting');
	}

	public function testNonHttpMutationEntrypointsArePinnedToAProtectionMechanism(): void
	{
		$rebuild = $this->src('lib/Command/RebuildBalancesCommand.php');
		self::assertStringContainsString('$this->qtyWriteGuard->run($runner)', $rebuild);

		$reservation = $this->src('lib/Service/ReservationService.php');
		self::assertStringContainsString('private readonly ?QtyScaleWriteGuard $qtyWriteGuard', $reservation);
		self::assertStringContainsString('sweepExpiredInner()', $reservation);
		self::assertStringContainsString('$this->qtyWriteGuard->run($runner)', $reservation);

		// Transfer/restore do not use the quantity key; they already share the
		// upgrade-backup key, and the migration takes that key exclusively.
		$transfer = $this->src('lib/ConfigTransfer/TransferService.php');
		self::assertStringContainsString('UpgradeBackupService::LOCK_KEY', $transfer);
		self::assertStringContainsString('ILockingProvider::LOCK_SHARED', $transfer);
		$transferJob = $this->src('lib/BackgroundJob/TransferApplyJob.php');
		self::assertStringContainsString('UpgradeBackupService::LOCK_KEY', $transferJob);
		$backup = $this->src('lib/Service/UpgradeBackupService.php');
		self::assertStringContainsString('self::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE', $backup);

		$scanRoots = ['lib/Command', 'lib/BackgroundJob', 'lib/Public'];
		$needles = [
			'->issue(', '->receive(', '->transfer(', '->adjust(', '->checkout(', '->checkin(',
			'->sweepExpired(', 'applyPending(', 'restoreSnapshot(', 'sumDeltasByPair(',
		];
		$allowed = [
			'RebuildBalancesCommand.php' => true,
			'ConfigImportCommand.php' => true,
			'UpgradeBackupCommand.php' => true,
			'ReservationExpiryJob.php' => true,
			'TransferApplyJob.php' => true,
			'StockIssueFacade.php' => true,
		];
		$violations = [];
		foreach ($scanRoots as $root) {
			foreach (glob(dirname(__DIR__, 3) . '/' . $root . '/*.php') ?: [] as $file) {
				$src = (string)file_get_contents($file);
				foreach ($needles as $needle) {
					if (str_contains($src, $needle) && !isset($allowed[basename($file)])) {
						$violations[] = $root . '/' . basename($file) . ' uses ' . $needle;
					}
				}
			}
		}
		self::assertSame([], $violations, 'new non-HTTP quantity mutator must enter QtyScaleWriteGuard or the backup-lock exclusion domain');
	}

	public function testHttpCoveredQuantityServicesHaveNoUnpinnedNonHttpCallers(): void
	{
		// These services write quantity-census columns or convert display units,
		// but every production caller is an InventoryCheck controller and thus
		// enters AppAccessMiddleware's shared gate before conversion. A direct
		// caller from CLI/background/public API would bypass that boundary and
		// must instead be pinned explicitly with its own guard/backup-lock proof.
		$httpCoveredServices = [
			'CsvImportService',
			'CycleCountService',
			'ItemService',
			'KitService',
			'LoanRequestService',
			'LoanService',
			'OrderSheetService',
		];
		$violations = [];
		foreach (['lib/Command', 'lib/BackgroundJob', 'lib/Public'] as $root) {
			foreach (glob(dirname(__DIR__, 3) . '/' . $root . '/*.php') ?: [] as $file) {
				$src = (string)file_get_contents($file);
				foreach ($httpCoveredServices as $service) {
					if (str_contains($src, $service)) {
						$violations[] = $root . '/' . basename($file) . ' references ' . $service;
					}
				}
			}
		}
		self::assertSame([], $violations);

		foreach ($httpCoveredServices as $service) {
			$src = $this->src('lib/Service/' . $service . '.php');
			self::assertMatchesRegularExpression(
				'/setQty\b|setQtyDelta\b|setQtyAfter\b|setReorderLevel\b|setTargetStock\b|setOrderPackQty\b|setOnOrderQty\b|setSystemQty\b|setQtyCounted\b|setPackQty\b|setReceivedQty\b|setQtyReturned\b|iv_kit_lines|QtyScale::toStorage/',
				$src,
				$service . ' must remain classified as a quantity-writing or quantity-converting service',
			);
		}
	}

}
