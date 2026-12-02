<?php

namespace vaersaagod\tortugaclient\collectors;

use RuntimeException;

/**
 * The composer section: every package in composer.lock, and a hash of the
 * lock file so the hub only needs the full list when it changed.
 *
 * Plain PHP with no Craft dependencies.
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

    // Public Methods
    // =========================================================================

    /**
     * @param string $lockPath Path to the project's composer.lock
     */
    public function __construct(string $lockPath)
    {
        $this->_lockPath = $lockPath;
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

        return [
            'lock_hash' => hash('sha256', $contents),
            'packages' => $packages,
        ];
    }
}
