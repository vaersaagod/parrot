<?php

namespace vaersaagod\parrot\tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use vaersaagod\parrot\collectors\SupervisorCollector;

/**
 * The Supervisor programs, from a Forge server's daemons (see
 * tests/fixtures/README.md) and from small hand-written ones in a fake
 * filesystem root.
 */
class SupervisorCollectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/parrot-test-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rwx ' . escapeshellarg($this->root) . '; rm -rf ' . escapeshellarg($this->root));
    }

    public function testSendsForgesDaemonsWithTheirSecretsHidden(): void
    {
        $collector = new SupervisorCollector(__DIR__ . '/fixtures/supervisor/forge');
        $section = $collector->collect();

        $this->assertSame([], $collector->getErrors());
        // Only *.conf, as Supervisor loads them
        $this->assertSame([
            '/etc/supervisor/conf.d/daemon-1234567.conf',
            '/etc/supervisor/conf.d/daemon-2345678.conf',
        ], array_column($section['files'], 'path'));
        $this->assertSame(64, strlen($section['hash']));
        $this->assertSame(
            file_get_contents(__DIR__ . '/fixtures/supervisor/forge/etc/supervisor/conf.d/daemon-1234567.conf'),
            $section['files'][0]['contents'],
        );

        $contents = $section['files'][1]['contents'];

        $this->assertStringContainsString("command=php8.3 artisan horizon --token \"(hidden)\" --tries=3\n", $contents);
        $this->assertStringContainsString("environment=APP_KEY=\"(hidden)\",APP_ENV=\"(hidden)\",REDIS_PASSWORD=(hidden),HOME=\"(hidden)\"\n", $contents);
        $this->assertStringContainsString("process_name=%(program_name)s_%(process_num)02d\n", $contents);
    }

    /**
     * The environment's names stay, so the hub shows what a program is
     * given; its values are left out, like PHP-FPM's env[…].
     */
    public function testHidesEveryEnvironmentValue(): void
    {
        $this->assertSame(
            "[program:a]\nenvironment = APP_ENV=\"(hidden)\",TOKEN=\"%(ENV_TOKEN)s\",LIST=(hidden),EMPTY=\"\"\ncommand=php craft queue/listen --password=(hidden)\n",
            SupervisorCollector::redact("[program:a]\nenvironment = APP_ENV=\"production\",TOKEN=\"%(ENV_TOKEN)s\",LIST=a,b,EMPTY=\"\"\ncommand=php craft queue/listen --password=abc\n"),
        );
    }

    /**
     * Supervisor reads indented lines as the value going on, so an
     * environment spread over several lines is hidden all through.
     */
    public function testHidesAnEnvironmentOverSeveralLines(): void
    {
        $this->assertSame(
            "[program:a]\nenvironment=APP_ENV=\"(hidden)\",\n    STRIPE_SK=\"(hidden)\",\n\tHOME=(hidden)\ncommand=php craft queue/listen\nuser=forge\n",
            SupervisorCollector::redact("[program:a]\nenvironment=APP_ENV=\"production\",\n    STRIPE_SK=\"sk_live_abc\",\n\tHOME=/home/forge\ncommand=php craft queue/listen\nuser=forge\n"),
        );
    }

    /**
     * Supervisor's ini parser takes any case, = or :, and blank and comment
     * lines inside a value that goes on.
     */
    public function testHidesAnEnvironmentWrittenAnyWay(): void
    {
        $this->assertSame(
            "[program:a]\nEnvironment : APP_ENV=\"(hidden)\",\n\n; the key\n    STRIPE_SK=\"(hidden)\"\n# a comment\nuser=forge\n",
            SupervisorCollector::redact("[program:a]\nEnvironment : APP_ENV=\"production\",\n\n; the key\n    STRIPE_SK=\"sk_live_abc\"\n# a comment\nuser=forge\n"),
        );
    }

    public function testIsEmptyWithoutSupervisor(): void
    {
        $collector = new SupervisorCollector($this->root);

        $this->assertSame([], $collector->collect()['files']);
        $this->assertSame([], $collector->getErrors());
    }

    public function testReportsTheRestWhenAFileCannotBeRead(): void
    {
        $this->put('/etc/supervisor/conf.d/a.conf', "[program:a]\n");
        $this->put('/etc/supervisor/conf.d/b.conf', "[program:b]\n");
        chmod($this->root . '/etc/supervisor/conf.d/a.conf', 0);

        $collector = new SupervisorCollector($this->root);

        $this->assertSame(['/etc/supervisor/conf.d/b.conf'], array_column($collector->collect()['files'], 'path'));
        $this->assertSame([['collector' => 'server.supervisor', 'message' => 'Could not read /etc/supervisor/conf.d/a.conf.']], $collector->getErrors());
    }

    /**
     * Left out of the report rather than sent empty, so the hub keeps the
     * programs it has instead of recording that they are gone.
     */
    public function testThrowsWhenTheFolderCannotBeRead(): void
    {
        $this->put('/etc/supervisor/conf.d/a.conf', "[program:a]\n");
        chmod($this->root . '/etc/supervisor/conf.d', 0);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not read /etc/supervisor/conf.d.');

        (new SupervisorCollector($this->root))->collect();
    }

    public function testLeavesOutFilesOverTheLimits(): void
    {
        $this->put('/etc/supervisor/conf.d/000-huge.conf', str_repeat('a', SupervisorCollector::MAX_FILE_BYTES + 1));

        foreach (['001', '002', '003', '004', '005'] as $name) {
            $this->put("/etc/supervisor/conf.d/$name.conf", str_repeat('b', 250000));
        }

        for ($i = 0; $i < SupervisorCollector::MAX_FILES; $i++) {
            $this->put(sprintf('/etc/supervisor/conf.d/daemon-%03d.conf', $i), "[program:daemon-$i]\n");
        }

        $collector = new SupervisorCollector($this->root);
        $files = $collector->files();

        // The first 200 in sorted order: the huge one and 001-005, then daemon-000 to daemon-193
        $this->assertArrayHasKey('/etc/supervisor/conf.d/004.conf', $files);
        $this->assertArrayNotHasKey('/etc/supervisor/conf.d/005.conf', $files);
        $this->assertArrayHasKey('/etc/supervisor/conf.d/daemon-193.conf', $files);
        $this->assertArrayNotHasKey('/etc/supervisor/conf.d/daemon-194.conf', $files);
        $this->assertCount(198, $files);
        $this->assertSame([
            ['collector' => 'server.supervisor', 'message' => 'Left out /etc/supervisor/conf.d/000-huge.conf: it\'s larger than 256 KB.'],
            ['collector' => 'server.supervisor', 'message' => 'Left out /etc/supervisor/conf.d/005.conf: the programs are larger than 1 MB in all.'],
            ['collector' => 'server.supervisor', 'message' => 'Left out 6 files: only the first 200 are collected.'],
        ], $collector->getErrors());
    }

    public function testHashChangesWithThePrograms(): void
    {
        $this->put('/etc/supervisor/conf.d/daemon-1.conf', "[program:daemon-1]\nnumprocs=1\n");
        $before = (new SupervisorCollector($this->root))->collect()['hash'];

        $this->assertSame($before, (new SupervisorCollector($this->root))->collect()['hash']);

        $this->put('/etc/supervisor/conf.d/daemon-1.conf', "[program:daemon-1]\nnumprocs=2\n");

        $this->assertNotSame($before, (new SupervisorCollector($this->root))->collect()['hash']);
    }

    private function put(string $path, string $contents): void
    {
        if (!is_dir(dirname($this->root . $path))) {
            mkdir(dirname($this->root . $path), 0777, true);
        }

        file_put_contents($this->root . $path, $contents);
    }
}
