<?php

declare(strict_types=1);

/**
 * Tables and app-data paths included in pre-update upgrade backups.
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud DB-Standards (auto-generated)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Regenerate via:
 *     php scripts/sync-upgrade-backup.php --app=inventorycheck
 */
namespace OCA\InventoryCheck\Service;

final class UpgradeBackupCatalog
{
	public const APP_ID = 'inventorycheck';

	public const FORMAT_VERSION = 1;

	public const APPDATA_ROOT = 'upgrade-backups';

	/** @var list<string> App-data folder names (under appdata_<instance>/inventorycheck/) to include in snapshots. */
	public const APPDATA_FOLDERS = [

	];

	public const CONFIG_MAX_SNAPSHOTS = 'upgrade_backup_max_snapshots';

	public const CONFIG_LAST_SNAPSHOT_ID = 'upgrade_backup_last_snapshot_id';

	public const DEFAULT_MAX_SNAPSHOTS = 5;

	public const MAX_SNAPSHOTS_LIMIT = 20;

	/** @var list<string> */
	public const BACKUP_TABLES = [
		'iv_agent_audit',
		'iv_agent_tokens',
		'iv_agent_webhooks',
		'iv_balances',
		'iv_cc_camp',
		'iv_cc_line',
		'iv_inv_push',
		'iv_item_field_values',
		'iv_item_fields',
		'iv_item_suppliers',
		'iv_items',
		'iv_journal',
		'iv_kit_lines',
		'iv_kits',
		'iv_license_state',
		'iv_loan_requests',
		'iv_loans',
		'iv_loc_acl',
		'iv_loc_fav',
		'iv_locations',
		'iv_lots',
		'iv_member_tokens',
		'iv_mobile_seats',
		'iv_movements',
		'iv_notif_log',
		'iv_order_sheet_lines',
		'iv_order_sheets',
		'iv_persons',
		'iv_reservations',
		'iv_scan_devices',
		'iv_scan_idem',
		'iv_suppliers',
	];

	/** @var list<string> */
	public const RESTORE_TABLE_ORDER = [
		'iv_agent_audit',
		'iv_agent_tokens',
		'iv_agent_webhooks',
		'iv_balances',
		'iv_cc_camp',
		'iv_cc_line',
		'iv_inv_push',
		'iv_item_field_values',
		'iv_item_fields',
		'iv_item_suppliers',
		'iv_items',
		'iv_journal',
		'iv_kit_lines',
		'iv_kits',
		'iv_license_state',
		'iv_loan_requests',
		'iv_loans',
		'iv_loc_acl',
		'iv_loc_fav',
		'iv_locations',
		'iv_lots',
		'iv_member_tokens',
		'iv_mobile_seats',
		'iv_movements',
		'iv_notif_log',
		'iv_order_sheet_lines',
		'iv_order_sheets',
		'iv_persons',
		'iv_reservations',
		'iv_scan_devices',
		'iv_scan_idem',
		'iv_suppliers',
	];

	public static function isBackupTable(string $table): bool
	{
		return in_array($table, self::BACKUP_TABLES, true);
	}

	public static function clampMaxSnapshots(int $requested): int
	{
		return max(1, min(self::MAX_SNAPSHOTS_LIMIT, $requested));
	}

	/**
	 * @return list<string>
	 */
	public static function existingBackupTables(callable $tableExists): array
	{
		$existing = [];
		foreach (self::BACKUP_TABLES as $table) {
			if ($tableExists($table)) {
				$existing[] = $table;
			}
		}

		return $existing;
	}

	/**
	 * @param list<string> $presentTables
	 * @return list<string>
	 */
	public static function sortedRestoreTables(array $presentTables): array
	{
		$present = array_fill_keys($presentTables, true);
		$ordered = [];
		foreach (self::RESTORE_TABLE_ORDER as $table) {
			if (isset($present[$table])) {
				$ordered[] = $table;
			}
		}

		foreach ($presentTables as $table) {
			if (!in_array($table, $ordered, true)) {
				$ordered[] = $table;
			}
		}

		return $ordered;
	}
}
