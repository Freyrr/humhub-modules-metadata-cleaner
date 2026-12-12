<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\metadataCleaner\models\MetadataLog;

/* @var $this View */
/* @var $log MetadataLog */
/* @var $access string one of the MetadataLog::ACCESS_* constants */

$formatter = Yii::$app->formatter;
$visible = $access === MetadataLog::ACCESS_VISIBLE;
// Field names only: the stored values are never shown in the interface.
$fieldNames = $visible ? $log->getMetadataFieldNames() : [];
?>
<div class="panel panel-default">
    <div class="panel-heading">
        <?= Html::a(Yii::t('MetadataCleanerModule.base', 'Back to the log'), ['index', 'tab' => 'activity'], ['class' => 'float-end']) ?>
        <?php if ($visible): ?>
            <strong><?= Html::encode($log->file_name) ?></strong>
        <?php else: ?>
            <strong><em><?= Html::encode(MetadataLog::neutralLabel($access)) ?></em></strong>
        <?php endif ?>
    </div>
    <div class="panel-body">
        <?php if (!$visible): ?>
            <p class="text-body-secondary">
                <?= $access === MetadataLog::ACCESS_GONE
                    ? Yii::t('MetadataCleanerModule.base', 'The file no longer exists (for example a rejected or deleted upload), so its name and uploader are not shown.')
                    : Yii::t('MetadataCleanerModule.base', 'You cannot see this file in HumHub, so its name, uploader and removed fields are not shown.') ?>
            </p>
        <?php endif ?>
        <table class="table table-sm">
            <tr><th><?= $log->getAttributeLabel('created_at') ?></th><td><?= $formatter->asDatetime($log->created_at) ?></td></tr>
            <?php if ($visible): ?>
                <tr><th><?= $log->getAttributeLabel('created_by') ?></th><td><?= Html::encode($log->createdBy?->displayName ?? '') ?></td></tr>
            <?php endif ?>
            <tr><th><?= $log->getAttributeLabel('status') ?></th><td><?= Html::encode(MetadataLog::statusLabels()[$log->status] ?? $log->status) ?></td></tr>
            <?php if ($visible && $log->error): ?>
                <tr><th><?= $log->getAttributeLabel('error') ?></th><td><?= Html::encode($log->error) ?></td></tr>
            <?php endif ?>
            <tr><th><?= $log->getAttributeLabel('format') ?></th><td><?= Html::encode((string)$log->format) ?></td></tr>
            <tr><th><?= $log->getAttributeLabel('mime_type') ?></th><td><?= Html::encode((string)$log->mime_type) ?></td></tr>
            <tr><th><?= $log->getAttributeLabel('size_before') ?></th><td><?= $log->size_before === null ? '' : $formatter->asShortSize($log->size_before, 1) ?></td></tr>
            <tr><th><?= $log->getAttributeLabel('size_after') ?></th><td><?= $log->size_after === null ? '' : $formatter->asShortSize($log->size_after, 1) ?></td></tr>
        </table>

        <?php if ($fieldNames !== []): ?>
            <h5><?= $log->getAttributeLabel('metadata') ?></h5>
            <ul class="list-unstyled">
                <?php foreach ($fieldNames as $name): ?>
                    <li><code><?= Html::encode($name) ?></code></li>
                <?php endforeach ?>
            </ul>
            <p class="text-body-secondary small">
                <?= Yii::t('MetadataCleanerModule.base', 'The values of the removed metadata are never shown here. With the log setting "Field names and values" they are stored in the database only.') ?>
            </p>
        <?php endif ?>
    </div>
</div>
