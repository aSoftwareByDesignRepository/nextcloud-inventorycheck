<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\AppInfo;

use OCA\InventoryCheck\Capabilities;
use OCA\InventoryCheck\Listener\GroupDeletedListener;
use OCA\InventoryCheck\Listener\UserDeletedListener;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use OCA\InventoryCheck\Command\RebuildBalancesCommand;
use OCA\InventoryCheck\Db\BalanceMapper;
use OCA\InventoryCheck\Db\CycleCampaignMapper;
use OCA\InventoryCheck\Db\CycleLineMapper;
use OCA\InventoryCheck\Db\ItemMapper;
use OCA\InventoryCheck\Db\LicenseStateMapper;
use OCA\InventoryCheck\Db\LocationFavouriteMapper;
use OCA\InventoryCheck\Db\LocationMapper;
use OCA\InventoryCheck\Db\MobileSeatMapper;
use OCA\InventoryCheck\Db\MovementMapper;
use OCA\InventoryCheck\Db\NotifyLogMapper;
use OCA\InventoryCheck\Db\ScanDeviceMapper;
use OCA\InventoryCheck\Middleware\AppAccessMiddleware;
use OCA\InventoryCheck\Middleware\LendingEnabledMiddleware;
use OCA\InventoryCheck\Notification\Notifier;
use OCA\InventoryCheck\Public\StockIssueFacade;
use OCA\InventoryCheck\Repair\BackupBeforeUpdate;
use OCA\InventoryCheck\Repair\EnsureAgentTables;
use OCA\InventoryCheck\Repair\EnsureInventoryCheckSchema;
use OCA\InventoryCheck\Repair\ScrubStaleAclSubjects;
use OCA\InventoryCheck\Repair\UninstallAgentTables;
use OCA\InventoryCheck\Repair\UninstallDropTables;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\BalanceService;
use OCA\InventoryCheck\Service\Clock;
use OCA\InventoryCheck\Service\CsvExportService;
use OCA\InventoryCheck\Service\CsvImportService;
use OCA\InventoryCheck\Service\CycleCountService;
use OCA\InventoryCheck\Service\DevicePairingService;
use OCA\InventoryCheck\Service\DirectoryOptionsService;
use OCA\InventoryCheck\Service\FlangeService;
use OCA\InventoryCheck\Service\InstanceBrandService;
use OCA\InventoryCheck\Service\ItemPhotoService;
use OCA\InventoryCheck\Service\ItemService;
use OCA\InventoryCheck\Service\LicenseService;
use OCA\InventoryCheck\Service\CustomFieldService;
use OCA\InventoryCheck\Service\LocationAclService;
use OCA\InventoryCheck\Service\LocationFavouriteService;
use OCA\InventoryCheck\Service\LocationService;
use OCA\InventoryCheck\Service\Lookup\OpenFactsProvider;
use OCA\InventoryCheck\Service\Lookup\UpcItemDbProvider;
use OCA\InventoryCheck\Service\LowStockNotifyService;
use OCA\InventoryCheck\Service\LowStockService;
use OCA\InventoryCheck\Service\MobileGateService;
use OCA\InventoryCheck\Service\ProductLookupService;
use OCA\InventoryCheck\Service\MovementEvidenceService;
use OCA\InventoryCheck\Service\MovementService;
use OCA\InventoryCheck\Service\ScanIdempotencyService;
use OCA\InventoryCheck\Service\QtyScaleService;
use OCA\InventoryCheck\Service\QtyScaleWriteGuard;
use OCA\InventoryCheck\Service\UpgradeBackupService;
use OCA\InventoryCheck\Support\NavGate;
use OCP\Activity\IManager as IActivityManager;
use OCP\App\IAppManager;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Lock\ILockingProvider;
use OCP\Notification\IManager as INotificationManager;
use OCA\InventoryCheck\Repair\VerifyDeployedTree;

// Bundled splitbrain/phpQRCode lives under lib/Vendor. Nextcloud only autoloads
// OCA\* classes, so the app must load its own composer autoloader — otherwise
// every label route (LabelSvg::forItem/forLocation) fatals at runtime while
// tests stay green because tests/bootstrap.php requires vendor/autoload.php.
//
// CRITICAL: composer's autoload.php registers itself *prepended*. When the
// vendor tree was installed with dev dependencies (nextcloud/ocp stubs), a
// prepended loader would shadow the server's real OCP interfaces and break
// the entire instance. Re-register appended so Nextcloud's own autoloader
// always wins for OCP\*/OC\* while splitbrain\phpQRCode still resolves here.
$inventorycheckAutoload = __DIR__ . '/../../vendor/autoload.php';
if (!class_exists(\splitbrain\phpQRCode\QRCode::class, false) && is_file($inventorycheckAutoload)) {
	$inventorycheckLoader = require $inventorycheckAutoload;
	if ($inventorycheckLoader instanceof \Composer\Autoload\ClassLoader) {
		$inventorycheckLoader->unregister();
		$inventorycheckLoader->register(false);
	}
	unset($inventorycheckLoader);
}
unset($inventorycheckAutoload);
// Fallback for production installs where dev-vendor/ is not shipped: map the
// vendored prefix straight onto lib/Vendor (appended — never shadows OCP/OC).
spl_autoload_register(static function (string $class): void {
	$prefix = 'splitbrain\\phpQRCode\\';
	if (str_starts_with($class, $prefix)) {
		$file = __DIR__ . '/../Vendor/splitbrain/phpQRCode/'
			. str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($file)) {
			require_once $file;
		}
	}
}, true, false);

class Application extends App implements IBootstrap
{
	public const APP_ID = 'inventorycheck';

	public function __construct(array $urlParams = [])
	{
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void
	{
		$context->registerCapability(Capabilities::class);
		$context->registerService(VerifyDeployedTree::class, function ($c): VerifyDeployedTree {
			return new VerifyDeployedTree();
		});
		$context->registerService(QtyScaleWriteGuard::class, static fn ($c): QtyScaleWriteGuard => new QtyScaleWriteGuard(
			$c->get(ILockingProvider::class),
			$c->get(IDBConnection::class),
			$c->get(IConfig::class),
		));
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, GroupDeletedListener::class);
		$context->registerService(LocationMapper::class, static fn ($c) => new LocationMapper($c->get(IDBConnection::class)));
		$context->registerService(ItemMapper::class, static fn ($c) => new ItemMapper($c->get(IDBConnection::class)));
		$context->registerService(BalanceMapper::class, static fn ($c) => new BalanceMapper($c->get(IDBConnection::class)));
		$context->registerService(MovementMapper::class, static fn ($c) => new MovementMapper($c->get(IDBConnection::class)));
		$context->registerService(LicenseStateMapper::class, static fn ($c) => new LicenseStateMapper($c->get(IDBConnection::class)));
		$context->registerService(MobileSeatMapper::class, static fn ($c) => new MobileSeatMapper($c->get(IDBConnection::class)));
		$context->registerService(ScanDeviceMapper::class, static fn ($c) => new ScanDeviceMapper($c->get(IDBConnection::class)));
		$context->registerService(NotifyLogMapper::class, static fn ($c) => new NotifyLogMapper($c->get(IDBConnection::class)));
		$context->registerService(CycleCampaignMapper::class, static fn ($c) => new CycleCampaignMapper($c->get(IDBConnection::class)));
		$context->registerService(CycleLineMapper::class, static fn ($c) => new CycleLineMapper($c->get(IDBConnection::class)));
		$context->registerService(LocationFavouriteMapper::class, static fn ($c) => new LocationFavouriteMapper($c->get(IDBConnection::class)));
		$context->registerService(\OCA\InventoryCheck\Db\ItemFieldMapper::class, static fn ($c) => new \OCA\InventoryCheck\Db\ItemFieldMapper($c->get(IDBConnection::class)));
		$context->registerService(\OCA\InventoryCheck\Db\ItemFieldValueMapper::class, static fn ($c) => new \OCA\InventoryCheck\Db\ItemFieldValueMapper($c->get(IDBConnection::class)));
		$context->registerService(\OCA\InventoryCheck\Db\PersonMapper::class, static fn ($c) => new \OCA\InventoryCheck\Db\PersonMapper($c->get(IDBConnection::class)));
		$context->registerService(\OCA\InventoryCheck\Db\LoanMapper::class, static fn ($c) => new \OCA\InventoryCheck\Db\LoanMapper($c->get(IDBConnection::class)));

		$context->registerService(Clock::class, static fn () => new Clock());

		$context->registerService(AccessControlService::class, static function ($c): AccessControlService {
			return new AccessControlService(
				$c->get(IConfig::class),
				$c->get(IGroupManager::class),
				$c->get(IUserSession::class),
				$c->get(IUserManager::class),
			);
		});
		$context->registerService(DirectoryOptionsService::class, static function ($c): DirectoryOptionsService {
			return new DirectoryOptionsService(
				$c->get(IUserManager::class),
				$c->get(IGroupManager::class),
			);
		});
		$context->registerService(LocationAclService::class, static function ($c): LocationAclService {
			return new LocationAclService(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(AccessControlService::class),
				$c->get(IGroupManager::class),
				$c->get(IUserManager::class),
				$c->get(LocationMapper::class),
				$c->get(ScanDeviceMapper::class),
			);
		});
		$context->registerService(QtyScaleService::class, static function ($c): QtyScaleService {
			return new QtyScaleService(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(ILockingProvider::class),
			);
		});
		$context->registerService(LocationService::class, static function ($c): LocationService {
			return new LocationService(
				$c->get(IDBConnection::class),
				$c->get(LocationMapper::class),
				$c->get(AccessControlService::class),
				$c->get(Clock::class),
				$c->get(LocationAclService::class),
				$c->get(CycleCampaignMapper::class),
				$c->get(ItemMapper::class),
				$c->get(ILockingProvider::class),
				$c->get(LocationFavouriteMapper::class),
			);
		});
		$context->registerService(ItemService::class, static function ($c): ItemService {
			return new ItemService(
				$c->get(IDBConnection::class),
				$c->get(ItemMapper::class),
				$c->get(BalanceMapper::class),
				$c->get(AccessControlService::class),
				$c->get(Clock::class),
				$c->get(ILockingProvider::class),
				$c->get(LocationAclService::class),
				$c->get(IConfig::class),
				$c->get(CycleLineMapper::class),
				$c->get(LocationMapper::class),
				$c->get(ItemPhotoService::class),
				$c->get(\OCA\InventoryCheck\Service\RestockConfig::class),
				$c->get(\OCA\InventoryCheck\Db\LotMapper::class),
				$c->get(\OCA\InventoryCheck\Db\SupplierMapper::class),
				$c->get(CustomFieldService::class),
			);
		});
		$context->registerService(CustomFieldService::class, static function ($c): CustomFieldService {
			return new CustomFieldService(
				$c->get(AccessControlService::class),
				$c->get(\OCA\InventoryCheck\Db\ItemFieldMapper::class),
				$c->get(\OCA\InventoryCheck\Db\ItemFieldValueMapper::class),
				$c->get(Clock::class),
			);
		});
		$context->registerService(BalanceService::class, static function ($c): BalanceService {
			return new BalanceService(
				$c->get(BalanceMapper::class),
				$c->get(LocationAclService::class),
			);
		});
		// F2 Wave A: custody/lending. LoanService borrows MovementService's
		// txn — the loan insert/CAS runs inside the same commit as the
		// balance + movement + journal row.
		$context->registerService(\OCA\InventoryCheck\Service\PersonService::class, static function ($c): \OCA\InventoryCheck\Service\PersonService {
			return new \OCA\InventoryCheck\Service\PersonService(
				$c->get(\OCA\InventoryCheck\Db\PersonMapper::class),
				$c->get(\OCA\InventoryCheck\Db\LoanMapper::class),
				$c->get(IUserManager::class),
				$c->get(AccessControlService::class),
				$c->get(Clock::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Service\LoanService::class, static function ($c): \OCA\InventoryCheck\Service\LoanService {
			return new \OCA\InventoryCheck\Service\LoanService(
				$c->get(\OCA\InventoryCheck\Db\LoanMapper::class),
				$c->get(\OCA\InventoryCheck\Db\PersonMapper::class),
				$c->get(ItemMapper::class),
				$c->get(LocationMapper::class),
				$c->get(LocationAclService::class),
				$c->get(MovementService::class),
				$c->get(AccessControlService::class),
				$c->get(Clock::class),
				$c->get(\Psr\Log\LoggerInterface::class),
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Service\LoanDueNotifyService::class, static function ($c): \OCA\InventoryCheck\Service\LoanDueNotifyService {
			return new \OCA\InventoryCheck\Service\LoanDueNotifyService(
				$c->get(\OCA\InventoryCheck\Db\LoanMapper::class),
				$c->get(\OCA\InventoryCheck\Db\PersonMapper::class),
				$c->get(ItemMapper::class),
				$c->get(NotifyLogMapper::class),
				$c->get(AccessControlService::class),
				$c->get(INotificationManager::class),
				$c->get(IURLGenerator::class),
				$c->get(Clock::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		// LowStockNotifyService never depends on MovementService — resolving it
		// first here keeps the graph acyclic while still letting MovementService
		// fire a best-effort notify after each ledger commit.
		$context->registerService(LowStockNotifyService::class, static function ($c): LowStockNotifyService {
			return new LowStockNotifyService(
				$c->get(ItemMapper::class),
				$c->get(BalanceMapper::class),
				$c->get(NotifyLogMapper::class),
				$c->get(AccessControlService::class),
				$c->get(Clock::class),
				$c->get(IConfig::class),
				$c->get(IGroupManager::class),
				$c->get(IUserManager::class),
				$c->get(INotificationManager::class),
				$c->get(IActivityManager::class),
				$c->get(IURLGenerator::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(MovementService::class, static function ($c): MovementService {
			return new MovementService(
				$c->get(IDBConnection::class),
				$c->get(MovementMapper::class),
				$c->get(BalanceMapper::class),
				$c->get(ItemMapper::class),
				$c->get(LocationMapper::class),
				$c->get(AccessControlService::class),
				$c->get(Clock::class),
				$c->get(LocationAclService::class),
				$c->get(IConfig::class),
				$c->get(LowStockNotifyService::class),
				$c->get(\OCA\InventoryCheck\Db\LotMapper::class),
				$c->get(\OCA\InventoryCheck\Service\OrderSheetService::class),
				$c->get(\OCA\InventoryCheck\Service\WebhookService::class),
				$c->get(\OCA\InventoryCheck\Service\JournalService::class),
				$c->get(QtyScaleWriteGuard::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Db\JournalEntryMapper::class, static fn ($c) => new \OCA\InventoryCheck\Db\JournalEntryMapper($c->get(IDBConnection::class)));
		$context->registerService(\OCA\InventoryCheck\Service\JournalService::class, static function ($c): \OCA\InventoryCheck\Service\JournalService {
			return new \OCA\InventoryCheck\Service\JournalService(
				$c->get(\OCA\InventoryCheck\Db\JournalEntryMapper::class),
				$c->get(\OCA\InventoryCheck\Db\MovementMapper::class),
				$c->get(ILockingProvider::class),
				$c->get(Clock::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(ScanIdempotencyService::class, static function ($c): ScanIdempotencyService {
			return new ScanIdempotencyService(
				$c->get(IDBConnection::class),
				$c->get(Clock::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Db\LotMapper::class, static fn ($c) => new \OCA\InventoryCheck\Db\LotMapper($c->get(IDBConnection::class)));
		$context->registerService(\OCA\InventoryCheck\Service\RestockConfig::class, static fn ($c) => new \OCA\InventoryCheck\Service\RestockConfig($c->get(IConfig::class)));
		$context->registerService(\OCA\InventoryCheck\Service\LotRecallService::class, static function ($c): \OCA\InventoryCheck\Service\LotRecallService {
			return new \OCA\InventoryCheck\Service\LotRecallService(
				$c->get(\OCA\InventoryCheck\Db\LotMapper::class),
				$c->get(MovementMapper::class),
				$c->get(ItemMapper::class),
				$c->get(LocationMapper::class),
				$c->get(BalanceMapper::class),
				$c->get(LocationAclService::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Db\OrderSheetMapper::class, static fn ($c) => new \OCA\InventoryCheck\Db\OrderSheetMapper($c->get(IDBConnection::class)));
		$context->registerService(\OCA\InventoryCheck\Db\OrderSheetLineMapper::class, static fn ($c) => new \OCA\InventoryCheck\Db\OrderSheetLineMapper($c->get(IDBConnection::class)));
		$context->registerService(\OCA\InventoryCheck\Db\SupplierMapper::class, static fn ($c) => new \OCA\InventoryCheck\Db\SupplierMapper($c->get(IDBConnection::class)));
		$context->registerService(\OCA\InventoryCheck\Service\OrderSheetService::class, static function ($c): \OCA\InventoryCheck\Service\OrderSheetService {
			return new \OCA\InventoryCheck\Service\OrderSheetService(
				$c->get(IDBConnection::class),
				$c->get(\OCA\InventoryCheck\Db\OrderSheetMapper::class),
				$c->get(\OCA\InventoryCheck\Db\OrderSheetLineMapper::class),
				$c->get(ItemMapper::class),
				$c->get(\OCA\InventoryCheck\Db\SupplierMapper::class),
				$c->get(AccessControlService::class),
				$c->get(\OCA\InventoryCheck\Service\RestockConfig::class),
				$c->get(Clock::class),
				$c->get(IConfig::class),
				$c->get(\OCP\Mail\IMailer::class),
				$c->get(\OCP\IUserManager::class),
				$c->get(\Psr\Log\LoggerInterface::class),
				$c->get(MovementMapper::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Service\RestockDigestService::class, static function ($c): \OCA\InventoryCheck\Service\RestockDigestService {
			return new \OCA\InventoryCheck\Service\RestockDigestService(
				$c->get(\OCP\Notification\IManager::class),
				$c->get(\OCP\Activity\IManager::class),
				$c->get(LowStockService::class),
				$c->get(AccessControlService::class),
				$c->get(\OCP\IUserManager::class),
				$c->get(\OCP\IURLGenerator::class),
				$c->get(IConfig::class),
				$c->get(\OCA\InventoryCheck\Service\RestockConfig::class),
				$c->get(Clock::class),
				$c->get(\Psr\Log\LoggerInterface::class),
				$c->get(\OCA\InventoryCheck\Db\LotMapper::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Service\KitService::class, static function ($c): \OCA\InventoryCheck\Service\KitService {
			return new \OCA\InventoryCheck\Service\KitService($c->get(IDBConnection::class), $c->get(ItemMapper::class), $c->get(MovementService::class), $c->get(AccessControlService::class), $c->get(IConfig::class));
		});
		$context->registerDashboardWidget(\OCA\InventoryCheck\Dashboard\LowStockWidget::class);
		$context->registerService(\OCA\InventoryCheck\Service\WebhookService::class, static function ($c): \OCA\InventoryCheck\Service\WebhookService {
			return new \OCA\InventoryCheck\Service\WebhookService(
				$c->get(\OCP\Http\Client\IClientService::class),
				$c->get(IConfig::class),
				$c->get(\Psr\Log\LoggerInterface::class),
				$c->get(\OCA\InventoryCheck\Db\LotMapper::class),
			);
		});
		$context->registerService(LowStockService::class, static function ($c): LowStockService {
			return new LowStockService(
				$c->get(ItemMapper::class),
				$c->get(BalanceMapper::class),
				$c->get(IConfig::class),
				$c->get(LocationAclService::class),
				$c->get(AccessControlService::class),
				$c->get(\OCA\InventoryCheck\Service\RestockConfig::class),
				$c->get(MovementMapper::class),
				$c->get(Clock::class),
			);
		});
		$context->registerService(LicenseService::class, static function ($c): LicenseService {
			return new LicenseService(
				$c->get(IDBConnection::class),
				$c->get(LicenseStateMapper::class),
				$c->get(MobileSeatMapper::class),
				$c->get(ScanDeviceMapper::class),
				$c->get(Clock::class),
				$c->get(IUserManager::class),
				$c->get(ILockingProvider::class),
				$c->get(IConfig::class),
			);
		});
		$context->registerService(DevicePairingService::class, static function ($c): DevicePairingService {
			return new DevicePairingService(
				$c->get(LicenseService::class),
				$c->get(ScanDeviceMapper::class),
				$c->get(Clock::class),
				$c->get(IConfig::class),
				$c->get(ILockingProvider::class),
				$c->get(IRequest::class),
			);
		});
		$context->registerService(UserDeletedListener::class, static function ($c): UserDeletedListener {
			return new UserDeletedListener(
				$c->get(AccessControlService::class),
				$c->get(LicenseService::class),
				$c->get(LocationFavouriteMapper::class),
				$c->get(LocationAclService::class),
				$c->get(\OCA\InventoryCheck\Db\PersonMapper::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(GroupDeletedListener::class, static function ($c): GroupDeletedListener {
			return new GroupDeletedListener(
				$c->get(AccessControlService::class),
				$c->get(LocationAclService::class),
			);
		});
		$context->registerService(MobileGateService::class, static function ($c): MobileGateService {
			return new MobileGateService(
				$c->get(LicenseService::class),
				$c->get(AccessControlService::class),
				$c->get(Clock::class),
				$c->get(IConfig::class),
				$c->get(LocationAclService::class),
				$c->get(ProductLookupService::class),
				$c->get(\OCA\InventoryCheck\Service\LendingGate::class),
			);
		});
		$context->registerService(ProductLookupService::class, static function ($c): ProductLookupService {
			$http = $c->get(\OCP\Http\Client\IClientService::class);
			return new ProductLookupService(
				[
					new OpenFactsProvider($http, 'openfoodfacts', 'https://world.openfoodfacts.org', 'Open Food Facts'),
					new OpenFactsProvider($http, 'openbeautyfacts', 'https://world.openbeautyfacts.org', 'Open Beauty Facts'),
					new OpenFactsProvider($http, 'openpetfoodfacts', 'https://world.openpetfoodfacts.org', 'Open Pet Food Facts'),
					new OpenFactsProvider($http, 'openproductsfacts', 'https://world.openproductsfacts.org', 'Open Products Facts'),
					new UpcItemDbProvider($http),
				],
				$c->get(\OCP\ICacheFactory::class),
				$c->get(IConfig::class),
				$c->get(IDBConnection::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(\OCA\InventoryCheck\Service\ReportService::class, static function ($c): \OCA\InventoryCheck\Service\ReportService {
			return new \OCA\InventoryCheck\Service\ReportService(
				$c->get(ItemMapper::class),
				$c->get(BalanceMapper::class),
				$c->get(MovementMapper::class),
				$c->get(\OCA\InventoryCheck\Db\LocationMapper::class),
				$c->get(\OCA\InventoryCheck\Service\Clock::class),
			);
		});
		$context->registerService(CsvExportService::class, static function ($c): CsvExportService {
			return new CsvExportService(
				$c->get(ItemMapper::class),
				$c->get(LocationMapper::class),
				$c->get(BalanceMapper::class),
				$c->get(MovementMapper::class),
				$c->get(AccessControlService::class),
				$c->get(IConfig::class),
				$c->get(\OCA\InventoryCheck\Service\ReportService::class),
				$c->get(CustomFieldService::class),
			);
		});
		$context->registerService(CsvImportService::class, static function ($c): CsvImportService {
			return new CsvImportService(
				$c->get(IDBConnection::class),
				$c->get(ItemMapper::class),
				$c->get(LocationMapper::class),
				$c->get(MovementService::class),
				$c->get(AccessControlService::class),
				$c->get(Clock::class),
				$c->get(ILockingProvider::class),
				$c->get(IConfig::class),
				$c->get(CycleLineMapper::class),
				$c->get(IFactory::class)->get(Application::APP_ID),
				$c->get(CustomFieldService::class),
			);
		});
		$context->registerService(ItemPhotoService::class, static function ($c): ItemPhotoService {
			return new ItemPhotoService(
				$c->get(IDBConnection::class),
				$c->get(IAppDataFactory::class)->get(Application::APP_ID),
				$c->get(ItemMapper::class),
				$c->get(AccessControlService::class),
				$c->get(Clock::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(MovementEvidenceService::class, static function ($c): MovementEvidenceService {
			return new MovementEvidenceService(
				$c->get(IDBConnection::class),
				$c->get(IAppDataFactory::class)->get(Application::APP_ID),
				$c->get(MovementMapper::class),
				$c->get(AccessControlService::class),
				$c->get(LocationAclService::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Service\LoanEvidenceService::class, static function ($c): \OCA\InventoryCheck\Service\LoanEvidenceService {
			return new \OCA\InventoryCheck\Service\LoanEvidenceService(
				$c->get(IDBConnection::class),
				$c->get(IAppDataFactory::class)->get(Application::APP_ID),
				$c->get(\OCA\InventoryCheck\Db\LoanMapper::class),
				$c->get(AccessControlService::class),
				$c->get(LocationAclService::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		// F2 Wave C: requests + reservations + member tokens.
		$context->registerService(\OCA\InventoryCheck\Service\MemberTokenService::class, static function ($c): \OCA\InventoryCheck\Service\MemberTokenService {
			return new \OCA\InventoryCheck\Service\MemberTokenService(
				$c->get(\OCA\InventoryCheck\Db\MemberTokenMapper::class),
				$c->get(\OCA\InventoryCheck\Db\PersonMapper::class),
				$c->get(AccessControlService::class),
				$c->get(\OCA\InventoryCheck\Service\Clock::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Service\ReservationService::class, static function ($c): \OCA\InventoryCheck\Service\ReservationService {
			return new \OCA\InventoryCheck\Service\ReservationService(
				$c->get(\OCA\InventoryCheck\Db\ReservationMapper::class),
				$c->get(\OCA\InventoryCheck\Db\ItemMapper::class),
				$c->get(\OCA\InventoryCheck\Db\LocationMapper::class),
				$c->get(\OCA\InventoryCheck\Db\BalanceMapper::class),
				$c->get(AccessControlService::class),
				$c->get(LocationAclService::class),
				$c->get(\OCA\InventoryCheck\Db\PersonMapper::class),
				$c->get(\OCA\InventoryCheck\Service\LoanService::class),
				$c->get(\OCA\InventoryCheck\Service\Clock::class),
				$c->get(\OCP\IConfig::class),
				$c->get(QtyScaleWriteGuard::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Service\LoanRequestService::class, static function ($c): \OCA\InventoryCheck\Service\LoanRequestService {
			return new \OCA\InventoryCheck\Service\LoanRequestService(
				$c->get(\OCA\InventoryCheck\Db\LoanRequestMapper::class),
				$c->get(\OCA\InventoryCheck\Db\ItemMapper::class),
				$c->get(\OCA\InventoryCheck\Db\PersonMapper::class),
				$c->get(AccessControlService::class),
				$c->get(\OCA\InventoryCheck\Service\LoanService::class),
				$c->get(\OCA\InventoryCheck\Service\Clock::class),
				$c->get(\OCP\IConfig::class),
			);
		});
		$context->registerService(CycleCountService::class, static function ($c): CycleCountService {
			return new CycleCountService(
				$c->get(IDBConnection::class),
				$c->get(CycleCampaignMapper::class),
				$c->get(CycleLineMapper::class),
				$c->get(LocationMapper::class),
				$c->get(ItemMapper::class),
				$c->get(BalanceMapper::class),
				$c->get(MovementService::class),
				$c->get(AccessControlService::class),
				$c->get(Clock::class),
				$c->get(LocationAclService::class),
			);
		});
		$context->registerService(LocationFavouriteService::class, static function ($c): LocationFavouriteService {
			return new LocationFavouriteService(
				$c->get(IDBConnection::class),
				$c->get(LocationFavouriteMapper::class),
				$c->get(LocationMapper::class),
				$c->get(Clock::class),
				$c->get(LocationAclService::class),
			);
		});
		$context->registerService(StockIssueFacade::class, static function ($c): StockIssueFacade {
			return new StockIssueFacade(
				$c->get(IDBConnection::class),
				$c->get(MovementService::class),
				$c->get(MovementMapper::class),
				$c->get(ItemMapper::class),
				$c->get(LocationMapper::class),
				$c->get(IConfig::class),
				$c->get(QtyScaleWriteGuard::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Db\InvoicePushMapper::class, static fn ($c) => new \OCA\InventoryCheck\Db\InvoicePushMapper($c->get(IDBConnection::class)));

		$context->registerService(\OCA\InventoryCheck\Service\InvoicePushService::class, static function ($c): \OCA\InventoryCheck\Service\InvoicePushService {
			return new \OCA\InventoryCheck\Service\InvoicePushService(
				$c->get(IAppManager::class),
				$c->get(\OCA\InventoryCheck\Db\InvoicePushMapper::class),
				$c->get(Clock::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(FlangeService::class, static function ($c): FlangeService {
			return new FlangeService(
				$c->get(IConfig::class),
				$c->get(IAppManager::class),
				$c->get(LocationMapper::class),
				$c->get(AccessControlService::class),
				$c->get(StockIssueFacade::class),
				$c->get(\OCA\InventoryCheck\Service\InvoicePushService::class),
				$c->get(ItemMapper::class),
			);
		});

		$context->registerService(EnsureInventoryCheckSchema::class, static function ($c): EnsureInventoryCheckSchema {
			return new EnsureInventoryCheckSchema($c->get(IDBConnection::class), $c->get(IConfig::class));
		});
		$context->registerService(EnsureAgentTables::class, static function ($c): EnsureAgentTables {
			return new EnsureAgentTables($c->get(IDBConnection::class));
		});
		$context->registerService(UninstallAgentTables::class, static function ($c): UninstallAgentTables {
			return new UninstallAgentTables($c->get(IDBConnection::class));
		});
		$context->registerService(ScrubStaleAclSubjects::class, static function ($c): ScrubStaleAclSubjects {
			return new ScrubStaleAclSubjects(
				$c->get(IDBConnection::class),
				$c->get(IUserManager::class),
				$c->get(IGroupManager::class),
				$c->get(IConfig::class),
			);
		});
		$context->registerService(UninstallDropTables::class, static function ($c): UninstallDropTables {
			return new UninstallDropTables(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(IRootFolder::class),
			);
		});
		$context->registerService(UpgradeBackupService::class, function ($c): UpgradeBackupService {
			return new UpgradeBackupService(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(IRootFolder::class),
				$c->get(IAppManager::class),
				$c->get(ILockingProvider::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(BackupBeforeUpdate::class, function ($c): BackupBeforeUpdate {
			return new BackupBeforeUpdate(
				$c->get(UpgradeBackupService::class),
			);
		});

		// ── Config & data transfer (test → production) ──────────────────
		$context->registerService(\OCA\InventoryCheck\ConfigTransfer\TransferManifest::class, fn () => new \OCA\InventoryCheck\ConfigTransfer\TransferManifest());
		$context->registerService(\OCA\InventoryCheck\ConfigTransfer\TransferHooks::class, function ($c): \OCA\InventoryCheck\ConfigTransfer\TransferHooks {
			return new \OCA\InventoryCheck\ConfigTransfer\TransferHooks(
				$c->get(AccessControlService::class),
				$c->get(\OCA\InventoryCheck\Service\RestockConfig::class),
				$c->get(ProductLookupService::class),
				$c->get(UpgradeBackupService::class),
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(IUserManager::class),
				$c->get(IGroupManager::class),
				$c->get(\Psr\Log\LoggerInterface::class),
				$c->get(\OCA\InventoryCheck\Db\LoanMapper::class),
				$c->get(\OCA\InventoryCheck\Db\LoanRequestMapper::class),
				$c->get(\OCA\InventoryCheck\Db\ReservationMapper::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\ConfigTransfer\TransferPendingStore::class, fn ($c) => new \OCA\InventoryCheck\ConfigTransfer\TransferPendingStore($c->get(IRootFolder::class), $c->get(IConfig::class), 'inventorycheck',
			$c->get(\Psr\Log\LoggerInterface::class),
		));
		$context->registerService(\OCA\InventoryCheck\ConfigTransfer\TransferReceiptStore::class, fn ($c) => new \OCA\InventoryCheck\ConfigTransfer\TransferReceiptStore($c->get(IConfig::class), 'inventorycheck'));
		$context->registerService(\OCA\InventoryCheck\ConfigTransfer\TransferService::class, function ($c): \OCA\InventoryCheck\ConfigTransfer\TransferService {
			return new \OCA\InventoryCheck\ConfigTransfer\TransferService(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(IUserManager::class),
				$c->get(IGroupManager::class),
				$c->get(IRootFolder::class),
				$c->get(IAppManager::class),
				$c->get(ILockingProvider::class),
				$c->get(\OCP\IURLGenerator::class),
				$c->get(\Psr\Log\LoggerInterface::class),
				$c->get(\OCA\InventoryCheck\ConfigTransfer\TransferManifest::class),
				$c->get(\OCA\InventoryCheck\ConfigTransfer\TransferHooks::class),
				$c->get(\OCA\InventoryCheck\ConfigTransfer\TransferPendingStore::class),
				$c->get(\OCA\InventoryCheck\ConfigTransfer\TransferReceiptStore::class),
				'inventorycheck',
				$c->get(\OCP\IAppConfig::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\BackgroundJob\TransferApplyJob::class, function ($c): \OCA\InventoryCheck\BackgroundJob\TransferApplyJob {
			return new \OCA\InventoryCheck\BackgroundJob\TransferApplyJob(
				$c->get(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->get(\OCA\InventoryCheck\ConfigTransfer\TransferService::class),
				$c->get(ILockingProvider::class),
				$c->get(\OCP\BackgroundJob\IJobList::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\InventoryCheck\Controller\TransferApiController::class, function ($c): \OCA\InventoryCheck\Controller\TransferApiController {
			return new \OCA\InventoryCheck\Controller\TransferApiController(
				'inventorycheck',
				$c->get(\OCP\IRequest::class),
				$c->get(\OCA\InventoryCheck\ConfigTransfer\TransferHooks::class),
				$c->get(\OCA\InventoryCheck\ConfigTransfer\TransferService::class),
				$c->get(\OCP\BackgroundJob\IJobList::class),
				$c->get(\OCP\Security\Bruteforce\IThrottler::class),
				$c->get(\OCP\IGroupManager::class),
				$c->get(\OCP\IUserSession::class),
				$c->get(\OCP\L10N\IFactory::class),
			);
		});

		$context->registerService(RebuildBalancesCommand::class, static function ($c): RebuildBalancesCommand {
			return new RebuildBalancesCommand(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(MovementMapper::class),
				$c->get(BalanceMapper::class),
				$c->get(QtyScaleWriteGuard::class),
			);
		});

		$context->registerService(InstanceBrandService::class, static function ($c): InstanceBrandService {
			return new InstanceBrandService($c->get(IConfig::class));
		});
		$context->registerService(AppAccessMiddleware::class, static function ($c): AppAccessMiddleware {
			return new AppAccessMiddleware(
				$c->get(IUserSession::class),
				$c->get(AccessControlService::class),
				$c->get(IRequest::class),
				$c->get(IURLGenerator::class),
				$c->get(IFactory::class),
				$c->get(IConfig::class),
				$c->get(\Psr\Log\LoggerInterface::class),
				$c->get(QtyScaleWriteGuard::class),
				$c->get(InstanceBrandService::class),
			);
		});
		$context->registerMiddleware(AppAccessMiddleware::class);

		$context->registerService(LendingEnabledMiddleware::class, static function ($c): LendingEnabledMiddleware {
			return new LendingEnabledMiddleware(
				$c->get(\OCA\InventoryCheck\Service\LendingGate::class),
			);
		});
		$context->registerMiddleware(LendingEnabledMiddleware::class);

		// _shared/agent-auth pack — scoped AI-agent tokens (suite MCP contract)
		$context->registerService(\OCA\InventoryCheck\Agent\AgentManifest::class, function ($c) {
			return new \OCA\InventoryCheck\Agent\AgentManifest(
				'inventorycheck',
				\dirname(__DIR__, 2) . '/appinfo/agent-manifest.json'
			);
		});
		$context->registerService(\OCA\InventoryCheck\Agent\AgentSeatGate::class, function ($c) {
			return new \OCA\InventoryCheck\Agent\InventoryCheckAgentSeatGate(
				$c->query(MobileGateService::class)
			);
		});
		$context->registerService(\OCA\InventoryCheck\Agent\AgentAccessGate::class, function ($c) {
			return new \OCA\InventoryCheck\Agent\InventoryCheckAgentAccessGate(
				$c->query(AccessControlService::class)
			);
		});
		$context->registerService(\OCA\InventoryCheck\Middleware\AgentAuthMiddleware::class, function ($c) {
			return new \OCA\InventoryCheck\Middleware\AgentAuthMiddleware(
				$c->query(\OCP\IRequest::class),
				$c->query(\OCA\InventoryCheck\Agent\AgentContext::class),
				$c->query(\OCA\InventoryCheck\Agent\AgentTokenService::class),
				$c->query(\OCA\InventoryCheck\Agent\AgentManifest::class),
				$c->query(\OCA\InventoryCheck\Agent\AgentSeatGate::class),
				$c->query(\OCA\InventoryCheck\Agent\AgentAuditMapper::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				'inventorycheck',
				$c->query(\OCA\InventoryCheck\Agent\AgentWebhookDispatcher::class),
				$c->query(\OCA\InventoryCheck\Agent\AgentAccessGate::class),
				$c->query(\OCP\L10N\IFactory::class)
			);
		});
		$context->registerMiddleware(\OCA\InventoryCheck\Middleware\AgentAuthMiddleware::class);

		$context->registerEventListener(UserDeletedEvent::class, \OCA\InventoryCheck\Listener\AgentUserDeletedListener::class);

		$context->registerNotifierService(Notifier::class);
	}

	public function boot(IBootContext $context): void
	{
		$app = $context->getAppContainer();
		// Menu entry only for users with app access — a static <navigation>
		// entry would advertise the app to users the door denies.
		NavGate::register(
			$app,
			'inventorycheck.page.dashboard',
			'app.svg',
			'InventoryCheck',
			20,
			static fn(string $uid): bool => $app->get(AccessControlService::class)->canUseApp($uid),
		);
	}
}
