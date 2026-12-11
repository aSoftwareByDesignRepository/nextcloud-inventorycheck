<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Middleware;

use OCA\InventoryCheck\Controller\LoanController;
use OCA\InventoryCheck\Controller\LoanRequestController;
use OCA\InventoryCheck\Controller\MemberTokenController;
use OCA\InventoryCheck\Controller\MobileController;
use OCA\InventoryCheck\Controller\PageController;
use OCA\InventoryCheck\Controller\PersonController;
use OCA\InventoryCheck\Controller\PortalController;
use OCA\InventoryCheck\Controller\ReservationController;
use OCA\InventoryCheck\Middleware\LendingEnabledMiddleware;
use PHPUnit\Framework\TestCase;

/**
 * D-3 drift detector (SPEC lending-feature-gate-2026-12-10): every custody
 * route in appinfo/routes.php must be covered by LendingEnabledMiddleware's
 * GATED map, and the map must hold no stale entries. A new custody endpoint
 * that forgets the gate fails HERE, not in production.
 */
final class LendingGateRouteCensusTest extends TestCase
{
	/** Route-name prefix → controller class. */
	private const CONTROLLERS = [
		'loan' => LoanController::class,
		'loanRequest' => LoanRequestController::class,
		'reservation' => ReservationController::class,
		'memberToken' => MemberTokenController::class,
		'portal' => PortalController::class,
		'person' => PersonController::class,
		'page' => PageController::class,
		'mobile' => MobileController::class,
	];

	/** Whole-controller gated classes (spec FM-02 table). */
	private const WHOLE = [
		LoanController::class,
		LoanRequestController::class,
		ReservationController::class,
		MemberTokenController::class,
	];

	/** Method-scoped gated sets (spec FM-02 table + D-2 exclusion + portal shell). */
	private const METHODS = [
		// Portal `show` stays ungated on purpose: it renders the same 200
		// shell for every token; gating it would create the AC-6 oracle.
		PortalController::class => ['state', 'request', 'cancelRequest', 'damageReport'],
		PageController::class => ['people', 'person'],
		PersonController::class => ['search', 'loans'],
		MobileController::class => [
			'personSearch', 'itemLoans', 'loansCheckout', 'loanCheckin',
			'loanDamagePhoto', 'loanSignature', 'loanEvidence',
		],
	];

	/** @return array<class-string, true|list<string>> */
	private function gatedMap(): array
	{
		$ref = new \ReflectionClass(LendingEnabledMiddleware::class);
		$map = $ref->getConstant('GATED');
		$this->assertIsArray($map);
		return $map;
	}

	/** @return list<array{name:string}> */
	private function routes(): array
	{
		$file = dirname(__DIR__, 3) . '/appinfo/routes.php';
		$this->assertFileExists($file);
		$declared = require $file;
		$this->assertIsArray($declared);
		$this->assertArrayHasKey('routes', $declared);
		return $declared['routes'];
	}

	public function testEveryCustodyRouteIsGated(): void
	{
		$gated = $this->gatedMap();
		$custody = 0;
		foreach ($this->routes() as $route) {
			$name = (string)($route['name'] ?? '');
			if (!str_contains($name, '#')) {
				continue;
			}
			[$prefix, $method] = explode('#', $name, 2);
			$class = self::CONTROLLERS[$prefix] ?? null;
			if ($class === null) {
				continue;
			}
			$isCustody = in_array($class, self::WHOLE, true)
				|| in_array($method, self::METHODS[$class] ?? [], true);
			if (!$isCustody) {
				continue;
			}
			$custody++;
			$this->assertArrayHasKey(
				$class,
				$gated,
				"route {$name}: {$class} missing from LendingEnabledMiddleware::GATED",
			);
			$rule = $gated[$class];
			if ($rule !== true) {
				$this->assertContains(
					$method,
					$rule,
					"route {$name}: method not in gated list for {$class}",
				);
			}
		}
		// Sanity floor: a predicate typo must not silently census nothing.
		$this->assertGreaterThanOrEqual(30, $custody, 'custody route census unexpectedly small');
	}

	public function testGatedMapHasNoStaleEntries(): void
	{
		$gated = $this->gatedMap();
		$this->assertSame(
			array_merge(self::WHOLE, array_keys(self::METHODS)),
			array_keys($gated),
			'GATED class set drifted from the spec FM-02 table',
		);
		foreach (self::METHODS as $class => $methods) {
			$this->assertSame(
				$methods,
				array_values((array)$gated[$class]),
				"GATED[{$class}] drifted from the spec FM-02 table",
			);
			foreach ($methods as $method) {
				$this->assertTrue(
					method_exists($class, $method),
					"{$class}::{$method} no longer exists but is still gated",
				);
			}
		}
	}

	public function testPortalShellShowStaysUngated(): void
	{
		// AC-6: show() is token-uniform (200 shell for valid, revoked and
		// garbage tokens alike). Gating it would leak the feature state.
		$gated = $this->gatedMap();
		$this->assertNotContains('show', (array)$gated[PortalController::class]);
	}

	public function testPersonRegistryCrudStaysUngated(): void
	{
		// D-2: index/show/create/update/anonymize remain callable while
		// lending is off (GDPR + registry hygiene); only search/loans gate.
		$gated = $this->gatedMap();
		$this->assertSame(['search', 'loans'], array_values((array)$gated[PersonController::class]));
		foreach (['index', 'show', 'create', 'update', 'anonymize'] as $method) {
			$this->assertNotContains($method, (array)$gated[PersonController::class]);
		}
	}
}
