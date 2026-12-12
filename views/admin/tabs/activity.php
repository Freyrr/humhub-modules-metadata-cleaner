<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\metadataCleaner\models\ConfigureForm;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\models\MetadataLogSearch;
use humhub\modules\metadataCleaner\models\MetadataStats;
use humhub\widgets\GridView;
use yii\data\ActiveDataProvider;

/* @var $this View */
/* @var $searchModel MetadataLogSearch */
/* @var $dataProvider ActiveDataProvider */
/* @var $stats array */

$viewer = Yii::$app->user->getIdentity();
// Owners of the listed files (posts, comments...) and their spaces or
// profiles in a few queries, for the permission checks of the rows.
MetadataLog::preloadOwners($dataProvider->getModels());

$formatSize = static function ($before, $after) {
    if ($before === null && $after === null) {
        return '';
    }
    $max = max($before ?? 0, $after ?? 0);
    $units = ['B', 'kB', 'MB', 'GB', 'TB'];
    $unit = 0;
    $value = $max;
    while ($value >= 1000 && $unit < count($units) - 1) {
        $value /= 1000;
        $unit++;
    }
    $fmt = static fn($bytes) => $bytes === null
        ? '—'
        : Yii::$app->formatter->asDecimal($bytes / (1000 ** $unit), $unit === 0 ? 0 : 1);
    return $fmt($before) . ' → ' . $fmt($after) . ' ' . $units[$unit];
};
// Filter fields have no visible label of their own: name them after their column.
$filterOptions = static fn(MetadataLogSearch $model, string $attribute) => [
    'class' => 'form-control',
    'id' => null,
    'aria-label' => Yii::t('MetadataCleanerModule.base', 'Filter by {column}', [
        'column' => $model->getAttributeLabel($attribute),
    ]),
];
?>
<h4 class="mt-0"><?= Yii::t('MetadataCleanerModule.base', '<strong>Log</strong>') ?></h4>
<div class="alert alert-info">
    <?= Yii::t('MetadataCleanerModule.base', 'The module cleans every uploaded file, including files you cannot see. For privacy, the file name and the uploader are shown only for files you can see in HumHub; other entries show only format, result and size. The values of the removed metadata are never shown.') ?>
</div>
<p class="text-body-secondary">
    <?= Yii::t('MetadataCleanerModule.base', 'Shows the 20 most recent entries (use the filters to search older ones). Entries older than the configured retention are deleted automatically every day.') ?>
</p>
<?php if ($searchModel->scanLimitReached) : ?>
    <div class="alert alert-warning">
        <?= Yii::t('MetadataCleanerModule.base', 'The search stopped after checking {count} entries: there may be more matching files you can see. Narrow it down with the other filters or a longer part of the file name.', ['count' => Yii::$app->formatter->asInteger(MetadataLogSearch::MAX_SCANNED)]) ?>
    </div>
<?php endif; ?>
<?= GridView::widget([
    'dataProvider' => $dataProvider,
    'filterModel' => $searchModel,
    // Keeps the Activity tab open after filtering.
    'filterUrl' => ['index', 'tab' => 'activity'],
    // Scrolls horizontally on small screens instead of widening the page.
    'options' => ['class' => 'grid-view table-responsive'],
    'tableOptions' => ['class' => 'table table-hover'],
    'columns' => [
        [
            'attribute' => 'created_at',
            'format' => 'datetime',
            'filter' => false,
            'headerOptions' => ['style' => 'width: 1%; white-space: nowrap;'],
            'contentOptions' => ['style' => 'width: 1%; white-space: nowrap;'],
        ],
        [
            'attribute' => 'file_name',
            'format' => 'raw',
            'filterInputOptions' => $filterOptions($searchModel, 'file_name'),
            'value' => fn(MetadataLog $log) => $log->isVisibleTo($viewer)
                ? Html::a(Html::encode($log->file_name), ['view', 'id' => $log->id])
                : Html::a(Html::tag('em', Html::encode(MetadataLog::neutralLabel($log->accessFor($viewer)))), ['view', 'id' => $log->id], ['class' => 'text-body-secondary']),
            'headerOptions' => ['style' => 'width: 100%;'],
            'contentOptions' => ['style' => 'max-width: 0; width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;'],
        ],
        [
            'attribute' => 'created_by',
            'filter' => false,
            'value' => fn(MetadataLog $log) => $log->isVisibleTo($viewer) ? ($log->createdBy?->displayName ?? '') : '—',
            'headerOptions' => ['style' => 'width: 1%; white-space: nowrap;'],
            'contentOptions' => ['style' => 'width: 1%; white-space: nowrap;'],
        ],
        [
            'attribute' => 'format',
            'filter' => ConfigureForm::formatOptions(),
            'filterInputOptions' => $filterOptions($searchModel, 'format'),
            'headerOptions' => ['style' => 'width: 1%; white-space: nowrap;'],
            'contentOptions' => ['style' => 'width: 1%; white-space: nowrap;'],
        ],
        [
            'attribute' => 'status',
            'filter' => MetadataLog::statusLabels(),
            'filterInputOptions' => $filterOptions($searchModel, 'status'),
            'value' => fn(MetadataLog $log) => MetadataLog::statusLabels()[$log->status] ?? $log->status,
            'headerOptions' => ['style' => 'width: 1%; white-space: nowrap;'],
            'contentOptions' => ['style' => 'width: 1%; white-space: nowrap;'],
        ],
        [
            'attribute' => 'size_before',
            'label' => Yii::t('MetadataCleanerModule.base', 'Size'),
            'filter' => false,
            'headerOptions' => ['style' => 'width: 1%; white-space: nowrap;'],
            'contentOptions' => ['style' => 'width: 1%; white-space: nowrap;'],
            'value' => fn(MetadataLog $log) => $formatSize($log->size_before, $log->size_after),
        ],
    ],
]) ?>

<h4 class="mt-4"><?= Yii::t('MetadataCleanerModule.base', '<strong>Statistics</strong>') ?></h4>
<p class="text-body-secondary">
    <?= Yii::t('MetadataCleanerModule.base', 'Counts every file processed by the module: metadata removed, files already clean and errors. Figures cover only the configured retention period and are independent of the log.') ?>
</p>
<div class="row mx-0">
    <div class="col-md-6 px-0 pe-md-3">
        <h5><?= Yii::t('MetadataCleanerModule.base', 'By status') ?></h5>
        <div class="table-responsive">
        <table class="table table-condensed">
            <tbody>
            <?php foreach (MetadataStats::statusLabels() as $status => $label) : ?>
                <tr>
                    <td><?= Html::encode($label) ?></td>
                    <td class="text-end"><?= (int)($stats['byStatus'][$status] ?? 0) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr>
                <td><strong><?= Yii::t('MetadataCleanerModule.base', 'Total') ?></strong></td>
                <td class="text-end"><strong><?= (int)$stats['total'] ?></strong></td>
            </tr>
            <tr>
                <td><?= Yii::t('MetadataCleanerModule.base', 'Space saved') ?></td>
                <td class="text-end"><?= Yii::$app->formatter->asShortSize($stats['bytesSaved']) ?></td>
            </tr>
            </tbody>
        </table>
        </div>
    </div>
    <div class="col-md-6 px-0 ps-md-3 mt-3 mt-md-0">
        <h5><?= Yii::t('MetadataCleanerModule.base', 'Last 6 months') ?></h5>
        <div class="table-responsive">
        <table class="table table-condensed">
            <thead>
            <tr>
                <th class="text-nowrap"><?= Yii::t('MetadataCleanerModule.base', 'Month') ?></th>
                <th class="text-end text-nowrap"><?= Yii::t('MetadataCleanerModule.base', 'Total') ?></th>
                <th class="text-end text-nowrap"><?= Yii::t('MetadataCleanerModule.base', 'Removed') ?></th>
                <th class="text-end text-nowrap"><?= Yii::t('MetadataCleanerModule.base', 'Errors') ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($stats['byMonth'] as $row) : ?>
                <tr>
                    <td><?= Html::encode($row['month']) ?></td>
                    <td class="text-end"><?= $row['total'] ?></td>
                    <td class="text-end"><?= $row['cleaned'] ?></td>
                    <td class="text-end"><?= $row['errors'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
<div class="row mx-0 mt-3">
    <div class="col-12 px-0">
        <h5><?= Yii::t('MetadataCleanerModule.base', 'By format') ?></h5>
        <div class="table-responsive">
        <table class="table table-condensed">
            <thead>
            <tr>
                <th class="text-nowrap"><?= Yii::t('MetadataCleanerModule.base', 'Format') ?></th>
                <th class="text-end text-nowrap"><?= Yii::t('MetadataCleanerModule.base', 'Total') ?></th>
                <th class="text-end text-nowrap"><?= Yii::t('MetadataCleanerModule.base', 'Removed') ?></th>
                <th class="text-end text-nowrap"><?= Yii::t('MetadataCleanerModule.base', 'No metadata') ?></th>
                <th class="text-end text-nowrap"><?= Yii::t('MetadataCleanerModule.base', 'Signed') ?></th>
                <th class="text-end text-nowrap"><?= Yii::t('MetadataCleanerModule.base', 'Errors') ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($stats['byFormat'] as $format => $row) : ?>
                <tr>
                    <td><?= Html::encode($format === '' ? '—' : $format) ?></td>
                    <td class="text-end"><?= $row['total'] ?></td>
                    <td class="text-end"><?= $row['cleaned'] ?></td>
                    <td class="text-end"><?= $row['clean'] ?></td>
                    <td class="text-end"><?= $row['signed'] ?></td>
                    <td class="text-end"><?= $row['errors'] ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($stats['byFormat'] === []) : ?>
                <tr><td colspan="6" class="text-body-secondary">—</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
