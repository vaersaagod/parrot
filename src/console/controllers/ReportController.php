<?php

namespace vaersaagod\tortugaclient\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\Json;

use JsonException;

use vaersaagod\tortugaclient\services\Reports;
use vaersaagod\tortugaclient\TortugaClient;
use vaersaagod\tortugaclient\transport\HubException;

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
        if (!TortugaClient::getInstance()->getReports()->isConfigured()) {
            $this->stdout('TORTUGA_URL and TORTUGA_KEY are not set, so no report was sent.' . PHP_EOL);

            return ExitCode::OK;
        }

        if ($this->jitter > 0) {
            sleep(random_int(0, min($this->jitter, self::MAX_JITTER)));
        }

        return $this->_send($this->deploy ? Reports::TRIGGER_DEPLOY : Reports::TRIGGER_SCHEDULED);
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
        $reports = TortugaClient::getInstance()->getReports();

        try {
            $hubUrl = $reports->getHubUrl();
            $siteId = $reports->getSigner()->getSiteId();
        } catch (InvalidConfigException $e) {
            return $this->_fail($e->getMessage(), ExitCode::CONFIG);
        }

        $this->stdout("Sending a report to {$hubUrl} as site {$siteId}." . PHP_EOL);

        if (!str_starts_with(strtolower($hubUrl), 'https://')) {
            $this->stdout('TORTUGA_URL is not https://, so the report is not encrypted on its way.' . PHP_EOL, Console::FG_YELLOW);
        }

        return $this->_send(Reports::TRIGGER_MANUAL);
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

    // Private Methods
    // =========================================================================

    /**
     * @param string $trigger
     * @return int
     * @throws JsonException
     */
    private function _send(string $trigger): int
    {
        try {
            $result = TortugaClient::getInstance()->getReports()->send($trigger);
        } catch (InvalidConfigException $e) {
            return $this->_fail($e->getMessage(), ExitCode::CONFIG);
        } catch (HubException $e) {
            return $this->_fail($e->getMessage(), ExitCode::UNAVAILABLE);
        }

        $lists = match (count($result['lists'])) {
            0 => '',
            1 => " with the {$result['lists'][0]} package list, which the hub asked for",
            default => ' with the ' . implode(' and ', $result['lists']) . ' package lists, which the hub asked for',
        };

        $this->stdout("Report sent{$lists}. The hub's id for it is {$result['report_id']}." . PHP_EOL, Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Prints and logs why no report was sent.
     *
     * @param string $message
     * @param int $exitCode
     * @return int
     */
    private function _fail(string $message, int $exitCode): int
    {
        Craft::error("Report not sent: {$message}", __METHOD__);
        $this->stderr("Report not sent: {$message}" . PHP_EOL, Console::FG_RED);

        return $exitCode;
    }
}
