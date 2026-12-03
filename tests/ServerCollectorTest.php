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
        $this->put(ServerCollector::APT_UPDATE_SUCCESS_STAMP, '');
        touch($this->root . ServerCollector::APT_UPDATE_SUCCESS_STAMP, (int)strtotime('2026-12-02 06:31:07 UTC'));
        mkdir($this->root . '/var/lib/mysql', 0777, true);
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
        $this->assertSame('2026-12-02T06:31:07Z', $server['apt_lists_updated_at']);
        $this->assertSame([], $server['apt_sources']);

        // /, /home and /var/lib/mysql are on one filesystem here, so it's reported once
        $this->assertCount(1, $server['disks']);
        $this->assertSame('/', $server['disks'][0]['path']);
        $this->assertGreaterThan(0, $server['disks'][0]['total_bytes']);
        $this->assertGreaterThanOrEqual($server['disks'][0]['free_bytes'], $server['disks'][0]['total_bytes']);
        $this->assertSame(0, $server['disks'][0]['free_bytes'] % ServerCollector::DISK_FREE_ROUNDING_BYTES);

        // No PHP-FPM in the fake root; PhpFpmCollectorTest covers the rest
        $this->assertSame([], $server['php_fpm']['versions']);
    }

    public function testHasNoAptListsUpdateTimeWithoutTheStamp(): void
    {
        $server = (new ServerCollector(root: $this->root, aptLister: fn() => ''))->collect();

        $this->assertArrayHasKey('apt_lists_updated_at', $server);
        $this->assertNull($server['apt_lists_updated_at']);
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
     * The repositories configured on the captured servers, as
     * "uri suite components". 22.04 has only one-line files; from 24.04 the
     * Ubuntu archive is in deb822 format (ubuntu.sources).
     *
     * @return array<string, array{string, string[]}>
     */
    public static function aptSourceCaptures(): array
    {
        return [
            'Ubuntu 22.04' => ['22.04', [
                'http://mirrors.digitalocean.com/ubuntu jammy main restricted',
                'http://mirrors.digitalocean.com/ubuntu jammy-updates main restricted',
                'http://mirrors.digitalocean.com/ubuntu jammy universe',
                'http://mirrors.digitalocean.com/ubuntu jammy-updates universe',
                'http://mirrors.digitalocean.com/ubuntu jammy multiverse',
                'http://mirrors.digitalocean.com/ubuntu jammy-updates multiverse',
                'http://mirrors.digitalocean.com/ubuntu jammy-backports main restricted universe multiverse',
                'http://security.ubuntu.com/ubuntu jammy-security main restricted',
                'http://security.ubuntu.com/ubuntu jammy-security universe',
                'http://security.ubuntu.com/ubuntu jammy-security multiverse',
                'https://repos.insights.digitalocean.com/apt/do-agent main main',
                'https://repos-droplet.digitalocean.com/apt/droplet-agent main main',
                'https://nginx.org/packages/ubuntu jammy nginx',
                'https://deb.nodesource.com/node_18.x nodistro main',
                'https://ppa.launchpadcontent.net/ondrej/php/ubuntu jammy main',
                'https://packages.sury.org/php jammy main',
                'https://packages.redis.io/deb jammy main',
            ]],
            'Ubuntu 24.04' => ['24.04', [
                'https://repos.insights.digitalocean.com/apt/do-agent main main',
                'https://repos-droplet.digitalocean.com/apt/droplet-agent main main',
                'http://repo.mysql.com/apt/ubuntu noble mysql-8.4-lts mysql-tools',
                'https://nginx.org/packages/mainline/ubuntu noble nginx',
                'https://deb.nodesource.com/node_22.x nodistro main',
                'https://packages.sury.org/php noble main',
                'https://packages.redis.io/deb noble main',
                'http://mirrors.digitalocean.com/ubuntu noble main universe restricted multiverse',
                'http://mirrors.digitalocean.com/ubuntu noble-updates main universe restricted multiverse',
                'http://mirrors.digitalocean.com/ubuntu noble-backports main universe restricted multiverse',
                'http://security.ubuntu.com/ubuntu noble-security main universe restricted multiverse',
            ]],
            'Ubuntu 26.04' => ['26.04', [
                'https://nginx.org/packages/mainline/ubuntu resolute nginx',
                'https://deb.nodesource.com/node_22.x nodistro main',
                'https://packages.sury.org/php resolute main',
                'https://packages.redis.io/deb resolute main',
                'https://mirror.hetzner.com/ubuntu/packages resolute main universe restricted multiverse',
                'https://mirror.hetzner.com/ubuntu/packages resolute-updates main universe restricted multiverse',
                'https://mirror.hetzner.com/ubuntu/packages resolute-backports main universe restricted multiverse',
                'https://mirror.hetzner.com/ubuntu/security resolute-security main universe restricted multiverse',
            ]],
        ];
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('aptSourceCaptures')]
    public function testReadsAptSourcesOnRealUbuntuServers(string $release, array $expected): void
    {
        if ($release === '22.04') {
            $this->put('/etc/apt/sources.list', $this->fixture("apt/sources-ubuntu-$release.list"));
        } else {
            $this->put('/etc/apt/sources.list.d/captured.list', $this->fixture("apt/sources-ubuntu-$release.list"));
            $this->put('/etc/apt/sources.list.d/ubuntu.sources', $this->fixture("apt/sources-ubuntu-$release.sources"));
        }

        // A backup left by add-apt-repository, which apt ignores
        $this->put('/etc/apt/sources.list.d/old.list.save', "deb http://old.example.com/ubuntu jammy main\n");

        $collector = new ServerCollector(root: $this->root, aptLister: fn() => '');
        $server = $collector->collect();

        $this->assertNotContains('server.apt-sources', array_column($collector->getErrors(), 'collector'));
        $this->assertSame($expected, array_map(
            fn(array $source) => trim("{$source['uri']} {$source['suite']} " . implode(' ', $source['components'])),
            $server['apt_sources'],
        ));
    }

    public function testParsesOneLineAptSources(): void
    {
        $sources = ServerCollector::parseAptSources(implode("\n", [
            '# deb http://commented.example.com/ubuntu noble main',
            'deb-src http://source.example.com/ubuntu noble main',
            'deb [ arch=amd64 signed-by=/etc/apt/keyrings/a.gpg ] http://a.example.com/ubuntu/ noble main contrib # stable',
            'deb https://user:s3cret@private.example.com/apt/?token=abc123 stable main',
            '',
        ]), false);

        $this->assertSame([
            ['uri' => 'http://a.example.com/ubuntu', 'suite' => 'noble', 'components' => ['main', 'contrib']],
            ['uri' => 'https://private.example.com/apt', 'suite' => 'stable', 'components' => ['main']],
        ], $sources);
    }

    public function testParsesDeb822AptSources(): void
    {
        $sources = ServerCollector::parseAptSources(<<<'SOURCES'
            Types: deb deb-src
            URIs: http://a.example.com/ubuntu http://b.example.com/ubuntu
            # A comment inside a stanza
            Suites: noble noble-updates
            Components: main
             universe

            Types: deb
            Enabled: no
            URIs: http://disabled.example.com/ubuntu
            Suites: noble
            Components: main

            Types: deb-src
            URIs: http://source.example.com/ubuntu
            Suites: noble
            Components: main

            types: deb
            uris: https://flat.example.com/repo/
            suites: ./
            SOURCES, true);

        $this->assertSame([
            ['uri' => 'http://a.example.com/ubuntu', 'suite' => 'noble', 'components' => ['main', 'universe']],
            ['uri' => 'http://a.example.com/ubuntu', 'suite' => 'noble-updates', 'components' => ['main', 'universe']],
            ['uri' => 'http://b.example.com/ubuntu', 'suite' => 'noble', 'components' => ['main', 'universe']],
            ['uri' => 'http://b.example.com/ubuntu', 'suite' => 'noble-updates', 'components' => ['main', 'universe']],
            ['uri' => 'https://flat.example.com/repo', 'suite' => './', 'components' => []],
        ], $sources);
    }

    public function testListsARepositoryOnce(): void
    {
        $this->put('/etc/apt/sources.list', "deb https://packages.sury.org/php/ noble main\n");
        $this->put('/etc/apt/sources.list.d/php.list', "deb [signed-by=/usr/share/keyrings/sury.gpg] https://packages.sury.org/php noble main\n");

        $server = (new ServerCollector(root: $this->root, aptLister: fn() => ''))->collect();

        $this->assertSame([['uri' => 'https://packages.sury.org/php', 'suite' => 'noble', 'components' => ['main']]], $server['apt_sources']);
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
