# Release Notes for Tortuga Client

## Unreleased

### Added
- Initial release: `tortuga-client/report/preview` prints the report the plugin will send to the Tortuga hub.
- `tortuga-client/report` sends the report, signed with the site's key, hourly from cron (`--jitter`) and from the deploy script (`--deploy`). The package lists are only sent when the hub asks for them.
- `tortuga-client/report/test` sends a report and explains any problem, to check a site's setup.
- The server section includes the apt repositories, when apt last refreshed its package lists without errors, free disk space, and the PHP-FPM configuration of every installed PHP version (sent only when the hub asks for it).
