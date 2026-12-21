# Parrot

Sits on a Craft site and tells Tortuga, Værsågod's fleet monitoring hub, everything it sees: the site's versions, packages and server state.

The plugin is **report only**. It never changes the site: no updates, no cache clears, no writes to project config, and it never asks Craft's API for update info (that request can write licence keys). It only runs from the console, from cron and the deploy script. Every minute it checks in with the hub, which answers whether it wants a report; sending its report is the only thing it ever does for the hub.

## Requirements

Craft CMS 3.6 or later, 4 or 5, on PHP 8.0 or later.

Craft 3 also runs on PHP 7, which Parrot doesn't. On a Craft 3 site still on PHP 7, Parrot's commands fail, but the site itself is unaffected: only its plugin class is loaded on web requests, and that works on PHP 7. Move the site to PHP 8 first. Composer can't check this for you, since Craft 3 projects usually pin Composer's PHP version to 7.2.5.

## Installation

```bash
composer require vaersaagod/parrot:^1.0
./craft plugin/install parrot
```

### Switching from Tortuga Client

Parrot was called Tortuga Client (`vaersaagod/tortuga-client`) in its first release. The report, the hub and the `TORTUGA_URL` and `TORTUGA_KEY` settings are the same, so only the plugin and its commands change:

```bash
./craft plugin/uninstall tortuga-client
composer remove vaersaagod/tortuga-client
composer require vaersaagod/parrot:^1.0
./craft plugin/install parrot
```

Commit and deploy, then change `tortuga-client/report` to `parrot/report` in the site's scheduled job and deploy script.

Uninstall before removing the package: once its code is gone, Craft can only remove the old plugin with `./craft plugin/uninstall tortuga-client --force`.

## Configuration

Add the hub's URL and the site's key (created on the site's page in the hub) to the site's environment:

```bash
TORTUGA_URL=https://tortuga.example.com
TORTUGA_KEY=tsk_12_...
```

Everything else has defaults. To change them, copy this to `config/parrot.php`:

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
3. Add a Forge scheduled job that runs every minute, as the site user:

   ```bash
   /home/forge/example.no/craft parrot/check-in
   ```

   It asks the hub whether it wants a report, and sends one when it does: every hour, when the server has rebooted or the queue has changed since the last report, and when someone presses Refresh in the hub.

4. Add this as the last line of the Forge deploy script:

   ```bash
   ./craft parrot/report --deploy || true
   ```

5. Check the setup by running `./craft parrot/report/test` in the site's folder on the server.

Sites set up with an hourly `parrot/report --jitter=600` job keep working. Change the job to `parrot/check-in`, every minute, to get Refresh and quicker updates.

`craft` runs with the server's `php`. Forge servers have one PHP version installed, so that is the site's. On a server with several, start the commands with the site's binary (`php8.3 craft …`); the hub flags a site whose cron job runs another PHP than its website.

## Commands

```bash
# Ask the hub whether it wants a report, and send one if it does (every minute
# from cron). It first waits up to 15 seconds (--jitter), so the sites on a
# server don't all start at once
./craft parrot/check-in

# Send the report now; the hourly job of sites set up before check-ins.
# --jitter=600 first waits up to 10 minutes
./craft parrot/report --jitter=600

# Send a deploy report, with the commit, branch and author from Forge's deploy script
./craft parrot/report --deploy

# Send a report now and explain any problem, to check the setup
./craft parrot/report/test

# Print the report as JSON without sending it
./craft parrot/report/preview

# Leave out the full package lists, as in a normal report
./craft parrot/report/preview --without-lists
```

Without `TORTUGA_URL` and `TORTUGA_KEY`, `parrot/report` sends nothing and exits successfully, so local copies of a site stay quiet. When a report can't be sent, the reason is printed and written to Craft's log, and the next hourly report tries again.

A check-in sends the plugin version, the server's boot time and the queue's counts (failed, waiting and the oldest waiting job), the values the hub compares with the last report to notice a change. A check-in that can't reach the hub is printed but not logged, so the hub being down doesn't fill Craft's log every minute; a report that fails is logged. While a report is being sent, the next check-in skips.

Reports and check-ins are signed with the site's key. The package lists, the PHP-FPM and nginx configurations, the crontab and the Supervisor programs are only sent when the hub asks for them, which it does when they have changed; otherwise only their hashes go.

## What is reported

- **Site:** Craft version and edition, environment, devMode, project path, site URLs, PHP version and extensions (of the command-line PHP that runs the report), database driver and version, Craft's cached update info (critical updates newer than what is installed, abandoned plugins), whether a few settings are on (security key set, admin changes allowed, emails diverted to a test address, system online, public registration opening the control panel, robots disallowed), pending migrations, whether project config changes are waiting, the queue's failed and waiting jobs, the user IDs of the administrators (nothing else about them) and, on Craft 5, which of them haven't set up two-step verification and whether Craft requires it of them, how many deprecation warnings Craft has logged and when the latest happened, which nginx config file serves the site and which PHP-FPM socket it passes requests to, Craft's own licence as Craft last heard it (its ID in Craft Console, the edition it's for and its status), the project's git repository (host and `owner/repo` from the remote in `.git/config`, never the URL's credentials), the checked-out branch and commit and, on deploys, the commit, branch and author from Forge.
- **Plugins:** handle, package, version, edition, installed and enabled, and the licence Craft last heard about: its status (valid, trial, invalid, mismatched, astray or unknown), its ID in Craft Console and the edition it's for. Never licence keys.
- **Composer:** every package and version in `composer.lock`, what the project's `composer.json` requires (its root dependencies, with their constraints), and how the lock file compares with what is installed in `vendor` (packages that differ, and whether dev packages are installed).
- **Server:** a SHA-256 of `/etc/machine-id` (never the id itself), hostname, the public IPv4 addresses on its network interfaces, OS release, kernel, boot time, whether a reboot is required, installed Debian packages, pending upgrades (`apt list --upgradable`), installed packages that no repository provides (marked `local` by `apt list --installed`), the apt repositories (without any credentials in their URLs), when apt last refreshed its package lists without errors, apt's latest history entries (when, which program ran apt, and how many packages it installed, upgraded and removed; not the command lines), free disk space, the PHP-FPM configuration of every installed PHP version (php.ini, conf.d, php-fpm.conf and the pools, read from `/etc/php/*/fpm`; settings that can hold a password or token are sent as `(hidden)`), the nginx configuration (`/etc/nginx/nginx.conf` and every file it includes, the way nginx reads them; never anything in `/etc/nginx/ssl`, and headers, FastCGI parameters and variables whose name looks like a secret, the `secure_link` secrets and passwords in URLs are sent as `(hidden)`), the scheduled jobs in `/etc/crontab` (not `/etc/cron.d`, which is Forge's and the system's own), the Supervisor programs that run the daemons (`/etc/supervisor/conf.d/*.conf`; every value in `environment=` is sent as `(hidden)`) and the paths of other Craft installs on the server. In the crontab and the Supervisor programs, variables, settings, options and headers whose name looks like a secret, mysql's and mysqldump's `-p` password, `sshpass -p` and `redis-cli -a`, curl's `-u user:pass` and passwords in URLs are sent as `(hidden)`.

No content, secrets or values from the site's environment (`.env`) are ever sent, and nothing about users apart from the administrators' user IDs. Settings are sent as on or off, never their values. Collecting the report never writes: where Craft's own methods for these would (project config, queue counts, update checks), the plugin reads the database and config directly. Parts that cannot be collected (an apt timeout, an unreadable file) are listed under `errors`, and the rest of the report is sent anyway.

Server data is read as the site's own user. Nothing needs root.

## Servers without Craft

Servers that run no Craft site (image proxies, the hub's own server) are reported by the **server reporter**, `parrot-server.phar`, built from this repository and attached to every release. It needs PHP 8.0 or later on the command line and nothing else: no Craft, no Composer. It sends only the server section above, signed with a key issued for the server, and checks in every minute like the plugin:

```bash
php parrot-server.phar check-in   # every minute, from a Forge scheduled job
php parrot-server.phar report     # send a report now
php parrot-server.phar test       # check the setup
php parrot-server.phar preview    # print the report without sending it
```

It reads `TORTUGA_URL` and the server's key (`tsv_…`) from `parrot.env` next to the phar. Add the server on the hub's Servers page, which shows the steps; the hub's docs cover setting it up and updating it.

Like the plugin, the reporter only reads, and sending its report is the only thing it does for the hub. It never updates itself: servers get a new version when someone downloads it.

## Development

```bash
composer install
composer test       # PHPUnit
composer check-cs   # ECS
composer phpstan    # PHPStan, which also checks PHP 8.0 compatibility
composer build-phar # build/parrot-server.phar, the server reporter
```

Pushing a release tag runs `.github/workflows/release.yml`, which tests, builds the server reporter from the tagged code and publishes the GitHub release with the phar, its checksum and the version's changelog.

`scripts/capture-server-sample.sh` captures what the plugin reads on a server (read only), to turn into test fixtures.

## License

MIT. See [LICENSE.md](LICENSE.md).
