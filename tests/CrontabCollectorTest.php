<?php

namespace vaersaagod\parrot\tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use vaersaagod\parrot\collectors\CrontabCollector;

/**
 * The system crontab, from a Forge server's (see tests/fixtures/README.md)
 * and from small hand-written ones in a fake filesystem root.
 */
class CrontabCollectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/parrot-test-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rw ' . escapeshellarg($this->root) . '; rm -rf ' . escapeshellarg($this->root));
    }

    public function testSendsForgesCrontabWithItsSecretsHidden(): void
    {
        $collector = new CrontabCollector(__DIR__ . '/fixtures/crontab/forge');
        $section = $collector->collect();

        $this->assertSame([], $collector->getErrors());
        $this->assertSame(['/etc/crontab'], array_column($section['files'], 'path'));
        $this->assertSame(64, strlen($section['hash']));

        $contents = $section['files'][0]['contents'];

        $this->assertStringContainsString("SHELL=/bin/sh\n", $contents);
        $this->assertStringContainsString('* * * * * forge php8.3 /home/forge/www.example.no/craft queue/run > /home/forge/.forge/scheduled-1234567.log 2>&1', $contents);
        $this->assertStringContainsString('forge mysqldump -u forge -p(hidden) example_no | gzip', $contents);
        $this->assertStringContainsString('-H "Authorization: (hidden)" https://(hidden)@ping.example.no/check?token=(hidden)&site=www', $contents);
        $this->assertStringContainsString('forge API_TOKEN=(hidden) php8.3 /home/forge/www.example.no/craft sync/run --api-key=(hidden) --verbose', $contents);

        foreach (['S3cret-Pa55', 'abc123', 'hunter2', 'xyz789', 'tok_live_abc', 'key_abc'] as $secret) {
            $this->assertStringNotContainsString($secret, $contents);
        }
    }

    public function testIsEmptyWithoutACrontab(): void
    {
        $collector = new CrontabCollector($this->root);

        $this->assertSame([], $collector->collect()['files']);
        $this->assertSame([], $collector->getErrors());
    }

    /**
     * Left out of the report rather than sent empty, so the hub keeps the
     * crontab it has instead of recording that the jobs are gone.
     */
    public function testThrowsWhenTheCrontabCannotBeRead(): void
    {
        $this->put('/etc/crontab', "* * * * * forge php craft queue/run\n");
        chmod($this->root . '/etc/crontab', 0);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not read /etc/crontab.');

        (new CrontabCollector($this->root))->collect();
    }

    public function testThrowsWhenTheCrontabIsTooLarge(): void
    {
        $this->put('/etc/crontab', str_repeat('#', CrontabCollector::MAX_FILE_BYTES + 1));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Left out /etc/crontab: it's larger than 256 KB.");

        (new CrontabCollector($this->root))->collect();
    }

    public function testHashChangesWithTheCrontab(): void
    {
        $this->put('/etc/crontab', "* * * * * forge php craft queue/run\n");
        $before = (new CrontabCollector($this->root))->collect()['hash'];

        $this->assertSame($before, (new CrontabCollector($this->root))->collect()['hash']);

        $this->put('/etc/crontab', "*/5 * * * * forge php craft queue/run\n");

        $this->assertNotSame($before, (new CrontabCollector($this->root))->collect()['hash']);
    }

    private function put(string $path, string $contents): void
    {
        if (!is_dir(dirname($this->root . $path))) {
            mkdir(dirname($this->root . $path), 0777, true);
        }

        file_put_contents($this->root . $path, $contents);
    }
}
