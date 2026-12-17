<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\ConfigTransfer;

use OCA\InventoryCheck\ConfigTransfer\TransferHooks;
use OCA\InventoryCheck\ConfigTransfer\TransferManifest;
use OCA\InventoryCheck\Db\LoanMapper;
use OCA\InventoryCheck\Db\LoanRequestMapper;
use OCA\InventoryCheck\Db\ReservationMapper;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\ProductLookupService;
use OCA\InventoryCheck\Service\RestockConfig;
use OCA\InventoryCheck\Service\UpgradeBackupService;
use OCP\IDBConnection;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * AC-3 (SPEC lending-feature-gate-2026-12-10): config transfer carries
 * `lending_enabled` — manifest spec, hooks BOOL_KEYS validation on import,
 * security-relevant listing, and settings-section mapping. The generic
 * export/import engine is pack-tested; this pins this app's declaration.
 */
final class LendingGateTransferTest extends TestCase
{
	private function hooks(
		?LoanMapper $loans = null,
		?LoanRequestMapper $loanRequests = null,
		?ReservationMapper $reservations = null,
	): TransferHooks
	{
		return new TransferHooks(
			$this->createMock(AccessControlService::class),
			new RestockConfig($this->createMock(IConfig::class)),
			$this->createMock(ProductLookupService::class),
			$this->createMock(UpgradeBackupService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(IConfig::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(LoggerInterface::class),
			$loans ?? $this->createMock(LoanMapper::class),
			$loanRequests ?? $this->createMock(LoanRequestMapper::class),
			$reservations ?? $this->createMock(ReservationMapper::class),
		);
	}

	public function testManifestSpecIsPlainSecurityLending(): void
	{
		$manifest = new TransferManifest();
		$spec = $manifest->keySpec('lending_enabled');
		$this->assertSame('plain', $spec['class']);
		$this->assertTrue($spec['security']);
		$this->assertSame('lending', $spec['section']);
	}

	public function testHooksValidateAsBoolToggle(): void
	{
		$hooks = $this->hooks();
		$this->assertNull($hooks->validateValue('lending_enabled', '0'));
		$this->assertNull($hooks->validateValue('lending_enabled', '1'));
		$this->assertSame('INVALID_BOOL', $hooks->validateValue('lending_enabled', 'yes'));
	}

	/**
	 * FM-03/NN-01 parity on the transfer path (closes the deviation the
	 * lending-gate matrix logged 2026-12-11): importing '0' must be
	 * refused while open loans, pending requests, or active reservations
	 * exist — the settings surface refuses the same toggle with 409.
	 * Importing '1' is never obligation-guarded.
	 */
	public function testDisableRefusedWhileObligationsOpen(): void
	{
		$withOpenLoan = $this->createMock(LoanMapper::class);
		$withOpenLoan->method('countOpen')->willReturn(1);
		$code = $this->hooks($withOpenLoan)->validateValue('lending_enabled', '0');
		$this->assertStringStartsWith('LENDING_HAS_OPEN_OBLIGATIONS(', (string)$code);
		$this->assertStringContainsString('openLoans=1', (string)$code);
		$this->assertNull($this->hooks($withOpenLoan)->validateValue('lending_enabled', '1'));

		$withPendingRequest = $this->createMock(LoanRequestMapper::class);
		$withPendingRequest->method('countPending')->willReturn(2);
		$code = $this->hooks(null, $withPendingRequest)->validateValue('lending_enabled', '0');
		$this->assertStringStartsWith('LENDING_HAS_OPEN_OBLIGATIONS(', (string)$code);
		$this->assertStringContainsString('openRequests=2', (string)$code);

		$withReservation = $this->createMock(ReservationMapper::class);
		$withReservation->method('countReserved')->willReturn(1);
		$code = $this->hooks(null, null, $withReservation)->validateValue('lending_enabled', '0');
		$this->assertStringStartsWith('LENDING_HAS_OPEN_OBLIGATIONS(', (string)$code);
		$this->assertStringContainsString('openReservations=1', (string)$code);
	}

	public function testDisableAllowedWhenNoObligations(): void
	{
		// Default mock mappers count 0 — same state as
		// testHooksValidateAsBoolToggle, asserted here as the guard's
		// permissive leg so the two legs cannot drift apart silently.
		$this->assertNull($this->hooks()->validateValue('lending_enabled', '0'));
	}

	public function testHooksListItAsSecurityRelevantAndSectioned(): void
	{
		$hooks = $this->hooks();
		$this->assertContains('lending_enabled', $hooks->securityRelevantKeys());
		$this->assertSame('lending', $hooks->settingsSectionForKey('lending_enabled'));
	}
}
