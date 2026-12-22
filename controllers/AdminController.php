<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\controllers;

use humhub\components\access\ControllerAccess;
use humhub\modules\admin\components\Controller;
use humhub\modules\metadataCleaner\models\ConfigureForm;
use humhub\modules\metadataCleaner\models\MetadataLog;
use humhub\modules\metadataCleaner\models\MetadataLogSearch;
use humhub\modules\metadataCleaner\models\MetadataStats;
use humhub\modules\metadataCleaner\Module;
use humhub\modules\metadataCleaner\services\BulkCleanService;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;

/**
 * Settings and log page. System administrators only: the log can hold
 * personal data such as GPS positions.
 *
 * @property Module $module
 */
class AdminController extends Controller
{
    /**
     * @inheritdoc
     */
    protected function getAccessRules()
    {
        return [
            [ControllerAccess::RULE_ADMIN_ONLY],
        ];
    }

    public function actionIndex()
    {
        $form = new ConfigureForm($this->module);
        if ($form->load(Yii::$app->request->post()) && $form->save()) {
            $this->view->saved();
            return $this->redirect(['index']);
        }

        $searchModel = new MetadataLogSearch();
        $dataProvider = $searchModel->search(Yii::$app->request->get(), Yii::$app->user->getIdentity());

        // Filtering or sorting the log reloads the page: stay on its tab.
        $request = Yii::$app->request;
        $activeTab = (string)$request->get('tab', '');
        if (!in_array($activeTab, ['settings', 'bulk', 'activity'], true)) {
            $activeTab = $request->get('MetadataLogSearch') !== null || $request->get('sort') !== null ? 'activity' : 'settings';
        }

        return $this->render('index', [
            'activeTab' => $activeTab,
            'model' => $form,
            'searchModel' => $searchModel,
            'dataProvider' => $dataProvider,
            'stats' => MetadataStats::summary(),
            // A job left running by an update from 1.0.1 or earlier gets its next batch queued.
            'bulkState' => (new BulkCleanService($this->module))->resumeLegacyJob(),
        ]);
    }

    /**
     * Controls the retroactive cleaning job: op = start|pause|resume|stop.
     */
    public function actionBulkClean()
    {
        $this->requirePost();

        $service = new BulkCleanService($this->module);
        $state = match (Yii::$app->request->post('op')) {
            'start' => $service->start((bool)Yii::$app->request->post('dryRun', false)),
            'pause' => $service->pause(),
            'resume' => $service->resume(),
            'stop' => $service->stop(),
            default => throw new BadRequestHttpException('Unknown operation.'),
        };

        return $this->asJson(self::bulkResponse($state));
    }

    /**
     * Polled by the admin page while the job runs. The batches run in the
     * background queue; only when the queue runs jobs inside the web
     * request does this call process the next batch itself.
     */
    public function actionBulkCleanStep()
    {
        $this->requirePost();

        $service = new BulkCleanService($this->module);
        $state = BulkCleanService::isPageDriven() ? $service->process() : $service->resumeLegacyJob();

        return $this->asJson(self::bulkResponse($state));
    }

    private static function bulkResponse(array $state): array
    {
        return ['state' => $state, 'stalled' => BulkCleanService::isStalled($state)];
    }

    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException('POST required.');
        }
    }

    public function actionView($id)
    {
        $log = MetadataLog::findOne(['id' => (int)$id]);
        if ($log === null) {
            throw new NotFoundHttpException();
        }

        // Rows of files the administrator may not see are shown neutral by
        // the view (no file name, uploader or field names), never refused:
        // a 404 would differ from the list, which shows them too.
        return $this->render('view', [
            'log' => $log,
            'access' => $log->accessFor(Yii::$app->user->getIdentity()),
        ]);
    }
}
