<?php

namespace vaersaagod\parrot\models;

use craft\base\Model;
use craft\helpers\App;
use vaersaagod\parrot\collectors\ServerCollector;

/**
 * Parrot settings
 *
 * The hub URL and the site's key come from the environment (TORTUGA_URL and
 * TORTUGA_KEY) unless `config/parrot.php` sets them. There are no
 * control panel settings, so nothing is stored in project config.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class Settings extends Model
{
    // Public Properties
    // =========================================================================

    /**
     * @var string|null The Tortuga hub's base URL, e.g. https://tortuga.example.com (TORTUGA_URL)
     */
    public ?string $hubUrl = null;

    /**
     * @var string|null The site's key from the hub, tsk_{siteId}_{secret} (TORTUGA_KEY)
     */
    public ?string $key = null;

    /**
     * @var string[] Glob patterns that find Craft installs on the server, so the hub can list the ones that are not onboarded
     */
    public array $craftInstallPatterns = ServerCollector::DEFAULT_CRAFT_INSTALL_PATTERNS;

    /**
     * @var int How many seconds `apt list --upgradable` may take before it is given up on
     */
    public int $aptTimeout = 20;

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        $this->hubUrl = $this->_resolve($this->hubUrl, 'TORTUGA_URL');
        $this->key = $this->_resolve($this->key, 'TORTUGA_KEY');
    }

    // Private Methods
    // =========================================================================

    /**
     * A value from the config file (which may reference an environment
     * variable, e.g. '$MY_KEY'), or else the default environment variable.
     *
     * @param string|null $value
     * @param string $envName
     * @return string|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    private function _resolve(?string $value, string $envName): ?string
    {
        $resolved = $value !== null ? App::parseEnv($value) : App::env($envName);

        if (!is_string($resolved) || $resolved === '' || str_starts_with($resolved, '$')) {
            return null;
        }

        return $resolved;
    }
}
