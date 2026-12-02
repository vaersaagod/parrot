<?php

namespace vaersaagod\tortugaclient\collectors;

use Closure;
use RuntimeException;

/**
 * The server section: OS, kernel, uptime, reboot-required, installed Debian
 * packages, pending upgrades and other Craft installs. Everything is read as
 * the site's own (unprivileged) user; nothing needs root.
 *
 * Plain PHP with no Craft dependencies. `$root` and `$aptLister` let the
 * tests point it at fixture files instead of the real server.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class ServerCollector extends Collector
{
    // Private Properties
    // =========================================================================

    /**
     * @var string Prefix for every file path (empty on a real server)
     */
    private string $_root;

    /**
     * @var Closure|null Returns the output of `apt list --upgradable` (tests only)
     */
    private ?Closure $_aptLister;

    /**
     * @var string[]
     */
    private array $_craftInstallPatterns;

    /**
     * @var int
     */
    private int $_aptTimeout;

    /**
     * @var int|null The current time (tests only)
     */
    private ?int $_now;

    // Public Methods
    // =========================================================================

    /**
     * @param string $root
     * @param Closure|null $aptLister
     * @param string[] $craftInstallPatterns
     * @param int $aptTimeout
     * @param int|null $now
     */
    public function __construct(
        string $root = '',
        ?Closure $aptLister = null,
        array $craftInstallPatterns = [],
        int $aptTimeout = 20,
        ?int $now = null,
    ) {
        $this->_root = rtrim($root, '/');
        $this->_aptLister = $aptLister;
        $this->_craftInstallPatterns = $craftInstallPatterns;
        $this->_aptTimeout = $aptTimeout;
        $this->_now = $now;
    }

    /**
     * @inheritdoc
     */
    public function collect(): array
    {
        $data = [
            'machine_id_hash' => $this->_machineIdHash(),
            'hostname' => (string)gethostname(),
        ];

        $this->addIfCollected($data, 'os', 'server.os', fn() => $this->_osRelease());
        $this->addIfCollected($data, 'kernel', 'server.kernel', fn() => php_uname('r'));
        $this->addIfCollected($data, 'booted_at', 'server.uptime', fn() => $this->_bootedAt());
        $this->addIfCollected($data, 'reboot_required', 'server.reboot-required', fn() => $this->_rebootRequired());
        $this->addIfCollected($data, 'dpkg', 'server.dpkg', fn() => $this->_dpkg());
        $this->addIfCollected($data, 'upgrades', 'server.upgrades', fn() => $this->_upgrades());
        $this->addIfCollected($data, 'craft_installs', 'server.craft-installs', fn() => $this->_craftInstalls());

        return $data;
    }

    /**
     * Parses /var/lib/dpkg/status into the installed packages.
     *
     * @param string $status
     * @return array<int, array{name: string, architecture: string, version: string}> sorted by name and architecture
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseDpkgStatus(string $status): array
    {
        $packages = [];

        foreach (preg_split('/\n\s*\n/', $status) ?: [] as $stanza) {
            // Only fully installed packages; not "config-files", "half-installed" etc.
            if (!preg_match('/^Package:\s*(\S+)/m', $stanza, $name) || !preg_match('/^Status:\s*\S+\s+\S+\s+installed\s*$/m', $stanza)) {
                continue;
            }

            preg_match('/^Architecture:\s*(\S+)/m', $stanza, $architecture);
            preg_match('/^Version:\s*(\S+)/m', $stanza, $version);

            $packages[] = [
                'name' => $name[1],
                'architecture' => $architecture[1] ?? 'unknown',
                'version' => $version[1] ?? '',
            ];
        }

        usort($packages, fn(array $a, array $b) => [$a['name'], $a['architecture']] <=> [$b['name'], $b['architecture']]);

        return $packages;
    }

    /**
     * Parses the output of `apt list --upgradable`, e.g.
     * "libssl3/jammy-updates,jammy-security 3.0.2-0ubuntu1.20 amd64 [upgradable from: 3.0.2-0ubuntu1.19]".
     * An upgrade counts as a security update when one of its suites is a
     * -security suite (also -infra-security and -apps-security from Ubuntu Pro).
     *
     * @param string $output
     * @return array<int, array{name: string, architecture: string, installed_version: string|null, candidate_version: string, suites: string, security: bool}>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseAptUpgradable(string $output): array
    {
        $upgrades = [];

        foreach (explode("\n", $output) as $line) {
            if (!preg_match('/^(?<name>[^\/\s]+)\/(?<suites>\S+)\s+(?<candidate>\S+)\s+(?<architecture>\S+)(?:\s+\[upgradable from:\s*(?<installed>[^\]]+)\])?/', trim($line), $matches)) {
                continue;
            }

            $suites = explode(',', $matches['suites']);

            $upgrades[] = [
                'name' => $matches['name'],
                'architecture' => $matches['architecture'],
                'installed_version' => isset($matches['installed']) ? trim($matches['installed']) : null,
                'candidate_version' => $matches['candidate'],
                'suites' => $matches['suites'],
                'security' => (bool)array_filter($suites, fn(string $suite) => str_ends_with($suite, '-security')),
            ];
        }

        return $upgrades;
    }

    // Private Methods
    // =========================================================================

    /**
     * A SHA-256 of /etc/machine-id. The hub uses it to tell which sites share
     * a server, and the raw id is never sent.
     *
     * @return string
     */
    private function _machineIdHash(): string
    {
        foreach (['/etc/machine-id', '/var/lib/dbus/machine-id'] as $path) {
            $machineId = trim((string)@file_get_contents($this->_root . $path));

            if ($machineId !== '') {
                return hash('sha256', $machineId);
            }
        }

        // Keeps reports flowing, but every site will look like its own server.
        $this->addError('server.machine-id', 'Could not read /etc/machine-id; using the hostname instead.');

        return hash('sha256', 'hostname:' . gethostname());
    }

    /**
     * @return array{version: string, codename: string|null, pretty_name: string|null}
     */
    private function _osRelease(): array
    {
        $values = [];

        foreach (explode("\n", $this->_read('/etc/os-release')) as $line) {
            if (preg_match('/^([A-Z_]+)=(.*)$/', trim($line), $matches)) {
                $values[$matches[1]] = trim($matches[2], "\"'");
            }
        }

        if (empty($values['VERSION_ID'])) {
            throw new RuntimeException('No VERSION_ID in /etc/os-release.');
        }

        return [
            'version' => $values['VERSION_ID'],
            'codename' => $values['VERSION_CODENAME'] ?? $values['UBUNTU_CODENAME'] ?? null,
            'pretty_name' => $values['PRETTY_NAME'] ?? null,
        ];
    }

    /**
     * When the server booted, rounded down to the minute so the value (and so
     * the report) does not change between runs.
     *
     * @return string
     */
    private function _bootedAt(): string
    {
        $uptime = (float)explode(' ', $this->_read('/proc/uptime'))[0];
        $bootedAt = ($this->_now ?? time()) - (int)$uptime;

        return gmdate('Y-m-d\TH:i:00\Z', $bootedAt - $bootedAt % 60);
    }

    /**
     * Null when no reboot is required.
     *
     * @return array{since: string, packages: string[]}|null
     */
    private function _rebootRequired(): ?array
    {
        $flag = $this->_root . '/var/run/reboot-required';

        if (!file_exists($flag)) {
            return null;
        }

        $packages = @file_get_contents($flag . '.pkgs') ?: '';

        return [
            'since' => gmdate('Y-m-d\TH:i:s\Z', (int)filemtime($flag)),
            'packages' => array_values(array_unique(array_filter(array_map('trim', explode("\n", $packages))))),
        ];
    }

    /**
     * The installed packages, and a hash of them so the hub only needs the
     * full list when something changed.
     *
     * @return array{hash: string, packages: array<int, array{name: string, architecture: string, version: string}>}
     */
    private function _dpkg(): array
    {
        $packages = self::parseDpkgStatus($this->_read('/var/lib/dpkg/status'));

        $lines = array_map(fn(array $package) => "{$package['name']}:{$package['architecture']}={$package['version']}", $packages);

        return [
            'hash' => hash('sha256', implode("\n", $lines)),
            'packages' => $packages,
        ];
    }

    /**
     * @return array<int, array{name: string, architecture: string, installed_version: string|null, candidate_version: string, suites: string, security: bool}>
     */
    private function _upgrades(): array
    {
        $output = $this->_aptLister !== null ? ($this->_aptLister)() : $this->_runAptList();

        return self::parseAptUpgradable((string)$output);
    }

    /**
     * Runs `apt list --upgradable`, which needs no root: it reads the package
     * lists that apt's daily timer keeps up to date.
     *
     * @return string
     * @throws RuntimeException
     */
    private function _runAptList(): string
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('proc_open() is disabled, so apt cannot be run.');
        }

        $process = proc_open(
            ['apt', 'list', '--upgradable'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['LANG' => 'C', 'LC_ALL' => 'C', 'PATH' => (string)getenv('PATH')],
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start apt.');
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $deadline = microtime(true) + $this->_aptTimeout;

        while (proc_get_status($process)['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                throw new RuntimeException("apt list --upgradable took longer than {$this->_aptTimeout} seconds.");
            }

            $output .= (string)stream_get_contents($pipes[1]);
            usleep(50000);
        }

        $output .= (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        // proc_close() returns -1 when the exit code was already collected by proc_get_status()
        if ($exitCode > 0) {
            throw new RuntimeException('apt list --upgradable failed: ' . trim($errors));
        }

        return $output;
    }

    /**
     * Craft installs on this server, found through the configured patterns.
     *
     * @return string[]
     */
    private function _craftInstalls(): array
    {
        $installs = [];

        foreach ($this->_craftInstallPatterns as $pattern) {
            foreach (glob($this->_root . $pattern) ?: [] as $craft) {
                $installs[] = substr(dirname($craft), strlen($this->_root));
            }
        }

        $installs = array_values(array_unique($installs));
        sort($installs);

        return $installs;
    }

    /**
     * @param string $path
     * @return string
     * @throws RuntimeException
     */
    private function _read(string $path): string
    {
        $contents = @file_get_contents($this->_root . $path);

        if ($contents === false) {
            throw new RuntimeException("Could not read {$path}.");
        }

        return $contents;
    }
}
