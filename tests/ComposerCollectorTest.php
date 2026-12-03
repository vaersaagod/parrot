<?php

namespace vaersaagod\parrot\tests;

use PHPUnit\Framework\TestCase;
use vaersaagod\parrot\collectors\ComposerCollector;

/**
 * composer.lock, and how it compares with what is installed in vendor.
 */
class ComposerCollectorTest extends TestCase
{
    /**
     * This repository's own lock file and vendor, installed with dev packages.
     */
    public function testFindsNoDifferencesWhenVendorMatchesTheLockFile(): void
    {
        $collector = new ComposerCollector(dirname(__DIR__) . '/composer.lock', require dirname(__DIR__) . '/vendor/composer/installed.php');
        $composer = $collector->collect();

        $this->assertSame([], $collector->getErrors());
        $this->assertSame(hash_file('sha256', dirname(__DIR__) . '/composer.lock'), $composer['lock_hash']);
        $this->assertContains(['name' => 'phpunit/phpunit', 'version' => $this->installedVersion('phpunit/phpunit'), 'dev' => true], $composer['packages']);
        $this->assertSame(['dev_packages_installed' => true, 'differences' => []], $composer['installed']);
    }

    public function testListsTheProjectsOwnRequirements(): void
    {
        $composer = (new ComposerCollector(dirname(__DIR__) . '/composer.lock', require dirname(__DIR__) . '/vendor/composer/installed.php'))->collect();

        $this->assertSame(['name' => 'craftcms/cms', 'constraint' => '^3.6.0 || ^4.0.0 || ^5.0.0', 'dev' => false], $composer['root'][0]);
        $this->assertContains('phpunit/phpunit', array_column(array_filter($composer['root'], fn(array $package) => $package['dev']), 'name'));
    }

    public function testLeavesPlatformRequirementsOutOfTheRootRequirements(): void
    {
        $requirements = ComposerCollector::parseRootRequirements((string)json_encode([
            'require' => [
                'php' => '^8.2',
                'ext-gd' => '*',
                'composer-plugin-api' => '^2.0',
                'craftcms/cms' => '^5.8',
                'vaersaagod/seomate' => '^3.1',
                'vlucas/phpdotenv' => '^5.4',
            ],
            'require-dev' => [
                'yiisoft/yii2-shell' => '^2.0.3',
            ],
        ]));

        $this->assertSame([
            ['name' => 'craftcms/cms', 'constraint' => '^5.8', 'dev' => false],
            ['name' => 'vaersaagod/seomate', 'constraint' => '^3.1', 'dev' => false],
            ['name' => 'vlucas/phpdotenv', 'constraint' => '^5.4', 'dev' => false],
            ['name' => 'yiisoft/yii2-shell', 'constraint' => '^2.0.3', 'dev' => true],
        ], $requirements);
    }

    public function testListsWhatDiffersBetweenTheLockFileAndVendor(): void
    {
        $locked = [
            ['name' => 'craftcms/cms', 'version' => '5.12.5', 'dev' => false],
            ['name' => 'symfony/filesystem', 'version' => 'v7.4.23', 'dev' => false],
            ['name' => 'vaersaagod/seomate', 'version' => '3.1.0', 'dev' => false],
        ];

        $comparison = ComposerCollector::compareInstalled($locked, $this->installed([
            // The deploy pulled the new lock file, but composer install failed
            'craftcms/cms' => ['pretty_version' => '5.12.4', 'dev_requirement' => false],
            'symfony/filesystem' => ['pretty_version' => 'v7.4.23', 'dev_requirement' => false],
            'nystudio107/craft-seomatic' => ['pretty_version' => '5.1.0', 'dev_requirement' => false],
        ]));

        $this->assertSame([
            ['name' => 'craftcms/cms', 'locked' => '5.12.5', 'installed' => '5.12.4'],
            ['name' => 'nystudio107/craft-seomatic', 'locked' => null, 'installed' => '5.1.0'],
            ['name' => 'vaersaagod/seomate', 'locked' => '3.1.0', 'installed' => null],
        ], $comparison['differences']);
        $this->assertFalse($comparison['dev_packages_installed']);
    }

    public function testExpectsDevPackagesOnlyWhenTheyWereInstalled(): void
    {
        $locked = [
            ['name' => 'craftcms/cms', 'version' => '5.12.5', 'dev' => false],
            ['name' => 'phpunit/phpunit', 'version' => '11.5.58', 'dev' => true],
            ['name' => 'mockery/mockery', 'version' => '1.6.12', 'dev' => true],
        ];

        // composer install --no-dev, as Forge's deploy script runs it
        $noDev = ComposerCollector::compareInstalled($locked, $this->installed([
            'craftcms/cms' => ['pretty_version' => '5.12.5', 'dev_requirement' => false],
        ]));

        $this->assertSame(['dev_packages_installed' => false, 'differences' => []], $noDev);

        // With dev packages, a missing one is a difference
        $withDev = ComposerCollector::compareInstalled($locked, $this->installed([
            'craftcms/cms' => ['pretty_version' => '5.12.5', 'dev_requirement' => false],
            'phpunit/phpunit' => ['pretty_version' => '11.5.58', 'dev_requirement' => true],
        ]));

        $this->assertTrue($withDev['dev_packages_installed']);
        $this->assertSame([['name' => 'mockery/mockery', 'locked' => '1.6.12', 'installed' => null]], $withDev['differences']);
    }

    /**
     * @param array<string, array<string, mixed>> $versions
     * @return array<string, mixed>
     */
    private function installed(array $versions): array
    {
        return [
            'root' => ['name' => 'vaersaagod/site', 'pretty_version' => 'dev-main', 'dev' => false],
            'versions' => [
                'vaersaagod/site' => ['pretty_version' => 'dev-main', 'dev_requirement' => false],
                // Provided by another package, so it has no version of its own
                'psr/log-implementation' => ['dev_requirement' => false, 'provided' => ['3.0.0']],
            ] + $versions,
        ];
    }

    private function installedVersion(string $name): string
    {
        $installed = require dirname(__DIR__) . '/vendor/composer/installed.php';

        return $installed['versions'][$name]['pretty_version'];
    }
}
