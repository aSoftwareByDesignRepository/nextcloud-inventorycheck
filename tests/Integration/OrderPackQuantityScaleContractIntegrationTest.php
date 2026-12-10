<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Integration;

use OC\Security\CSP\ContentSecurityPolicyNonceManager;
use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Controller\ItemController;
use OCA\InventoryCheck\Controller\OrderSheetController;
use OCA\InventoryCheck\Db\ItemMapper;
use OCA\InventoryCheck\Db\MovementMapper;
use OCA\InventoryCheck\Db\OrderSheetLineMapper;
use OCA\InventoryCheck\Db\OrderSheetMapper;
use OCA\InventoryCheck\Db\Supplier;
use OCA\InventoryCheck\Db\SupplierMapper;
use OCA\InventoryCheck\Exception\ValidationException;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\Clock;
use OCA\InventoryCheck\Service\ItemService;
use OCA\InventoryCheck\Service\OrderSheetService;
use OCA\InventoryCheck\Service\QtyScale;
use OCA\InventoryCheck\Service\RestockConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Durable display↔storage contract for order-pack quantities and the
 * supplier-facing order-sheet text surface.
 *
 * @group DB
 */
final class OrderPackQuantityScaleContractIntegrationTest extends TestCase
{
	private const ADMIN = 'admin';

	private IConfig $config;
	private IDBConnection $db;
	private ItemService $items;
	private OrderSheetService $sheets;
	private AccessControlService $access;
	private SupplierMapper $suppliers;
	private string $prevQtyScale = '';
	/** @var array<string, string> */
	private array $prevRestock = [];
	/** @var list<int> */
	private array $itemIds = [];
	/** @var list<int> */
	private array $supplierIds = [];
	/** @var list<int> */
	private array $sheetIds = [];

	protected function setUp(): void
	{
		parent::setUp();
		$c = (new Application())->getContainer();
		$this->config = Server::get(IConfig::class);
		$this->db = Server::get(IDBConnection::class);
		$this->items = $c->get(ItemService::class);
		$this->sheets = $c->get(OrderSheetService::class);
		$this->access = $c->get(AccessControlService::class);
		$this->suppliers = $c->get(SupplierMapper::class);
		$this->prevQtyScale = $this->config->getAppValue(Application::APP_ID, QtyScale::KEY, '');
		foreach ([RestockConfig::KEY_BUDGETS, RestockConfig::KEY_CATEGORY_LIST, RestockConfig::KEY_APPROVAL_THRESHOLD] as $key) {
			$this->prevRestock[$key] = $this->config->getAppValue(Application::APP_ID, $key, '');
			$this->config->deleteAppValue(Application::APP_ID, $key);
		}
		$user = Server::get(IUserManager::class)->get(self::ADMIN);
		self::assertNotNull($user);
		Server::get(IUserSession::class)->setUser($user);
	}

	protected function tearDown(): void
	{
		foreach ($this->sheetIds as $sheetId) {
			$this->deleteWhere('iv_order_sheet_lines', 'sheet_id', $sheetId);
			$this->deleteWhere('iv_order_sheets', 'id', $sheetId);
		}
		foreach ($this->itemIds as $itemId) {
			$this->deleteWhere('iv_item_suppliers', 'item_id', $itemId);
			$this->deleteWhere('iv_items', 'id', $itemId);
		}
		foreach ($this->supplierIds as $supplierId) {
			$this->deleteWhere('iv_item_suppliers', 'supplier_id', $supplierId);
			$this->deleteWhere('iv_suppliers', 'id', $supplierId);
		}
		foreach ($this->prevRestock as $key => $value) {
			if ($value === '') {
				$this->config->deleteAppValue(Application::APP_ID, $key);
			} else {
				$this->config->setAppValue(Application::APP_ID, $key, $value);
			}
		}
		if ($this->prevQtyScale === '') {
			$this->config->deleteAppValue(Application::APP_ID, QtyScale::KEY);
		} else {
			$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, $this->prevQtyScale);
		}
		parent::tearDown();
	}

	private function deleteWhere(string $table, string $column, int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($id, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	/** @param array<string,mixed> $params */
	private function request(array $params): IRequest&MockObject
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default);
		return $request;
	}

	/** @param array<string,mixed> $params */
	private function itemController(array $params): ItemController
	{
		return new ItemController(
			$this->request($params),
			$this->items,
			$this->access,
			Server::get(IURLGenerator::class),
			$this->config,
			$this->createMock(ContentSecurityPolicyNonceManager::class),
			Server::get(\\OCA\\InventoryCheck\\Service\\LoanService::class),
		);
	}

	/** @param array<string,mixed> $params */
	private function sheetController(array $params, ?OrderSheetService $service = null): OrderSheetController
	{
		return new OrderSheetController(
			$this->request($params),
			$service ?? $this->sheets,
			$this->access,
			$this->config,
		);
	}

	private function scalar(string $table, int $id, string $column): ?int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($column)->from($table)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
		$row = $qb->executeQuery()->fetch();
		self::assertIsArray($row, $table . '#' . $id . ' must persist');
		return $row[$column] === null ? null : (int)$row[$column];
	}

	/** @return list<array<string,mixed>> */
	private function rowsWhere(string $table, string $column, int $id): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($id, \PDO::PARAM_INT)));
		return $qb->executeQuery()->fetchAll();
	}

	/** @param array<string,mixed> $extra @return array<string,mixed> */
	private function createItem(string $suffix, array $extra = []): array
	{
		$created = $this->itemController(array_merge([
			'sku' => 'OPQ-I-' . $suffix,
			'scanCode' => 'OPQ-S-' . $suffix,
			'name' => 'Order pack qty item',
			'uom' => 'pcs',
		], $extra))->create()->getData();
		$this->itemIds[] = (int)$created['id'];
		return $created;
	}

	private function createSupplier(string $suffix, ?string $email = null): Supplier
	{
		$s = new Supplier();
		$s->setName('OPQ supplier ' . $suffix);
		$s->setEmail($email);
		$s->setActive(true);
		$s = $this->suppliers->insert($s);
		$this->supplierIds[] = (int)$s->getId();
		return $s;
	}

	public function testScale3ItemAndPreferredSupplierPackQuantitiesPersistMilliAndRereadDisplay(): void
	{
		$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, '3');
		$suffix = bin2hex(random_bytes(5));
		$created = $this->createItem($suffix, [
			'reorderLevel' => '1', 'targetStock' => '5', 'orderPackQty' => '2.5', 'orderPackPriceMinor' => 1000,
		]);
		$itemId = (int)$created['id'];
		self::assertSame('2.5', $created['orderPackQty']);
		self::assertSame(2500, $this->scalar('iv_items', $itemId, 'order_pack_qty'));
		self::assertSame(5000, $this->scalar('iv_items', $itemId, 'target_stock'));
		self::assertSame(1000, $this->scalar('iv_items', $itemId, 'reorder_level'));
		self::assertSame('2.5', $this->itemController([])->show($itemId)->getData()['orderPackQty']);

		$updated = $this->itemController(['orderPackQty' => '3.25'])->update($itemId)->getData();
		self::assertSame('3.25', $updated['orderPackQty']);
		self::assertSame(3250, $this->scalar('iv_items', $itemId, 'order_pack_qty'));
		try {
			$this->itemController(['orderPackQty' => '3.2525'])->update($itemId);
			self::fail('over-precision orderPackQty must reject');
		} catch (ValidationException $e) {
			self::assertSame('invalid_qty', $e->getErrorCode());
		}
		self::assertSame(3250, $this->scalar('iv_items', $itemId, 'order_pack_qty'));

		$supplier = $this->createSupplier($suffix);
		$this->itemController([
			'supplierId' => (int)$supplier->getId(), 'packQty' => '2.5', 'priceMinor' => 1200,
		])->setPreferredSupplier($itemId);
		$rows = $this->rowsWhere('iv_item_suppliers', 'item_id', $itemId);
		self::assertCount(1, $rows);
		self::assertSame(2500, (int)$rows[0]['pack_qty']);

		try {
			$this->itemController(['supplierId' => (int)$supplier->getId(), 'packQty' => '2.5555'])->setPreferredSupplier($itemId);
			self::fail('over-precision preferred-supplier packQty must reject');
		} catch (ValidationException $e) {
			self::assertSame('invalid_qty', $e->getErrorCode());
		}
		$rows = $this->rowsWhere('iv_item_suppliers', 'item_id', $itemId);
		self::assertSame(2500, (int)$rows[0]['pack_qty']);
	}

	public function testScale0RejectsFractionalPackInputWithoutMutationAndKeepsIntegerBehavior(): void
	{
		$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, '0');
		$suffix = bin2hex(random_bytes(5));
		$created = $this->createItem($suffix, ['orderPackQty' => '2']);
		$itemId = (int)$created['id'];
		self::assertSame(2, $created['orderPackQty']);
		self::assertSame(2, $this->scalar('iv_items', $itemId, 'order_pack_qty'));

		try {
			$this->itemController(['orderPackQty' => '2.5'])->update($itemId);
			self::fail('fractional orderPackQty must reject while scale=0');
		} catch (ValidationException $e) {
			self::assertSame('invalid_qty', $e->getErrorCode());
		}
		self::assertSame(2, $this->scalar('iv_items', $itemId, 'order_pack_qty'));

		$supplier = $this->createSupplier($suffix);
		try {
			$this->itemController(['supplierId' => (int)$supplier->getId(), 'packQty' => '2.5'])->setPreferredSupplier($itemId);
			self::fail('fractional preferred-supplier packQty must reject while scale=0');
		} catch (ValidationException $e) {
			self::assertSame('invalid_qty', $e->getErrorCode());
		}
		self::assertSame([], $this->rowsWhere('iv_item_suppliers', 'item_id', $itemId));
		$this->itemController(['supplierId' => (int)$supplier->getId(), 'packQty' => '2'])->setPreferredSupplier($itemId);
		$rows = $this->rowsWhere('iv_item_suppliers', 'item_id', $itemId);
		self::assertSame(2, (int)$rows[0]['pack_qty']);
	}

	public function testScale3OrderSheetPrintAndSupplierEmailRenderDisplayQuantity(): void
	{
		$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, '3');
		$suffix = bin2hex(random_bytes(5));
		$item = $this->createItem($suffix, ['orderPackQty' => '2.5', 'orderPackPriceMinor' => 1000]);
		$itemId = (int)$item['id'];
		$supplier = $this->createSupplier($suffix, 'supplier@example.test');

		$created = $this->sheetController([
			'supplierId' => (int)$supplier->getId(),
			'lines' => [['itemId' => $itemId, 'qty' => '2.5']],
		])->create()->getData();
		$sheetId = (int)$created['sheet']['id'];
		$this->sheetIds[] = $sheetId;
		$lines = $this->rowsWhere('iv_order_sheet_lines', 'sheet_id', $sheetId);
		self::assertCount(1, $lines);
		self::assertSame(2500, (int)$lines[0]['qty']);
		self::assertSame(1000, (int)$created['sheet']['totalMinor'], 'one 2.5-unit pack at 1000 minor, not 1250 raw-unit packs');

		$print = $this->sheetController([])->print($sheetId)->getData()['text'];
		self::assertStringContainsString("\t2.5\n", $print);
		self::assertStringNotContainsString("\t2500\n", $print);

		$capturedBody = null;
		$message = $this->createMock(IMessage::class);
		$message->method('setTo')->willReturn($message);
		$message->method('setSubject')->willReturn($message);
		$message->method('setPlainBody')->willReturnCallback(static function (string $body) use (&$capturedBody, $message): IMessage {
			$capturedBody = $body;
			return $message;
		});
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->expects(self::once())->method('send')->with($message)->willReturn([]);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');
		$c = (new Application())->getContainer();
		$mailingSheets = new OrderSheetService(
			$this->db,
			$c->get(OrderSheetMapper::class),
			$c->get(OrderSheetLineMapper::class),
			$c->get(ItemMapper::class),
			$this->suppliers,
			$this->access,
			new RestockConfig($this->config),
			$c->get(Clock::class),
			$this->config,
			$mailer,
			null,
			$logger,
			$c->get(MovementMapper::class),
		);
		$mailingSheets->send(self::ADMIN, $sheetId);
		self::assertIsString($capturedBody);
		self::assertStringContainsString("\t2.5\n", $capturedBody);
		self::assertStringNotContainsString("\t2500\n", $capturedBody);
	}

	public function testScale0OrderSheetPrintKeepsIntegerDisplay(): void
	{
		$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, '0');
		$suffix = bin2hex(random_bytes(5));
		$item = $this->createItem($suffix, ['orderPackQty' => '2']);
		$created = $this->sheetController([
			'supplierName' => 'OPQ scale0',
			'lines' => [['itemId' => (int)$item['id'], 'qty' => '2']],
		])->create()->getData();
		$sheetId = (int)$created['sheet']['id'];
		$this->sheetIds[] = $sheetId;
		$print = $this->sheetController([])->print($sheetId)->getData()['text'];
		self::assertStringContainsString("\t2\n", $print);
	}
}
