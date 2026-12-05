<?php

namespace vaersaagod\parrot\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\Json;

use JsonException;

use vaersaagod\parrot\console\SendsReports;
use vaersaagod\parrot\Parrot;
use vaersaagod\parrot\services\Reports;

use yii\base\InvalidConfigException;
use yii\console\ExitCode;

/**
 * Tortuga reports.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class ReportController extends Controller
{
    // Traits
    // =========================================================================

    use SendsReports;

    // Const Properties
    // =========================================================================

    /**
     * @var int The longest --jitter wait, in seconds
     */
    public const MAX_JITTER = 3600;

    // Public Properties
    // =========================================================================

    /**
     * @var bool A deploy report, with the deploy details from Forge's deploy script
     */
    public bool $deploy = false;

    /**
     * @var int Wait a random number of seconds, up to this many, before reporting, so sites don't all report at the same moment
     */
    public int $jitter = 0;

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

        if ($actionID === 'index') {
            $options[] = 'deploy';
            $options[] = 'jitter';
        }

        if ($actionID === 'preview') {
            $options[] = 'deploy';
            $options[] = 'withoutLists';
        }

        return $options;
    }

    /**
     * Sends the report to the hub. Run it hourly from cron, and with --deploy from the deploy script.
     *
     * Without TORTUGA_URL and TORTUGA_KEY (e.g. on a local copy of the site)
     * it sends nothing and exits successfully.
     *
     * @return int
     * @throws JsonException
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function actionIndex(): int
    {
        if (!Parrot::getInstance()->getReports()->isConfigured()) {
            $this->stdout('TORTUGA_URL and TORTUGA_KEY are not set, so no report was sent.' . PHP_EOL);

            return ExitCode::OK;
        }

        if ($this->jitter > 0) {
            sleep(random_int(0, min($this->jitter, self::MAX_JITTER)));
        }

        return $this->sendReport($this->deploy ? Reports::TRIGGER_DEPLOY : Reports::TRIGGER_SCHEDULED);
    }

    /**
     * Sends a report now, marked as manual, to check that the site is set up.
     *
     * @return int
     * @throws JsonException
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function actionTest(): int
    {
        $reports = Parrot::getInstance()->getReports();

        try {
            $hubUrl = $reports->getHubUrl();
            $siteId = $reports->getSigner()->getSiteId();
        } catch (InvalidConfigException $e) {
            return $this->reportFailed($e->getMessage(), ExitCode::CONFIG);
        }

        $this->stdout("Sending a report to {$hubUrl} as site {$siteId}." . PHP_EOL);

        if (!str_starts_with(strtolower($hubUrl), 'https://')) {
            $this->stdout('TORTUGA_URL is not https://, so the report is not encrypted on its way.' . PHP_EOL, Console::FG_YELLOW);
        }

        return $this->sendReport(Reports::TRIGGER_MANUAL);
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
        $report = Parrot::getInstance()->getReports()->build(
            $this->deploy ? Reports::TRIGGER_DEPLOY : Reports::TRIGGER_MANUAL,
            withLists: !$this->withoutLists,
        );

        $this->stdout(Json::encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);

        return ExitCode::OK;
    }
}
