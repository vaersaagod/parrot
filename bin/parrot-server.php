<?php

/**
 * The server reporter. Runs from the phar (whose stub defines
 * PARROT_SERVER_VERSION) or from a checkout through bin/parrot-server.
 * Loads Parrot's classes from src/ without Composer.
 */

if (PHP_VERSION_ID < 80000) {
    fwrite(STDERR, 'The Parrot server reporter needs PHP 8.0 or later.' . PHP_EOL);
    exit(78);
}

// Warnings become exceptions, as they do in Craft, so a collector records a
// failing part as an error in the report instead of printing a warning.
// Deprecations are ignored, and @-silenced calls stay silent.
set_error_handler(static function(int $severity, string $message, string $file, int $line): bool {
    if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
        return true;
    }

    if ((error_reporting() & $severity) === 0) {
        return false;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

spl_autoload_register(static function(string $class): void {
    $prefix = 'vaersaagod\\parrot\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($file)) {
        require $file;
    }
});

$version = defined('PARROT_SERVER_VERSION') ? (string)constant('PARROT_SERVER_VERSION') : 'dev';
$cli = new vaersaagod\parrot\server\Cli(new vaersaagod\parrot\server\ServerReporter($version), $version);

exit($cli->run($_SERVER['argv'] ?? []));
