<?php

namespace vaersaagod\parrot\collectors;

/**
 * nginx's configuration, as nginx itself loads it: /etc/nginx/nginx.conf,
 * then every file it includes, in the order nginx reads them. Includes are
 * resolved the way nginx does (relative paths against /etc/nginx, globs
 * sorted), so this works with whatever layout a server has, like Forge's
 * newer forge-conf/{id}/site.conf and its older forge-conf/{domain}/ folders.
 *
 * Only files inside /etc/nginx are read, and never anything in
 * /etc/nginx/ssl, where the certificates' private keys are. Files are sent
 * as written, except that header and parameter values that can hold a
 * secret and passwords in URLs are replaced by HIDDEN (see redact()).
 *
 * Part of the server section (`server.nginx`). Like the package lists, the
 * files are only sent when the hub asks for them; the hash always goes.
 *
 * Plain PHP with no Craft dependencies. `$root` lets the tests point it at
 * fixture files instead of the real server.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class NginxCollector extends Collector
{
    // Const Properties
    // =========================================================================

    /**
     * @var string nginx's configuration folder, which relative includes are resolved against
     */
    public const CONFIG_DIRECTORY = '/etc/nginx';

    /**
     * @var string The file nginx starts from
     */
    public const MAIN_FILE = '/etc/nginx/nginx.conf';

    /**
     * @var string Never read: Forge keeps the certificates and their private keys here
     */
    public const SSL_DIRECTORY = '/etc/nginx/ssl';

    /**
     * @var string What a hidden value is replaced with
     */
    public const HIDDEN = PhpFpmCollector::HIDDEN;

    /**
     * @var int At most this many files are collected
     */
    public const MAX_FILES = 500;

    /**
     * @var int A larger file is left out (large redirect maps still fit)
     */
    public const MAX_FILE_BYTES = 1048576;

    /**
     * @var int Files are left out once the collected ones add up to this
     */
    public const MAX_TOTAL_BYTES = 2097152;

    /**
     * @var int Includes nested deeper than this aren't followed (include loops)
     */
    public const MAX_DEPTH = 10;

    /**
     * @var string Names that can hold a secret: PhpFpmCollector's, plus keys
     * (APP_KEY, X-Api-Key) and cookies. Hyphens are matched as underscores.
     */
    public const SECRET_NAME_PATTERN = '/(pass|pwd|(^|[._])pw$|secret|token|licen[cs]e|api_?key|(^|_)key$|auth|dsn|credential|cookie)/i';

    /**
     * @var string[] Directives whose value is hidden when the name they set
     * matches SECRET_NAME_PATTERN ("proxy_set_header Authorization …",
     * "fastcgi_param DB_PASSWORD …", "set $api_token …")
     */
    public const NAMED_VALUE_DIRECTIVES = ['proxy_set_header', 'fastcgi_param', 'uwsgi_param', 'scgi_param', 'grpc_set_header', 'add_header', 'set'];

    /**
     * @var string[] Directives whose whole value is a secret
     */
    public const SECRET_DIRECTIVES = ['secure_link_secret', 'secure_link_md5'];

    // Private Properties
    // =========================================================================

    /**
     * @var string Prefix for every file path (empty on a real server)
     */
    private string $_root;

    /**
     * @var array<string, string> The files read so far, contents by path
     */
    private array $_files = [];

    /**
     * @var int The size of the files read so far
     */
    private int $_bytes = 0;

    /**
     * @var int How many files were left out because there were too many
     */
    private int $_leftOut = 0;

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
     * The files nginx loads, as written (not redacted), in the order nginx
     * reads them. Keyed by the path as included: a site's file is
     * /etc/nginx/sites-enabled/example.no, not the sites-available file it
     * links to. Empty when nginx isn't installed. A file that is included
     * several times (fastcgi_params) is listed once.
     *
     * @return array<string, string> contents by path
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function files(): array
    {
        $this->_files = [];
        $this->_bytes = 0;
        $this->_leftOut = 0;

        if (!is_file($this->_root . self::MAIN_FILE)) {
            return [];
        }

        $this->_read(self::MAIN_FILE, 0);

        if ($this->_leftOut > 0) {
            $this->addError('server.nginx', "Left out $this->_leftOut files: only the first " . self::MAX_FILES . ' are collected.');
        }

        return $this->_files;
    }

    /**
     * The include patterns in a config file, in order, as written
     * ("forge-conf/1234567/before/*", "/etc/nginx/mime.types"). Includes in
     * comments don't count.
     *
     * @param string $contents
     * @return string[]
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function includes(string $contents): array
    {
        $patterns = [];

        foreach (explode("\n", $contents) as $line) {
            array_push($patterns, ...self::_lineIncludes($line));
        }

        return $patterns;
    }

    /**
     * A config file with its includes filled in, recursively, the way nginx
     * reads it. Each include line is kept, followed by the files it matches
     * (indented like the include, between "# --- {path}" and
     * "# --- end of {path}" lines). An include that matches nothing adds
     * nothing.
     *
     * @param array<string, string> $files contents by path (see files())
     * @param string $path The file to start from
     * @return string
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function expand(array $files, string $path): string
    {
        return self::_expand($files, $path, 0);
    }

    /**
     * The paths among `$files` that an include pattern matches, as nginx
     * resolves it: a relative pattern is relative to /etc/nginx, and a glob
     * matches in sorted order.
     *
     * @param string[] $paths
     * @param string $pattern
     * @return string[]
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function resolve(array $paths, string $pattern): array
    {
        $absolute = self::absolute($pattern);

        if (!self::isGlob($pattern)) {
            return in_array($absolute, $paths, true) ? [$absolute] : [];
        }

        $matches = array_values(array_filter($paths, fn(string $path) => fnmatch($absolute, $path, FNM_PATHNAME)));
        sort($matches, SORT_STRING);

        return $matches;
    }

    /**
     * A config file without its comments: everything from an unquoted # to
     * the end of the line.
     *
     * @param string $contents
     * @return string
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function withoutComments(string $contents): string
    {
        return implode("\n", array_map(fn(string $line) => self::_lineWithoutComment($line), explode("\n", $contents)));
    }

    /**
     * Replaces values that can hold a secret with HIDDEN:
     *
     * - headers, FastCGI parameters and variables whose name looks like a
     *   secret (see NAMED_VALUE_DIRECTIVES), unless the value is made only of
     *   other variables, like `proxy_set_header Authorization
     *   $http_authorization` or `set $cache_key "$scheme$host$request_uri"`;
     * - the secure_link secrets;
     * - user names and passwords in URLs (`https://user:pass@…`).
     *
     * @param string $contents
     * @return string
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function redact(string $contents): string
    {
        $value = '("[^"]*"|\'[^\']*\'|[^;]+?)';

        // A lookbehind, so the next directive on the same line still matches
        $contents = (string)preg_replace_callback(
            '/(?<=^|[;{}])(\s*(?:' . implode('|', self::NAMED_VALUE_DIRECTIVES) . ')\s+)("[^"]*"|\'[^\']*\'|[^\s;]+)(\s+)' . $value . '(\s*;)/m',
            function(array $match): string {
                // Header names use hyphens where settings use underscores (X-Api-Key)
                $name = str_replace('-', '_', trim($match[2], '"\''));
                // Only variables, with no letters or digits of its own between them
                $isComputed = preg_match('/[a-z0-9]/i', (string)preg_replace('/\$(\w+|\{\w+\})/', '', $match[4])) !== 1;

                if (preg_match(self::SECRET_NAME_PATTERN, $name) !== 1 || $isComputed) {
                    return $match[0];
                }

                return $match[1] . $match[2] . $match[3] . self::HIDDEN . $match[5];
            },
            $contents,
        );

        $contents = (string)preg_replace(
            '/(?<=^|[;{}])(\s*(?:' . implode('|', self::SECRET_DIRECTIVES) . ')\s+)' . $value . '(\s*;)/m',
            '$1' . self::HIDDEN . '$3',
            $contents,
        );

        return (string)preg_replace('#\b([a-z][a-z0-9+.-]*://)[^/\s@;"\']+@#i', '$1' . self::HIDDEN . '@', $contents);
    }

    /**
     * The absolute path of an include pattern: nginx resolves a relative one
     * against its configuration folder.
     *
     * @param string $pattern
     * @return string
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function absolute(string $pattern): string
    {
        return str_starts_with($pattern, '/') ? $pattern : self::CONFIG_DIRECTORY . '/' . $pattern;
    }

    /**
     * Whether nginx treats an include pattern as a glob.
     *
     * @param string $pattern
     * @return bool
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function isGlob(string $pattern): bool
    {
        return strpbrk($pattern, '*?[') !== false;
    }

    // Private Methods
    // =========================================================================

    /**
     * Reads a file and, recursively, the files it includes.
     *
     * @param string $path
     * @param int $depth
     */
    private function _read(string $path, int $depth): void
    {
        if (isset($this->_files[$path])) {
            return;
        }

        if (count($this->_files) >= self::MAX_FILES) {
            $this->_leftOut++;

            return;
        }

        $file = $this->_root . $path;
        $size = @filesize($file);

        if ($size !== false && $size > self::MAX_FILE_BYTES) {
            $this->addError('server.nginx', "Left out $path: it's larger than 1 MB.");

            return;
        }

        if ($size !== false && $this->_bytes + $size > self::MAX_TOTAL_BYTES) {
            $this->addError('server.nginx', "Left out $path: the configuration is larger than 2 MB in all.");

            return;
        }

        $contents = @file_get_contents($file);

        if ($contents === false) {
            $this->addError('server.nginx', "Could not read $path.");

            return;
        }

        $this->_files[$path] = $contents;
        $this->_bytes += strlen($contents);

        if ($depth >= self::MAX_DEPTH) {
            $this->addError('server.nginx', "Did not follow the includes in $path: they're nested more than " . self::MAX_DEPTH . ' deep.');

            return;
        }

        foreach (self::includes($contents) as $pattern) {
            foreach ($this->_matches($pattern) as $included) {
                $this->_read($included, $depth + 1);
            }
        }
    }

    /**
     * The files on disk an include pattern matches, as paths without the
     * root. Files outside /etc/nginx are left out with an error; files in
     * /etc/nginx/ssl and folders are left out silently. A missing file
     * that isn't a glob is kept, so reading it records the error.
     *
     * @param string $pattern
     * @return string[]
     */
    private function _matches(string $pattern): array
    {
        $absolute = self::absolute($pattern);
        $files = self::isGlob($pattern) ? (glob($this->_root . $absolute) ?: []) : [$this->_root . $absolute];
        $paths = [];

        foreach ($files as $file) {
            $path = substr($file, strlen($this->_root));

            if (is_dir($file) || self::_isInside($path, self::SSL_DIRECTORY)) {
                continue;
            }

            if (!file_exists($file)) {
                $paths[] = $path;

                continue;
            }

            $real = (string)realpath($file);
            $directory = (string)realpath($this->_root . self::CONFIG_DIRECTORY);
            $ssl = $directory . substr(self::SSL_DIRECTORY, strlen(self::CONFIG_DIRECTORY));

            if (!self::_isInside($real, $directory)) {
                $this->addError('server.nginx', "Did not read $path: it's outside " . self::CONFIG_DIRECTORY . '.');

                continue;
            }

            if (!self::_isInside($real, $ssl)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @param string $path
     * @param string $directory
     * @return bool
     */
    private static function _isInside(string $path, string $directory): bool
    {
        return $directory !== '' && str_starts_with($path, rtrim($directory, '/') . '/');
    }

    /**
     * @param array<string, string> $files
     * @param string $path
     * @param int $depth
     * @return string
     */
    private static function _expand(array $files, string $path, int $depth): string
    {
        $contents = $files[$path] ?? '';

        if ($depth >= self::MAX_DEPTH) {
            return $contents;
        }

        $lines = [];

        foreach (explode("\n", $contents) as $line) {
            $lines[] = $line;
            $indent = substr($line, 0, strspn($line, " \t"));

            foreach (self::_lineIncludes($line) as $pattern) {
                foreach (self::resolve(array_keys($files), $pattern) as $included) {
                    $lines[] = "$indent# --- $included";

                    foreach (explode("\n", rtrim(self::_expand($files, $included, $depth + 1), "\n")) as $includedLine) {
                        $lines[] = $includedLine === '' ? '' : $indent . $includedLine;
                    }

                    $lines[] = "$indent# --- end of $included";
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * The include patterns on one line.
     *
     * @param string $line
     * @return string[]
     */
    private static function _lineIncludes(string $line): array
    {
        preg_match_all('/(?:^|[;{}])\s*include\s+(?:"([^"]*)"|\'([^\']*)\'|([^\s;]+))\s*;/', self::_lineWithoutComment($line), $matches, PREG_SET_ORDER);

        return array_map(fn(array $match) => ($match[1] ?? '') . ($match[2] ?? '') . ($match[3] ?? ''), $matches);
    }

    /**
     * One line without its comment, if it has one. A # inside quotes isn't a
     * comment.
     *
     * @param string $line
     * @return string
     */
    private static function _lineWithoutComment(string $line): string
    {
        $quote = null;
        $length = strlen($line);

        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];

            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '#') {
                return substr($line, 0, $i);
            }
        }

        return $line;
    }
}
