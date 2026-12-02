<?php

namespace vaersaagod\tortugaclient\compat;

use Craft;
use craft\models\Updates;

/**
 * The calls that differ between Craft versions, in one place. Only the
 * Craft 5 branch exists for now; Craft 4 and 3 get their branches here.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class Compat
{
    // Public Methods
    // =========================================================================

    /**
     * The Craft edition: solo, team, pro or enterprise.
     *
     * @return string|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function editionHandle(): ?string
    {
        return Craft::$app->getEditionHandle();
    }

    /**
     * The Craft environment name (CRAFT_ENVIRONMENT).
     *
     * @return string|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function environment(): ?string
    {
        return Craft::$app->env;
    }

    /**
     * Craft's update info, but only if it is already cached. Read straight from
     * the cache: Updates::getUpdates() asks Craft's API when nothing is cached,
     * and that request can write licence keys to the project. Report only.
     *
     * @return Updates|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function cachedUpdates(): ?Updates
    {
        $cached = Craft::$app->getCache()->get(Craft::$app->getUpdates()->cacheKey);

        if (!is_array($cached)) {
            return null;
        }

        return new Updates($cached);
    }
}
