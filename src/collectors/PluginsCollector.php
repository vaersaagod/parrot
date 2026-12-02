<?php

namespace vaersaagod\tortugaclient\collectors;

use Craft;

/**
 * The plugins section: every Composer-installed plugin with its version,
 * edition and whether it is installed and enabled. Licence keys and other
 * details in Craft's plugin info are deliberately left out.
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
            ];
        }

        return $plugins;
    }
}
