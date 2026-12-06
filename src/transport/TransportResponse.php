<?php

namespace vaersaagod\parrot\transport;

/**
 * The hub's answer to a request: what Sender and CheckIn need of it.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class TransportResponse
{
    // Public Properties
    // =========================================================================

    /**
     * @var int The HTTP status code
     */
    public int $status;

    /**
     * @var string The response body
     */
    public string $body;

    /**
     * @var string The Location header, or an empty string
     */
    public string $location;

    // Public Methods
    // =========================================================================

    /**
     * @param int $status
     * @param string $body
     * @param string $location
     */
    public function __construct(int $status, string $body, string $location = '')
    {
        $this->status = $status;
        $this->body = $body;
        $this->location = $location;
    }
}
