<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Public;

use OCA\InventoryCheck\Db\InvoicePushMapper;
use OCA\InventoryCheck\Public\IvAttentionReadFacade;
use OCA\InventoryCheck\Service\AccessControlService;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class IvAttentionReadFacadeTest extends TestCase
{
	private function facade(InvoicePushMapper $pushes, bool $isAdmin, ?IUser $user): IvAttentionReadFacade
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('isAppAdmin')->willReturn($isAdmin);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);
		return new IvAttentionReadFacade($pushes, $access, $users, $this->createMock(LoggerInterface::class));
	}

	public function testUnknownUserGetsNothing(): void
	{
		$f = $this->facade($this->createMock(InvoicePushMapper::class), true, null);
		$this->assertSame([], $f->itemsForActor('ghost'));
	}

	public function testNonAdminGetsNothing(): void
	{
		$pushes = $this->createMock(InvoicePushMapper::class);
		$pushes->method('countByStatus')->willReturn(3);
		$f = $this->facade($pushes, false, $this->createMock(IUser::class));
		$this->assertSame([], $f->itemsForActor('picker'));
	}

	public function testAdminSeesPendingAndFailedPushes(): void
	{
		$pushes = $this->createMock(InvoicePushMapper::class);
		$pushes->method('countByStatus')->willReturnCallback(static fn (string $s): int => $s === 'pending' ? 4 : 2);
		$f = $this->facade($pushes, true, $this->createMock(IUser::class));
		$items = $f->itemsForActor('boss');
		$this->assertCount(2, $items);
		$this->assertSame('push_pending', $items[0]['kind']);
		$this->assertSame('attention.invoice_push_pending', $items[0]['labelKey']);
		$this->assertSame(4, $items[0]['count']);
		$this->assertSame('attention.invoice_push_failed', $items[1]['labelKey']);
		$this->assertSame('inventorycheck.page.dashboard', $items[1]['deepLink']);
		$this->assertSame(['kind', 'count', 'labelKey', 'severity', 'deepLink', 'viewCount'], array_keys($items[0]));
	}

	public function testZeroStateIsEmpty(): void
	{
		$pushes = $this->createMock(InvoicePushMapper::class);
		$pushes->method('countByStatus')->willReturn(0);
		$f = $this->facade($pushes, true, $this->createMock(IUser::class));
		$this->assertSame([], $f->itemsForActor('boss'));
	}
}
