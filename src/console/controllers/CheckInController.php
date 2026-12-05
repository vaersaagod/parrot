<?php

namespace vaersaagod\parrot\console\controllers;

use Craft;
use craft\console\Controller;

use JsonException;

use vaersaagod\parrot\console\SendsReports;
use vaersaagod\parrot\Parrot;
use vaersaagod\parrot\transport\HubException;

use yii\base\InvalidConfigException;
use yii\console\ExitCode;

/**
 * Checking in with the hub.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class CheckInController extends Controller
{
    // Traits
    // =========================================================================

    use SendsReports;

    // Const Properties
    // =========================================================================

    /**
     * @var int The longest --jitter wait, in seconds: well within the minute
     */
    public const MAX_JITTER = 45;

    /**
     * @var string The lock that keeps one check-in (and its report) at a time
     */
    public const MUTEX_NAME = 'parrot:check-in';

    // Public Properties
    // =========================================================================

    /**
     * @var int Wait a random number of seconds, up to this many, before checking in, so a server's sites don't all start at once
     */
    public int $jitter = 15;

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);

        if ($actionID === 'index') {
            $options[] = 'jitter';
        }

        return $options;
    }

    /**
     * Asks the hub whether it wants a report, and sends one if it does. Run it every minute from cron.
     *
     * The hub asks hourly, when the check-in shows a change (a reboot, the
     * queue), and when someone presses Refresh. A check-in that fails is
     * printed but not logged, so the hub being down doesn't fill the log
     * every minute; a report that fails is logged.
     *
     * Without TORTUGA_URL and TORTUGA_KEY (e.g. on a local copy of the site)
     * it does nothing and exits successfully.
     *
     * @return int
     * @throws JsonException
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function actionIndex(): int
    {
        $reports = Parrot::getInstance()->getReports();

        if (!$reports->isConfigured()) {
            $this->stdout('TORTUGA_URL and TORTUGA_KEY are not set, so the hub was not asked.' . PHP_EOL);

            return ExitCode::OK;
        }

        // A report from the last check-in may take longer than a minute (apt)
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire(self::MUTEX_NAME)) {
            $this->stdout('The previous check-in is still running.' . PHP_EOL);

            return ExitCode::OK;
        }

        try {
            if ($this->jitter > 0) {
                sleep(random_int(0, min($this->jitter, self::MAX_JITTER)));
            }

            try {
                $trigger = $reports->checkIn();
            } catch (InvalidConfigException $e) {
                $this->stderr("Check-in failed: {$e->getMessage()}" . PHP_EOL);

                return ExitCode::CONFIG;
            } catch (HubException $e) {
                $this->stderr("Check-in failed: {$e->getMessage()}" . PHP_EOL);

                return ExitCode::UNAVAILABLE;
            }

            if ($trigger === null) {
                $this->stdout('The hub wants no report now.' . PHP_EOL);

                return ExitCode::OK;
            }

            $this->stdout("The hub wants a report ({$trigger})." . PHP_EOL);

            return $this->sendReport($trigger);
        } finally {
            $mutex->release(self::MUTEX_NAME);
        }
    }
}
