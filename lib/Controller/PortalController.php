<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Controller;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Db\ItemMapper;
use OCA\InventoryCheck\Db\LoanMapper;
use OCA\InventoryCheck\Db\ReservationMapper;
use OCA\InventoryCheck\Db\BalanceMapper;
use OCA\InventoryCheck\Db\NotifyLogMapper;
use OCA\InventoryCheck\Exception\NotFoundException;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\Clock;
use OCA\InventoryCheck\Service\LoanRequestService;
use OCA\InventoryCheck\Service\MemberTokenService;
use OCA\InventoryCheck\Service\QtyScale;
use OCA\InventoryCheck\Util\DamageNote;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Notification\IManager as INotificationManager;
use OCP\Security\Bruteforce\IThrottler;
use Psr\Log\LoggerInterface;

/**
 * Wave C member portal (PORTAL-ABUSE-SPEC): token = credential, uniform
 * 404 for bad/revoked/foreign tokens, IThrottler-gated resolve + writes,
 * badge-only stock visibility (NN-01 — never exact numbers).
 */
class PortalController extends Controller
{
	public function __construct(
		IRequest $request,
		private readonly MemberTokenService $tokens,
		private readonly LoanRequestService $requests,
		private readonly LoanMapper $loans,
		private readonly ItemMapper $items,
		private readonly ReservationMapper $reservations,
		private readonly BalanceMapper $balances,
		private readonly AccessControlService $access,
		private readonly IConfig $config,
		private readonly IThrottler $throttler,
		private readonly Clock $clock,
		private readonly NotifyLogMapper $notifyLog,
		private readonly INotificationManager $notificationManager,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * GET /portal/{token} — guest HTML shell. Uniform for every token:
	 * validity is decided only by the throttled JSON API (zero oracle in
	 * the page itself).
	 */
	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(string $token): PublicTemplateResponse
	{
		\OCP\Util::addScript(Application::APP_ID, 'portal');
		\OCP\Util::addStyle(Application::APP_ID, 'app');
		return new PublicTemplateResponse(Application::APP_ID, 'portal', [
			'token' => $token,
		]);
	}

	/** GET /portal/{token}/api — own loans + requests + requestable items */
	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function state(string $token): JSONResponse
	{
		[$person, ] = $this->resolveOr404($token, 'iv-portal');
		$now = $this->clock->now();
		$itemNames = [];
		$open = array_map(function ($l) use (&$itemNames, $now) {
			$itemNames[$l->getItemId()] ??= $this->itemName($l->getItemId());
			return [
				'id' => $l->getId(),
				'itemId' => $l->getItemId(),
				'itemName' => $itemNames[$l->getItemId()],
				'qty' => QtyScale::toDisplay($this->config, $l->getQty() - $l->getQtyReturned()),
				'dueAt' => $l->getDueAt(),
				'overdue' => $l->getDueAt() !== null && $l->getDueAt() < $now,
			];
		}, $this->loans->openForPerson($person->getId(), 50, 0));

		// Requestable items: active catalog rows with a badge — never a count.
		$itemRows = $this->items->search('', true, 200, 0)['data'] ?? [];
		$balances = $this->balances->sumQtyByItem(null);
		$requestable = array_map(function ($it) use ($balances, $now) {
			$bal = max(0, (int)($balances[$it->getId()] ?? 0));
			$res = $this->reservations->reservedQtyForItem($it->getId(), $now);
			$avail = $bal - $res;
			return [
				'id' => $it->getId(),
				'name' => $it->getName(),
				'badge' => $avail > 0 ? 'available' : ($bal > 0 ? 'reserved' : 'unavailable'),
			];
		}, $itemRows);

		return new JSONResponse([
			'person' => ['displayName' => $person->getDisplayName(), 'memberNo' => $person->getMemberNo()],
			'loans' => array_values($open),
			'requests' => array_map(
				fn (array $request): array => QtyScale::formatLoanRequest($request, $this->config),
				$this->requests->listForPerson($person->getId(), 50),
			),
			'qtyScale' => QtyScale::current($this->config),
			'items' => array_values($requestable),
		]);
	}

	/** POST /portal/{token}/requests {itemId, qty, purpose?, wantedFrom?, wantedTo?} */
	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function request(string $token): JSONResponse
	{
		[$person, ] = $this->resolveOr404($token, 'iv-portal-write');
		$itemId = is_numeric($this->request->getParam('itemId')) ? (int)$this->request->getParam('itemId') : 0;
		// Badge check: item must be requestable-visible right now.
		$this->assertRequestable($itemId);
		$r = $this->requests->submitForPerson(
			$person->getId(),
			$itemId,
			null,
			QtyScale::toStorage($this->config, $this->request->getParam('qty', '')),
			$this->request->getParam('purpose'),
			is_numeric($this->request->getParam('wantedFrom')) ? (int)$this->request->getParam('wantedFrom') : null,
			is_numeric($this->request->getParam('wantedTo')) ? (int)$this->request->getParam('wantedTo') : null,
		);
		return new JSONResponse(['request' => QtyScale::formatLoanRequest($r->toApi(), $this->config)], 201);
	}

	/** POST /portal/{token}/requests/{id}/cancel */
	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function cancelRequest(string $token, int $id): JSONResponse
	{
		[$person, ] = $this->resolveOr404($token, 'iv-portal-write');
		$this->requests->cancelForPerson($person->getId(), $id);
		return new JSONResponse(['ok' => true]);
	}

	/** POST /portal/{token}/loans/{id}/damage {note} — member reports damage on own loan */
	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function damageReport(string $token, int $id): JSONResponse
	{
		[$person, ] = $this->resolveOr404($token, 'iv-portal-write');
		$note = trim((string)$this->request->getParam('note'));
		if ($note === '' || mb_strlen($note) > 2000) {
			throw new \OCA\InventoryCheck\Exception\ValidationException('validation_failed', '', [['field' => 'note', 'code' => 'validation_failed']]);
		}
		try {
			$loan = $this->loans->findById($id);
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			throw new NotFoundException('unknown_loan');
		}
		if ($loan->getPersonId() !== $person->getId()) {
			throw new NotFoundException('unknown_loan');
		}
		$stamp = '[member ' . date('Y-m-d', $this->clock->now()) . '] ' . $note;
		$loan->setDamageNote(DamageNote::append($loan->getDamageNote(), $stamp));
		$this->loans->update($loan);
		$this->notifyOfficeDamageReport($loan, $person, $id);
		return new JSONResponse(['ok' => true]);
	}

	/**
	 * Distinct loans a member may trigger damage notifications for per day.
	 * The budget sits on the person (not the loan): a leaked bearer token
	 * otherwise multiplies recipients × loans × every day.
	 */
	private const DAMAGE_NOTIFY_LOANS_PER_DAY = 5;

	private function notifyOfficeDamageReport(\OCA\InventoryCheck\Db\Loan $loan, \OCA\InventoryCheck\Db\Person $person, int $loanId): void {
		$now = $this->clock->now();
		$personId = $person->getId();
		if ($this->notifyLog->countByDedupePrefix('loandmgday:' . $personId . ':') >= self::DAMAGE_NOTIFY_LOANS_PER_DAY) {
			return;
		}
		try {
			if (!$this->notifyLog->tryInsert(sprintf('loandmgday:%d:%d:%s', $personId, $loanId, gmdate('Ymd', $now)), $loan->getItemId(), $now)) {
				return;
			}
		} catch (\Throwable $e) {
			// Fail closed on the fan-out: an unhealthy notify log must not
			// re-open the notification cannon. The report itself is stored.
			$this->logger->warning('InventoryCheck damage notify budget check failed', [
				'app' => Application::APP_ID,
				'loanId' => $loanId,
				'message' => $e->getMessage(),
			]);
			return;
		}
		$itemName = $this->itemName($loan->getItemId());
		$recipients = array_unique(array_merge(
			$this->access->getJsonIdList(\OCA\InventoryCheck\Service\AccessControlService::KEY_OFFICE_USER_IDS),
			$this->access->getJsonIdList(\OCA\InventoryCheck\Service\AccessControlService::KEY_APP_ADMINS),
		));
		foreach ($recipients as $uid) {
			$key = sprintf('loandmg:%d:%s:%s', $loanId, $uid, gmdate('Ymd', $now));
			try {
				if (!$this->notifyLog->tryInsert($key, $loan->getItemId(), $now)) {
					continue;
				}
				$n = $this->notificationManager->createNotification();
				$n->setApp(Application::APP_ID)
					->setUser($uid)
					->setDateTime(new \DateTime('@' . $now))
					->setObject('loan', (string)$loanId)
					->setSubject('loan_damage_reported', [
						'loanId' => (string)$loanId,
						'itemId' => (string)$loan->getItemId(),
						'itemName' => $itemName,
						'personName' => $person->getDisplayName(),
					])
					->setLink($this->urlGenerator->linkToRouteAbsolute('inventorycheck.page.item', ['id' => $loan->getItemId()]));
				$this->notificationManager->notify($n);
			} catch (\Throwable $e) {
				$this->logger->warning('InventoryCheck portal damage notify failed', [
					'app' => Application::APP_ID,
					'loanId' => $loanId,
					'uid' => $uid,
					'message' => $e->getMessage(),
				]);
			}
		}
	}

	/**
	 * Resolve token → person, throttled + uniform 404. Registers an
	 * attempt for EVERY call — bad tokens are not free probes.
	 * @return array{0: \OCA\InventoryCheck\Db\Person, 1: \OCA\InventoryCheck\Db\MemberToken}
	 */
	private function resolveOr404(string $token, string $action): array
	{
		$ip = $this->request->getRemoteAddress() ?: 'unknown';
		try {
			$delay = $this->throttler->sleepDelayOrThrowOnMax($ip, $action);
		} catch (\Exception) {
			throw new NotFoundException('portal_not_found');
		}
		if ($delay > 0) {
			usleep($delay * 1000);
		}
		$resolved = $this->tokens->resolve($token);
		if ($resolved === null) {
			// Failed resolves register an attempt — token-guessing is the threat.
			$this->throttler->registerAttempt($action, $ip, ['route' => 'portal']);
			throw new NotFoundException('portal_not_found');
		}
		// Legitimate traffic clears accumulated delay — a busy member portal
		// behind a shared IP must not poison the IP-wide bruteforce warning.
		$this->throttler->resetDelay($ip, $action, ['route' => 'portal']);
		return $resolved;
	}

	private function assertRequestable(int $itemId): void
	{
		try {
			$item = $this->items->findById($itemId);
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			throw new NotFoundException('portal_not_found');
		}
		if (method_exists($item, 'getActive') && !$item->getActive()) {
			throw new NotFoundException('portal_not_found');
		}
	}

	private function itemName(int $itemId): string
	{
		try {
			return (string)$this->items->findById($itemId)->getName();
		} catch (\Throwable) {
			return '';
		}
	}
}
