<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Middleware;

use OCA\InventoryCheck\Exception\NotFoundException;
use OCA\InventoryCheck\Service\LendingGate;
use OCP\AppFramework\Middleware;

/**
 * Org-level lending/custody gate (SPEC lending-feature-gate-2026-12-10).
 *
 * Single choke point: when lending is disabled, every custody endpoint
 * returns a uniform 404. Portal methods use the *same* error code as a
 * bad/revoked token (portal_not_found) so the response is byte-identical
 * and reveals no feature state (no oracle). All other gated methods use
 * lending_disabled.
 *
 * Gated by controller class + method name (the only axes the middleware
 * sees). The route-census test pins this map against routes.php so a new
 * custody route cannot slip in ungated.
 */
class LendingEnabledMiddleware extends Middleware
{
	/** @var array<class-string, true|list<string>> */
	private const GATED = [
		\OCA\InventoryCheck\Controller\LoanController::class => true,
		\OCA\InventoryCheck\Controller\LoanRequestController::class => true,
		\OCA\InventoryCheck\Controller\ReservationController::class => true,
		\OCA\InventoryCheck\Controller\MemberTokenController::class => true,
		\OCA\InventoryCheck\Controller\PortalController::class => true,
		\OCA\InventoryCheck\Controller\PageController::class => ['people', 'person'],
		\OCA\InventoryCheck\Controller\PersonController::class => ['search', 'loans'],
		\OCA\InventoryCheck\Controller\MobileController::class => [
			'personSearch',
			'itemLoans',
			'loansCheckout',
			'loanCheckin',
			'loanDamagePhoto',
			'loanSignature',
			'loanEvidence',
		],
	];

	public function __construct(
		private readonly LendingGate $gate,
	) {
	}

	public function beforeController($controller, $methodName): void
	{
		$class = is_object($controller) ? get_class($controller) : '';
		if (!isset(self::GATED[$class])) {
			return;
		}
		$rule = self::GATED[$class];
		if ($rule !== true && !in_array($methodName, $rule, true)) {
			return;
		}
		if ($this->gate->isEnabled()) {
			return;
		}
		// Portal: indistinguishable from bad/revoked token (no feature-state oracle).
		if ($class === \OCA\InventoryCheck\Controller\PortalController::class) {
			throw new NotFoundException('portal_not_found');
		}
		throw new NotFoundException('lending_disabled');
	}
}
