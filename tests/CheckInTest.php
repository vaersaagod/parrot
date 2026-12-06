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
use vaersaagod\parrot\transport\CheckIn;
use vaersaagod\parrot\transport\GuzzleTransport;
use vaersaagod\parrot\transport\HubException;
use vaersaagod\parrot\transport\Signer;

/**
 * Checking in with the hub, against canned hub responses.
 */
class CheckInTest extends TestCase
{
    private const SECRET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';

    private const QUEUE = ['failed' => 1, 'waiting' => 2, 'oldest_waiting_at' => '2026-12-05T10:01:12Z'];

    /**
     * @var array<int, array{request: RequestInterface}>
     */
    private array $requests = [];

    public function testSendsTheBootTimeAndQueueSigned(): void
    {
        $this->checkIn(new Response(200, [], '{"report":null}'))->ask('1.0.0-beta.4', '2026-12-01T03:12:00Z', self::QUEUE);

        $request = $this->requests[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://tortuga.example.com/api/v1/check-ins', (string)$request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Accept'));
        $this->assertSame('12', $request->getHeaderLine('X-Tortuga-Site'));
        $this->assertSame(
            Signer::signature(self::SECRET, (int)$request->getHeaderLine('X-Tortuga-Timestamp'), $request->getHeaderLine('X-Tortuga-Nonce'), (string)$request->getBody()),
            $request->getHeaderLine('X-Tortuga-Signature'),
        );
        $this->assertSame(
            ['plugin_version' => '1.0.0-beta.4', 'booted_at' => '2026-12-01T03:12:00Z', 'queue' => self::QUEUE],
            json_decode((string)$request->getBody(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function answers(): array
    {
        return [
            'nothing' => ['{"report":null}', null],
            'hourly' => ['{"report":"scheduled"}', 'scheduled'],
            'a change' => ['{"report":"change"}', 'change'],
            'refresh' => ['{"report":"refresh"}', 'refresh'],
            // Only a report is ever sent for the hub, and only with a trigger the plugin knows
            'something else' => ['{"report":"deploy"}', null],
            'not a string' => ['{"report":{"run":"rm -rf"}}', null],
        ];
    }

    #[DataProvider('answers')]
    public function testReturnsTheTriggerTheHubWants(string $body, ?string $trigger): void
    {
        $this->assertSame($trigger, $this->checkIn(new Response(200, [], $body))->ask('1.0.0', null, null));
    }

    /**
     * @return array<string, array{0: Response, 1: string, 2: int}>
     */
    public static function refusals(): array
    {
        return [
            'bad signature' => [new Response(401, [], '{"message":"Invalid signature."}'), 'The hub answered the check-in with 401: Invalid signature.', 401],
            'a hub without check-ins' => [new Response(404, [], '<h1>Not found</h1>'), 'or it doesn\'t take check-ins yet', 404],
            'rate limited' => [new Response(429, [], '{"message":"Too Many Attempts."}'), 'too many requests', 429],
            'not the hub' => [new Response(200, ['Content-Type' => 'text/html'], '<html>Welcome</html>'), 'The hub answered the check-in with 200.', 200],
        ];
    }

    #[DataProvider('refusals')]
    public function testExplainsAFailedCheckIn(Response $response, string $message, int $statusCode): void
    {
        try {
            $this->checkIn($response)->ask('1.0.0', null, null);
        } catch (HubException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertSame($statusCode, $e->statusCode);

            return;
        }

        $this->fail('No exception was thrown.');
    }

    public function testExplainsAnUnreachableHub(): void
    {
        $checkIn = $this->checkIn(new ConnectException('cURL error 28: Connection timed out', new Request('POST', 'https://tortuga.example.com/api/v1/check-ins')));

        $this->expectException(HubException::class);
        $this->expectExceptionMessage('Could not reach the hub at https://tortuga.example.com/api/v1/check-ins: cURL error 28');

        $checkIn->ask('1.0.0', null, null);
    }

    private function checkIn(Response|ConnectException ...$responses): CheckIn
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));

        return new CheckIn(new GuzzleTransport(new Client(['handler' => $stack])), 'https://tortuga.example.com/', new Signer('tsk_12_' . self::SECRET));
    }
}
