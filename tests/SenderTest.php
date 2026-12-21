<?php

namespace vaersaagod\parrot\tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use vaersaagod\parrot\transport\GuzzleTransport;
use vaersaagod\parrot\transport\HubException;
use vaersaagod\parrot\transport\Sender;
use vaersaagod\parrot\transport\Signer;

/**
 * Sending reports, against canned hub responses.
 */
class SenderTest extends TestCase
{
    private const SECRET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';

    /**
     * @var array<int, array{request: RequestInterface}>
     */
    private array $requests = [];

    public function testSendsTheHashesWithoutTheLists(): void
    {
        $result = $this->sender(new Response(202, [], '{"report_id":7}'))->send($this->report());

        $this->assertSame(['report_id' => 7, 'lists' => []], $result);
        $this->assertCount(1, $this->requests);

        $request = $this->requests[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://tortuga.example.com/api/v1/reports', (string)$request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Accept'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('12', $request->getHeaderLine('X-Tortuga-Site'));
        $this->assertSignedWithTheSecret($request);

        $body = $this->body($request);
        $this->assertSame(['lock_hash' => 'lock-hash'], $body['data']['composer']);
        $this->assertSame(['hash' => 'dpkg-hash'], $body['data']['server']['dpkg']);
        $this->assertSame(['hash' => 'php-fpm-hash'], $body['data']['server']['php_fpm']);
        $this->assertSame(['hash' => 'nginx-hash'], $body['data']['server']['nginx']);
        $this->assertSame(['hash' => 'crontab-hash'], $body['data']['server']['crontab']);
        $this->assertSame(['hash' => 'supervisor-hash'], $body['data']['server']['supervisor']);
        $this->assertStringContainsString('"/home/forge/blåbær.no"', (string)$request->getBody(), 'unescaped, as signed');
    }

    public function testSendsThePhpFpmConfigurationWhenAskedFor(): void
    {
        $result = $this->sender(
            new Response(200, [], '{"need":["php_fpm"]}'),
            new Response(202, [], '{"report_id":9}'),
        )->send($this->report());

        $this->assertSame(['report_id' => 9, 'lists' => ['php_fpm']], $result);
        $second = $this->requests[1]['request'];
        $this->assertSame($this->report()['data']['server']['php_fpm'], $this->body($second)['data']['server']['php_fpm']);
        $this->assertSame(['hash' => 'dpkg-hash'], $this->body($second)['data']['server']['dpkg']);
    }

    public function testSendsTheNginxConfigurationWhenAskedFor(): void
    {
        $result = $this->sender(
            new Response(200, [], '{"need":["nginx"]}'),
            new Response(202, [], '{"report_id":10}'),
        )->send($this->report());

        $this->assertSame(['report_id' => 10, 'lists' => ['nginx']], $result);
        $second = $this->requests[1]['request'];
        $this->assertSame($this->report()['data']['server']['nginx'], $this->body($second)['data']['server']['nginx']);
        $this->assertSame(['hash' => 'php-fpm-hash'], $this->body($second)['data']['server']['php_fpm']);
    }

    public function testSendsTheCrontabAndSupervisorProgramsWhenAskedFor(): void
    {
        $result = $this->sender(
            new Response(200, [], '{"need":["crontab","supervisor"]}'),
            new Response(202, [], '{"report_id":11}'),
        )->send($this->report());

        $this->assertSame(['report_id' => 11, 'lists' => ['crontab', 'supervisor']], $result);
        $second = $this->body($this->requests[1]['request']);
        $this->assertSame($this->report()['data']['server']['crontab'], $second['data']['server']['crontab']);
        $this->assertSame($this->report()['data']['server']['supervisor'], $second['data']['server']['supervisor']);
        $this->assertSame(['hash' => 'nginx-hash'], $second['data']['server']['nginx']);
    }

    public function testNamesTheListsForTheConsole(): void
    {
        $this->assertSame('the nginx configuration', Sender::describeLists(['nginx']));
        $this->assertSame('the Debian package list and the PHP-FPM settings', Sender::describeLists(['dpkg', 'php_fpm']));
        $this->assertSame('the Composer package list, the Debian package list and the nginx configuration', Sender::describeLists(['composer', 'dpkg', 'nginx']));
        $this->assertSame('the scheduled jobs (/etc/crontab) and the Supervisor daemons', Sender::describeLists(['crontab', 'supervisor']));
    }

    public function testSendsTheListsTheHubAsksFor(): void
    {
        $result = $this->sender(
            new Response(200, [], '{"need":["dpkg"]}'),
            new Response(202, [], '{"report_id":8}'),
        )->send($this->report());

        $this->assertSame(['report_id' => 8, 'lists' => ['dpkg']], $result);
        $this->assertCount(2, $this->requests);

        [$first, $second] = array_column($this->requests, 'request');
        $this->assertSame($this->report()['data']['server']['dpkg'], $this->body($second)['data']['server']['dpkg']);
        $this->assertSame(['lock_hash' => 'lock-hash'], $this->body($second)['data']['composer'], 'only the list that was asked for');
        $this->assertSame(['hash' => 'php-fpm-hash'], $this->body($second)['data']['server']['php_fpm'], 'only the list that was asked for');
        $this->assertNotSame($first->getHeaderLine('X-Tortuga-Nonce'), $second->getHeaderLine('X-Tortuga-Nonce'), 'the hub turns away a repeated nonce');
        $this->assertSignedWithTheSecret($second);
    }

    public function testGivesUpWhenTheHubAsksAgain(): void
    {
        $sender = $this->sender(
            new Response(200, [], '{"need":["composer","dpkg"]}'),
            new Response(200, [], '{"need":["composer"]}'),
        );

        $this->expectException(HubException::class);
        $this->expectExceptionMessage('The hub asked for these lists again after they were sent: composer.');

        $sender->send($this->report());
    }

    /**
     * @return array<string, array{Response, string, int|null}>
     */
    public static function refusals(): array
    {
        return [
            'bad signature' => [
                new Response(401, [], '{"message":"Invalid signature."}'),
                'The hub refused the report: Invalid signature.',
                401,
            ],
            'invalid report' => [
                new Response(422, [], '{"message":"The data.site.path field is required. (and 1 more error)","errors":{"data.site.path":["The data.site.path field is required."],"data.plugins":["The data.plugins field must be present."]}}'),
                'The hub found the report invalid: The data.site.path field is required. The data.plugins field must be present.',
                422,
            ],
            'rate limited' => [
                new Response(429, [], '{"message":"Too Many Attempts."}'),
                'too many requests',
                429,
            ],
            'wrong address' => [
                new Response(404, ['Content-Type' => 'text/html'], '<h1>Not found</h1>'),
                'There is no Tortuga hub at https://tortuga.example.com/api/v1/reports.',
                404,
            ],
            'redirect, not followed' => [
                new Response(301, ['Location' => 'https://tortuga.example.com/login']),
                'redirect to https://tortuga.example.com/login. Check TORTUGA_URL',
                301,
            ],
            'server error' => [
                new Response(500, [], '{"message":"Server Error"}'),
                'The hub answered 500: Server Error',
                500,
            ],
            'not the hub' => [
                new Response(200, ['Content-Type' => 'text/html'], '<html>Welcome</html>'),
                'Check that TORTUGA_URL is the Tortuga hub.',
                200,
            ],
            'a list this version cannot send' => [
                new Response(200, [], '{"need":["npm"]}'),
                'cannot send: npm.',
                null,
            ],
        ];
    }

    #[DataProvider('refusals')]
    public function testExplainsWhyTheReportWasNotStored(Response $response, string $message, ?int $statusCode): void
    {
        try {
            $this->sender($response)->send($this->report());
        } catch (HubException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertSame($statusCode, $e->statusCode);

            return;
        }

        $this->fail('No exception was thrown.');
    }

    public function testExplainsAnUnreachableHub(): void
    {
        $sender = $this->sender(new ConnectException('cURL error 6: Could not resolve host', new Request('POST', 'https://tortuga.example.com/api/v1/reports')));

        try {
            $sender->send($this->report());
        } catch (HubException $e) {
            $this->assertSame('Could not reach the hub at https://tortuga.example.com/api/v1/reports: cURL error 6: Could not resolve host', $e->getMessage());
            $this->assertNull($e->statusCode);

            return;
        }

        $this->fail('No exception was thrown.');
    }

    public function testLeavesOutListsThatWereNotCollected(): void
    {
        // A collector that failed contributes an empty section
        $report = ['data' => ['composer' => [], 'server' => ['machine_id_hash' => 'abc']]];

        $this->assertSame($report, Sender::withoutLists($report, Sender::LISTS));
    }

    private function sender(Response|ConnectException ...$responses): Sender
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));

        return new Sender(new GuzzleTransport(new Client(['handler' => $stack])), 'https://tortuga.example.com/', new Signer('tsk_12_' . self::SECRET));
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        return [
            'schema_version' => 1,
            'plugin_version' => '1.0.0',
            'trigger' => 'scheduled',
            'generated_at' => '2026-12-02T12:00:00+00:00',
            'data' => [
                'site' => ['craft_version' => '5.12.1', 'path' => '/home/forge/blåbær.no'],
                'plugins' => [],
                'composer' => [
                    'lock_hash' => 'lock-hash',
                    'packages' => [['name' => 'craftcms/cms', 'version' => '5.12.1', 'dev' => false]],
                ],
                'server' => [
                    'machine_id_hash' => 'machine-id-hash',
                    'dpkg' => [
                        'hash' => 'dpkg-hash',
                        'packages' => [['name' => 'nginx', 'architecture' => 'amd64', 'version' => '1.31.9-1~noble']],
                    ],
                    'php_fpm' => [
                        'hash' => 'php-fpm-hash',
                        'versions' => [['version' => '8.3', 'ini' => ['memory_limit' => '512M'], 'extensions' => [], 'global' => [], 'pools' => []]],
                    ],
                    'nginx' => [
                        'hash' => 'nginx-hash',
                        'files' => [['path' => '/etc/nginx/nginx.conf', 'contents' => "user forge;\n"]],
                    ],
                    'crontab' => [
                        'hash' => 'crontab-hash',
                        'files' => [['path' => '/etc/crontab', 'contents' => "* * * * * forge php craft queue/run\n"]],
                    ],
                    'supervisor' => [
                        'hash' => 'supervisor-hash',
                        'files' => [['path' => '/etc/supervisor/conf.d/daemon-1.conf', 'contents' => "[program:daemon-1]\n"]],
                    ],
                ],
                'errors' => [],
            ],
        ];
    }

    /**
     * @param RequestInterface $request
     * @return array<string, mixed>
     */
    private function body(RequestInterface $request): array
    {
        return json_decode((string)$request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertSignedWithTheSecret(RequestInterface $request): void
    {
        $this->assertSame(
            Signer::signature(self::SECRET, (int)$request->getHeaderLine('X-Tortuga-Timestamp'), $request->getHeaderLine('X-Tortuga-Nonce'), (string)$request->getBody()),
            $request->getHeaderLine('X-Tortuga-Signature'),
        );
    }
}
