<?php

namespace vaersaagod\tortugaclient\transport;

use Exception;

/**
 * A report could not be delivered: the hub could not be reached, or it
 * refused the report. The message explains why, for the console and the log.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class HubException extends Exception
{
    // Public Properties
    // =========================================================================

    /**
     * @var int|null The hub's HTTP status code, or null if it was not reached
     */
    public ?int $statusCode = null;

    // Public Methods
    // =========================================================================

    /**
     * @param string $message
     * @param int|null $statusCode
     * @param \Throwable|null $previous
     */
    public function __construct(string $message, ?int $statusCode = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);

        $this->statusCode = $statusCode;
    }
}
