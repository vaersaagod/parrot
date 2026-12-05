<?php

namespace vaersaagod\parrot\transport;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;

/**
 * Asks the hub whether it wants a report: POST /api/v1/check-ins, signed
 * like a report, every minute from `parrot/check-in`.
 *
 * The check-in carries the plugin version, the server's boot time and the
 * queue's counts, so the hub can notice a reboot or a queue change. The hub
 * answers 200 {"report": "scheduled"}, "change" or "refresh", naming the
 * trigger to report with, or {"report": null}. Anything else in the answer
 * is ignored: the only thing the plugin ever does for the hub is send its
 * report.
 *
 * Plain PHP with no Craft dependencies, so it can be unit tested.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class CheckIn
{
    // Const Properties
    // =========================================================================

    /**
     * @var string[] The triggers the hub can ask for
     */
    public const TRIGGERS = ['scheduled', 'change', 'refresh'];

    // Private Properties
    // =========================================================================

    /**
     * @var ClientInterface
     */
    private ClientInterface $_http;

    /**
     * @var string
     */
    private string $_endpoint;

    /**
     * @var Signer
     */
    private Signer $_signer;

    // Public Methods
    // =========================================================================

    /**
     * @param ClientInterface $http
     * @param string $hubUrl The hub's base URL, e.g. https://tortuga.example.com
     * @param Signer $signer
     */
    public function __construct(ClientInterface $http, string $hubUrl, Signer $signer)
    {
        $this->_http = $http;
        $this->_endpoint = rtrim($hubUrl, '/') . '/api/v1/check-ins';
        $this->_signer = $signer;
    }

    /**
     * Checks in, and returns the trigger the hub wants a report with, or
     * null when it wants none.
     *
     * @param string $pluginVersion
     * @param string|null $bootedAt The server's boot time, as in the report, or null if it couldn't be read
     * @param array{failed: int, waiting: int, oldest_waiting_at: string|null}|null $queue The queue, as in the report
     * @return string|null One of TRIGGERS, or null
     * @throws HubException if the hub could not be reached or refused the check-in
     * @throws JsonException
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function ask(string $pluginVersion, ?string $bootedAt, ?array $queue): ?string
    {
        $body = json_encode([
            'plugin_version' => $pluginVersion,
            'booted_at' => $bootedAt,
            'queue' => $queue,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        try {
            $response = $this->_http->request('POST', $this->_endpoint, [
                'headers' => [
                    // Without it, Laravel answers validation errors with a redirect
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ] + $this->_signer->headers($body),
                'body' => $body,
                'http_errors' => false,
                // A redirect means TORTUGA_URL is wrong; following it would turn the POST into a GET
                'allow_redirects' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new HubException("Could not reach the hub at {$this->_endpoint}: {$e->getMessage()}", null, $e);
        }

        $status = $response->getStatusCode();
        $answer = json_decode((string)$response->getBody(), true);

        if ($status !== 200 || !is_array($answer) || !array_key_exists('report', $answer)) {
            $message = is_array($answer) && is_string($answer['message'] ?? null) ? ': ' . mb_substr($answer['message'], 0, 500) : '.';

            throw new HubException(match ($status) {
                404 => "There is no Tortuga hub at {$this->_endpoint}, or it doesn't take check-ins yet. Check TORTUGA_URL.",
                429 => 'The hub is turning away check-ins from this server for now (too many requests).',
                default => "The hub answered the check-in with {$status}{$message}",
            }, $status);
        }

        return in_array($answer['report'], self::TRIGGERS, true) ? $answer['report'] : null;
    }
}
