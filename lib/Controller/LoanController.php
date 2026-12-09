<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Controller;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\LoanEvidenceService;
use OCA\InventoryCheck\Service\LoanService;
use OCA\InventoryCheck\Service\QtyScale;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;

/**
 * F2 Wave A loan lifecycle — office+ custody writes. Returns the
 * decorated loan + movement so the UI can refresh stock and the
 * "Ausgeliehen" list in one render.
 */
class LoanController extends Controller
{
	public function __construct(
		IRequest $request,
		private readonly LoanService $loans,
		private readonly AccessControlService $access,
		private readonly IConfig $config,
		private readonly ?LoanEvidenceService $evidence = null,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Checkout: POST /api/loans {itemId, locationId, personId, qty, dueAt, lotCode, conditionOut, note} */
	#[NoAdminRequired]
	public function create(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$result = $this->loans->checkout(
			$uid,
			$this->toInt($this->request->getParam('itemId'), 0),
			$this->toInt($this->request->getParam('locationId'), 0),
			$this->toInt($this->request->getParam('personId'), 0),
			QtyScale::toStorage($this->config, $this->request->getParam('qty', '')),
			$this->nullableInt($this->request->getParam('dueAt')),
			$this->request->getParam('lotCode'),
			$this->request->getParam('conditionOut'),
			$this->request->getParam('note'),
		);
		$loan = $result['loan'];
		return new JSONResponse([
			'loan' => QtyScale::formatLoan($loan->toApi(), $this->config),
			'movement' => $this->movementToApi($result['movement']),
		], 201);
	}

	/** Check-in: POST /api/loans/{id}/checkin {qty, conditionIn, note} */
	#[NoAdminRequired]
	public function checkin(int $id): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$result = $this->loans->checkin(
			$uid,
			$id,
			QtyScale::toStorage($this->config, $this->request->getParam('qty', '')),
			$this->request->getParam('conditionIn'),
			$this->request->getParam('note'),
		);
		return new JSONResponse([
			'loan' => QtyScale::formatLoan($result['loan']->toApi(), $this->config),
			'movement' => $this->movementToApi($result['movement']),
		]);
	}

	/** Terminal mark-lost: POST /api/loans/{id}/lost {note} */
	#[NoAdminRequired]
	public function lost(int $id): JSONResponse
	{
		$uid = $this->access->currentUserId();
		return new JSONResponse(['loan' => QtyScale::formatLoan(
			$this->loans->markLost($uid, $id, $this->request->getParam('note'))->toApi(),
			$this->config,
		)]);
	}

	/** Wave B: office read of the loan signature blob (audit trail). */
	#[NoAdminRequired]
	public function evidenceSignature(int $id): \OCP\AppFramework\Http\DataDisplayResponse
	{
		return $this->evidenceBlob($id, 'signature');
	}

	/** Wave B: office read of the damage-photo blob (audit trail). */
	#[NoAdminRequired]
	public function evidenceDamagePhoto(int $id): \OCP\AppFramework\Http\DataDisplayResponse
	{
		return $this->evidenceBlob($id, 'damage-photo');
	}

	private function evidenceBlob(int $id, string $kind): \OCP\AppFramework\Http\DataDisplayResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireOffice($uid);
		if ($this->evidence === null) {
			throw new \OCA\InventoryCheck\Exception\NotFoundException('unknown_loan');
		}
		$blob = $this->evidence->read($uid, $id, $kind);
		$response = new \OCP\AppFramework\Http\DataDisplayResponse($blob['content'], 200, ['Content-Type' => $blob['mime']]);
		$response->cacheFor(3600, false, true);
		return $response;
	}

	/** Overview list + counts for the start-page card. */
	#[NoAdminRequired]
	public function index(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$out = $this->loans->overview(
			$uid,
			$this->request->getParam('overdueOnly') !== null,
			$this->toInt($this->request->getParam('limit'), 50),
			$this->toInt($this->request->getParam('offset'), 0),
		);
		$out['loans'] = array_map(
			fn (array $loan): array => QtyScale::formatLoan($loan, $this->config),
			$out['loans'],
		);
		return new JSONResponse($out);
	}

	/** Item detail "Ausgeliehen" section. */
	#[NoAdminRequired]
	public function forItem(int $itemId): JSONResponse
	{
		$uid = $this->access->currentUserId();
		return new JSONResponse(['loans' => array_map(
			fn (array $loan): array => QtyScale::formatLoan($loan, $this->config),
			$this->loans->openForItem($uid, $itemId),
		)]);
	}

	private function movementToApi(\OCA\InventoryCheck\Db\Movement $m): array
	{
		return QtyScale::formatMovement($m->toApi(), $this->config);
	}

	private function toInt(mixed $v, int $default): int
	{
		return $v === null ? $default : (int)$v;
	}

	private function nullableInt(mixed $v): ?int
	{
		if ($v === null || $v === '') {
			return null;
		}
		$n = (int)$v;
		return $n > 0 ? $n : null;
	}
}
