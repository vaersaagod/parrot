<?php

namespace vaersaagod\parrot\server;

use InvalidArgumentException;
use vaersaagod\parrot\transport\Signer;

/**
 * The server reporter's configuration: the hub's URL and the server's key.
 *
 * They're read from parrot.env, a file of NAME=value lines next to the phar
 * (or the file given with --config), with TORTUGA_URL and TORTUGA_KEY from
 * the environment as the fallback:
 *
 *     TORTUGA_URL=https://tortuga.example.com
 *     TORTUGA_KEY=tsv_12_…
 *
 * Plain PHP with no Craft dependencies.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class Config
{
    // Const Properties
    // =========================================================================

    /**
     * @var string The config file's name, looked for next to the phar
     */
    public const FILE_NAME = 'parrot.env';

    // Private Properties
    // =========================================================================

    /**
     * @var string
     */
    private string $_hubUrl;

    /**
     * @var Signer
     */
    private Signer $_signer;

    /**
     * @var string|null
     */
    private ?string $_path;

    // Public Methods
    // =========================================================================

    /**
     * @param string $hubUrl
     * @param string $key
     * @param string|null $path The file it came from, if any
     * @throws ConfigException if the URL or the key is wrong
     */
    public function __construct(string $hubUrl, string $key, ?string $path = null)
    {
        if (preg_match('#^https?://[^/\s]+#i', $hubUrl) !== 1) {
            throw new ConfigException('TORTUGA_URL must be the hub\'s address, starting with https://.');
        }

        try {
            $signer = new Signer($key);
        } catch (InvalidArgumentException $e) {
            throw new ConfigException('TORTUGA_KEY: ' . $e->getMessage(), 0, $e);
        }

        if (!$signer->isServerKey()) {
            throw new ConfigException('TORTUGA_KEY is a site\'s key (tsk_…), for the Parrot plugin. The server reporter needs a server\'s key (tsv_…), from the server\'s page in the hub.');
        }

        $this->_hubUrl = $hubUrl;
        $this->_signer = $signer;
        $this->_path = $path;
    }

    /**
     * Reads the configuration from the file, or from the environment when
     * there is no file.
     *
     * @param string|null $path The file given with --config, or null for parrot.env next to the phar
     * @return self
     * @throws ConfigException if it is missing or wrong
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function load(?string $path = null): self
    {
        $explicit = $path !== null;
        $path ??= self::defaultPath();
        $values = [];

        if (is_file($path)) {
            $contents = @file_get_contents($path);

            if ($contents === false) {
                throw new ConfigException("Could not read {$path}. It should be readable by the user the reporter runs as.");
            }

            $values = self::parse($contents);
        } elseif ($explicit) {
            throw new ConfigException("There is no config file at {$path}.");
        }

        $hubUrl = $values['TORTUGA_URL'] ?? self::_env('TORTUGA_URL');
        $key = $values['TORTUGA_KEY'] ?? self::_env('TORTUGA_KEY');

        if ($hubUrl === null || $key === null) {
            throw new ConfigException("TORTUGA_URL and TORTUGA_KEY are not set. Put them in {$path}, from the server's page in the hub.");
        }

        return new self($hubUrl, $key, is_file($path) ? $path : null);
    }

    /**
     * parrot.env next to the phar, or in the current folder when running
     * from a checkout.
     *
     * @return string
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function defaultPath(): string
    {
        $phar = \Phar::running(false);
        $folder = $phar !== '' ? dirname($phar) : (getcwd() ?: '.');

        return $folder . '/' . self::FILE_NAME;
    }

    /**
     * Parses NAME=value lines. Blank lines and lines starting with # are
     * skipped, and quotes around a value are removed.
     *
     * @param string $contents
     * @return array<string, string>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parse(string $contents): array
    {
        $values = [];

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $line, 2);
            $name = trim(preg_replace('/^export\s+/', '', $name) ?? $name);
            $value = trim($value);

            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }

            if ($value !== '') {
                $values[$name] = $value;
            }
        }

        return $values;
    }

    /**
     * @return string
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function getHubUrl(): string
    {
        return $this->_hubUrl;
    }

    /**
     * @return Signer A signer with the server's key
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function getSigner(): Signer
    {
        return $this->_signer;
    }

    /**
     * @return string|null The file the configuration came from, or null when it came from the environment
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function getPath(): ?string
    {
        return $this->_path;
    }

    // Private Methods
    // =========================================================================

    /**
     * @param string $name
     * @return string|null
     */
    private static function _env(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
