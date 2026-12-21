<?php

namespace vaersaagod\parrot\collectors;

use RuntimeException;

/**
 * The Supervisor programs that keep a server's daemons running: the files in
 * /etc/supervisor/conf.d that Supervisor loads (`*.conf`, in sorted order).
 * Forge writes one per daemon (daemon-{id}.conf), with the command, the
 * folder it runs in and the user it runs as. Whether a program is running
 * right now needs root (`supervisorctl status`), so it isn't collected.
 *
 * Files are sent as written, except that values that can hold a secret are
 * replaced by HIDDEN (see redact()). Forge's daemons have no environment,
 * but a hand-written program's `environment=` holds the process's
 * environment values, so all of them are hidden, as PhpFpmCollector leaves
 * out the pools' env[…].
 *
 * Part of the server section (`server.supervisor`). Like the package lists,
 * the files are only sent when the hub asks for them; the hash always goes.
 * Empty when Supervisor isn't installed. If the folder exists but can't be
 * read, the section is left out, so the hub keeps what it had.
 *
 * Plain PHP with no Craft dependencies. `$root` lets the tests point it at
 * fixture files instead of the real server.
 *
 * @author Værsågod
 * @since 1.1.0
 */
class SupervisorCollector extends Collector
{
    // Const Properties
    // =========================================================================

    /**
     * @var string Supervisor's folder of program configurations
     */
    public const CONFIG_DIRECTORY = '/etc/supervisor/conf.d';

    /**
     * @var string The files Supervisor loads from it (Debian's supervisord.conf)
     */
    public const PATTERN = '*.conf';

    /**
     * @var int At most this many files are collected
     */
    public const MAX_FILES = 200;

    /**
     * @var int A larger file is left out
     */
    public const MAX_FILE_BYTES = 262144;

    /**
     * @var int Files are left out once the collected ones add up to this
     */
    public const MAX_TOTAL_BYTES = 1048576;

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
     * @throws RuntimeException if the folder exists but can't be read
     */
    public function collect(): array
    {
        $files = [];

        foreach ($this->files() as $path => $contents) {
            $files[] = ['path' => $path, 'contents' => self::redact($contents)];
        }

        return [
            'hash' => hash('sha256', (string)json_encode($files)),
            'files' => $files,
        ];
    }

    /**
     * A program configuration with HIDDEN in place of every value in
     * `environment=` (the names stay) and of other values that can hold a
     * secret (see Collector::hideSecrets()).
     *
     * @param string $contents
     * @return string
     *
     * @author Værsågod
     * @since 1.1.0
     */
    public static function redact(string $contents): string
    {
        $contents = (string)preg_replace_callback(
            // As Supervisor reads it: any case, = or :, and the value going on
            // through indented lines, blank and comment lines between them included
            '/^([ \t]*environment[ \t]*[=:][ \t]*)(.*(?:(?:\R[ \t]*(?:[;#].*)?)*\R[ \t]+\S.*)*)$/mi',
            fn(array $match) => $match[1] . self::hidePairValues($match[2], true),
            $contents,
        );

        return self::hideSecrets($contents);
    }

    /**
     * The program configurations, as written (secrets not hidden), in the
     * order Supervisor reads them. Files that can't be read or are over the
     * limits are left out with an error.
     *
     * @return array<string, string> contents by path
     * @throws RuntimeException if the folder exists but can't be read
     *
     * @author Værsågod
     * @since 1.1.0
     */
    public function files(): array
    {
        $directory = $this->_root . self::CONFIG_DIRECTORY;

        if (!is_dir($directory)) {
            return [];
        }

        if (!is_readable($directory) || !is_executable($directory)) {
            throw new RuntimeException('Could not read ' . self::CONFIG_DIRECTORY . '.');
        }

        $paths = array_values(array_filter(
            glob($directory . '/' . self::PATTERN) ?: [],
            fn(string $file) => !is_dir($file),
        ));
        sort($paths, SORT_STRING);

        $files = [];
        $bytes = 0;

        foreach (array_slice($paths, 0, self::MAX_FILES) as $file) {
            $path = substr($file, strlen($this->_root));
            $size = @filesize($file);

            if ($size !== false && $size > self::MAX_FILE_BYTES) {
                $this->addError('server.supervisor', "Left out $path: it's larger than 256 KB.");

                continue;
            }

            if ($size !== false && $bytes + $size > self::MAX_TOTAL_BYTES) {
                $this->addError('server.supervisor', "Left out $path: the programs are larger than 1 MB in all.");

                continue;
            }

            $contents = @file_get_contents($file);

            if ($contents === false) {
                $this->addError('server.supervisor', "Could not read $path.");

                continue;
            }

            $files[$path] = $contents;
            $bytes += strlen($contents);
        }

        $leftOut = count($paths) - self::MAX_FILES;

        if ($leftOut > 0) {
            $this->addError('server.supervisor', "Left out $leftOut files: only the first " . self::MAX_FILES . ' are collected.');
        }

        return $files;
    }
}
