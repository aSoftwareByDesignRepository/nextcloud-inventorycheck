<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Service;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Exception\ConflictException;
use OCA\InventoryCheck\Service\QtyScale;
use OCA\InventoryCheck\Service\QtyScaleService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

final class QtyScaleServiceTest extends TestCase
{
	public function testEnableFractionalIsNoOpWhenAlreadyMilli(): void
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, string $default = ''): string {
				if ($app === Application::APP_ID && $key === QtyScale::KEY) {
					return '3';
				}
				return $default;
			},
		);
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::never())->method('beginTransaction');
		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects(self::never())->method('acquireLock');

		$svc = new QtyScaleService($db, $config, $locking);
		$result = $svc->enableFractional();
		self::assertSame(['qtyScale' => 3, 'changed' => false], $result);
	}

	public function testEnableFractionalMigratesAndSetsScale(): void
	{
		$scale = '0';
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use (&$scale): string {
				if ($app === Application::APP_ID && $key === QtyScale::KEY) {
					return $scale;
				}
				return $default;
			},
		);
		$config->method('getSystemValue')->willReturnCallback(
			static function (string $key, mixed $default = '') {
				return $key === 'dbtableprefix' ? 'oc_' : $default;
			},
		);
		$config->expects(self::once())->method('setAppValue')->with(
			Application::APP_ID,
			QtyScale::KEY,
			'3',
		)->willReturnCallback(static function () use (&$scale): void {
			$scale = '3';
		});

		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('beginTransaction');
		$db->expects(self::once())->method('commit');
		$db->method('tableExists')->willReturn(true);
		$db->expects(self::exactly(count(QtyScaleService::QUANTITY_TABLE_COLUMNS)))->method('executeStatement')->with(
			self::callback(static function (string $sql): bool {
				foreach (QtyScaleService::QUANTITY_TABLE_COLUMNS as $table => $columns) {
					if (!str_contains($sql, 'UPDATE oc_' . $table . ' SET ')) {
						continue;
					}
					foreach ($columns as $column) {
						if (!str_contains($sql, $column . ' = ' . $column . ' * ' . QtyScale::FACTOR)) {
							return false;
						}
					}
					return true;
				}
				return false;
			}),
		);

		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects(self::exactly(2))->method('acquireLock');
		$locking->expects(self::exactly(2))->method('isLocked')->willReturn(true);
		$locking->expects(self::exactly(2))->method('releaseLock');

		$svc = new QtyScaleService($db, $config, $locking);
		$result = $svc->enableFractional();
		self::assertSame(['qtyScale' => 3, 'changed' => true], $result);
	}


	public function testEnableFractionalRefusesWhenLockingProviderIsNoop(): void
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('0');
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::never())->method('beginTransaction');
		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects(self::once())->method('acquireLock');
		$locking->method('isLocked')->willReturn(false);
		$locking->expects(self::once())->method('releaseLock');

		try {
			(new QtyScaleService($db, $config, $locking))->enableFractional();
			self::fail('migration must refuse a no-op locking provider');
		} catch (ConflictException $e) {
			self::assertSame('qty_scale_locking_unavailable', $e->getErrorCode());
		}
	}

	public function testSourceContractUsesFactorAndDoubleCheck(): void
	{
		$src = (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/Service/QtyScaleService.php',
		);
		self::assertStringContainsString('qty_scale_migration_in_progress', $src);
		self::assertStringContainsString('QtyScale::FACTOR', $src);
		self::assertStringContainsString('SCALE_MILLI', $src);
		// Double-checked locking: early return + re-check inside exclusive lock.
		self::assertSame(2, substr_count($src, 'QtyScale::current($this->config) === QtyScale::SCALE_MILLI'));
	}

	public function testMigrationQuantityColumnsMatchSchemaQuantityCensus(): void
	{
		self::assertSame(
			$this->schemaQuantityColumns(),
			$this->canonicalColumnMap(QtyScaleService::QUANTITY_TABLE_COLUMNS),
			'every migration-declared quantity column must be rescaled exactly once; money/count/id columns stay excluded',
		);
	}

	public function testQuantityWideningMigrationCoversTheRescaleCensus(): void
	{
		$class = \OCA\InventoryCheck\Migration\Version1022Date20261209150300::class;
		$path = dirname(__DIR__, 3) . '/lib/Migration/Version1022Date20261209150300.php';
		self::assertFileExists($path);
		$src = (string)file_get_contents($path);
		self::assertStringNotContainsString('QtyScaleService::QUANTITY_TABLE_COLUMNS', $src, 'upgrade path must not reference a newly added member on an old loaded class');
		self::assertStringContainsString('Type::getType(Types::BIGINT)', $src);
		self::assertStringContainsString('modifyColumn', $src);
		self::assertStringContainsString('SqlitePlatform', $src);
		$ref = new \ReflectionClass($class);
		$constant = $ref->getReflectionConstant('QUANTITY_TABLE_COLUMNS');
		self::assertNotFalse($constant);
		self::assertSame(
			$this->canonicalColumnMap(QtyScaleService::QUANTITY_TABLE_COLUMNS),
			$this->canonicalColumnMap($constant->getValue()),
		);
	}

	/** @return array<string, list<string>> */
	private function schemaQuantityColumns(): array
	{
		$out = [];
		foreach (glob(dirname(__DIR__, 3) . '/lib/Migration/*.php') ?: [] as $file) {
			$vars = [];
			foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
				if (preg_match('/\$([A-Za-z_]\w*)\s*=\s*\$schema->(?:createTable|getTable)\(\s*[\'\"]([^\'\"]+)[\'\"]/', $line, $m) === 1) {
					$vars[$m[1]] = $m[2];
				}
				if (preg_match('/\$([A-Za-z_]\w*)->addColumn\(\s*[\'\"]([^\'\"]+)[\'\"]/', $line, $m) !== 1) {
					continue;
				}
				[$var, $column] = [$m[1], $m[2]];
				$isQuantity = preg_match('/(^|_)qty($|_)/', $column) === 1
					|| in_array($column, ['target_stock', 'reorder_level'], true);
				if (!$isQuantity || !isset($vars[$var])) {
					continue;
				}
				$table = $vars[$var];
				$out[$table] ??= [];
				if (!in_array($column, $out[$table], true)) {
					$out[$table][] = $column;
				}
			}
		}
		return $this->canonicalColumnMap($out);
	}

	/**
	 * @param array<string, list<string>> $map
	 * @return array<string, list<string>>
	 */
	private function canonicalColumnMap(array $map): array
	{
		ksort($map);
		foreach ($map as &$columns) {
			sort($columns);
		}
		unset($columns);
		return $map;
	}
}
