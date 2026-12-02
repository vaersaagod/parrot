<?php

namespace vaersaagod\tortugaclient\transport;

use InvalidArgumentException;

/**
 * Signs requests to the hub with the site's key.
 *
 * Every request carries four headers: the site id, a unix timestamp, a new
 * random nonce, and a lowercase hex HMAC-SHA256 keyed with the site's secret
 * of "v1\n{timestamp}\n{nonce}\n{sha256 hex of the body}". The hub rejects
 * requests more than five minutes off its clock and nonces it has seen.
 *
 * Plain PHP with no Craft dependencies, so it can be unit tested.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class Signer
{
    // Const Properties
    // =========================================================================

    /**
     * @var string The signing scheme, the first line of the signed message
     */
    public const VERSION = 'v1';

    /**
     * @var string Keys are issued by the hub as tsk_{siteId}_{secret}
     */
    public const KEY_PATTERN = '/^tsk_(\d+)_([A-Za-z0-9]+)$/';

    // Private Properties
    // =========================================================================

    /**
     * @var int
     */
    private int $_siteId;

    /**
     * @var string
     */
    private string $_secret;

    // Public Methods
    // =========================================================================

    /**
     * @param string $key The site's key, tsk_{siteId}_{secret}
     * @throws InvalidArgumentException if the key is malformed
     */
    public function __construct(string $key)
    {
        // The message never includes the key, so it is safe to print and log
        if (preg_match(self::KEY_PATTERN, trim($key), $matches) !== 1) {
            throw new InvalidArgumentException('The key is malformed. It should look like tsk_12_abc…; copy it from the site\'s page in the hub.');
        }

        $this->_siteId = (int)$matches[1];
        $this->_secret = $matches[2];
    }

    /**
     * The hub's id for this site.
     *
     * @return int
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function getSiteId(): int
    {
        return $this->_siteId;
    }

    /**
     * The signature headers for a request with this body. The timestamp and
     * nonce are only passed in tests.
     *
     * @param string $body The exact request body
     * @param int|null $timestamp
     * @param string|null $nonce
     * @return array<string, string>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function headers(string $body, ?int $timestamp = null, ?string $nonce = null): array
    {
        $timestamp ??= time();
        $nonce ??= bin2hex(random_bytes(16));

        return [
            'X-Tortuga-Site' => (string)$this->_siteId,
            'X-Tortuga-Timestamp' => (string)$timestamp,
            'X-Tortuga-Nonce' => $nonce,
            'X-Tortuga-Signature' => self::signature($this->_secret, $timestamp, $nonce, $body),
        ];
    }

    /**
     * @param string $secret
     * @param int $timestamp
     * @param string $nonce
     * @param string $body
     * @return string
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function signature(string $secret, int $timestamp, string $nonce, string $body): string
    {
        $message = implode("\n", [self::VERSION, $timestamp, $nonce, hash('sha256', $body)]);

        return hash_hmac('sha256', $message, $secret);
    }
}
