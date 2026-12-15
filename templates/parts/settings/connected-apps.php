<?php
declare(strict_types=1);
/** FM-04 Connected apps (read-only probe). @var \OCP\IL10N $l */
$ivRows = [
	['name' => $l->t('MaintenanceCheck (maintenance)'), 'class' => 'OCA\\MaintenanceCheck\\Public\\MnAttentionReadFacade'],
	['name' => $l->t('InvoiceCheck (invoices)'), 'class' => 'OCA\\InvoiceCheck\\Public\\IcAttentionReadFacade'],
	['name' => $l->t('CustomerCheck (customers)'), 'class' => 'OCA\\CustomerCheck\\Public\\CrmCompanyLinkReadFacade'],
	['name' => $l->t('ProjectCheck (projects & time)'), 'class' => 'OCA\\ProjectCheck\\Public\\ProjectTimeReadFacade'],
];
$ivAnyLive = false;
foreach ($ivRows as $ivRow) {
	if (class_exists((string)$ivRow['class'])) {
		$ivAnyLive = true;
		break;
	}
}
?>
<div class="iv-settings-section">
	<p><?php p($l->t('This app can connect to other Check apps when they are installed. Nothing here is required — it works on its own.')); ?></p>
	<?php if (!$ivAnyLive): ?>
		<p><?php p($l->t('No other Check apps installed. When you add more, they show up here automatically.')); ?></p>
	<?php endif; ?>
	<div class="iv-table-wrap">
	<table class="iv-table iv-table--responsive">
		<thead>
			<tr>
				<th scope="col"><?php p($l->t('App')); ?></th>
				<th scope="col"><?php p($l->t('Status')); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ($ivRows as $ivRow): ?>
			<tr>
				<td data-label="<?php p($l->t('App')); ?>"><?php p($ivRow['name']); ?></td>
				<td data-label="<?php p($l->t('Status')); ?>"><?php p(class_exists((string)$ivRow['class']) ? $l->t('Live') : $l->t('Not installed / integration not available')); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
</div>
