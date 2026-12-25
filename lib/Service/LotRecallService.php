<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Service;

use OCA\InventoryCheck\Db\BalanceMapper;
use OCA\InventoryCheck\Db\ItemMapper;
use OCA\InventoryCheck\Db\LocationMapper;
use OCA\InventoryCheck\Db\LotMapper;
use OCA\InventoryCheck\Db\MovementMapper;
use OCA\InventoryCheck\Exception\NotFoundException;

/**
 * F-23 lot recall: enter a lot code → which items, which locations, how much.
 * Money-free by construction — safe for seats AND web roles.
 */
class LotRecallService
{
	public function __construct(
		private readonly LotMapper $lots,
		private readonly MovementMapper $movements,
		private readonly ItemMapper $items,
		private readonly LocationMapper $locations,
		private readonly BalanceMapper $balances,
		private readonly LocationAclService $locationAcl,
	) {
	}

	/**
	 * @return array{lotCode: string, entries: list<array<string, mixed>>}
	 */
	public function lookup(string $actorUid, string $lotCode): array
	{
		if ($lotCode === '' || !CodeRules::isValidLotCode($lotCode)) {
			throw new NotFoundException('lot_not_found');
		}
		// Recall must not bypass the location ACL: restricted actors see
		// their own sites' quantities and a count of hidden sites, never
		// the names/codes of locations they cannot access.
		$visible = $this->locationAcl->visibleLocationIds($actorUid);
		$lots = $this->lots->findByCode($lotCode);
		$entries = [];
		foreach ($lots as $lot) {
			$itemId = (int)$lot->getItemId();
			try {
				$item = $this->items->findById($itemId);
			} catch (\Throwable) {
				continue;
			}
			$perLoc = $this->movements->sumQtyDeltaByItemLotPerLocation($itemId, $lotCode);
			$locRows = [];
			$hidden = 0;
			foreach ($perLoc as $locationId => $qty) {
				if ($qty <= 0) {
					continue;
				}
				if ($visible !== null && !in_array((int)$locationId, $visible, true)) {
					$hidden++;
					continue;
				}
				$loc = $this->locations->findById((int)$locationId);
				$locRows[] = [
					'locationId' => (int)$locationId,
					'locationCode' => $loc->getCode(),
					'locationName' => $loc->getName(),
					'qty' => $qty,
				];
			}
			$entry = [
				'itemId' => $itemId,
				'sku' => $item->getSku(),
				'name' => $item->getName(),
				'expiresAt' => $lot->getExpiresAt(),
				'locations' => $locRows,
				'totalQty' => array_sum(array_column($locRows, 'qty')),
			];
			if ($hidden > 0) {
				$entry['hiddenLocationCount'] = $hidden;
			}
			$entries[] = $entry;
		}
		return ['lotCode' => $lotCode, 'entries' => $entries];
	}
}
