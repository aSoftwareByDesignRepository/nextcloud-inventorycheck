<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Loan item condition & repair flag (SPEC loan-item-condition-2026-12-10):
 * standing repair counter on iv_items. All guarded (idempotent).
 */
class Version1023Date20261210120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		if ($schema->hasTable('iv_items')) {
			$table = $schema->getTable('iv_items');
			if (!$table->hasColumn('repair_qty')) {
				$table->addColumn('repair_qty', Types::BIGINT, ['notnull' => true, 'default' => 0]);
				$changed = true;
			}
			if (!$table->hasColumn('repair_note')) {
				$table->addColumn('repair_note', Types::STRING, ['notnull' => false, 'length' => 512, 'default' => null]);
				$changed = true;
			}
			if (!$table->hasColumn('repair_flagged_at')) {
				$table->addColumn('repair_flagged_at', Types::BIGINT, ['notnull' => false, 'default' => null]);
				$changed = true;
			}
			if (!$table->hasColumn('repair_flagged_by')) {
				$table->addColumn('repair_flagged_by', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]);
				$changed = true;
			}
		}
		return $changed ? $schema : null;
	}
}
