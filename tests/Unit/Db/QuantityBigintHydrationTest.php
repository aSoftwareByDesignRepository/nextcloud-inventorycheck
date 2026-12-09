<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Db;

use OCA\InventoryCheck\Db\Balance;
use OCA\InventoryCheck\Db\CycleLine;
use OCA\InventoryCheck\Db\Item;
use OCA\InventoryCheck\Db\Loan;
use OCA\InventoryCheck\Db\LoanRequest;
use OCA\InventoryCheck\Db\Movement;
use OCA\InventoryCheck\Db\OrderSheetLine;
use OCA\InventoryCheck\Db\Reservation;
use PHPUnit\Framework\TestCase;

/**
 * BIGINT drivers may return decimal strings (notably PostgreSQL). Quantity
 * entities must hydrate to PHP ints so strict API/domain comparisons stay exact.
 */
final class QuantityBigintHydrationTest extends TestCase
{
	public function testQuantityEntitiesHydrateBigintStringsAsInts(): void
	{
		$balance = Balance::fromRow(['qty' => '3000000000']);
		self::assertSame(3_000_000_000, $balance->getQty());

		$line = CycleLine::fromRow(['system_qty' => '3000000000', 'qty_counted' => '-3000000000']);
		self::assertSame(3_000_000_000, $line->getSystemQty());
		self::assertSame(-3_000_000_000, $line->getQtyCounted());

		$item = Item::fromRow([
			'reorder_level' => '1000', 'target_stock' => '3000000000',
			'order_pack_qty' => '2000', 'on_order_qty' => '-3000000000',
		]);
		self::assertSame(1000, $item->getReorderLevel());
		self::assertSame(3_000_000_000, $item->getTargetStock());
		self::assertSame(2000, $item->getOrderPackQty());
		self::assertSame(-3_000_000_000, $item->getOnOrderQty());

		$loan = Loan::fromRow(['qty' => '3000000000', 'qty_returned' => '1000000000']);
		self::assertSame(3_000_000_000, $loan->getQty());
		self::assertSame(1_000_000_000, $loan->getQtyReturned());

		$request = LoanRequest::fromRow(['qty' => '3000000000']);
		self::assertSame(3_000_000_000, $request->getQty());

		$movement = Movement::fromRow(['qty_delta' => '-1000000000', 'qty_after' => '3000000000']);
		self::assertSame(-1_000_000_000, $movement->getQtyDelta());
		self::assertSame(3_000_000_000, $movement->getQtyAfter());

		$sheetLine = OrderSheetLine::fromRow(['qty' => '3000000000', 'received_qty' => '1000000000']);
		self::assertSame(3_000_000_000, $sheetLine->getQty());
		self::assertSame(1_000_000_000, $sheetLine->getReceivedQty());

		$reservation = Reservation::fromRow(['qty' => '3000000000']);
		self::assertSame(3_000_000_000, $reservation->getQty());
	}
}
