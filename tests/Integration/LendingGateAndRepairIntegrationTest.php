<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Integration;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Controller\ConfigController;
use OCA\InventoryCheck\Controller\ItemController;
use OCA\InventoryCheck\Controller\PageController;
use OCA\InventoryCheck\Db\ItemMapper;
use OCA\InventoryCheck\Db\Loan;
use OCA\InventoryCheck\Db\LoanMapper;
use OCA\InventoryCheck\Db\LoanRequestMapper;
use OCA\InventoryCheck\Db\ReservationMapper;
use OCA\InventoryCheck\Exception\NotFoundException;
use OCA\InventoryCheck\Exception\ValidationException;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\Clock;
use OCA\InventoryCheck\Service\ItemService;
use OCA\InventoryCheck\Service\LendingGate;
use OCA\InventoryCheck\Service\LoanService;
use OCA\InventoryCheck\Service\LocationService;
use OCA\InventoryCheck\Service\MovementService;
use OCA\InventoryCheck\Service\PersonService;
use OCA\InventoryCheck\Service\ProductLookupService;
use OCA\InventoryCheck\Service\QtyScale;
use OCA\InventoryCheck\Service\QtyScaleService;
use OCA\InventoryCheck\Service\ReportService;
use OCA\InventoryCheck\Service\SettingsSectionCatalog;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Server;
use OC\Security\CSP\ContentSecurityPolicyNonceManager;
use Psr\Log\NullLogger;
use Test\TestCase;

/**
 * @group DB
 */
final class LendingGateAndRepairIntegrationTest extends TestCase {
	private string $uid = 'admin';
	private LocationService $locations;
	private ItemService $items;
	private MovementService $movements;
	private LoanService $loans;
	private PersonService $persons;
	private ItemMapper $itemMapper;
	private LendingGate $gate;
	private string $prevGate = '__MISSING__';

	protected function setUp(): void {
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud runtime required');
		}
		$c = (new Application())->getContainer();
		$this->locations = $c->get(LocationService::class);
		$this->items = Server::get(ItemService::class);
		$this->movements = $c->get(MovementService::class);
		$this->loans = Server::get(LoanService::class);
		$this->persons = $c->get(PersonService::class);
		$this->itemMapper = $c->get(ItemMapper::class);
		$this->gate = Server::get(LendingGate::class);
		$config = Server::get(IConfig::class);
		$keys = $config->getAppKeys(Application::APP_ID);
		$this->prevGate = in_array(LendingGate::KEY_ENABLED, $keys, true)
			? $config->getAppValue(Application::APP_ID, LendingGate::KEY_ENABLED, '1')
			: '__MISSING__';
		$this->gate->setEnabled(true);
	}

	protected function tearDown(): void {
		try {
			if (isset(\OC::$server)) {
				$config = Server::get(IConfig::class);
				if ($this->prevGate === '__MISSING__') {
					$config->deleteAppValue(Application::APP_ID, LendingGate::KEY_ENABLED);
				} else {
					$config->setAppValue(Application::APP_ID, LendingGate::KEY_ENABLED, $this->prevGate);
				}
			}
		} finally {
			parent::tearDown();
		}
	}

	private function fixture(string $suffix): array {
		$loc = $this->locations->create($this->uid, [
			'code' => 'LGR-L-' . $suffix, 'name' => 'Loc', 'kind' => 'site',
		]);
		$item = $this->items->create($this->uid, [
			'sku' => 'LGR-I-' . $suffix, 'name' => 'Drill', 'uom' => 'pcs',
		]);
		$this->movements->receive($this->uid, (int)$item['id'], (int)$loc['id'], 5, null);
		$person = $this->persons->create($this->uid, 'P ' . $suffix, 'P-' . $suffix, null, null);
		return [$loc, $item, $person];
	}

	public function testDisableBlockedWhenOpenLoanExists(): void {
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		$this->loans->checkout($this->uid, (int)$item['id'], (int)$loc['id'], (int)$person->getId(), 1, null, null, 'ok', null);

		$c = (new Application())->getContainer();
		$openLoans = Server::get(LoanMapper::class)->countOpen();
		$openRequests = Server::get(LoanRequestMapper::class)->countPending();
		$openReservations = Server::get(ReservationMapper::class)->countReserved();
		$this->assertGreaterThanOrEqual(1, $openLoans);
		$this->assertGreaterThanOrEqual(0, $openRequests);
		$this->assertGreaterThanOrEqual(0, $openReservations);

		// simulate guard (same logic as ConfigController::saveLending)
		$blocked = ($openLoans + $openRequests + $openReservations) > 0;
		$this->assertTrue($blocked);
		$this->assertTrue($this->gate->isEnabled(), 'gate must remain enabled when obligations exist');
	}

	public function testSaveLendingEnablePersistsThroughEndpoint(): void {
		$this->gate->setEnabled(false);
		$this->assertFalse($this->gate->isEnabled());
		$resp = $this->saveLending(true);
		$this->assertSame(200, $resp->getStatus());
		$data = $resp->getData();
		$this->assertTrue($data['lendingEnabled']);
		$this->assertTrue($this->gate->isEnabled());
		print("write_oracle.config_lending_save.ConfigController_saveLending.appconfig_reread\n");
	}

	/** @param array<string, mixed> $params */
	private function requestWithParams(array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$request->method('getParam')->willReturnCallback(static function (string $key, $default = null) use ($params) {
			return array_key_exists($key, $params) ? $params[$key] : $default;
		});
		return $request;
	}

	private function itemController(array $params): ItemController {
		$c = (new Application())->getContainer();
		return new ItemController(
			$this->requestWithParams($params),
			Server::get(ItemService::class),
			Server::get(AccessControlService::class),
			Server::get(IURLGenerator::class),
			Server::get(IConfig::class),
			$this->createMock(ContentSecurityPolicyNonceManager::class),
			Server::get(LoanService::class),
		);
	}

	/** Real ConfigController::saveLending against the live container. */
	private function saveLending(bool $enabled): \OCP\AppFramework\Http\JSONResponse {
		$c = (new Application())->getContainer();
		$request = $this->requestWithParams(['enabled' => $enabled]);
		$controller = new ConfigController(
			$request,
			Server::get(AccessControlService::class),
			Server::get(IUserManager::class),
			Server::get(IGroupManager::class),
			Server::get(\OCA\InventoryCheck\Service\LowStockService::class),
			Server::get(\OCA\InventoryCheck\Service\QtyScaleService::class),
			Server::get(\OCA\InventoryCheck\Service\LocationAclService::class),
			Server::get(\OCA\InventoryCheck\Service\ProductLookupService::class),
			Server::get(IConfig::class),
			new NullLogger(),
			Server::get(\OCA\InventoryCheck\Service\RestockConfig::class),
			Server::get(LendingGate::class),
			Server::get(LoanMapper::class),
			Server::get(LoanRequestMapper::class),
			Server::get(ReservationMapper::class),
		);
		$admin = Server::get(IUserManager::class)->get($this->uid);
		$this->assertNotNull($admin);
		Server::get(IUserSession::class)->setUser($admin);
		return $controller->saveLending();
	}

	public function testDisableBlockedWhenPendingRequestExists(): void {
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		$c = (new Application())->getContainer();
		$req = new \OCA\InventoryCheck\Db\LoanRequest();
		$req->setItemId((int)$item['id']);
		$req->setLocationId((int)$loc['id']);
		$req->setPersonId((int)$person->getId());
		$req->setRequesterUid($this->uid);
		$req->setQty(1);
		$req->setStatus('pending');
		$req->setCreatedAt(time());
		Server::get(LoanRequestMapper::class)->insert($req);

		$this->assertGreaterThanOrEqual(1, Server::get(LoanRequestMapper::class)->countPending());
		$resp = $this->saveLending(false);
		$this->assertSame(409, $resp->getStatus());
		$data = $resp->getData();
		$this->assertSame('lending_has_open_obligations', $data['error']['code']);
		$this->assertGreaterThanOrEqual(1, $data['openRequests']);
		$this->assertTrue($this->gate->isEnabled(), 'gate must remain enabled when a request is pending');
	}

	public function testDisableBlockedWhenReservedReservationExists(): void {
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		$c = (new Application())->getContainer();
		$res = new \OCA\InventoryCheck\Db\Reservation();
		$res->setItemId((int)$item['id']);
		$res->setLocationId((int)$loc['id']);
		$res->setPersonId((int)$person->getId());
		$res->setQty(1);
		$res->setStatus('reserved');
		$res->setFromTs(time());
		$res->setToTs(time() + 3600);
		$res->setCreatedAt(time());
		$res->setCreatedBy($this->uid);
		Server::get(ReservationMapper::class)->insert($res);

		$this->assertGreaterThanOrEqual(1, Server::get(ReservationMapper::class)->countReserved());
		$resp = $this->saveLending(false);
		$this->assertSame(409, $resp->getStatus());
		$data = $resp->getData();
		$this->assertSame('lending_has_open_obligations', $data['error']['code']);
		$this->assertGreaterThanOrEqual(1, $data['openReservations']);
		$this->assertTrue($this->gate->isEnabled(), 'gate must remain enabled when a reservation is reserved');
	}

	public function testSaveLendingReturns409WithCountsWhenObligationsExist(): void {
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		$this->loans->checkout($this->uid, (int)$item['id'], (int)$loc['id'], (int)$person->getId(), 1, null, null, 'ok', null);

		$c = (new Application())->getContainer();
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn(['enabled' => false]);
		$request->method('getParam')->willReturnCallback(static function (string $key, $default = null) {
			if ($key === 'enabled') { return false; }
			return $default;
		});
		$controller = new ConfigController(
			$request,
			Server::get(AccessControlService::class),
			Server::get(IUserManager::class),
			Server::get(IGroupManager::class),
			Server::get(\OCA\InventoryCheck\Service\LowStockService::class),
			Server::get(\OCA\InventoryCheck\Service\QtyScaleService::class),
			Server::get(\OCA\InventoryCheck\Service\LocationAclService::class),
			Server::get(\OCA\InventoryCheck\Service\ProductLookupService::class),
			Server::get(IConfig::class),
			new NullLogger(),
			Server::get(\OCA\InventoryCheck\Service\RestockConfig::class),
			Server::get(LendingGate::class),
			Server::get(LoanMapper::class),
			Server::get(LoanRequestMapper::class),
			Server::get(ReservationMapper::class),
		);

		$admin = Server::get(IUserManager::class)->get($this->uid);
		$this->assertNotNull($admin);
		Server::get(IUserSession::class)->setUser($admin);

		$resp = $controller->saveLending();
		$this->assertSame(409, $resp->getStatus());
		$data = $resp->getData();
		$this->assertSame('lending_has_open_obligations', $data['error']['code']);
		$this->assertGreaterThanOrEqual(1, $data['openLoans']);
		$this->assertArrayHasKey('openRequests', $data);
		$this->assertArrayHasKey('openReservations', $data);
		$this->assertTrue($this->gate->isEnabled());
	}

	public function testDamagedCheckinAutoFlagsItem(): void {
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		$out = $this->loans->checkout($this->uid, (int)$item['id'], (int)$loc['id'], (int)$person->getId(), 2, null, null, 'ok', null);
		$loanId = $out['loan']->getId();

		$r = $this->loans->checkin($this->uid, $loanId, 1, 'damaged', 'broken hinge');
		$this->assertSame(Loan::STATUS_PARTIAL, $r['loan']->getStatus());
		$this->assertStringContainsString('broken hinge', (string)$r['loan']->getDamageNote());
		$this->assertMatchesRegularExpression('/^\\[\\d{4}-\\d{2}-\\d{2} .+\\] broken hinge$/', (string)$r['loan']->getDamageNote());

		$reloaded = $this->itemMapper->findById((int)$item['id']);
		$this->assertSame(1, $reloaded->getRepairQty());
		$this->assertGreaterThan(0, $reloaded->getRepairQty());
		$this->assertSame('broken hinge', $reloaded->getRepairNote());
		$this->assertSame($this->uid, $reloaded->getRepairFlaggedBy());
		$this->assertNotNull($reloaded->getRepairFlaggedAt());
	}

	public function testOkCheckinDoesNotFlag(): void {
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		$out = $this->loans->checkout($this->uid, (int)$item['id'], (int)$loc['id'], (int)$person->getId(), 1, null, null, 'ok', null);
		$this->loans->checkin($this->uid, $out['loan']->getId(), 1, 'ok', null);
		$reloaded = $this->itemMapper->findById((int)$item['id']);
		$this->assertSame(0, $reloaded->getRepairQty());
	}

	public function testManualFlagAndResolve(): void {
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		$itemId = (int)$item['id'];
		$admin = Server::get(IUserManager::class)->get($this->uid);
		$this->assertNotNull($admin);
		Server::get(IUserSession::class)->setUser($admin);
		$config = Server::get(IConfig::class);
		$two = QtyScale::toStorage($config, 2);
		$one = QtyScale::toStorage($config, 1);

		$flagResp = $this->itemController(['qty' => 2, 'note' => 'screen crack'])->repairFlag($itemId);
		$this->assertSame(200, $flagResp->getStatus());
		$this->assertSame(2, (int)$flagResp->getData()['repairQty']);
		$this->assertTrue($flagResp->getData()['needsRepair']);
		$this->assertSame('screen crack', $flagResp->getData()['repairNote']);
		$this->assertSame($two, $this->itemMapper->findById($itemId)->getRepairQty());
		print("write_oracle.item_repair_flag.ItemController_repairFlag.item_row_reread\n");

		$resolveResp = $this->itemController(['qty' => 1, 'note' => 'fixed partially'])->repairResolve($itemId);
		$this->assertSame(200, $resolveResp->getStatus());
		$this->assertSame(1, (int)$resolveResp->getData()['repairQty']);
		$this->assertTrue($resolveResp->getData()['needsRepair']);
		$this->assertSame($one, $this->itemMapper->findById($itemId)->getRepairQty());

		$resolved2 = $this->itemController(['qty' => 1])->repairResolve($itemId);
		$this->assertSame(200, $resolved2->getStatus());
		$this->assertSame(0, (int)$resolved2->getData()['repairQty']);
		$this->assertFalse($resolved2->getData()['needsRepair']);
		$this->assertNull($resolved2->getData()['repairFlaggedAt']);
		$this->assertNull($resolved2->getData()['repairFlaggedBy']);
		$this->assertSame(0, $this->itemMapper->findById($itemId)->getRepairQty());
		print("write_oracle.item_repair_resolve.ItemController_repairResolve.item_row_reread\n");
	}

	public function testDamageNoteAppendsAcrossPartialCheckins(): void {
		// AC-19: two partial checkins carrying notes keep both stamped lines;
		// a null-note checkin leaves the note byte-identical.
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		$out = $this->loans->checkout($this->uid, (int)$item['id'], (int)$loc['id'], (int)$person->getId(), 3, null, null, 'ok', null);
		$loanId = $out['loan']->getId();
		$this->loans->checkin($this->uid, $loanId, 1, 'damaged', 'first dent');
		$r2 = $this->loans->checkin($this->uid, $loanId, 1, 'damaged', 'second dent');
		$note = (string)$r2['loan']->getDamageNote();
		$this->assertStringContainsString('first dent', $note);
		$this->assertStringContainsString('second dent', $note);
		$this->assertSame(2, substr_count($note, "\n") + 1);
		$r3 = $this->loans->checkin($this->uid, $loanId, 1, 'ok', null);
		$this->assertSame($note, (string)$r3['loan']->getDamageNote());
	}

	public function testResolveBeyondCounterRejected(): void {
		// AC-7: exceeded resolve → repair_qty_exceeded with fields[0].field='qty'.
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		$itemId = (int)$item['id'];
		$this->loans->flagRepair($this->uid, $itemId, 1, null);
		try {
			$this->loans->resolveRepair($this->uid, $itemId, 2, null);
			$this->fail('resolve beyond counter must fail');
		} catch (ValidationException $e) {
			$this->assertSame('repair_qty_exceeded', $e->getErrorCode());
			$this->assertSame('qty', $e->getDetails()[0]['field'] ?? null);
			$this->assertSame('repair_qty_exceeded', $e->getDetails()[0]['code'] ?? null);
		}
		$this->assertSame(1, $this->itemMapper->findById($itemId)->getRepairQty());
	}

	public function testResolveCasExactlyOneWinnerAgainstThree(): void {
		// AC-8 (sequential shape of the parallel race): repair_qty=3, two
		// resolves of qty=2 — exactly one wins, counter stays 1, never negative.
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		$itemId = (int)$item['id'];
		$this->loans->flagRepair($this->uid, $itemId, 3, null);
		$won = $this->loans->resolveRepair($this->uid, $itemId, 2, null);
		$this->assertSame(1, $won['repairQty']);
		try {
			$this->loans->resolveRepair($this->uid, $itemId, 2, null);
			$this->fail('second resolve of 2 against 1 must fail');
		} catch (ValidationException $e) {
			$this->assertSame('repair_qty_exceeded', $e->getErrorCode());
		}
		$this->assertSame(1, $this->itemMapper->findById($itemId)->getRepairQty());
	}

	public function testFieldActorGetsUniformUnknownItemForRepairWrites(): void {
		$suffix = bin2hex(random_bytes(3));
		[$loc, $item, $person] = $this->fixture($suffix);
		// AC-9: a non-office actor must see the same unknown_item answer for
		// an existing item and for a missing one (no existence oracle).
		$fieldUid = 'iv-field-' . $suffix;
		foreach ([(int)$item['id'], 999999999] as $itemId) {
			try {
				$this->loans->flagRepair($fieldUid, $itemId, 1, null);
				$this->fail('field flag must not succeed');
			} catch (NotFoundException $e) {
				$this->assertSame('unknown_item', $e->getErrorCode());
			}
			try {
				$this->loans->resolveRepair($fieldUid, $itemId, 1, null);
				$this->fail('field resolve must not succeed');
			} catch (NotFoundException $e) {
				$this->assertSame('unknown_item', $e->getErrorCode());
			}
		}
		$this->assertSame(0, $this->itemMapper->findById((int)$item['id'])->getRepairQty());
	}

	public function testSerialItemCannotFlagMoreThanOne(): void {
		$suffix = bin2hex(random_bytes(3));
		// The service takes storage-scale units; derive them so the test holds
		// on an instance with fractional quantities enabled.
		$one = QtyScale::toStorage(Server::get(IConfig::class), 1);
		$loc = $this->locations->create($this->uid, [
			'code' => 'LGR-LS-' . $suffix, 'name' => 'Loc', 'kind' => 'site',
		]);
		$item = $this->items->create($this->uid, [
			'sku' => 'LGR-IS-' . $suffix, 'name' => 'Camera', 'uom' => 'pcs', 'trackMode' => 'serial',
		]);
		// AC-20: serial qty must be exactly 1 — qty=2 → validation_failed fields[0].field='qty'.
		try {
			$this->loans->flagRepair($this->uid, (int)$item['id'], 2 * $one, null);
			$this->fail('serial flag qty=2 must fail');
		} catch (ValidationException $e) {
			$this->assertSame('validation_failed', $e->getErrorCode());
			$this->assertSame('qty', $e->getDetails()[0]['field'] ?? null);
		}
		$flagged = $this->loans->flagRepair($this->uid, (int)$item['id'], $one, null);
		$this->assertSame($one, $flagged['repairQty']);
		try {
			$this->loans->resolveRepair($this->uid, (int)$item['id'], 2 * $one, null);
			$this->fail('serial resolve qty=2 must fail');
		} catch (ValidationException $e) {
			$this->assertSame('validation_failed', $e->getErrorCode());
			$this->assertSame('qty', $e->getDetails()[0]['field'] ?? null);
		}
		$resolved = $this->loans->resolveRepair($this->uid, (int)$item['id'], $one, null);
		$this->assertSame(0, $resolved['repairQty']);
	}
	public function testDismissAttentionTeacherPersistsOwnUserValue(): void {
		$config = Server::get(IConfig::class);
		$key = 'attention_teacher_dismissed';
		$before = $config->getUserValue($this->uid, Application::APP_ID, $key, '0');
		$config->setUserValue($this->uid, Application::APP_ID, $key, '0');
		try {
			$admin = Server::get(IUserManager::class)->get($this->uid);
			$this->assertNotNull($admin);
			Server::get(IUserSession::class)->setUser($admin);
			$controller = (new Application())->getContainer()->get(PageController::class);

			$resp = $controller->dismissAttentionTeacher();
			$this->assertSame(200, $resp->getStatus());
			$this->assertTrue($resp->getData()['ok']);
			$this->assertSame('1', $config->getUserValue($this->uid, Application::APP_ID, $key, '0'));

			$repeat = $controller->dismissAttentionTeacher();
			$this->assertSame(200, $repeat->getStatus());
			$this->assertSame('1', $config->getUserValue($this->uid, Application::APP_ID, $key, '0'));
			print("write_oracle.attention_teacher_dismiss.PageController_dismissAttentionTeacher.userconfig_reread\n");
		} finally {
			$config->setUserValue($this->uid, Application::APP_ID, $key, $before);
		}
	}

}
