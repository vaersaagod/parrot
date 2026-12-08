#!/usr/bin/env bash
#
# Captures what the Parrot plugin reads on a server, so the plugin's
# tests can use real data from each Ubuntu release we run.
#
# Read only: it changes nothing on the server. Run it as the forge user (the
# plugin runs as the site user, so that is what matters), then copy the
# archive it prints back to your machine.
#
#   bash capture-server-sample.sh
#
# The machine id is not captured. Hostnames, package lists and the PHP-FPM
# config are. The FPM config can hold secrets (a Redis password in
# session.save_path, say), so don't commit a capture without looking at it.

set -u

name="tortuga-sample-$(. /etc/os-release && echo "${ID}-${VERSION_ID}")-$(date +%Y%m%d)"
dir="$(mktemp -d)/$name"
mkdir -p "$dir"

run() {
    local file="$1"; shift
    { "$@" > "$dir/$file" 2> "$dir/$file.stderr"; echo $? > "$dir/$file.exit"; } || true
}

run whoami.txt whoami
run os-release.txt cat /etc/os-release
run uname.txt uname -a
run uptime.txt cat /proc/uptime
run dpkg-status.txt cat /var/lib/dpkg/status
run apt-upgradable.txt env LANG=C LC_ALL=C apt list --upgradable
run apt-installed.txt env LANG=C LC_ALL=C apt list --installed
run apt-lists.txt ls /var/lib/apt/lists
run timezone.txt bash -c 'cat /etc/timezone; readlink /etc/localtime'
run updates-available.txt cat /var/lib/update-notifier/updates-available
run reboot-required.txt ls -l --time-style=full-iso /var/run/reboot-required /var/run/reboot-required.pkgs
run reboot-required-pkgs.txt cat /var/run/reboot-required.pkgs
run apt-sources.txt bash -c 'cat /etc/apt/sources.list /etc/apt/sources.list.d/* 2>/dev/null'
run apt-history-tail.txt tail -n 50 /var/log/apt/history.log
run apt-periodic.txt ls -l --time-style=full-iso /var/lib/apt/periodic/
run apt-sources-files.txt bash -c 'for f in /etc/apt/sources.list /etc/apt/sources.list.d/*; do echo "== $f"; cat "$f"; done 2>/dev/null'
run disks.txt df -B1 / /home /var/lib/mysql
run php-fpm.txt bash -c 'for f in /etc/php/*/fpm/php.ini /etc/php/*/fpm/php-fpm.conf /etc/php/*/fpm/conf.d/*.ini /etc/php/*/fpm/pool.d/*.conf; do echo "== $f"; cat "$f"; done 2>/dev/null'
run craft-installs.txt bash -c 'ls -d /home/*/*/craft /home/*/*/current/craft 2>/dev/null'
run php-binaries.txt bash -c 'for php in /usr/bin/php[0-9]*; do echo "$php $($php -r "echo PHP_VERSION;" 2>/dev/null)"; done'
run php-cli-default.txt php -r 'echo PHP_VERSION, " ", PHP_BINARY, " proc_open: ", function_exists("proc_open") ? "yes" : "no", PHP_EOL;'
run nginx-version.txt nginx -v
run nginx-config.txt bash -c 'find /etc/nginx -path /etc/nginx/ssl -prune -o -type f -print -o -type l -print | sort | while read -r f; do echo "== $f"; cat "$f"; done 2>/dev/null'
run mysql-version.txt mysql --version
run machine-id-readable.txt bash -c 'test -r /etc/machine-id && echo yes || echo no'

tar -czf "$name.tar.gz" -C "$(dirname "$dir")" "$name"
rm -rf "$(dirname "$dir")"

echo "Saved $(pwd)/$name.tar.gz"
