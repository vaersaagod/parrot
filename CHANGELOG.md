# Release Notes for Parrot

## 1.1.0 - 2026-12-21

### Added
- The server section includes `crontab`: the system crontab, `/etc/crontab`, where Forge writes a server's scheduled jobs. The files in `/etc/cron.d` are Forge's and the system's own, and aren't read.
- The server section includes `supervisor`: the Supervisor programs Forge's daemons run as, the `*.conf` files in `/etc/supervisor/conf.d`, in the order Supervisor loads them. Whether they are running needs root, so it isn't collected.
- Both are sent like the nginx configuration, `{hash, files: [{path, contents}]}`, with the files only when the hub asks for them. Values that can hold a secret are sent as `(hidden)`: `NAME=value` and ini settings whose name looks like a secret (`API_TOKEN=…`, `password = …`), options like `--password=…` and `--api-key …`, headers like `-H "Authorization: …"`, curl's `-u user:pass`, mysql's and mysqldump's `-p…` (also inside a quoted command like `bash -c "mysqldump -p…"`), `sshpass -p …` and `redis-cli -a …`, secret query parameters and passwords in URLs. Every value in a Supervisor program's `environment=` is hidden, including values continued on indented lines, and its names are kept. A crontab or folder that exists but can't be read is left out of the report, so the hub keeps what it had.

## 1.0.2 - 2026-12-14

### Fixed
- The server section's `craft_installs` has symlinks resolved, as in the path Craft reports for its own root, so a site whose folder is reached through a link (like `/home/webdev/example.dk` linking to `/var/www/example.dk`, or `current` linking to a release) no longer shows up as not onboarded in the hub.

## 1.0.1 - 2026-12-10

### Added
- The site's `config` includes `graphql`: whether the GraphQL API is enabled (`enableGql`, and on Craft 3 the Pro edition), whether the public schema lets anyone query something without a token (the public token is enabled and unexpired, and the public schema has a scope), and how many GraphQL tokens are valid. The public token is read from project config, since Craft's own lookup creates the public schema when it's missing.
- The site's `config` includes `mcp`: whether Craft's authenticated and public MCP servers are on. It is `null` before Craft 5.12, which has no MCP.

## 1.0.0 - 2026-12-09

### Added
- The server section includes `nginx`: nginx's configuration as nginx reads it, `/etc/nginx/nginx.conf` and every file it includes, in order. It works with Forge's newer `forge-conf/{id}/site.conf` layout and its older one alike. Nothing in `/etc/nginx/ssl` is read, and values that can hold a secret (headers and FastCGI parameters with names like `Authorization`, the `secure_link` secrets, passwords in URLs) are sent as `(hidden)`. Like the package lists, the files are only sent when the hub asks for them.
- The site section includes `nginx_config`: the path of the nginx config file that serves the site.

### Fixed
- Which PHP-FPM serves a site is found on Forge's newer nginx layout too, where `fastcgi_pass` is in the `site.conf` the site's config includes.

## 1.0.0-beta.5 - 2026-12-06

### Added
- The server reporter, `parrot-server.phar`: reports a server that runs no Craft site (an image proxy, the hub's own server) with PHP alone, no Craft or Composer. It sends the server section of a report, signed with a server's key (`tsv_…`) from the hub, to the hub's new server endpoints, and has the commands `check-in` (every minute from a Forge scheduled job), `report`, `test` and `preview`. It's attached to every GitHub release, with its SHA-256 checksum, by a release workflow.
- Keys can be a server's (`tsv_{id}_{secret}`), which signs as the server (`X-Tortuga-Server`). A site's `TORTUGA_KEY` must still be a site's key, and Parrot says so when it isn't.

### Changed
- Reports and check-ins are sent through a small transport layer: the plugin still uses Craft's Guzzle client (so Craft's proxy settings apply), and the server reporter uses PHP's own streams.

## 1.0.0-beta.4 - 2026-12-05

### Added
- `parrot/check-in`, to run every minute from the Forge scheduled job instead of the hourly `parrot/report`. It asks the hub whether it wants a report and sends one when it does: hourly, when the server has rebooted or the queue's failed jobs or stuck state have changed since the last report, and when someone presses Refresh on the site's or server's page in the hub. The check-in sends the plugin version, the server's boot time and the queue's counts. It takes no other instructions from the hub.
- Reports have two more triggers: `refresh` and `change`.

## 1.0.0-beta.3 - 2026-12-04

### Added
- The site section includes `git`: the project's repository (the host and its path, like `github.com` and `vaersaagod/example-no`, from the `origin` remote in `.git/config`), the checked-out branch and its commit. User names, passwords and tokens in the remote's URL are never sent. It is `null` when the project isn't a git checkout.

## 1.0.0-beta.2 - 2026-12-04

### Added
- The server section includes `public_ipv4`: the public IPv4 addresses on the server's network interfaces, from `net_get_interfaces()`. The hub uses the first one for its "Copy SSH command" buttons.
- The server section includes `local_packages`: installed packages that `apt list --installed` marks `local`, because no repository the server uses provides them, so apt never updates them. It is `null` when apt has no package lists.
- The server section includes `apt_history`: apt's latest history entries from `/var/log/apt/history.log`, each with when it started, the program that ran apt, and how many packages it installed, upgraded and removed. Command lines aren't sent.

## 1.0.0-beta.1 - 2026-12-04

### Changed
- Parrot is in beta. Install it with `composer require vaersaagod/parrot:^1.0@beta`; sites installed with `^1.0@alpha` get the betas with `composer update`.

### Added
- The site section includes `two_factor` on Craft 5: the user IDs of active administrators who haven't set up two-step verification, and whether Craft requires it of administrators. It is `null` on Craft 3 and 4, which have no two-step verification of their own.
- The site section includes `deprecations`: how many deprecation warnings Craft has logged, and when the latest happened.

## 1.0.0-alpha.7 - 2026-12-04

### Added
- The site section includes Craft's own licence (`license`), and each plugin its licence's ID in Craft Console (`license_id`) and the edition it's for (`licensed_edition`), all read from Craft's licence cache. The hub uses them to match sites with their licences in Craft Console, to warn before licences expire and to flag Team and Pro sites without a valid licence. Licence keys are still never sent.

## 1.0.0-alpha.6 - 2026-12-03

### Added
- The composer section includes what the project's `composer.json` requires (`require` and `require-dev`, without platform requirements), so the hub can tell the root dependencies (Craft, plugins and project packages) from the packages that come with them.

## 1.0.0-alpha.5 - 2026-12-03

### Added
- Craft 3 support, from Craft 3.6 (the first Craft 3 that runs on PHP 8). Where Craft 3 differs, the plugin uses its names and APIs: `getDoesYamlExist()`, the `suspendByDefault` registration setting, the app's database connection for the queue, and its untyped general config settings, read as booleans.

## 1.0.0-alpha.4 - 2026-12-03

### Added
- Craft 4 support, from Craft 4.0. Where Craft 4 has no method the plugin uses (`getEditionHandle()` before 4.4, `getIsMaria()` and `UpdateRelease::isCritical()` before 4.15), it does what those methods do.

## 1.0.0-alpha.3 - 2026-12-03

### Added
- Parrot has an icon: a pirate parrot, shown in the control panel's plugin list.

## 1.0.0-alpha.2 - 2026-12-03

### Changed
- Renamed from Tortuga Client to Parrot: the package is `vaersaagod/parrot`, the plugin handle `parrot` and the commands `parrot/report`, `parrot/report/test` and `parrot/report/preview`. The report and the `TORTUGA_URL` and `TORTUGA_KEY` settings are unchanged. To switch a site, see "Switching from Tortuga Client" in the README.

## 1.0.0-alpha.1 - 2026-12-03

Released as `vaersaagod/tortuga-client` (Tortuga Client), with the commands under `tortuga-client/`.

### Added
- Initial release: `tortuga-client/report/preview` prints the report the plugin will send to the Tortuga hub.
- `tortuga-client/report` sends the report, signed with the site's key, hourly from cron (`--jitter`) and from the deploy script (`--deploy`). The package lists are only sent when the hub asks for them.
- `tortuga-client/report/test` sends a report and explains any problem, to check a site's setup.
- The site section includes whether the security key is set, admin changes are allowed, emails go to a test address, the system is online, public registration opens the control panel and robots are disallowed; pending migrations; whether project config changes are waiting; the queue's failed and waiting jobs; the administrators' user IDs; and the PHP-FPM socket from the site's nginx config, so the hub knows which PHP serves the website. Critical updates only count releases newer than what is installed, and name what they are for.
- Plugins include their licence status from Craft's cache.
- The composer section compares `composer.lock` with what is installed in `vendor`, and says whether dev packages are installed.
- The server section includes the apt repositories, when apt last refreshed its package lists without errors, free disk space, and the PHP-FPM configuration of every installed PHP version (sent only when the hub asks for it).
