<?php

namespace vaersaagod\parrot\compat;

use Craft;
use craft\db\Connection;
use craft\elements\User;
use craft\helpers\App;
use craft\mcp\Settings as McpSettings;
use craft\models\GqlToken;
use craft\models\Update;
use craft\models\Updates;
use craft\queue\Queue;
use craft\services\Mcp;

/**
 * The calls that differ between Craft versions, in one place. Supports
 * Craft 3.6 and later (the first Craft 3 on PHP 8), 4 and 5.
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
     * Whether project config files exist (Craft 3 calls them YAML).
     *
     * @return bool
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function externalConfigExists(): bool
    {
        $projectConfig = Craft::$app->getProjectConfig();

        if (!method_exists($projectConfig, 'getDoesExternalConfigExist')) {
            return $projectConfig->getDoesYamlExist();
        }

        return $projectConfig->getDoesExternalConfigExist();
    }

    /**
     * The database connection Craft's queue uses: its own in Craft 4 and 5,
     * the app's in Craft 3.
     *
     * @param Queue $queue
     * @return Connection
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function queueDb(Queue $queue): Connection
    {
        if (property_exists($queue, 'db') && $queue->db instanceof Connection) {
            return $queue->db;
        }

        return Craft::$app->getDb();
    }

    /**
     * A general config setting as a boolean. Craft 3's settings are untyped,
     * so a value from the environment can still be the string "false".
     *
     * @param mixed $value
     * @return bool
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function bool(mixed $value): bool
    {
        return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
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

        // Craft 3 calls "deactivate" "suspend"
        $staysInactive = !empty($settings['deactivateByDefault'] ?? $settings['suspendByDefault'] ?? false);

        if (!is_array($settings) || $edition === 'solo' || empty($settings['allowPublicRegistration']) || $staysInactive) {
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

    /**
     * The user IDs of active administrators who haven't set up two-step
     * verification (an authenticator app, or a method a plugin adds), or null
     * before Craft 5, which has none of its own. Auth::hasActiveMethod() only
     * reads; the secrets it looks up are never sent.
     *
     * @return int[]|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function adminsWithoutTwoFactor(): ?array
    {
        // Two-step verification came in Craft 5
        if (!method_exists(Craft::$app, 'getAuth')) {
            return null;
        }

        $auth = Craft::$app->getAuth();
        $ids = [];

        // Active includes locked accounts, which unlock by themselves, and leaves out pending and suspended ones
        foreach (User::find()->admin()->status(User::STATUS_ACTIVE)->all() as $admin) {
            if (!$auth->hasActiveMethod($admin)) {
                $ids[] = (int)$admin->id;
            }
        }

        sort($ids);

        return $ids;
    }

    /**
     * Whether the GraphQL API answers, whether its public schema lets anyone
     * query something without a token, and how many tokens are valid. The
     * public token is read from project config, since Gql::getPublicToken()
     * creates the public schema when it's missing and admin changes are
     * allowed.
     *
     * @return array{enabled: bool, public_schema: bool, tokens: int}
     *
     * @author Værsågod
     * @since 1.0.1
     */
    public static function graphql(): array
    {
        $enabled = self::bool(Craft::$app->getConfig()->getGeneral()->enableGql);

        // Craft 3 only has the GraphQL API on Pro; Craft 4 has it on every edition
        if (version_compare(Craft::$app->getVersion(), '4.0.0', '<') && self::editionHandle() !== 'pro') {
            $enabled = false;
        }

        $projectConfig = Craft::$app->getProjectConfig();
        $publicToken = $projectConfig->get('graphql.publicToken');
        $expiresAt = is_array($publicToken) ? (int)($publicToken['expiryDate'] ?? 0) : 0;
        $publicScope = false;

        // A public schema that gives no access exposes nothing
        foreach ((array)($projectConfig->get('graphql.schemas') ?? []) as $schema) {
            if (is_array($schema) && !empty($schema['isPublic']) && !empty($schema['scope'])) {
                $publicScope = true;
            }
        }

        // getTokens() leaves out the public token; getIsValid() checks the token is enabled, unexpired and has a schema
        $tokens = array_filter(Craft::$app->getGql()->getTokens(), fn(GqlToken $token): bool => $token->getIsValid());

        return [
            'enabled' => $enabled,
            'public_schema' => is_array($publicToken) && !empty($publicToken['enabled']) && ($expiresAt === 0 || $expiresAt > time()) && $publicScope,
            'tokens' => count($tokens),
        ];
    }

    /**
     * Whether Craft's own MCP servers are on: the authenticated one, which
     * MCP clients sign in to, and the public one, which anyone can use. Null
     * before Craft 5.12, which has neither.
     *
     * @return array{authenticated: bool, public: bool}|null
     *
     * @author Værsågod
     * @since 1.0.1
     */
    public static function mcp(): ?array
    {
        // Craft 5.12 brought MCP
        if (!class_exists(McpSettings::class)) {
            return null;
        }

        /** @var Mcp $mcp */
        $mcp = Craft::$app->get('mcp');
        $settings = $mcp->getSettings();

        return [
            'authenticated' => $settings->enabled,
            'public' => $settings->publicEnabled,
        ];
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
