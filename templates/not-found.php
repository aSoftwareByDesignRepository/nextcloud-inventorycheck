<?php

declare(strict_types=1);

/**
 * Not found / feature disabled page.
 * Standalone shell with a working escape (no dead end).
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */

use OCA\InventoryCheck\Support\IconCatalog;

$message = (string)($_['message'] ?? $l->t('The requested entry does not exist.'));
$homeUrl = (string)($_['homeUrl'] ?? '/');
?>
<div class="iv-app iv-app--denied" id="app-content">
	<a class="iv-skip-link" href="#iv-notfound-main"><?php p($l->t('Skip to main content')); ?></a>
	<div class="iv-shell">
		<main id="iv-notfound-main" class="iv-main" tabindex="-1">
			<section class="iv-empty iv-empty-state" aria-labelledby="iv-notfound-title">
				<div class="iv-empty__icon iv-empty-state__icon" aria-hidden="true">
					<?php print_unescaped(IconCatalog::render('search', 'iv-empty__icon-svg')); ?>
				</div>
				<div class="iv-empty__main iv-empty-state__main">
					<h1 id="iv-notfound-title" class="iv-empty__title"><?php p($l->t('Page not found')); ?></h1>
					<p class="iv-empty__text"><?php p($message); ?></p>
				</div>
				<div class="iv-empty__action iv-empty-state__action">
					<a class="button primary iv-btn iv-btn--primary" href="<?php p($homeUrl); ?>">
						<?php p($l->t('Back to InventoryCheck')); ?>
					</a>
				</div>
			</section>
		</main>
	</div>
</div>
