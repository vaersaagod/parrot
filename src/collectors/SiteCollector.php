<?php

namespace vaersaagod\tortugaclient\collectors;

use Craft;
use craft\helpers\App;

use vaersaagod\tortugaclient\compat\Compat;

/**
 * The site section: Craft, PHP and database versions, devMode, site URLs,
 * Craft's cached update info and, for deploy reports, the deploy.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class SiteCollector extends Collector
{
    // Const Properties
    // =========================================================================

    /**
     * @var string[] The php.ini values worth knowing about. The report is sent
     * by the CLI, so these are the CLI's values, not PHP-FPM's.
     */
    public const INI_KEYS = [
        'memory_limit',
        'max_execution_time',
        'max_input_vars',
        'post_max_size',
        'upload_max_filesize',
        'date.timezone',
    ];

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
            'dev_mode' => (bool)Craft::$app->getConfig()->getGeneral()->devMode,
            'path' => (string)Craft::getAlias('@root'),
            'urls' => [],
            'php' => [
                'version' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'extensions' => $this->_extensions(),
                'ini' => $this->_ini(),
            ],
            'database' => [
                'driver' => $db->getIsMaria() ? 'mariadb' : ($db->getIsPgsql() ? 'pgsql' : 'mysql'),
                'version' => (string)$db->getServerVersion(),
            ],
            'updates' => null,
            'deploy' => null,
        ];

        $this->addIfCollected($data, 'urls', 'site.urls', fn() => $this->_urls());
        $this->addIfCollected($data, 'updates', 'site.updates', fn() => $this->_updates());

        if ($this->_withDeploy) {
            $this->addIfCollected($data, 'deploy', 'site.deploy', fn() => $this->_deploy());
        }

        return $data;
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
     * Whether Craft knows of a critical update and which plugins are
     * abandoned, from Craft's cached update check only. Null when Craft has
     * not checked recently; the plugin never triggers a check itself.
     *
     * @return array{critical: bool, abandoned: string[]}|null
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

        return [
            'critical' => $updates->getHasCritical(),
            'abandoned' => $abandoned,
        ];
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
     * @return array<string, string>
     */
    private function _ini(): array
    {
        $values = [];

        foreach (self::INI_KEYS as $key) {
            $values[$key] = (string)ini_get($key);
        }

        return $values;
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
