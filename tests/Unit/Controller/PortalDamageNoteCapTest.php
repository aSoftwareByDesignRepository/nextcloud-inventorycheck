<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Controller;

use OCA\InventoryCheck\Controller\PortalController;
use OCA\InventoryCheck\Db\BalanceMapper;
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
use OCA\InventoryCheck\Util\DamageNote;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Notification\IManager;
use OCP\Security\Bruteforce\IThrottler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * MOMOS F2: damage_note is a bounded "recent history" — appends beyond
 * the cumulative cap must not grow the column (storage DoS via portal).
 */
final class PortalDamageNoteCapTest extends TestCase
{
	private const NOW = 1_800_000_000;

	private LoanMapper&MockObject $loans;

	private function controller(string $note): PortalController
	{
		$this->loans = $this->createMock(LoanMapper::class);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => ['note' => $note][$key] ?? $default,
		);
		$request->method('getRemoteAddress')->willReturn('203.0.113.7');

		$tokens = $this->createMock(MemberTokenService::class);
		$person = new Person();
		$person->setId(7);
		$person->setDisplayName('Mara Member');
		$tokens->method('resolve')->willReturnCallback(
			static fn (string $raw) => $raw === 'ivm_good' ? [$person, new MemberToken()] : null,
		);
		$clock = $this->createMock(Clock::class);
		$clock->method('now')->willReturn(self::NOW);
		$throttler = $this->createMock(IThrottler::class);
		$throttler->method('sleepDelayOrThrowOnMax')->willReturn(0);

		return new PortalController(
			$request, $tokens,
			$this->createMock(LoanRequestService::class),
			$this->loans,
			$this->createMock(ItemMapper::class),
			$this->createMock(ReservationMapper::class),
			$this->createMock(BalanceMapper::class),
			$this->createMock(AccessControlService::class),
			$this->createMock(IConfig::class),
			$throttler, $clock,
			$this->createMock(NotifyLogMapper::class),
			$this->createMock(IManager::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testDamageNoteRejectsBeyondCumulativeCap(): void
	{
		$ctl = $this->controller('fresh crack at the handle');
		$loan = new Loan();
		$loan->setId(11);
		$loan->setPersonId(7);
		$loan->setItemId(5);
		$loan->setLocationId(1);
		// Column already at the ceiling from earlier reports.
		$loan->setDamageNote(str_repeat('y', DamageNote::MAX_BYTES));
		$this->loans->method('findById')->with(11)->willReturn($loan);
		$this->loans->expects($this->once())->method('update')
			->with(self::callback(
				static fn (Loan $l) => strlen((string)$l->getDamageNote()) <= DamageNote::MAX_BYTES
					&& str_ends_with((string)$l->getDamageNote(), 'fresh crack at the handle')
			));

		$res = $ctl->damageReport('ivm_good', 11);
		self::assertSame(200, $res->getStatus());
	}
}
