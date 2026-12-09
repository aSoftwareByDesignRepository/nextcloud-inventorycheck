<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Service;

/**
 * Pure movement quantity math (SPEC S1, §5.1–5.3).
 *
 * Bounds in display units:
 *   per-movement qty: 1 ≤ qty ≤ 1_000_000
 *   resulting balance: −2_000_000_000 ≤ qty_after ≤ 2_000_000_000
 *
 * Balance bounds are scale-aware: under milli-storage the same display-unit
 * envelope is multiplied by the scale factor, while the client-facing envelope
 * remains unchanged. This keeps a ledger valid at scale=0 valid after the
 * one-way fractional migration.
 */
final class MovementMath
{
	public const QTY_MIN = 1;
	public const QTY_MAX = 1_000_000;
	public const BALANCE_MIN = -2_000_000_000;
	public const BALANCE_MAX = 2_000_000_000;

	/**
	 * @param int $max Absolute storage-unit ceiling (defaults to display max = 1e6;
	 *                 under qty_scale=3 pass {@see QtyScale::maxStorage}).
	 */
	public static function isValidMovementQty(int $qty, int $max = self::QTY_MAX): bool
	{
		return $qty >= self::QTY_MIN && $qty <= $max;
	}

	public static function balanceMin(int $qtyFactor = 1): int
	{
		return self::BALANCE_MIN * max(1, $qtyFactor);
	}

	public static function balanceMax(int $qtyFactor = 1): int
	{
		return self::BALANCE_MAX * max(1, $qtyFactor);
	}

	public static function isValidBalance(int $qtyAfter, int $qtyFactor = 1): bool
	{
		return $qtyAfter >= self::balanceMin($qtyFactor) && $qtyAfter <= self::balanceMax($qtyFactor);
	}

	/**
	 * Signed delta for a single-leg kind given a positive movement qty.
	 * adjust is not handled here — see AdjustSemantics.
	 */
	public static function deltaForKind(string $kind, int $qty): int
	{
		return match ($kind) {
			'receive', 'transfer_in', 'checkin' => $qty,
			'issue', 'transfer_out', 'checkout' => -$qty,
			default => throw new \InvalidArgumentException('unknown_kind'),
		};
	}

	public static function applyDelta(int $currentQty, int $delta): int
	{
		return $currentQty + $delta;
	}

	/**
	 * SPEC §5.2 / S4 insufficient-stock rule.
	 *
	 * Blocked iff qty_after < 0 AND negative stock is not permitted for this
	 * operation. When allowNegative is false, a movement that would make an
	 * already-negative balance *more* negative is blocked; receives and
	 * adjusts toward ≥ 0 are always allowed.
	 */
	public static function isInsufficientStock(
		int $qtyBefore,
		int $qtyAfter,
		bool $allowNegative,
	): bool {
		if ($allowNegative) {
			return false;
		}
		if ($qtyAfter >= 0) {
			return false;
		}
		// More negative (or newly negative): blocked.
		return $qtyAfter < $qtyBefore;
	}
}
