<?php

namespace vaersaagod\parrot\collectors;

use Composer\InstalledVersions;
use JsonException;
use RuntimeException;

/**
 * The composer section: every package in composer.lock, and a hash of the
 * lock file so the hub only needs the full list when it changed.
 *
 * `root` lists what the project's own composer.json requires (Craft, the
 * plugins and project packages): the packages the team updates directly.
 * Everything else in the lock file comes with one of those.
 *
 * It also compares the lock file with what is installed in vendor, which is
 * the code that actually runs: after a deploy whose `composer install`
 * failed, the lock file can list fixed versions while vendor still has the
 * old ones. That comparison, and whether dev packages are installed, go in
 * `installed`.
 *
 * Plain PHP with no Craft dependencies. `$installed` lets the tests pass
 * Composer's installed data instead of the real one.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class ComposerCollector extends Collector
{
    // Private Properties
    // =========================================================================

    /**
     * @var string
     */
    private string $_lockPath;

    /**
     * @var array<string, mixed>|null Composer's installed data (tests only)
     */
    private ?array $_installed;

    // Public Methods
    // =========================================================================

    /**
     * @param string $lockPath Path to the project's composer.lock
     * @param array<string, mixed>|null $installed Shaped like the root entry of InstalledVersions::getAllRawData()
     */
    public function __construct(string $lockPath, ?array $installed = null)
    {
        $this->_lockPath = $lockPath;
        $this->_installed = $installed;
    }

    /**
     * @inheritdoc
     * @throws RuntimeException if composer.lock cannot be read
     */
    public function collect(): array
    {
        $contents = @file_get_contents($this->_lockPath);

        if ($contents === false) {
            throw new RuntimeException("Could not read {$this->_lockPath}.");
        }

        /** @var array{packages?: array<int, array{name: string, version: string}>, packages-dev?: array<int, array{name: string, version: string}>} $lock */
        $lock = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        $packages = [];

        foreach (['packages' => false, 'packages-dev' => true] as $key => $isDev) {
            foreach ($lock[$key] ?? [] as $package) {
                $packages[] = [
                    'name' => $package['name'],
                    'version' => $package['version'],
                    'dev' => $isDev,
                ];
            }
        }

        $data = [
            'lock_hash' => hash('sha256', $contents),
            'packages' => $packages,
        ];

        $this->addIfCollected($data, 'root', 'composer.root', fn() => self::parseRootRequirements($this->_readComposerJson()));
        $this->addIfCollected($data, 'installed', 'composer.installed', fn() => self::compareInstalled($packages, $this->_installed ?? self::_readInstalled()));

        return $data;
    }

    /**
     * The packages a composer.json requires, with their constraints, from
     * `require` and then `require-dev`. Platform requirements (php, ext-*,
     * lib-*, composer-plugin-api) are left out: they aren't packages.
     *
     * @param string $contents
     * @return array<int, array{name: string, constraint: string, dev: bool}>
     * @throws JsonException if it isn't valid JSON
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseRootRequirements(string $contents): array
    {
        $composer = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        $requirements = [];

        foreach (['require' => false, 'require-dev' => true] as $key => $isDev) {
            foreach ((array)($composer[$key] ?? []) as $name => $constraint) {
                if (is_string($name) && str_contains($name, '/') && is_string($constraint)) {
                    $requirements[] = ['name' => $name, 'constraint' => $constraint, 'dev' => $isDev];
                }
            }
        }

        return $requirements;
    }

    /**
     * Compares composer.lock with what is installed: the packages whose
     * versions differ, are missing or are extra (as name, locked and
     * installed version, null for missing), and whether any dev package is
     * installed. Dev packages from the lock file only count as missing when
     * dev packages were installed at all.
     *
     * @param array<int, array{name: string, version: string, dev: bool}> $locked
     * @param array<string, mixed> $installed The root entry of InstalledVersions::getAllRawData()
     * @return array{dev_packages_installed: bool, differences: array<int, array{name: string, locked: string|null, installed: string|null}>}
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function compareInstalled(array $locked, array $installed): array
    {
        $rootName = $installed['root']['name'] ?? null;
        $versions = [];
        $devInstalled = false;

        foreach ((array)($installed['versions'] ?? []) as $name => $package) {
            // Replaced and provided packages have no version of their own
            if ($name === $rootName || !is_array($package) || !isset($package['pretty_version'])) {
                continue;
            }

            $versions[(string)$name] = (string)$package['pretty_version'];
            $devInstalled = $devInstalled || !empty($package['dev_requirement']);
        }

        $expected = [];

        foreach ($locked as $package) {
            if (!$package['dev'] || $devInstalled) {
                $expected[$package['name']] = $package['version'];
            }
        }

        $differences = [];

        foreach ($expected + $versions as $name => $unused) {
            $lockedVersion = $expected[$name] ?? null;
            $installedVersion = $versions[$name] ?? null;

            if ($lockedVersion !== $installedVersion) {
                $differences[] = ['name' => (string)$name, 'locked' => $lockedVersion, 'installed' => $installedVersion];
            }
        }

        usort($differences, fn(array $a, array $b) => strcmp($a['name'], $b['name']));

        return [
            'dev_packages_installed' => $devInstalled,
            'differences' => $differences,
        ];
    }

    // Private Methods
    // =========================================================================

    /**
     * The project's composer.json, next to composer.lock.
     *
     * @return string
     * @throws RuntimeException if it can't be read
     */
    private function _readComposerJson(): string
    {
        $path = dirname($this->_lockPath) . '/composer.json';
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Could not read {$path}.");
        }

        return $contents;
    }

    /**
     * The installed data of the project itself (the dataset with the root
     * package), as Composer's autoloader knows it.
     *
     * @return array<string, mixed>
     * @throws RuntimeException if Composer's installed data isn't available
     */
    private static function _readInstalled(): array
    {
        if (!class_exists(InstalledVersions::class)) {
            throw new RuntimeException('Composer\'s installed data is not available.');
        }

        foreach (InstalledVersions::getAllRawData() as $dataset) {
            if (is_array($dataset) && isset($dataset['root'])) {
                return $dataset;
            }
        }

        throw new RuntimeException('Composer\'s installed data has no root package.');
    }
}
