<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Service;

use OCA\InventoryCheck\Exception\ConflictException;
use OCA\InventoryCheck\Service\QtyScaleWriteGuard;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;

final class QtyScaleWriteGuardTest extends TestCase
{
	public function testNestedScopesAcquireOnceAndReleaseOnce(): void
	{
		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->once())
			->method('acquireLock')
			->with(QtyScaleWriteGuard::LOCK_KEY, ILockingProvider::LOCK_SHARED, 'inventorycheck quantity write');
		$locking->expects($this->once())
			->method('releaseLock')
			->with(QtyScaleWriteGuard::LOCK_KEY, ILockingProvider::LOCK_SHARED);

		$guard = new QtyScaleWriteGuard($locking);
		$guard->enter();
		self::assertSame('inner', $guard->run(static fn (): string => 'inner'));
		$guard->exit();
	}

	public function testRunReleasesWhenCallbackThrows(): void
	{
		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->once())->method('acquireLock');
		$locking->expects($this->once())->method('releaseLock');
		$guard = new QtyScaleWriteGuard($locking);
		try {
			$guard->run(static function (): void {
				throw new \RuntimeException('boom');
			});
			self::fail('callback exception must propagate');
		} catch (\RuntimeException $e) {
			self::assertSame('boom', $e->getMessage());
		}
	}

	public function testContendedSharedLockIsRetried(): void
	{
		$locking = $this->createMock(ILockingProvider::class);
		$attempts = 0;
		$locking->expects($this->exactly(2))
			->method('acquireLock')
			->willReturnCallback(static function () use (&$attempts): void {
				$attempts++;
				if ($attempts === 1) {
					throw new LockedException(QtyScaleWriteGuard::LOCK_KEY);
				}
			});
		$locking->expects($this->once())->method('releaseLock');

		$guard = new QtyScaleWriteGuard($locking);
		self::assertSame(7, $guard->run(static fn (): int => 7));
		self::assertSame(2, $attempts);
	}

	public function testExhaustedContentionFailsClosedWithStableConflictCode(): void
	{
		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')
			->willThrowException(new LockedException(QtyScaleWriteGuard::LOCK_KEY));
		$locking->expects($this->never())->method('releaseLock');

		try {
			(new QtyScaleWriteGuard($locking))->enter();
			self::fail('contended write gate must fail closed');
		} catch (ConflictException $e) {
			self::assertSame('qty_scale_migration_in_progress', $e->getErrorCode());
		}
	}

}
