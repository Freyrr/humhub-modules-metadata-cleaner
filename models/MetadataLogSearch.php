<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\models;

use humhub\modules\user\models\User;
use yii\data\ActiveDataProvider;
use yii\data\ArrayDataProvider;
use yii\data\BaseDataProvider;
use yii\data\Sort;

/**
 * Filters for the log list on the admin page.
 */
class MetadataLogSearch extends MetadataLog
{
    /** Rows shown in the grid. */
    public const PAGE_SIZE = 20;

    /** Most rows read while looking for files the viewer may see by name. */
    public const MAX_SCANNED = 5000;

    /** True when a name search stopped at MAX_SCANNED entries before filling the page. */
    public bool $scanLimitReached = false;

    public function rules()
    {
        return [
            [['file_name', 'status', 'format', 'source'], 'safe'],
        ];
    }

    public function scenarios()
    {
        return \yii\base\Model::scenarios();
    }

    /**
     * @param User|null $viewer user the list is for; null for the current user
     */
    public function search(array $params, ?User $viewer = null): BaseDataProvider
    {
        $query = MetadataLog::find()->with(['createdBy', 'file']);
        // Not sortable by file name: the position of the neutral rows would
        // hint at the names of files the viewer may not see.
        $sortConfig = [
            'defaultOrder' => ['id' => SORT_DESC],
            'attributes' => ['id', 'created_at', 'status', 'format', 'size_before'],
        ];

        $loaded = $this->load($params) && $this->validate();
        if ($loaded) {
            $query->andFilterWhere(['status' => $this->status])
                ->andFilterWhere(['format' => $this->format])
                ->andFilterWhere(['source' => $this->source]);
        }

        if (!$loaded || (string)$this->file_name === '') {
            // Cap at 20 rows after filters; the provider's sort still applies
            // its ORDER BY on top, and LIMIT always runs last in SQL anyway.
            $query->limit(self::PAGE_SIZE);

            return new ActiveDataProvider([
                'query' => $query,
                'pagination' => false,
                'sort' => $sortConfig,
            ]);
        }

        // Searching by name must only find files the viewer may see:
        // a neutral row matching the search would reveal that a file with
        // that name exists in a private space or profile.
        $query->andWhere(['like', 'file_name', $this->file_name]);
        $sort = new Sort($sortConfig);
        $query->orderBy($sort->getOrders());

        $models = [];
        $scanned = 0;
        foreach ($query->each(100) as $log) {
            /** @var MetadataLog $log */
            if ($log->isVisibleTo($viewer)) {
                $models[] = $log;
                if (count($models) >= self::PAGE_SIZE) {
                    break;
                }
            }
            if (++$scanned >= self::MAX_SCANNED) {
                $this->scanLimitReached = true;
                break;
            }
        }

        return new ArrayDataProvider([
            'allModels' => $models,
            'pagination' => false,
            'sort' => $sortConfig,
            'modelClass' => MetadataLog::class,
        ]);
    }
}
