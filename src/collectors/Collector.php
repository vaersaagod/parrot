<?php

namespace vaersaagod\parrot\collectors;

use Throwable;

/**
 * Base class for the report's collectors. A failing part of a collector is
 * recorded as an error and left out of the report, so the rest still arrives.
 * On the hub, a key that is left out means "could not be collected, keep the
 * last value", which is different from an empty value.
 *
 * Plain PHP with no Craft dependencies, so collectors can be unit tested.
 *
 * @author Værsågod
 * @since 1.0.0
 */
abstract class Collector
{
    // Const Properties
    // =========================================================================

    /**
     * @var string What a hidden value is replaced with
     */
    public const HIDDEN = '(hidden)';

    /**
     * @var string Names that can hold a secret: passwords, tokens, keys
     * (APP_KEY, X-Api-Key), licences, DSNs, cookies and so on. Hyphens are
     * matched as underscores.
     */
    public const SECRET_NAME_PATTERN = '/(pass|pwd|(^|[._])pw$|secret|token|licen[cs]e|api_?key|(^|_)key$|auth|dsn|credential|cookie)/i';

    /**
     * @var string[] Commands whose `-p` option takes the password attached
     * (`mysqldump -u forge -pSECRET`). Elsewhere `-p` means other things
     * (`mkdir -p`), so it's only hidden on lines that run one of these.
     */
    public const PASSWORD_FLAG_COMMANDS = ['mysql', 'mysqldump', 'mysqladmin', 'mariadb', 'mariadb-dump', 'mariadb-admin'];

    /**
     * @var array<string, array{option: string, takesValue: string[]|null}>
     * Commands whose password goes with a short option, attached or after a
     * space (`sshpass -p SECRET ssh …`, `redis-cli -a SECRET`). sshpass's
     * options come before the command it runs, so they end at the first word
     * that is neither an option nor the value of one in `takesValue`, and
     * the command's own `-p` (`ssh -p 22`) stays. redis-cli's `-a` is hidden
     * wherever it comes among its arguments (`takesValue` null).
     */
    public const PASSWORD_OPTION_COMMANDS = [
        'sshpass' => ['option' => '-p', 'takesValue' => ['-f', '-d', '-P']],
        'redis-cli' => ['option' => '-a', 'takesValue' => null],
    ];

    // Private Properties
    // =========================================================================

    /**
     * @var array<int, array{collector: string, message: string}>
     */
    private array $_errors = [];

    // Public Methods
    // =========================================================================

    /**
     * Collects this collector's part of the report.
     *
     * @return array<mixed> a keyed section, or a list (plugins)
     *
     * @author Værsågod
     * @since 1.0.0
     */
    abstract public function collect(): array;

    /**
     * The parts that could not be collected during the last collect().
     *
     * @return array<int, array{collector: string, message: string}>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function getErrors(): array
    {
        return $this->_errors;
    }

    /**
     * Replaces values that can hold a secret in command lines and the files
     * they come from (a crontab, Supervisor's program configs) with HIDDEN:
     *
     * - `NAME=value` where the name looks like a secret (SECRET_NAME_PATTERN):
     *   environment lines (`API_TOKEN=abc`), ini settings (`password = abc`),
     *   variables set before a command (`API_TOKEN=abc php …`) and query
     *   parameters (`?token=abc&page=2`). `PATH=`, `SHELL=` and `MAILTO=`
     *   stay;
     * - options whose name looks like a secret, `--password=abc` and
     *   `--token abc` (not `--no-interaction`);
     * - headers whose name looks like a secret, `-H "Authorization: Bearer …"`,
     *   and curl's `-u user:pass`;
     * - the password attached to `-p` on lines that run mysql or mysqldump
     *   (PASSWORD_FLAG_COMMANDS), and given to `sshpass -p` and
     *   `redis-cli -a` (PASSWORD_OPTION_COMMANDS), also inside quotes
     *   (`bash -c "mysqldump -pSECRET …"`);
     * - user names and passwords in URLs (`https://user:pass@…`).
     *
     * Quotes around a hidden value are kept, so the line still reads the same.
     *
     * @param string $text
     * @return string
     *
     * @author Værsågod
     * @since 1.1.0
     */
    public static function hideSecrets(string $text): string
    {
        $text = self::_hideNamedValues($text);
        $text = self::_hideOptions($text);
        $text = self::_hideHeaders($text);
        $text = self::_hidePasswordFlags($text);

        return self::hideUrlPasswords($text);
    }

    /**
     * Replaces user names and passwords in URLs (`https://user:pass@host/`)
     * with HIDDEN.
     *
     * @param string $text
     * @return string
     *
     * @author Værsågod
     * @since 1.1.0
     */
    public static function hideUrlPasswords(string $text): string
    {
        return (string)preg_replace('#\b([a-z][a-z0-9+.-]*://)[^/\s@;"\']+@#i', '$1' . self::HIDDEN . '@', $text);
    }

    /**
     * Replaces the values of the `NAME=value` pairs in a text with HIDDEN:
     * those whose name looks like a secret, or with `$whateverTheName` all
     * of them (Supervisor's `environment=`). A value is quoted, or runs up to
     * whitespace, a shell operator, an `&` (the next query parameter) or a
     * comma before the next pair. Empty values and values made only of
     * variables stay.
     *
     * @param string $text
     * @param bool $whateverTheName
     * @return string
     *
     * @author Værsågod
     * @since 1.1.0
     */
    public static function hidePairValues(string $text, bool $whateverTheName = false): string
    {
        preg_match_all('/(?<![\w.$-])([A-Za-z_][\w.-]*)=/', $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        // From the end, so the offsets of the pairs before stay right
        foreach (array_reverse($matches) as $match) {
            [$name, $offset] = $match[1];

            if (!$whateverTheName && !self::isSecretName($name)) {
                continue;
            }

            $start = $offset + strlen($name) + 1;
            $length = self::_valueLength($text, $start);
            $text = substr_replace($text, self::_hidden(substr($text, $start, $length)), $start, $length);
        }

        return $text;
    }

    /**
     * Whether a name (a variable, option or header) looks like it holds a
     * secret.
     *
     * @param string $name
     * @return bool
     *
     * @author Værsågod
     * @since 1.1.0
     */
    public static function isSecretName(string $name): bool
    {
        return preg_match(self::SECRET_NAME_PATTERN, str_replace('-', '_', $name)) === 1;
    }

    // Protected Methods
    // =========================================================================

    /**
     * Sets `$data[$key]` to what the callback returns. If it throws, the key
     * is left out and the error recorded under the part's name.
     *
     * @param array<string, mixed> $data
     * @param string $key
     * @param string $part e.g. "server.upgrades"
     * @param callable(): mixed $callback
     *
     * @author Værsågod
     * @since 1.0.0
     */
    protected function addIfCollected(array &$data, string $key, string $part, callable $callback): void
    {
        try {
            $data[$key] = $callback();
        } catch (Throwable $e) {
            $this->addError($part, $e->getMessage());
        }
    }

    /**
     * @param string $part
     * @param string $message
     *
     * @author Værsågod
     * @since 1.0.0
     */
    protected function addError(string $part, string $message): void
    {
        $this->_errors[] = [
            'collector' => $part,
            'message' => mb_substr($message, 0, 1000),
        ];
    }

    // Private Methods
    // =========================================================================

    /**
     * Hides the values of `NAME=value` pairs whose name looks like a secret:
     * first whole lines (`API_TOKEN=abc`, `password = abc`), where the value
     * runs to the end of the line, then pairs anywhere (`API_TOKEN=abc php …`,
     * `?token=abc&page=2`, see hidePairValues()).
     *
     * @param string $text
     * @return string
     */
    private static function _hideNamedValues(string $text): string
    {
        $text = (string)preg_replace_callback(
            '/^([ \t]*)([A-Za-z_][\w.-]*)([ \t]*=[ \t]*)(.*?)([ \t]*)$/m',
            fn(array $match) => self::isSecretName($match[2])
                ? $match[1] . $match[2] . $match[3] . self::_hidden($match[4]) . $match[5]
                : $match[0],
            $text,
        );

        return self::hidePairValues($text);
    }

    /**
     * Hides the values of options whose name looks like a secret:
     * `--password=abc`, `--api-key abc`, `--token "abc"`. A value after a
     * space must not start with a dash, which would make it the next option.
     * Negated flags (`--no-auth`) are left alone.
     *
     * @param string $text
     * @return string
     */
    private static function _hideOptions(string $text): string
    {
        return (string)preg_replace_callback(
            '/(?<![\w-])(--)([A-Za-z][\w-]*)(=|[ \t]+)("[^"\n]*"|\'[^\'\n]*\'|[^\s"\'|&;<>-][^\s|&;<>]*|(?<==)[^\s|&;<>]+)/',
            fn(array $match) => self::isSecretName($match[2]) && preg_match('/^no[-_]/i', $match[2]) !== 1
                ? $match[1] . $match[2] . $match[3] . self::_hidden($match[4])
                : $match[0],
            $text,
        );
    }

    /**
     * Hides the values of HTTP headers whose name looks like a secret, as
     * curl and wget are given them: `-H "Authorization: Bearer abc"`,
     * `--header='X-Api-Key: abc'`. Also hides the user and password curl is
     * given with `-u user:pass` or `--user user:pass`.
     *
     * @param string $text
     * @return string
     */
    private static function _hideHeaders(string $text): string
    {
        $text = (string)preg_replace_callback(
            '/(?<![\w-])(-H|--header)([ \t]*=?[ \t]*)(["\'])([\w-]+)([ \t]*:[ \t]*)([^\n]*?)\3/',
            fn(array $match) => self::isSecretName($match[4]) && $match[6] !== ''
                ? $match[1] . $match[2] . $match[3] . $match[4] . $match[5] . self::HIDDEN . $match[3]
                : $match[0],
            $text,
        );

        return (string)preg_replace_callback(
            '/(?<![\w-])(-u|--user)([ \t]+|=)("[^"\n]*:[^"\n]*"|\'[^\'\n]*:[^\'\n]*\'|[^\s"\':|&;<>-][^\s:|&;<>]*:[^\s|&;<>]*)/',
            fn(array $match) => $match[1] . $match[2] . self::_hidden($match[3]),
            $text,
        );
    }

    /**
     * Hides the password given to mysql or mysqldump with `-p` (`-pSECRET`,
     * `-p"SECRET"`), on lines that run one of PASSWORD_FLAG_COMMANDS, and
     * the one given to sshpass and redis-cli (PASSWORD_OPTION_COMMANDS).
     *
     * @param string $text
     * @return string
     */
    private static function _hidePasswordFlags(string $text): string
    {
        return (string)preg_replace_callback(
            '/^.*$/m',
            function(array $line): string {
                $text = $line[0];

                if (self::_runs($text, self::PASSWORD_FLAG_COMMANDS)) {
                    $text = (string)preg_replace_callback(
                        '/(?<=[\s"\'])-p("[^"]*"|\'[^\']*\'|[^\s"\'|&;<>]+)/',
                        fn(array $match) => '-p' . self::_hidden($match[1]),
                        $text,
                    );
                }

                foreach (self::PASSWORD_OPTION_COMMANDS as $command => $options) {
                    $text = self::_hideCommandOption($text, $command, $options['option'], $options['takesValue']);
                }

                return $text;
            },
            $text,
        );
    }

    /**
     * Hides the value of a command's password option, attached or the next
     * word, whatever it is (`sshpass -p SECRET ssh -p 22 …`). The command's
     * arguments run to the next shell operator outside quotes, and a quoted
     * value is one word; one whose quote isn't closed runs to the end of
     * the line. With `$takesValue`, only the options before the
     * first word that is neither an option nor the value of one of those are
     * looked at; without, every argument.
     *
     * @param string $line
     * @param string $command
     * @param string $option
     * @param string[]|null $takesValue
     * @return string
     */
    private static function _hideCommandOption(string $line, string $command, string $option, ?array $takesValue): string
    {
        return (string)preg_replace_callback(
            '/(?<=^|[\s;|&\/(`="\'])(' . preg_quote($command, '/') . ')(?=[\s"\']|$)((?:"[^"\n]*"|\'[^\'\n]*\'|"[^"\n]*$|\'[^\'\n]*$|[^|&;<>\n"\'])*)/',
            function(array $match) use ($option, $takesValue): string {
                $arguments = $match[2];
                // A quote that isn't closed starts a word that runs to the end
                preg_match_all('/(?:"[^"]*"|\'[^\']*\'|[^\s"\'])+|"[^"]*$|\'[^\']*$/', $arguments, $words, PREG_OFFSET_CAPTURE);
                $words = $words[0];
                $hide = [];

                for ($i = 0; $i < count($words); $i++) {
                    [$word, $offset] = $words[$i];

                    if ($takesValue !== null && !str_starts_with($word, '-')) {
                        break;
                    }

                    if ($word === $option) {
                        if (isset($words[$i + 1])) {
                            $hide[] = $words[$i + 1];
                        }

                        $i++;

                        continue;
                    }

                    if (str_starts_with($word, $option) && !str_starts_with($word, '--')) {
                        $hide[] = [substr($word, strlen($option)), $offset + strlen($option)];

                        continue;
                    }

                    if ($takesValue !== null && in_array($word, $takesValue, true)) {
                        $i++;
                    }
                }

                // From the end, so the offsets of the values before stay right
                foreach (array_reverse($hide) as [$value, $offset]) {
                    $arguments = substr_replace($arguments, self::_hidden($value), $offset, strlen($value));
                }

                return $match[1] . $arguments;
            },
            $line,
        );
    }

    /**
     * Whether a line runs one of the commands: the command's name, by itself
     * or at the end of a path, at the start, after whitespace, a shell
     * operator, a quote or an `=` (`bash -c "mysqldump …"`, `CMD=mysqldump`).
     *
     * @param string $line
     * @param string[] $commands
     * @return bool
     */
    private static function _runs(string $line, array $commands): bool
    {
        $names = implode('|', array_map(fn(string $command) => preg_quote($command, '/'), $commands));

        return preg_match('/(^|[\s;|&\/(`="\'])(' . $names . ')(?=[\s"\']|$)/', $line) === 1;
    }

    /**
     * How long the value that starts at `$start` is: up to its closing quote
     * if it's quoted, or else up to whitespace, a shell operator, an `&` (the
     * next query parameter) or a comma before the next `NAME=` (Supervisor's
     * environment).
     *
     * @param string $text
     * @param int $start
     * @return int
     */
    private static function _valueLength(string $text, int $start): int
    {
        $quote = $text[$start] ?? '';

        if ($quote === '"' || $quote === "'") {
            $end = strpos($text, $quote, $start + 1);
            $newline = strpos($text, "\n", $start + 1);

            if ($end === false || ($newline !== false && $newline < $end)) {
                $end = $newline === false ? strlen($text) - 1 : $newline - 1;
            }

            return $end - $start + 1;
        }

        $length = 0;
        $max = strlen($text) - $start;

        while ($length < $max) {
            $length += strcspn($text, " \t\r\n\"'&;|<>,", $start + $length);

            if (($text[$start + $length] ?? '') !== ',' || preg_match('/^,[A-Za-z_][\w.-]*=/', substr($text, $start + $length, 200)) === 1) {
                break;
            }

            $length++;
        }

        return min($length, $max);
    }

    /**
     * A value replaced with HIDDEN, keeping the quotes around it. An empty
     * value, and one made only of variables (`$DB_PASSWORD`, `${TOKEN}`,
     * Supervisor's `%(ENV_TOKEN)s`), stays as it is: it holds no secret.
     *
     * @param string $value
     * @return string
     */
    private static function _hidden(string $value): string
    {
        $quote = '';
        $unquoted = $value;

        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            $quote = $value[0];
            $unquoted = substr($value, 1, -1);
        }

        if ($unquoted === '' || preg_match('/^(\$\w+|\$\{\w+\}|%\(ENV_\w+\)s)+$/', $unquoted) === 1) {
            return $value;
        }

        return $quote . self::HIDDEN . $quote;
    }
}
