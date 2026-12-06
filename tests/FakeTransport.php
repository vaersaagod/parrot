<?php

namespace vaersaagod\parrot\tests;

use vaersaagod\parrot\transport\Transport;
use vaersaagod\parrot\transport\TransportResponse;

/**
 * Answers with canned responses and records the requests.
 */
class FakeTransport implements Transport
{
    /**
     * @var array<int, array{url: string, headers: array<string, string>, body: string}>
     */
    public array $requests = [];

    /**
     * @var TransportResponse[]
     */
    private array $_responses;

    public function __construct(TransportResponse ...$responses)
    {
        $this->_responses = $responses;
    }

    public function post(string $url, array $headers, string $body): TransportResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

        return array_shift($this->_responses) ?? new TransportResponse(500, '');
    }

    /**
     * @param int $index
     * @return array<string, mixed>
     */
    public function body(int $index = 0): array
    {
        return json_decode($this->requests[$index]['body'], true);
    }
}
