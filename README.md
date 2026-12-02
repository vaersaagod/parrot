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

## Commands

```bash
# Print the report as JSON without sending it
php craft tortuga-client/report/preview

# Leave out the full package lists, as in a normal report
php craft tortuga-client/report/preview --without-lists

# Include the deploy details from Forge's deploy script
php craft tortuga-client/report/preview --deploy
```

Sending reports to the hub (`tortuga-client/report`) is coming next.

## What is reported

- **Site:** Craft version and edition, environment, devMode, project path, site URLs, PHP version, extensions and a few php.ini values, database driver and version, Craft's cached update info (critical updates, abandoned plugins) and, on deploys, the commit, branch and author from Forge.
- **Plugins:** handle, package, version, edition, installed and enabled. Never licence keys.
- **Composer:** every package and version in `composer.lock`.
- **Server:** a SHA-256 of `/etc/machine-id` (never the id itself), hostname, OS release, kernel, boot time, whether a reboot is required, installed Debian packages, pending upgrades (`apt list --upgradable`) and the paths of other Craft installs on the server.

No content, users, environment values or secrets are ever sent. Parts that cannot be collected (an apt timeout, an unreadable file) are listed under `errors`, and the rest of the report is sent anyway.

Server data is read as the site's own user. Nothing needs root.

## Development

```bash
composer install
composer test       # PHPUnit
composer check-cs   # ECS
composer phpstan    # PHPStan, which also checks PHP 8.0 compatibility
```

`scripts/capture-server-sample.sh` captures what the plugin reads on a server (read only), to turn into test fixtures.
