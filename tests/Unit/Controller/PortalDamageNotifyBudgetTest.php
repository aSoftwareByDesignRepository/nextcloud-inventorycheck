<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Controller;

use OCA\InventoryCheck\Controller\PortalController;
use OCA\InventoryCheck\Db\BalanceMapper;
use OCA\InventoryCheck\Db\Item;
use OCA\InventoryCheck\Db\ItemMapper;
use OCA\InventoryCheck\Db\Loan;
use OCA\InventoryCheck\Db\LoanMapper;
use OCA\InventoryCheck\Db\MemberToken;
use OCA\InventoryCheck\Db\NotifyLogMapper;
use OCA\InventoryCheck\Db\Person;
use OCA\InventoryCheck\Db\ReservationMapper;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\Clock;
use OCA\InventoryCheck\Service\LoanRequestService;
use OCA\InventoryCheck\Service\MemberTokenService;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Notification\IManager;
use OCP\Security\Bruteforce\IThrottler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * MOMOS F1: damage reports must not scale as recipients × loans × days —
 * the notify budget sits on the person (attacker-uncontrolled), capped at
 * 5 distinct loans/day via loandmgday:{person}:{loan}:{day} markers.
 */
final class PortalDamageNotifyBudgetTest extends TestCase
{
	private const NOW = 1_800_000_000;

	private LoanMapper&MockObject $loans;
	private NotifyLogMapper&MockObject $notifyLog;
	private IManager&MockObject $notifications;

	private function controller(): PortalController
	{
		$this->loans = $this->createMock(LoanMapper::class);
		$this->notifyLog = $this->createMock(NotifyLogMapper::class);
		$this->notifications = $this->createMock(IManager::class);

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => ['note' => 'cracked case'][$key] ?? $default,
		);
		$request->method('getRemoteAddress')->willReturn('203.0.113.7');

		$tokens = $this->createMock(MemberTokenService::class);
		$person = new Person();
		$person->setId(7);
		$person->setDisplayName('Mara Member');
		$tokens->method('resolve')->willReturnCallback(
			static fn (string $raw) => $raw === 'ivm_good' ? [$person, new MemberToken()] : null,
		);

		$access = $this->createMock(AccessControlService::class);
		$access->method('getJsonIdList')->willReturnCallback(
			static fn (string $key) => $key === AccessControlService::KEY_OFFICE_USER_IDS ? ['office1']
				: ($key === AccessControlService::KEY_APP_ADMINS ? ['admin1'] : []),
		);
		$clock = $this->createMock(Clock::class);
		$clock->method('now')->willReturn(self::NOW);
		$throttler = $this->createMock(IThrottler::class);
		$throttler->method('sleepDelayOrThrowOnMax')->willReturn(0);

		return new PortalController(
			$request, $tokens,
			$this->createMock(LoanRequestService::class),
			$this->loans,
			$this->items(),
			$this->createMock(ReservationMapper::class),
			$this->createMock(BalanceMapper::class),
			$access,
			$this->createMock(IConfig::class),
			$throttler, $clock,
			$this->notifyLog, $this->notifications,
			$this->createMock(IURLGenerator::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	private function items(): ItemMapper&MockObject
	{
		$items = $this->createMock(ItemMapper::class);
		$item = new Item();
		$item->setId(5);
		$item->setName('Drill');
		$items->method('findById')->willReturn($item);
		return $items;
	}

	private function ownLoan(): Loan
	{
		$loan = new Loan();
		$loan->setId(11);
		$loan->setPersonId(7);
		$loan->setItemId(5);
		$loan->setLocationId(1);
		return $loan;
	}

	public function testDamageReportsBeyondDailyBudgetDoNotNotify(): void
	{
		$ctl = $this->controller();
		$this->loans->method('findById')->with(11)->willReturn($this->ownLoan());
		// Budget spent: 5 loan-days already notified for this person.
		$this->notifyLog->method('countByDedupePrefix')
			->with('loandmgday:7:')
			->willReturn(5);
		$this->notifyLog->expects($this->never())->method('tryInsert');
		$this->notifications->expects($this->never())->method('notify');
		// The report itself still lands — only the fan-out is budgeted.
		$this->loans->expects($this->once())->method('update');

		$res = $ctl->damageReport('ivm_good', 11);
		self::assertSame(200, $res->getStatus());
	}

	public function testSecondReportOnSameLoanDoesNotRecount(): void
	{
		$ctl = $this->controller();
		$this->loans->method('findById')->with(11)->willReturn($this->ownLoan());
		$this->notifyLog->method('countByDedupePrefix')->willReturn(1);
		// Marker row already exists for (person 7, loan 11, today).
		$this->notifyLog->expects($this->once())->method('tryInsert')
			->with(self::callback(
				static fn (string $k) => str_starts_with($k, 'loandmgday:7:11:')
			))
			->willReturn(false);
		$this->notifications->expects($this->never())->method('notify');

		$res = $ctl->damageReport('ivm_good', 11);
		self::assertSame(200, $res->getStatus());
	}

	public function testFirstReportUnderBudgetNotifies(): void
	{
		$ctl = $this->controller();
		$this->loans->method('findById')->with(11)->willReturn($this->ownLoan());
		$this->notifyLog->method('countByDedupePrefix')->willReturn(0);
		$this->notifyLog->method('tryInsert')->willReturn(true);
		$notification = $this->createMock(\OCP\Notification\INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();
		$notification->method('setMessage')->willReturnSelf();
		$notification->method('setLink')->willReturnSelf();
		$this->notifications->method('createNotification')->willReturn($notification);
		$this->notifications->expects($this->exactly(2))->method('notify');

		$res = $ctl->damageReport('ivm_good', 11);
		self::assertSame(200, $res->getStatus());
	}
}
