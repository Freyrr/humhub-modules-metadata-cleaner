<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\metadataCleaner\services\BulkCleanService;

/* @var $this View */
/* @var $bulkState array */

$bulkPercent = $bulkState['total'] > 0 ? min(100, (int)round($bulkState['processed'] / $bulkState['total'] * 100)) : 0;
?>
<div id="metadata-cleaner-bulk">
<p class="text-body-secondary">
    <?php if (BulkCleanService::isPageDriven()) : ?>
        <?= Yii::t('MetadataCleanerModule.base', 'Files stored before the module was enabled are not cleaned automatically. A job cleans them in small batches while this page is open; it can be paused, resumed or stopped at any time.') ?>
    <?php else : ?>
        <?= Yii::t('MetadataCleanerModule.base', 'Files stored before the module was enabled are not cleaned automatically. A background job cleans them in small batches, also after this page is closed; it can be paused, resumed or stopped at any time. It runs with the HumHub cron jobs (queue worker).') ?>
    <?php endif; ?>
</p>
<div class="alert alert-warning">
    <?= Yii::t('MetadataCleanerModule.base', 'Cleaning rewrites the stored files and cannot be undone: make a backup of the file storage first.') ?>
</div>
<div class="bulk-clean-controls d-flex flex-wrap align-items-center gap-2 mb-3">
    <div class="form-check">
        <input class="form-check-input" type="checkbox" id="metadata-cleaner-bulk-dryrun">
        <label class="form-check-label" for="metadata-cleaner-bulk-dryrun">
            <?= Yii::t('MetadataCleanerModule.base', 'Dry run (report what would change, modify nothing)') ?>
        </label>
    </div>
    <button type="button" class="btn btn-primary btn-sm" id="metadata-cleaner-bulk-start">
        <?= Yii::t('MetadataCleanerModule.base', 'Start') ?>
    </button>
    <button type="button" class="btn btn-warning btn-sm" id="metadata-cleaner-bulk-pause">
        <?= Yii::t('MetadataCleanerModule.base', 'Pause') ?>
    </button>
    <button type="button" class="btn btn-primary btn-sm" id="metadata-cleaner-bulk-resume">
        <?= Yii::t('MetadataCleanerModule.base', 'Resume') ?>
    </button>
    <button type="button" class="btn btn-danger btn-sm" id="metadata-cleaner-bulk-stop">
        <?= Yii::t('MetadataCleanerModule.base', 'Stop') ?>
    </button>
    <span class="bulk-clean-status text-body-secondary" id="metadata-cleaner-bulk-status" role="status" aria-live="polite"></span>
</div>
<div id="metadata-cleaner-bulk-progress" style="display: <?= in_array($bulkState['status'], [BulkCleanService::STATUS_RUNNING, BulkCleanService::STATUS_PAUSED, BulkCleanService::STATUS_DONE], true) ? 'block' : 'none' ?>;">
    <div class="progress mb-2" id="metadata-cleaner-bulk-progressbar" style="height: 8px;" role="progressbar"
         aria-label="<?= Html::encode(Yii::t('MetadataCleanerModule.base', 'Cleaning progress')) ?>"
         aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $bulkPercent ?>">
        <div class="progress-bar" id="metadata-cleaner-bulk-bar" style="width: <?= $bulkPercent ?>%"></div>
    </div>
    <?php /* Not a live region: the counters change on every poll. Only status changes are announced (#metadata-cleaner-bulk-status). */ ?>
    <div class="d-flex flex-wrap gap-3 small">
        <span><?= Yii::t('MetadataCleanerModule.base', 'Processed') ?>: <strong id="metadata-cleaner-bulk-processed">0</strong></span>
        <span><?= Yii::t('MetadataCleanerModule.base', 'Cleaned') ?>: <strong id="metadata-cleaner-bulk-cleaned">0</strong></span>
        <span><?= Yii::t('MetadataCleanerModule.base', 'Unchanged') ?>: <strong id="metadata-cleaner-bulk-unchanged">0</strong></span>
        <span><?= Yii::t('MetadataCleanerModule.base', 'Skipped') ?>: <strong id="metadata-cleaner-bulk-skipped">0</strong></span>
        <span><?= Yii::t('MetadataCleanerModule.base', 'Failed') ?>: <strong id="metadata-cleaner-bulk-failed">0</strong></span>
    </div>
    <div class="alert alert-warning mt-2" id="metadata-cleaner-bulk-stalled" role="alert" style="display: none;"><?= Yii::t('MetadataCleanerModule.base', 'No progress for a while: check that the HumHub cron jobs (queue worker) are running.') ?></div>
</div>
</div>
