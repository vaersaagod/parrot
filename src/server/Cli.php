<?php

namespace vaersaagod\parrot\server;

use JsonException;
use vaersaagod\parrot\transport\HubException;
use vaersaagod\parrot\transport\Sender;

/**
 * The server reporter's commands, as `php parrot-server.phar <command>`:
 *
 * - check-in: asks the hub whether it wants a report, and sends one when it
 *   does. Run every minute from a Forge scheduled job.
 * - report: sends a report now.
 * - test: checks the configuration by sending a report.
 * - preview: prints the report without sending it.
 * - version, help.
 *
 * The exit codes are the plugin's: 0 when done (or not configured to do
 * anything), 69 when the hub could not be reached or refused, 78 when the
 * configuration is wrong, and 64 for an unknown command or option.
 *
 * Plain PHP with no Craft dependencies.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class Cli
{
    // Const Properties
    // =========================================================================

    /**
     * @var int
     */
    public const EXIT_OK = 0;

    /**
     * @var int An unknown command or option
     */
    public const EXIT_USAGE = 64;

    /**
     * @var int The hub could not be reached, or refused
     */
    public const EXIT_UNAVAILABLE = 69;

    /**
     * @var int The configuration is missing or wrong
     */
    public const EXIT_CONFIG = 78;

    /**
     * @var int Seconds a check-in waits at most before asking, by default
     */
    public const CHECK_IN_JITTER = 15;

    /**
     * @var int The longest a check-in may wait, so it's done within the minute
     */
    public const MAX_CHECK_IN_JITTER = 45;

    /**
     * @var int The longest `report` may wait
     */
    public const MAX_REPORT_JITTER = 3600;

    /**
     * @var array<string, string[]> The options each command takes
     */
    private const OPTIONS = [
        'check-in' => ['config', 'jitter'],
        'report' => ['config', 'jitter'],
        'test' => ['config'],
        'preview' => ['without-lists'],
        'version' => [],
        'help' => [],
    ];

    // Private Properties
    // =========================================================================

    /**
     * @var ServerReporter
     */
    private ServerReporter $_reporter;

    /**
     * @var string
     */
    private string $_version;

    /**
     * @var resource
     */
    private $_stdout;

    /**
     * @var resource
     */
    private $_stderr;

    // Public Methods
    // =========================================================================

    /**
     * @param ServerReporter $reporter
     * @param string $version
     * @param resource|null $stdout
     * @param resource|null $stderr
     */
    public function __construct(ServerReporter $reporter, string $version, $stdout = null, $stderr = null)
    {
        $this->_reporter = $reporter;
        $this->_version = $version;
        $this->_stdout = $stdout ?? STDOUT;
        $this->_stderr = $stderr ?? STDERR;
    }

    /**
     * Runs the command in the arguments.
     *
     * @param string[] $argv As PHP gives them, with the script first
     * @return int The exit code
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? 'help';
        $arguments = array_slice($argv, 2);

        if (in_array($command, ['--help', '-h'], true)) {
            $command = 'help';
        }

        if (!isset(self::OPTIONS[$command])) {
            $this->_error("Unknown command: {$command}. Run `help` for the commands.");

            return self::EXIT_USAGE;
        }

        $options = self::parseOptions($arguments);

        if ($options === null || array_diff(array_keys($options), self::OPTIONS[$command]) !== []) {
            $this->_error("Unknown option for {$command}. Run `help` for the options.");

            return self::EXIT_USAGE;
        }

        return match ($command) {
            'check-in' => $this->_checkIn($options),
            'report' => $this->_report($options),
            'test' => $this->_test($options),
            'preview' => $this->_preview($options),
            'version' => $this->_say("parrot-server {$this->_version}"),
            default => $this->_say($this->_help()),
        };
    }

    /**
     * Parses `--name=value` and `--flag` arguments, or returns null when one
     * isn't an option.
     *
     * @param string[] $arguments
     * @return array<string, string|true>|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseOptions(array $arguments): ?array
    {
        $options = [];

        foreach ($arguments as $argument) {
            if (preg_match('/^--([a-z][a-z-]*)(?:=(.*))?$/', $argument, $matches) !== 1) {
                return null;
            }

            $options[$matches[1]] = isset($matches[2]) ? $matches[2] : true;
        }

        return $options;
    }

    // Private Methods
    // =========================================================================

    /**
     * Asks the hub whether it wants a report and sends one when it does. A
     * check-in that is still running (the hub was slow) makes the next one
     * skip. Failures go to stderr only, since this runs every minute.
     *
     * @param array<string, string|true> $options
     * @return int
     */
    private function _checkIn(array $options): int
    {
        $config = $this->_config($options);

        if ($config === null) {
            return self::EXIT_CONFIG;
        }

        $lock = $this->_lock($config);

        if ($lock === null) {
            $this->_say('The previous check-in is still running.');

            return self::EXIT_OK;
        }

        try {
            $this->_wait($options, self::CHECK_IN_JITTER, self::MAX_CHECK_IN_JITTER);

            try {
                $trigger = $this->_reporter->checkIn($config);
            } catch (HubException|JsonException $e) {
                $this->_error("Check-in failed: {$e->getMessage()}");

                return self::EXIT_UNAVAILABLE;
            }

            if ($trigger === null) {
                return $this->_say('The hub wants no report now.');
            }

            $this->_say("The hub wants a report ({$trigger}).");

            return $this->_send($config, $trigger);
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Sends a report now.
     *
     * @param array<string, string|true> $options
     * @return int
     */
    private function _report(array $options): int
    {
        $config = $this->_config($options);

        if ($config === null) {
            return self::EXIT_CONFIG;
        }

        $this->_wait($options, 0, self::MAX_REPORT_JITTER);

        return $this->_send($config, ServerReporter::TRIGGER_SCHEDULED);
    }

    /**
     * Checks the configuration by sending a report.
     *
     * @param array<string, string|true> $options
     * @return int
     */
    private function _test(array $options): int
    {
        $config = $this->_config($options);

        if ($config === null) {
            return self::EXIT_CONFIG;
        }

        $this->_say("Sending a report to {$config->getHubUrl()} as server {$config->getSigner()->getId()}" . ($config->getPath() !== null ? ", configured in {$config->getPath()}." : ', configured in the environment.'));

        if (stripos($config->getHubUrl(), 'https://') !== 0) {
            $this->_say('Warning: TORTUGA_URL is not https://, so the report is sent unencrypted.');
        }

        return $this->_send($config, ServerReporter::TRIGGER_MANUAL);
    }

    /**
     * Prints the report as JSON without sending it.
     *
     * @param array<string, string|true> $options
     * @return int
     */
    private function _preview(array $options): int
    {
        $report = $this->_reporter->build(ServerReporter::TRIGGER_MANUAL, !isset($options['without-lists']));

        return $this->_say((string)json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @param Config $config
     * @param string $trigger
     * @return int
     */
    private function _send(Config $config, string $trigger): int
    {
        try {
            $result = $this->_reporter->send($config, $trigger);
        } catch (HubException|JsonException $e) {
            $this->_error("Report not sent: {$e->getMessage()}");

            return self::EXIT_UNAVAILABLE;
        }

        $lists = $result['lists'] !== [] ? ' with ' . Sender::describeLists($result['lists']) . ', which the hub asked for' : '';

        return $this->_say("Report sent{$lists}. The hub's id for it is {$result['report_id']}.");
    }

    /**
     * The configuration, or null after explaining what's wrong.
     *
     * @param array<string, string|true> $options
     * @return Config|null
     */
    private function _config(array $options): ?Config
    {
        $path = $options['config'] ?? null;

        if ($path === true) {
            $this->_error('--config needs a path: --config=/home/forge/parrot/parrot.env');

            return null;
        }

        try {
            return Config::load($path);
        } catch (ConfigException $e) {
            $this->_error($e->getMessage());

            return null;
        }
    }

    /**
     * Takes an exclusive lock for the check-in, in a file next to the config
     * file, or in the user's home folder when the configuration is in the
     * environment. Never in a shared folder like /tmp, where another user
     * could create the file first and hold the lock, making every check-in
     * skip.
     *
     * @param Config $config
     * @return resource|true|null The locked file, true when there is no lock file to use, or null when another check-in holds the lock
     */
    private function _lock(Config $config)
    {
        $folder = $config->getPath() !== null ? dirname($config->getPath()) : getenv('HOME');
        $path = is_string($folder) && $folder !== '' ? $folder . '/.parrot-server.lock' : null;

        // Without a lock file of our own, check in anyway: the hub copes with overlapping check-ins
        if ($path === null || is_link($path)) {
            return true;
        }

        $handle = @fopen($path, 'c');

        if ($handle === false) {
            return true;
        }

        if (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid()) {
            fclose($handle);

            return true;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * Waits a random number of seconds, up to --jitter (or the default), so
     * servers don't all report in the same second.
     *
     * @param array<string, string|true> $options
     * @param int $default
     * @param int $max
     */
    private function _wait(array $options, int $default, int $max): void
    {
        $jitter = isset($options['jitter']) && is_string($options['jitter']) ? (int)$options['jitter'] : $default;
        $jitter = max(0, min($jitter, $max));

        if ($jitter > 0) {
            sleep(random_int(0, $jitter));
        }
    }

    /**
     * @return string
     */
    private function _help(): string
    {
        return <<<HELP
            parrot-server {$this->_version}: reports this server to Tortuga.

            Usage: php parrot-server.phar <command> [options]

            Commands:
              check-in   Ask the hub whether it wants a report, and send one when it does.
                         Run it every minute from a Forge scheduled job.
                         --jitter=N   wait up to N seconds first (default 15, at most 45)
              report     Send a report now.
                         --jitter=N   wait up to N seconds first (at most 3600)
              test       Check the configuration by sending a report.
              preview    Print the report without sending it.
                         --without-lists   leave out the package list, PHP-FPM settings, nginx configuration,
                                           crontab and Supervisor programs
              version    Print the version.

            check-in, report and test read TORTUGA_URL and TORTUGA_KEY from parrot.env next
            to the phar, or from the file given with --config=PATH, or from the environment.
            HELP;
    }

    /**
     * @param string $message
     * @return int EXIT_OK
     */
    private function _say(string $message): int
    {
        fwrite($this->_stdout, $message . PHP_EOL);

        return self::EXIT_OK;
    }

    /**
     * @param string $message
     */
    private function _error(string $message): void
    {
        fwrite($this->_stderr, $message . PHP_EOL);
    }
}
