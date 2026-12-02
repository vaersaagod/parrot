<?php

namespace vaersaagod\tortugaclient\services;

use Craft;
use craft\base\Component;

use DateTime;
use DateTimeZone;

use Throwable;
use vaersaagod\tortugaclient\collectors\Collector;
use vaersaagod\tortugaclient\collectors\ComposerCollector;
use vaersaagod\tortugaclient\collectors\PluginsCollector;
use vaersaagod\tortugaclient\collectors\ServerCollector;
use vaersaagod\tortugaclient\collectors\SiteCollector;

use vaersaagod\tortugaclient\TortugaClient;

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
     * @var string Sent by the hourly scheduled job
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

    // Public Methods
    // =========================================================================

    /**
     * Builds the report.
     *
     * The full package lists (composer.packages and server.dpkg.packages) are
     * large and rarely change. Without `$withLists` only their hashes are
     * included; the hub asks for the lists when it doesn't know a hash.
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
        $settings = TortugaClient::getInstance()->getSettings();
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

        if (!$withLists) {
            unset($data['composer']['packages'], $data['server']['dpkg']['packages']);
        }

        $data['errors'] = $errors;

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'plugin_version' => TortugaClient::getInstance()->getVersion(),
            'trigger' => $trigger,
            'generated_at' => (new DateTime('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'data' => $data,
        ];
    }

    // Private Methods
    // =========================================================================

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
