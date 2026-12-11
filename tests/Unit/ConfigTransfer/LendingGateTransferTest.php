<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\ConfigTransfer;

use OCA\InventoryCheck\ConfigTransfer\TransferHooks;
use OCA\InventoryCheck\ConfigTransfer\TransferManifest;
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
	private function hooks(): TransferHooks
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

	public function testHooksListItAsSecurityRelevantAndSectioned(): void
	{
		$hooks = $this->hooks();
		$this->assertContains('lending_enabled', $hooks->securityRelevantKeys());
		$this->assertSame('lending', $hooks->settingsSectionForKey('lending_enabled'));
	}
}
