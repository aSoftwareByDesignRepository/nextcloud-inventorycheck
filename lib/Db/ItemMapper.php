<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Db;

use OCA\InventoryCheck\Exception\NotFoundException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Item>
 */
class ItemMapper extends QBMapper
{
	use RowLocking;

	public const TABLE = 'iv_items';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Item::class);
	}

	/**
	 * Locking read (see RowLocking protocol). Must run inside a transaction.
	 */
	public function lockById(int $id, bool $exclusive): Item
	{
		$row = $this->selectRowByIdLocked($id, $exclusive);
		if ($row === null) {
			throw new NotFoundException('unknown_item');
		}
		/** @var Item */
		return $this->mapRowToEntity($row);
	}

	/**
	 * Restock F-04 / MF-02: on-order marker writes are targeted column UPDATEs —
	 * never Entity::save (a full-row write would lose-update against concurrent
	 * item edits). Must run inside a transaction holding the item row lock.
	 */
	public function markOnOrder(int $id, int $qty, int $at, string $by): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('on_order_qty', $qb->createNamedParameter($qty, \PDO::PARAM_INT))
			->set('on_order_at', $qb->createNamedParameter($at, \PDO::PARAM_INT))
			->set('on_order_by', $qb->createNamedParameter($by))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	public function clearOnOrder(int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('on_order_qty', $qb->createNamedParameter(null, \PDO::PARAM_NULL))
			->set('on_order_at', $qb->createNamedParameter(null, \PDO::PARAM_NULL))
			->set('on_order_by', $qb->createNamedParameter(null, \PDO::PARAM_NULL))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Decrement on_order_qty by a received quantity (F-04 auto-clear).
	 * Fully covered markers are cleared (qty/at/by → NULL); partial receives
	 * leave the remainder. CASE WHEN keeps this portable across MySQL/PG/SQLite.
	 */
	public function decrementOnOrder(int $id, int $qty): void
	{
		$qb = $this->db->getQueryBuilder();
		$expr = $qb->expr();
		$p = $qb->createNamedParameter($qty, \PDO::PARAM_INT);
		// on_order_qty <= qty → marker fully covered → all three columns NULL;
		// otherwise qty decrements and at/by survive. MySQL/MariaDB evaluate SET
		// left-to-right against updated values, so the two WHEN legs reading
		// on_order_qty must be assigned before the column itself is nulled.
		$qb->update($this->getTableName())
			->set('on_order_at', $qb->createFunction('CASE WHEN on_order_qty <= ' . $p . ' THEN NULL ELSE on_order_at END'))
			->set('on_order_by', $qb->createFunction('CASE WHEN on_order_qty <= ' . $p . ' THEN NULL ELSE on_order_by END'))
			->set('on_order_qty', $qb->createFunction('CASE WHEN on_order_qty <= ' . $p . ' THEN NULL ELSE on_order_qty - ' . $p . ' END'))
			->where($expr->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)))
			->andWhere($expr->isNotNull('on_order_qty'));
		$qb->executeStatement();
	}

	/**
	 * CSV upsert: targeted column UPDATE for import-matched rows — never a
	 * full-entity save (a stale entity would lose-update on_order_* markers
	 * and fields the importer does not know; same contract as markOnOrder).
	 * Keys are whitelisted; caller must hold the item row lock inside a TX.
	 *
	 * @param array<string, string|int|bool|null> $cols
	 */
	public function updateColumns(int $id, array $cols): void
	{
		static $types = [
			'name' => \PDO::PARAM_STR,
			'description' => \PDO::PARAM_STR,
			'uom' => \PDO::PARAM_STR,
			'reorder_level' => \PDO::PARAM_INT,
			'target_stock' => \PDO::PARAM_INT,
			'active' => \PDO::PARAM_BOOL,
			'supplier_note' => \PDO::PARAM_STR,
			'last_price_minor' => \PDO::PARAM_INT,
			'order_pack_qty' => \PDO::PARAM_INT,
			'order_pack_price_minor' => \PDO::PARAM_INT,
			'supplier_name' => \PDO::PARAM_STR,
			'supplier_sku' => \PDO::PARAM_STR,
			'supplier_lead_days' => \PDO::PARAM_INT,
			'category' => \PDO::PARAM_STR,
			'criticality' => \PDO::PARAM_STR,
			'updated_at' => \PDO::PARAM_INT,
		];
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName());
		$set = false;
		foreach ($cols as $col => $value) {
			if (!isset($types[$col])) {
				throw new \InvalidArgumentException('updateColumns: column not writable: ' . $col);
			}
			$qb->set($col, $qb->createNamedParameter($value, $value === null ? \PDO::PARAM_NULL : $types[$col]));
			$set = true;
		}
		if (!$set) {
			return;
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	public function findById(int $id): Item
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			throw new NotFoundException('unknown_item');
		}
	}

	public function findByScanCode(string $code): ?Item
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('scan_code', $qb->createNamedParameter($code)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findBySku(string $sku): ?Item
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('sku', $qb->createNamedParameter($sku)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * S8: scan_code first, then sku. Inactive → treat as miss (caller maps 404).
	 */
	public function resolveByCode(string $code): ?Item
	{
		$byScan = $this->findByScanCode($code);
		if ($byScan !== null) {
			return $byScan->getActive() ? $byScan : null;
		}
		$bySku = $this->findBySku($code);
		if ($bySku !== null) {
			return $bySku->getActive() ? $bySku : null;
		}
		return null;
	}

	/**
	 * @return list<array{id: int, sku: string, scanCode: string}>
	 */
	public function allCodePairs(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'sku', 'scan_code')->from($this->getTableName());
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = [
				'id' => (int)$row['id'],
				'sku' => (string)$row['sku'],
				'scanCode' => (string)$row['scan_code'],
			];
		}
		$result->closeCursor();
		return $rows;
	}

	/**
	 * @param list<int>|null $idFilter restrict to these ids (null = no filter)
	 * @return array{data: list<Item>, total: int}
	 */
	/**
	 * @param callable(IQueryBuilder): ?string|null $qExt
	 *        IV-CUSTOM-FIELDS (AC-9): optional extra OR operand for the q
	 *        clause (EXISTS fragment built with this qb's named params).
	 */
	public function hasRepairFlagged(): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($this->getTableName())
			->where($qb->expr()->gt('repair_qty', $qb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		return $qb->executeQuery()->fetchOne() !== false;
	}

	public function search(string $q, ?bool $active, int $limit, int $offset, ?array $idFilter = null, ?callable $qExt = null): array
	{
		if ($idFilter === []) {
			return ['data' => [], 'total' => 0];
		}
		$apply = function ($qb) use ($q, $active, $idFilter, $qExt): void {
			$qb->from($this->getTableName());
			$conds = [];
			if ($idFilter !== null) {
				$conds[] = $qb->expr()->in(
					'id',
					$qb->createNamedParameter($idFilter, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY),
				);
			}
			if ($active !== null) {
				$conds[] = $qb->expr()->eq('active', $qb->createNamedParameter($active, \PDO::PARAM_BOOL));
			}
			if ($q !== '') {
				$lower = '%' . $this->db->escapeLikeParameter(mb_strtolower($q)) . '%';
				$prefix = $this->db->escapeLikeParameter($q) . '%';
				$or = [
					$qb->expr()->like($qb->func()->lower('name'), $qb->createNamedParameter($lower)),
					$qb->expr()->like('sku', $qb->createNamedParameter($prefix)),
				];
				$extra = $qExt !== null ? $qExt($qb) : null;
				if (is_string($extra) && $extra !== '') {
					$or[] = $extra;
				}
				$conds[] = $qb->expr()->orX(...$or);
			}
			if ($conds !== []) {
				$qb->where(...$conds);
			}
		};

		$countQb = $this->db->getQueryBuilder();
		$countQb->select($countQb->func()->count('id', 'cnt'));
		$apply($countQb);
		$result = $countQb->executeQuery();
		$total = (int)($result->fetchOne() ?: 0);
		$result->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->select('*');
		$apply($qb);
		$qb->orderBy('name', 'ASC')->addOrderBy('id', 'ASC')
			->setMaxResults($limit)->setFirstResult($offset);

		return ['data' => $this->findEntities($qb), 'total' => $total];
	}

	/**
	 * Keyset page of active items by ascending id (phantom-safe inventur create).
	 * Offset pages can re-emit the same id when concurrent inserts shift name order.
	 *
	 * @return list<\OCA\InventoryCheck\Db\Item>
	 */
	public function searchActiveAfterId(int $afterId, int $limit): array
	{
		if ($limit < 1) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('active', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, \PDO::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Walk every active item in id order. Low-stock scans must not silently
	 * stop at a magic OFFSET limit (100000) and miss later SKUs.
	 *
	 * @return \Generator<int, Item>
	 */
	public function iterateActive(int $pageSize = 500): \Generator
	{
		if ($pageSize < 1) {
			return;
		}
		$afterId = 0;
		while (true) {
			$page = $this->searchActiveAfterId($afterId, $pageSize);
			if ($page === []) {
				return;
			}
			foreach ($page as $item) {
				$afterId = (int)$item->getId();
				yield $item;
			}
			if (count($page) < $pageSize) {
				return;
			}
		}
	}

	public function countMovementsReferencing(int $itemId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'cnt'))
			->from('iv_movements')
			->where($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$total = (int)($result->fetchOne() ?: 0);
		$result->closeCursor();
		return $total;
	}

	public function hasNonZeroBalance(int $itemId): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('iv_balances')
			->where($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->neq('qty', $qb->createNamedParameter(0, \PDO::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row !== false;
	}
}
