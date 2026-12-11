<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Public;

use OCA\InventoryCheck\Db\InvoicePushMapper;
use OCA\InventoryCheck\Service\AccessControlService;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/** FM-01 attention facade for InventoryCheck (invoice push outbox). */
class IvAttentionReadFacade
{
	public const FACADE_VERSION = 1;
	public const APP_ID = 'inventorycheck';

	public function __construct(
		private readonly InvoicePushMapper $pushes,
		private readonly AccessControlService $access,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @return list<array{kind:string,count:int,labelKey:string,severity:string,deepLink:string,viewCount:int}> */
	public function itemsForActor(string $actorUid): array
	{
		if ($actorUid === '' || $this->userManager->get($actorUid) === null) {
			return [];
		}
		try {
			if (!$this->access->isAppAdmin($actorUid)) {
				return [];
			}
		} catch (\Throwable $e) {
			$this->logger->debug('check.attention: IV access check failed', ['error' => $e->getMessage()]);
			return [];
		}
		$items = [];
		$pending = $this->countSafely('invoice-push-pending', fn (): int => $this->pushes->countByStatus('pending'));
		if ($pending > 0) {
			$items[] = $this->item('push_pending', $pending, 'attention.invoice_push_pending', 'inventorycheck.page.dashboard');
		}
		$failed = $this->countSafely('invoice-push-failed', fn (): int => $this->pushes->countByStatus('failed'));
		if ($failed > 0) {
			$items[] = $this->item('push_failed', $failed, 'attention.invoice_push_failed', 'inventorycheck.page.dashboard');
		}
		return $items;
	}

	/** @return array{kind:string,count:int,labelKey:string,severity:string,deepLink:string,viewCount:int} */
	private function item(string $kind, int $count, string $labelKey, string $deepLink): array
	{
		return ['kind' => $kind, 'count' => $count, 'labelKey' => $labelKey, 'severity' => 'warn', 'deepLink' => $deepLink, 'viewCount' => 0];
	}

	private function countSafely(string $queue, callable $fn): int
	{
		try { return max(0, (int)$fn()); } catch (\Throwable $e) {
			$this->logger->warning('check.attention: IV counter failed', ['queue' => $queue, 'error' => $e->getMessage()]);
			return 0;
		}
	}
}
