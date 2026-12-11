<?php

declare(strict_types=1);

namespace OCA\InventoryCheck\Tests\Unit\Notification;

use OCA\InventoryCheck\AppInfo\Application;
use OCA\InventoryCheck\Notification\Notifier;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;

/**
 * FM-06 regression: the portal damage notification's object is the loan,
 * so the Notifier must deep-link via the itemId subject param — reading
 * the loan id as an item id linked office users to a wrong/no item.
 */
final class NotifierLoanDamageTest extends TestCase
{
	public function testDamageReportLinkTargetsItemIdParamNotLoanObjectId(): void
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, array $params = []): string {
				return $params === [] ? $text : vsprintf(str_replace('%1$s', '%s', str_replace('%2$s', '%s', str_replace('%3$s', '%s', $text))), $params);
			},
		);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);

		$linked = null;
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturnCallback(
			static function (string $route, array $params = []) use (&$linked): string {
				$linked = [$route, $params];
				return 'https://example.test/link';
			},
		);

		$subject = null;
		$message = null;
		$n = $this->createMock(INotification::class);
		$n->method('getApp')->willReturn(Application::APP_ID);
		$n->method('getSubject')->willReturn('loan_damage_reported');
		$n->method('getSubjectParameters')->willReturn([
			'loanId' => '11',
			'itemId' => '5',
			'itemName' => 'Drill',
			'personName' => 'Mara Member',
		]);
		$n->method('getObjectId')->willReturn('11');
		$n->method('setParsedSubject')->willReturnCallback(
			static function (string $text) use (&$subject, $n) {
				$subject = $text;
				return $n;
			},
		);
		$n->method('setParsedMessage')->willReturnCallback(
			static function (string $text) use (&$message, $n) {
				$message = $text;
				return $n;
			},
		);
		$n->method('setLink')->willReturnSelf();

		(new Notifier($factory, $url))->prepare($n, 'en');

		self::assertSame(['inventorycheck.page.item', ['id' => 5]], $linked, 'deep link must use itemId param (5), not loan object id (11)');
		self::assertStringContainsString('Drill', (string)$subject);
		self::assertStringContainsString('Mara Member', (string)$message);
		self::assertStringContainsString('Drill', (string)$message);
	}
}
