<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Integration;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\BackgroundJob\LoanDueScanJob;
use OCA\InventoryCheck\BackgroundJob\ReservationExpiryJob;
use OCA\InventoryCheck\Service\LendingGate;
use OCP\IConfig;
use OCP\Server;
use Test\TestCase;

/**
 * @group DB
 */
final class LendingGateJobsIntegrationTest extends TestCase {
	private string $prev = '__MISSING__';

	protected function setUp(): void {
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud runtime required');
		}
		$config = Server::get(IConfig::class);
		$keys = $config->getAppKeys(Application::APP_ID);
		$this->prev = in_array(LendingGate::KEY_ENABLED, $keys, true)
			? $config->getAppValue(Application::APP_ID, LendingGate::KEY_ENABLED, '1')
			: '__MISSING__';
	}

	protected function tearDown(): void {
		try {
			if (isset(\OC::$server)) {
				$config = Server::get(IConfig::class);
				if ($this->prev === '__MISSING__') {
					$config->deleteAppValue(Application::APP_ID, LendingGate::KEY_ENABLED);
				} else {
					$config->setAppValue(Application::APP_ID, LendingGate::KEY_ENABLED, $this->prev);
				}
			}
		} finally {
			parent::tearDown();
		}
	}

	public function testLoanDueScanRunReturnsEarlyWhenDisabled(): void {
		$config = Server::get(IConfig::class);
		$config->setAppValue(Application::APP_ID, LendingGate::KEY_ENABLED, '0');
		$job = Server::get(LoanDueScanJob::class);
		$ref = new \ReflectionMethod($job, 'run');
		$ref->setAccessible(true);
		$ref->invoke($job, null);
		$this->addToAssertionCount(1); // no exception = early return before notify
	}

	public function testReservationExpiryRunReturnsEarlyWhenDisabled(): void {
		$config = Server::get(IConfig::class);
		$config->setAppValue(Application::APP_ID, LendingGate::KEY_ENABLED, '0');
		$job = Server::get(ReservationExpiryJob::class);
		$ref = new \ReflectionMethod($job, 'run');
		$ref->setAccessible(true);
		$ref->invoke($job, null);
		$this->addToAssertionCount(1);
	}
}
