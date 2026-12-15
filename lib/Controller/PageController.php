<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Controller;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\LicenseService;
use OCA\InventoryCheck\Service\LocationAclService;
use OCA\InventoryCheck\Service\LocationScanPolicy;
use OCA\InventoryCheck\Service\LowStockService;
use OCA\InventoryCheck\Service\ProductLookupService;
use OCA\InventoryCheck\Service\LendingGate;
use OCA\InventoryCheck\Service\QtyScale;
use OCA\InventoryCheck\Service\ReasonCodes;
use OCA\InventoryCheck\Service\SettingsSectionCatalog;
use OCA\InventoryCheck\Support\RouteUrlTemplate;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Util;

class PageController extends Controller
{
	public function __construct(
		IRequest $request,
		private readonly AccessControlService $access,
		private readonly IUserSession $userSession,
		private readonly IURLGenerator $urlGenerator,
		private readonly IFactory $l10nFactory,
		private readonly IConfig $config,
		private readonly SettingsSectionCatalog $settingsSections,
		private readonly ProductLookupService $productLookup,
		private readonly LicenseService $license,
		private readonly \OCA\InventoryCheck\ConfigTransfer\TransferReceiptStore $transferReceipts,
		private readonly \OCA\InventoryCheck\Agent\AgentSettingsPayload $agentSettings,
		private readonly LendingGate $lendingGate,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function dashboard(): TemplateResponse
	{
		return $this->page(
			'dashboard',
			'Dashboard',
			'Receive, issue, and transfer stock — low stock and recent bookings below'
		);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function items(): TemplateResponse
	{
		return $this->page(
			'items',
			'Items',
			'Create SKUs, receive stock, then print or scan labels'
		);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function item(int $id): TemplateResponse
	{
		return $this->page(
			'item-detail',
			'Item',
			'Balances, receive or issue, and print the label',
			$id
		);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function locations(): TemplateResponse
	{
		return $this->page(
			'locations',
			'Locations',
			'Add warehouses and vans, star favourites, then book stock here'
		);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function location(int $id): TemplateResponse
	{
		return $this->page(
			'location-detail',
			'Location',
			'Stock here, favourites, and booking actions',
			$id
		);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function movements(): TemplateResponse
	{
		return $this->page(
			'movements',
			'Movements',
			'Every booking is listed here — filter, export, or reverse a mistake'
		);
	}

	/** F2: person registry — office+ only (custody is never a field surface). */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function people(): TemplateResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireOffice($uid);
		return $this->page(
			'people',
			'People',
			'Lending register — who has what, and when it is due back'
		);
	}

	/** F2: person detail — open loans, history, erasure. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function person(int $id): TemplateResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireOffice($uid);
		return $this->page(
			'person-detail',
			'Person',
			'Open loans and lending history',
			$id
		);
	}

	/** IV-REPORTS-SURFACE: office-only money surface (NN-01). */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function reports(): TemplateResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireOffice($uid);
		return $this->page(
			'reports',
			'Reports',
			'Estimated stock value, movement value, and untouched stock — estimates, not accounting'
		);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function stocktake(): TemplateResponse
	{
		return $this->page(
			'stocktake',
			'Stocktake',
			'Compare shelf quantities with system stock, then close to post adjustments'
		);
	}

	/**
	 * Location-first stocktake start — dedicated page (not a modal).
	 * Long searchable lists belong on a page per design-system chooser rules.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function stocktakeNew(): TemplateResponse
	{
		return $this->page(
			'stocktake-new',
			'New stocktake',
			'Tap a location below to start counting — favourites appear first'
		);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function stocktakeCampaign(int $id): TemplateResponse
	{
		return $this->page('stocktake', 'Stocktake', 'Cycle counts and Inventur campaigns', $id);
	}

	/**
	 * Legacy single-page settings URL — redirects to the default sub-page.
	 * Route name inventorycheck.page.settings is kept for bookmarks and cross-app links.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settings(): RedirectResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		$url = $this->urlGenerator->linkToRoute(
			'inventorycheck.page.settingsSection',
			['section' => SettingsSectionCatalog::DEFAULT_SECTION],
		);
		// In some PHPUnit contexts the route map is not populated, so linkToRoute() can return ''.
		// Fall back to the known settings URL structure so redirects are non-empty and deterministic.
		if ($url === '') {
			$url = $this->settingsSectionFallbackUrl(SettingsSectionCatalog::DEFAULT_SECTION);
		}
		return new RedirectResponse($url);
	}

	/**
	 * One settings sub-page per catalog section (design-system SETTINGS-PAGES-STANDARD).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settingsSection(string $section): Response
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		$section = strtolower(trim($section));
		if (!$this->settingsSections->isSection($section)) {
			return new NotFoundResponse();
		}

		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page(
			'settings',
			$this->settingsSections->label($l, $section),
			$this->settingsSections->help($l, $section),
			null,
			$section,
		);
	}

	/**
	 * Suite conveyor FM-02: attention items for this actor, deep links
	 * resolved server-side via linkToRoute (NN-I: never a raw href).
	 *
	 * @return list<array{kind:string,count:int,labelKey:string,severity:string,url:string,viewCount:int}>
	 */
	private function loadAttentionItems(string $userId): array
	{
		try {
			$facade = \OCP\Server::get(\OCA\InventoryCheck\Public\IvAttentionReadFacade::class);
			$items = $facade->itemsForActor($userId);
		} catch (\Throwable) {
			return [];
		}
		$out = [];
		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}
			$url = $this->resolveAttentionDeepLink((string)($item['deepLink'] ?? ''));
			if ($url === null) {
				continue;
			}
			$out[] = [
				'kind' => (string)($item['kind'] ?? ''),
				'count' => max(0, (int)($item['count'] ?? 0)),
				'labelKey' => (string)($item['labelKey'] ?? ''),
				'severity' => (string)($item['severity'] ?? 'info'),
				'url' => $url,
				'viewCount' => max(0, (int)($item['viewCount'] ?? 0)),
			];
		}
		return $out;
	}

	private function resolveAttentionDeepLink(string $deepLink): ?string
	{
		if (!preg_match('/^([a-z0-9_]+)\.([A-Za-z0-9_.-]+)(#[A-Za-z0-9_-]+)?$/', $deepLink, $m)) {
			return null;
		}
		$app = $m[1];
		$route = $m[2];
		$fragment = $m[3] ?? '';
		try {
			return $this->urlGenerator->linkToRoute($app . '.' . $route) . $fragment;
		} catch (\Throwable) {
			return null;
		}
	}

	private function page(
		string $pageId,
		string $titleKey,
		string $hintKey,
		?int $entityId = null,
		?string $settingsSection = null,
	): TemplateResponse {
		Util::addScript(Application::APP_ID, 'app');
		Util::addScript(Application::APP_ID, 'common/app-feedback');
		Util::addScript(Application::APP_ID, 'common/money-input');
		Util::addScript(Application::APP_ID, 'common/product-lookup');
		// Soft keyboard: keep focused notes/inputs above the IME on phones.
		Util::addScript(Application::APP_ID, 'common/keep-focused-visible');
		Util::addScript(Application::APP_ID, 'common/file-drop');

		Util::addStyle(Application::APP_ID, 'app');
		Util::addStyle(Application::APP_ID, 'common/file-drop');

		$l = $this->l10nFactory->get(Application::APP_ID);
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		$isAppAdmin = $this->access->isAppAdmin($uid);
		$isSystemAdmin = $this->access->isSystemAdmin($uid);
		$isOffice = $this->access->isOffice($uid);

		$settingsSectionUrls = [];
		$settingsSectionLabels = [];
		foreach (SettingsSectionCatalog::SECTIONS as $sectionId) {
			$settingsSectionUrls[$sectionId] = $this->urlGenerator->linkToRoute(
				'inventorycheck.page.settingsSection',
				['section' => $sectionId],
			);
			$settingsSectionLabels[$sectionId] = $this->settingsSections->navLabel($l, $sectionId);
		}

		$defaultSettingsUrl = $settingsSectionUrls[SettingsSectionCatalog::DEFAULT_SECTION]
			?? $this->urlGenerator->linkToRoute('inventorycheck.page.settings');

		$lendingEnabled = $this->lendingGate->isEnabled();
		$pages = [
				'dashboard' => $this->urlGenerator->linkToRoute('inventorycheck.page.dashboard'),
				'items' => $this->urlGenerator->linkToRoute('inventorycheck.page.items'),
				'locations' => $this->urlGenerator->linkToRoute('inventorycheck.page.locations'),
				'movements' => $this->urlGenerator->linkToRoute('inventorycheck.page.movements'),
				'reports' => $this->urlGenerator->linkToRoute('inventorycheck.page.reports'),
				'stocktake' => $this->urlGenerator->linkToRoute('inventorycheck.page.stocktake'),
				'stocktakeNew' => $this->urlGenerator->linkToRoute('inventorycheck.page.stocktakeNew'),
				'stocktakeCampaign' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.page.stocktakeCampaign'),
				'settings' => $defaultSettingsUrl,
			];
		if ($lendingEnabled) {
			$pages['people'] = $this->urlGenerator->linkToRoute('inventorycheck.page.people');
			$pages['personDetail'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.page.person');
		}

		$urls = [
			'pages' => $pages,
			'settingsSections' => $settingsSectionUrls,
			'api' => [
				'attentionTeacherDismiss' => $this->urlGenerator->linkToRoute('inventorycheck.page.dismissAttentionTeacher'),
				'items' => $this->urlGenerator->linkToRoute('inventorycheck.item.index'),
				'itemByCode' => $this->urlGenerator->linkToRoute('inventorycheck.item.byCode', ['code' => '__CODE__']),
				'itemLabel' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.item.label'),
				'itemLabelPrint' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.item.labelPrint'),
				'itemBulkLabels' => $this->urlGenerator->linkToRoute('inventorycheck.item.bulkLabels'),
				'itemPhoto' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.itemPhoto.show'),
				'itemPhotoUpload' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.itemPhoto.upload'),
				'itemPhotoDelete' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.itemPhoto.destroy'),
				'itemRepairFlag' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.item.repairFlag'),
				'itemRepairResolve' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.item.repairResolve'),
				'locations' => $this->urlGenerator->linkToRoute('inventorycheck.location.index'),
				'balances' => $this->urlGenerator->linkToRoute('inventorycheck.balance.index'),
				'movements' => $this->urlGenerator->linkToRoute('inventorycheck.movement.index'),
				'deliveryNote' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.movementEvidence.show'),
				'deliveryNoteUpload' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.movementEvidence.upload'),
				'deliveryNoteDelete' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.movementEvidence.destroy'),
				'movementReceive' => $this->urlGenerator->linkToRoute('inventorycheck.movement.receive'),
				'movementIssue' => $this->urlGenerator->linkToRoute('inventorycheck.movement.issue'),
				'movementTransfer' => $this->urlGenerator->linkToRoute('inventorycheck.movement.transfer'),
				'movementAdjust' => $this->urlGenerator->linkToRoute('inventorycheck.movement.adjust'),
				'lowStock' => $this->urlGenerator->linkToRoute('inventorycheck.lowStock.index'),
				'lowStockPerLocation' => $this->urlGenerator->linkToRoute('inventorycheck.lowStock.perLocation'),
				'export' => $this->urlGenerator->linkToRoute('inventorycheck.export.index'),
				'importDryRun' => $this->urlGenerator->linkToRoute('inventorycheck.import.dryRun'),
				'importCommit' => $this->urlGenerator->linkToRoute('inventorycheck.import.commit'),
				'cycleCounts' => $this->urlGenerator->linkToRoute('inventorycheck.cycleCount.index'),
				'cycleCountStart' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.cycleCount.start'),
				'cycleCountSetCount' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.cycleCount.setCount', 'lineId'),
				'cycleCountClose' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.cycleCount.close'),
				'favouriteLocations' => $this->urlGenerator->linkToRoute('inventorycheck.favourite.index'),
				'favouriteLocationRemove' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.favourite.destroy', 'locationId'),
				'flangeStatus' => $this->urlGenerator->linkToRoute('inventorycheck.flange.status'),
				'flangeSettings' => $this->urlGenerator->linkToRoute('inventorycheck.flange.saveSettings'),
				'flangeInvoicePushRetry' => $this->urlGenerator->linkToRoute('inventorycheck.flange.retryInvoicePush'),
				'config' => $this->urlGenerator->linkToRoute('inventorycheck.config.index'),
				'configAccess' => $this->urlGenerator->linkToRoute('inventorycheck.config.saveAccess'),
				'configOffice' => $this->urlGenerator->linkToRoute('inventorycheck.config.saveOffice'),
				'configNotify' => $this->urlGenerator->linkToRoute('inventorycheck.config.saveNotify'),
				'configFractional' => $this->urlGenerator->linkToRoute('inventorycheck.config.saveFractional'),
				'configWaveD' => $this->urlGenerator->linkToRoute('inventorycheck.config.saveWaveD'),
				'reasonCodes' => $this->urlGenerator->linkToRoute('inventorycheck.config.reasonCodes'),
				'configLocationAcl' => $this->urlGenerator->linkToRoute('inventorycheck.config.locationAcl'),
				'configProductLookup' => $this->urlGenerator->linkToRoute('inventorycheck.config.saveProductLookup'),
				'configRestock' => $this->urlGenerator->linkToRoute('inventorycheck.config.saveRestock'),
				'lots' => $this->urlGenerator->linkToRoute('inventorycheck.lot.index'),
				'itemLots' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.lot.itemLots'),
				'fields' => $this->urlGenerator->linkToRoute('inventorycheck.field.index'),
				'journalStatus' => $this->urlGenerator->linkToRoute('inventorycheck.journal.status'),
				'journalVerify' => $this->urlGenerator->linkToRoute('inventorycheck.journal.verifyPost'),
				'stockListOds' => $this->urlGenerator->linkToRoute('inventorycheck.stockList.ods'),
				'stockListPdf' => $this->urlGenerator->linkToRoute('inventorycheck.stockList.pdf'),
				'fieldById' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.field.update'),
				'fieldValueCount' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.field.valueCount'),
				'lotsExpiring' => $this->urlGenerator->linkToRoute('inventorycheck.lot.expiring'),
				'lotByCode' => $this->urlGenerator->linkToRoute('inventorycheck.lot.byCode', ['code' => '__CODE__']),
				'valuationReport' => $this->urlGenerator->linkToRoute('inventorycheck.report.valuation'),
				'movementValueReport' => $this->urlGenerator->linkToRoute('inventorycheck.report.movementValue'),
				'locationValueReport' => $this->urlGenerator->linkToRoute('inventorycheck.report.locationValue'),
				'deadStockReport' => $this->urlGenerator->linkToRoute('inventorycheck.report.deadStock'),
				'orderSheets' => $this->urlGenerator->linkToRoute('inventorycheck.orderSheet.index'),
				'orderSheetById' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.orderSheet.show'),
				'suppliers' => $this->urlGenerator->linkToRoute('inventorycheck.supplier.index'),
				'productLookup' => $this->urlGenerator->linkToRoute('inventorycheck.productLookup.lookup'),
				'locationLabel' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.location.label'),
				'locationLabelPrint' => RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.location.labelPrint'),
				'locationBulkLabels' => $this->urlGenerator->linkToRoute('inventorycheck.location.bulkLabels'),
				'directorySearchUsers' => $this->urlGenerator->linkToRoute('inventorycheck.directory.searchUsers'),
				'directorySearchGroups' => $this->urlGenerator->linkToRoute('inventorycheck.directory.searchGroups'),
				'license' => $this->urlGenerator->linkToRoute('inventorycheck.license.show'),
				'licenseSeats' => $this->urlGenerator->linkToRoute('inventorycheck.license.seats'),
				'licenseDevices' => $this->urlGenerator->linkToRoute('inventorycheck.license.devices'),
				'configLending' => $this->urlGenerator->linkToRoute('inventorycheck.config.saveLending'),
			],
		];

		if ($lendingEnabled) {
			$urls['api']['personsSearch'] = $this->urlGenerator->linkToRoute('inventorycheck.person.search');
			$urls['api']['persons'] = $this->urlGenerator->linkToRoute('inventorycheck.person.create');
			$urls['api']['personById'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.person.show');
			$urls['api']['personLoans'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.person.loans');
			$urls['api']['personAnonymize'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.person.anonymize');
			$urls['api']['loans'] = $this->urlGenerator->linkToRoute('inventorycheck.loan.index');
			$urls['api']['loanCheckin'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.loan.checkin');
			$urls['api']['loanLost'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.loan.lost');
			$urls['api']['itemLoans'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.loan.forItem', 'itemId');
			$urls['api']['loanSignature'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.loan.evidenceSignature');
			$urls['api']['loanDamagePhoto'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.loan.evidenceDamagePhoto');
			// Wave C: reservations / request queue / member tokens
			$urls['api']['reservations'] = $this->urlGenerator->linkToRoute('inventorycheck.reservation.create');
			$urls['api']['reservationsForItem'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.reservation.forItem');
			$urls['api']['reservationAvailability'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.reservation.availability');
			$urls['api']['reservationCancel'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.reservation.cancel');
			$urls['api']['reservationConvert'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.reservation.convert');
			$urls['api']['loanRequests'] = $this->urlGenerator->linkToRoute('inventorycheck.loanRequest.index');
			$urls['api']['loanRequestApprove'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.loanRequest.approve');
			$urls['api']['loanRequestDecline'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.loanRequest.decline');
			$urls['api']['memberToken'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.memberToken.issue');
			$urls['api']['portalShow'] = RouteUrlTemplate::for($this->urlGenerator, 'inventorycheck.portal.show', 'token', '__ID__', 'x');
		}

		// Prefer translated title/hint when callers already passed IL10N output
		// (settings sections); otherwise translate the English key.
		$pageTitle = ($pageId === 'settings' && $settingsSection !== null)
			? $titleKey
			: $l->t($titleKey);
		$pageHint = ($pageId === 'settings' && $settingsSection !== null)
			? $hintKey
			: $l->t($hintKey);

		$params = [
			'pageId' => $pageId,
			'pageTitle' => $pageTitle,
			'pageHint' => $pageHint,
			'entityId' => $entityId,
			'currentUserId' => $uid,
			'isAppAdmin' => $isAppAdmin,
			'isSystemAdmin' => $isSystemAdmin,
			'isOffice' => $isOffice,
			'mobileAppStatus' => LicenseService::MOBILE_APP_STATUS,
			'urlsJson' => json_encode($urls, JSON_UNESCAPED_SLASHES),
			// Suite conveyor FM-02: act-only attention items (hidden at zero).
			'attentionItems' => $this->loadAttentionItems($uid),
			'attentionTeacherDismissed' => $this->attentionTeacherDismissed($uid),
			'attentionRetryUrl' => $this->urlGenerator->linkToRoute('inventorycheck.flange.retryInvoicePush'),
			'attentionRetryRedirect' => $this->urlGenerator->linkToRoute('inventorycheck.page.dashboard'),
			'urls' => $urls,
			// Always expose section labels so the Settings submenu is populated from every page
			// (not only when already on a settings sub-page).
			'settingsSectionLabels' => $settingsSectionLabels,
			'productLookupEnabled' => $this->productLookup->isEnabled(),
			'productLookupAutofire' => $this->productLookup->isAutofire(),
			'allowNegativeStock' => $this->access->allowNegativeStock(),
			'locationReorderHintEnabled' => $this->config->getAppValue(
				Application::APP_ID,
				LowStockService::KEY_LOCATION_REORDER_HINT_ENABLED,
				'0',
			) === '1',
			'requireAdjustReason' => ReasonCodes::isRequired($this->config),
			'requireLocationScan' => LocationScanPolicy::isRequired($this->config),
			'qtyScale' => QtyScale::current($this->config),
			'locationAclEnabled' => $this->config->getAppValue(
				Application::APP_ID,
				LocationAclService::KEY_ENABLED,
				'0',
			) === '1',

			'lendingEnabled' => $lendingEnabled,
			'timezone' => $this->config->getUserValue($uid, 'core', 'timezone', $this->config->getSystemValueString('default_timezone', 'UTC')) ?: 'UTC',
			'roleLabel' => $isAppAdmin ? $l->t('Administrator') : ($isOffice ? $l->t('Office') : $l->t('Field')),
		];

		if ($pageId === 'settings' && $settingsSection !== null) {
			Util::addScript(Application::APP_ID, 'settings-legacy-redirect');
			if ($settingsSection === 'license' && $isAppAdmin) {
				Util::addStyle(Application::APP_ID, 'common/license-page');
				Util::addScript(Application::APP_ID, 'common/license-page');
				$params['licenseStatus'] = $this->license->status();
				$params['licenseSeatsList'] = $this->license->listSeats(200, 0);
				$params['licenseDevicesList'] = $this->license->listDevices(200, 0);
				$params['urlGenerator'] = $this->urlGenerator;
				$params['requesttoken'] = \OCP\Util::callRegister();
			}
			if ($settingsSection === 'transfer') {
				Util::addStyle(Application::APP_ID, 'common/transfer');
				Util::addScript(Application::APP_ID, 'transfer-bridge');
				Util::addScript(Application::APP_ID, 'transfer');
			}
			if ($settingsSection === 'agent' && $isAppAdmin) {
				Util::addStyle(Application::APP_ID, 'agent-access');
				Util::addScript(Application::APP_ID, 'agent-access');
				$params['agentAccess'] = $this->agentSettings->payload($uid);
			}
			$params['settingsSection'] = $settingsSection;
			$params['transferLastReceipt'] = $this->transferReceipts->lastReceipt();
			$licenseAbsolute = $this->urlGenerator->linkToRouteAbsolute(
				'inventorycheck.page.settingsSection',
				['section' => 'license'],
			);
			// In CLI PHPUnit contexts linkToRouteAbsolute() can degrade to just the scheme/host
			// when the route map is incomplete. Ensure the URL actually points at /settings/license.
			if ($licenseAbsolute === '' || !str_contains($licenseAbsolute, '/settings/license')) {
				$licenseAbsolute = $this->settingsSectionFallbackUrl('license');
			}
			$params['supportUsLicenseUrl'] = $licenseAbsolute . '#iv-license';
		}

		$template = match ($pageId) {
			'item-detail' => 'item-detail',
			'location-detail' => 'location-detail',
			'person-detail' => 'person-detail',
			'stocktake-new' => 'stocktake',
			default => $pageId,
		};
		$response = new TemplateResponse(Application::APP_ID, $template, $params);
		$response->renderAs(TemplateResponse::RENDER_AS_USER);
		return $response;
	}

	/**
	 * Deterministic settings-section URL fallback for PHPUnit contexts.
	 *
	 * This mirrors the known app route structure:
	 * - htaccess front controller on:  {webroot}/index.php/apps/{appId}/settings/{section}
	 * - front controller ignored:     {webroot}/apps/{appId}/settings/{section}
	 */
	private function settingsSectionFallbackUrl(string $section): string
	{
		$webroot = rtrim((string)\OC::$WEBROOT, '/');
		$frontControllerIgnored = $this->config->getSystemValueBool('htaccess.IgnoreFrontController', false)
			|| getenv('front_controller_active') === 'true';
		$appsPart = $frontControllerIgnored ? '/apps/' : '/index.php/apps/';
		return $webroot . $appsPart . Application::APP_ID . '/settings/' . $section;
	}

	/** FM-02 one-teacher flag (per-user app value; shown once, then never). */
	private function attentionTeacherDismissed(string $userId): bool
	{
		if ($userId === '') {
			return false;
		}
		try {
			return $this->config
				->getUserValue($userId, Application::APP_ID, 'attention_teacher_dismissed', '0') === '1';
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * FM-02: dismiss the attention one-teacher line for the session user.
	 * CSRF-protected by framework default; writes only the caller's own
	 * user value - no cross-user surface.
	 */
	#[NoAdminRequired]
	public function dismissAttentionTeacher(): \OCP\AppFramework\Http\JSONResponse
	{
		// uid accessor throws when unauthenticated - map that to a clean 401.
		try {
			$userId = $this->access->currentUserId();
		} catch (\Throwable) {
			return new \OCP\AppFramework\Http\JSONResponse(['ok' => false], 401);
		}
		if ($userId === '') {
			return new \OCP\AppFramework\Http\JSONResponse(['ok' => false], 401);
		}
		try {
			$this->config
				->setUserValue($userId, Application::APP_ID, 'attention_teacher_dismissed', '1');
		} catch (\Throwable) {
			return new \OCP\AppFramework\Http\JSONResponse(['ok' => false], 500);
		}
		return new \OCP\AppFramework\Http\JSONResponse(['ok' => true]);
	}
}
