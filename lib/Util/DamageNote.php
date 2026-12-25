<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Util;

/**
 * damage_note append with a cumulative ceiling.
 *
 * Every entry is a self-contained `[actor date] note` stamp, so the cap
 * drops the OLDEST whole lines and always keeps the incoming stamp — the
 * field stays a bounded "recent damage history", never an unbounded log
 * (member-portal reports are attacker-driven: without a cap one loan row
 * grows forever).
 */
final class DamageNote
{
	public const MAX_BYTES = 16384;

	private function __construct()
	{
	}

	public static function append(?string $existing, string $stamp): string
	{
		$existing = (string)$existing;
		$combined = $existing === '' ? $stamp : $existing . "\n" . $stamp;
		if (strlen($combined) <= self::MAX_BYTES) {
			return $combined;
		}
		$lines = explode("\n", $combined);
		$kept = (string)array_pop($lines);
		while (($line = array_pop($lines)) !== null) {
			if (strlen($line) + 1 + strlen($kept) > self::MAX_BYTES) {
				break;
			}
			$kept = $line . "\n" . $kept;
		}
		return mb_strimwidth($kept, 0, self::MAX_BYTES, '');
	}
}
