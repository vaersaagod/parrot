<?php

namespace vaersaagod\parrot\transport;

/**
 * Posts a request to the hub. Two implementations: GuzzleTransport in the
 * plugin, which goes through Craft's Guzzle client and so honours its proxy
 * settings, and StreamTransport in the server reporter, which needs nothing
 * but PHP.
 *
 * Redirects are never followed: a redirect means the hub's URL is wrong, and
 * following it would turn the POST into a GET.
 *
 * @author Værsågod
 * @since 1.0.0
 */
interface Transport
{
    /**
     * Posts the body, and returns the hub's answer whatever its status.
     *
     * @param string $url
     * @param array<string, string> $headers
     * @param string $body
     * @return TransportResponse
     * @throws HubException if the hub could not be reached
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function post(string $url, array $headers, string $body): TransportResponse;
}
