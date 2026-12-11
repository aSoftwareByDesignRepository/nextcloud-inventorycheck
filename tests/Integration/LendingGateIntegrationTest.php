<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Integration;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Controller\LoanController;
use OCA\InventoryCheck\Controller\PageController;
use OCA\InventoryCheck\Controller\PortalController;
use OCA\InventoryCheck\Exception\NotFoundException;
use OCA\InventoryCheck\Middleware\LendingEnabledMiddleware;
use OCA\InventoryCheck\Service\LendingGate;
use OCP\IConfig;
use OCP\Server;
use Test\TestCase;

/**
 * Lending feature gate (SPEC lending-feature-gate-2026-12-10).
 * @group DB
 */
final class LendingGateIntegrationTest extends TestCase {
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
		$config->deleteAppValue(Application::APP_ID, LendingGate::KEY_ENABLED);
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

	public function testDefaultOnWhenKeyAbsent(): void {
		$gate = Server::get(LendingGate::class);
		$this->assertTrue($gate->isEnabled());
	}

	public function testToggleTakesEffectWithoutMemoization(): void {
		$gate = Server::get(LendingGate::class);
		$this->assertTrue($gate->isEnabled());
		$gate->setEnabled(false);
		$this->assertFalse($gate->isEnabled());
		$gate->setEnabled(true);
		$this->assertTrue($gate->isEnabled());
	}

	public function testMiddlewareBlocksLoanControllerWhenDisabled(): void {
		$gate = Server::get(LendingGate::class);
		$gate->setEnabled(false);
		$mw = Server::get(LendingEnabledMiddleware::class);
		$controller = Server::get(LoanController::class);
		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('lending_disabled');
		$mw->beforeController($controller, 'index');
	}

	public function testMiddlewareBlocksPagePeopleWhenDisabled(): void {
		$gate = Server::get(LendingGate::class);
		$gate->setEnabled(false);
		$mw = Server::get(LendingEnabledMiddleware::class);
		$controller = Server::get(PageController::class);
		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('lending_disabled');
		$mw->beforeController($controller, 'people');
	}

	public function testMiddlewareAllowsPageDashboardWhenDisabled(): void {
		$gate = Server::get(LendingGate::class);
		$gate->setEnabled(false);
		$mw = Server::get(LendingEnabledMiddleware::class);
		$controller = Server::get(PageController::class);
		$mw->beforeController($controller, 'dashboard');
		$this->addToAssertionCount(1);
	}

	public function testMiddlewarePortalUsesPortalNotFoundCode(): void {
		$gate = Server::get(LendingGate::class);
		$gate->setEnabled(false);
		$mw = Server::get(LendingEnabledMiddleware::class);
		$controller = Server::get(PortalController::class);
		try {
			$mw->beforeController($controller, 'state');
			$this->fail('expected NotFoundException');
		} catch (NotFoundException $e) {
			$this->assertSame('portal_not_found', $e->getMessage());
		}
	}

	public function testMiddlewarePortalShowStaysUngatedWhenDisabled(): void {
		// AC-6: show() renders the identical 200 shell for every token —
		// gating it would turn "lending disabled" into a distinguishable
		// response (feature-state oracle). Data methods stay gated above.
		$gate = Server::get(LendingGate::class);
		$gate->setEnabled(false);
		$mw = Server::get(LendingEnabledMiddleware::class);
		$mw->beforeController(Server::get(PortalController::class), 'show');
		$this->addToAssertionCount(1); // reaching here = no throw
	}

	public function testMiddlewareAllowsWhenEnabled(): void {
		$gate = Server::get(LendingGate::class);
		$gate->setEnabled(true);
		$mw = Server::get(LendingEnabledMiddleware::class);
		$controller = Server::get(LoanController::class);
		$mw->beforeController($controller, 'index');
		$this->addToAssertionCount(1);
	}
}
