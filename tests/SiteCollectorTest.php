<?php

namespace vaersaagod\tortugaclient\tests;

use PHPUnit\Framework\TestCase;
use vaersaagod\tortugaclient\collectors\SiteCollector;

/**
 * The parts of the site section that don't need a running Craft. The rest
 * is tried against a real Craft install with tortuga-client/report/preview.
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
}
