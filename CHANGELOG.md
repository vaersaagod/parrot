# Release Notes for Tortuga Client

## 1.0.0-alpha.1 - 2026-12-03

### Added
- Initial release: `tortuga-client/report/preview` prints the report the plugin will send to the Tortuga hub.
- `tortuga-client/report` sends the report, signed with the site's key, hourly from cron (`--jitter`) and from the deploy script (`--deploy`). The package lists are only sent when the hub asks for them.
- `tortuga-client/report/test` sends a report and explains any problem, to check a site's setup.
- The site section includes whether the security key is set, admin changes are allowed, emails go to a test address, the system is online, public registration opens the control panel and robots are disallowed; pending migrations; whether project config changes are waiting; the queue's failed and waiting jobs; the administrators' user IDs; and the PHP-FPM socket from the site's nginx config, so the hub knows which PHP serves the website. Critical updates only count releases newer than what is installed, and name what they are for.
- Plugins include their licence status from Craft's cache.
- The composer section compares `composer.lock` with what is installed in `vendor`, and says whether dev packages are installed.
- The server section includes the apt repositories, when apt last refreshed its package lists without errors, free disk space, and the PHP-FPM configuration of every installed PHP version (sent only when the hub asks for it).
