<?php

namespace vaersaagod\tortugaclient;

use craft\base\Model;
use craft\base\Plugin;

use vaersaagod\tortugaclient\models\Settings;
use vaersaagod\tortugaclient\services\Reports;

use yii\base\InvalidConfigException;

/**
 * Tortuga Client plugin
 *
 * Collects a site's versions, packages and server state and reports them to
 * Tortuga, Værsågod's fleet monitoring hub. It is report only: it never
 * changes the site, and it only runs from the console (cron and deploys).
 *
 * schemaVersion, hasCpSettings and hasCpSection are set in composer.json
 * `extra` instead of being redeclared here. Those properties are typed in
 * Craft 4 and 5 and untyped in Craft 3, so redeclaring them is fatal on one
 * side, and the plugin is meant to support all three.
 *
 * @method static TortugaClient getInstance()
 * @method Settings getSettings()
 *
 * @property-read Reports $reports
 *
 * @author Værsågod
 * @since 1.0.0
 */
class TortugaClient extends Plugin
{
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        $this->setComponents([
            'reports' => Reports::class,
        ]);
    }

    /**
     * @return Reports
     * @throws InvalidConfigException
     */
    public function getReports(): Reports
    {
        /** @var Reports */
        return $this->get('reports');
    }

    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }
}
