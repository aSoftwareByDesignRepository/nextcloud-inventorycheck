<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Service;

use OCA\InventoryCheck\Db\BalanceMapper;
use OCA\InventoryCheck\Db\Item;
use OCA\InventoryCheck\Db\ItemMapper;
use OCA\InventoryCheck\Db\Location;
use OCA\InventoryCheck\Db\LocationMapper;
use OCA\InventoryCheck\Db\Lot;
use OCA\InventoryCheck\Db\LotMapper;
use OCA\InventoryCheck\Db\MovementMapper;
use OCA\InventoryCheck\Service\LocationAclService;
use OCA\InventoryCheck\Service\LotRecallService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * MOMOS F3: lot recall must respect the location ACL — restricted actors
 * see their own sites plus a count of hidden ones, never foreign names.
 */
final class LotRecallAclTest extends TestCase
{
	private LocationAclService&MockObject $acl;
	private LotRecallService $service;

	protected function setUp(): void
	{
		$lots = $this->createMock(LotMapper::class);
		$lot = new Lot();
		$lot->setItemId(5);
		$lot->setLotCode('LOT-9');
		$lot->setExpiresAt(1_900_000_000);
		$lots->method('findByCode')->with('LOT-9')->willReturn([$lot]);

		$items = $this->createMock(ItemMapper::class);
		$item = new Item();
		$item->setId(5);
		$item->setSku('SKU-5');
		$item->setName('Gloves');
		$items->method('findById')->with(5)->willReturn($item);

		$movements = $this->createMock(MovementMapper::class);
		$movements->method('sumQtyDeltaByItemLotPerLocation')
			->with(5, 'LOT-9')
			->willReturn([1 => 5, 2 => 3]);

		$locations = $this->createMock(LocationMapper::class);
		$loc1 = new Location();
		$loc1->setCode('SITE-A');
		$loc1->setName('Site A');
		$loc2 = new Location();
		$loc2->setCode('SITE-B');
		$loc2->setName('Site B');
		$locations->method('findById')->willReturnCallback(
			static fn (int $id) => $id === 1 ? $loc1 : $loc2,
		);

		$this->acl = $this->createMock(LocationAclService::class);
		$this->service = new LotRecallService(
			$lots, $movements, $items, $locations,
			$this->createMock(BalanceMapper::class),
			$this->acl,
		);
	}

	public function testLookupScopesLocationsToVisible(): void
	{
		$this->acl->method('visibleLocationIds')->with('field-user')->willReturn([1]);
		$out = $this->service->lookup('field-user', 'LOT-9');

		$entry = $out['entries'][0];
		self::assertCount(1, $entry['locations']);
		self::assertSame('SITE-A', $entry['locations'][0]['locationCode']);
		self::assertSame(5, $entry['totalQty']); // visible only, not 8
		self::assertSame(1, $entry['hiddenLocationCount']);
		self::assertStringNotContainsString(
			'SITE-B',
			json_encode($out, JSON_THROW_ON_ERROR),
		);
	}

	public function testLookupUnrestrictedSeesEverything(): void
	{
		$this->acl->method('visibleLocationIds')->with('office')->willReturn(null);
		$out = $this->service->lookup('office', 'LOT-9');

		$entry = $out['entries'][0];
		self::assertCount(2, $entry['locations']);
		self::assertSame(8, $entry['totalQty']);
		self::assertArrayNotHasKey('hiddenLocationCount', $entry);
	}
}
