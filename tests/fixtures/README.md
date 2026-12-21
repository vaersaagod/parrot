# Test fixtures

Where each file comes from:

- `*/ubuntu-22.04*`, `*/ubuntu-24.04*`, `*/ubuntu-26.04*`: real output from
  three of our production servers, captured on 2026-12-02 as the forge user
  with `scripts/capture-server-sample.sh`. Only these files were kept from
  each capture; nothing in them names a server or a site. The dpkg status
  files are about 1 MB each, so they are gzipped.
- `apt/sources-ubuntu-*`: the apt sources from the same captures. The
  capture joined all source files into one, so 24.04 and 26.04 are split back
  into the one-line entries (`.list`) and Ubuntu's deb822 file (`.sources`).
- `apt/upgradable-ubuntu-security.txt`: hand-written in Ubuntu's format.
  None of the captured servers had a security update pending (unattended
  upgrades installs them), so there was no real output to use.
- `*/debian-13*`: real output from a DDEV web container (Debian 13), trimmed.
  `apt/history-debian-13.txt` is the container's whole apt history.
- The `apt list --installed` output and Ubuntu's unattended-upgrade history
  in ServerCollectorTest are hand-written in apt's format. The capture script
  now saves both, along with the time zone, for a real sample next time.
- `php-fpm/debian-13`: `/etc/php/8.5/fpm` from the same DDEV container (PHP
  8.5 from sury), with the `conf.d` symlinks replaced by the files they point
  to. DDEV changes a few settings (memory_limit, sendmail_path); a capture
  from a Forge server would be better.

- `nginx/forge-new` and `nginx/forge-old`: hand-written in the layouts of
  two of our Forge servers, one set up before Forge moved each site's config
  to `forge-conf/{id}/site.conf` and one after, with the server's and sites'
  names replaced by `example.no`, and ids by made-up ones. `nginx.conf`,
  `mime.types` and `fastcgi_params` are shortened.
- `crontab/forge` and `supervisor/forge`: hand-written in the format of
  Forge's `/etc/crontab` (Ubuntu's own lines, then the scheduled jobs) and
  of its daemons' `/etc/supervisor/conf.d/daemon-{id}.conf`, with made-up
  ids, paths and secrets. The secrets, the `environment=` line and
  `README` (which Supervisor doesn't load) are there for the tests.

To add a release, run the capture script on a server with it and copy
`os-release.txt`, `apt-upgradable.txt` and `dpkg-status.txt` (gzipped) from
the archive, after checking that they contain no hostnames or domains.
