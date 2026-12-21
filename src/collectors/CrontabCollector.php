<?php

namespace vaersaagod\parrot\collectors;

use RuntimeException;

/**
 * The system crontab, /etc/crontab, where Forge writes a server's scheduled
 * jobs (each line has the user it runs as). Only this file is read: the
 * files in /etc/cron.d are Forge's and the system's own, and users'
 * crontabs (`crontab -e`) can only be read as root.
 *
 * The file is sent as written, except that values that can hold a secret
 * are replaced by HIDDEN (see Collector::hideSecrets()).
 *
 * Part of the server section (`server.crontab`). Like the package lists, the
 * file is only sent when the hub asks for it; the hash always goes. If it
 * exists but can't be read, the section is left out, so the hub keeps what
 * it had rather than recording an empty crontab.
 *
 * Plain PHP with no Craft dependencies. `$root` lets the tests point it at
 * fixture files instead of the real server.
 *
 * @author Værsågod
 * @since 1.1.0
 */
class CrontabCollector extends Collector
{
    // Const Properties
    // =========================================================================

    /**
     * @var string The system crontab
     */
    public const FILE = '/etc/crontab';

    /**
     * @var int A larger crontab isn't sent
     */
    public const MAX_FILE_BYTES = 262144;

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
     * @return array{hash: string, files: array<int, array{path: string, contents: string}>}
     * @throws RuntimeException if the crontab exists but can't be read, or is too large
     */
    public function collect(): array
    {
        $files = [];
        $file = $this->_root . self::FILE;

        if (file_exists($file)) {
            $size = @filesize($file);

            if ($size !== false && $size > self::MAX_FILE_BYTES) {
                throw new RuntimeException('Left out ' . self::FILE . ": it's larger than 256 KB.");
            }

            $contents = @file_get_contents($file);

            if ($contents === false) {
                throw new RuntimeException('Could not read ' . self::FILE . '.');
            }

            $files[] = ['path' => self::FILE, 'contents' => self::hideSecrets($contents)];
        }

        return [
            'hash' => hash('sha256', (string)json_encode($files)),
            'files' => $files,
        ];
    }
}
