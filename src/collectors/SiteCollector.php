<?php

namespace vaersaagod\parrot\collectors;

use Craft;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\queue\Queue;
use vaersaagod\parrot\compat\Compat;

/**
 * The site section: Craft, PHP and database versions, devMode, site URLs,
 * Craft's cached update info, a few settings worth checking, pending
 * migrations and project config changes, the queue, the administrators'
 * user IDs, which PHP-FPM serves the site (from its nginx config), Craft's
 * own licence as Craft last heard it and, for deploy reports, the deploy.
 *
 * Everything only reads. Several of Craft's own methods for these write
 * (ProjectConfig::areChangesPending() regenerates YAML and updates caches,
 * Queue::getTotalFailed() moves expired jobs), so this asks the database and
 * the config directly instead.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class SiteCollector extends Collector
{
    // Const Properties
    // =========================================================================

    /**
     * The editions in Craft's licence cache before Craft 3.8 and 4.4, which
     * kept them as numbers.
     */
    public const LEGACY_LICENSED_EDITIONS = [0 => 'solo', 1 => 'pro'];

    // Private Properties
    // =========================================================================

    /**
     * @var bool
     */
    private bool $_withDeploy;

    // Public Methods
    // =========================================================================

    /**
     * @param bool $withDeploy Whether this is a deploy report
     */
    public function __construct(bool $withDeploy = false)
    {
        $this->_withDeploy = $withDeploy;
    }

    /**
     * @inheritdoc
     */
    public function collect(): array
    {
        $db = Craft::$app->getDb();

        $data = [
            'craft_version' => Craft::$app->getVersion(),
            'craft_edition' => Compat::editionHandle(),
            'environment' => Compat::environment(),
            'dev_mode' => Compat::bool(Craft::$app->getConfig()->getGeneral()->devMode),
            'path' => (string)Craft::getAlias('@root'),
            'urls' => [],
            'php' => [
                'version' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'extensions' => $this->_extensions(),
            ],
            'database' => [
                'driver' => Compat::isMariaDb($db) ? 'mariadb' : ($db->getIsPgsql() ? 'pgsql' : 'mysql'),
                'version' => (string)$db->getServerVersion(),
            ],
            'updates' => null,
            'deploy' => null,
        ];

        $this->addIfCollected($data, 'urls', 'site.urls', fn() => $this->_urls());
        $this->addIfCollected($data, 'updates', 'site.updates', fn() => $this->_updates());
        $this->addIfCollected($data, 'config', 'site.config', fn() => $this->_config());
        $this->addIfCollected($data, 'pending_migrations', 'site.migrations', fn() => Craft::$app->getUpdates()->getPendingMigrationHandles(true));
        $this->addIfCollected($data, 'project_config_pending', 'site.project-config', fn() => $this->_projectConfigPending());
        $this->addIfCollected($data, 'queue', 'site.queue', fn() => $this->_queue());
        $this->addIfCollected($data, 'admin_ids', 'site.admins', fn() => $this->_adminIds());
        $this->addIfCollected($data, 'fpm', 'site.fpm', fn() => $this->_fpm());
        $this->addIfCollected($data, 'license', 'site.license', fn() => $this->_license());

        if ($this->_withDeploy) {
            $this->addIfCollected($data, 'deploy', 'site.deploy', fn() => $this->_deploy());
        }

        return $data;
    }

    /**
     * Whether two project config arrays differ, compared the way Craft does
     * (ProjectConfig::_getPendingChanges()): flattened, without "imports".
     *
     * @param array<string, mixed> $applied
     * @param array<string, mixed> $files
     * @return bool
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function configsDiffer(array $applied, array $files): bool
    {
        unset($applied['imports'], $files['imports']);

        $flatApplied = [];
        $flatFiles = [];
        ProjectConfigHelper::flattenConfigArray($applied, '', $flatApplied);
        ProjectConfigHelper::flattenConfigArray($files, '', $flatFiles);
        ksort($flatApplied);
        ksort($flatFiles);

        return $flatApplied !== $flatFiles;
    }

    /**
     * The PHP-FPM socket that nginx passes this site's requests to, found in
     * the nginx config whose `root` is inside the project, and the PHP
     * version in its name: Forge's sockets are named
     * /var/run/php/php8.3-fpm.sock. Null when no config matches.
     *
     * @param array<string, string> $configs nginx config contents by file
     * @param string $projectPath The project's root (@root)
     * @return array{socket: string, version: string|null}|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function findFpm(array $configs, string $projectPath): ?array
    {
        $project = rtrim(realpath($projectPath) ?: $projectPath, '/');

        foreach ($configs as $config) {
            $config = (string)preg_replace('/#.*$/m', '', $config);
            preg_match_all('/^\s*root\s+["\']?([^"\';\s]+)["\']?\s*;/m', $config, $roots);

            $servesProject = false;

            foreach ($roots[1] as $root) {
                // Resolves a symlinked release folder ("current") to the release
                $root = rtrim(realpath($root) ?: $root, '/');
                $servesProject = $servesProject || $root === $project || str_starts_with($root, $project . '/');
            }

            if ($servesProject && preg_match('/^\s*fastcgi_pass\s+unix:([^;\s]+)\s*;/m', $config, $socket) === 1) {
                return [
                    'socket' => $socket[1],
                    'version' => preg_match('/php(\d+\.\d+)-fpm/', basename($socket[1]), $version) === 1 ? $version[1] : null,
                ];
            }
        }

        return null;
    }

    /**
     * Craft's own licence from Craft's licence cache: its ID in Craft Console,
     * the edition it's for and its status (valid, invalid, mismatched,
     * astray, trial or unknown). Null when Craft hasn't heard from its
     * licence server.
     *
     * Craft 3.8, 4.4 and later keep one entry per licence in "licenseInfo",
     * "craft" for Craft itself. Earlier versions kept the status and the
     * edition (as a number) in caches of their own, and no ID.
     *
     * @param mixed $licenseInfo The "licenseInfo" cache
     * @param mixed $legacyStatus The "licenseKeyStatus" cache
     * @param mixed $legacyEdition The "licensedEdition" cache
     * @return array{id: int|null, edition: string|null, status: string|null}|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseLicense(mixed $licenseInfo, mixed $legacyStatus = false, mixed $legacyEdition = false): ?array
    {
        if (is_array($licenseInfo) && is_array($licenseInfo['craft'] ?? null)) {
            $craft = $licenseInfo['craft'];
            $id = $craft['id'] ?? null;
            $edition = $craft['edition'] ?? null;
            $status = $craft['status'] ?? null;

            return [
                'id' => is_numeric($id) && (int)$id > 0 ? (int)$id : null,
                'edition' => is_string($edition) && $edition !== '' ? $edition : null,
                'status' => is_string($status) && $status !== '' ? $status : null,
            ];
        }

        if (!is_string($legacyStatus) || $legacyStatus === '') {
            return null;
        }

        return [
            'id' => null,
            'edition' => is_numeric($legacyEdition) ? (self::LEGACY_LICENSED_EDITIONS[(int)$legacyEdition] ?? null) : null,
            'status' => $legacyStatus,
        ];
    }

    // Private Methods
    // =========================================================================

    /**
     * The base URLs of the Craft sites. The hub only accepts absolute http(s)
     * URLs, so relative ones (and sites without a URL) are left out.
     *
     * @return string[]
     */
    private function _urls(): array
    {
        $urls = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $url = $site->getBaseUrl();

            if ($url !== null && preg_match('#^https?://#i', $url) === 1) {
                $urls[] = $url;
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * What Craft knows of critical updates and abandoned plugins, from
     * Craft's cached update check only. Null when Craft has not checked
     * recently; the plugin never triggers a check itself.
     *
     * @return array{critical: bool, critical_updates: string[], abandoned: string[]}|null
     */
    private function _updates(): ?array
    {
        $updates = Compat::cachedUpdates();

        if ($updates === null) {
            return null;
        }

        $abandoned = [];

        foreach ($updates->plugins as $handle => $update) {
            if ($update->abandoned) {
                $abandoned[] = (string)$handle;
            }
        }

        $critical = Compat::criticalUpdateHandles($updates);

        return [
            'critical' => $critical !== [],
            'critical_updates' => $critical,
            'abandoned' => $abandoned,
        ];
    }

    /**
     * Settings that are worth knowing per environment. Only whether they are
     * set, never their values (the security key, the test email address).
     *
     * @return array{security_key_set: bool, allow_admin_changes: bool, test_to_email: bool, is_live: bool, registration_opens_cp: bool, disallow_robots: bool}
     */
    private function _config(): array
    {
        $general = Craft::$app->getConfig()->getGeneral();

        return [
            'security_key_set' => (string)$general->securityKey !== '',
            'allow_admin_changes' => Compat::bool($general->allowAdminChanges),
            'test_to_email' => Compat::divertsEmail(),
            'is_live' => Craft::$app->getIsLive(),
            'registration_opens_cp' => Compat::registrationOpensControlPanel(),
            // On front-end pages, Craft sends "X-Robots-Tag: none" exactly when this is on
            'disallow_robots' => Compat::bool($general->disallowRobots),
        ];
    }

    /**
     * Whether the project config files hold changes that haven't been
     * applied, or null when there are no files to compare with.
     *
     * Not ProjectConfig::areChangesPending(), which writes the YAML files when
     * they are missing and updates caches. This compares what is applied with
     * what the files say, the way Craft does it.
     *
     * @return bool|null
     */
    private function _projectConfigPending(): ?bool
    {
        $projectConfig = Craft::$app->getProjectConfig();

        if (!Compat::externalConfigExists()) {
            return null;
        }

        return self::configsDiffer((array)$projectConfig->get(), (array)$projectConfig->get(null, true));
    }

    /**
     * Failed jobs, jobs waiting to run and when the oldest of those was
     * pushed, or null for a queue that isn't Craft's own database queue.
     *
     * Counted here: Queue::getTotalFailed() and getTotalWaiting() first update
     * rows (they move expired jobs back to waiting).
     *
     * @return array{failed: int, waiting: int, oldest_waiting_at: string|null}|null
     */
    private function _queue(): ?array
    {
        $queue = Craft::$app->getQueue();

        if (!$queue instanceof Queue) {
            return null;
        }

        $jobs = (new Query())
            ->from($queue->tableName)
            ->where(['channel' => $queue->channel ?? 'queue']);

        $waiting = (clone $jobs)
            ->andWhere(['fail' => false, 'timeUpdated' => null])
            ->andWhere('[[timePushed]] + [[delay]] <= :time', ['time' => time()]);

        $db = Compat::queueDb($queue);
        $oldest = (clone $waiting)->min('timePushed', $db);

        return [
            'failed' => (int)(clone $jobs)->andWhere(['fail' => true])->count('*', $db),
            'waiting' => (int)$waiting->count('*', $db),
            'oldest_waiting_at' => $oldest === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int)$oldest),
        ];
    }

    /**
     * Which PHP-FPM serves the site (see findFpm()), from the sites nginx
     * has enabled. Forge's configs there are readable by the site's user.
     *
     * @return array{socket: string, version: string|null}|null
     */
    private function _fpm(): ?array
    {
        $configs = [];

        foreach (glob('/etc/nginx/sites-enabled/*') ?: [] as $file) {
            $contents = @file_get_contents($file);

            if ($contents !== false) {
                $configs[$file] = $contents;
            }
        }

        return self::findFpm($configs, (string)Craft::getAlias('@root'));
    }

    /**
     * Craft's own licence (see parseLicense()). Read from Craft's cache only,
     * the way Craft's own licence warnings are, so Craft never contacts its
     * licence server for this. The licence key is never sent.
     *
     * @return array{id: int|null, edition: string|null, status: string|null}|null
     */
    private function _license(): ?array
    {
        $cache = Craft::$app->getCache();

        return self::parseLicense($cache->get('licenseInfo'), $cache->get('licenseKeyStatus'), $cache->get('licensedEdition'));
    }

    /**
     * The user IDs of every administrator, whatever their status, so the hub
     * can tell when a new one appears. Nothing else about them is sent.
     *
     * @return int[]
     */
    private function _adminIds(): array
    {
        $ids = array_map('intval', User::find()->admin()->status(null)->ids());
        sort($ids);

        return $ids;
    }

    /**
     * What Forge's deploy script knows about the deploy, with the git HEAD
     * as a fallback for the commit.
     *
     * @return array{commit: string|null, branch: string|null, author: string|null, forge_site_id: int|null, forge_server_id: int|null}
     */
    private function _deploy(): array
    {
        return [
            'commit' => $this->_env('FORGE_DEPLOY_COMMIT') ?? $this->_gitHead(),
            'branch' => $this->_env('FORGE_SITE_BRANCH'),
            'author' => $this->_env('FORGE_DEPLOY_AUTHOR'),
            'forge_site_id' => $this->_envInt('FORGE_SITE_ID'),
            'forge_server_id' => $this->_envInt('FORGE_SERVER_ID'),
        ];
    }

    /**
     * @return string[]
     */
    private function _extensions(): array
    {
        $extensions = array_map('strtolower', get_loaded_extensions());
        sort($extensions);

        return $extensions;
    }

    /**
     * @return string|null
     */
    private function _gitHead(): ?string
    {
        $gitDir = Craft::getAlias('@root') . '/.git';
        $head = trim((string)@file_get_contents($gitDir . '/HEAD'));

        if (str_starts_with($head, 'ref: ')) {
            $head = trim((string)@file_get_contents($gitDir . '/' . substr($head, 5)));
        }

        return preg_match('/^[0-9a-f]{40,64}$/', $head) === 1 ? $head : null;
    }

    /**
     * @param string $name
     * @return string|null
     */
    private function _env(string $name): ?string
    {
        $value = App::env($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param string $name
     * @return int|null
     */
    private function _envInt(string $name): ?int
    {
        $value = $this->_env($name);

        return $value !== null && ctype_digit($value) ? (int)$value : null;
    }
}
