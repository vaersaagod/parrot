<?php

namespace vaersaagod\tortugaclient\console\controllers;

use craft\console\Controller;
use craft\helpers\Json;

use vaersaagod\tortugaclient\services\Reports;
use vaersaagod\tortugaclient\TortugaClient;

use yii\console\ExitCode;

/**
 * Tortuga reports.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class ReportController extends Controller
{
    // Public Properties
    // =========================================================================

    /**
     * @var bool Build a deploy report, with the deploy details from Forge's deploy script
     */
    public bool $deploy = false;

    /**
     * @var bool Leave out the full package lists, as in a normal report when the hub already knows them
     */
    public bool $withoutLists = false;

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);

        if ($actionID === 'preview') {
            $options[] = 'deploy';
            $options[] = 'withoutLists';
        }

        return $options;
    }

    /**
     * Prints the report the plugin would send, as JSON, without sending it.
     *
     * @return int
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function actionPreview(): int
    {
        $report = TortugaClient::getInstance()->getReports()->build(
            $this->deploy ? Reports::TRIGGER_DEPLOY : Reports::TRIGGER_MANUAL,
            withLists: !$this->withoutLists,
        );

        $this->stdout(Json::encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);

        return ExitCode::OK;
    }
}
