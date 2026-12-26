<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Service;

use OCA\InventoryCheck\Db\ItemMapper;
use OCA\InventoryCheck\Db\MovementMapper;
use OCA\InventoryCheck\Db\OrderSheet;
use OCA\InventoryCheck\Db\OrderSheetLine;
use OCA\InventoryCheck\Db\OrderSheetLineMapper;
use OCA\InventoryCheck\Db\OrderSheetMapper;
use OCA\InventoryCheck\Db\SupplierMapper;
use OCA\InventoryCheck\Exception\ApprovalRequiredException;
use OCA\InventoryCheck\Exception\ValidationException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * F-13/F-15/F-16 order sheets: draft → sent → received|cancelled.
 * Receiving an item decrements matching open lines inside the movement TX
 * (called from MovementService post-commit hooks with the sheet lock).
 */
class OrderSheetService
{
	public function __construct(
		private readonly IDBConnection $db,
		private readonly OrderSheetMapper $sheets,
		private readonly OrderSheetLineMapper $lines,
		private readonly ItemMapper $items,
		private readonly SupplierMapper $suppliers,
		private readonly AccessControlService $access,
		private readonly RestockConfig $restock,
		private readonly Clock $clock,
		private readonly IConfig $config,
		private readonly ?IMailer $mailer = null,
		private readonly ?IUserManager $userManager = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?MovementMapper $movements = null,
	) {
	}

	/** @return array{data: list<array<string, mixed>>} */
	public function list(string $actorUid, ?string $status, int $limit, int $offset): array
	{
		$this->access->requireOffice($actorUid);
		return ['data' => array_map(
			static fn (OrderSheet $s) => $s->toApi(),
			$this->sheets->search($status, $limit, $offset),
		)];
	}

	/** @return array{sheet: array<string, mixed>, lines: list<array<string, mixed>>} */
	public function show(string $actorUid, int $id): array
	{
		$this->access->requireOffice($actorUid);
		$sheet = $this->sheets->findById($id);
		$lines = $this->lines->findBySheet($id);
		$names = [];
		foreach ($lines as $l) {
			$names[$l->getItemId()] = null;
		}
		$out = [];
		foreach ($lines as $l) {
			$api = $l->toApi();
			if (!isset($names[$l->getItemId()])) {
				$item = $this->items->findById($l->getItemId());
				$names[$l->getItemId()] = ['sku' => $item->getSku(), 'name' => $item->getName()];
			}
			$api['sku'] = $names[$l->getItemId()]['sku'];
			$api['name'] = $names[$l->getItemId()]['name'];
			$out[] = $api;
		}
		return ['sheet' => $sheet->toApi(), 'lines' => $out];
	}

	/**
	 * Create a draft sheet from a set of low-stock rows (office+).
	 *
	 * @param list<array{itemId:int, qty:int}> $linesIn storage units
	 */
	public function create(string $actorUid, ?int $supplierId, ?string $supplierName, ?string $note, array $linesIn): array
	{
		$this->access->requireOffice($actorUid);
		if (count($linesIn) === 0 || count($linesIn) > 200) {
			throw new ValidationException('validation_failed', '', [['field' => 'lines', 'code' => 'validation_failed']]);
		}
		if ($supplierId !== null) {
			$s = $this->suppliers->findById($supplierId);
			$supplierName = $s->getName();
		}
		$now = $this->clock->now();
		$sheetId = 0;
		$this->db->beginTransaction();
		try {
			$sheet = new OrderSheet();
			$sheet->setSupplierId($supplierId);
			$sheet->setSupplierName($supplierName !== null ? mb_substr($supplierName, 0, 200) : null);
			$sheet->setStatus(OrderSheet::STATUS_DRAFT);
			$sheet->setNote($note !== null ? mb_substr($note, 0, 512) : null);
			$sheet->setCreatedBy($actorUid);
			$sheet->setCreatedAt($now);
			$sheet = $this->sheets->insert($sheet);
			$sheetId = (int)$sheet->getId();
			$res = $this->insertDraftLines($sheetId, $linesIn);
			if ($res['count'] === 0) {
				throw new ValidationException('validation_failed', '', [['field' => 'lines', 'code' => 'validation_failed']]);
			}
			$sheet->setTotalMinor($res['total']);
			$this->sheets->update($sheet);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $this->show($actorUid, $sheetId);
	}

	/**
	 * Replace a draft's lines wholesale — the "adjust the order to fit the
	 * budget" path (Reynolds ruling): office+ trims quantities or drops
	 * lines, the sheet re-totals, and send() re-checks the cycle. Draft
	 * only: sent sheets are immutable snapshots whose lines carry
	 * received_qty against open receives.
	 *
	 * @param list<array{itemId:int, qty:int}> $linesIn storage units
	 * @return array{sheet: array<string, mixed>, lines: list<array<string, mixed>>}
	 */
	public function replaceLines(string $actorUid, int $id, array $linesIn): array
	{
		$this->access->requireOffice($actorUid);
		if (count($linesIn) === 0 || count($linesIn) > 200) {
			throw new ValidationException('validation_failed', '', [['field' => 'lines', 'code' => 'validation_failed']]);
		}
		$this->db->beginTransaction();
		try {
			$sheet = $this->sheets->findById($id);
			if ($sheet->getStatus() !== OrderSheet::STATUS_DRAFT) {
				throw new ValidationException('order_sheet_not_draft');
			}
			$this->lines->deleteBySheet($id);
			$res = $this->insertDraftLines($id, $linesIn);
			if ($res['count'] === 0) {
				throw new ValidationException('validation_failed', '', [['field' => 'lines', 'code' => 'validation_failed']]);
			}
			$sheet->setTotalMinor($res['total']);
			$this->sheets->update($sheet);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $this->show($actorUid, $id);
	}

	/**
	 * Insert deduped lines for a sheet — shared by create() and
	 * replaceLines() so both paths validate identically.
	 *
	 * @param list<array{itemId:int, qty:int}> $linesIn storage units
	 * @return array{total: int, count: int}
	 */
	private function insertDraftLines(int $sheetId, array $linesIn): array
	{
		$total = 0;
		$seen = [];
		$factor = QtyScale::factor($this->config);
		$max = QtyScale::maxStorage($this->config);
		foreach ($linesIn as $l) {
			$itemId = (int)($l['itemId'] ?? 0);
			$qty = (int)($l['qty'] ?? 0);
			if ($itemId <= 0 || isset($seen[$itemId])) {
				continue;
			}
			$item = $this->items->findById($itemId);
			if ($qty < 1 || $qty > $max) {
				throw new ValidationException('validation_failed', '', [['field' => 'qty', 'code' => 'validation_failed']]);
			}
			$est = RestockEstimate::lineMinor($qty, $item->getOrderPackQty(), $item->getOrderPackPriceMinor(), $item->getLastPriceMinor(), $factor);
			$total += $est ?? 0;
			$line = new OrderSheetLine();
			$line->setSheetId($sheetId);
			$line->setItemId($itemId);
			$line->setQty($qty);
			$line->setLineEstMinor($est);
			$this->lines->insert($line);
			$seen[$itemId] = true;
		}
		return ['total' => $total, 'count' => count($seen)];
	}

	/**
	 * F-16: send requires app-admin when total exceeds the approval threshold.
	 */
	public function send(string $actorUid, int $id): void
	{
		$this->access->requireOffice($actorUid);
		$this->db->beginTransaction();
		try {
			$sheet = $this->sheets->findById($id);
			if ($sheet->getStatus() !== OrderSheet::STATUS_DRAFT) {
				throw new ValidationException('order_sheet_not_draft');
			}
			$threshold = $this->restock->approvalThresholdMinor();
			if ($threshold !== null && ($sheet->getTotalMinor() ?? 0) > $threshold
				&& !$this->access->isAppAdmin($actorUid)) {
				throw new ApprovalRequiredException();
			}
			$this->enforceBudgetCycle($actorUid, $sheet);
			$this->sheets->setStatus($id, OrderSheet::STATUS_SENT, $this->clock->now());
			$this->db->commit();
			$this->emailSupplier($sheet, $actorUid);
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Budget-cycle enforcement (Reynolds ruling): a draft may only leave
	 * when its per-category cost fits what the monthly budget has left.
	 * Overage needs the owner (app-admin); beyond the configured emergency
	 * ceiling nobody sends. Informational budget states elsewhere stay
	 * untouched — this is the one place the ruling has teeth.
	 */
	private function enforceBudgetCycle(string $actorUid, OrderSheet $sheet): void
	{
		if ($this->movements === null) {
			return;
		}
		$budgets = $this->restock->budgets();
		$lines = $this->lines->findBySheet($sheet->getId());
		if ($budgets === [] || $lines === []) {
			return;
		}
		$factor = QtyScale::factor($this->config);
		// Batch-dedupe item loads — one findById per unique item, not per line.
		$itemById = [];
		foreach ($lines as $line) {
			$itemId = $line->getItemId();
			if (!isset($itemById[$itemId])) {
				$itemById[$itemId] = $this->items->findById($itemId);
			}
		}
		$estByCat = [];
		$unpricedCapped = false;
		foreach ($lines as $line) {
			$item = $itemById[$line->getItemId()];
			$cat = $item->getCategory() ?? RestockConfig::UNCATEGORIZED;
			$est = RestockEstimate::lineMinor(
				$line->getQty(),
				$item->getOrderPackQty(),
				$item->getOrderPackPriceMinor(),
				$item->getLastPriceMinor(),
				$factor,
			);
			if ($est === null) {
				if (($budgets[$cat] ?? 0) > 0) {
					$unpricedCapped = true;
				}
				continue;
			}
			$estByCat[$cat] = ($estByCat[$cat] ?? 0) + $est;
		}
		$mtdByCat = $this->movements->receivedSpendByCategorySince(
			(new \DateTimeImmutable('first day of this month'))->setTime(0, 0, 0)->getTimestamp(),
			$this->clock->now(),
		);
		if (isset($mtdByCat[''])) {
			$mtdByCat[RestockConfig::UNCATEGORIZED] = ($mtdByCat[RestockConfig::UNCATEGORIZED] ?? 0) + $mtdByCat[''];
			unset($mtdByCat['']);
		}
		$emergency = $this->restock->emergencyBudgetMinor() ?? 0;
		$totalOverage = 0;
		foreach ($estByCat as $cat => $est) {
			$budget = $budgets[$cat] ?? null;
			if ($budget === null || $budget <= 0) {
				continue;
			}
			$remaining = max(0, $budget - ($mtdByCat[$cat] ?? 0));
			$totalOverage += max(0, $est - $remaining);
		}
		if ($emergency > 0 && $totalOverage > $emergency) {
			throw new ValidationException('budget_exceeded', '', [
				['field' => 'totalMinor', 'code' => 'budget_exceeded'],
			]);
		}
		if (($totalOverage > 0 || $unpricedCapped) && !$this->access->isAppAdmin($actorUid)) {
			throw new ApprovalRequiredException();
		}
	}

	public function cancel(string $actorUid, int $id): void
	{
		$this->access->requireOffice($actorUid);
		$sheet = $this->sheets->findById($id);
		if ($sheet->getStatus() === OrderSheet::STATUS_RECEIVED || $sheet->getStatus() === OrderSheet::STATUS_CANCELLED) {
			throw new ValidationException('order_sheet_closed');
		}
		$this->sheets->setStatus($id, OrderSheet::STATUS_CANCELLED, $this->clock->now());
	}

	/**
	 * IV-RECEIVE-AGAINST-ORDER (C-8): mobile sheet list — same office ACL as
	 * the web surface (AS-03) but a qty-only payload: no totalMinor, note,
	 * supplierId or line estimates may cross to a field seat (NN-01).
	 *
	 * @return array{data: list<array<string, mixed>>}
	 */
	public function listForMobile(string $actorUid, ?string $status, int $limit, int $offset): array
	{
		$this->access->requireOffice($actorUid);
		$sheets = $this->sheets->search($status, $limit, $offset);
		$counts = $this->lines->lineCountsForSheets(array_map(
			static fn (OrderSheet $s): int => (int)$s->getId(),
			$sheets,
		));
		return ['data' => array_map(
			static fn (OrderSheet $s): array => [
				'id' => (int)$s->getId(),
				'supplierName' => $s->getSupplierName(),
				'status' => $s->getStatus(),
				'lineCount' => $counts[(int)$s->getId()] ?? 0,
				'createdAt' => $s->getCreatedAt(),
				'sentAt' => $s->getSentAt(),
			],
			$sheets,
		)];
	}

	/**
	 * C-8 mobile sheet detail — per-line ordered / received / open qty plus
	 * the code fields the receive flow needs (scanCode, sku, trackMode).
	 * Money keys (totalMinor / lineEstMinor / supplier terms) never leave
	 * the server on this surface (NN-01).
	 *
	 * @return array<string, mixed>
	 */
	public function showForMobile(string $actorUid, int $id): array
	{
		$this->access->requireOffice($actorUid);
		$sheet = $this->sheets->findById($id);
		$lines = $this->lines->findBySheet($id);
		$itemById = [];
		$out = [];
		foreach ($lines as $l) {
			$itemId = $l->getItemId();
			if (!isset($itemById[$itemId])) {
				$itemById[$itemId] = $this->items->findById($itemId);
			}
			$item = $itemById[$itemId];
			$trackMode = $item->getTrackMode();
			$out[] = [
				'lineId' => (int)$l->getId(),
				'itemId' => $itemId,
				'name' => $item->getName(),
				'sku' => $item->getSku(),
				'scanCode' => $item->getScanCode(),
				'qtyOrdered' => $l->getQty(),
				'qtyReceived' => $l->getReceivedQty(),
				'qtyOpen' => max(0, $l->getQty() - $l->getReceivedQty()),
				'uom' => $item->getUom(),
				'trackMode' => $trackMode,
				'lotRequired' => $trackMode !== 'none',
			];
		}
		return [
			'id' => (int)$sheet->getId(),
			'supplierName' => $sheet->getSupplierName(),
			'status' => $sheet->getStatus(),
			'createdAt' => $sheet->getCreatedAt(),
			'sentAt' => $sheet->getSentAt(),
			'lines' => $out,
		];
	}

	/**
	 * C-8: receive scoped to ONE sheet — runs inside the movement TX so a
	 * failure rolls the booking back atomically. The sheet must still be
	 * 'sent': a sheet cancelled mid-flow rejects the whole receive with the
	 * same uniform error the queued outbox entry surfaces (AC-7/AC-11).
	 *
	 * Open lines are covered first; any surplus beyond the ordered qty lands
	 * on the item's last line UNCAPPED so the diff screen can show the
	 * over-delivery (spec §9 — over must be quittiert, never clamped away).
	 * An item with no line on this sheet falls back to the global
	 * oldest-first coverage — the "off-sheet plain receive" branch (AC-2).
	 */
	public function applyReceiveToSheet(int $sheetId, int $itemId, int $qty): void
	{
		$sheet = $this->sheets->findById($sheetId);
		if ($sheet->getStatus() !== OrderSheet::STATUS_SENT) {
			throw new ValidationException('order_sheet_closed');
		}
		$lines = $this->lines->linesForItem($itemId, $sheetId);
		if ($lines === []) {
			// Off-sheet receive: keep plain-receive semantics for other open
			// orders (this sheet cannot match — it has no line for the item).
			$this->applyReceive($itemId, $qty);
			return;
		}
		$remaining = $qty;
		$lastTouched = null;
		foreach ($lines as $line) {
			if ($remaining <= 0) {
				break;
			}
			$open = $line['qty'] - $line['received_qty'];
			if ($open <= 0) {
				continue;
			}
			$cover = min($remaining, $open);
			$this->lines->incrementReceivedQty($line['id'], $cover);
			$remaining -= $cover;
			$lastTouched = $line['id'];
		}
		if ($remaining > 0) {
			$target = $lastTouched ?? (int)$lines[count($lines) - 1]['id'];
			$this->lines->incrementReceivedQty($target, $remaining);
		}
		if ($this->lines->allLinesReceived($sheetId)) {
			$this->sheets->setStatus($sheetId, OrderSheet::STATUS_RECEIVED, $this->clock->now());
		}
	}

	/**
	 * F-13 auto-progress: called inside the movement TX after balance locks.
	 * Covers open sent-sheet lines for the item oldest-first; sheet → received
	 * when every line is covered.
	 */
	public function applyReceive(int $itemId, int $qty): void
	{
		$now = $this->clock->now();
		foreach ($this->sheets->openSheetIdsForItem($itemId) as $sheetId) {
			$remaining = $qty;
			foreach ($this->lines->openLinesForItem($itemId, $sheetId) as $line) {
				if ($remaining <= 0) {
					break;
				}
				$cover = min($remaining, $line['qty'] - $line['received_qty']);
				$this->lines->decrementLine($line['id'], $cover);
				$remaining -= $cover;
			}
			if ($this->lines->allLinesReceived($sheetId)) {
				$this->sheets->setStatus($sheetId, OrderSheet::STATUS_RECEIVED, $now);
			}
		}
	}

	/** F-15: email the sheet to the supplier — best-effort, never fails send. */
	private function emailSupplier(OrderSheet $sheet, string $actorUid): void
	{
		if ($this->mailer === null || $sheet->getSupplierId() === null || $this->logger === null) {
			return;
		}
		try {
			$supplier = $this->suppliers->findById($sheet->getSupplierId());
			$email = $supplier->getEmail();
			if ($email === null || $email === '') {
				return;
			}
			$body = $this->renderText((int)$sheet->getId());
			$msg = $this->mailer->createMessage();
			$msg->setTo([$email => $supplier->getName()]);
			$msg->setSubject('Order sheet #' . $sheet->getId());
			$msg->setPlainBody($body);
			// outbound-mail-guard:ok — one mail per sheet (DRAFT→SENT status gate); send route carries #[UserRateLimit(20/60)] durable per-actor bound
			$this->mailer->send($msg);
		} catch (\Throwable $e) {
			$this->logger->warning('InventoryCheck order sheet email failed', [
				'app' => \OCA\InventoryCheck\AppInfo\Application::APP_ID,
				'sheetId' => $sheet->getId(),
				'message' => $e->getMessage(),
			]);
		}
	}

	/** Plain-text sheet for email/print (F-15). */
	public function renderText(int $id): string
	{
		$sheet = $this->sheets->findById($id);
		$lines = $this->lines->findBySheet($id);
		$out = 'InventoryCheck order sheet #' . $id . "\n";
		$out .= 'Supplier: ' . ($sheet->getSupplierName() ?? '—') . "\n\n";
		foreach ($lines as $l) {
			$item = $this->items->findById($l->getItemId());
			$out .= sprintf("%s\t%s\t%s\n", $item->getSku(), $item->getName(), (string)QtyScale::toDisplay($this->config, $l->getQty()));
		}
		return $out;
	}
}
