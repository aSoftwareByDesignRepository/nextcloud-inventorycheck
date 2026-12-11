<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Service;

use OCA\InventoryCheck\Db\LicenseState;
use OCA\InventoryCheck\Db\MobileSeat;
use OCA\InventoryCheck\Db\ScanDevice;
use OCA\InventoryCheck\Exception\AppAccessDeniedException;
use OCA\InventoryCheck\Exception\MobileGateException;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\Clock;
use OCA\InventoryCheck\Service\LicenseService;
use OCA\InventoryCheck\Service\LocationAclService;
use OCA\InventoryCheck\Service\MobileGateService;
use OCA\InventoryCheck\Service\ProductLookupService;
use OCA\InventoryCheck\Service\LendingGate;
use OCA\InventoryCheck\Service\QtyScale;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

final class MobileGateServiceTest extends TestCase
{
	private LicenseService $license;
	private AccessControlService $access;
	private Clock $clock;
	private IConfig $config;
	private LocationAclService $locationAcl;
	private ProductLookupService $productLookup;
	private LendingGate $lendingGate;
	private MobileGateService $gate;

	protected function setUp(): void
	{
		parent::setUp();
		$this->license = $this->createMock(LicenseService::class);
		$this->access = $this->createMock(AccessControlService::class);
		$this->access->method('isOffice')->willReturn(false);
		$this->clock = $this->createMock(Clock::class);
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getAppValue')->willReturn('0');
		$this->clock->method('todayYmd')->willReturn('2026-07-24');
		$this->locationAcl = $this->createMock(LocationAclService::class);
		$this->locationAcl->method('visibleLocationIds')->willReturn(null);
		$this->locationAcl->method('isEnabled')->willReturn(false);
		$this->locationAcl->method('isDevicesStrict')->willReturn(false);
		$this->productLookup = $this->createMock(ProductLookupService::class);
		$this->lendingGate = $this->createMock(LendingGate::class);
		$this->lendingGate->method('isEnabled')->willReturn(true);
		$this->gate = new MobileGateService(
			$this->license,
			$this->access,
			$this->clock,
			$this->config,
			$this->locationAcl,
			$this->productLookup,
			$this->lendingGate,
		);
	}

	public function testAssertGateMissingLicense(): void
	{
		$this->access->method('canUseApp')->willReturn(true);
		$this->license->method('findSingletonState')->willReturn(null);
		$this->expectException(MobileGateException::class);
		try {
			$this->gate->assertGate('alice', null);
		} catch (MobileGateException $e) {
			$this->assertSame('license_missing', $e->getErrorCode());
			throw $e;
		}
	}

	public function testAssertGateSeatRequired(): void
	{
		$this->access->method('canUseApp')->willReturn(true);
		$state = $this->validState(2, 1);
		$this->license->method('findSingletonState')->willReturn($state);
		$this->license->method('findSeatByUid')->willReturn(null);
		$this->expectException(MobileGateException::class);
		try {
			$this->gate->assertGate('alice', null);
		} catch (MobileGateException $e) {
			$this->assertSame('seat_required', $e->getErrorCode());
			throw $e;
		}
	}

	public function testAssertGateAppAccessDenied(): void
	{
		$this->access->method('canUseApp')->willReturn(false);
		$this->access->method('denialReasonWhenCannotUseApp')->willReturn('restriction');
		$this->expectException(AppAccessDeniedException::class);
		$this->gate->assertGate('bob', null);
	}

	public function testAssertGateDeviceWithinLimitPasses(): void
	{
		$state = $this->validState(0, 2);
		$device = new ScanDevice();
		$device->setId(5);
		$device->setPairedAt(100);
		$device->setActive(true);
		$this->license->method('findSingletonState')->willReturn($state);
		$this->license->method('pairedActiveDevices')->willReturn([$device]);
		$this->gate->assertGate(null, $device);
		$this->addToAssertionCount(1);
	}

	public function testBootstrapReportsSeatFlags(): void
	{
		$state = $this->validState(1, 0);
		$seat = new MobileSeat();
		$seat->setId(9);
		$seat->setUid('alice');
		$seat->setAssignedAt(50);
		$this->license->method('findSingletonState')->willReturn($state);
		$this->license->method('findSeatByUid')->with('alice')->willReturn($seat);
		$this->license->method('allSeats')->willReturn([$seat]);
		$boot = $this->gate->bootstrap('alice', null);
		$this->assertTrue($boot['seatAssigned']);
		$this->assertTrue($boot['seatWithinLimit']);
		$this->assertFalse($boot['devicePaired']);
		$this->assertSame(LicenseService::MOBILE_APP_STATUS, $boot['mobileAppStatus']);
		// Breaking-change floor: integer qty_scale → BASE (1). Additive waves
		// (itemPhoto/today/orderSheets) must NOT raise it — shipped companions
		// discover them via capabilities.* and never floor-out on them.
		$this->assertSame(1, $boot['companionApi']);
		$this->assertTrue($boot['capabilities']['locationByCode']);
		$this->assertTrue($boot['capabilities']['reasonCodes']);
		$this->assertArrayHasKey('reasonCodes', $boot);
		$this->assertTrue($boot['capabilities']['csv']);
		$this->assertTrue($boot['capabilities']['photos']);
		$this->assertTrue($boot['capabilities']['itemPhoto']);
		$this->assertTrue($boot['capabilities']['cycleCount']);
		$this->assertTrue($boot['capabilities']['bulkLabels']);
		$this->assertFalse($boot['locationAclEnabled']);
		$this->assertFalse($boot['locationAclDevicesStrict']);
		$this->assertNull($boot['deviceLocationIds']);
		$this->assertFalse($boot['deviceLocationUnbound']);
		$this->assertTrue($boot['capabilities']['deviceLocationAcl']);
		$this->assertTrue($boot['capabilities']['deviceLocationStrict']);
		// C-3 Heute feeds: expiring lots for every gated caller; the mocked
		// non-office seat must NOT see Chef-Blick money (NN-01, fail-closed).
		$this->assertTrue($boot['capabilities']['expiringLots']);
		$this->assertFalse($boot['capabilities']['todayChefView']);
	}

	public function testBootstrapLoansCapabilityMirrorsLendingGate(): void
	{
		// Enabled (setUp mock): advertised, alongside lendingEnabled.
		$boot = $this->gate->bootstrap('alice', null);
		$this->assertTrue($boot['lendingEnabled']);
		$this->assertTrue($boot['capabilities']['loans']);

		// Disabled: fail-closed — the flag must not advertise loan flows
		// while the org gate is off (routes still exist and 404; no
		// client may render from capabilities.loans alone). Old servers
		// send neither key, which the companion already handles.
		$disabledGate = $this->createMock(LendingGate::class);
		$disabledGate->method('isEnabled')->willReturn(false);
		$gate = new MobileGateService(
			$this->license,
			$this->access,
			$this->clock,
			$this->config,
			$this->locationAcl,
			$this->productLookup,
			$disabledGate,
		);
		$bootOff = $gate->bootstrap('alice', null);
		$this->assertFalse($bootOff['lendingEnabled']);
		$this->assertFalse($bootOff['capabilities']['loans']);
	}

	public function testBootstrapCompanionApiFloorRisesOnlyOnFractionalQty(): void
	{
		// Default (integer) scale → floor BASE=1; additive milestones stay on
		// capabilities only, so a released companion never gates out.
		$boot = $this->gate->bootstrap('alice', null);
		$this->assertSame(1, $boot['companionApi']);
		$this->assertTrue($boot['capabilities']['itemPhoto']);
		$this->assertTrue($boot['capabilities']['expiringLots']);
		$this->assertTrue($boot['capabilities']['orderSheets']);
		$this->assertSame(0, $boot['capabilities']['qtyScale']);

		// qty_scale=3 is the one breaking wire change: qty fields move to
		// milli-units, so the floor must rise to FRACTIONAL=2 for binaries
		// that cannot parse them.
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, string $default = '') => $key === QtyScale::KEY ? '3' : $default,
		);
		$gate = new MobileGateService(
			$this->license,
			$this->access,
			$this->clock,
			$config,
			$this->locationAcl,
			$this->productLookup,
			$this->lendingGate,
		);
		$fractionalBoot = $gate->bootstrap('alice', null);
		$this->assertSame(2, $fractionalBoot['companionApi']);
		$this->assertSame(3, $fractionalBoot['capabilities']['qtyScale']);
	}

	public function testBootstrapAdvertisesChefViewOnlyForOfficeSeats(): void
	{
		$state = $this->validState(1, 0);
		$seat = new MobileSeat();
		$seat->setId(9);
		$seat->setUid('boss');
		$seat->setAssignedAt(50);
		$this->license->method('findSingletonState')->willReturn($state);
		$this->license->method('findSeatByUid')->with('boss')->willReturn($seat);
		$this->license->method('allSeats')->willReturn([$seat]);
		$officeAccess = $this->createMock(AccessControlService::class);
		$officeAccess->method('isOffice')->with('boss')->willReturn(true);
		$gate = new MobileGateService(
			$this->license,
			$officeAccess,
			$this->clock,
			$this->config,
			$this->locationAcl,
			$this->productLookup,
			$this->lendingGate,
		);
		$boot = $gate->bootstrap('boss', null);
		$this->assertTrue($boot['isOffice']);
		$this->assertTrue($boot['capabilities']['todayChefView']);
	}

	public function testBootstrapNeverAdvertisesChefViewToDevices(): void
	{
		$state = $this->validState(0, 1);
		$device = new ScanDevice();
		$device->setId(11);
		$device->setPairedAt(100);
		$device->setActive(true);
		$this->license->method('findSingletonState')->willReturn($state);
		$boot = $this->gate->bootstrap(null, $device);
		// Device callers have no uid → isOffice false → flag must be false.
		$this->assertFalse($boot['isOffice']);
		$this->assertFalse($boot['capabilities']['todayChefView']);
	}

	public function testBootstrapReportsDeviceLocationGrants(): void
	{
		$state = $this->validState(0, 1);
		$device = new ScanDevice();
		$device->setId(42);
		$device->setPairedAt(100);
		$device->setActive(true);
		$this->license->method('findSingletonState')->willReturn($state);
		$acl = $this->createMock(LocationAclService::class);
		$acl->method('isEnabled')->willReturn(true);
		$acl->method('isDevicesStrict')->willReturn(false);
		$acl->method('visibleLocationIds')->with('device:42')->willReturn([7, 9]);
		$gate = new MobileGateService(
			$this->license,
			$this->access,
			$this->clock,
			$this->config,
			$acl,
			$this->productLookup,
			$this->lendingGate,
		);
		$boot = $gate->bootstrap(null, $device);
		$this->assertTrue($boot['devicePaired']);
		$this->assertTrue($boot['locationAclEnabled']);
		$this->assertFalse($boot['locationAclDevicesStrict']);
		$this->assertSame([7, 9], $boot['deviceLocationIds']);
		$this->assertFalse($boot['deviceLocationUnbound']);
	}

	public function testBootstrapReportsUnboundDeviceWhenAclOnEmptyGrants(): void
	{
		$state = $this->validState(0, 1);
		$device = new ScanDevice();
		$device->setId(7);
		$device->setPairedAt(100);
		$device->setActive(true);
		$this->license->method('findSingletonState')->willReturn($state);
		$acl = $this->createMock(LocationAclService::class);
		$acl->method('isEnabled')->willReturn(true);
		$acl->method('isDevicesStrict')->willReturn(false);
		$acl->method('visibleLocationIds')->with('device:7')->willReturn([]);
		$gate = new MobileGateService(
			$this->license,
			$this->access,
			$this->clock,
			$this->config,
			$acl,
			$this->productLookup,
			$this->lendingGate,
		);
		$boot = $gate->bootstrap(null, $device);
		$this->assertSame([], $boot['deviceLocationIds']);
		$this->assertTrue($boot['deviceLocationUnbound']);
	}

	public function testBootstrapReportsUnboundWhenDevicesStrictAndEmptyGrants(): void
	{
		$state = $this->validState(0, 1);
		$device = new ScanDevice();
		$device->setId(9);
		$device->setPairedAt(100);
		$device->setActive(true);
		$this->license->method('findSingletonState')->willReturn($state);
		$acl = $this->createMock(LocationAclService::class);
		$acl->method('isEnabled')->willReturn(true);
		$acl->method('isDevicesStrict')->willReturn(true);
		$acl->method('visibleLocationIds')->with('device:9')->willReturn([]);
		$gate = new MobileGateService(
			$this->license,
			$this->access,
			$this->clock,
			$this->config,
			$acl,
			$this->productLookup,
			$this->lendingGate,
		);
		$boot = $gate->bootstrap(null, $device);
		$this->assertTrue($boot['locationAclDevicesStrict']);
		$this->assertSame([], $boot['deviceLocationIds']);
		$this->assertTrue($boot['deviceLocationUnbound']);
	}

	private function validState(int $seats, int $devices): LicenseState
	{
		$state = new LicenseState();
		$state->setValidUntil('2099-01-01');
		$state->setMobileSeats($seats);
		$state->setScanDevices($devices);
		$state->setPayloadB64('x');
		$state->setSignatureB64('y');
		return $state;
	}
}
