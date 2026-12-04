<?php

namespace vaersaagod\parrot\tests;

use PHPUnit\Framework\TestCase;
use vaersaagod\parrot\collectors\SiteCollector;

/**
 * The parts of the site section that don't need a running Craft. The rest
 * is tried against a real Craft install with parrot/report/preview.
 */
class SiteCollectorTest extends TestCase
{
    public function testComparesProjectConfigTheWayCraftDoes(): void
    {
        $applied = [
            'system' => ['name' => 'Example', 'live' => true],
            'sections' => ['a1b2' => ['handle' => 'news', 'name' => 'News']],
            'dateModified' => 1764720000,
        ];

        // The same, in another order, with imports and empty arrays, which Craft ignores
        $this->assertFalse(SiteCollector::configsDiffer($applied, [
            'dateModified' => 1764720000,
            'sections' => ['a1b2' => ['name' => 'News', 'handle' => 'news']],
            'system' => ['live' => true, 'name' => 'Example'],
            'imports' => ['something' => 'else'],
            'plugins' => [],
        ]));

        $this->assertTrue(SiteCollector::configsDiffer($applied, array_replace_recursive($applied, ['sections' => ['a1b2' => ['name' => 'Articles']]])));
        $this->assertTrue(SiteCollector::configsDiffer($applied, [...$applied, 'fields' => ['c3d4' => ['handle' => 'body']]]));
        $this->assertTrue(SiteCollector::configsDiffer([...$applied, 'fields' => ['c3d4' => ['handle' => 'body']]], $applied));
        // A value that changed type counts, as it does for Craft
        $this->assertTrue(SiteCollector::configsDiffer($applied, array_replace_recursive($applied, ['system' => ['live' => 'true']])));
    }

    /**
     * Forge's layout: a catch-all, and a site config with a redirect server
     * block before the one that serves the site.
     */
    public function testFindsThePhpFpmThatServesTheSite(): void
    {
        $configs = [
            '/etc/nginx/sites-enabled/000-catch-all' => <<<'NGINX'
                server {
                    listen 80 default_server;
                    server_name _;
                    root /var/www/html;
                    return 444;
                }
                NGINX,
            '/etc/nginx/sites-enabled/other.no' => <<<'NGINX'
                server {
                    root /home/forge/other.no/web;
                    location ~ \.php$ {
                        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
                    }
                }
                NGINX,
            '/etc/nginx/sites-enabled/www.example.no' => <<<'NGINX'
                # FORGE CONFIG (DO NOT REMOVE!)
                include forge-conf/www.example.no/before/*;

                server {
                    listen 443 ssl;
                    server_name www.example.no;
                    # root /home/forge/old.example.no/web;
                    root /home/forge/www.example.no/web;

                    location ~ \.php$ {
                        fastcgi_split_path_info ^(.+\.php)(/.+)$;
                        fastcgi_pass unix:/var/run/php/php8.2-fpm.sock;
                        fastcgi_index index.php;
                    }
                }
                NGINX,
        ];

        $this->assertSame(
            ['socket' => '/var/run/php/php8.2-fpm.sock', 'version' => '8.2'],
            SiteCollector::findFpm($configs, '/home/forge/www.example.no'),
        );
        // Not a prefix match on the folder name
        $this->assertNull(SiteCollector::findFpm($configs, '/home/forge/www.example'));
        $this->assertNull(SiteCollector::findFpm([], '/home/forge/www.example.no'));
    }

    public function testFindsAnIsolatedSitesOwnSocket(): void
    {
        $config = "server {\n    root /home/example/example.no/web;\n    fastcgi_pass unix:/var/run/php/php8.3-fpm-example.sock;\n}\n";

        $this->assertSame(
            ['socket' => '/var/run/php/php8.3-fpm-example.sock', 'version' => '8.3'],
            SiteCollector::findFpm(['example.no' => $config], '/home/example/example.no'),
        );
    }

    /**
     * Craft 3.8, 4.4 and later: one entry per licence in "licenseInfo".
     */
    public function testReadsCraftsLicenceFromItsLicenceCache(): void
    {
        $info = [
            'craft' => ['id' => '1840', 'edition' => 'pro', 'status' => 'valid', 'timestamp' => 1764720000],
            'plugin-seomate' => ['id' => '649', 'edition' => 'standard', 'status' => 'valid', 'timestamp' => 1764720000],
        ];

        $this->assertSame(['id' => 1840, 'edition' => 'pro', 'status' => 'valid'], SiteCollector::parseLicense($info));

        // An invalid key: Craft keeps no ID or edition
        $this->assertSame(
            ['id' => null, 'edition' => null, 'status' => 'invalid'],
            SiteCollector::parseLicense(['craft' => ['id' => null, 'edition' => null, 'status' => 'invalid', 'timestamp' => null]]),
        );

        // Craft hasn't heard from its licence server
        $this->assertNull(SiteCollector::parseLicense(false));
        $this->assertNull(SiteCollector::parseLicense(['plugin-seomate' => $info['plugin-seomate']]));
    }

    /**
     * Before Craft 3.8 and 4.4: the status and the edition, as a number, in
     * caches of their own.
     */
    public function testReadsTheLicenceCachesOfOlderCraftVersions(): void
    {
        $this->assertSame(['id' => null, 'edition' => 'pro', 'status' => 'valid'], SiteCollector::parseLicense(false, 'valid', 1));
        $this->assertSame(['id' => null, 'edition' => null, 'status' => 'astray'], SiteCollector::parseLicense(false, 'astray', false));
        $this->assertNull(SiteCollector::parseLicense(false, false, 1));
    }

    public function testReadsTheLatestDeprecationWarningAsUtc(): void
    {
        $timezone = date_default_timezone_get();
        // Craft sets PHP's time zone to the site's
        date_default_timezone_set('Europe/Oslo');

        try {
            $this->assertSame(['count' => 12, 'last_occurred_at' => '2026-12-03T10:15:00Z'], SiteCollector::parseDeprecations('12', '2026-12-03 10:15:00'));
            $this->assertSame(['count' => 0, 'last_occurred_at' => null], SiteCollector::parseDeprecations(0, null));
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testTellsWhetherCraftRequiresTwoStepVerificationOfAdministrators(): void
    {
        $this->assertTrue(SiteCollector::requiresTwoFactorForAdmins('all', 'pro'));
        $this->assertTrue(SiteCollector::requiresTwoFactorForAdmins(['admins', 'a1b2c3d4-0000-4000-8000-000000000000'], 'team'));
        $this->assertFalse(SiteCollector::requiresTwoFactorForAdmins(['a1b2c3d4-0000-4000-8000-000000000000'], 'pro'));
        $this->assertFalse(SiteCollector::requiresTwoFactorForAdmins(null, 'pro'));
        $this->assertFalse(SiteCollector::requiresTwoFactorForAdmins(false, 'pro'));
        // Craft ignores the setting on Solo
        $this->assertFalse(SiteCollector::requiresTwoFactorForAdmins('all', 'solo'));
    }
}
