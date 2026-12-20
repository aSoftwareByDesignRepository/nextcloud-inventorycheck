<?php
/**
 * Settings sub-page: Transfer configuration (test → production).
 * Two cards — Export (passphrase → .nctransfer download) and Import
 * (mode → file → passphrase → mandatory dry-run → confirm) — plus the
 * "Last transfer" receipt line. The report dialog is a native <dialog>.
 *
 * Synced from apps/_shared/config-transfer — do not edit app-side.
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */
$isSystemAdmin = !empty($_['isSystemAdmin']);
$lastReceipt = is_array($_['transferLastReceipt'] ?? null) ? $_['transferLastReceipt'] : null;
?>
<div class="iv-page-stack">
<section class="iv-card iv-section" aria-labelledby="iv-xfer-export-h" id="iv-transfer-export-card">
	<header class="iv-section__header">
		<div>
			<h2 id="iv-xfer-export-h"><?php p($l->t('Export configuration')); ?></h2>
			<p class="iv-section__sub"><?php p(!empty($_['transferExportBlurb']) ? (string)$_['transferExportBlurb'] : $l->t('Download all settings, catalogues and business data as one encrypted file — then import it on your production instance.')); ?></p>
		</div>
	</header>
	<div class="iv-callout iv-callout--info" role="note">
		<p><strong><?php p($l->t('Secrets are never included.')); ?></strong>
		<?php p($l->t('Passwords, tokens and salts stay on this instance — the file is encrypted and still does not carry them. It does contain user and group names: handle it like personal data.')); ?></p>
	</div>
	<form id="iv-transfer-export-form" class="iv-form" novalidate>
		<div class="iv-form-row">
			<label for="iv-transfer-passphrase"><?php p($l->t('Encryption passphrase')); ?></label>
			<div class="iv-input-group">
				<input type="password" id="iv-transfer-passphrase" name="passphrase" autocomplete="new-password" required minlength="12" aria-describedby="iv-transfer-passphrase-hint iv-transfer-passphrase-strength">
				<button type="button" class="iv-btn iv-btn--ghost" id="iv-transfer-passphrase-toggle" aria-pressed="false"><?php p($l->t('Show')); ?></button>
				<button type="button" class="iv-btn iv-btn--secondary" id="iv-transfer-passphrase-generate"><?php p($l->t('Generate')); ?></button>
			</div>
			<p class="iv-form-row__hint" id="iv-transfer-passphrase-hint"><?php p($l->t('At least 12 characters. Without this passphrase the file cannot be restored — store it safely.')); ?></p>
			<p class="iv-form-row__hint iv-transfer-strength" id="iv-transfer-passphrase-strength" role="status" aria-live="polite"></p>
		</div>
		<div class="iv-actions">
			<button type="submit" class="iv-btn iv-btn--primary" id="iv-transfer-export-btn">
				<?php p($l->t('Download encrypted transfer file')); ?>
			</button>
		</div>
	</form>
</section>

<section class="iv-card iv-section" aria-labelledby="iv-xfer-import-h" id="iv-transfer-import-card">
	<header class="iv-section__header">
		<div>
			<h2 id="iv-xfer-import-h"><?php p($l->t('Import configuration')); ?></h2>
			<p class="iv-section__sub"><?php p($l->t('Pick a transfer file, enter its passphrase, review the preview — then confirm. Nothing is written before you confirm.')); ?></p>
		</div>
	</header>
	<?php if ($lastReceipt !== null): ?>
	<p class="iv-transfer-last" id="iv-transfer-last">
		<?php p($l->t('Last transfer')); ?>:
		<strong><?php p((string)($lastReceipt['at'] ?? '—')); ?></strong>
		· <?php
			$transferMode = (string)($lastReceipt['mode'] ?? '');
			if ($transferMode === 'merge') {
				p($l->t('Merge'));
			} elseif ($transferMode === 'replace') {
				p($l->t('Replace'));
			} else {
				p($transferMode !== '' ? $transferMode : '—');
			}
		?>
		· <?php p(($lastReceipt['result'] ?? '') === 'applied' ? $l->t('applied') : $l->t('failed')); ?>
		<?php if (($lastReceipt['snapshotId'] ?? null) !== null): ?>
			· <?php p($l->t('undo via snapshot')); ?> <code><?php p((string)$lastReceipt['snapshotId']); ?></code>
		<?php endif; ?>
	</p>
	<?php endif; ?>
	<form id="iv-transfer-import-form" class="iv-form" novalidate>
		<fieldset class="iv-form-row iv-fieldset" aria-describedby="iv-transfer-replace-hint">
			<legend><?php p($l->t('Mode')); ?></legend>
			<div class="iv-choice-cards">
				<label class="iv-choice-card">
					<input type="radio" name="mode" value="merge" checked>
					<span class="iv-choice-card__copy">
						<span class="iv-choice-card__title"><?php p($l->t('Merge')); ?></span>
						<span class="iv-choice-card__hint"><?php p($l->t('add and update; nothing is deleted')); ?></span>
					</span>
				</label>
				<label class="iv-choice-card iv-choice-card--danger">
					<input type="radio" name="mode" value="replace" <?php if (!$isSystemAdmin): ?>disabled<?php endif; ?>>
					<span class="iv-choice-card__copy">
						<span class="iv-choice-card__title"><?php p($l->t('Replace')); ?></span>
						<span class="iv-choice-card__hint"><?php p($l->t('make identical to the file; prod-only rows are deleted')); ?></span>
					</span>
				</label>
			</div>
			<p class="iv-form-row__hint" id="iv-transfer-replace-hint">
				<?php if ($isSystemAdmin): ?>
					<?php p($l->t('Replace needs maintenance mode ON (occ maintenance:mode --on) — you will type REPLACE in the preview to confirm.')); ?>
				<?php else: ?>
					<?php p($l->t('Replace is available to Nextcloud system administrators only.')); ?>
				<?php endif; ?>
			</p>
		</fieldset>
		<div class="iv-form-row">
			<label id="iv-transfer-file-label" for="iv-transfer-file"><?php p($l->t('Transfer file')); ?></label>
			<div class="iv-transfer-dropzone" id="iv-transfer-dropzone"
				role="button" tabindex="0"
				aria-labelledby="iv-transfer-file-label"
				aria-describedby="iv-transfer-file-name">
				<?php /* IconCatalog 'upload' is not synced into every consumer — inline the same Lucide stroke. */ ?>
				<svg class="iv-transfer-dropzone__icon" aria-hidden="true" focusable="false" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/></svg>
				<span class="iv-transfer-dropzone__title"><?php p($l->t('Transfer file')); ?></span>
				<span class="iv-transfer-dropzone__subtitle" id="iv-transfer-file-name" role="status" aria-live="polite"><?php p($l->t('Pick a transfer file, enter its passphrase, review the preview — then confirm. Nothing is written before you confirm.')); ?></span>
			</div>
			<input type="file" id="iv-transfer-file" name="file" accept=".nctransfer,application/json" class="iv-visually-hidden" tabindex="-1">
		</div>
		<div class="iv-form-row">
			<label for="iv-transfer-import-passphrase"><?php p($l->t('File passphrase')); ?></label>
			<div class="iv-input-group">
				<input type="password" id="iv-transfer-import-passphrase" name="import_passphrase" autocomplete="off">
				<button type="button" class="iv-btn iv-btn--ghost" id="iv-transfer-import-passphrase-toggle" aria-pressed="false"><?php p($l->t('Show')); ?></button>
			</div>
		</div>
		<div id="iv-transfer-import-status" class="iv-form-row__hint" role="status" aria-live="polite"></div>
	</form>
</section>
</div>

<dialog id="iv-transfer-report" class="iv-dialog iv-transfer-report" aria-labelledby="iv-transfer-report-h">
	<div class="iv-dialog__body">
		<h3 id="iv-transfer-report-h"><?php p($l->t('Import preview')); ?></h3>
		<p id="iv-transfer-report-verdict" class="iv-transfer-report__verdict"></p>
		<p id="iv-transfer-report-file" class="iv-form-row__hint"></p>
		<div id="iv-transfer-report-groups"></div>
	</div>
	<footer class="iv-dialog__footer">
		<div id="iv-transfer-replace-confirm" class="iv-form-row" hidden>
			<label for="iv-transfer-replace-token"><?php p($l->t('Type REPLACE to confirm')); ?></label>
			<input type="text" id="iv-transfer-replace-token" autocomplete="off" spellcheck="false" placeholder="REPLACE">
		</div>
		<div class="iv-actions">
			<button type="button" class="iv-btn iv-btn--secondary" id="iv-transfer-cancel" value="cancel"><?php p($l->t('Cancel')); ?></button>
			<button type="button" class="iv-btn iv-btn--primary" id="iv-transfer-confirm"><?php p($l->t('Apply import')); ?></button>
		</div>
	</footer>
</dialog>

<dialog id="iv-transfer-progress" class="iv-dialog" aria-labelledby="iv-transfer-progress-h" aria-live="polite">
	<div class="iv-dialog__body">
		<h3 id="iv-transfer-progress-h"><?php p($l->t('Applying import')); ?></h3>
		<progress id="iv-transfer-progress-bar" max="100" value="0"></progress>
		<p id="iv-transfer-progress-text"><?php p($l->t('Starting…')); ?></p>
		<p class="iv-form-row__hint"><?php p($l->t('You can close this — the result is saved and shown under “Last transfer”.')); ?></p>
	</div>
</dialog>

<div id="iv-transfer-result-live" class="iv-visually-hidden" role="status" aria-live="polite"></div>
