<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Controller;

use OCA\InventoryCheck\Controller\ConfigController;
use OCA\InventoryCheck\Db\LoanMapper;
use OCA\InventoryCheck\Db\LoanRequestMapper;
use OCA\InventoryCheck\Db\ReservationMapper;
use OCA\InventoryCheck\Exception\PermissionDeniedException;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\LendingGate;
use OCA\InventoryCheck\Service\LocationAclService;
use OCA\InventoryCheck\Service\LowStockService;
use OCA\InventoryCheck\Service\ProductLookupService;
use OCA\InventoryCheck\Service\QtyScaleService;
use OCA\InventoryCheck\Service\RestockConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * FM-03 disable guard (SPEC lending-feature-gate-2026-12-10), exact-count
 * unit legs: AC-8 (open loans → 409 + counts, no write), AC-9 (only member
 * tokens outstanding → 200; the controller holds no token mapper, so tokens
 * can never block), AC-10 (office non-admin → PermissionDenied before any
 * count read or write).
 */
final class ConfigLendingGateTest extends TestCase
{
	/** @var IRequest&MockObject */
	private IRequest $request;
	/** @var AccessControlService&MockObject */
	private AccessControlService $access;
	/** @var LendingGate&MockObject */
	private LendingGate $gate;
	/** @var LoanMapper&MockObject */
	private LoanMapper $loanMapper;
	/** @var LoanRequestMapper&MockObject */
	private LoanRequestMapper $loanRequestMapper;
	/** @var ReservationMapper&MockObject */
	private ReservationMapper $reservationMapper;

	private ConfigController $controller;

	protected function setUp(): void
	{
		parent::setUp();
		$this->request = $this->createMock(IRequest::class);
		$this->access = $this->createMock(AccessControlService::class);
		$this->gate = $this->createMock(LendingGate::class);
		$this->loanMapper = $this->createMock(LoanMapper::class);
		$this->loanRequestMapper = $this->createMock(LoanRequestMapper::class);
		$this->reservationMapper = $this->createMock(ReservationMapper::class);

		$lowStock = $this->createMock(LowStockService::class);
		$lowStock->method('isPerLocationHintEnabled')->willReturn(false);
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('');

		$this->access->method('currentUserId')->willReturn('admin');
		$this->access->method('getJsonIdList')->willReturn([]);
		$this->gate->method('isEnabled')->willReturn(true);

		$this->controller = new ConfigController(
			$this->request,
			$this->access,
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$lowStock,
			$this->createMock(QtyScaleService::class),
			$this->createMock(LocationAclService::class),
			$this->createMock(ProductLookupService::class),
			$config,
			$this->createMock(\Psr\Log\LoggerInterface::class),
			new RestockConfig($config),
			$this->gate,
			$this->loanMapper,
			$this->loanRequestMapper,
			$this->reservationMapper,
		);
	}

	private function counts(int $loans, int $requests, int $reservations): void
	{
		$this->loanMapper->method('countOpen')->willReturn($loans);
		$this->loanRequestMapper->method('countPending')->willReturn($requests);
		$this->reservationMapper->method('countReserved')->willReturn($reservations);
	}

	public function testDisableWithOpenLoansRefusedExactCountsNoWrite(): void
	{
		$this->counts(2, 0, 0);
		$this->request->method('getParams')->willReturn(['enabled' => false]);
		$this->gate->expects($this->never())->method('setEnabled');

		$resp = $this->controller->saveLending();

		$this->assertSame(409, $resp->getStatus());
		$data = $resp->getData();
		$this->assertSame('lending_has_open_obligations', $data['error']['code']);
		$this->assertSame(2, $data['openLoans']);
		$this->assertSame(0, $data['openRequests']);
		$this->assertSame(0, $data['openReservations']);
	}

	public function testDisableWithPendingRequestRefused(): void
	{
		$this->counts(0, 1, 0);
		$this->request->method('getParams')->willReturn(['enabled' => false]);
		$this->gate->expects($this->never())->method('setEnabled');

		$resp = $this->controller->saveLending();

		$this->assertSame(409, $resp->getStatus());
		$this->assertSame(1, $resp->getData()['openRequests']);
	}

	public function testDisableWithReservedReservationRefused(): void
	{
		$this->counts(0, 0, 3);
		$this->request->method('getParams')->willReturn(['enabled' => false]);
		$this->gate->expects($this->never())->method('setEnabled');

		$resp = $this->controller->saveLending();

		$this->assertSame(409, $resp->getStatus());
		$this->assertSame(3, $resp->getData()['openReservations']);
	}

	public function testDisableWithZeroObligationsSucceedsTokensDoNotBlock(): void
	{
		// AC-9: outstanding member tokens are dormant/revocable, not
		// obligations — no token count is consulted on this path at all.
		$this->counts(0, 0, 0);
		$this->request->method('getParams')->willReturn(['enabled' => false]);
		$this->gate->expects($this->once())->method('setEnabled')->with(false);

		$resp = $this->controller->saveLending();

		$this->assertSame(200, $resp->getStatus());
		// index() re-reads the gate for the response payload (stubbed true
		// here); the setEnabled(false) expectation above is the dispatch proof.
		$this->assertArrayHasKey('lendingEnabled', $resp->getData());
	}

	public function testEnableNeverRefusesAndNeverCounts(): void
	{
		$this->loanMapper->expects($this->never())->method('countOpen');
		$this->loanRequestMapper->expects($this->never())->method('countPending');
		$this->reservationMapper->expects($this->never())->method('countReserved');
		$this->request->method('getParams')->willReturn(['enabled' => true]);
		$this->gate->expects($this->once())->method('setEnabled')->with(true);

		$resp = $this->controller->saveLending();

		$this->assertSame(200, $resp->getStatus());
		$this->assertTrue($resp->getData()['lendingEnabled']);
	}

	public function testNonAdminRefusedBeforeAnyCountOrWrite(): void
	{
		$this->access->method('requireAppAdmin')
			->willThrowException(new PermissionDeniedException());
		$this->loanMapper->expects($this->never())->method('countOpen');
		$this->gate->expects($this->never())->method('setEnabled');
		$this->request->method('getParams')->willReturn(['enabled' => false]);

		$this->expectException(PermissionDeniedException::class);
		$this->controller->saveLending();
	}
}
