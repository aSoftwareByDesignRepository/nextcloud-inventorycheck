<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Integration;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Controller\ConfigController;
use OCA\InventoryCheck\Exception\PermissionDeniedException;
use OCA\InventoryCheck\Service\MovementMath;
use OCA\InventoryCheck\Service\MovementService;
use OCA\InventoryCheck\Service\QtyScale;
use OCA\InventoryCheck\Service\QtyScaleService;
use OCA\InventoryCheck\Service\QtyScaleWriteGuard;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use Test\TestCase;

/**
 * Executed oracle for the one-way fractional enable migration. The service
 * rescales whole tables by design, so this test snapshots pre-existing
 * quantity cells and restores them in tearDown after proving the fixture.
 *
 * @group DB
 */
final class QtyScaleMigrationIntegrationTest extends TestCase
{
	private IConfig $config;
	private IDBConnection $db;
	private QtyScaleService $service;
	private string $prevQtyScale = '';
	/** @var array<string, list<array<string, mixed>>> */
	private array $snapshot = [];
	/** @var array<string, list<int>> */
	private array $fixtureIds = [];
	private bool $migrated = false;

	protected function setUp(): void
	{
		parent::setUp();
		$this->config = Server::get(IConfig::class);
		$this->db = Server::get(IDBConnection::class);
		$this->service = Server::get(QtyScaleService::class);
		$this->prevQtyScale = $this->config->getAppValue(Application::APP_ID, QtyScale::KEY, '');
		foreach (QtyScaleService::QUANTITY_TABLE_COLUMNS as $table => $columns) {
			self::assertTrue($this->db->tableExists($table), $table . ' must exist in the migrated schema');
			$this->snapshot[$table] = $this->readQuantityRows($table, $columns);
		}
		$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, '0');
	}

	protected function tearDown(): void
	{
		$this->cleanupFixtures();
		if ($this->migrated) {
			$this->restoreSnapshot();
		}
		if ($this->prevQtyScale === '') {
			$this->config->deleteAppValue(Application::APP_ID, QtyScale::KEY);
		} else {
			$this->config->setAppValue(Application::APP_ID, QtyScale::KEY, $this->prevQtyScale);
		}
		parent::tearDown();
	}

	/** @param list<string> $columns @return list<array<string, mixed>> */
	private function readQuantityRows(string $table, array $columns): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', ...$columns)->from($table);
		return $qb->executeQuery()->fetchAll();
	}

	private function restoreSnapshot(): void
	{
		foreach (QtyScaleService::QUANTITY_TABLE_COLUMNS as $table => $columns) {
			foreach ($this->snapshot[$table] ?? [] as $row) {
				$qb = $this->db->getQueryBuilder();
				$qb->update($table);
				foreach ($columns as $column) {
					$value = $row[$column] === null ? null : (int)$row[$column];
					$qb->set($column, $qb->createNamedParameter($value));
				}
				$qb->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], \PDO::PARAM_INT)));
				$qb->executeStatement();
			}
		}
	}

	private function insert(string $table, array $values): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert($table);
		foreach ($values as $column => $value) {
			$qb->setValue($column, $qb->createNamedParameter($value));
		}
		$qb->executeStatement();
		$id = (int)$this->db->lastInsertId($table);
		$this->fixtureIds[$table][] = $id;
		return $id;
	}

	private function cleanupFixtures(): void
	{
		foreach ([
			'iv_cc_line', 'iv_cc_camp', 'iv_order_sheet_lines', 'iv_order_sheets',
			'iv_item_suppliers', 'iv_suppliers', 'iv_kit_lines', 'iv_kits',
			'iv_loans', 'iv_loan_requests', 'iv_reservations', 'iv_movements',
			'iv_balances', 'iv_persons', 'iv_items', 'iv_locations',
		] as $table) {
			foreach ($this->fixtureIds[$table] ?? [] as $id) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
				$qb->executeStatement();
			}
		}
		$this->fixtureIds = [];
	}

	private function scalar(string $table, int $id, string $column): ?int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($column)->from($table)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
		$row = $qb->executeQuery()->fetch();
		self::assertIsArray($row, $table . '#' . $id . ' must persist');
		return $row[$column] === null ? null : (int)$row[$column];
	}

	public function testFractionalEnableEndpointRequiresAppAdminWithoutMutation(): void
	{
		$users = Server::get(IUserManager::class);
		$session = Server::get(IUserSession::class);
		$uid = 'iv-qsm-deny-' . bin2hex(random_bytes(4));
		$user = $users->createUser($uid, bin2hex(random_bytes(8)));
		self::assertNotFalse($user);
		$previousUser = $session->getUser();
		try {
			$session->setUser($user);
			try {
				Server::get(ConfigController::class)->saveFractional();
				self::fail('non-app-admin must not enable fractional quantities');
			} catch (PermissionDeniedException $e) {
				self::assertSame('permission_denied', $e->getMessage());
			}
			self::assertSame('0', $this->config->getAppValue(Application::APP_ID, QtyScale::KEY, ''));
		} finally {
			$session->setUser($previousUser);
			$user->delete();
		}
	}

	public function testEnableFractionalRescalesEveryQuantityColumnExactlyOnce(): void
	{
		$suffix = bin2hex(random_bytes(5));
		$now = time();
		$loc = $this->insert('iv_locations', [
			'code' => 'QSM-L-' . $suffix, 'name' => 'Qty migration', 'kind' => 'site',
			'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 'admin',
		]);
		$item = $this->insert('iv_items', [
			'sku' => 'QSM-I-' . $suffix, 'scan_code' => 'QSM-S-' . $suffix, 'name' => 'Qty migration item',
			'uom' => 'pcs', 'reorder_level' => 1, 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
			'created_by' => 'admin', 'target_stock' => 8, 'order_pack_qty' => 2, 'on_order_qty' => 3,
		]);
		$balance = $this->insert('iv_balances', ['item_id' => $item, 'location_id' => $loc, 'qty' => 9, 'updated_at' => $now]);
		$movement = $this->insert('iv_movements', [
			'item_id' => $item, 'location_id' => $loc, 'kind' => 'receive', 'qty_delta' => -2, 'qty_after' => 7,
			'created_at' => $now, 'created_by' => 'admin',
		]);
		$camp = $this->insert('iv_cc_camp', [
			'location_id' => $loc, 'status' => 'open', 'name' => 'QSM camp ' . $suffix,
			'created_at' => $now, 'updated_at' => $now, 'created_by' => 'admin',
		]);
		$ccLine = $this->insert('iv_cc_line', [
			'campaign_id' => $camp, 'item_id' => $item, 'system_qty' => 6, 'qty_counted' => null, 'updated_at' => $now,
		]);
		$supplier = $this->insert('iv_suppliers', ['name' => 'QSM supplier ' . $suffix, 'active' => 1]);
		$itemSupplier = $this->insert('iv_item_suppliers', [
			'item_id' => $item, 'supplier_id' => $supplier, 'pack_qty' => 6, 'preferred' => 1,
		]);
		$sheet = $this->insert('iv_order_sheets', [
			'supplier_name' => 'QSM supplier', 'status' => 'draft', 'created_by' => 'admin', 'created_at' => $now,
		]);
		$sheetLine = $this->insert('iv_order_sheet_lines', [
			'sheet_id' => $sheet, 'item_id' => $item, 'qty' => 7, 'received_qty' => 2,
		]);
		$kit = $this->insert('iv_kits', ['name' => 'QSM kit ' . $suffix, 'active' => 1]);
		$kitLine = $this->insert('iv_kit_lines', ['kit_id' => $kit, 'item_id' => $item, 'qty' => 3]);
		$person = $this->insert('iv_persons', [
			'display_name' => 'QSM person ' . $suffix, 'active' => 1, 'anonymized' => 0,
			'created_at' => $now, 'updated_at' => $now,
		]);
		$loan = $this->insert('iv_loans', [
			'item_id' => $item, 'person_id' => $person, 'location_id' => $loc, 'qty' => 4, 'qty_returned' => 1,
			'status' => 'open', 'checked_out_at' => $now, 'checked_out_by' => 'admin',
		]);
		$loanRequest = $this->insert('iv_loan_requests', [
			'item_id' => $item, 'location_id' => $loc, 'person_id' => $person, 'qty' => 2,
			'status' => 'pending', 'created_at' => $now,
		]);
		$reservation = $this->insert('iv_reservations', [
			'item_id' => $item, 'location_id' => $loc, 'person_id' => $person, 'qty' => 5,
			'from_ts' => $now, 'to_ts' => $now + 3600, 'status' => 'reserved', 'created_by' => 'admin', 'created_at' => $now,
		]);
		$highLoc = $this->insert('iv_locations', [
			'code' => 'QSM-H-' . $suffix, 'name' => 'Qty high migration', 'kind' => 'site',
			'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 'admin',
		]);
		$negativeLoc = $this->insert('iv_locations', [
			'code' => 'QSM-N-' . $suffix, 'name' => 'Qty negative migration', 'kind' => 'site',
			'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 'admin',
		]);
		// Three valid scale=0 receives of 1,000,000 can aggregate here; the
		// widened representation must migrate this boundary exactly, not clamp it.
		$highBalance = $this->insert('iv_balances', ['item_id' => $item, 'location_id' => $highLoc, 'qty' => 3_000_000, 'updated_at' => $now]);
		$negativeBalance = $this->insert('iv_balances', ['item_id' => $item, 'location_id' => $negativeLoc, 'qty' => -3_000_000, 'updated_at' => $now]);
		$highMovement = $this->insert('iv_movements', [
			'item_id' => $item, 'location_id' => $highLoc, 'kind' => 'receive', 'qty_delta' => 1_000_000, 'qty_after' => 3_000_000,
			'created_at' => $now, 'created_by' => 'admin',
		]);
		$negativeMovement = $this->insert('iv_movements', [
			'item_id' => $item, 'location_id' => $negativeLoc, 'kind' => 'issue', 'qty_delta' => -1_000_000, 'qty_after' => -3_000_000,
			'created_at' => $now, 'created_by' => 'admin',
		]);
		$highCcItem = $this->insert('iv_items', [
			'sku' => 'QSM-HI-' . $suffix, 'scan_code' => 'QSM-HS-' . $suffix, 'name' => 'Qty high migration item',
			'uom' => 'pcs', 'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 'admin',
		]);
		$highCcLine = $this->insert('iv_cc_line', [
			'campaign_id' => $camp, 'item_id' => $highCcItem, 'system_qty' => 3_000_000, 'qty_counted' => null, 'updated_at' => $now,
		]);

		$first = $this->service->enableFractional();
		$this->migrated = true;
		self::assertSame(['qtyScale' => 3, 'changed' => true], $first);

		$expected = [
			['iv_balances', $balance, ['qty' => 9000]],
			['iv_balances', $highBalance, ['qty' => 3_000_000_000]],
			['iv_balances', $negativeBalance, ['qty' => -3_000_000_000]],
			['iv_movements', $movement, ['qty_delta' => -2000, 'qty_after' => 7000]],
			['iv_movements', $highMovement, ['qty_delta' => 1_000_000_000, 'qty_after' => 3_000_000_000]],
			['iv_movements', $negativeMovement, ['qty_delta' => -1_000_000_000, 'qty_after' => -3_000_000_000]],
			['iv_items', $item, ['reorder_level' => 1000, 'target_stock' => 8000, 'order_pack_qty' => 2000, 'on_order_qty' => 3000]],
			['iv_cc_line', $ccLine, ['system_qty' => 6000, 'qty_counted' => null]],
			['iv_cc_line', $highCcLine, ['system_qty' => 3_000_000_000, 'qty_counted' => null]],
			['iv_item_suppliers', $itemSupplier, ['pack_qty' => 6000]],
			['iv_order_sheet_lines', $sheetLine, ['qty' => 7000, 'received_qty' => 2000]],
			['iv_kit_lines', $kitLine, ['qty' => 3000]],
			['iv_loans', $loan, ['qty' => 4000, 'qty_returned' => 1000]],
			['iv_loan_requests', $loanRequest, ['qty' => 2000]],
			['iv_reservations', $reservation, ['qty' => 5000]],
		];
		foreach ($expected as [$table, $id, $columns]) {
			foreach ($columns as $column => $value) {
				self::assertSame($value, $this->scalar($table, $id, $column), $table . '.' . $column . ' exact ×1000 persisted value');
			}
		}

		self::assertSame('9', QtyScale::toDisplay($this->config, 9000));
		self::assertSame('2', QtyScale::formatItem(['orderPackQty' => 2000], $this->config)['orderPackQty']);
		self::assertSame('4', QtyScale::formatLoan(['qty' => 4000], $this->config)['qty']);
		self::assertSame('2', QtyScale::formatLoanRequest(['qty' => 2000], $this->config)['qty']);
		self::assertSame('5', QtyScale::formatReservation(['qty' => 5000], $this->config)['qty']);
		self::assertSame('6', QtyScale::formatCycleLine(['systemQty' => 6000], $this->config)['systemQty']);
		self::assertSame('3000000', QtyScale::toDisplay($this->config, 3_000_000_000));
		self::assertSame('-3000000', QtyScale::toDisplay($this->config, -3_000_000_000));
		self::assertTrue(MovementMath::isValidBalance(3_000_000_000, QtyScale::FACTOR));
		self::assertTrue(MovementMath::isValidBalance(-3_000_000_000, QtyScale::FACTOR));
		self::assertTrue(MovementMath::isValidBalance(2_000_000_000_000, QtyScale::FACTOR));
		self::assertFalse(MovementMath::isValidBalance(2_000_000_000_001, QtyScale::FACTOR));

		$second = $this->service->enableFractional();
		self::assertSame(['qtyScale' => 3, 'changed' => false], $second);
		foreach ($expected as [$table, $id, $columns]) {
			foreach ($columns as $column => $value) {
				self::assertSame($value, $this->scalar($table, $id, $column), $table . '.' . $column . ' unchanged after repeat enable');
			}
		}

		// End-to-end invariant wiring: after migration the high balance is
		// inside the enlarged milli-storage envelope, so an ordinary small
		// issue must post instead of tripping the legacy ±2e9 int32-era guard.
		$posted = Server::get(MovementService::class)->issue('admin', $item, $highLoc, 1000, 'post-scale boundary');
		$this->fixtureIds['iv_movements'][] = (int)$posted['movements'][0]['id'];
		self::assertSame(-1000, (int)$posted['movements'][0]['qtyDelta']);
		self::assertSame(2_999_999_000, (int)$posted['movements'][0]['qtyAfter']);
		self::assertSame(2_999_999_000, $this->scalar('iv_balances', $highBalance, 'qty'));
	}

	public function testScaleZeroConversionInsideWriteGateIsRescaledByConcurrentEnable(): void
	{
		$suffix = bin2hex(random_bytes(5));
		$now = time();
		$loc = $this->insert('iv_locations', [
			'code' => 'QSR-L-' . $suffix, 'name' => 'Qty race', 'kind' => 'site',
			'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 'admin',
		]);
		$item = $this->insert('iv_items', [
			'sku' => 'QSR-I-' . $suffix, 'scan_code' => 'QSR-S-' . $suffix, 'name' => 'Qty race item',
			'uom' => 'pcs', 'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 'admin',
		]);
		$balance = $this->insert('iv_balances', ['item_id' => $item, 'location_id' => $loc, 'qty' => 10, 'updated_at' => $now]);
		$seedMovement = $this->insert('iv_movements', [
			'item_id' => $item, 'location_id' => $loc, 'kind' => 'receive', 'qty_delta' => 10, 'qty_after' => 10,
			'created_at' => $now, 'created_by' => 'admin',
		]);
		$person = $this->insert('iv_persons', [
			'display_name' => 'QSR person ' . $suffix, 'active' => 1, 'anonymized' => 0,
			'created_at' => $now, 'updated_at' => $now,
		]);

		$root = dirname(__DIR__, 4);
		if (!is_file($root . '/lib/base.php')) {
			$root = '/var/www/html';
		}
		self::assertFileExists($root . '/lib/base.php');
		$dir = sys_get_temp_dir() . '/iv-qtyscale-race-' . bin2hex(random_bytes(4));
		mkdir($dir, 0700);
		$readyFile = $dir . '/writer-ready';
		$writerResult = $dir . '/writer.json';
		$migrationResult = $dir . '/migration.json';
		$migrationReady = $dir . '/migration-ready';
		$migrationGo = $dir . '/migration-go';
		$writerScript = $dir . '/writer.php';
		$migrationScript = $dir . '/migration.php';

		$writerPhp = <<<PHP
<?php
require '$root/lib/base.php';
try {
	\$app = new \\OCA\\InventoryCheck\\AppInfo\\Application();
	\$c = \$app->getContainer();
	\$guard = \$c->get(\\OCA\\InventoryCheck\\Service\\QtyScaleWriteGuard::class);
	\$config = \$c->get(\\OCP\\IConfig::class);
	\$movements = \$c->get(\\OCA\\InventoryCheck\\Service\\MovementService::class);
	\$guard->enter();
	try {
		// This is the exact ordering the HTTP middleware and facade enforce:
		// display→storage conversion happens only after the shared write gate
		// is held. Record the converted value before the migration can start.
		\$movementQty = \\OCA\\InventoryCheck\\Service\\QtyScale::toStorage(\$config, 2);
		\$itemReorderQty = \\OCA\\InventoryCheck\\Service\\QtyScale::toStorage(\$config, 3);
		\$itemTargetQty = \\OCA\\InventoryCheck\\Service\\QtyScale::toStorage(\$config, 4);
		\$custodyQty = \\OCA\\InventoryCheck\\Service\\QtyScale::toStorage(\$config, 1);
		file_put_contents('$readyFile', (string)\$movementQty);
		usleep(300000);
		\$posted = \$movements->issue('admin', $item, $loc, \$movementQty, 'qtyscale-race-$suffix');
		\$createdItem = \$c->get(\\OCA\\InventoryCheck\\Service\\ItemService::class)->create('admin', [
			'sku' => 'QSR-NEW-$suffix',
			'name' => 'Qty race created item',
			'reorderLevel' => \$itemReorderQty,
			'targetStock' => \$itemTargetQty,
		]);
		\$loanResult = \$c->get(\\OCA\\InventoryCheck\\Service\\LoanService::class)->checkout(
			'admin', $item, $loc, $person, \$custodyQty, null, null, null, 'qtyscale race custody',
		);
		file_put_contents('$writerResult', json_encode([
			'status' => 'ok',
			'convertedQty' => \$movementQty,
			'convertedItemQty' => \$itemReorderQty,
			'convertedCustodyQty' => \$custodyQty,
			'movementId' => (int)\$posted['movements'][0]['id'],
			'custodyMovementId' => (int)\$loanResult['movement']->getId(),
			'loanId' => (int)\$loanResult['loan']->getId(),
			'createdItemId' => (int)\$createdItem['id'],
		]));
	} finally {
		\$guard->exit();
	}
	exit(0);
} catch (\\OCA\\InventoryCheck\\Exception\\ConflictException \$e) {
	file_put_contents('$writerResult', json_encode(['status' => 'conflict', 'code' => \$e->getErrorCode()]));
	exit(1);
} catch (\\Throwable \$e) {
	file_put_contents('$writerResult', json_encode(['status' => 'error', 'error' => get_class(\$e) . ':' . \$e->getMessage()]));
	exit(2);
}
PHP;
		$migrationPhp = <<<PHP
<?php
require '$root/lib/base.php';
try {
	\$app = new \\OCA\\InventoryCheck\\AppInfo\\Application();
	file_put_contents('$migrationReady', '1');
	\$deadline = microtime(true) + 5.0;
	while (!is_file('$migrationGo') && microtime(true) < \$deadline) {
		usleep(5000);
	}
	if (!is_file('$migrationGo')) {
		file_put_contents('$migrationResult', json_encode(['status' => 'error', 'error' => 'migration-go timeout']));
		exit(3);
	}
	\$result = \$app->getContainer()->get(\\OCA\\InventoryCheck\\Service\\QtyScaleService::class)->enableFractional();
	\$result['status'] = 'ok';
	file_put_contents('$migrationResult', json_encode(\$result));
	exit(0);
} catch (\\Throwable \$e) {
	file_put_contents('$migrationResult', json_encode(['status' => 'error', 'error' => get_class(\$e) . ':' . \$e->getMessage()]));
	exit(2);
}
PHP;
		file_put_contents($writerScript, $writerPhp);
		file_put_contents($migrationScript, $migrationPhp);

		$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
		// Boot the migration process first and let it reach its barrier. Only
		// then boot the writer. After the writer records its scale=0 conversion,
		// release the already-booted migration while the writer is still inside
		// its conversion+write critical section — no process startup can hide
		// the overlap this test is meant to prove.
		$migration = proc_open('php ' . escapeshellarg($migrationScript), $descriptors, $migrationPipes);
		self::assertIsResource($migration);
		foreach ($migrationPipes as $pipe) {
			fclose($pipe);
		}
		$migrationDeadline = microtime(true) + 5.0;
		while (!is_file($migrationReady) && microtime(true) < $migrationDeadline) {
			usleep(10_000);
		}
		self::assertFileExists($migrationReady, 'migration worker must be booted before the overlapping write starts');

		$writer = proc_open('php ' . escapeshellarg($writerScript), $descriptors, $writerPipes);
		self::assertIsResource($writer);
		foreach ($writerPipes as $pipe) {
			fclose($pipe);
		}
		$deadline = microtime(true) + 5.0;
		while (!is_file($readyFile) && microtime(true) < $deadline) {
			usleep(10_000);
		}
		self::assertFileExists($readyFile, 'writer must convert inside the shared write gate before migration starts');
		self::assertSame('2', trim((string)file_get_contents($readyFile)), 'fixture conversion must happen while qty_scale is still zero');
		file_put_contents($migrationGo, '1');
		proc_close($writer);
		proc_close($migration);

		$writerOutcome = json_decode((string)file_get_contents($writerResult), true);
		$migrationOutcome = json_decode((string)file_get_contents($migrationResult), true);
		foreach ([$writerScript, $migrationScript, $readyFile, $migrationReady, $migrationGo, $writerResult, $migrationResult] as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}
		@rmdir($dir);

		self::assertSame('ok', $writerOutcome['status'] ?? 'missing', json_encode($writerOutcome));
		self::assertSame(2, $writerOutcome['convertedQty'] ?? null, 'writer converted movement before enable under scale=0');
		self::assertSame(3, $writerOutcome['convertedItemQty'] ?? null, 'writer converted item quantities before enable under scale=0');
		self::assertSame(1, $writerOutcome['convertedCustodyQty'] ?? null, 'writer converted custody before enable under scale=0');
		self::assertSame('ok', $migrationOutcome['status'] ?? 'missing', json_encode($migrationOutcome));
		self::assertSame(3, $migrationOutcome['qtyScale'] ?? null);
		self::assertTrue($migrationOutcome['changed'] ?? false);

		$writerMovementId = (int)$writerOutcome['movementId'];
		$custodyMovementId = (int)$writerOutcome['custodyMovementId'];
		$loanId = (int)$writerOutcome['loanId'];
		$createdItemId = (int)$writerOutcome['createdItemId'];
		$this->fixtureIds['iv_movements'][] = $writerMovementId;
		$this->fixtureIds['iv_movements'][] = $custodyMovementId;
		$this->fixtureIds['iv_loans'][] = $loanId;
		$this->fixtureIds['iv_items'][] = $createdItemId;
		$this->migrated = true;
		self::assertSame(-2000, $this->scalar('iv_movements', $writerMovementId, 'qty_delta'), 'scale-0 movement committed before enable must be included in the ×1000 migration');
		self::assertSame(8000, $this->scalar('iv_movements', $writerMovementId, 'qty_after'));
		self::assertSame(-1000, $this->scalar('iv_movements', $custodyMovementId, 'qty_delta'), 'scale-0 custody movement committed before enable must be included in the ×1000 migration');
		self::assertSame(1000, $this->scalar('iv_loans', $loanId, 'qty'), 'scale-0 custody row committed before enable must be included in the ×1000 migration');
		self::assertSame(3000, $this->scalar('iv_items', $createdItemId, 'reorder_level'), 'scale-0 item quantity committed before enable must be included in the ×1000 migration');
		self::assertSame(4000, $this->scalar('iv_items', $createdItemId, 'target_stock'));
		self::assertSame(10000, $this->scalar('iv_movements', $seedMovement, 'qty_delta'));
		self::assertSame(7000, $this->scalar('iv_balances', $balance, 'qty'));
	}


	public function testWriterArrivingDuringEnableIsExcludedThenWritesMilliStorage(): void
	{
		$suffix = bin2hex(random_bytes(5));
		$now = time();
		$loc = $this->insert('iv_locations', [
			'code' => 'QSW-L-' . $suffix, 'name' => 'Qty wait race', 'kind' => 'site',
			'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 'admin',
		]);
		$item = $this->insert('iv_items', [
			'sku' => 'QSW-I-' . $suffix, 'scan_code' => 'QSW-S-' . $suffix, 'name' => 'Qty wait race item',
			'uom' => 'pcs', 'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 'admin',
		]);
		$this->insert('iv_balances', ['item_id' => $item, 'location_id' => $loc, 'qty' => 10, 'updated_at' => $now]);
		$this->insert('iv_movements', [
			'item_id' => $item, 'location_id' => $loc, 'kind' => 'receive', 'qty_delta' => 10, 'qty_after' => 10,
			'created_at' => $now, 'created_by' => 'admin',
		]);

		$root = dirname(__DIR__, 4);
		if (!is_file($root . '/lib/base.php')) {
			$root = '/var/www/html';
		}
		$dir = sys_get_temp_dir() . '/iv-qtyscale-wait-' . bin2hex(random_bytes(4));
		mkdir($dir, 0700);
		$blockerReady = $dir . '/blocker-ready';
		$blockerRelease = $dir . '/blocker-release';
		$writerResult = $dir . '/writer.json';
		$migrationResult = $dir . '/migration.json';
		$blockerScript = $dir . '/blocker.php';
		$writerScript = $dir . '/writer.php';
		$migrationScript = $dir . '/migration.php';

		$blockerPhp = <<<PHP
<?php
require '$root/lib/base.php';
\$locking = \\OC::\$server->get(\\OCP\\Lock\\ILockingProvider::class);
\$locking->acquireLock(\\OCA\\InventoryCheck\\Service\\UpgradeBackupService::LOCK_KEY, \\OCP\\Lock\\ILockingProvider::LOCK_SHARED, 'qty race backup blocker');
file_put_contents('$blockerReady', '1');
\$deadline = microtime(true) + 5.0;
while (!is_file('$blockerRelease') && microtime(true) < \$deadline) {
	usleep(5000);
}
exit(0);
PHP;
		$migrationPhp = <<<PHP
<?php
require '$root/lib/base.php';
try {
	\$app = new \\OCA\\InventoryCheck\\AppInfo\\Application();
	\$result = \$app->getContainer()->get(\\OCA\\InventoryCheck\\Service\\QtyScaleService::class)->enableFractional();
	\$result['status'] = 'ok';
	file_put_contents('$migrationResult', json_encode(\$result));
	exit(0);
} catch (\\Throwable \$e) {
	file_put_contents('$migrationResult', json_encode(['status' => 'error', 'error' => get_class(\$e) . ':' . \$e->getMessage()]));
	exit(2);
}
PHP;
		$writerPhp = <<<PHP
<?php
require '$root/lib/base.php';
try {
	\$app = new \\OCA\\InventoryCheck\\AppInfo\\Application();
	\$c = \$app->getContainer();
	\$guard = \$c->get(\\OCA\\InventoryCheck\\Service\\QtyScaleWriteGuard::class);
	\$config = \$c->get(\\OCP\\IConfig::class);
	\$guard->enter();
	try {
		// Conversion is deliberately inside the gate. If this writer is excluded
		// until after enable commits, scale=3 conversion must produce milli-storage.
		\$qty = \\OCA\\InventoryCheck\\Service\\QtyScale::toStorage(\$config, 2);
		\$posted = \$c->get(\\OCA\\InventoryCheck\\Service\\MovementService::class)->issue('admin', $item, $loc, \$qty, 'qtyscale-wait-$suffix');
		file_put_contents('$writerResult', json_encode([
			'status' => 'ok',
			'convertedQty' => \$qty,
			'qtyScaleAtWrite' => (int)\$config->getAppValue('inventorycheck', 'qty_scale', '0'),
			'movementId' => (int)\$posted['movements'][0]['id'],
		]));
	} finally {
		\$guard->exit();
	}
	exit(0);
} catch (\\OCA\\InventoryCheck\\Exception\\ConflictException \$e) {
	file_put_contents('$writerResult', json_encode(['status' => 'conflict', 'code' => \$e->getErrorCode()]));
	exit(1);
} catch (\\Throwable \$e) {
	file_put_contents('$writerResult', json_encode(['status' => 'error', 'error' => get_class(\$e) . ':' . \$e->getMessage()]));
	exit(2);
}
PHP;
		file_put_contents($blockerScript, $blockerPhp);
		file_put_contents($migrationScript, $migrationPhp);
		file_put_contents($writerScript, $writerPhp);
		$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
		$spawn = static function (string $script) use ($descriptors): mixed {
			$process = proc_open('php ' . escapeshellarg($script), $descriptors, $pipes);
			foreach ($pipes as $pipe) {
				fclose($pipe);
			}
			return $process;
		};

		$blocker = $spawn($blockerScript);
		self::assertIsResource($blocker);
		$deadline = microtime(true) + 5.0;
		while (!is_file($blockerReady) && microtime(true) < $deadline) {
			usleep(10_000);
		}
		self::assertFileExists($blockerReady, 'backup-lock blocker must start before migration');

		$migration = $spawn($migrationScript);
		self::assertIsResource($migration);
		$lockSeen = false;
		$deadline = microtime(true) + 5.0;
		while (microtime(true) < $deadline) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('lock')->from('file_locks')->where($qb->expr()->eq('key', $qb->createNamedParameter(\OCA\InventoryCheck\Service\QtyScaleWriteGuard::LOCK_KEY)));
			$row = $qb->executeQuery()->fetch();
			if (is_array($row) && (int)$row['lock'] === -1) {
				$lockSeen = true;
				break;
			}
			usleep(2_000);
		}
		self::assertTrue($lockSeen, 'migration must hold the exclusive quantity gate before the late writer starts');

		$writer = $spawn($writerScript);
		self::assertIsResource($writer);
		usleep(300_000);
		self::assertFileDoesNotExist($writerResult, 'late writer must still be excluded while migration holds the gate');
		file_put_contents($blockerRelease, '1');
		proc_close($blocker);
		proc_close($migration);
		proc_close($writer);

		$writerOutcome = json_decode((string)file_get_contents($writerResult), true);
		$migrationOutcome = json_decode((string)file_get_contents($migrationResult), true);
		foreach ([$blockerScript, $migrationScript, $writerScript, $blockerReady, $blockerRelease, $writerResult, $migrationResult] as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}
		@rmdir($dir);

		self::assertSame('ok', $migrationOutcome['status'] ?? 'missing', json_encode($migrationOutcome));
		self::assertSame('ok', $writerOutcome['status'] ?? 'missing', json_encode($writerOutcome));
		self::assertSame(2000, $writerOutcome['convertedQty'] ?? null, 'late writer must convert after the committed scale flip');
		self::assertSame(3, $writerOutcome['qtyScaleAtWrite'] ?? null);
		$movementId = (int)$writerOutcome['movementId'];
		$this->fixtureIds['iv_movements'][] = $movementId;
		$this->migrated = true;
		self::assertSame(-2000, $this->scalar('iv_movements', $movementId, 'qty_delta'), 'post-migration writer stores milli units exactly once');
		self::assertSame(8000, $this->scalar('iv_movements', $movementId, 'qty_after'));
	}



}
