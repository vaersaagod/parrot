<?php

namespace vaersaagod\parrot\console;

use Craft;
use craft\helpers\Console;

use JsonException;

use vaersaagod\parrot\Parrot;
use vaersaagod\parrot\transport\HubException;

use yii\base\InvalidConfigException;
use yii\console\ExitCode;

/**
 * Sending a report from a console command, explaining the result: shared by
 * `parrot/report` and `parrot/check-in`. A report that can't be sent is
 * printed and written to Craft's log.
 *
 * @author Værsågod
 * @since 1.0.0
 */
trait SendsReports
{
    // Protected Methods
    // =========================================================================

    /**
     * @param string $trigger One of the Reports::TRIGGER_* constants
     * @return int
     * @throws JsonException
     *
     * @author Værsågod
     * @since 1.0.0
     */
    protected function sendReport(string $trigger): int
    {
        try {
            $result = Parrot::getInstance()->getReports()->send($trigger);
        } catch (InvalidConfigException $e) {
            return $this->reportFailed($e->getMessage(), ExitCode::CONFIG);
        } catch (HubException $e) {
            return $this->reportFailed($e->getMessage(), ExitCode::UNAVAILABLE);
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
     *
     * @author Værsågod
     * @since 1.0.0
     */
    protected function reportFailed(string $message, int $exitCode): int
    {
        Craft::error("Report not sent: {$message}", __METHOD__);
        $this->stderr("Report not sent: {$message}" . PHP_EOL, Console::FG_RED);

        return $exitCode;
    }
}
