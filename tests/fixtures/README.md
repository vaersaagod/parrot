# Test fixtures

Where each file comes from:

- `*/ubuntu-22.04*`, `*/ubuntu-24.04*`, `*/ubuntu-26.04*`: real output from
  three of our production servers, captured on 2026-12-02 as the forge user
  with `scripts/capture-server-sample.sh`. Only these files were kept from
  each capture; nothing in them names a server or a site. The dpkg status
  files are about 1 MB each, so they are gzipped.
- `apt/upgradable-ubuntu-security.txt`: hand-written in Ubuntu's format.
  None of the captured servers had a security update pending (unattended
  upgrades installs them), so there was no real output to use.
- `*/debian-13*`: real output from a DDEV web container (Debian 13), trimmed.

To add a release, run the capture script on a server with it and copy
`os-release.txt`, `apt-upgradable.txt` and `dpkg-status.txt` (gzipped) from
the archive, after checking that they contain no hostnames or domains.
