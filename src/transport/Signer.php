<?php

namespace vaersaagod\parrot\transport;

use InvalidArgumentException;

/**
 * Signs requests to the hub with a site's key, or a server's key for the
 * server reporter.
 *
 * Every request carries four headers: the site's or server's id
 * (X-Tortuga-Site or X-Tortuga-Server), a unix timestamp, a new random nonce,
 * and a lowercase hex HMAC-SHA256 keyed with the secret of
 * "v1\n{timestamp}\n{nonce}\n{sha256 hex of the body}". The hub rejects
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
     * @var string The start of a site's key, tsk_{siteId}_{secret}
     */
    public const SITE_KEY_PREFIX = 'tsk';

    /**
     * @var string The start of a server's key, tsv_{serverId}_{secret}
     */
    public const SERVER_KEY_PREFIX = 'tsv';

    /**
     * @var string Keys are issued by the hub as {prefix}_{id}_{secret}
     */
    public const KEY_PATTERN = '/^(tsk|tsv)_(\d+)_([A-Za-z0-9]+)$/';

    // Private Properties
    // =========================================================================

    /**
     * @var int
     */
    private int $_id;

    /**
     * @var bool
     */
    private bool $_isServerKey;

    /**
     * @var string
     */
    private string $_secret;

    // Public Methods
    // =========================================================================

    /**
     * @param string $key A site's key (tsk_{siteId}_{secret}) or a server's (tsv_{serverId}_{secret})
     * @throws InvalidArgumentException if the key is malformed
     */
    public function __construct(string $key)
    {
        // The message never includes the key, so it is safe to print and log
        if (preg_match(self::KEY_PATTERN, trim($key), $matches) !== 1) {
            throw new InvalidArgumentException('The key is malformed. It should look like tsk_12_abc… for a site or tsv_12_abc… for a server; copy it from the site\'s or server\'s page in the hub.');
        }

        $this->_isServerKey = $matches[1] === self::SERVER_KEY_PREFIX;
        $this->_id = (int)$matches[2];
        $this->_secret = $matches[3];
    }

    /**
     * The hub's id for the site or server the key belongs to.
     *
     * @return int
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function getId(): int
    {
        return $this->_id;
    }

    /**
     * The hub's id for this site (or server, for a server's key).
     *
     * @return int
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function getSiteId(): int
    {
        return $this->_id;
    }

    /**
     * Whether it's a server's key, for the server reporter.
     *
     * @return bool
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function isServerKey(): bool
    {
        return $this->_isServerKey;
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
            ($this->_isServerKey ? 'X-Tortuga-Server' : 'X-Tortuga-Site') => (string)$this->_id,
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
