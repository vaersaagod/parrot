<?php

namespace vaersaagod\parrot\server;

use DateTime;
use DateTimeZone;
use JsonException;
use Throwable;
use vaersaagod\parrot\collectors\ServerCollector;
use vaersaagod\parrot\transport\CheckIn;
use vaersaagod\parrot\transport\HubException;
use vaersaagod\parrot\transport\Sender;
use vaersaagod\parrot\transport\StreamTransport;
use vaersaagod\parrot\transport\Transport;

/**
 * Reports a server that runs no Craft site: the server section of a report
 * on its own, signed with the server's key, to POST /api/v1/server-reports,
 * and check-ins to POST /api/v1/server-check-ins.
 *
 * Like the plugin, it only reads, and the only thing it does for the hub is
 * send its report.
 *
 * Plain PHP with no Craft dependencies.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class ServerReporter
{
    // Const Properties
    // =========================================================================

    /**
     * @var int The report format, the same as the plugin's
     */
    public const SCHEMA_VERSION = 1;

    /**
     * @var string
     */
    public const REPORTS_PATH = '/api/v1/server-reports';

    /**
     * @var string
     */
    public const CHECK_INS_PATH = '/api/v1/server-check-ins';

    /**
     * @var string Sent by `report`, or when a check-in finds the hourly report due
     */
    public const TRIGGER_SCHEDULED = 'scheduled';

    /**
     * @var string Sent by `test`
     */
    public const TRIGGER_MANUAL = 'manual';

    // Private Properties
    // =========================================================================

    /**
     * @var string
     */
    private string $_version;

    /**
     * @var ServerCollector|null
     */
    private ?ServerCollector $_collector;

    /**
     * @var Transport|null
     */
    private ?Transport $_transport;

    // Public Methods
    // =========================================================================

    /**
     * @param string $version The reporter's version, which is Parrot's
     * @param ServerCollector|null $collector Tests only
     * @param Transport|null $transport Tests only
     */
    public function __construct(string $version, ?ServerCollector $collector = null, ?Transport $transport = null)
    {
        $this->_version = $version;
        $this->_collector = $collector;
        $this->_transport = $transport;
    }

    /**
     * Builds the report: the server section and the parts that could not be
     * collected. Without `$withLists`, the package list, the PHP-FPM and
     * nginx configurations, the crontab and the Supervisor programs are left
     * out and only their hashes are sent.
     *
     * @param string $trigger
     * @param bool $withLists
     * @return array<string, mixed>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function build(string $trigger, bool $withLists = true): array
    {
        $collector = $this->_collector ?? new ServerCollector(craftInstallPatterns: ServerCollector::DEFAULT_CRAFT_INSTALL_PATTERNS);
        $errors = [];

        try {
            $server = $collector->collect();
            $errors = $collector->getErrors();
        } catch (Throwable $e) {
            $server = [];
            $errors[] = ['collector' => 'server', 'message' => mb_substr($e->getMessage(), 0, 1000)];
        }

        $report = [
            'schema_version' => self::SCHEMA_VERSION,
            'plugin_version' => $this->_version,
            'trigger' => $trigger,
            'generated_at' => (new DateTime('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'data' => [
                'server' => $server,
                'errors' => $errors,
            ],
        ];

        return $withLists ? $report : Sender::withoutLists($report, Sender::LISTS);
    }

    /**
     * Builds the report and sends it, with the lists only if the hub asks
     * for them.
     *
     * @param Config $config
     * @param string $trigger
     * @return array{report_id: int, lists: string[]}
     * @throws HubException if the report could not be delivered
     * @throws JsonException
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function send(Config $config, string $trigger): array
    {
        $sender = new Sender($this->_transport ?? new StreamTransport(30), $config->getHubUrl(), $config->getSigner(), self::REPORTS_PATH);

        return $sender->send($this->build($trigger));
    }

    /**
     * Asks the hub whether it wants a report, sending the server's boot time
     * so it can notice a reboot. Short timeouts, since this runs every minute.
     *
     * @param Config $config
     * @return string|null The trigger the hub wants a report with (one of CheckIn::TRIGGERS), or null
     * @throws HubException if the hub could not be reached or refused the check-in
     * @throws JsonException
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function checkIn(Config $config): ?string
    {
        $checkIn = new CheckIn($this->_transport ?? new StreamTransport(10), $config->getHubUrl(), $config->getSigner(), self::CHECK_INS_PATH);

        try {
            $bootedAt = ($this->_collector ?? new ServerCollector())->bootedAt();
        } catch (Throwable) {
            $bootedAt = null;
        }

        return $checkIn->ask($this->_version, $bootedAt, null);
    }
}
