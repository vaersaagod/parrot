<?php

namespace vaersaagod\tortugaclient\tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use vaersaagod\tortugaclient\collectors\ServerCollector;

/**
 * The server collector against fixture files, with a fake filesystem root.
 */
class ServerCollectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/tortuga-client-test-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * Captured on our servers on 2026-12-02 (see tests/fixtures/README.md).
     * The counts are the "install ok installed" entries in the dpkg status
     * file and the package lines in the `apt list --upgradable` output.
     *
     * @return array<string, array{string, string, int, int}>
     */
    public static function ubuntuCaptures(): array
    {
        return [
            'Ubuntu 22.04' => ['22.04', 'jammy', 938, 36],
            'Ubuntu 24.04' => ['24.04', 'noble', 1017, 63],
            'Ubuntu 26.04' => ['26.04', 'resolute', 946, 34],
        ];
    }

    #[DataProvider('ubuntuCaptures')]
    public function testCollectsRealUbuntuServers(string $release, string $codename, int $installed, int $upgradable): void
    {
        $this->putUbuntuCapture($release);

        $collector = new ServerCollector(
            root: $this->root,
            aptLister: fn() => $this->fixture("apt/upgradable-ubuntu-$release.txt"),
        );

        $server = $collector->collect();

        $this->assertSame([], $collector->getErrors());
        $this->assertSame($release, $server['os']['version']);
        $this->assertSame($codename, $server['os']['codename']);
        $this->assertCount($installed, $server['dpkg']['packages']);
        $this->assertCount($upgradable, $server['upgrades']);

        // Every package apt offers to upgrade is in the dpkg list, at the version apt says is installed
        $versions = [];

        foreach ($server['dpkg']['packages'] as $package) {
            $versions[$package['name'] . ':' . $package['architecture']] = $package['version'];
        }

        foreach ($server['upgrades'] as $upgrade) {
            $this->assertSame($upgrade['installed_version'], $versions[$upgrade['name'] . ':' . $upgrade['architecture']] ?? null, $upgrade['name']);
        }

        // Unattended upgrades had installed Ubuntu's security updates; what is
        // left comes from other repositories and the -updates suite
        $this->assertNotContains(true, array_column($server['upgrades'], 'security'));
    }

    public function testParsesUpgradesFromOtherRepositories(): void
    {
        $upgrades = array_column(ServerCollector::parseAptUpgradable($this->fixture('apt/upgradable-ubuntu-24.04.txt')), null, 'name');

        // Oracle's MySQL repository has no suite name
        $this->assertSame([
            'name' => 'mysql-server',
            'architecture' => 'amd64',
            'installed_version' => '8.4.13-1ubuntu24.04',
            'candidate_version' => '8.4.13.1-1ubuntu24.04',
            'suites' => 'unknown',
            'security' => false,
        ], $upgrades['mysql-server']);

        // nginx.org calls its suite "stable", also in the mainline repository
        $this->assertSame(['stable', '1.31.10-1~noble'], [$upgrades['nginx']['suites'], $upgrades['nginx']['candidate_version']]);

        // packages.sury.org, with an epoch and architecture "all"
        $this->assertSame(['noble', 'all', '2:108~exp1+debsuryorg24.04.1+1'], [
            $upgrades['php-common']['suites'],
            $upgrades['php-common']['architecture'],
            $upgrades['php-common']['candidate_version'],
        ]);

        $this->assertSame('noble-updates', $upgrades['openssl']['suites']);
    }

    /**
     * Hand-written in apt's format, since none of the captured servers had a
     * security update pending.
     */
    public function testMarksSecuritySuites(): void
    {
        $upgrades = array_column(ServerCollector::parseAptUpgradable($this->fixture('apt/upgradable-ubuntu-security.txt')), null, 'name');

        $this->assertCount(5, $upgrades);
        $this->assertSame([
            'name' => 'libssl3',
            'architecture' => 'amd64',
            'installed_version' => '3.0.2-0ubuntu1.19',
            'candidate_version' => '3.0.2-0ubuntu1.20',
            'suites' => 'jammy-updates,jammy-security',
            'security' => true,
        ], $upgrades['libssl3']);
        $this->assertFalse($upgrades['tzdata']['security']);
        $this->assertFalse($upgrades['php8.3-fpm']['security'], 'PPA updates are never marked as security updates');
        $this->assertTrue($upgrades['libxml2']['security'], 'Ubuntu Pro (ESM) security suites count');
    }

    public function testParsesInstalledDpkgPackagesOnly(): void
    {
        $packages = ServerCollector::parseDpkgStatus($this->fixture('dpkg/status-debian-13'));

        $names = array_column($packages, 'name');

        $this->assertSame(['adduser', 'apache2-bin', 'libc6', 'libssl3t64', 'nginx', 'zlib1g'], $names);
        $this->assertNotContains('mariadb-client', $names, 'config-files means removed');
        $this->assertSame(['name' => 'zlib1g', 'architecture' => 'arm64', 'version' => '1:1.3.dfsg+really1.3.1-1+b1'], $packages[5]);
    }

    public function testParsesDebianUpgrades(): void
    {
        $upgrades = ServerCollector::parseAptUpgradable($this->fixture('apt/upgradable-debian-13.txt'));

        $this->assertCount(11, $upgrades, 'every line but "Listing..."');
        $this->assertTrue($upgrades[0]['security']);
        $this->assertSame('stable-security', $upgrades[0]['suites']);
    }

    public function testCollectsAServer(): void
    {
        $this->putUbuntuCapture('24.04');
        $this->put('/etc/machine-id', "0123456789abcdef0123456789abcdef\n");
        $this->put('/proc/uptime', "782383.89 752320.85\n");
        $this->put('/var/run/reboot-required', "*** System restart required ***\n");
        // A package adds a line each time it asks for a reboot, so names can repeat
        $this->put('/var/run/reboot-required.pkgs', "linux-image-6.8.0-151-generic\nlinux-base\nlinux-base\n");
        touch($this->root . '/var/run/reboot-required', (int)strtotime('2026-11-25 06:04:12 UTC'));
        $this->put('/home/forge/example.no/craft', '');
        $this->put('/home/forge/other.no/current/craft', '');
        $this->put('/home/forge/not-craft.no/index.php', '');

        $collector = new ServerCollector(
            root: $this->root,
            aptLister: fn() => $this->fixture('apt/upgradable-ubuntu-24.04.txt'),
            craftInstallPatterns: ['/home/*/*/craft', '/home/*/*/current/craft'],
            now: strtotime('2026-12-02 23:05:00 UTC'),
        );

        $server = $collector->collect();

        $this->assertSame([], $collector->getErrors());
        $this->assertSame(hash('sha256', '0123456789abcdef0123456789abcdef'), $server['machine_id_hash']);
        $this->assertSame(['version' => '24.04', 'codename' => 'noble', 'pretty_name' => 'Ubuntu 24.04.5 LTS'], $server['os']);
        // 23:05:00 minus 782383 seconds is 21:45:17 on 2026-11-23, rounded down to the minute
        $this->assertSame('2026-11-23T21:45:00Z', $server['booted_at']);
        $this->assertSame([
            'since' => '2026-11-25T06:04:12Z',
            'packages' => ['linux-image-6.8.0-151-generic', 'linux-base'],
        ], $server['reboot_required']);
        $this->assertCount(1017, $server['dpkg']['packages']);
        $this->assertCount(63, $server['upgrades']);
        $this->assertSame(['/home/forge/example.no', '/home/forge/other.no/current'], $server['craft_installs']);
    }

    public function testDpkgHashDependsOnPackagesNotOnFileOrder(): void
    {
        $status = $this->fixture('dpkg/status-debian-13');
        $reversed = implode("\n\n", array_reverse(preg_split('/\n\s*\n/', trim($status)))) . "\n";

        $this->assertSame($this->dpkgHash($status), $this->dpkgHash($reversed));
        $this->assertNotSame($this->dpkgHash($status), $this->dpkgHash(str_replace('Version: 3.152', 'Version: 3.153', $status)));
    }

    public function testLeavesOutWhatItCannotRead(): void
    {
        $this->put('/etc/machine-id', 'abc');

        $collector = new ServerCollector(
            root: $this->root,
            aptLister: function() {
                throw new \RuntimeException('apt timed out');
            },
        );

        $server = $collector->collect();

        // Missing keys tell the hub to keep what it had; null would mean "nothing there"
        $this->assertArrayNotHasKey('os', $server);
        $this->assertArrayNotHasKey('dpkg', $server);
        $this->assertArrayNotHasKey('upgrades', $server);
        $this->assertArrayHasKey('reboot_required', $server);
        $this->assertNull($server['reboot_required']);
        $this->assertContains(['collector' => 'server.upgrades', 'message' => 'apt timed out'], $collector->getErrors());
        $this->assertContains('server.dpkg', array_column($collector->getErrors(), 'collector'));
    }

    public function testFallsBackToTheHostnameWithoutAMachineId(): void
    {
        $collector = new ServerCollector(root: $this->root, aptLister: fn() => '');

        $server = $collector->collect();

        $this->assertSame(hash('sha256', 'hostname:' . gethostname()), $server['machine_id_hash']);
        $this->assertContains('server.machine-id', array_column($collector->getErrors(), 'collector'));
    }

    private function dpkgHash(string $status): string
    {
        $this->put('/etc/machine-id', 'abc');
        $this->put('/var/lib/dpkg/status', $status);

        return (new ServerCollector(root: $this->root, aptLister: fn() => ''))->collect()['dpkg']['hash'];
    }

    /**
     * The files a captured Ubuntu server provides, except the apt output.
     */
    private function putUbuntuCapture(string $release): void
    {
        $this->put('/etc/machine-id', "00000000000000000000000000000000\n");
        $this->put('/etc/os-release', $this->fixture("os-release/ubuntu-$release"));
        $this->put('/proc/uptime', "3725.50 7000.00\n");
        $this->put('/var/lib/dpkg/status', $this->fixture("dpkg/status-ubuntu-$release.gz"));
    }

    /**
     * Gzipped fixtures (the large dpkg status files) are unzipped.
     */
    private function fixture(string $path): string
    {
        $contents = (string)file_get_contents(__DIR__ . '/fixtures/' . $path);

        return str_ends_with($path, '.gz') ? (string)gzdecode($contents) : $contents;
    }

    private function put(string $path, string $contents): void
    {
        if (!is_dir(dirname($this->root . $path))) {
            mkdir(dirname($this->root . $path), 0777, true);
        }

        file_put_contents($this->root . $path, $contents);
    }
}
