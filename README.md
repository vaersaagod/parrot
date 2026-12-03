# Tortuga Client

Reports a Craft site's versions, packages and server state to Tortuga, Værsågod's fleet monitoring hub.

The plugin is **report only**. It never changes the site: no updates, no cache clears, no writes to project config, and it never asks Craft's API for update info (that request can write licence keys). It only runs from the console, from cron and the deploy script.

## Requirements

Craft CMS 5. Craft 4 and 3 support is planned.

## Installation

```bash
composer require vaersaagod/tortuga-client
php craft plugin/install tortuga-client
```

## Configuration

Add the hub's URL and the site's key (created on the site's page in the hub) to the site's environment:

```bash
TORTUGA_URL=https://tortuga.example.com
TORTUGA_KEY=tsk_12_...
```

Everything else has defaults. To change them, copy this to `config/tortuga-client.php`:

```php
<?php

return [
    // The hub URL and key, if not from TORTUGA_URL and TORTUGA_KEY
    //'hubUrl' => '$TORTUGA_URL',
    //'key' => '$TORTUGA_KEY',

    // Where to look for other Craft installs on the server
    //'craftInstallPatterns' => ['/home/*/*/craft', '/home/*/*/current/craft'],

    // How many seconds `apt list --upgradable` may take
    //'aptTimeout' => 20,
];
```

## Setting up a site

1. Create the site in the hub. Its page shows the key once, along with the lines below.
2. Add `TORTUGA_URL` and `TORTUGA_KEY` to the site's environment in Forge.
3. Add an hourly Forge scheduled job, run as the site user with the site's own PHP version:

   ```bash
   php8.3 /home/forge/example.no/craft tortuga-client/report --jitter=600
   ```

4. Add this as the last line of the Forge deploy script:

   ```bash
   $FORGE_PHP craft tortuga-client/report --deploy || true
   ```

5. Check the setup by running `php8.3 craft tortuga-client/report/test` in the site's folder on the server.

Use the site's own PHP binary (`php8.3`, `$FORGE_PHP`), not plain `php`: the command line PHP can be a different version from the one serving the site.

## Commands

```bash
# Send the report (hourly from cron); --jitter=600 first waits up to 10 minutes,
# so the sites on a server don't all report at the same moment
php craft tortuga-client/report --jitter=600

# Send a deploy report, with the commit, branch and author from Forge's deploy script
php craft tortuga-client/report --deploy

# Send a report now and explain any problem, to check the setup
php craft tortuga-client/report/test

# Print the report as JSON without sending it
php craft tortuga-client/report/preview

# Leave out the full package lists, as in a normal report
php craft tortuga-client/report/preview --without-lists
```

Without `TORTUGA_URL` and `TORTUGA_KEY`, `tortuga-client/report` sends nothing and exits successfully, so local copies of a site stay quiet. When a report can't be sent, the reason is printed and written to Craft's log, and the next hourly report tries again.

Reports are signed with the site's key. The package lists and the PHP-FPM configuration are only sent when the hub asks for them, which it does when they have changed; otherwise only their hashes go.

## What is reported

- **Site:** Craft version and edition, environment, devMode, project path, site URLs, PHP version and extensions (of the command-line PHP that runs the report), database driver and version, Craft's cached update info (critical updates newer than what is installed, abandoned plugins), whether a few settings are on (security key set, admin changes allowed, emails diverted to a test address, system online, public registration opening the control panel, robots disallowed), pending migrations, whether project config changes are waiting, the queue's failed and waiting jobs, the user IDs of the administrators (nothing else about them), which PHP-FPM socket the site's nginx config passes requests to and, on deploys, the commit, branch and author from Forge.
- **Plugins:** handle, package, version, edition, installed and enabled, and the licence status Craft last heard (valid, trial, invalid, mismatched, astray or unknown). Never licence keys.
- **Composer:** every package and version in `composer.lock`, and how that compares with what is installed in `vendor` (packages that differ, and whether dev packages are installed).
- **Server:** a SHA-256 of `/etc/machine-id` (never the id itself), hostname, OS release, kernel, boot time, whether a reboot is required, installed Debian packages, pending upgrades (`apt list --upgradable`), the apt repositories (without any credentials in their URLs), when apt last refreshed its package lists without errors, free disk space, the PHP-FPM configuration of every installed PHP version (php.ini, conf.d, php-fpm.conf and the pools, read from `/etc/php/*/fpm`; settings that can hold a password or token are sent as `(hidden)`) and the paths of other Craft installs on the server.

No content, environment values or secrets are ever sent, and nothing about users apart from the administrators' user IDs. Settings are sent as on or off, never their values. Collecting the report never writes: where Craft's own methods for these would (project config, queue counts, update checks), the plugin reads the database and config directly. Parts that cannot be collected (an apt timeout, an unreadable file) are listed under `errors`, and the rest of the report is sent anyway.

Server data is read as the site's own user. Nothing needs root.

## Development

```bash
composer install
composer test       # PHPUnit
composer check-cs   # ECS
composer phpstan    # PHPStan, which also checks PHP 8.0 compatibility
```

`scripts/capture-server-sample.sh` captures what the plugin reads on a server (read only), to turn into test fixtures.

## License

MIT. See [LICENSE.md](LICENSE.md).
