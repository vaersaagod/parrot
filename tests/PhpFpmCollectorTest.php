<?php

namespace vaersaagod\tortugaclient\tests;

use PHPUnit\Framework\TestCase;
use vaersaagod\tortugaclient\collectors\PhpFpmCollector;

/**
 * The PHP-FPM configuration, from a real Debian layout and from small
 * hand-written ones in a fake filesystem root.
 */
class PhpFpmCollectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/tortuga-client-test-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rw ' . escapeshellarg($this->root) . '; rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * PHP 8.5 from sury in a Debian 13 container (see tests/fixtures/README.md).
     */
    public function testReadsARealConfiguration(): void
    {
        $collector = new PhpFpmCollector(__DIR__ . '/fixtures/php-fpm/debian-13');
        $section = $collector->collect();

        $this->assertSame([], $collector->getErrors());
        $this->assertCount(1, $section['versions']);

        $config = $section['versions'][0];
        $this->assertSame('8.5', $config['version']);
        $this->assertCount(107, $config['ini']);
        $this->assertSame('1024M', $config['ini']['memory_limit']);
        $this->assertSame('Off', $config['ini']['expose_php']);
        // php.ini says -1, and conf.d/20-assert.ini, read later, says 1
        $this->assertSame('1', $config['ini']['zend.assertions']);
        $this->assertCount(49, $config['extensions']);
        $this->assertContains('redis', $config['extensions']);
        $this->assertSame(['daemonize' => 'no', 'error_log' => '/dev/stdout', 'pid' => '/run/php/php8.5-fpm.pid'], $config['global']);
        $this->assertSame('www', $config['pools'][0]['name']);
        $this->assertSame('dynamic', $config['pools'][0]['settings']['pm']);
        $this->assertSame('8', $config['pools'][0]['settings']['pm.max_children']);
        $this->assertSame([], $config['pools'][0]['ini']);
        $this->assertSame(hash('sha256', (string)json_encode($section['versions'])), $section['hash']);
    }

    public function testReadsEveryVersionWithItsPools(): void
    {
        $this->putVersion('8.3', php: "memory_limit = 256M\n", pools: <<<'CONF'
            [www]
            user = forge
            pm = ondemand
            request_terminate_timeout = 60
            php_value[memory_limit] = 512M
            php_admin_value[memory_limit] = 1G
            php_admin_flag[display_errors] = off
            env[DB_PASSWORD] = not-for-the-hub

            [isolated]
            user = isolated
            pm = dynamic
            CONF);
        $this->putVersion('8.1', php: "memory_limit = 128M\n");
        // Only the CLI is installed for 7.4, so it has no FPM to report
        $this->put('/etc/php/7.4/cli/php.ini', "memory_limit = -1\n");

        $section = (new PhpFpmCollector($this->root))->collect();

        $this->assertSame(['8.1', '8.3'], array_column($section['versions'], 'version'));
        $this->assertSame('256M', $section['versions'][1]['ini']['memory_limit']);
        $this->assertSame([
            [
                'name' => 'www',
                'settings' => ['pm' => 'ondemand', 'request_terminate_timeout' => '60', 'user' => 'forge'],
                // php_admin_value wins over php_value
                'ini' => ['display_errors' => 'off', 'memory_limit' => '1G'],
            ],
            ['name' => 'isolated', 'settings' => ['pm' => 'dynamic', 'user' => 'isolated'], 'ini' => []],
        ], $section['versions'][1]['pools']);
        $this->assertStringNotContainsString('not-for-the-hub', (string)json_encode($section));
    }

    public function testReadsExtensionsByName(): void
    {
        $parsed = PhpFpmCollector::parseIni(<<<'INI'
            ; priority=10
            zend_extension=/usr/lib/php/20230831/opcache.so
            extension=redis.so
            extension = "igbinary"
            ;extension=xdebug.so
            opcache.jit = tracing
            INI);

        $this->assertSame(['opcache', 'redis', 'igbinary'], $parsed['extensions']);
        $this->assertSame(['opcache.jit' => 'tracing'], $parsed['settings']);
    }

    public function testHidesSecrets(): void
    {
        $this->putVersion('8.3', php: <<<'INI'
            session.save_handler = redis
            session.save_path = "tcp://127.0.0.1:6379?auth=hunter2"
            mysqli.default_pw = hunter2
            mysqli.default_user =
            newrelic.license = "hunter2"
            blackfire.server_token = hunter2
            sendmail_path = /usr/sbin/sendmail -t -i
            INI, pools: <<<'CONF'
            [www]
            php_admin_value[mysqli.default_pw] = hunter2
            CONF);

        $section = (new PhpFpmCollector($this->root))->collect();
        $config = $section['versions'][0];

        $this->assertStringNotContainsString('hunter2', (string)json_encode($section));
        $this->assertSame('redis', $config['ini']['session.save_handler']);
        $this->assertSame(PhpFpmCollector::HIDDEN, $config['ini']['session.save_path']);
        $this->assertSame(PhpFpmCollector::HIDDEN, $config['ini']['mysqli.default_pw']);
        $this->assertSame(PhpFpmCollector::HIDDEN, $config['ini']['newrelic.license']);
        $this->assertSame(PhpFpmCollector::HIDDEN, $config['ini']['blackfire.server_token']);
        $this->assertSame('', $config['ini']['mysqli.default_user']);
        $this->assertSame('/usr/sbin/sendmail -t -i', $config['ini']['sendmail_path']);
        $this->assertSame(PhpFpmCollector::HIDDEN, $config['pools'][0]['ini']['mysqli.default_pw']);
    }

    public function testHidesConnectionStringsHoweverTheyAreWritten(): void
    {
        $settings = PhpFpmCollector::redact([
            'a' => 'tcp://127.0.0.1:6379?auth=hunter2',
            'b' => 'tcp://127.0.0.1:6379?weight=1&auth[]=forge&auth[]=hunter2',
            'c' => '127.0.0.1:6379?prefix=sess_&redis_password=hunter2',
            'd' => 'unix:///run/redis/redis.sock?persistent=1&auth=hunter2',
            'e' => 'https://forge:hunter2@example.com/',
            'session.save_path' => '/var/lib/php/sessions',
            'include_path' => '.:/usr/share/php',
            'error_reporting' => 'E_ALL & ~E_DEPRECATED',
        ]);

        $this->assertStringNotContainsString('hunter2', (string)json_encode($settings));
        $this->assertSame('/var/lib/php/sessions', $settings['session.save_path']);
        $this->assertSame('.:/usr/share/php', $settings['include_path']);
        $this->assertSame('E_ALL & ~E_DEPRECATED', $settings['error_reporting']);
    }

    public function testReportsTheRestWhenAFileCannotBeRead(): void
    {
        $this->putVersion('8.3', php: "memory_limit = 256M\n");
        $this->put('/etc/php/8.3/fpm/conf.d/20-redis.ini', "extension=redis.so\n");
        $this->put('/etc/php/8.3/fpm/conf.d/30-secret.ini', "extension=secret.so\n");
        chmod($this->root . '/etc/php/8.3/fpm/conf.d/30-secret.ini', 0);

        $collector = new PhpFpmCollector($this->root);
        $section = $collector->collect();

        $this->assertSame(['redis'], $section['versions'][0]['extensions']);
        $this->assertSame([['collector' => 'server.php-fpm', 'message' => 'Could not read /etc/php/8.3/fpm/conf.d/30-secret.ini.']], $collector->getErrors());
    }

    public function testHashChangesWithTheConfiguration(): void
    {
        $this->putVersion('8.3', php: "memory_limit = 256M\n");
        $before = (new PhpFpmCollector($this->root))->collect()['hash'];

        $this->assertSame($before, (new PhpFpmCollector($this->root))->collect()['hash']);

        $this->put('/etc/php/8.3/fpm/php.ini', "memory_limit = 512M\n");

        $this->assertNotSame($before, (new PhpFpmCollector($this->root))->collect()['hash']);
    }

    private function putVersion(string $version, string $php, string $pools = "[www]\npm = dynamic\n"): void
    {
        $this->put("/etc/php/$version/fpm/php.ini", $php);
        $this->put("/etc/php/$version/fpm/pool.d/www.conf", $pools);
        $this->put("/etc/php/$version/fpm/php-fpm.conf", "[global]\npid = /run/php/php$version-fpm.pid\ninclude=/etc/php/$version/fpm/pool.d/*.conf\n");
    }

    private function put(string $path, string $contents): void
    {
        if (!is_dir(dirname($this->root . $path))) {
            mkdir(dirname($this->root . $path), 0777, true);
        }

        file_put_contents($this->root . $path, $contents);
    }
}
