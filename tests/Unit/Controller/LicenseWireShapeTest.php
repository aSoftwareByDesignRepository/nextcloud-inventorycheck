<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Controller;

use OCA\InventoryCheck\Controller\LicenseController;
use OCA\InventoryCheck\Db\LicenseState;
use OCA\InventoryCheck\Db\LicenseStateMapper;
use OCA\InventoryCheck\Db\MobileSeatMapper;
use OCA\InventoryCheck\Db\ScanDeviceMapper;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\Clock;
use OCA\InventoryCheck\Service\LicenseService;
use OCA\InventoryCheck\Service\LocationAclService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class LicenseWireShapeTest extends TestCase
{
	private function licenseService(LicenseState $state, string $today): LicenseService
	{
		$licenseStates = $this->createMock(LicenseStateMapper::class);
		$licenseStates->method('findSingleton')->willReturn($state);
		$seats = $this->createMock(MobileSeatMapper::class);
		$seats->method('countAll')->willReturn(0);
		$devices = $this->createMock(ScanDeviceMapper::class);
		$devices->method('countActive')->willReturn(0);
		$clock = $this->createMock(Clock::class);
		$clock->method('todayYmd')->willReturn($today);

		return new LicenseService(
			$this->createMock(IDBConnection::class),
			$licenseStates,
			$seats,
			$devices,
			$clock,
			$this->createMock(IUserManager::class),
			$this->createMock(ILockingProvider::class),
			$this->createMock(IConfig::class),
		);
	}

	private function state(string $validUntil): LicenseState
	{
		$state = new LicenseState();
		$state->setCustomerId('customer-1');
		$state->setIssuedAt('2026-01-01');
		$state->setValidUntil($validUntil);
		$state->setMobileSeats(2);
		$state->setScanDevices(3);
		$state->setBundle(true);
		$state->setAppliedAt(123);
		$state->setAppliedBy('admin');
		return $state;
	}

	public function testStatusExposesExpiredNestedSharedPageShape(): void
	{
		$status = $this->licenseService($this->state('2026-01-02'), '2026-01-03')->status();

		$this->assertFalse($status['state']['valid']);
		$this->assertSame('expired', $status['license']['state']);
		$this->assertFalse($status['license']['valid']);
		$this->assertSame('2026-01-02', $status['license']['validUntil']);
	}

	public function testStatusExposesValidNestedSharedPageShape(): void
	{
		$status = $this->licenseService($this->state('2026-01-03'), '2026-01-03')->status();

		$this->assertTrue($status['state']['valid']);
		$this->assertSame('valid', $status['license']['state']);
		$this->assertTrue($status['license']['valid']);
	}

	public function testApplyAndRemoveResponsesCarryExplicitOkEnvelope(): void
	{
		$status = [
			'state' => ['valid' => true, 'mobileSeats' => 2, 'scanDevices' => 1],
			'license' => ['state' => 'valid', 'valid' => true, 'validUntil' => '2027-01-01'],
			'seats' => ['assigned' => 0, 'limit' => 2],
			'devices' => ['active' => 0, 'limit' => 1],
			'mobileAppStatus' => LicenseService::MOBILE_APP_STATUS,
		];
		foreach (['apply', 'remove'] as $method) {
			$request = $this->createMock(IRequest::class);
			$license = $this->createMock(LicenseService::class);
			$access = $this->createMock(AccessControlService::class);
			$acl = $this->createMock(LocationAclService::class);
			$access->method('currentUserId')->willReturn('admin');
			if ($method === 'apply') {
				$request->method('getParam')->with('key', '')->willReturn('IV2.payload.signature');
				$license->expects($this->once())->method('apply')->with('admin', 'IV2.payload.signature')->willReturn($status);
				$license->expects($this->never())->method('remove');
			} else {
				$license->expects($this->once())->method('remove')->willReturn($status);
				$license->expects($this->never())->method('apply');
			}

			$controller = new LicenseController($request, $license, $access, $acl, new NullLogger());
			$response = $controller->{$method}();
			$data = $response->getData();
			$this->assertTrue($data['ok'], $method . ' must satisfy the shared license page success envelope');
			$this->assertSame($status['license'], $data['license']);
			$this->assertSame($status['state'], $data['state']);
		}
	}
}
