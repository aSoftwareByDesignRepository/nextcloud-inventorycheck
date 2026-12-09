<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Integration;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Controller\LoanController;
use OCA\InventoryCheck\Controller\ReservationController;
use OCA\InventoryCheck\Db\BalanceMapper;
use OCA\InventoryCheck\Db\LoanMapper;
use OCA\InventoryCheck\Db\ReservationMapper;
use OCA\InventoryCheck\Exception\ValidationException;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\ItemService;
use OCA\InventoryCheck\Service\LocationService;
use OCA\InventoryCheck\Service\LoanEvidenceService;
use OCA\InventoryCheck\Service\LoanService;
use OCA\InventoryCheck\Service\MovementService;
use OCA\InventoryCheck\Service\PersonService;
use OCA\InventoryCheck\Service\QtyScale;
use OCA\InventoryCheck\Service\ReservationService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use Test\TestCase;

/**
 * Regression proof for the custody quantity wire contract: HTTP callers
 * always use display units; services/database rows remain integer storage
 * units (milli-units while qty_scale=3).
 *
 * @group DB
 */
final class CustodyQuantityScaleContractIntegrationTest extends TestCase
{
	private const ADMIN = 'admin';

	private IConfig $config;
	private IDBConnection $db;
	private string $prevQtyScale = '';
	/** @var list<string> */
	private array $suffixes = [];
	private LocationService $locations;
	private ItemService $items;
	private MovementService $movements;
	private PersonService $persons;
	private LoanService $loans;
	private ReservationService $reservations;
	private LoanMapper $loanMapper;
	private ReservationMapper $reservationMapper;
	private BalanceMapper $balanceMapper;
	private AccessControlService $access;
	private ?LoanEvidenceService $evidence;

	protected function setUp(): void
	{
		parent::setUp();
		$c = (new Application())->getContainer();
		$this->config = Server::get(IConfig::class);
		$this->db = Server::get(IDBConnection::class);
		$this->prevQtyScale = $this->config->getAppValue(Application::APP_ID, QtyScale::KEY, '');
		$this->locations = $c->get(LocationService::class);
		$this->items = $c->get(ItemService::class);
		$this->movements = $c->get(MovementService::class);
		$this->persons = $c->get(PersonService::class);
		$this->loans = $c->get(LoanService::class);
		$this->reservations = $c->get(ReservationService::class);
		$this->loanMapper = $c->get(LoanMapper::class);
		$this->reservationMapper = $c->get(ReservationMapper::class);
		$this->balanceMapper = $c->get(BalanceMapper::class);
		$this->access = $c->get(AccessControlService::class);
		$this->evidence = $c->get(LoanEvidenceService::class);
		$session = Server::get(IUserSession::class);
		$user = Server::get(IUserManager::class)->get(self::ADMIN);
		self::assertNotNull($user);
		$session->setUser($user);
	}

	protected function tearDown(): void
	{
		$this->cleanupFixtures();
		if ($this->prevQtyScale === '') {
			$this->config->deleteAppValue(Application::APP_ID, QtyScale::KEY);
		} else {
			$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, $this->prevQtyScale);
		}
		parent::tearDown();
	}

	/** @param array<string,mixed> $params */
	private function request(array $params): IRequest
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default,
		);
		return $request;
	}

	private function cleanupFixtures(): void
	{
		foreach ($this->suffixes as $suffix) {
			$itemIds = $this->idsLike('iv_items', 'sku', $suffix);
			$personIds = $this->idsLike('iv_persons', 'display_name', $suffix);
			$locationIds = $this->idsLike('iv_locations', 'code', $suffix);
			foreach ($itemIds as $id) {
				$this->deleteWhere('iv_loans', 'item_id', $id);
				$this->deleteWhere('iv_reservations', 'item_id', $id);
				$this->deleteWhere('iv_movements', 'item_id', $id);
				$this->deleteWhere('iv_balances', 'item_id', $id);
			}
			foreach ($personIds as $id) {
				$this->deleteWhere('iv_loans', 'person_id', $id);
				$this->deleteWhere('iv_reservations', 'person_id', $id);
			}
			foreach ($locationIds as $id) {
				$this->deleteWhere('iv_loans', 'location_id', $id);
				$this->deleteWhere('iv_reservations', 'location_id', $id);
				$this->deleteWhere('iv_movements', 'location_id', $id);
				$this->deleteWhere('iv_balances', 'location_id', $id);
			}
			foreach ($itemIds as $id) {
				$this->deleteWhere('iv_items', 'id', $id);
			}
			foreach ($personIds as $id) {
				$this->deleteWhere('iv_persons', 'id', $id);
			}
			foreach ($locationIds as $id) {
				$this->deleteWhere('iv_locations', 'id', $id);
			}
		}
		$this->suffixes = [];
	}

	/** @return list<int> */
	private function idsLike(string $table, string $column, string $suffix): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($table)
			->where($qb->expr()->like($column, $qb->createNamedParameter('%' . $suffix)));
		return array_map(
			static fn (array $row): int => (int)$row['id'],
			$qb->executeQuery()->fetchAll(),
		);
	}

	private function deleteWhere(string $table, string $column, int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)
			->where($qb->expr()->eq($column, $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	private function loanController(array $params): LoanController
	{
		return new LoanController(
			$this->request($params),
			$this->loans,
			$this->access,
			$this->config,
			$this->evidence,
		);
	}

	private function reservationController(array $params): ReservationController
	{
		return new ReservationController(
			$this->request($params),
			$this->reservations,
			$this->access,
			$this->config,
		);
	}

	/** @return array{0:array,1:array,2:object} */
	private function fixture(string $suffix, int $receiveStorageQty): array
	{
		$this->suffixes[] = $suffix;
		$loc = $this->locations->create(self::ADMIN, [
			'code' => 'QS-L-' . $suffix, 'name' => 'Qty scale loc', 'kind' => 'site',
		]);
		$item = $this->items->create(self::ADMIN, [
			'sku' => 'QS-I-' . $suffix, 'name' => 'Qty scale item', 'uom' => 'pcs',
		]);
		$this->movements->receive(self::ADMIN, (int)$item['id'], (int)$loc['id'], $receiveStorageQty, null);
		$person = $this->persons->create(self::ADMIN, 'Qty Person ' . $suffix, 'QP-' . $suffix, null, null);
		return [$loc, $item, $person];
	}

	public function testScale3WebCustodyAndReservationUseDisplayUnitsOnTheWire(): void
	{
		$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, '3');
		$suffix = bin2hex(random_bytes(4));
		[$loc, $item, $person] = $this->fixture($suffix, 5000);
		$itemId = (int)$item['id'];
		$locId = (int)$loc['id'];
		$personId = (int)$person->getId();
		$due = time() + 86400;

		// Receive 5 display units is stored as 5000 milli. Checking out the
		// display quantity "2" must move exactly 2000 storage units.
		$checkout = $this->loanController([
			'itemId' => $itemId,
			'locationId' => $locId,
			'personId' => $personId,
			'qty' => '2',
			'dueAt' => $due,
		])->create();
		self::assertSame(201, $checkout->getStatus());
		$checkoutData = $checkout->getData();
		self::assertSame('2', $checkoutData['loan']['qty']);
		self::assertSame('0', $checkoutData['loan']['qtyReturned']);
		self::assertSame('2', $checkoutData['loan']['outstanding']);
		self::assertSame('-2', $checkoutData['movement']['qtyDelta']);
		self::assertSame('3', $checkoutData['movement']['qtyAfter']);
		$loanId = (int)$checkoutData['loan']['id'];
		self::assertSame(2000, $this->loanMapper->findById($loanId)->getQty());
		self::assertSame(3000, $this->balanceMapper->findPair($itemId, $locId)?->getQty());

		// Over-return is still refused before mutation: 3 display units are
		// more than the outstanding 2, not a raw 3 milli-unit sliver.
		try {
			$this->loanController(['qty' => '3'])->checkin($loanId);
			self::fail('over-return must be rejected');
		} catch (ValidationException $e) {
			self::assertSame('qty_exceeds_outstanding', $e->getErrorCode());
		}
		self::assertSame(0, $this->loanMapper->findById($loanId)->getQtyReturned());
		self::assertSame(3000, $this->balanceMapper->findPair($itemId, $locId)?->getQty());

		// Partial return "1" and full remaining return "1" restore exactly 5.
		$partial = $this->loanController(['qty' => '1', 'conditionIn' => 'ok'])->checkin($loanId)->getData();
		self::assertSame('1', $partial['loan']['qtyReturned']);
		self::assertSame('1', $partial['loan']['outstanding']);
		self::assertSame('1', $partial['movement']['qtyDelta']);
		self::assertSame('4', $partial['movement']['qtyAfter']);
		self::assertSame(1000, $this->loanMapper->findById($loanId)->getQtyReturned());
		self::assertSame(4000, $this->balanceMapper->findPair($itemId, $locId)?->getQty());

		$full = $this->loanController(['qty' => '1', 'conditionIn' => 'ok'])->checkin($loanId)->getData();
		self::assertSame('returned', $full['loan']['status']);
		self::assertSame('2', $full['loan']['qtyReturned']);
		self::assertSame('0', $full['loan']['outstanding']);
		self::assertSame('5', $full['movement']['qtyAfter']);
		self::assertSame(5000, $this->balanceMapper->findPair($itemId, $locId)?->getQty());

		// Fractional reservations use the same display-unit wire contract.
		$from = time() - 300;
		$to = time() + 3600;
		$res = $this->reservationController([
			'itemId' => $itemId,
			'locationId' => $locId,
			'qty' => '1.5',
			'fromTs' => $from,
			'toTs' => $to,
			'personId' => $personId,
			'eventLabel' => 'Qty scale ' . $suffix,
		])->create()->getData();
		self::assertSame('1.5', $res['reservation']['qty']);
		$reservationId = (int)$res['reservation']['id'];
		self::assertSame(1500, $this->reservationMapper->findById($reservationId)->getQty());

		$list = $this->reservationController([])->forItem($itemId)->getData();
		$row = null;
		foreach ($list['reservations'] as $candidate) {
			if ((int)$candidate['id'] === $reservationId) {
				$row = $candidate;
				break;
			}
		}
		self::assertNotNull($row);
		self::assertSame('1.5', $row['qty']);

		$availability = $this->reservationController(['locationId' => $locId])->availability($itemId)->getData();
		self::assertSame('5', $availability['balance']);
		self::assertSame('1.5', $availability['reserved']);
		self::assertSame('3.5', $availability['available']);

		$converted = $this->reservationController([])->convert($reservationId)->getData();
		self::assertSame('1.5', $converted['loan']['qty']);
		self::assertSame('1.5', $converted['loan']['outstanding']);
		self::assertSame(1500, $this->loanMapper->findById((int)$converted['loan']['id'])->getQty());
		self::assertSame(3500, $this->balanceMapper->findPair($itemId, $locId)?->getQty());

		// The service-side storage ceiling must scale too: the maximum display
		// quantity is 1,000,000 units = 1,000,000,000 milli-storage units.
		$large = $this->reservationController([
			'itemId' => $itemId,
			'locationId' => $locId,
			'qty' => '1000000',
			'fromTs' => $from,
			'toTs' => $to,
			'personId' => $personId,
		])->create()->getData();
		self::assertSame('1000000', $large['reservation']['qty']);
		self::assertSame(1_000_000_000, $this->reservationMapper->findById((int)$large['reservation']['id'])->getQty());
	}

	public function testScale0WebCustodyStaysIntegerOnlyAndEmitsIntegerTypes(): void
	{
		$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, '0');
		$suffix = bin2hex(random_bytes(4));
		[$loc, $item, $person] = $this->fixture($suffix, 5);
		$itemId = (int)$item['id'];
		$locId = (int)$loc['id'];
		$personId = (int)$person->getId();

		$checkout = $this->loanController([
			'itemId' => $itemId,
			'locationId' => $locId,
			'personId' => $personId,
			'qty' => '2',
		])->create()->getData();
		self::assertSame(2, $checkout['loan']['qty']);
		self::assertSame(2, $checkout['loan']['outstanding']);
		self::assertSame(-2, $checkout['movement']['qtyDelta']);
		self::assertSame(3, $checkout['movement']['qtyAfter']);
		$loanId = (int)$checkout['loan']['id'];

		// Integer mode rejects fractional input before any mutation.
		try {
			$this->loanController(['qty' => '1.5'])->checkin($loanId);
			self::fail('fractional qty must be rejected while qty_scale=0');
		} catch (ValidationException $e) {
			self::assertSame('invalid_qty', $e->getErrorCode());
		}
		self::assertSame(0, $this->loanMapper->findById($loanId)->getQtyReturned());
		self::assertSame(3, $this->balanceMapper->findPair($itemId, $locId)?->getQty());

		$checkin = $this->loanController(['qty' => 2, 'conditionIn' => 'ok'])->checkin($loanId)->getData();
		self::assertSame(2, $checkin['loan']['qtyReturned']);
		self::assertSame(0, $checkin['loan']['outstanding']);
		self::assertSame(5, $checkin['movement']['qtyAfter']);

		$from = time() - 300;
		$to = time() + 3600;
		$res = $this->reservationController([
			'itemId' => $itemId,
			'locationId' => $locId,
			'qty' => '2',
			'fromTs' => $from,
			'toTs' => $to,
			'personId' => $personId,
		])->create()->getData();
		self::assertSame(2, $res['reservation']['qty']);
		$availability = $this->reservationController(['locationId' => $locId])->availability($itemId)->getData();
		self::assertSame(5, $availability['balance']);
		self::assertSame(2, $availability['reserved']);
		self::assertSame(3, $availability['available']);

		try {
			$this->reservationController([
				'itemId' => $itemId,
				'locationId' => $locId,
				'qty' => '0.5',
				'fromTs' => $from,
				'toTs' => $to,
			])->create();
			self::fail('fractional reservation must be rejected while qty_scale=0');
		} catch (ValidationException $e) {
			self::assertSame('invalid_qty', $e->getErrorCode());
		}
	}
}
