<?php

namespace vaersaagod\parrot\collectors;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use RuntimeException;

/**
 * The server section: public IPv4 addresses, OS, kernel, uptime, reboot-required, installed Debian
 * packages, pending upgrades, packages no repository provides, apt sources
 * and when apt last refreshed its package lists, apt's recent history, free
 * disk space, the PHP-FPM configuration (PhpFpmCollector), the nginx
 * configuration (NginxCollector), the system crontab (CrontabCollector), the
 * Supervisor programs (SupervisorCollector) and other Craft installs.
 * Everything is read as an unprivileged user (the site's own, or the one the
 * server reporter runs as); nothing needs root.
 *
 * Plain PHP with no Craft dependencies, so the server reporter can use it.
 * `$root` and `$aptLister` let the tests point it at fixture files instead
 * of the real server.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class ServerCollector extends Collector
{
    // Const Properties
    // =========================================================================

    /**
     * @var string[] Where free disk space is measured: the system, the sites and
     * MySQL's data. Paths on the same filesystem are reported once, under the
     * first of them.
     */
    public const DISK_PATHS = ['/', '/home', '/var/lib/mysql'];

    /**
     * @var int Free space is rounded down to this (100 MB). The hub stores a
     * report's content once for every report that is identical, so a value
     * that changes every hour would make every report take its own space.
     */
    public const DISK_FREE_ROUNDING_BYTES = 104857600;

    /**
     * @var string Touched after every `apt update` where all repositories were
     * fetched without errors (APT::Update::Post-Invoke-Success in
     * /etc/apt/apt.conf.d/15update-stamp, from update-notifier-common). A
     * repository that has gone away or whose signing key has expired makes
     * every update fail, and this file stops being touched.
     */
    public const APT_UPDATE_SUCCESS_STAMP = '/var/lib/apt/periodic/update-success-stamp';

    /**
     * @var string apt's log of every install, upgrade and removal, rotated
     * monthly into history.log.1.gz and so on. Readable by every user.
     */
    public const APT_HISTORY_LOG = '/var/log/apt/history.log';

    /**
     * @var int How many of apt's latest history entries are sent
     */
    public const APT_HISTORY_ENTRIES = 10;

    /**
     * @var string[] Glob patterns that find Craft installs on a Forge server
     * (each site's folder, and Envoyer-style releases), so the hub can list
     * the ones that are not onboarded
     */
    public const DEFAULT_CRAFT_INSTALL_PATTERNS = [
        '/home/*/*/craft',
        '/home/*/*/current/craft',
    ];

    // Private Properties
    // =========================================================================

    /**
     * @var string Prefix for every file path (empty on a real server)
     */
    private string $_root;

    /**
     * @var Closure|null Returns the output of `apt list` with the option it's
     * given, `--upgradable` or `--installed` (tests only)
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

        $this->addIfCollected($data, 'public_ipv4', 'server.public-ipv4', fn() => $this->_publicIpv4());

        $this->addIfCollected($data, 'os', 'server.os', fn() => $this->_osRelease());
        $this->addIfCollected($data, 'kernel', 'server.kernel', fn() => php_uname('r'));
        $this->addIfCollected($data, 'booted_at', 'server.uptime', fn() => $this->bootedAt());
        $this->addIfCollected($data, 'reboot_required', 'server.reboot-required', fn() => $this->_rebootRequired());
        $this->addIfCollected($data, 'dpkg', 'server.dpkg', fn() => $this->_dpkg());
        $this->addIfCollected($data, 'upgrades', 'server.upgrades', fn() => $this->_upgrades());
        $this->addIfCollected($data, 'local_packages', 'server.local-packages', fn() => $this->_localPackages());
        $this->addIfCollected($data, 'apt_sources', 'server.apt-sources', fn() => $this->_aptSources());
        $this->addIfCollected($data, 'apt_lists_updated_at', 'server.apt-lists-updated', fn() => $this->_aptListsUpdatedAt());
        $this->addIfCollected($data, 'apt_history', 'server.apt-history', fn() => $this->_aptHistory());
        $this->addIfCollected($data, 'disks', 'server.disks', fn() => $this->_disks());
        $this->addIfCollected($data, 'php_fpm', 'server.php-fpm', fn() => $this->_sectionOf(new PhpFpmCollector($this->_root)));
        $this->addIfCollected($data, 'nginx', 'server.nginx', fn() => $this->_sectionOf(new NginxCollector($this->_root)));
        $this->addIfCollected($data, 'crontab', 'server.crontab', fn() => $this->_sectionOf(new CrontabCollector($this->_root)));
        $this->addIfCollected($data, 'supervisor', 'server.supervisor', fn() => $this->_sectionOf(new SupervisorCollector($this->_root)));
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

    /**
     * The public IPv4 addresses among the server's network interfaces, in
     * the order the interfaces come, as net_get_interfaces() returns them.
     * Private, loopback, link-local and reserved addresses are left out, and
     * so are carrier-grade NAT addresses (100.64.0.0/10), which Tailscale
     * uses. A server behind NAT (AWS, say) has none.
     *
     * @param array<mixed> $interfaces
     * @return string[]
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function publicIpv4(array $interfaces): array
    {
        $addresses = [];

        foreach ($interfaces as $interface) {
            foreach ((array)($interface['unicast'] ?? []) as $unicast) {
                $address = $unicast['address'] ?? null;

                if (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    continue;
                }

                // 100.64.0.0/10
                if ((ip2long($address) & 0xFFC00000) === 0x64400000) {
                    continue;
                }

                $addresses[] = $address;
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * The installed packages that `apt list --installed` marks "local": no
     * repository the server uses has their installed version, and none has
     * a newer one, so apt never updates them. A package from a repository
     * that has since been removed, or a .deb installed by hand.
     *
     * @param string $output
     * @return array<int, array{name: string, architecture: string, version: string}>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseAptLocal(string $output): array
    {
        $packages = [];

        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^(?<name>[^\/\s]+)\/\S+\s+(?<version>\S+)\s+(?<architecture>\S+)\s+\[installed,local\]/', trim($line), $matches)) {
                $packages[] = [
                    'name' => $matches['name'],
                    'architecture' => $matches['architecture'],
                    'version' => $matches['version'],
                ];
            }
        }

        return $packages;
    }

    /**
     * Parses apt's history log into its entries, newest first: when each
     * started (in UTC), the program that ran apt, how many packages it
     * installed, upgraded and removed, and whether it failed. Command lines
     * aren't kept, only the program's name.
     *
     * @param string $contents
     * @param DateTimeZone $timezone the server's, which apt writes the times in
     * @return array<int, array{started_at: string, tool: string|null, installed: int, upgraded: int, removed: int, failed: bool}>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseAptHistory(string $contents, DateTimeZone $timezone): array
    {
        $entries = [];

        foreach (preg_split('/\n\s*\n/', trim($contents)) ?: [] as $block) {
            $fields = [];

            foreach (explode("\n", $block) as $line) {
                if (preg_match('/^(?<key>[A-Za-z-]+):\s*(?<value>.*)$/', trim($line), $matches)) {
                    $fields[$matches['key']] = $matches['value'];
                }
            }

            // "2026-12-03  06:25:12", with two spaces
            $startedAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)preg_replace('/\s+/', ' ', $fields['Start-Date'] ?? ''), $timezone);

            if ($startedAt === false) {
                continue;
            }

            $command = trim($fields['Commandline'] ?? '');

            $entries[] = [
                'started_at' => $startedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'tool' => $command === '' ? null : basename((string)strtok($command, ' ')),
                'installed' => self::_countPackages($fields['Install'] ?? ''),
                'upgraded' => self::_countPackages($fields['Upgrade'] ?? ''),
                'removed' => self::_countPackages($fields['Remove'] ?? '') + self::_countPackages($fields['Purge'] ?? ''),
                'failed' => isset($fields['Error']),
            ];
        }

        // Later in the log is newer, also within the same second (usort() keeps the order of equal entries)
        $entries = array_reverse($entries);
        usort($entries, fn(array $a, array $b) => strcmp($b['started_at'], $a['started_at']));

        return $entries;
    }

    /**
     * Parses an apt sources file into its enabled binary repositories, one
     * entry per URI and suite. Source-code repositories (deb-src), disabled
     * entries and comments are left out.
     *
     * Two formats: one line per repository in sources.list and *.list
     * ("deb [signed-by=…] https://nginx.org/packages/ubuntu noble nginx"), and
     * deb822 stanzas in *.sources ("Types:", "URIs:", "Suites:", …), which
     * Ubuntu uses since 24.04.
     *
     * @param string $contents
     * @param bool $isDeb822 true for a *.sources file
     * @return array<int, array{uri: string, suite: string, components: string[]}>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseAptSources(string $contents, bool $isDeb822): array
    {
        if ($isDeb822) {
            return self::_parseDeb822Sources($contents);
        }

        $sources = [];

        foreach (explode("\n", $contents) as $line) {
            $line = trim((string)preg_replace('/#.*$/', '', $line));

            if (!preg_match('/^deb\s+(?:\[[^\]]*\]\s*)?(\S+)\s+(\S+)(.*)$/', $line, $matches)) {
                continue;
            }

            $sources[] = self::_source($matches[1], $matches[2], self::_words($matches[3]));
        }

        return $sources;
    }

    /**
     * When the server booted, rounded down to the minute so the value (and so
     * the report) does not change between runs. Also sent by check-ins, so
     * the hub notices a reboot.
     *
     * @return string
     * @throws RuntimeException if /proc/uptime can't be read
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function bootedAt(): string
    {
        $uptime = (float)explode(' ', $this->_read('/proc/uptime'))[0];
        $bootedAt = ($this->_now ?? time()) - (int)$uptime;

        return gmdate('Y-m-d\TH:i:00\Z', $bootedAt - $bootedAt % 60);
    }

    // Private Methods
    // =========================================================================

    /**
     * Parses deb822 stanzas (see parseAptSources()).
     *
     * @param string $contents
     * @return array<int, array{uri: string, suite: string, components: string[]}>
     */
    private static function _parseDeb822Sources(string $contents): array
    {
        // A comment line doesn't end a stanza; only a blank line does
        $lines = array_filter(explode("\n", $contents), fn(string $line) => !str_starts_with(ltrim($line), '#'));
        $sources = [];

        foreach (preg_split('/\n\s*\n/', implode("\n", $lines)) ?: [] as $stanza) {
            $fields = [];
            $field = null;

            foreach (explode("\n", $stanza) as $line) {
                if (preg_match('/^([A-Za-z0-9-]+):(.*)$/', $line, $matches)) {
                    $field = strtolower($matches[1]);
                    $fields[$field] = trim($matches[2]);
                    continue;
                }

                // A value can continue on indented lines
                if ($field !== null && preg_match('/^\s+\S/', $line)) {
                    $fields[$field] .= ' ' . trim($line);
                }
            }

            $isEnabled = !in_array(strtolower($fields['enabled'] ?? 'yes'), ['no', 'false', 'off', '0', 'disable', 'without'], true);

            if (!$isEnabled || !in_array('deb', self::_words($fields['types'] ?? ''), true)) {
                continue;
            }

            $components = self::_words($fields['components'] ?? '');

            foreach (self::_words($fields['uris'] ?? '') as $uri) {
                foreach (self::_words($fields['suites'] ?? '') as $suite) {
                    $sources[] = self::_source($uri, $suite, $components);
                }
            }
        }

        return $sources;
    }

    /**
     * One repository. The URI loses any user name, password, query and
     * fragment, which is where private repositories keep their credentials.
     *
     * @param string $uri
     * @param string $suite
     * @param string[] $components
     * @return array{uri: string, suite: string, components: string[]}
     */
    private static function _source(string $uri, string $suite, array $components): array
    {
        $uri = (string)preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@]*@#i', '$1', $uri);
        $uri = (string)preg_replace('/[?#].*$/', '', $uri);

        return [
            'uri' => rtrim($uri, '/'),
            'suite' => $suite,
            'components' => $components,
        ];
    }

    /**
     * @param string $value
     * @return string[]
     */
    private static function _words(string $value): array
    {
        return preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The packages in a history entry's list, like "openssl:amd64 (3.0.2-0ubuntu1.18, 3.0.2-0ubuntu1.19), libssl3:amd64 (…)".
     *
     * @param string $list
     * @return int
     */
    private static function _countPackages(string $list): int
    {
        return (int)preg_match_all('/(?:^|, )[^\s,()]+:[^\s,()]+ \(/', $list);
    }

    /**
     * The server's public IPv4 addresses (see publicIpv4()), for connecting
     * to it with ssh.
     *
     * @return string[]
     * @throws RuntimeException
     */
    private function _publicIpv4(): array
    {
        if (!function_exists('net_get_interfaces')) {
            throw new RuntimeException('net_get_interfaces() is disabled.');
        }

        return self::publicIpv4((array)net_get_interfaces());
    }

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
        return self::parseAptUpgradable($this->_aptList('--upgradable'));
    }

    /**
     * The installed packages no repository provides (see parseAptLocal()),
     * or null when apt has no package lists: then it calls every package
     * local, as in a Docker image that deleted them.
     *
     * @return array<int, array{name: string, architecture: string, version: string}>|null
     */
    private function _localPackages(): ?array
    {
        if ((glob($this->_root . '/var/lib/apt/lists/*_Packages*') ?: []) === []) {
            return null;
        }

        return self::parseAptLocal($this->_aptList('--installed'));
    }

    /**
     * apt's latest history entries (see parseAptHistory()), from this
     * month's log and, when that has too few, last month's. Empty when apt
     * has no history.
     *
     * @return array<int, array{started_at: string, tool: string|null, installed: int, upgraded: int, removed: int, failed: bool}>
     * @throws RuntimeException
     */
    private function _aptHistory(): array
    {
        $timezone = $this->_serverTimezone();
        $log = $this->_root . self::APT_HISTORY_LOG;
        $entries = file_exists($log) ? self::parseAptHistory($this->_read(self::APT_HISTORY_LOG), $timezone) : [];

        if (count($entries) < self::APT_HISTORY_ENTRIES && is_readable($log . '.1.gz')) {
            $previous = @gzdecode((string)@file_get_contents($log . '.1.gz'));

            if (is_string($previous)) {
                array_push($entries, ...self::parseAptHistory($previous, $timezone));
            }
        }

        return array_slice($entries, 0, self::APT_HISTORY_ENTRIES);
    }

    /**
     * The server's time zone, which apt's history uses: /etc/timezone, or
     * the zone /etc/localtime links to (newer releases have only that), or
     * UTC.
     *
     * @return DateTimeZone
     */
    private function _serverTimezone(): DateTimeZone
    {
        $name = trim((string)@file_get_contents($this->_root . '/etc/timezone'));

        if ($name === '') {
            $link = @readlink($this->_root . '/etc/localtime');
            $name = is_string($link) && str_contains($link, 'zoneinfo/') ? substr($link, strpos($link, 'zoneinfo/') + 9) : 'UTC';
        }

        try {
            return new DateTimeZone($name);
        } catch (Exception) {
            return new DateTimeZone('UTC');
        }
    }

    /**
     * The output of `apt list` with an option.
     *
     * @param string $option
     * @return string
     * @throws RuntimeException
     */
    private function _aptList(string $option): string
    {
        return (string)($this->_aptLister !== null ? ($this->_aptLister)($option) : $this->_runAptList($option));
    }

    /**
     * Runs `apt list --upgradable` or `apt list --installed`, which need no
     * root: they read the package lists that apt's daily timer keeps up to
     * date.
     *
     * @param string $option
     * @return string
     * @throws RuntimeException
     */
    private function _runAptList(string $option): string
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('proc_open() is disabled, so apt cannot be run.');
        }

        $process = proc_open(
            ['apt', 'list', $option],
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
                throw new RuntimeException("apt list {$option} took longer than {$this->_aptTimeout} seconds.");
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
            throw new RuntimeException("apt list {$option} failed: " . trim($errors));
        }

        return $output;
    }

    /**
     * The repositories in /etc/apt/sources.list and /etc/apt/sources.list.d.
     *
     * @return array<int, array{uri: string, suite: string, components: string[]}>
     */
    private function _aptSources(): array
    {
        // apt only reads *.list and *.sources there; *.save and *.distUpgrade are backups
        $files = array_filter(
            glob($this->_root . '/etc/apt/sources.list.d/*') ?: [],
            fn(string $file) => str_ends_with($file, '.list') || str_ends_with($file, '.sources'),
        );
        sort($files);

        $sources = [];

        // sources.list is only a comment on newer releases, and may be gone
        foreach (array_merge([$this->_root . '/etc/apt/sources.list'], $files) as $file) {
            if (!file_exists($file)) {
                continue;
            }

            $contents = @file_get_contents($file);

            if ($contents === false) {
                $this->addError('server.apt-sources', 'Could not read ' . substr($file, strlen($this->_root)) . '.');
                continue;
            }

            array_push($sources, ...self::parseAptSources($contents, str_ends_with($file, '.sources')));
        }

        // The same repository can be in more than one file
        return array_values(array_unique($sources, SORT_REGULAR));
    }

    /**
     * When apt last refreshed its package lists from every repository without
     * errors, or null if it never has (or the stamp isn't used on this system).
     *
     * @return string|null
     */
    private function _aptListsUpdatedAt(): ?string
    {
        $stamp = $this->_root . self::APT_UPDATE_SUCCESS_STAMP;

        if (!file_exists($stamp)) {
            return null;
        }

        return gmdate('Y-m-d\TH:i:s\Z', (int)filemtime($stamp));
    }

    /**
     * Total and free space on the filesystems holding DISK_PATHS. Free space
     * is what an unprivileged user can still use, so it reaches 0 while root
     * still has its reserved blocks.
     *
     * @return array<int, array{path: string, total_bytes: int, free_bytes: int}>
     */
    private function _disks(): array
    {
        $disks = [];

        foreach (self::DISK_PATHS as $path) {
            $stat = @stat($this->_root . $path);

            if ($stat === false || isset($disks[$stat['dev']])) {
                continue;
            }

            $total = disk_total_space($this->_root . $path);
            $free = disk_free_space($this->_root . $path);

            if ($total === false || $free === false) {
                continue;
            }

            $disks[$stat['dev']] = [
                'path' => $path,
                'total_bytes' => (int)$total,
                // Rounded down, so the report doesn't change every hour as logs grow
                'free_bytes' => (int)$free - (int)$free % self::DISK_FREE_ROUNDING_BYTES,
            ];
        }

        return array_values($disks);
    }

    /**
     * The section another collector collects (PHP-FPM, nginx, the crontab,
     * Supervisor), whose errors become this collector's. If it throws, the
     * errors it recorded before are kept, and addIfCollected() records the
     * exception.
     *
     * @param Collector $collector
     * @return array<mixed>
     */
    private function _sectionOf(Collector $collector): array
    {
        try {
            return $collector->collect();
        } finally {
            foreach ($collector->getErrors() as $error) {
                $this->addError($error['collector'], $error['message']);
            }
        }
    }

    /**
     * Craft installs on this server, found through the configured patterns,
     * with symlinks resolved (see _realInstallPath()).
     *
     * @return string[]
     */
    private function _craftInstalls(): array
    {
        // Resolved too, for a root that is itself behind a symlink (/tmp on macOS, in tests)
        $root = $this->_root === '' ? '' : rtrim((string)realpath($this->_root), '/');
        $installs = [];

        foreach ($this->_craftInstallPatterns as $pattern) {
            foreach (glob($this->_root . $pattern) ?: [] as $craft) {
                $installs[] = $this->_realInstallPath(dirname($craft), $root);
            }
        }

        $installs = array_values(array_unique($installs));
        sort($installs);

        return $installs;
    }

    /**
     * An install's folder with symlinks resolved, the way PHP resolves the
     * path Craft takes its @root from, so the hub can match it with the site
     * that reports from it: a folder that links to the real one
     * (/home/webdev/example.dk to /var/www/example.dk), or a "current" link
     * to the latest release. The folder as found when it can't be resolved,
     * or resolves to somewhere outside the root.
     *
     * @param string $folder
     * @param string $root The root, resolved
     * @return string
     */
    private function _realInstallPath(string $folder, string $root): string
    {
        $real = realpath($folder);

        if ($real !== false && ($root === '' || str_starts_with($real, $root . '/'))) {
            return substr($real, strlen($root));
        }

        return substr($folder, strlen($this->_root));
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
