<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Controller;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Db\ScanDevice;
use OCA\InventoryCheck\Exception\AppAccessDeniedException;
use OCA\InventoryCheck\Exception\MobileGateException;
use OCA\InventoryCheck\Exception\NotFoundException;
use OCA\InventoryCheck\Exception\ValidationException;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\BalanceService;
use OCA\InventoryCheck\Service\CodeRules;
use OCA\InventoryCheck\Service\CycleCountService;
use OCA\InventoryCheck\Service\DevicePairingService;
use OCA\InventoryCheck\Service\ItemPhotoService;
use OCA\InventoryCheck\Service\ItemService;
use OCA\InventoryCheck\Service\LicenseService;
use OCA\InventoryCheck\Service\LocationFavouriteService;
use OCA\InventoryCheck\Service\LocationService;
use OCA\InventoryCheck\Service\Lookup\LookupException;
use OCA\InventoryCheck\Service\MobileGateService;
use OCA\InventoryCheck\Service\MoneyVisibility;
use OCA\InventoryCheck\Service\MovementService;
use OCA\InventoryCheck\Service\ProductLookupService;
use OCA\InventoryCheck\Service\ScanIdempotencyService;
use OCA\InventoryCheck\Service\Pagination;
use OCA\InventoryCheck\Service\QtyScale;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;

/**
 * Mobile / scan API (SPEC §9).
 *
 * Device callers authenticate with X-IV-Device-Token only (no NC session),
 * so every route is PublicPage + NoCSRFRequired. Auth is enforced inside
 * resolveCaller / MobileGateService — never by SecurityMiddleware session.
 *
 * Session-backed mutating routes still call {@see assertSafeMutationChannel}
 * so a bare cookie cannot drive scan/favourites/inventur without CSRF or a
 * device token (parity with CustomerCheck companion hardening). Forged
 * Authorization headers are ignored — only X-IV-Device-Token or CSRF count.
 */
class MobileController extends Controller
{
	public function __construct(
		IRequest $request,
		private readonly MobileGateService $gate,
		private readonly LicenseService $license,
		private readonly DevicePairingService $pairing,
		private readonly ItemService $items,
		private readonly LocationService $locations,
		private readonly BalanceService $balances,
		private readonly MovementService $movements,
		private readonly AccessControlService $access,
		private readonly LocationFavouriteService $favourites,
		private readonly CycleCountService $cycles,
		private readonly ItemPhotoService $photos,
		private readonly ScanIdempotencyService $scanIdempotency,
		private readonly ProductLookupService $productLookup,
		private readonly IUserSession $userSession,
		private readonly ISession $session,
		private readonly IConfig $config,
		private readonly IL10N $l10n,
		private readonly ?\OCA\InventoryCheck\Service\LotRecallService $lotRecall = null,
		private readonly ?\OCA\InventoryCheck\Service\KitService $kits = null,
		private readonly ?\OCA\InventoryCheck\Service\LowStockService $lowStock = null,
		private readonly ?\OCP\ICacheFactory $cacheFactory = null,
		private readonly ?\OCA\InventoryCheck\Service\ReportService $reports = null,
		private readonly ?\OCA\InventoryCheck\Service\Clock $clock = null,
		private readonly ?\OCA\InventoryCheck\Service\LotService $lotService = null,
		private readonly ?\OCA\InventoryCheck\Service\OrderSheetService $orderSheets = null,
		private readonly ?\OCA\InventoryCheck\Db\ItemMapper $itemMapper = null,
		private readonly ?\OCA\InventoryCheck\Service\MovementEvidenceService $evidence = null,
		private readonly ?\OCA\InventoryCheck\Service\LoanService $loanService = null,
		private readonly ?\OCA\InventoryCheck\Service\PersonService $personService = null,
		private readonly ?\OCA\InventoryCheck\Service\LoanEvidenceService $loanEvidence = null,
		private readonly ?\OCA\InventoryCheck\Agent\AgentContext $agentContext = null,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Session users keep their uid; device tokens always use device:{id}
	 * so Wave C3 / device location grants apply consistently on every route.
	 */
	private function actorUid(?string $uid, ?ScanDevice $device): string
	{
		if ($uid !== null && $uid !== '') {
			return $uid;
		}
		if ($device !== null) {
			return 'device:' . (int)$device->getId();
		}
		return '';
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function bootstrap(): JSONResponse
	{
		// SPEC §9.1: bootstrap skips rungs 3–6 only — auth + canUseApp still apply.
		[$uid, $device] = $this->resolveCaller(true);
		if ($uid !== null && !$this->access->canUseApp($uid)) {
			throw new AppAccessDeniedException(
				$this->access->denialReasonWhenCannotUseApp($uid),
			);
		}
		return new JSONResponse($this->gate->bootstrap($uid, $device));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function byCode(string $code): JSONResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		// Q8/TH-08: zero money fields for every mobile caller; devices
		// additionally lose supplier fields — enforced server-side.
		$item = QtyScale::formatItem(
			MoneyVisibility::itemForMobile(
				$this->items->byCodeRaw($this->actorUid($uid, $device), rawurldecode($code)),
				$device !== null,
				$uid !== null && $this->access->isOffice($uid),
			),
			$this->config,
		);
		if (isset($item['balances']) && is_array($item['balances'])) {
			$item['balances'] = array_map(
				fn (array $b) => QtyScale::formatBalance($b, $this->config),
				$item['balances'],
			);
		}
		return new JSONResponse($item);
	}

	/**
	 * Companion read-only item photo (devices + session seats). No upload on mobile.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function itemPhoto(int $id): DataDisplayResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		// Release the PHP session lock before streaming — auth already ran.
		$this->session->close();
		$photo = $this->photos->read($id);
		$response = new DataDisplayResponse($photo['content'], 200, ['Content-Type' => $photo['mime']]);
		$response->cacheFor(3600, false, true);
		return $response;
	}

	/**
	 * C-2: seat/device attach of the Lieferschein photo to a receive movement.
	 * Post-commit step — the booking is never blocked by this call (NN-02).
	 * Multipart `file` upload; same server-side validation as the web route.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function deliveryNoteUpload(int $id): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		if ($this->evidence === null) {
			throw new MobileGateException('service_unavailable');
		}
		$file = $this->request->getUploadedFile('file');
		if (!is_array($file)) {
			throw new ValidationException('upload_failed', '', [['field' => 'file', 'code' => 'upload_failed']]);
		}
		$mov = $this->evidence->upload($this->actorUid($uid, $device), $id, $file);
		return new JSONResponse(['movement' => $mov->toApi()]);
	}

	/** C-2: companion read of the delivery-note image (auth'd, never public URL). */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function deliveryNote(int $id): DataDisplayResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		if ($this->evidence === null) {
			throw new MobileGateException('service_unavailable');
		}
		$this->session->close();
		$photo = $this->evidence->read($this->actorUid($uid, $device), $id);
		$response = new DataDisplayResponse($photo['content'], 200, ['Content-Type' => $photo['mime']]);
		$response->cacheFor(3600, false, true);
		return $response;
	}

	/**
	 * F2 Wave B: seat/device person picker — person rows only, never the
	 * NC user directory (a device must not enumerate NC accounts).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function personSearch(): JSONResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		if ($this->personService === null) {
			throw new MobileGateException('service_unavailable');
		}
		return new JSONResponse($this->personService->searchForSeat(
			$this->actorUid($uid, $device),
			(string)$this->request->getParam('q', ''),
		));
	}

	/** F2 Wave B: open loans on an item, scoped to the caller's locations. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function itemLoans(int $id): JSONResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		if ($this->loanService === null) {
			throw new MobileGateException('service_unavailable');
		}
		return new JSONResponse(['data' => array_map(
			fn (array $l) => QtyScale::formatLoan($l, $this->config),
			$this->loanService->openForItemForSeat($this->actorUid($uid, $device), $id),
		)]);
	}

	/**
	 * F2 Wave B: custody checkout — scan → person → due → optional
	 * signature. `signaturePng` is base64 inside the JSON body (tourcheck
	 * precedent) and is stored post-commit best-effort: a signature write
	 * failure never rolls back the loan. request_key idempotent (AC-19).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function loansCheckout(): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		if ($this->loanService === null) {
			throw new MobileGateException('service_unavailable');
		}
		$p = $this->request->getParams();
		$actor = $this->actorUid($uid, $device);
		$clientRequestId = $this->scanIdempotency->normalizeClientRequestId(
			$p['clientRequestId'] ?? ($p['client_request_id'] ?? null),
		);
		$claimId = $clientRequestId !== null ? 'loan:' . $clientRequestId : null;
		$payloadHash = $this->scanIdempotency->fingerprintFromParams($p);
		if ($claimId !== null) {
			$replay = $this->idemClaimOrReplay($actor, $claimId, $payloadHash);
			if ($replay instanceof JSONResponse) {
				return $replay;
			}
		}
		$itemId = isset($p['itemId']) ? (int)$p['itemId'] : 0;
		if ($itemId <= 0 && isset($p['code']) && trim((string)$p['code']) !== '') {
			$item = $this->items->byCodeRaw($actor, (string)$p['code']);
			$itemId = (int)($item['id'] ?? 0);
		}
		try {
			$result = $this->loanService->checkoutForSeat(
				$actor,
				$itemId,
				(int)($p['locationId'] ?? 0),
				(int)($p['personId'] ?? 0),
				isset($p['qty']) ? QtyScale::toStorage($this->config, $p['qty']) : 0,
				isset($p['dueAt']) && $p['dueAt'] !== '' ? (int)$p['dueAt'] : null,
				isset($p['lotCode']) && $p['lotCode'] !== '' ? (string)$p['lotCode'] : null,
				isset($p['conditionOut']) ? (string)$p['conditionOut'] : null,
				isset($p['note']) ? (string)$p['note'] : null,
			);
		} catch (\Throwable $e) {
			if ($claimId !== null) {
				$this->scanIdempotency->release($actor, $claimId);
			}
			throw $e;
		}
		$loan = $result['loan'];
		$sig = $p['signaturePng'] ?? null;
		if (is_string($sig) && trim($sig) !== '' && $this->loanEvidence !== null) {
			try {
				$loan = $this->loanEvidence->storeSignature($actor, (int)$loan->getId(), $sig);
			} catch (\Throwable $e) {
				// Artifact only — booking stays committed (NN-02 twin).
				$loan = $result['loan'];
			}
		}
		$response = [
			'loan' => QtyScale::formatLoan($loan->toApi(), $this->config),
			'movement' => QtyScale::formatMovement($result['movement']->toApi(), $this->config),
		];
		if ($claimId !== null) {
			$this->scanIdempotency->complete($actor, $claimId, $response);
		}
		return new JSONResponse($response);
	}

	/** F2 Wave B: custody checkin — qty defaults to full outstanding. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function loanCheckin(int $id): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		if ($this->loanService === null) {
			throw new MobileGateException('service_unavailable');
		}
		$p = $this->request->getParams();
		$actor = $this->actorUid($uid, $device);
		$clientRequestId = $this->scanIdempotency->normalizeClientRequestId(
			$p['clientRequestId'] ?? ($p['client_request_id'] ?? null),
		);
		$claimId = $clientRequestId !== null ? 'lci:' . $id . ':' . $clientRequestId : null;
		$payloadHash = $this->scanIdempotency->fingerprintFromParams($p);
		if ($claimId !== null) {
			$replay = $this->idemClaimOrReplay($actor, $claimId, $payloadHash);
			if ($replay instanceof JSONResponse) {
				return $replay;
			}
		}
		try {
			// qty omitted → return the full outstanding amount.
			$qty = isset($p['qty']) && $p['qty'] !== '' ? QtyScale::toStorage($this->config, $p['qty']) : 0;
			if ($qty <= 0) {
				$peek = $this->loanService->findOr404($id);
				$qty = $peek->outstanding();
			}
			$result = $this->loanService->checkinForSeat(
				$actor,
				$id,
				$qty,
				isset($p['conditionIn']) ? (string)$p['conditionIn'] : null,
				isset($p['note']) ? (string)$p['note'] : null,
			);
		} catch (\Throwable $e) {
			if ($claimId !== null) {
				$this->scanIdempotency->release($actor, $claimId);
			}
			throw $e;
		}
		$response = [
			'loan' => QtyScale::formatLoan($result['loan']->toApi(), $this->config),
			'movement' => QtyScale::formatMovement($result['movement']->toApi(), $this->config),
		];
		if ($claimId !== null) {
			$this->scanIdempotency->complete($actor, $claimId, $response);
		}
		return new JSONResponse($response);
	}

	/** F2 Wave B: post-checkin damage-photo attach (multipart `file`). */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function loanDamagePhoto(int $id): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		if ($this->loanEvidence === null) {
			throw new MobileGateException('service_unavailable');
		}
		$file = $this->request->getUploadedFile('file');
		if (!is_array($file)) {
			throw new ValidationException('upload_failed', '', [['field' => 'file', 'code' => 'upload_failed']]);
		}
		$loan = $this->loanEvidence->storeDamagePhoto($this->actorUid($uid, $device), $id, $file);
		return new JSONResponse(['loan' => QtyScale::formatLoan($loan->toApi(), $this->config)]);
	}

	/** F2 Wave B: retry attach when the in-body signature write failed. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function loanSignature(int $id): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		if ($this->loanEvidence === null) {
			throw new MobileGateException('service_unavailable');
		}
		$sig = $this->request->getParam('signaturePng');
		if (!is_string($sig) || trim($sig) === '') {
			throw new ValidationException('signature_invalid', '', [['field' => 'signaturePng', 'code' => 'signature_invalid']]);
		}
		$loan = $this->loanEvidence->storeSignature($this->actorUid($uid, $device), $id, $sig);
		return new JSONResponse(['loan' => QtyScale::formatLoan($loan->toApi(), $this->config)]);
	}

	/** F2 Wave B: companion read of signature/damage-photo (auth'd). */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function loanEvidence(int $id, string $kind): DataDisplayResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		if ($this->loanEvidence === null) {
			throw new MobileGateException('service_unavailable');
		}
		if (!in_array($kind, ['signature', 'damage-photo'], true)) {
			throw new NotFoundException('unknown_loan');
		}
		$this->session->close();
		$blob = $this->loanEvidence->read($this->actorUid($uid, $device), $id, $kind);
		$response = new DataDisplayResponse($blob['content'], 200, ['Content-Type' => $blob['mime']]);
		$response->cacheFor(3600, false, true);
		return $response;
	}

	/**
	 * Wave B idempotency: claim (actor, requestId) or replay the stored
	 * DONE response; mirrors the scan() claim block semantics.
	 * @return JSONResponse|null replay response, or null when claimed/absent
	 */
	private function idemClaimOrReplay(string $actor, string $claimId, string $payloadHash): ?JSONResponse
	{
		$prior = $this->scanIdempotency->lookup($actor, $claimId);
		if ($prior['status'] === ScanIdempotencyService::STATUS_DONE && is_array($prior['response'])) {
			if (!$this->scanIdempotency->payloadMatches($prior['payloadHash'], $payloadHash)) {
				throw new MobileGateException('idempotency_payload_mismatch');
			}
			return new JSONResponse($prior['response']);
		}
		if ($prior['status'] === ScanIdempotencyService::STATUS_PENDING
			&& !$this->scanIdempotency->releaseStalePending($actor, $claimId)) {
			throw new MobileGateException('idempotency_in_flight');
		}
		if (!$this->scanIdempotency->tryClaim($actor, $claimId, $payloadHash)) {
			$again = $this->scanIdempotency->lookup($actor, $claimId);
			if ($again['status'] === ScanIdempotencyService::STATUS_DONE && is_array($again['response'])) {
				if (!$this->scanIdempotency->payloadMatches($again['payloadHash'], $payloadHash)) {
					throw new MobileGateException('idempotency_payload_mismatch');
				}
				return new JSONResponse($again['response']);
			}
			if (!($again['status'] === ScanIdempotencyService::STATUS_PENDING
				&& $this->scanIdempotency->releaseStalePending($actor, $claimId)
				&& $this->scanIdempotency->tryClaim($actor, $claimId, $payloadHash))) {
				throw new MobileGateException('idempotency_in_flight');
			}
		}
		return null;
	}

	/** Wave D2 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function locationByCode(string $code): JSONResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		return new JSONResponse(
			$this->locations->byCode($this->actorUid($uid, $device), rawurldecode($code)),
		);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function locations(): JSONResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		$page = Pagination::parse($this->request->getParam('limit'), $this->request->getParam('offset'));
		return new JSONResponse($this->locations->list($this->actorUid($uid, $device), true, $page['limit'], $page['offset']));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function balances(): JSONResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		$page = Pagination::parse($this->request->getParam('limit'), $this->request->getParam('offset'));
		$itemId = $this->request->getParam('itemId');
		$locationId = $this->request->getParam('locationId');
		$result = $this->balances->list(
			$this->actorUid($uid, $device),
			$itemId !== null && $itemId !== '' ? (int)$itemId : null,
			$locationId !== null && $locationId !== '' ? (int)$locationId : null,
			filter_var($this->request->getParam('nonZero', '0'), FILTER_VALIDATE_BOOLEAN),
			$page['limit'],
			$page['offset'],
		);
		$result['data'] = array_map(
			fn (array $b) => QtyScale::formatBalance($b, $this->config),
			$result['data'],
		);
		return new JSONResponse($result);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function movements(): JSONResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		$page = Pagination::parse($this->request->getParam('limit'), $this->request->getParam('offset'));
		$result = $this->movements->list(
			$this->actorUid($uid, $device),
			null, null, null, null, null, null, $page['limit'], $page['offset'],
		);
		$result['data'] = array_map(
			fn (array $m) => QtyScale::formatMovement(MoneyVisibility::movementForMobile($m), $this->config),
			$result['data'],
		);
		return new JSONResponse($result);
	}

	/**
	 * Restock: read-only low-stock list for office seats — same pipeline as
	 * the web endpoint (money stays office-scoped inside LowStockService,
	 * location ACL applies identically). Device tokens and field seats are
	 * refused: a scanner must never enumerate the reorder list.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function lowStock(): JSONResponse
	{
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$this->access->requireOffice($uid);
		$page = Pagination::parse($this->request->getParam('limit'), $this->request->getParam('offset'));
		return new JSONResponse($this->lowStockData($uid, $page['limit'], $page['offset']));
	}

	/**
	 * Gated low-stock payload shared by lowStock() and widgetSnapshot() —
	 * callers must run the session + gate + office checks first.
	 */
	private function lowStockData(string $uid, int $limit, int $offset): array
	{
		$ls = $this->lowStock ?? \OCP\Server::get(\OCA\InventoryCheck\Service\LowStockService::class);
		$result = $ls->list($uid, $limit, $offset);
		$result['data'] = array_map(
			fn (array $row) => QtyScale::formatLowStock($row, $this->config),
			$result['data'],
		);
		return $result;
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function scan(): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		$p = $this->request->getParams();
		$asOffice = $device === null && $uid !== null && $this->access->isOffice($uid);
		$actor = $this->actorUid($uid, $device);
		$clientRequestId = $this->scanIdempotency->normalizeClientRequestId(
			$p['clientRequestId'] ?? ($p['client_request_id'] ?? null),
		);
		$payloadHash = $this->scanIdempotency->fingerprintFromParams($p);
		if ($clientRequestId !== null) {
			$prior = $this->scanIdempotency->lookup($actor, $clientRequestId);
			if ($prior['status'] === ScanIdempotencyService::STATUS_DONE && is_array($prior['response'])) {
				if (!$this->scanIdempotency->payloadMatches($prior['payloadHash'], $payloadHash)) {
					throw new MobileGateException('idempotency_payload_mismatch');
				}
				return new JSONResponse($prior['response']);
			}
			if ($prior['status'] === ScanIdempotencyService::STATUS_PENDING) {
				if (!$this->scanIdempotency->releaseStalePending($actor, $clientRequestId)) {
					throw new MobileGateException('idempotency_in_flight');
				}
			}
			if (!$this->scanIdempotency->tryClaim($actor, $clientRequestId, $payloadHash)) {
				$again = $this->scanIdempotency->lookup($actor, $clientRequestId);
				if ($again['status'] === ScanIdempotencyService::STATUS_DONE && is_array($again['response'])) {
					if (!$this->scanIdempotency->payloadMatches($again['payloadHash'], $payloadHash)) {
						throw new MobileGateException('idempotency_payload_mismatch');
					}
					return new JSONResponse($again['response']);
				}
				if ($again['status'] === ScanIdempotencyService::STATUS_PENDING
					&& $this->scanIdempotency->releaseStalePending($actor, $clientRequestId)
					&& $this->scanIdempotency->tryClaim($actor, $clientRequestId, $payloadHash)) {
					// Reclaimed stale twin — proceed with scan.
				} else {
					throw new MobileGateException('idempotency_in_flight');
				}
			}
		}
		$lotCode = null;
		if (isset($p['lotCode']) && $p['lotCode'] !== '') {
			$lotCode = (string)$p['lotCode'];
		}
		try {
			// F-06 parity with MovementController::receive — optional invoice-line
			// total on receives feeds the monthly budget spend. Must stay inside
			// try/catch so a rejected value releases the idempotency claim.
			$spendMinor = null;
			if (array_key_exists('spendMinor', $p) && $p['spendMinor'] !== null && $p['spendMinor'] !== '') {
				if (!is_int($p['spendMinor']) && !(is_string($p['spendMinor']) && preg_match('/^\d+$/', $p['spendMinor']) === 1)) {
					throw new ValidationException('validation_failed', '', [['field' => 'spendMinor', 'code' => 'validation_failed']]);
				}
				$spendMinor = (int)$p['spendMinor'];
			}
			// A money value on a non-receive kind must fail loud, never drop
			// silently — postSingle holds the same contract downstream.
			if ($spendMinor !== null && strtolower(trim((string)($p['kind'] ?? ''))) !== 'receive') {
				throw new ValidationException('validation_failed', '', [['field' => 'spendMinor', 'code' => 'validation_failed']]);
			}
			$result = $this->movements->scan(
				$actor,
				(string)($p['code'] ?? ''),
				(string)($p['kind'] ?? ''),
				(int)($p['locationId'] ?? 0),
				isset($p['toLocationId']) ? (int)$p['toLocationId'] : null,
				isset($p['qty']) ? QtyScale::toStorage($this->config, $p['qty']) : null,
				isset($p['qtyDelta']) ? QtyScale::toStorage($this->config, $p['qtyDelta']) : null,
				isset($p['reason']) ? (string)$p['reason'] : null,
				$asOffice,
				$lotCode,
				isset($p['reasonCode']) ? (string)$p['reasonCode'] : (isset($p['reason_code']) ? (string)$p['reason_code'] : null),
				isset($p['locationCode']) ? (string)$p['locationCode'] : (isset($p['location_code']) ? (string)$p['location_code'] : null),
				isset($p['toLocationCode']) ? (string)$p['toLocationCode'] : (isset($p['to_location_code']) ? (string)$p['to_location_code'] : null),
				isset($p['expiresAt']) && $p['expiresAt'] !== '' ? (int)$p['expiresAt'] : null,
				$spendMinor,
			);
		} catch (\Throwable $e) {
			if ($clientRequestId !== null) {
				$this->scanIdempotency->release($actor, $clientRequestId);
			}
			throw $e;
		}

		// Ledger is committed. Never leave the claim pending past this point —
		// a format/complete failure must still record DONE so retries can ACK
		// instead of hanging on idempotency_in_flight forever.
		$formatted = $result;
		try {
			$formatted['movements'] = array_map(
				fn (array $m) => QtyScale::formatMovement($m, $this->config),
				$result['movements'],
			);
			$formatted['balances'] = array_map(
				fn (array $b) => QtyScale::formatBalance($b, $this->config),
				$result['balances'],
			);
			// F-06 feedback: an office receive carries a post-commit budget
			// snapshot so the scanner sees the spend land on the monthly
			// budget. Field/device callers never get money keys (A7 / NN-03).
			if ($asOffice && strtolower(trim((string)($p['kind'] ?? ''))) === 'receive') {
				$ls = $this->lowStock ?? \OCP\Server::get(\OCA\InventoryCheck\Service\LowStockService::class);
				$itemId = (int)($result['movements'][0]['itemId'] ?? 0);
				$budget = $itemId > 0 ? $ls->budgetForItem($actor, $itemId) : null;
				if ($budget !== null) {
					$formatted['budget'] = $budget;
				}
			}
		} catch (\Throwable $e) {
			if ($clientRequestId !== null) {
				$this->scanIdempotency->complete($actor, $clientRequestId, $result);
			}
			throw $e;
		}
		if ($clientRequestId !== null) {
			$this->scanIdempotency->complete($actor, $clientRequestId, $formatted);
		}
		return new JSONResponse($formatted);
	}

	/**
	 * F-18 shelf-scan onboarding: seat-only item create + optional opening
	 * balance, transactionally, riding the scan-idempotency mechanism (NN-11).
	 * Device tokens are rejected by caller type (NN-16). Duplicate scan_code
	 * → 409 + the resolved item so the app can offer "receive more".
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function createItem(): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$p = $this->request->getParams();
		$isOffice = $this->access->isOffice($uid);
		$clientRequestId = $this->scanIdempotency->normalizeClientRequestId(
			$p['clientRequestId'] ?? ($p['client_request_id'] ?? null),
		);
		$payloadHash = hash('sha256', json_encode([
			'scanCode' => (string)($p['scanCode'] ?? $p['scan_code'] ?? ''),
			'sku' => (string)($p['sku'] ?? ''),
			'name' => (string)($p['name'] ?? ''),
			'openingQty' => $p['openingQty'] ?? ($p['opening_qty'] ?? null),
			'locationId' => $p['locationId'] ?? ($p['location_id'] ?? null),
		]));
		if ($clientRequestId !== null) {
			$prior = $this->scanIdempotency->lookup($uid, 'item:' . $clientRequestId);
			if ($prior['status'] === ScanIdempotencyService::STATUS_DONE && is_array($prior['response'])) {
				if (!$this->scanIdempotency->payloadMatches($prior['payloadHash'], $payloadHash)) {
					throw new MobileGateException('idempotency_payload_mismatch');
				}
				return new JSONResponse($prior['response']);
			}
			if ($prior['status'] === ScanIdempotencyService::STATUS_PENDING) {
				if (!$this->scanIdempotency->releaseStalePending($uid, 'item:' . $clientRequestId)
					|| !$this->scanIdempotency->tryClaim($uid, 'item:' . $clientRequestId, $payloadHash)) {
					throw new MobileGateException('idempotency_in_flight');
				}
			} elseif (!$this->scanIdempotency->tryClaim($uid, 'item:' . $clientRequestId, $payloadHash)) {
				throw new MobileGateException('idempotency_in_flight');
			}
		}
		foreach (['reorderLevel', 'reorder_level', 'orderPackQty', 'order_pack_qty'] as $qtyKey) {
			if (array_key_exists($qtyKey, $p) && $p[$qtyKey] !== null && $p[$qtyKey] !== '') {
				$p[$qtyKey] = QtyScale::toStorage($this->config, $p[$qtyKey]);
			}
		}
		try {
			$created = $this->items->createForSeat($uid, $p, $isOffice);
		} catch (\OCA\InventoryCheck\Exception\ConflictException $e) {
			// Duplicate scan code: resolve and hand back the existing item (A19).
			$existing = null;
			$scan = trim((string)($p['scanCode'] ?? $p['scan_code'] ?? $p['sku'] ?? ''));
			if ($scan !== '') {
				try {
					$existing = MoneyVisibility::itemForMobile(
						$this->items->byCodeRaw($uid, $scan),
						false,
						$isOffice,
					);
				} catch (\Throwable) {
				}
			}
			if ($clientRequestId !== null) {
				$this->scanIdempotency->release($uid, 'item:' . $clientRequestId);
			}
			return new JSONResponse([
				'error' => ['code' => 'code_exists', 'message' => $this->l10n->t('Item already exists.'), 'details' => []],
				'item' => $existing,
			], 409);
		} catch (\Throwable $e) {
			if ($clientRequestId !== null) {
				$this->scanIdempotency->release($uid, 'item:' . $clientRequestId);
			}
			throw $e;
		}
		$opening = null;
		$openingQty = $p['openingQty'] ?? ($p['opening_qty'] ?? null);
		$openingLocId = (int)($p['locationId'] ?? ($p['location_id'] ?? 0));
		if ($openingQty !== null && $openingQty !== '' && $openingLocId > 0) {
			try {
				$opening = $this->movements->receiveForSeat(
					$uid,
					(int)$created['id'],
					$openingLocId,
					QtyScale::toStorage($this->config, $openingQty),
					'Opening balance',
					null,
					false,
				);
			} catch (\Throwable $e) {
				if ($clientRequestId !== null) {
					$this->scanIdempotency->release($uid, 'item:' . $clientRequestId);
				}
				throw $e;
			}
		}
		$response = [
			'item' => MoneyVisibility::itemForMobile(QtyScale::formatItem($created, $this->config), false, $isOffice),
			'opening' => $opening,
		];
		if ($clientRequestId !== null) {
			$this->scanIdempotency->complete($uid, 'item:' . $clientRequestId, $response);
		}
		return new JSONResponse($response, 201);
	}

	/**
	 * F-17 kits — mobile list (money-free, any gated caller).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function kits(): JSONResponse
	{
		[$uid, $device] = $this->resolveCaller(false);
		$this->gate->assertGate($uid, $device);
		return new JSONResponse($this->kitSvc()->list($this->actorUid($uid, $device)));
	}

	/** F-17 kit issue — seat issues all kit lines at a location, atomically. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function kitIssue(int $id): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		$p = $this->request->getParams();
		$this->kitSvc()->issue(
			$this->actorUid($uid, $device),
			$id,
			(int)($p['locationId'] ?? ($p['location_id'] ?? 0)),
			isset($p['reason']) ? (string)$p['reason'] : null,
		);
		return new JSONResponse(['ok' => true]);
	}

	/** F-23 lot recall — seats only (NN-16), money-free payload. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function lotByCode(string $code): JSONResponse
	{
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		return new JSONResponse($this->lotRecall->lookup($uid, rawurldecode($code)));
	}

	/** KitService is optional in unit-test constructions — resolve lazily. */
	private function kitSvc(): \OCA\InventoryCheck\Service\KitService
	{
		return $this->kits ?? \OCP\Server::get(\OCA\InventoryCheck\Service\KitService::class);
	}

	/** OrderSheetService is optional in unit-test constructions — resolve lazily. */
	private function orderSheetSvc(): \OCA\InventoryCheck\Service\OrderSheetService
	{
		return $this->orderSheets ?? \OCP\Server::get(\OCA\InventoryCheck\Service\OrderSheetService::class);
	}

	/** ItemMapper is optional in unit-test constructions — resolve lazily. */
	private function itemMapper(): \OCA\InventoryCheck\Db\ItemMapper
	{
		return $this->itemMapper ?? \OCP\Server::get(\OCA\InventoryCheck\Db\ItemMapper::class);
	}

	/** LotService is optional in unit-test constructions — resolve lazily. */
	private function lotSvc(): \OCA\InventoryCheck\Service\LotService
	{
		return $this->lotService ?? \OCP\Server::get(\OCA\InventoryCheck\Service\LotService::class);
	}

	/**
	 * IV-COMPANION-TODAY (C-3) Chef-Blick aggregate — estimated on-hand
	 * stock value plus receive spend today and over the rolling 30 days.
	 * Money surface: same session + office gate as lowStock — device tokens
	 * and field seats are refused (NN-01), bootstrap advertises
	 * capabilities.todayChefView to exactly the callers that pass here.
	 * All figures are estimates like the F-12/F4 reports, never a ledger.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function today(): JSONResponse
	{
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$this->access->requireOffice($uid);
		$reports = $this->reports ?? \OCP\Server::get(\OCA\InventoryCheck\Service\ReportService::class);
		$clock = $this->clock ?? \OCP\Server::get(\OCA\InventoryCheck\Service\Clock::class);
		$now = $clock->now();
		$dayStart = strtotime($clock->todayYmd() . ' 00:00:00 UTC');
		$valuation = $reports->valuation(QtyScale::factor($this->config));
		$spendToday = $reports->movementValue($dayStart, $now);
		$spend30d = $reports->movementValue($now - 30 * 86400, $now);
		return new JSONResponse([
			'chefView' => [
				'isEstimate' => true,
				'estStockValueMinor' => (int)($valuation['totalMinor'] ?? 0),
				'unpricedCount' => (int)($valuation['unpricedCount'] ?? 0),
				'spendTodayMinor' => (int)($spendToday['spendMinor'] ?? 0),
				'spend30dMinor' => (int)($spend30d['spendMinor'] ?? 0),
			],
			'serverNow' => (new \DateTimeImmutable('@' . $now))->format(\DateTimeInterface::ATOM),
		]);
	}

	/**
	 * IV-COMPANION-TODAY / F5 feed: in-stock lots inside the warn window,
	 * scoped to actor-visible locations (same rules as the web watch card —
	 * qty data only, no money). `total` is a lower bound from a limit+1
	 * probe so the Heute card can offer "show all" honestly without a
	 * second count query.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function lotsExpiring(): JSONResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		$limit = min(max((int)$this->request->getParam('limit', 20), 1), 100);
		$rows = $this->lotSvc()->expiringSoon($this->actorUid($uid, $device), $limit + 1);
		return new JSONResponse([
			'data' => array_slice($rows, 0, $limit),
			'total' => count($rows),
		]);
	}

	/**
	 * IV-LOT-EXPIRY-PACK mirror of lot#itemLots: FEFO lot list for one item
	 * (qty + expiry state, server-sorted). Same actor-visible location
	 * scope as the web picker — an inaccessible ?locationId collapses to
	 * the uniform 404 inside lotsWithStock, never an oracle. Qty only.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function itemLots(int $id): JSONResponse
	{
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		$locRaw = $this->request->getParam('locationId');
		$locationId = $locRaw !== null && $locRaw !== '' ? (int)$locRaw : null;
		return new JSONResponse([
			'data' => $this->lotSvc()->lotsWithStock($this->actorUid($uid, $device), $id, $locationId),
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function pairDevice(): JSONResponse
	{
		$code = (string)$this->request->getParam('code', '');
		return new JSONResponse($this->pairing->pair($code));
	}

	/** Companion P1 — favourites (session users only; devices have no favourites). */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function favourites(): JSONResponse
	{
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		return new JSONResponse(['data' => $this->favourites->list($uid)]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function addFavourite(): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$locationId = (int)$this->request->getParam('locationId', 0);
		return new JSONResponse(['data' => $this->favourites->add($uid, $locationId)]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function removeFavourite(int $locationId): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		return new JSONResponse(['data' => $this->favourites->remove($uid, $locationId)]);
	}

	/** Companion P2 — stocktake (session users; devices cannot inventur). */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function cycleCounts(): JSONResponse
	{
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$page = Pagination::parse($this->request->getParam('limit'), $this->request->getParam('offset'));
		$status = (string)$this->request->getParam('status', '');
		return new JSONResponse($this->cycles->list(
			$uid,
			$status !== '' ? $status : null,
			$page['limit'],
			$page['offset'],
		));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function cycleCountShow(int $id): JSONResponse
	{
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$blind = filter_var($this->request->getParam('blind', '0'), FILTER_VALIDATE_BOOLEAN);
		$page = Pagination::parse($this->request->getParam('limit'), $this->request->getParam('offset'));
		$campaign = $this->formatCycleCampaign(
			$this->cycles->get($uid, $id, $page['limit'], $page['offset']),
			$blind,
		);
		return new JSONResponse($campaign);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function cycleCountSetCount(int $lineId): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$p = $this->request->getParams();
		$blind = filter_var($p['blind'] ?? $this->request->getParam('blind', '0'), FILTER_VALIDATE_BOOLEAN);
		$line = $this->cycles->setCount(
			$uid,
			$lineId,
			QtyScale::toStorage($this->config, $p['qtyCounted'] ?? 0),
		);
		$formatted = QtyScale::formatCycleLine($line, $this->config);
		if ($blind) {
			// AF-IV13: mutation responses must not leak book qty either.
			unset($formatted['systemQty'], $formatted['currentQty'], $formatted['conflict']);
			$formatted['blind'] = true;
		}
		return new JSONResponse($formatted);
	}

	/**
	 * Companion product lookup: identify an unknown barcode for a field user.
	 * Read-only — no item is created. Same gate as every companion route
	 * (seat or device token) plus the admin feature toggle.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function productLookup(): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid, $device] = $this->resolveCaller(true);
		$this->gate->assertGate($uid, $device);
		$barcode = $this->request->getParam('barcode', '');
		try {
			if (!is_string($barcode)) {
				throw new LookupException('invalid_barcode', 'invalid', 422);
			}
			return new JSONResponse(
				$this->productLookup->lookup($barcode, $this->actorUid($uid, $device)),
			);
		} catch (LookupException $e) {
			$message = match ($e->errorCode) {
				'invalid_barcode' => $this->l10n->t('Enter a valid EAN or UPC barcode (8, 12, 13 or 14 digits).'),
				'rate_limited' => $this->l10n->t('Please wait a few seconds before searching again.'),
				'feature_disabled' => $this->l10n->t('Online product lookup is disabled.'),
				default => $this->l10n->t('Online product lookup is unavailable right now. Enter the item manually or try the web search link.'),
			};
			return new JSONResponse(
				['error' => ['code' => $e->errorCode, 'message' => $message, 'details' => []]],
				$e->status,
			);
		}
	}

	/**
	 * IV-RECEIVE-AGAINST-ORDER (C-8): sent order sheets for the receiving
	 * seat. Session users only (a scanner device cannot acknowledge diffs);
	 * the ACL mirrors the web order-sheet gate — office+ (AS-03, AC-6).
	 * Payload is qty-only — no price/cost/supplier-term keys exist on the
	 * mobile mirror (NN-01).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function orderSheets(): JSONResponse
	{
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$this->access->requireOffice($uid);
		$page = Pagination::parse($this->request->getParam('limit'), $this->request->getParam('offset'));
		$status = (string)$this->request->getParam('status', 'sent');
		return new JSONResponse($this->orderSheetSvc()->listForMobile(
			$uid,
			$status !== '' ? $status : null,
			$page['limit'],
			$page['offset'],
		));
	}

	/** Sheet detail with per-line ordered / received / open qty (qty-only). */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function orderSheetShow(int $id): JSONResponse
	{
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$this->access->requireOffice($uid);
		return new JSONResponse(
			$this->formatMobileOrderSheet($this->orderSheetSvc()->showForMobile($uid, $id)),
		);
	}

	/**
	 * C-8 receive-against-order: books one receive movement scoped to the
	 * sheet (ref_type='order_receive', ref_id=sheetId) and attributes the
	 * qty to that sheet's open lines inside the same TX — cancelled mid-flow
	 * rolls the whole booking back with order_sheet_closed (AC-7/AC-11).
	 *
	 * `ref` is the required client idempotency key: the 'orcv:' claim rides
	 * the scan-idempotency store, so an outbox retry replays the stored
	 * response instead of double-booking (NN-03/AC-8).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function orderSheetReceive(int $id): JSONResponse
	{
		$this->assertSafeMutationChannel();
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$this->access->requireOffice($uid);
		$p = $this->request->getParams();

		$itemId = $this->resolveOrderReceiveItemId($p);
		$locationId = (int)($p['locationId'] ?? ($p['location_id'] ?? 0));
		if ($locationId <= 0) {
			throw new ValidationException('validation_failed', '', [
				['field' => 'locationId', 'code' => 'validation_failed'],
			]);
		}
		$qtyStorage = QtyScale::toStorage($this->config, $p['qty'] ?? '');
		if ($qtyStorage <= 0) {
			throw new ValidationException('validation_failed', '', [
				['field' => 'qty', 'code' => 'validation_failed'],
			]);
		}
		$ref = $this->scanIdempotency->normalizeClientRequestId($p['ref'] ?? null);
		if ($ref === null) {
			throw new ValidationException('validation_failed', '', [
				['field' => 'ref', 'code' => 'validation_failed'],
			]);
		}
		$lotCode = null;
		if (isset($p['lotCode']) && $p['lotCode'] !== '') {
			$lotCode = (string)$p['lotCode'];
		}
		$expiresAt = isset($p['expiresAt']) && $p['expiresAt'] !== '' ? (int)$p['expiresAt'] : null;
		$locationCode = isset($p['locationCode'])
			? (string)$p['locationCode']
			: (isset($p['location_code']) ? (string)$p['location_code'] : null);
		$reason = isset($p['reason']) ? (string)$p['reason'] : null;

		$requestId = 'orcv:' . $ref;
		// Fingerprint covers every consumed field — an edited payload with a
		// recycled ref must collide as payload_mismatch, never replay stale.
		$payloadHash = hash('sha256', (string)json_encode([
			'sheetId' => $id,
			'itemId' => $itemId,
			'scanCode' => (string)($p['scanCode'] ?? ($p['scan_code'] ?? '')),
			'qty' => $p['qty'] ?? null,
			'locationId' => $locationId,
			'locationCode' => $locationCode,
			'lotCode' => $lotCode,
			'expiresAt' => $expiresAt,
			'reason' => $reason,
		]));
		$prior = $this->scanIdempotency->lookup($uid, $requestId);
		if ($prior['status'] === ScanIdempotencyService::STATUS_DONE && is_array($prior['response'])) {
			if (!$this->scanIdempotency->payloadMatches($prior['payloadHash'], $payloadHash)) {
				throw new MobileGateException('idempotency_payload_mismatch');
			}
			return new JSONResponse($prior['response']);
		}
		if ($prior['status'] === ScanIdempotencyService::STATUS_PENDING) {
			if (!$this->scanIdempotency->releaseStalePending($uid, $requestId)
				|| !$this->scanIdempotency->tryClaim($uid, $requestId, $payloadHash)) {
				throw new MobileGateException('idempotency_in_flight');
			}
		} elseif (!$this->scanIdempotency->tryClaim($uid, $requestId, $payloadHash)) {
			throw new MobileGateException('idempotency_in_flight');
		}
		try {
			$result = $this->movements->receiveAgainstOrder(
				$uid,
				$id,
				$itemId,
				$locationId,
				$qtyStorage,
				$reason,
				$lotCode,
				$expiresAt,
				$locationCode,
			);
		} catch (\Throwable $e) {
			$this->scanIdempotency->release($uid, $requestId);
			throw $e;
		}

		// Ledger committed — format after commit; a format failure still
		// completes the claim so retries ACK instead of hanging (scan parity).
		try {
			$result['movements'] = array_map(
				fn (array $m) => QtyScale::formatMovement($m, $this->config),
				$result['movements'],
			);
			$result['balances'] = array_map(
				fn (array $b) => QtyScale::formatBalance($b, $this->config),
				$result['balances'],
			);
			// Post-receive sheet snapshot — the diff screen derives from this.
			$result['sheet'] = $this->formatMobileOrderSheet(
				$this->orderSheetSvc()->showForMobile($uid, $id),
			);
		} catch (\Throwable $e) {
			$this->scanIdempotency->complete($uid, $requestId, $result);
			throw $e;
		}
		$this->scanIdempotency->complete($uid, $requestId, $result);
		return new JSONResponse($result);
	}

	/**
	 * scanCode → item resolution for order receives; an explicit itemId wins
	 * when both are sent (companion sends both for known items).
	 *
	 * @param array<string, mixed> $p
	 */
	private function resolveOrderReceiveItemId(array $p): int
	{
		$rawId = $p['itemId'] ?? ($p['item_id'] ?? null);
		if ($rawId !== null && $rawId !== '') {
			$item = $this->itemMapper()->findById((int)$rawId);
			return (int)$item->getId();
		}
		$code = CodeRules::trim((string)($p['scanCode'] ?? ($p['scan_code'] ?? ($p['code'] ?? ''))));
		if ($code === '') {
			throw new ValidationException('validation_failed', '', [
				['field' => 'scanCode', 'code' => 'validation_failed'],
			]);
		}
		$item = $this->itemMapper()->resolveByCode($code);
		if ($item === null) {
			throw new NotFoundException('code_not_found');
		}
		return (int)$item->getId();
	}

	/**
	 * Display-scale the qty fields of a mobile sheet payload. The service
	 * guarantees the key census (NN-01); formatting changes values only.
	 *
	 * @param array<string, mixed> $sheet
	 * @return array<string, mixed>
	 */
	private function formatMobileOrderSheet(array $sheet): array
	{
		if (isset($sheet['lines']) && is_array($sheet['lines'])) {
			$sheet['lines'] = array_map(
				function (array $line): array {
					foreach (['qtyOrdered', 'qtyReceived', 'qtyOpen'] as $key) {
						if (isset($line[$key]) && is_int($line[$key])) {
							$line[$key] = QtyScale::toDisplay($this->config, $line[$key]);
						}
					}
					return $line;
				},
				$sheet['lines'],
			);
		}
		return $sheet;
	}

	/**
	 * Session-backed mutations need a CSRF requesttoken. Device-token callers
	 * skip CSRF (PublicPage companions); a forged Authorization header must
	 * never short-circuit this check — resolveCaller ignores Authorization.
	 */
	private function assertSafeMutationChannel(): void
	{
		// Scoped agent token (D-01): AgentAuthMiddleware already authenticated
		// and scoped this request — the device-token/CSRF rungs do not apply.
		if ($this->agentContext !== null && $this->agentContext->isArmed()) {
			return;
		}
		$token = trim((string)$this->request->getHeader('X-IV-Device-Token'));
		if ($token !== '') {
			return;
		}
		if ($this->request->passesCSRFCheck()) {
			return;
		}
		throw new MobileGateException('auth_required');
	}

	/**
	 * @return array{0: string, 1: null}
	 */
	private function requireSessionUser(): array
	{
		[$uid, $device] = $this->resolveCaller(true);
		if ($device !== null || $uid === null) {
			// Device tokens are field-only; inventur/favourites need a named seat.
			throw new MobileGateException('auth_required');
		}
		return [$uid, null];
	}

	/**
	 * @param array<string, mixed> $campaign
	 * @return array<string, mixed>
	 */
	private function formatCycleCampaign(array $campaign, bool $blind): array
	{
		if (isset($campaign['lines']) && is_array($campaign['lines'])) {
			$campaign['lines'] = array_map(
				function (array $line) use ($blind): array {
					$formatted = QtyScale::formatCycleLine($line, $this->config);
					if ($blind) {
						// AF-IV13: never leak system/current qty OR conflict side-channels.
						unset(
							$formatted['systemQty'],
							$formatted['currentQty'],
							$formatted['conflict'],
						);
						$formatted['blind'] = true;
					}
					return $formatted;
				},
				$campaign['lines'],
			);
		}
		if ($blind) {
			unset($campaign['hasConflicts'], $campaign['conflictCount']);
		}
		$campaign['blind'] = $blind;
		return $campaign;
	}

	/**
	 * @return array{0: ?string, 1: ?\OCA\InventoryCheck\Db\ScanDevice}
	 */
	private function resolveCaller(bool $requireAuth): array
	{
		// Scoped agent token (D-01): AgentAuthMiddleware already authenticated
		// and scoped this request — the armed request-scoped principal wins over
		// device tokens and session cookies (explicit credential beats ambient
		// identity). The seat/license ladder still applies via assertGate below.
		if ($this->agentContext !== null && $this->agentContext->isArmed()) {
			return [(string)$this->agentContext->uid(), null];
		}
		$token = (string)$this->request->getHeader('X-IV-Device-Token');
		if ($token !== '') {
			$hash = $this->license->hashSecret($token);
			$device = $this->license->findDeviceByTokenHash($hash);
			// SPEC §9.1: unknown / garbage token → 401 auth (rung 1).
			// Deactivated slot that still holds this hash → 402 device_required (rung 5 / §9.3.4).
			if ($device === null) {
				throw new MobileGateException('auth_required');
			}
			if (!$device->getActive()) {
				throw new MobileGateException('device_required');
			}
			$this->pairing->touchLastSeen($device);
			return [null, $device];
		}
		$user = $this->userSession->getUser();
		if ($user === null) {
			if ($requireAuth) {
				throw new MobileGateException('auth_required');
			}
			return [null, null];
		}
		return [$user->getUID(), null];
	}
	/**
	 * Compact widget snapshot (NH-P2): one doc per sync + serverNow (MH-P18),
	 * 60 s/user cache. Same session + office gate as lowStock — device tokens
	 * and field seats are refused, and the gate runs BEFORE the cache read so
	 * a revoked seat can never be served a stale hit.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[NoAdminRequired]
	public function widgetSnapshot(): JSONResponse
	{
		[$uid] = $this->requireSessionUser();
		$this->gate->assertGate($uid, null);
		$this->access->requireOffice($uid);
		$cacheFactory = $this->cacheFactory ?? \OCP\Server::get(\OCP\ICacheFactory::class);
		$cache = $cacheFactory->createDistributed('inventorycheck_wsnap');
		$key = $uid . ':lowStock';
		if (($hit = $cache->get($key)) !== null) {
			return new JSONResponse($hit);
		}
		// Fixed doc — pagination params do not apply to the snapshot contract,
		// so a cached hit can never disagree with a cold-compute on params.
		$status = $this->lowStockData($uid, Pagination::DEFAULT_LIMIT, 0);
		$payload = ['status' => $status,
			'serverNow' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM)];
		$cache->set($key, $payload, 60);
		return new JSONResponse($payload);
	}

}
