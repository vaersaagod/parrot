<?php

namespace vaersaagod\parrot\transport;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Posts through a Guzzle client. The plugin passes the one from
 * Craft::createGuzzleClient(), so Craft's proxy setting and config/guzzle.php
 * apply, and the timeouts are set on the client.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class GuzzleTransport implements Transport
{
    // Private Properties
    // =========================================================================

    /**
     * @var ClientInterface
     */
    private ClientInterface $_client;

    // Public Methods
    // =========================================================================

    /**
     * @param ClientInterface $client
     */
    public function __construct(ClientInterface $client)
    {
        $this->_client = $client;
    }

    /**
     * @inheritdoc
     */
    public function post(string $url, array $headers, string $body): TransportResponse
    {
        try {
            $response = $this->_client->request('POST', $url, [
                'headers' => $headers,
                'body' => $body,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new HubException("Could not reach the hub at {$url}: {$e->getMessage()}", null, $e);
        }

        return new TransportResponse($response->getStatusCode(), (string)$response->getBody(), $response->getHeaderLine('Location'));
    }
}
