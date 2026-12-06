<?php

namespace vaersaagod\parrot\tests;

use PHPUnit\Framework\TestCase;
use vaersaagod\parrot\server\Config;
use vaersaagod\parrot\server\ConfigException;

/**
 * The server reporter's configuration.
 */
class ServerConfigTest extends TestCase
{
    private const SECRET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/parrot-config-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
        putenv('TORTUGA_URL');
        putenv('TORTUGA_KEY');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->folder));
        putenv('TORTUGA_URL');
        putenv('TORTUGA_KEY');
    }

    public function testReadsTheFile(): void
    {
        $path = $this->write("# From the server's page in the hub\nTORTUGA_URL=https://tortuga.example.com\n\nTORTUGA_KEY=\"tsv_7_" . self::SECRET . "\"\n");

        $config = Config::load($path);

        $this->assertSame('https://tortuga.example.com', $config->getHubUrl());
        $this->assertSame(7, $config->getSigner()->getId());
        $this->assertTrue($config->getSigner()->isServerKey());
        $this->assertSame($path, $config->getPath());
    }

    public function testFallsBackToTheEnvironment(): void
    {
        putenv('TORTUGA_URL=https://tortuga.example.com');
        putenv('TORTUGA_KEY=tsv_7_' . self::SECRET);

        $config = Config::load(null);

        $this->assertSame(7, $config->getSigner()->getId());
        $this->assertNull($config->getPath());
    }

    public function testParsesNameValueLines(): void
    {
        $this->assertSame(
            ['A' => '1', 'B' => 'two words', 'C' => 'x=y', 'D' => 'quoted'],
            Config::parse("A=1\n  B = two words \n# C=no\nC=x=y\nexport D='quoted'\nE=\nnot a line"),
        );
    }

    public function testRefusesASitesKeyWithoutRepeatingIt(): void
    {
        $path = $this->write("TORTUGA_URL=https://tortuga.example.com\nTORTUGA_KEY=tsk_7_" . self::SECRET . "\n");

        try {
            Config::load($path);
            $this->fail('A site\'s key was accepted.');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('a site\'s key', $e->getMessage());
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }

    public function testExplainsMissingSettings(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('TORTUGA_URL and TORTUGA_KEY are not set');

        Config::load($this->write("TORTUGA_URL=https://tortuga.example.com\n"));
    }

    public function testExplainsAMissingFileGivenWithConfig(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('There is no config file at');

        Config::load($this->folder . '/missing.env');
    }

    public function testRefusesAUrlThatIsNotTheHubs(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('TORTUGA_URL must be');

        new Config('tortuga.example.com', 'tsv_7_' . self::SECRET);
    }

    private function write(string $contents): string
    {
        $path = $this->folder . '/parrot.env';
        file_put_contents($path, $contents);

        return $path;
    }
}
