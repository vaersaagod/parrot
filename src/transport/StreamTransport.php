<?php

namespace vaersaagod\parrot\transport;

/**
 * Posts with PHP's own http:// and https:// streams, for the server reporter,
 * which runs without Craft and so without Guzzle. Certificates are verified
 * (PHP's default), redirects aren't followed, and the answer is returned
 * whatever its status.
 *
 * Plain PHP with no Craft dependencies.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class StreamTransport implements Transport
{
    // Private Properties
    // =========================================================================

    /**
     * @var float Seconds to wait for the connection and for each read
     */
    private float $_timeout;

    // Public Methods
    // =========================================================================

    /**
     * @param float $timeout
     */
    public function __construct(float $timeout = 30)
    {
        $this->_timeout = $timeout;
    }

    /**
     * @inheritdoc
     */
    public function post(string $url, array $headers, string $body): TransportResponse
    {
        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'timeout' => $this->_timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
                'user_agent' => 'Parrot',
            ],
        ]);

        error_clear_last();
        $stream = @fopen($url, 'rb', false, $context);

        if ($stream === false) {
            throw new HubException("Could not reach the hub at {$url}: " . (error_get_last()['message'] ?? 'no answer'));
        }

        try {
            // The status line and headers, as "HTTP/1.1 202 Accepted", "Content-Type: …"
            $responseHeaders = array_values(array_filter((array)(stream_get_meta_data($stream)['wrapper_data'] ?? []), 'is_string'));
            $answer = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        $status = self::status($responseHeaders);

        if ($answer === false || $status === null) {
            throw new HubException("Could not read the hub's answer from {$url}.");
        }

        return new TransportResponse($status, $answer, self::header($responseHeaders, 'Location'));
    }

    /**
     * The status code in the last status line of the response headers, as
     * PHP's streams list them ("HTTP/1.1 202 Accepted", then the headers).
     *
     * @param string[] $headers
     * @return int|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function status(array $headers): ?int
    {
        $status = null;

        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                $status = (int)$matches[1];
            }
        }

        return $status;
    }

    /**
     * A header's value from the response headers, or an empty string.
     *
     * @param string[] $headers
     * @param string $name
     * @return string
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function header(array $headers, string $name): string
    {
        $value = '';

        foreach ($headers as $line) {
            if (str_starts_with($line, 'HTTP/')) {
                // A new response starts, so headers before it don't count
                $value = '';
            } elseif (stripos($line, $name . ':') === 0) {
                $value = trim(substr($line, strlen($name) + 1));
            }
        }

        return $value;
    }
}
