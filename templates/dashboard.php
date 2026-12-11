<?php
declare(strict_types=1);
/** @var array $_ */
/** @var \OCP\IL10N $l */
require __DIR__ . '/common/page-start.php';
?>
<?php
// Suite conveyor FM-02: act-only attention items, hidden at zero.
$ivAttentionItems = is_array($_['attentionItems'] ?? null) ? $_['attentionItems'] : [];
$ivAttentionLabels = [
	'attention.invoice_push_pending' => $l->t('Invoice pushes waiting to be sent'),
	'attention.invoice_push_failed' => $l->t('Invoice pushes that failed'),
];
?>
<?php if ($ivAttentionItems !== []): ?>
<section class="iv-card iv-attention" id="iv-attention" aria-labelledby="iv-attention-title">
	<h2 id="iv-attention-title"><?php p($l->t('Needs attention')); ?></h2>
	<?php if (empty($_['attentionTeacherDismissed'])): ?>
	<p class="iv-attention__teacher" id="iv-attention-teacher">
		<?php p($l->t('Items that need your decision. Nothing counts until you confirm.')); ?>
		<button type="button" class="button iv-attention__teacher-dismiss" data-attention-teacher-dismiss aria-label="<?php p($l->t('Dismiss')); ?>"><?php p($l->t('Dismiss')); ?></button>
	</p>
	<?php endif; ?>
	<ul class="iv-attention__list" role="status">
		<?php foreach ($ivAttentionItems as $ivAtt): ?>
			<?php
			$ivAttCount = max(0, (int)($ivAtt['count'] ?? 0));
			$ivAttLabelKey = (string)($ivAtt['labelKey'] ?? '');
			$ivAttLabel = $ivAttentionLabels[$ivAttLabelKey] ?? $ivAttLabelKey;
			$ivAttUrl = (string)($ivAtt['url'] ?? '');
			?>
			<li class="iv-attention__item">
				<a class="iv-attention__link" href="<?php p($ivAttUrl); ?>">
					<span class="iv-attention__count" aria-hidden="true"><?php p((string)$ivAttCount); ?></span>
					<span class="iv-attention__label"><?php p($ivAttLabel); ?></span>
				</a>
				<?php if ($ivAttLabelKey === 'attention.invoice_push_failed'): ?>
					<span class="iv-attention__error"><?php p($l->t('The invoice push did not go through — retrying sends it again.')); ?></span>
					<form class="iv-attention__retry" method="post" action="<?php p((string)($_['attentionRetryUrl'] ?? '')); ?>">
						<input type="hidden" name="requesttoken" value="<?php p((string)($_['requesttoken'] ?? '')); ?>">
						<input type="hidden" name="redirectTo" value="<?php p((string)($_['attentionRetryRedirect'] ?? '')); ?>">
						<button type="submit" class="iv-attention__retry-btn"><?php p($l->t('Retry now')); ?></button>
					</form>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
</section>
<?php endif; ?>
<div id="iv-page-root" class="iv-page-root" aria-busy="true">
	<p class="iv-loading"><?php p($l->t('Loading…')); ?></p>
</div>
<?php require __DIR__ . '/common/page-end.php'; ?>
