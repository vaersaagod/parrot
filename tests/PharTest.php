<?php

namespace vaersaagod\parrot\tests;

use PHPUnit\Framework\TestCase;

/**
 * Building parrot-server.phar and running it, which shows that every class
 * it needs is in it.
 */
class PharTest extends TestCase
{
    private static string $folder = '';

    public static function setUpBeforeClass(): void
    {
        self::$folder = sys_get_temp_dir() . '/parrot-phar-' . bin2hex(random_bytes(4));
        self::php(['-d', 'phar.readonly=0', dirname(__DIR__) . '/scripts/build-phar.php', '9.9.9-test', self::$folder]);
    }

    public static function tearDownAfterClass(): void
    {
        exec('rm -rf ' . escapeshellarg(self::$folder));
    }

    public function testBuildsThePharWithItsChecksum(): void
    {
        $phar = self::$folder . '/parrot-server.phar';

        $this->assertFileExists($phar);
        $this->assertSame(hash_file('sha256', $phar) . "  parrot-server.phar\n", file_get_contents($phar . '.sha256'));
    }

    public function testRunsWithTheVersionItWasBuiltWith(): void
    {
        $this->assertSame([0, "parrot-server 9.9.9-test\n"], self::php([self::$folder . '/parrot-server.phar', 'version']));
    }

    public function testCollectsTheServerSection(): void
    {
        [$code, $out] = self::php([self::$folder . '/parrot-server.phar', 'preview', '--without-lists']);
        $report = json_decode($out, true);

        $this->assertSame(0, $code);
        $this->assertIsArray($report, 'only JSON on stdout, even where parts of the server can\'t be read');
        $this->assertSame('9.9.9-test', $report['plugin_version']);
        $this->assertArrayHasKey('machine_id_hash', $report['data']['server']);
    }

    /**
     * @param string[] $arguments
     * @return array{int, string} The exit code and stdout
     */
    private static function php(array $arguments): array
    {
        $process = proc_open([PHP_BINARY, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string)stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);

        return [proc_close($process), $out];
    }
}
