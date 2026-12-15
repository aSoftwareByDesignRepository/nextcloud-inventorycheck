<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Controller;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Exception\ValidationException;
use OCA\InventoryCheck\Service\AccessControlService;
use OCA\InventoryCheck\Service\BoolParam;
use OCA\InventoryCheck\Service\LocationAclService;
use OCA\InventoryCheck\Service\LocationScanPolicy;
use OCA\InventoryCheck\Service\LowStockNotifyService;
use OCA\InventoryCheck\Service\LowStockService;
use OCA\InventoryCheck\Service\ProductLookupService;
use OCA\InventoryCheck\Service\QtyScale;
use OCA\InventoryCheck\Service\QtyScaleService;
use OCA\InventoryCheck\Service\ReasonCodes;
use OCA\InventoryCheck\Service\RestockConfig;
use OCA\InventoryCheck\Service\LendingGate;
use OCA\InventoryCheck\Db\LoanMapper;
use OCA\InventoryCheck\Db\LoanRequestMapper;
use OCA\InventoryCheck\Db\ReservationMapper;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

/**
 * Access / office policy (P6). Unknown user/group ids → 422 so typos never
 * silently lock people out when restriction is enabled (sibling MN pattern).
 *
 * Writes are validate-then-commit: every present list is checked before any
 * appconfig key is mutated, so a bad group cannot leave a half-applied user list.
 */
class ConfigController extends Controller
{
	use PolicyAuditTrait;

	public function __construct(
		IRequest $request,
		private readonly AccessControlService $access,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly LowStockService $lowStock,
		private readonly QtyScaleService $qtyScaleService,
		private readonly LocationAclService $locationAcl,
		private readonly ProductLookupService $productLookup,
		private readonly IConfig $config,
		private readonly LoggerInterface $logger,
		private readonly ?RestockConfig $restock = null,
		private readonly ?LendingGate $lendingGate = null,
		private readonly ?LoanMapper $loanMapper = null,
		private readonly ?LoanRequestMapper $loanRequestMapper = null,
		private readonly ?ReservationMapper $reservationMapper = null,
		private readonly ?IFactory $l10nFactory = null,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$isAppAdmin = $this->access->isAppAdmin($uid);
		$isSystemAdmin = $this->access->isSystemAdmin($uid);
		return new JSONResponse([
			'isAppAdmin' => $isAppAdmin,
			'isSystemAdmin' => $isSystemAdmin,
			'isOffice' => $this->access->isOffice($uid),
			'allowNegativeStock' => $this->access->allowNegativeStock(),
			'accessRestrictionEnabled' => $this->access->isAccessRestrictionEnabled(),
			// L1 sees the list (IMPLEMENTATION §2.1) but only L0 may rewrite it (saveAccess).
			'appAdmins' => $isAppAdmin
				? $this->access->getJsonIdList(AccessControlService::KEY_APP_ADMINS)
				: [],
			'allowedUsers' => $isAppAdmin
				? $this->access->getJsonIdList(AccessControlService::KEY_ACCESS_ALLOWED_USER_IDS)
				: [],
			'allowedGroups' => $isAppAdmin
				? $this->access->getJsonIdList(AccessControlService::KEY_ACCESS_ALLOWED_GROUP_IDS)
				: [],
			'officeUsers' => $isAppAdmin
				? $this->access->getJsonIdList(AccessControlService::KEY_OFFICE_USER_IDS)
				: [],
			'officeGroups' => $isAppAdmin
				? $this->access->getJsonIdList(AccessControlService::KEY_OFFICE_GROUP_IDS)
				: [],
			'lowStockNotifyUsers' => $isAppAdmin
				? $this->access->getJsonIdList(LowStockNotifyService::KEY_NOTIFY_USER_IDS)
				: [],
			'lowStockNotifyGroups' => $isAppAdmin
				? $this->access->getJsonIdList(LowStockNotifyService::KEY_NOTIFY_GROUP_IDS)
				: [],
			'locationReorderHintEnabled' => $this->lowStock->isPerLocationHintEnabled(),
			'qtyScale' => QtyScale::current($this->config),
			'locationAclEnabled' => $this->locationAcl->isEnabled(),
			'requireAdjustReason' => ReasonCodes::isRequired($this->config),
			'requireLocationScan' => LocationScanPolicy::isRequired($this->config),
			'productLookupEnabled' => $this->productLookup->isEnabled(),
			'productLookupAutofire' => $this->productLookup->isAutofire(),
			'productLookupProviders' => $this->productLookup->providerIds(),
			'productLookupEnabledProviders' => $this->productLookup->enabledProviderIds(),
			'productLookupAvailable' => $isAppAdmin ? $this->productLookup->availableProviders() : [],
			'productLookupStats' => $isAppAdmin ? $this->productLookup->stats() : null,
			'lendingEnabled' => $this->lendingGate ? $this->lendingGate->isEnabled() : true,
			// Restock: category list is item-form data (all app users); budgets
			// and thresholds are money policy → office+ only (SPEC §15).
			'categoryList' => $this->restockCfg()->categoryList(),
			'restockBudgets' => ($isAppAdmin || $this->access->isOffice($uid)) ? $this->restockCfg()->budgets() : null,
			'emergencyBudgetMinor' => ($isAppAdmin || $this->access->isOffice($uid)) ? $this->restockCfg()->emergencyBudgetMinor() : null,
			'onOrderStaleDays' => $isAppAdmin ? $this->restockCfg()->onOrderStaleDays() : null,
			'expiryWarnDays' => $isAppAdmin ? $this->restockCfg()->expiryWarnDays() : null,
			'velocityWindowDays' => $isAppAdmin ? $this->restockCfg()->velocityWindowDays() : null,
			'suggestionMode' => $isAppAdmin ? $this->restockCfg()->suggestionMode() : null,
			'approvalThresholdMinor' => $isAppAdmin ? $this->restockCfg()->approvalThresholdMinor() : null,
			'restockDigestEnabled' => $isAppAdmin ? $this->restockCfg()->digestEnabled() : null,
			'webhookUrl' => $isAppAdmin ? $this->webhookSvc()->url() : null,
		]);
	}

	/**
	 * Restock suite config (F-02/F-09/F-16 + thresholds): app-admin writes
	 * only, validate-then-commit, every mutation audited (family rule).
	 */
	#[NoAdminRequired]
	public function saveRestock(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		$p = $this->request->getParams();

		// Phase 1 — validate everything before writing anything.
		$categoryList = array_key_exists('categoryList', $p)
			? $this->restockCfg()->parseCategoryList($p['categoryList'])
			: null;
		$effectiveCategories = $categoryList ?? $this->restockCfg()->categoryList();
		$budgets = array_key_exists('restockBudgets', $p)
			? $this->restockCfg()->parseBudgets($p['restockBudgets'], $effectiveCategories)
			: null;
		$staleDays = array_key_exists('onOrderStaleDays', $p)
			? $this->restockCfg()->parseDays($p['onOrderStaleDays'], 'onOrderStaleDays')
			: null;
		$expiryDays = array_key_exists('expiryWarnDays', $p)
			? $this->restockCfg()->parseExpiryWarnDays($p['expiryWarnDays'])
			: null;
		$velocityDays = array_key_exists('velocityWindowDays', $p)
			? $this->restockCfg()->parseDays($p['velocityWindowDays'], 'velocityWindowDays')
			: null;
		$suggestionMode = null;
		if (array_key_exists('suggestionMode', $p)) {
			$raw = strtolower(trim((string)$p['suggestionMode']));
			if (!in_array($raw, RestockConfig::SUGGESTION_MODES, true)) {
				throw new ValidationException('validation_failed', '', [
					['field' => 'suggestionMode', 'code' => 'validation_failed'],
				]);
			}
			$suggestionMode = $raw;
		}
		$threshold = null;
		$thresholdSet = false;
		if (array_key_exists('approvalThresholdMinor', $p)) {
			$thresholdSet = true;
			$raw = $p['approvalThresholdMinor'];
			if ($raw === null || $raw === '') {
				$threshold = null;
			} elseif ((is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', $raw) === 1)) && (int)$raw <= RestockConfig::MAX_SPEND_MINOR) {
				$threshold = (int)$raw;
			} else {
				throw new ValidationException('validation_failed', '', [
					['field' => 'approvalThresholdMinor', 'code' => 'validation_failed'],
				]);
			}
		}
		$emergency = null;
		$emergencySet = false;
		if (array_key_exists('emergencyBudgetMinor', $p)) {
			$emergencySet = true;
			$raw = $p['emergencyBudgetMinor'];
			if ($raw === null || $raw === '') {
				$emergency = null;
			} elseif ((is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', $raw) === 1)) && (int)$raw <= RestockConfig::MAX_SPEND_MINOR) {
				$emergency = (int)$raw;
			} else {
				throw new ValidationException('validation_failed', '', [
					['field' => 'emergencyBudgetMinor', 'code' => 'validation_failed'],
				]);
			}
		}
		$webhookUrl = null;
		$webhookSet = false;
		if (array_key_exists('webhookUrl', $p)) {
			$webhookSet = true;
			$raw = trim((string)$p['webhookUrl']);
			$webhookUrl = $raw === '' ? null : $raw;
		}
		$digest = array_key_exists('restockDigestEnabled', $p)
			? $this->parseBool($p['restockDigestEnabled'], 'restockDigestEnabled')
			: null;

		// Phase 2 — commit only after all validations succeeded.
		if ($categoryList !== null) {
			$this->restockCfg()->setCategoryList($categoryList);
		}
		if ($budgets !== null) {
			$this->restockCfg()->setBudgets($budgets);
		}
		if ($staleDays !== null) {
			$this->restockCfg()->setDays(RestockConfig::KEY_ON_ORDER_STALE_DAYS, $staleDays);
		}
		if ($expiryDays !== null) {
			$this->restockCfg()->setDays(RestockConfig::KEY_EXPIRY_WARN_DAYS, $expiryDays);
		}
		if ($velocityDays !== null) {
			$this->restockCfg()->setDays(RestockConfig::KEY_VELOCITY_WINDOW_DAYS, $velocityDays);
		}
		if ($suggestionMode !== null) {
			$this->restockCfg()->setSuggestionMode($suggestionMode);
		}
		if ($thresholdSet) {
			$this->restockCfg()->setApprovalThresholdMinor($threshold);
		}
		if ($emergencySet) {
			$this->restockCfg()->setEmergencyBudgetMinor($emergency);
		}
		if ($digest !== null) {
			$this->restockCfg()->setDigestEnabled($digest);
		}
		if ($webhookSet) {
			$this->webhookSvc()->setUrl($webhookUrl);
		}
		if ($categoryList !== null || $budgets !== null || $staleDays !== null || $expiryDays !== null
			|| $velocityDays !== null || $suggestionMode !== null || $thresholdSet || $emergencySet || $digest !== null || $webhookSet) {
			$this->auditPolicyChange($uid, 'restock_policy_saved', [
				'categoryList' => $categoryList !== null ? count($categoryList) : null,
				'restockBudgets' => $budgets !== null ? count($budgets) : null,
				'onOrderStaleDays' => $staleDays,
				'expiryWarnDays' => $expiryDays,
				'velocityWindowDays' => $velocityDays,
				'suggestionMode' => $suggestionMode,
				'approvalThresholdSet' => $thresholdSet ? $threshold !== null : null,
				'emergencyBudgetSet' => $emergencySet ? $emergency !== null : null,
				'restockDigestEnabled' => $digest,
			]);
		}
		return $this->index();
	}

	/**
	 * C1: one-way opt-in to fractional (3-decimal) quantities. Enable-only —
	 * there is no disable endpoint, the rescale is irreversible.
	 */
	#[NoAdminRequired]
	public function saveFractional(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		$result = $this->qtyScaleService->enableFractional();
		$this->auditPolicyChange($uid, 'qty_scale_fractional_enabled');
		return new JSONResponse(array_merge($result, ['qtyScale' => QtyScale::current($this->config)]));
	}

	/** Wave D3/D8 policies */
	#[NoAdminRequired]
	public function saveWaveD(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		$p = $this->request->getParams();
		if (array_key_exists('requireAdjustReason', $p)) {
			ReasonCodes::setRequired($this->config, $this->parseBool($p['requireAdjustReason'], 'requireAdjustReason'));
		}
		if (array_key_exists('requireLocationScan', $p)) {
			LocationScanPolicy::setRequired($this->config, $this->parseBool($p['requireLocationScan'], 'requireLocationScan'));
		}
		if (array_key_exists('requireAdjustReason', $p) || array_key_exists('requireLocationScan', $p)) {
			$this->auditPolicyChange($uid, 'wave_d_policy_saved', [
				'requireAdjustReason' => ReasonCodes::isRequired($this->config),
				'requireLocationScan' => LocationScanPolicy::isRequired($this->config),
			]);
		}
		return $this->index();
	}

	/** Wave D3 catalog — any app user (P2) */
	#[NoAdminRequired]
	public function reasonCodes(): JSONResponse
	{
		return new JSONResponse(['data' => ReasonCodes::catalog()]);
	}

	/**
	 * C3: per-location ACL. App-admin only; GET lists every assignment,
	 * PUT replaces the full assignment for one subject (validate-then-commit).
	 */
	#[NoAdminRequired]
	public function locationAcl(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		return new JSONResponse([
			'enabled' => $this->locationAcl->isEnabled(),
			'devicesStrict' => $this->locationAcl->isDevicesStrict(),
			'assignments' => $this->locationAcl->listAll(),
		]);
	}

	#[NoAdminRequired]
	public function saveLocationAcl(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		$p = $this->request->getParams();

		// Phase 1 — parse/validate only (no writes). Writing `enabled` before a
		// failing assignment replace left ACL half-applied; commit enabled last.
		$enabled = array_key_exists('enabled', $p)
			? $this->parseBool($p['enabled'], 'enabled')
			: null;
		$devicesStrict = array_key_exists('devicesStrict', $p)
			? $this->parseBool($p['devicesStrict'], 'devicesStrict')
			: null;

		$assignments = null;
		$subjectType = null;
		$subjectId = null;
		$locationIds = null;
		if (array_key_exists('assignments', $p)) {
			if (!is_array($p['assignments'])) {
				throw new ValidationException('validation_failed', '', [
					['field' => 'assignments', 'code' => 'invalid_type'],
				]);
			}
			/** @var list<array<string, mixed>> $assignments */
			$assignments = $p['assignments'];
		} elseif (array_key_exists('subjectType', $p) || array_key_exists('subjectId', $p) || array_key_exists('locationIds', $p)) {
			$subjectType = is_string($p['subjectType'] ?? null) ? $p['subjectType'] : '';
			$subjectId = is_string($p['subjectId'] ?? null) ? trim($p['subjectId']) : '';
			$locationIds = is_array($p['locationIds'] ?? null) ? $p['locationIds'] : [];
		}

		// Phase 2 — assignments first, then flags (fail closed on partial apply).
		if ($assignments !== null) {
			$this->locationAcl->replaceAll($uid, $assignments);
		} elseif ($subjectId !== null && $subjectId !== '') {
			$this->locationAcl->setForSubject((string)$subjectType, $subjectId, $locationIds ?? []);
		}
		// Apply devicesStrict before enabled: enabling both in one save must not
		// briefly leave ACL on while strict is still off (unbound scanners org-wide).
		if ($devicesStrict !== null) {
			$this->locationAcl->setDevicesStrict($devicesStrict);
		}
		if ($enabled !== null) {
			$this->locationAcl->setEnabled($enabled);
		}

		if ($assignments !== null || $subjectId !== null || $devicesStrict !== null || $enabled !== null) {
			$this->auditPolicyChange($uid, 'location_acl_saved', [
				'enabled' => $enabled,
				'devicesStrict' => $devicesStrict,
				'bulkAssignments' => $assignments !== null ? count($assignments) : null,
				'subject' => $subjectId !== null && $subjectId !== '' ? $subjectType . ':' . $subjectId : null,
			]);
		}
		return $this->locationAcl();
	}

	#[NoAdminRequired]
	public function saveAccess(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		$p = $this->request->getParams();

		// Phase 1 — validate everything that will be written (no side effects).
		$restriction = array_key_exists('accessRestrictionEnabled', $p)
			? $this->parseBool($p['accessRestrictionEnabled'], 'accessRestrictionEnabled')
			: null;
		$allowedUsers = array_key_exists('allowedUsers', $p)
			? $this->validatedUserIds($p['allowedUsers'], 'allowedUsers')
			: null;
		$allowedGroups = array_key_exists('allowedGroups', $p)
			? $this->validatedGroupIds($p['allowedGroups'], 'allowedGroups')
			: null;
		// Only Nextcloud system admins (L0) may rewrite the Dedicated App Admin list
		// (SPEC §ACL / portfolio privilege boundary). L1 sees the list but cannot escalate.
		$appAdmins = null;
		if (array_key_exists('appAdmins', $p) && $this->access->isSystemAdmin($uid)) {
			$appAdmins = $this->validatedUserIds($p['appAdmins'], 'appAdmins');
		}

		// Fail closed: restriction with empty allowlists locks every non-admin out.
		$effectiveRestriction = $restriction ?? $this->access->isAccessRestrictionEnabled();
		$effectiveUsers = $allowedUsers ?? $this->access->getJsonIdList(AccessControlService::KEY_ACCESS_ALLOWED_USER_IDS);
		$effectiveGroups = $allowedGroups ?? $this->access->getJsonIdList(AccessControlService::KEY_ACCESS_ALLOWED_GROUP_IDS);
		if ($effectiveRestriction && $effectiveUsers === [] && $effectiveGroups === []) {
			throw new ValidationException(
				'access_allowlist_required',
				'Access restriction requires at least one allowed user or group.', // l10n-ok — internal detail; the error envelope renders a localized message mapped by error code
				[['field' => 'allowedUsers', 'code' => 'access_allowlist_required']],
			);
		}

		// Phase 2 — commit only after all validations succeeded.
		if ($restriction !== null) {
			$this->access->setAccessRestrictionEnabled($restriction);
		}
		if ($allowedUsers !== null) {
			$this->access->setJsonIdList(AccessControlService::KEY_ACCESS_ALLOWED_USER_IDS, $allowedUsers);
		}
		if ($allowedGroups !== null) {
			$this->access->setJsonIdList(AccessControlService::KEY_ACCESS_ALLOWED_GROUP_IDS, $allowedGroups);
		}
		if ($appAdmins !== null) {
			$this->access->setJsonIdList(AccessControlService::KEY_APP_ADMINS, $appAdmins);
		}

		if ($restriction !== null || $allowedUsers !== null || $allowedGroups !== null || $appAdmins !== null) {
			$this->auditPolicyChange($uid, 'access_policy_saved', [
				'accessRestrictionEnabled' => $restriction,
				'allowedUsers' => $allowedUsers !== null ? count($allowedUsers) : null,
				'allowedGroups' => $allowedGroups !== null ? count($allowedGroups) : null,
				'appAdmins' => $appAdmins !== null ? count($appAdmins) : null,
			]);
		}
		return $this->index();
	}

	#[NoAdminRequired]
	public function saveOffice(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		$p = $this->request->getParams();

		$officeUsers = array_key_exists('officeUsers', $p)
			? $this->validatedUserIds($p['officeUsers'], 'officeUsers')
			: null;
		$officeGroups = array_key_exists('officeGroups', $p)
			? $this->validatedGroupIds($p['officeGroups'], 'officeGroups')
			: null;
		$allowNegative = array_key_exists('allowNegativeStock', $p)
			? $this->parseBool($p['allowNegativeStock'], 'allowNegativeStock')
			: null;

		if ($officeUsers !== null) {
			$this->access->setJsonIdList(AccessControlService::KEY_OFFICE_USER_IDS, $officeUsers);
		}
		if ($officeGroups !== null) {
			$this->access->setJsonIdList(AccessControlService::KEY_OFFICE_GROUP_IDS, $officeGroups);
		}
		if ($allowNegative !== null) {
			$this->access->setAllowNegativeStock($allowNegative);
		}

		if ($officeUsers !== null || $officeGroups !== null || $allowNegative !== null) {
			$this->auditPolicyChange($uid, 'office_policy_saved', [
				'officeUsers' => $officeUsers !== null ? count($officeUsers) : null,
				'officeGroups' => $officeGroups !== null ? count($officeGroups) : null,
				'allowNegativeStock' => $allowNegative,
			]);
		}
		return $this->index();
	}

	/**
	 * Wave A3 / B3: low-stock notify recipients and the per-location reorder
	 * hint toggle. App-admin only, same validate-then-commit shape as
	 * {@see saveAccess()} / {@see saveOffice()}.
	 */
	#[NoAdminRequired]
	public function saveNotify(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		$p = $this->request->getParams();

		$notifyUsers = array_key_exists('lowStockNotifyUsers', $p)
			? $this->validatedUserIds($p['lowStockNotifyUsers'], 'lowStockNotifyUsers')
			: null;
		$notifyGroups = array_key_exists('lowStockNotifyGroups', $p)
			? $this->validatedGroupIds($p['lowStockNotifyGroups'], 'lowStockNotifyGroups')
			: null;
		$reorderHint = array_key_exists('locationReorderHintEnabled', $p)
			? $this->parseBool($p['locationReorderHintEnabled'], 'locationReorderHintEnabled')
			: null;

		if ($notifyUsers !== null) {
			$this->access->setJsonIdList(LowStockNotifyService::KEY_NOTIFY_USER_IDS, $notifyUsers);
		}
		if ($notifyGroups !== null) {
			$this->access->setJsonIdList(LowStockNotifyService::KEY_NOTIFY_GROUP_IDS, $notifyGroups);
		}
		if ($reorderHint !== null) {
			$this->lowStock->setPerLocationHintEnabled($reorderHint);
		}

		if ($notifyUsers !== null || $notifyGroups !== null || $reorderHint !== null) {
			$this->auditPolicyChange($uid, 'notify_policy_saved', [
				'notifyUsers' => $notifyUsers !== null ? count($notifyUsers) : null,
				'notifyGroups' => $notifyGroups !== null ? count($notifyGroups) : null,
				'locationReorderHintEnabled' => $reorderHint,
			]);
		}
		return $this->index();
	}


	private function t(string $msgid): string
	{
		$l = $this->l10nFactory?->get(Application::APP_ID);
		return $l !== null ? $l->t($msgid) : $msgid;
	}

	/**
	 * Online product lookup: single admin opt-in gate for all outbound
	 * barcode lookups (web dialog + companion). App-admin only; audited
	 * like every other policy change.
	 */
	#[NoAdminRequired]
	public function saveLending(): JSONResponse {
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		if ($this->lendingGate === null) {
			throw new ValidationException('validation_failed', '', [['field' => 'enabled', 'code' => 'validation_failed']]);
		}
		$p = $this->request->getParams();
		$enabled = $this->parseBool($p['enabled'] ?? null, 'enabled');

		if ($enabled === false) {
			$openLoans = $this->loanMapper ? $this->loanMapper->countOpen() : 0;
			$openRequests = $this->loanRequestMapper ? $this->loanRequestMapper->countPending() : 0;
			$openReservations = $this->reservationMapper ? $this->reservationMapper->countReserved() : 0;
			if ($openLoans > 0 || $openRequests > 0 || $openReservations > 0) {
				return new JSONResponse([
					'error' => [
						'code' => 'lending_has_open_obligations',
						'message' => $this->t('Open lending obligations prevent disabling.'),
						'details' => [],
					],
					'openLoans' => $openLoans,
					'openRequests' => $openRequests,
					'openReservations' => $openReservations,
				], 409);
			}
		}

		$this->lendingGate->setEnabled($enabled);
		$this->auditPolicyChange($uid, 'lending_enabled_saved', [
			'lendingEnabled' => $enabled,
		]);
		return $this->index();
	}

	#[NoAdminRequired]
	public function saveProductLookup(): JSONResponse
	{
		$uid = $this->access->currentUserId();
		$this->access->requireAppAdmin($uid);
		$p = $this->request->getParams();

		$enabled = array_key_exists('enabled', $p)
			? $this->parseBool($p['enabled'], 'enabled')
			: null;
		$autofire = array_key_exists('autofire', $p)
			? $this->parseBool($p['autofire'], 'autofire')
			: null;
		$providers = array_key_exists('providers', $p)
			? $this->validatedProviderIds($p['providers'])
			: null;
		if ($enabled !== null) {
			$this->productLookup->setEnabled($enabled);
		}
		if ($autofire !== null) {
			$this->productLookup->setAutofire($autofire);
		}
		if ($providers !== null) {
			$this->productLookup->setEnabledProviders($providers);
		}
		if ($enabled !== null || $autofire !== null || $providers !== null) {
			$this->auditPolicyChange($uid, 'product_lookup_saved', [
				'enabled' => $enabled,
				'autofire' => $autofire,
				'providers' => $providers !== null ? count($providers) : null,
			]);
		}
		return $this->index();
	}

	/** RestockConfig is optional in unit-test constructions — resolve lazily. */
	private function restockCfg(): RestockConfig
	{
		return $this->restock ?? new RestockConfig($this->config);
	}

	private function webhookSvc(): \OCA\InventoryCheck\Service\WebhookService
	{
		return \OCP\Server::get(\OCA\InventoryCheck\Service\WebhookService::class);
	}

	/**
	 * Accept JSON booleans and the appconfig-style 0/1 wire forms.
	 * Never use bare `(bool)$value` — in PHP `(bool)'false'` is true.
	 */
	private function parseBool(mixed $value, string $field): bool
	{
		return BoolParam::parse($value, $field);
	}

	/**
	 * @return list<string>
	 */
	private function validatedUserIds(mixed $value, string $field): array
	{
		$ids = $this->stringList($value, $field);
		foreach ($ids as $userId) {
			if (!$this->userManager->userExists($userId)) {
				throw new ValidationException('unknown_user', 'Unknown user: ' . $userId, [ // l10n-ok — internal detail; the error envelope renders a localized message mapped by error code
					['field' => $field, 'code' => 'unknown_user'],
				]);
			}
		}
		return $ids;
	}

	/**
	 * @return list<string>
	 */
	private function validatedGroupIds(mixed $value, string $field): array
	{
		$ids = $this->stringList($value, $field);
		foreach ($ids as $gid) {
			if (!$this->groupManager->groupExists($gid)) {
				throw new ValidationException('unknown_group', 'Unknown group: ' . $gid, [ // l10n-ok — internal detail; the error envelope renders a localized message mapped by error code
					['field' => $field, 'code' => 'unknown_group'],
				]);
			}
		}
		return $ids;
	}

	/**
	 * @return list<string>
	 */
	private function stringList(mixed $value, string $field): array
	{
		if (!is_array($value)) {
			throw new ValidationException('validation_failed', $field . ' must be an array of ids.', [ // l10n-ok — internal detail; the error envelope renders a localized message mapped by error code
				['field' => $field, 'code' => 'invalid_type'],
			]);
		}
		$out = [];
		foreach ($value as $id) {
			if (!is_string($id) && !is_int($id)) {
				throw new ValidationException('validation_failed', $field . ' must contain strings only.', [ // l10n-ok — internal detail; the error envelope renders a localized message mapped by error code
					['field' => $field, 'code' => 'invalid_type'],
				]);
			}
			$id = trim((string)$id);
			if ($id !== '') {
				$out[] = $id;
			}
		}
		return array_values(array_unique($out));
	}

	/**
	 * Provider ids are a closed set — anything else is rejected, not silently
	 * dropped, so a typo can never narrow the cascade without the admin seeing it.
	 *
	 * @return list<string>
	 */
	private function validatedProviderIds(mixed $value): array
	{
		$ids = $this->stringList($value, 'providers');
		$known = $this->productLookup->providerIds();
		foreach ($ids as $id) {
			if (!in_array($id, $known, true)) {
				throw new ValidationException('validation_failed', 'Unknown product lookup source: ' . $id, [ // l10n-ok — internal detail; the error envelope renders a localized message mapped by error code
					['field' => 'providers', 'code' => 'unknown_provider'],
				]);
			}
		}
		return $ids;
	}
}
