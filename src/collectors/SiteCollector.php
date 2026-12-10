<?php

namespace vaersaagod\parrot\collectors;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\queue\Queue;
use DateTimeImmutable;
use DateTimeZone;
use vaersaagod\parrot\compat\Compat;

/**
 * The site section: Craft, PHP and database versions, devMode, site URLs,
 * Craft's cached update info, a few settings worth checking, pending
 * migrations and project config changes, the queue, the administrators'
 * user IDs and which of them have no two-step verification, how many
 * deprecation warnings Craft has logged, which nginx config file serves the
 * site and which PHP-FPM that passes it to, Craft's own licence as Craft last heard it, the project's
 * git repository, branch and commit and, for deploy reports, the deploy.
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

    /**
     * @var array<string, string>|null The nginx config files, read once (see _nginxConfigs())
     */
    private ?array $_nginxConfigs = null;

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
        $this->addIfCollected($data, 'queue', 'site.queue', fn() => $this->queue());
        $this->addIfCollected($data, 'admin_ids', 'site.admins', fn() => $this->_adminIds());
        $this->addIfCollected($data, 'two_factor', 'site.two-factor', fn() => $this->_twoFactor());
        $this->addIfCollected($data, 'deprecations', 'site.deprecations', fn() => $this->_deprecations());
        $this->addIfCollected($data, 'fpm', 'site.fpm', fn() => $this->_fpm());
        $this->addIfCollected($data, 'nginx_config', 'site.nginx-config', fn() => self::findNginxConfig($this->_nginxConfigs(), (string)Craft::getAlias('@root')));
        $this->addIfCollected($data, 'license', 'site.license', fn() => $this->_license());
        $this->addIfCollected($data, 'git', 'site.git', fn() => $this->_git());

        if ($this->_withDeploy) {
            $this->addIfCollected($data, 'deploy', 'site.deploy', fn() => $this->_deploy());
        }

        return $data;
    }

    /**
     * The deprecation warnings' count, and when the latest one happened as
     * an ISO 8601 time in UTC. Craft stores the time without a time zone, in
     * UTC, so it is read as UTC whatever the PHP time zone is.
     *
     * @param int|string $count
     * @param mixed $lastOccurrence e.g. "2026-12-03 10:15:00", or null when there are none
     * @return array{count: int, last_occurred_at: string|null}
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseDeprecations(int|string $count, mixed $lastOccurrence): array
    {
        return [
            'count' => (int)$count,
            'last_occurred_at' => is_string($lastOccurrence) && $lastOccurrence !== ''
                ? (new DateTimeImmutable($lastOccurrence, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z')
                : null,
        ];
    }

    /**
     * Whether Craft makes administrators set up two-step verification: the
     * "Require two-step verification" user setting (`users.require2fa`) is
     * "all", or lists "admins". Craft ignores it on Solo. An administrator
     * can also be covered through a user group on the list; that isn't
     * counted here.
     *
     * @param mixed $require2fa
     * @param string|null $edition
     * @return bool
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function requiresTwoFactorForAdmins(mixed $require2fa, ?string $edition): bool
    {
        if ($edition === 'solo') {
            return false;
        }

        return $require2fa === 'all' || (is_array($require2fa) && in_array('admins', $require2fa, true));
    }

    /**
     * The project's git repository from the contents of .git/config: the
     * host and the repository's path, like ["github.com",
     * "vaersaagod/example-no"]. Uses the "origin" remote, or else the first
     * one. Null without a remote, or for a remote that is a local path.
     *
     * @param string $config
     * @return array{host: string, repository: string}|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseGitRemote(string $config): ?array
    {
        $urls = [];
        $remote = null;

        foreach (preg_split('/\R/', $config) ?: [] as $line) {
            $line = trim($line);

            if (preg_match('/^\[remote\s+"([^"]+)"\]$/', $line, $matches)) {
                $remote = $matches[1];
                continue;
            }

            if (str_starts_with($line, '[')) {
                $remote = null;
                continue;
            }

            if ($remote !== null && !isset($urls[$remote]) && preg_match('/^url\s*=\s*(.+)$/', $line, $matches)) {
                $urls[$remote] = trim($matches[1], " \t\"");
            }
        }

        $url = $urls['origin'] ?? (reset($urls) ?: null);

        return $url === null ? null : self::parseGitUrl($url);
    }

    /**
     * The host and repository path in a git remote URL, in any of git's
     * forms: "git@github.com:vaersaagod/example-no.git",
     * "https://github.com/vaersaagod/example-no.git" or
     * "ssh://git@github.com/vaersaagod/example-no". User names, passwords and
     * tokens in the URL are dropped.
     *
     * @param string $url
     * @return array{host: string, repository: string}|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseGitUrl(string $url): ?array
    {
        $hasScheme = preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1;

        // The scp-like form: [user@]host:path
        if (!$hasScheme && preg_match('#^(?:[^@/\s]+@)?([^:/\s]+):(.+)$#', $url, $matches)) {
            [$host, $path] = [$matches[1], $matches[2]];
        } else {
            $host = parse_url($url, PHP_URL_HOST);
            $path = parse_url($url, PHP_URL_PATH);
        }

        if (!is_string($host) || $host === '' || !is_string($path)) {
            return null;
        }

        $path = (string)preg_replace('/\.git$/', '', trim($path, '/'));

        if ($path === '' || preg_match('#^[\w.~-]+(/[\w.~-]+)*$#', $path) !== 1) {
            return null;
        }

        return ['host' => strtolower($host), 'repository' => $path];
    }

    /**
     * The branch in the contents of .git/HEAD ("ref: refs/heads/main" is
     * main), or null when a commit is checked out directly.
     *
     * @param string $head
     * @return string|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function parseGitBranch(string $head): ?string
    {
        return preg_match('#^ref:\s*refs/heads/(\S+)$#', trim($head), $matches) === 1 ? $matches[1] : null;
    }

    /**
     * A ref's commit in the contents of .git/packed-refs, where git keeps
     * refs it has packed (a fresh clone's, among others).
     *
     * @param string $packedRefs
     * @param string $ref like "refs/heads/main"
     * @return string|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function findPackedRef(string $packedRefs, string $ref): ?string
    {
        return preg_match('/^([0-9a-f]{40,64}) ' . preg_quote($ref, '/') . '$/m', $packedRefs, $matches) === 1 ? $matches[1] : null;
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
     * The nginx config file that serves the site: the first, in the order
     * nginx loads them, that opens a server block and whose `root`, with the
     * file's includes filled in, is the project or a folder in it. That's
     * the site's file in sites-enabled on Forge. Null when none does.
     *
     * @param array<string, string> $configs nginx config contents by file, in load order (see NginxCollector::files())
     * @param string $projectPath The project's root (@root)
     * @return string|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function findNginxConfig(array $configs, string $projectPath): ?string
    {
        foreach (self::_configsServing($configs, $projectPath) as $path => $config) {
            return $path;
        }

        return null;
    }

    /**
     * The PHP-FPM socket that nginx passes this site's requests to, and the
     * PHP version in its name: Forge's sockets are named
     * /var/run/php/php8.3-fpm.sock. Found in the nginx config file that
     * serves the site (see findNginxConfig()), with its includes filled in:
     * on Forge's newer layout, fastcgi_pass is in the forge-conf/{id}/site.conf
     * it includes. Null when no config matches.
     *
     * @param array<string, string> $configs nginx config contents by file, in load order (see NginxCollector::files())
     * @param string $projectPath The project's root (@root)
     * @return array{socket: string, version: string|null}|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function findFpm(array $configs, string $projectPath): ?array
    {
        foreach (self::_configsServing($configs, $projectPath) as $config) {
            if (preg_match('/^\s*fastcgi_pass\s+unix:([^;\s]+)\s*;/m', $config, $socket) === 1) {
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

    /**
     * Failed jobs, jobs waiting to run and when the oldest of those was
     * pushed, or null for a queue that isn't Craft's own database queue.
     *
     * Counted here: Queue::getTotalFailed() and getTotalWaiting() first update
     * rows (they move expired jobs back to waiting). Also sent by check-ins,
     * so the hub notices failed jobs coming or going, and a stuck queue.
     *
     * @return array{failed: int, waiting: int, oldest_waiting_at: string|null}|null
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function queue(): ?array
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
     * @return array{security_key_set: bool, allow_admin_changes: bool, test_to_email: bool, is_live: bool, registration_opens_cp: bool, disallow_robots: bool, graphql: array{enabled: bool, public_schema: bool, tokens: int}, mcp: array{authenticated: bool, public: bool}|null}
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
            'graphql' => Compat::graphql(),
            'mcp' => Compat::mcp(),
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
     * Which PHP-FPM serves the site (see findFpm()).
     *
     * @return array{socket: string, version: string|null}|null
     */
    private function _fpm(): ?array
    {
        return self::findFpm($this->_nginxConfigs(), (string)Craft::getAlias('@root'));
    }

    /**
     * The nginx config files nginx loads (see NginxCollector::files()).
     * Forge's configs are readable by the site's user.
     *
     * @return array<string, string>
     */
    private function _nginxConfigs(): array
    {
        return $this->_nginxConfigs ??= (new NginxCollector())->files();
    }

    /**
     * The config files that open a server block serving the project (see
     * findNginxConfig()), each with its includes filled in and its comments
     * removed, in load order.
     *
     * @param array<string, string> $configs
     * @param string $projectPath
     * @return iterable<string, string>
     */
    private static function _configsServing(array $configs, string $projectPath): iterable
    {
        $project = rtrim(realpath($projectPath) ?: $projectPath, '/');

        foreach (array_keys($configs) as $path) {
            if (preg_match('/(^|[;{}])\s*server\s*\{/m', NginxCollector::withoutComments($configs[$path])) !== 1) {
                continue;
            }

            $config = NginxCollector::withoutComments(NginxCollector::expand($configs, $path));
            preg_match_all('/^\s*root\s+["\']?([^"\';\s]+)["\']?\s*;/m', $config, $roots);

            foreach ($roots[1] as $root) {
                // Resolves a symlinked release folder ("current") to the release
                $root = rtrim(realpath($root) ?: $root, '/');

                if ($root === $project || str_starts_with($root, $project . '/')) {
                    yield $path => $config;

                    break;
                }
            }
        }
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
     * Two-step verification for the administrators: the user IDs of active
     * administrators who haven't set it up, and whether Craft requires it of
     * administrators. Null before Craft 5, which has no two-step
     * verification of its own.
     *
     * @return array{admins_without: int[], required_for_admins: bool}|null
     */
    private function _twoFactor(): ?array
    {
        $without = Compat::adminsWithoutTwoFactor();

        if ($without === null) {
            return null;
        }

        return [
            'admins_without' => $without,
            'required_for_admins' => self::requiresTwoFactorForAdmins(Craft::$app->getProjectConfig()->get('users.require2fa'), Compat::editionHandle()),
        ];
    }

    /**
     * The deprecation warnings Craft has logged, as listed in its Deprecation
     * Warnings utility: how many, and when the latest happened. Null when
     * Craft doesn't log them to the database (Deprecator::$logTarget is
     * "logs" or false, or throwExceptions is on).
     *
     * @return array{count: int, last_occurred_at: string|null}|null
     */
    private function _deprecations(): ?array
    {
        $deprecator = Craft::$app->getDeprecator();

        if ($deprecator->throwExceptions || $deprecator->logTarget !== 'db') {
            return null;
        }

        $warnings = (new Query())->from([Table::DEPRECATIONERRORS]);

        return self::parseDeprecations((clone $warnings)->count(), $warnings->max('lastOccurrence'));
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
            'commit' => $this->_env('FORGE_DEPLOY_COMMIT') ?? $this->_git()['commit'] ?? null,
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
     * The project's git repository (see parseGitRemote()), the branch that
     * is checked out and its commit, read from the files in .git. Null when
     * the project isn't a git checkout.
     *
     * @return array{host: string|null, repository: string|null, branch: string|null, commit: string|null}|null
     */
    private function _git(): ?array
    {
        $gitDir = $this->_gitDir();

        if ($gitDir === null) {
            return null;
        }

        $remote = self::parseGitRemote((string)@file_get_contents($gitDir . '/config'));
        $head = trim((string)@file_get_contents($gitDir . '/HEAD'));
        $branch = self::parseGitBranch($head);
        $commit = $head;

        if (str_starts_with($head, 'ref:')) {
            $ref = trim(substr($head, 4));
            $commit = trim((string)@file_get_contents($gitDir . '/' . $ref)) ?: (self::findPackedRef((string)@file_get_contents($gitDir . '/packed-refs'), $ref) ?? '');
        }

        return [
            'host' => $remote['host'] ?? null,
            'repository' => $remote['repository'] ?? null,
            'branch' => $branch,
            'commit' => preg_match('/^[0-9a-f]{40,64}$/', $commit) === 1 ? $commit : null,
        ];
    }

    /**
     * The project's .git directory, also when .git is a file pointing to it
     * ("gitdir: …", as in a worktree).
     *
     * @return string|null
     */
    private function _gitDir(): ?string
    {
        $git = Craft::getAlias('@root') . '/.git';

        if (is_dir($git)) {
            return $git;
        }

        if (is_file($git) && preg_match('/^gitdir:\s*(.+)$/m', (string)@file_get_contents($git), $matches) === 1) {
            $dir = trim($matches[1]);
            $dir = str_starts_with($dir, '/') ? $dir : dirname($git) . '/' . $dir;

            return is_dir($dir) ? $dir : null;
        }

        return null;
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
