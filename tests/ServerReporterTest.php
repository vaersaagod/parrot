<?php

namespace vaersaagod\parrot\tests;

use PHPUnit\Framework\TestCase;
use vaersaagod\parrot\collectors\ServerCollector;
use vaersaagod\parrot\server\Cli;
use vaersaagod\parrot\server\Config;
use vaersaagod\parrot\server\ServerReporter;
use vaersaagod\parrot\transport\Signer;
use vaersaagod\parrot\transport\TransportResponse;

/**
 * The server reporter and its commands, with a fake server and a fake hub.
 */
class ServerReporterTest extends TestCase
{
    private const SECRET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/parrot-reporter-' . bin2hex(random_bytes(4));
        $this->put('/etc/machine-id', "00000000000000000000000000000000\n");
        $this->put('/etc/os-release', (string)file_get_contents(__DIR__ . '/fixtures/os-release/ubuntu-24.04'));
        $this->put('/proc/uptime', "3725.50 7000.00\n");
        $this->put('/var/lib/dpkg/status', "Package: nginx\nStatus: install ok installed\nArchitecture: amd64\nVersion: 1.27.0-1~noble\n\n");
        $this->put('/var/lib/apt/lists/archive_Packages', '');
        $this->put('/parrot/parrot.env', "TORTUGA_URL=https://tortuga.example.com\nTORTUGA_KEY=tsv_7_" . self::SECRET . "\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testBuildsTheServerSectionOnItsOwn(): void
    {
        $report = $this->reporter()->build(ServerReporter::TRIGGER_SCHEDULED);

        $this->assertSame(['schema_version', 'plugin_version', 'trigger', 'generated_at', 'data'], array_keys($report));
        $this->assertSame('1.2.3', $report['plugin_version']);
        $this->assertSame('scheduled', $report['trigger']);
        $this->assertSame(['server', 'errors'], array_keys($report['data']));
        $this->assertSame(hash('sha256', '00000000000000000000000000000000'), $report['data']['server']['machine_id_hash']);
        $this->assertSame('noble', $report['data']['server']['os']['codename']);
        $this->assertCount(1, $report['data']['server']['dpkg']['packages']);
        $this->assertArrayNotHasKey('packages', $this->reporter()->build('manual', false)['data']['server']['dpkg'], 'without the lists');
    }

    public function testSendsToTheServerEndpointSignedAsTheServer(): void
    {
        $hub = new FakeTransport(new TransportResponse(200, '{"need":["dpkg"]}'), new TransportResponse(202, '{"report_id":5}'));

        $result = $this->reporter($hub)->send($this->config(), ServerReporter::TRIGGER_MANUAL);

        $this->assertSame(['report_id' => 5, 'lists' => ['dpkg']], $result);
        $this->assertSame('https://tortuga.example.com/api/v1/server-reports', $hub->requests[0]['url']);
        $this->assertSame('7', $hub->requests[0]['headers']['X-Tortuga-Server']);
        $this->assertArrayNotHasKey('X-Tortuga-Site', $hub->requests[0]['headers']);
        $this->assertSame(
            Signer::signature(self::SECRET, (int)$hub->requests[0]['headers']['X-Tortuga-Timestamp'], $hub->requests[0]['headers']['X-Tortuga-Nonce'], $hub->requests[0]['body']),
            $hub->requests[0]['headers']['X-Tortuga-Signature'],
        );
        $this->assertArrayHasKey('packages', $hub->body(1)['data']['server']['dpkg']);
    }

    public function testChecksInWithTheBootTime(): void
    {
        $hub = new FakeTransport(new TransportResponse(200, '{"report":"refresh"}'));

        $this->assertSame('refresh', $this->reporter($hub)->checkIn($this->config()));
        $this->assertSame('https://tortuga.example.com/api/v1/server-check-ins', $hub->requests[0]['url']);
        $this->assertSame('1.2.3', $hub->body()['plugin_version']);
        $this->assertNotNull($hub->body()['booted_at']);
    }

    public function testTheCheckInCommandSendsTheReportTheHubWants(): void
    {
        $hub = new FakeTransport(new TransportResponse(200, '{"report":"change"}'), new TransportResponse(202, '{"report_id":9}'));

        [$code, $out] = $this->runCli($hub, 'check-in', '--jitter=0', '--config=' . $this->root . '/parrot/parrot.env');

        $this->assertSame(Cli::EXIT_OK, $code);
        $this->assertStringContainsString('The hub wants a report (change).', $out);
        $this->assertStringContainsString('Report sent. The hub\'s id for it is 9.', $out);
        $this->assertSame('change', $hub->body(1)['trigger']);
        $this->assertFileExists($this->root . '/parrot/.parrot-server.lock');
    }

    public function testTheCheckInCommandSendsNothingWhenTheHubWantsNothing(): void
    {
        $hub = new FakeTransport(new TransportResponse(200, '{"report":null}'));

        [$code, $out] = $this->runCli($hub, 'check-in', '--jitter=0', '--config=' . $this->root . '/parrot/parrot.env');

        $this->assertSame(Cli::EXIT_OK, $code);
        $this->assertStringContainsString('The hub wants no report now.', $out);
        $this->assertCount(1, $hub->requests);
    }

    public function testExplainsARefusedReport(): void
    {
        $hub = new FakeTransport(new TransportResponse(422, '{"message":"x","errors":{"data.server.machine_id_hash":["This key belongs to another server."]}}'));

        [$code, , $err] = $this->runCli($hub, 'report', '--config=' . $this->root . '/parrot/parrot.env');

        $this->assertSame(Cli::EXIT_UNAVAILABLE, $code);
        $this->assertStringContainsString('Report not sent: The hub found the report invalid: This key belongs to another server.', $err);
    }

    public function testExplainsAMissingConfiguration(): void
    {
        [$code, , $err] = $this->runCli(new FakeTransport(), 'check-in', '--config=' . $this->root . '/nowhere.env');

        $this->assertSame(Cli::EXIT_CONFIG, $code);
        $this->assertStringContainsString('There is no config file at', $err);
    }

    public function testRefusesUnknownCommandsAndOptions(): void
    {
        $this->assertSame(Cli::EXIT_USAGE, $this->runCli(new FakeTransport(), 'deploy')[0]);
        $this->assertSame(Cli::EXIT_USAGE, $this->runCli(new FakeTransport(), 'report', '--force')[0]);
        $this->assertSame(Cli::EXIT_USAGE, $this->runCli(new FakeTransport(), 'report', 'now')[0]);
        $this->assertSame([Cli::EXIT_OK, 'parrot-server 1.2.3' . PHP_EOL, ''], $this->runCli(new FakeTransport(), 'version'));
    }

    public function testPreviewsWithoutConfiguration(): void
    {
        [$code, $out] = $this->runCli(new FakeTransport(), 'preview', '--without-lists');

        $this->assertSame(Cli::EXIT_OK, $code);
        $this->assertSame('manual', json_decode($out, true)['trigger']);
    }

    private function reporter(?FakeTransport $hub = null): ServerReporter
    {
        return new ServerReporter('1.2.3', new ServerCollector(root: $this->root, aptLister: fn() => '', now: 1764720000), $hub);
    }

    private function config(): Config
    {
        return Config::load($this->root . '/parrot/parrot.env');
    }

    /**
     * @return array{int, string, string} The exit code, stdout and stderr
     */
    private function runCli(FakeTransport $hub, string ...$arguments): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = (new Cli($this->reporter($hub), '1.2.3', $out, $err))->run(['parrot-server.phar', ...$arguments]);
        rewind($out);
        rewind($err);

        return [$code, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }

    private function put(string $path, string $contents): void
    {
        if (!is_dir(dirname($this->root . $path))) {
            mkdir(dirname($this->root . $path), 0777, true);
        }

        file_put_contents($this->root . $path, $contents);
    }
}
