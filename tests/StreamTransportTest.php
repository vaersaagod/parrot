<?php

namespace vaersaagod\parrot\tests;

use PHPUnit\Framework\TestCase;
use vaersaagod\parrot\transport\HubException;
use vaersaagod\parrot\transport\StreamTransport;

/**
 * Posting with PHP's streams, against PHP's built-in server.
 */
class StreamTransportTest extends TestCase
{
    /**
     * @var resource|null
     */
    private static $server = null;

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int)substr(strrchr((string)stream_socket_get_name($socket, false), ':') ?: ':0', 1);
        fclose($socket);

        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fixtures/http/router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        ) ?: null;

        // Wait for it to listen
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', self::$port) === false; $i++) {
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    public function testPostsTheBodyWithTheHeaders(): void
    {
        $response = (new StreamTransport(5))->post($this->url('/api/v1/server-reports'), [
            'Content-Type' => 'application/json',
            'X-Tortuga-Site' => '12',
        ], '{"æ":"ø"}');

        $this->assertSame(202, $response->status);
        $this->assertSame(['method' => 'POST', 'site' => '12', 'content_type' => 'application/json', 'body' => '{"æ":"ø"}'], json_decode($response->body, true));
        $this->assertSame('', $response->location);
    }

    public function testReturnsAnErrorStatusWithItsBody(): void
    {
        $response = (new StreamTransport(5))->post($this->url('/refused'), ['Content-Type' => 'application/json'], '{}');

        $this->assertSame(422, $response->status);
        $this->assertSame('POST', json_decode($response->body, true)['method']);
    }

    public function testDoesNotFollowRedirects(): void
    {
        $response = (new StreamTransport(5))->post($this->url('/redirect'), ['Content-Type' => 'application/json'], '{}');

        $this->assertSame(301, $response->status);
        $this->assertSame('https://elsewhere.example.com/api', $response->location);
    }

    public function testExplainsAnUnreachableHub(): void
    {
        $this->expectException(HubException::class);
        $this->expectExceptionMessage('Could not reach the hub at http://127.0.0.1:1/api');

        (new StreamTransport(2))->post('http://127.0.0.1:1/api', ['Content-Type' => 'application/json'], '{}');
    }

    public function testReadsTheStatusAndHeadersOfTheLastResponse(): void
    {
        $headers = ['HTTP/1.1 100 Continue', 'HTTP/1.1 301 Moved', 'Location: https://a.example', 'HTTP/1.1 200 OK', 'Content-Type: text/plain'];

        $this->assertSame(200, StreamTransport::status($headers));
        $this->assertSame('', StreamTransport::header($headers, 'Location'), 'the Location belongs to the earlier response');
        $this->assertSame('text/plain', StreamTransport::header($headers, 'content-type'));
        $this->assertNull(StreamTransport::status([]));
    }

    private function url(string $path): string
    {
        return 'http://127.0.0.1:' . self::$port . $path;
    }
}
