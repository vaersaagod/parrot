<?php

namespace vaersaagod\parrot\services;

use Craft;
use craft\base\Component;

use DateTime;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use Throwable;

use vaersaagod\parrot\collectors\Collector;
use vaersaagod\parrot\collectors\ComposerCollector;
use vaersaagod\parrot\collectors\PluginsCollector;
use vaersaagod\parrot\collectors\ServerCollector;
use vaersaagod\parrot\collectors\SiteCollector;
use vaersaagod\parrot\Parrot;
use vaersaagod\parrot\transport\CheckIn;
use vaersaagod\parrot\transport\GuzzleTransport;
use vaersaagod\parrot\transport\HubException;
use vaersaagod\parrot\transport\Sender;
use vaersaagod\parrot\transport\Signer;

use yii\base\InvalidConfigException;

/**
 * Builds the report (format report.v1) that is sent to the Tortuga hub.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class Reports extends Component
{
    // Const Properties
    // =========================================================================

    /**
     * @var int The report format; the hub rejects formats it does not know
     */
    public const SCHEMA_VERSION = 1;

    /**
     * @var string Sent by the hourly scheduled job, or when a check-in finds the hourly report due
     */
    public const TRIGGER_SCHEDULED = 'scheduled';

    /**
     * @var string Sent by the Forge deploy script
     */
    public const TRIGGER_DEPLOY = 'deploy';

    /**
     * @var string Run by hand
     */
    public const TRIGGER_MANUAL = 'manual';

    /**
     * @var string Sent when a check-in finds that someone pressed Refresh in the hub
     */
    public const TRIGGER_REFRESH = 'refresh';

    /**
     * @var string Sent when a check-in finds a change since the last report (a reboot, the queue)
     */
    public const TRIGGER_CHANGE = 'change';

    // Public Methods
    // =========================================================================

    /**
     * Builds the report.
     *
     * The full lists (composer.packages, server.dpkg.packages,
     * server.php_fpm.versions, server.nginx.files, server.crontab.files and
     * server.supervisor.files) are large or rarely change. Without
     * `$withLists` only their hashes are included; the hub asks for the
     * lists when it doesn't know a hash.
     *
     * @param string $trigger One of the TRIGGER_* constants
     * @param bool $withLists
     * @return array<string, mixed>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function build(string $trigger, bool $withLists = true): array
    {
        $settings = Parrot::getInstance()->getSettings();
        $errors = [];

        $data = [
            'site' => $this->_collect(new SiteCollector($trigger === self::TRIGGER_DEPLOY), $errors),
            'plugins' => $this->_collect(new PluginsCollector(), $errors),
            'composer' => $this->_collect(new ComposerCollector(Craft::getAlias('@root') . '/composer.lock'), $errors),
            'server' => $this->_collect(new ServerCollector(
                craftInstallPatterns: $settings->craftInstallPatterns,
                aptTimeout: $settings->aptTimeout,
            ), $errors),
            'errors' => [],
        ];

        $data['errors'] = $errors;

        $report = [
            'schema_version' => self::SCHEMA_VERSION,
            'plugin_version' => Parrot::getInstance()->getVersion(),
            'trigger' => $trigger,
            'generated_at' => (new DateTime('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'data' => $data,
        ];

        return $withLists ? $report : Sender::withoutLists($report, Sender::LISTS);
    }

    /**
     * Whether the hub URL and the site's key are set. Copies of a site
     * without them (local and DDEV copies of production) send nothing.
     *
     * @return bool
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function isConfigured(): bool
    {
        $settings = Parrot::getInstance()->getSettings();

        return $settings->hubUrl !== null && $settings->key !== null;
    }

    /**
     * Builds the report and sends it to the hub.
     *
     * @param string $trigger One of the TRIGGER_* constants
     * @return array{report_id: int, lists: string[]} The hub's id for the report, and the package lists the hub asked for
     * @throws InvalidConfigException if the hub URL or the key is missing or malformed
     * @throws HubException if the report could not be delivered
     * @throws JsonException
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function send(string $trigger): array
    {
        // Before collecting, so a configuration error doesn't wait for apt
        $sender = new Sender(
            new GuzzleTransport(Craft::createGuzzleClient(['connect_timeout' => 10, 'timeout' => 30])),
            $this->getHubUrl(),
            $this->getSigner(),
        );

        return $sender->send($this->build($trigger));
    }

    /**
     * Checks in with the hub: asks whether it wants a report, sending the
     * server's boot time and the queue's counts so it can notice a change.
     * Either is sent as null when it can't be read. Short timeouts, since
     * this runs every minute.
     *
     * @return string|null The trigger the hub wants a report with (one of CheckIn::TRIGGERS), or null
     * @throws InvalidConfigException if the hub URL or the key is missing or malformed
     * @throws HubException if the hub could not be reached or refused the check-in
     * @throws JsonException
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function checkIn(): ?string
    {
        $checkIn = new CheckIn(
            new GuzzleTransport(Craft::createGuzzleClient(['connect_timeout' => 5, 'timeout' => 10])),
            $this->getHubUrl(),
            $this->getSigner(),
        );

        return $checkIn->ask(
            Parrot::getInstance()->getVersion(),
            $this->_quietly(fn() => (new ServerCollector())->bootedAt()),
            $this->_quietly(fn() => (new SiteCollector())->queue()),
        );
    }

    /**
     * @return string The hub's base URL
     * @throws InvalidConfigException if it is missing or not an http(s) URL
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function getHubUrl(): string
    {
        $hubUrl = Parrot::getInstance()->getSettings()->hubUrl;

        if ($hubUrl === null) {
            throw new InvalidConfigException('TORTUGA_URL is not set.');
        }

        if (preg_match('#^https?://[^/\s]+#i', $hubUrl) !== 1) {
            throw new InvalidConfigException('TORTUGA_URL must be the hub\'s address, starting with https://.');
        }

        return $hubUrl;
    }

    /**
     * @return Signer A signer with the site's key
     * @throws InvalidConfigException if the key is missing, malformed or a server's key
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function getSigner(): Signer
    {
        $key = Parrot::getInstance()->getSettings()->key;

        if ($key === null) {
            throw new InvalidConfigException('TORTUGA_KEY is not set.');
        }

        try {
            $signer = new Signer($key);
        } catch (InvalidArgumentException $e) {
            throw new InvalidConfigException('TORTUGA_KEY: ' . $e->getMessage(), 0, $e);
        }

        if ($signer->isServerKey()) {
            throw new InvalidConfigException('TORTUGA_KEY is a server\'s key (tsv_…), for the server reporter. A site needs its own key, from the site\'s page in the hub.');
        }

        return $signer;
    }

    // Private Methods
    // =========================================================================

    /**
     * The value, or null if reading it failed. For check-ins, where a value
     * that can't be read is left for the next report to explain.
     *
     * @template T
     * @param callable(): T $read
     * @return T|null
     */
    private function _quietly(callable $read): mixed
    {
        try {
            return $read();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Runs a collector and adds its errors to `$errors`. A collector that
     * fails completely is recorded as an error and contributes nothing.
     *
     * @param Collector $collector
     * @param array<int, array{collector: string, message: string}> $errors
     * @return array<mixed>
     */
    private function _collect(Collector $collector, array &$errors): array
    {
        try {
            $section = $collector->collect();
        } catch (Throwable $e) {
            $errors[] = ['collector' => $this->_name($collector), 'message' => mb_substr($e->getMessage(), 0, 1000)];

            return [];
        }

        array_push($errors, ...$collector->getErrors());

        return $section;
    }

    /**
     * @param Collector $collector
     * @return string "server" for ServerCollector, etc.
     */
    private function _name(Collector $collector): string
    {
        $class = substr(strrchr(get_class($collector), '\\') ?: '', 1);

        return strtolower((string)preg_replace('/Collector$/', '', $class));
    }
}
