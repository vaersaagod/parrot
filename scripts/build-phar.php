<?php

/**
 * Builds the server reporter, parrot-server.phar, with its SHA-256 checksum
 * next to it in sha256sum's format:
 *
 *     php -d phar.readonly=0 scripts/build-phar.php [version] [output folder]
 *
 * or `composer build-phar`. The version defaults to `git describe --tags`,
 * the folder to build/. Only the classes that need no Craft go in.
 */

$root = dirname(__DIR__);
$version = $argv[1] ?? trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' describe --tags 2>/dev/null'));
$version = $version !== '' ? $version : 'dev';
$folder = rtrim($argv[2] ?? $root . '/build', '/');

if (preg_match('/^[0-9A-Za-z.+-]+$/', $version) !== 1) {
    fwrite(STDERR, "Not a version: {$version}" . PHP_EOL);
    exit(1);
}

if (ini_get('phar.readonly')) {
    fwrite(STDERR, 'Run with php -d phar.readonly=0, or with composer build-phar.' . PHP_EOL);
    exit(1);
}

$files = array_merge(
    [
        'bin/parrot-server.php',
        'src/collectors/Collector.php',
        'src/collectors/CrontabCollector.php',
        'src/collectors/NginxCollector.php',
        'src/collectors/PhpFpmCollector.php',
        'src/collectors/ServerCollector.php',
        'src/collectors/SupervisorCollector.php',
        'src/transport/CheckIn.php',
        'src/transport/HubException.php',
        'src/transport/Sender.php',
        'src/transport/Signer.php',
        'src/transport/StreamTransport.php',
        'src/transport/Transport.php',
        'src/transport/TransportResponse.php',
    ],
    array_map(fn(string $path) => substr($path, strlen($root) + 1), glob($root . '/src/server/*.php') ?: []),
);

if (!is_dir($folder) && !mkdir($folder, 0755, true)) {
    fwrite(STDERR, "Could not create {$folder}" . PHP_EOL);
    exit(1);
}

$target = $folder . '/parrot-server.phar';
$building = $target . '.building.phar';
@unlink($building);

$phar = new Phar($building, 0, 'parrot-server.phar');
$phar->startBuffering();

foreach ($files as $file) {
    $phar->addFile($root . '/' . $file, $file);
}

$phar->setStub(implode("\n", [
    '#!/usr/bin/env php',
    '<?php',
    'define(\'PARROT_SERVER_VERSION\', ' . var_export($version, true) . ');',
    'Phar::mapPhar(\'parrot-server.phar\');',
    'require \'phar://parrot-server.phar/bin/parrot-server.php\';',
    '__HALT_COMPILER();',
]));
$phar->setSignatureAlgorithm(Phar::SHA256);
$phar->stopBuffering();
unset($phar);

rename($building, $target);
chmod($target, 0755);
file_put_contents($target . '.sha256', hash_file('sha256', $target) . '  parrot-server.phar' . "\n");

echo "Built {$target} ({$version}, " . count($files) . ' files)' . PHP_EOL;
