<?php

namespace vaersaagod\tortugaclient\collectors;

use RuntimeException;

/**
 * The configuration of every PHP-FPM version installed on the server, read
 * from its files under /etc/php/{version}/fpm: php.ini, then conf.d/*.ini in
 * the order PHP loads them, the [global] section of php-fpm.conf, and each
 * pool in pool.d/*.conf with its php_value/php_admin_value overrides.
 *
 * This is what the website runs with. The report itself runs on the command
 * line, whose own php.ini (/etc/php/{version}/cli) Forge keeps separately.
 *
 * Only what the files set is reported; a setting that isn't there has PHP's
 * default. Values are reported as written ("Off", "E_ALL & ~E_DEPRECATED").
 * Settings that can hold a password or token are replaced by HIDDEN, and the
 * pools' env[…] entries are left out, since they hold environment values.
 *
 * Part of the server section (`server.php_fpm`). Like the package lists, the
 * versions are only sent when the hub asks for them; the hash always goes.
 *
 * Plain PHP with no Craft dependencies. `$root` lets the tests point it at
 * fixture files instead of the real server.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class PhpFpmCollector extends Collector
{
    // Const Properties
    // =========================================================================

    /**
     * @var string What a hidden value is replaced with
     */
    public const HIDDEN = '(hidden)';

    /**
     * @var string Setting names that can hold a secret: mysqli.default_pw,
     * newrelic.license, blackfire.server_token, datadog.api_key, …
     */
    public const SECRET_NAME_PATTERN = '/(pass|pwd|(^|[._])pw$|secret|token|licen[cs]e|api_?key|auth|dsn|credential)/i';

    /**
     * @var string Values that can contain credentials: anything with a URL
     * scheme or a query string. That covers a Redis session.save_path in all
     * its forms ("tcp://…?auth=…", "127.0.0.1:6379?auth[]=user&auth[]=…") and
     * URLs with a user name and password, without trying to recognise every
     * way of writing a password. Plain paths stay visible.
     */
    public const SECRET_VALUE_PATTERN = '#(://|\?)#';

    // Private Properties
    // =========================================================================

    /**
     * @var string Prefix for every file path (empty on a real server)
     */
    private string $_root;

    // Public Methods
    // =========================================================================

    /**
     * @param string $root
     */
    public function __construct(string $root = '')
    {
        $this->_root = rtrim($root, '/');
    }

    /**
     * @inheritdoc
     * @return array{hash: string, versions: array<int, array<string, mixed>>}
     */
    public function collect(): array
    {
        $versions = [];

        foreach (glob($this->_root . '/etc/php/*/fpm/php.ini') ?: [] as $phpIni) {
            $directory = dirname($phpIni);
            $version = basename(dirname($directory));

            if (preg_match('/^\d+\.\d+$/', $version) !== 1) {
                continue;
            }

            $config = $this->_version($version, $directory);

            if ($config !== null) {
                $versions[] = $config;
            }
        }

        usort($versions, fn(array $a, array $b) => version_compare($a['version'], $b['version']));

        return [
            'hash' => hash('sha256', (string)json_encode($versions)),
            'versions' => $versions,
        ];
    }

    /**
     * Parses a php.ini or conf.d file into its settings and the extensions it
     * loads (extension= and zend_extension= lines, by name: "opcache").
     *
     * @param string $contents
     * @return array{settings: array<string, string>, extensions: string[]}
     * @throws RuntimeException if PHP's ini parser can't read it
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseIni(string $contents): array
    {
        $extensions = [];

        // A file can load several extensions, and an ini parser keeps only the last
        preg_match_all('/^\s*(?:zend_)?extension\s*=\s*["\']?([^"\'\s;]+)/m', $contents, $matches);

        foreach ($matches[1] as $extension) {
            $extensions[] = (string)preg_replace('/\.(so|dll)$/', '', basename($extension));
        }

        $settings = @parse_ini_string($contents, false, INI_SCANNER_RAW);

        if ($settings === false) {
            throw new RuntimeException('PHP could not parse it.');
        }

        unset($settings['extension'], $settings['zend_extension']);

        return [
            'settings' => self::_scalars($settings),
            'extensions' => $extensions,
        ];
    }

    /**
     * Parses a pool file (pool.d/*.conf) into its pools. Each pool has its
     * FPM settings (pm, pm.max_children, request_terminate_timeout, …) and the
     * php.ini settings it overrides; php_admin_value wins over php_value.
     *
     * @param string $contents
     * @return array<int, array{name: string, settings: array<string, string>, ini: array<string, string>}>
     * @throws RuntimeException if PHP's ini parser can't read it
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parsePools(string $contents): array
    {
        $sections = @parse_ini_string($contents, true, INI_SCANNER_RAW);

        if ($sections === false) {
            throw new RuntimeException('PHP could not parse it.');
        }

        $pools = [];

        foreach ($sections as $name => $values) {
            if (!is_array($values)) {
                continue;
            }

            $ini = array_merge(
                self::_scalars($values['php_value'] ?? []),
                self::_scalars($values['php_flag'] ?? []),
                self::_scalars($values['php_admin_value'] ?? []),
                self::_scalars($values['php_admin_flag'] ?? []),
            );

            // env[…] (environment values) and the overrides above are arrays
            $settings = self::_scalars($values);
            ksort($settings);
            ksort($ini);

            $pools[] = [
                'name' => (string)$name,
                'settings' => self::redact($settings),
                'ini' => self::redact($ini),
            ];
        }

        return $pools;
    }

    /**
     * Replaces the values of settings that can hold a secret with HIDDEN.
     *
     * @param array<string, string> $settings
     * @return array<string, string>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function redact(array $settings): array
    {
        foreach ($settings as $name => $value) {
            if (preg_match(self::SECRET_NAME_PATTERN, (string)$name) === 1 || preg_match(self::SECRET_VALUE_PATTERN, $value) === 1) {
                $settings[$name] = $value === '' ? '' : self::HIDDEN;
            }
        }

        return $settings;
    }

    // Private Methods
    // =========================================================================

    /**
     * One version's configuration, or null if its php.ini can't be read.
     *
     * @param string $version
     * @param string $directory e.g. /etc/php/8.3/fpm
     * @return array{version: string, ini: array<string, string>, extensions: string[], global: array<string, string>, pools: array<int, array{name: string, settings: array<string, string>, ini: array<string, string>}>}|null
     */
    private function _version(string $version, string $directory): ?array
    {
        $ini = [];
        $extensions = [];

        // PHP reads php.ini first, then conf.d in alphabetical order; later files win
        $iniFiles = glob($directory . '/conf.d/*.ini') ?: [];
        sort($iniFiles);

        foreach (array_merge([$directory . '/php.ini'], $iniFiles) as $file) {
            $parsed = $this->_parse($file, fn(string $contents) => self::parseIni($contents));

            if ($parsed === null) {
                if ($file === $directory . '/php.ini') {
                    return null;
                }

                continue;
            }

            $ini = array_merge($ini, $parsed['settings']);
            array_push($extensions, ...$parsed['extensions']);
        }

        ksort($ini);

        $poolFiles = glob($directory . '/pool.d/*.conf') ?: [];
        sort($poolFiles);
        $pools = [];

        foreach ($poolFiles as $file) {
            array_push($pools, ...($this->_parse($file, fn(string $contents) => self::parsePools($contents)) ?? []));
        }

        $global = [];

        if (file_exists($directory . '/php-fpm.conf')) {
            $sections = $this->_parse($directory . '/php-fpm.conf', function(string $contents) {
                $sections = @parse_ini_string($contents, true, INI_SCANNER_RAW);

                if ($sections === false) {
                    throw new RuntimeException('PHP could not parse it.');
                }

                return $sections;
            });

            $global = self::_scalars($sections['global'] ?? []);
            unset($global['include']);
            ksort($global);
        }

        return [
            'version' => $version,
            'ini' => self::redact($ini),
            'extensions' => array_values(array_unique($extensions)),
            'global' => self::redact($global),
            'pools' => $pools,
        ];
    }

    /**
     * Reads and parses a file. When either fails, the error is recorded and
     * null returned, so the rest of the configuration is still reported.
     *
     * @template T
     * @param string $file
     * @param callable(string): T $parser
     * @return T|null
     */
    private function _parse(string $file, callable $parser): mixed
    {
        $path = substr($file, strlen($this->_root));
        $contents = @file_get_contents($file);

        if ($contents === false) {
            $this->addError('server.php-fpm', "Could not read $path.");

            return null;
        }

        try {
            return $parser($contents);
        } catch (RuntimeException $e) {
            $this->addError('server.php-fpm', "Could not parse $path: {$e->getMessage()}");

            return null;
        }
    }

    /**
     * The string values of a parsed ini array; nested arrays are left out.
     *
     * @param mixed $values
     * @return array<string, string>
     */
    private static function _scalars(mixed $values): array
    {
        $scalars = [];

        foreach (is_array($values) ? $values : [] as $name => $value) {
            if (is_scalar($value)) {
                $scalars[(string)$name] = (string)$value;
            }
        }

        return $scalars;
    }
}
