<?php

namespace vaersaagod\parrot\compat;

use Craft;
use craft\db\Connection;
use craft\helpers\App;
use craft\models\Update;
use craft\models\Updates;

/**
 * The calls that differ between Craft versions, in one place. Supports
 * Craft 4 and 5; Craft 3 gets its branches here too.
 *
 * Branches check for the method rather than the version, so they also cover
 * methods added partway through a major (Craft 4.4 and 4.15).
 *
 * @author Værsågod
 * @since 1.0.0
 */
class Compat
{
    // Public Methods
    // =========================================================================

    /**
     * The Craft edition: solo, team (Craft 5), pro or enterprise.
     *
     * @return string|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function editionHandle(): ?string
    {
        // getEditionHandle() came in Craft 4.4, and does exactly this
        if (!method_exists(Craft::$app, 'getEditionHandle')) {
            return App::editionHandle(Craft::$app->getEdition());
        }

        return Craft::$app->getEditionHandle();
    }

    /**
     * Whether the database is MariaDB, which reports itself as MySQL.
     *
     * @param Connection $db
     * @return bool
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function isMariaDb(Connection $db): bool
    {
        // getIsMaria() came in Craft 4.15; before that, Craft checked the version string the same way
        if (!method_exists($db, 'getIsMaria')) {
            return $db->getIsMysql() && stripos((string)$db->getSchema()->getServerVersion(), 'mariadb') !== false;
        }

        return $db->getIsMaria();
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

    /**
     * Handles of what has a critical update waiting ("craft" for Craft
     * itself). The cache is up to a day old, so a release only counts while
     * it is newer than what is installed: an update installed since is no
     * longer waiting.
     *
     * @param Updates $updates
     * @return string[]
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function criticalUpdateHandles(Updates $updates): array
    {
        $handles = self::_hasCriticalRelease($updates->cms, Craft::$app->getVersion()) ? ['craft'] : [];

        foreach ($updates->plugins as $handle => $update) {
            $plugin = Craft::$app->getPlugins()->getPlugin((string)$handle);

            if ($plugin !== null && self::_hasCriticalRelease($update, $plugin->getVersion())) {
                $handles[] = (string)$handle;
            }
        }

        return $handles;
    }

    /**
     * Whether public registration lets anyone into the control panel: it is
     * on, new accounts aren't left inactive for an administrator, and the
     * group they join can open the control panel. The Solo edition has no
     * registration; on Team, every user is in the team group.
     *
     * @return bool
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function registrationOpensControlPanel(): bool
    {
        $settings = Craft::$app->getProjectConfig()->get('users');
        $edition = self::editionHandle();

        if (!is_array($settings) || $edition === 'solo' || empty($settings['allowPublicRegistration']) || !empty($settings['deactivateByDefault'])) {
            return false;
        }

        // UserGroups::TEAM_GROUP_UUID, which is private. getTeamGroup() would create the group when it's missing.
        $uid = $edition === 'team' ? 'c55ca0a9-4bd6-409b-afd8-c1884dafecd0' : ($settings['defaultGroup'] ?? null);
        $group = is_string($uid) && $uid !== '' ? Craft::$app->getUserGroups()->getGroupByUid($uid) : null;

        return $group !== null && in_array('accesscp', Craft::$app->getUserPermissions()->getPermissionsByGroupId((int)$group->id), true);
    }

    /**
     * Where emails go to a test address instead of their recipients
     * (the testToEmailAddress setting).
     *
     * @return bool
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function divertsEmail(): bool
    {
        return Craft::$app->getConfig()->getGeneral()->getTestToEmailAddress() !== [];
    }

    // Private Methods
    // =========================================================================

    /**
     * @param Update $update
     * @param string $installed
     * @return bool
     */
    private static function _hasCriticalRelease(Update $update, string $installed): bool
    {
        foreach ($update->releases as $release) {
            // isCritical() came in Craft 4.15; it reads the same flag and lets plugins overrule it
            $isCritical = method_exists($release, 'isCritical') ? $release->isCritical($update) : $release->critical;

            if ($isCritical && version_compare($release->version, $installed, '>')) {
                return true;
            }
        }

        return false;
    }
}
