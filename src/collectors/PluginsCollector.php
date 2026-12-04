<?php

namespace vaersaagod\parrot\collectors;

use Craft;

/**
 * The plugins section: every Composer-installed plugin with its version,
 * edition, whether it is installed and enabled, and its licence as Craft
 * last heard it (its ID in Craft Console, edition and status). Licence keys
 * and other details in Craft's plugin info are deliberately left out.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class PluginsCollector extends Collector
{
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function collect(): array
    {
        $plugins = [];

        foreach (Craft::$app->getPlugins()->getAllPluginInfo() as $handle => $info) {
            if (empty($info['packageName'])) {
                continue;
            }

            $plugins[] = [
                'handle' => (string)$handle,
                'package' => (string)$info['packageName'],
                'version' => (string)($info['version'] ?? ''),
                'edition' => isset($info['edition']) ? (string)$info['edition'] : null,
                'installed' => (bool)($info['isInstalled'] ?? false),
                'enabled' => (bool)($info['isEnabled'] ?? false),
                // From Craft's licence cache: valid, trial, invalid, mismatched, astray or unknown
                'license_status' => isset($info['licenseKeyStatus']) ? (string)$info['licenseKeyStatus'] : null,
                'license_id' => is_numeric($info['licenseId'] ?? null) && (int)$info['licenseId'] > 0 ? (int)$info['licenseId'] : null,
                'licensed_edition' => isset($info['licensedEdition']) && $info['licensedEdition'] !== '' ? (string)$info['licensedEdition'] : null,
            ];
        }

        return $plugins;
    }
}
