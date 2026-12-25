<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Util;

use OCA\InventoryCheck\Util\DamageNote;
use PHPUnit\Framework\TestCase;

final class DamageNoteTest extends TestCase
{
	public function testAppendToEmptyReturnsStamp(): void
	{
		self::assertSame('[a] x', DamageNote::append(null, '[a] x'));
		self::assertSame('[a] x', DamageNote::append('', '[a] x'));
	}

	public function testAppendJoinsWithNewline(): void
	{
		$out = DamageNote::append('[a] one', '[b] two');
		self::assertSame("[a] one\n[b] two", $out);
	}

	public function testOverCapDropsOldestKeepsNewest(): void
	{
		// A single old line that by itself already exceeds the cap: the
		// incoming stamp survives and the oversize line is dropped whole.
		$old = "[a] " . str_repeat('x', DamageNote::MAX_BYTES);
		$stamp = '[b] newest';
		$out = DamageNote::append($old, $stamp);
		self::assertSame($stamp, $out);
		self::assertLessThanOrEqual(DamageNote::MAX_BYTES, strlen($out));
	}

	public function testOverCapKeepsRecentTailLines(): void
	{
		$lines = [];
		for ($i = 0; $i < 40; $i++) {
			$lines[] = '[d] ' . str_repeat('n', 1000) . '-' . $i;
		}
		$out = DamageNote::append(implode("\n", $lines), '[e] last');
		self::assertLessThanOrEqual(DamageNote::MAX_BYTES, strlen($out));
		self::assertStringEndsWith('[e] last', $out);
		self::assertStringContainsString('-39', $out); // newest old line kept
		self::assertStringNotContainsString('-0' . "\n", $out); // oldest dropped
	}

	public function testOversizeSingleStampIsHardTruncated(): void
	{
		$out = DamageNote::append(null, str_repeat('z', DamageNote::MAX_BYTES + 500));
		self::assertLessThanOrEqual(DamageNote::MAX_BYTES, strlen($out));
	}
}
