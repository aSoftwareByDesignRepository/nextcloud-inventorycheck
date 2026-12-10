<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Migration;

use Closure;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Types\Type;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Server;

/**
 * Widen quantity storage to BIGINT before milli-rescaled ledgers can exceed
 * signed int32. SQLite already stores INTEGER values in up to 64 bits and is
 * skipped because Doctrine cannot express this alteration portably there.
 */
class Version1022Date20261209150300 extends SimpleMigrationStep
{
	/**
	 * Duplicated deliberately: upgrade-path migrations run while the previous
	 * app classes are already loaded, so this new migration must not reference
	 * newly added members on pre-existing classes.
	 *
	 * @var array<string, list<string>>
	 */
	private const QUANTITY_TABLE_COLUMNS = [
		'iv_balances' => ['qty'],
		'iv_cc_line' => ['system_qty', 'qty_counted'],
		'iv_item_suppliers' => ['pack_qty'],
		'iv_items' => ['reorder_level', 'target_stock', 'order_pack_qty', 'on_order_qty', 'repair_qty'],
		'iv_kit_lines' => ['qty'],
		'iv_loan_requests' => ['qty'],
		'iv_loans' => ['qty', 'qty_returned'],
		'iv_movements' => ['qty_delta', 'qty_after'],
		'iv_order_sheet_lines' => ['qty', 'received_qty'],
		'iv_reservations' => ['qty'],
	];

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		if (Server::get(IDBConnection::class)->getDatabasePlatform() instanceof SqlitePlatform) {
			return null;
		}

		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		foreach (self::QUANTITY_TABLE_COLUMNS as $tableName => $columns) {
			if (!$schema->hasTable($tableName)) {
				continue;
			}
			$table = $schema->getTable($tableName);
			foreach ($columns as $columnName) {
				if (!$table->hasColumn($columnName)) {
					continue;
				}
				$column = $table->getColumn($columnName);
				if ($column->getType()->getName() === Types::BIGINT) {
					continue;
				}
				$table->modifyColumn($columnName, [
					'type' => Type::getType(Types::BIGINT),
				]);
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}
}
