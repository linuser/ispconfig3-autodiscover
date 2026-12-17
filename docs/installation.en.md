# Installation

*Deutsche Fassung: [installation.md](installation.md). Both files describe the same version; where they
differ, the German file is right.*

## Requirements

- ISPConfig **3.3.x** (uses the extension framework under `/usr/local/ispconfig/extensions`); tested with
  3.3.3p3 on **Debian 13** (nginx, production) and with 3.3.2p1 on **Debian 13** (Apache and nginx),
  **Ubuntu 24.04** (Apache) and **AlmaLinux 10** (Apache).
- Web server **nginx** or **Apache**, as set up by ISPConfig.
- **PHP 8.1 or newer** with `curl` (Debian 12/13 and Ubuntu 22.04/24.04 ship it; the installer checks the
  version and writes no vhost otherwise).
- **PHP-FPM** in the version of the ISPConfig pools: the installer creates an own pool
  `ispconfig-autodiscover` with the user `ispautodiscover`. Without PHP-FPM (Apache with mod_fcgid only)
  or when the pool does not start, **`enable` stops**: in the `apps` pool, phpMyAdmin and Roundcube could
  read `config.php`. To accept that anyway, set `'shared_pool' => true` in `config.php` (before the first
  install: copy `conf/config.sample.php` to `/etc/ispconfig-autodiscover/config.php` and set it there);
  the responder then runs in the `apps` pool or through the fcgid starter, the signing key stays root-only
  and Apple profiles are delivered unsigned, see [security (German)](sicherheit.md).
- `public_host` (default: the server's host name) must not be claimed on port 80/443 by any other vhost,
  neither a website nor a file in `/etc/nginx/conf.d`; check with `nginx -T | grep server_name` (see
  [configuration (German)](konfiguration.md#eigener-hostname-und-zertifikat)).
- root access via SSH.
- For `autoconfig_tls` and `profile_signing`: **acme.sh** in `/root/.acme.sh` (present on ISPConfig
  installations with Let's Encrypt).
- **AlmaLinux/RHEL:** `conf.d/ssl.conf` ships a default vhost for port 443 that takes the server's host
  name and is loaded before the ISPConfig vhosts. With the host name as `public_host`, Outlook and Apple
  never reach the responder; the installer detects this and warns. Use an own `public_host` (for example
  `autodiscover.<domain>`). SELinux must be *permissive* or *disabled*, as for ISPConfig itself.

## Why not through the Extension Installer

The *Extension Installer* in the panel and `ispc extension …` only work with extensions from the official
ISPConfig repository (`repo.ispconfig.com`). This extension is therefore copied straight into the extension
directory and enabled through its own command line `install/cli.php`. That calls the same methods of the
ISPConfig extension installer, just without the repository check.

Consequence: the extension does **not** show up under *System → Extension Installer*.

## Deploy

From the machine that holds this repository:

```sh
tools/deploy.sh root@server.example.com
```

The script

1. copies `autodiscover/` to `/usr/local/ispconfig/extensions/autodiscover/` (owner `root`, 0750/0640, like
   ISPConfig's own installer: `cli.php` runs from there as root by cron),
2. runs `php …/install/cli.php install`, the same steps as an installation from the ISPConfig repository
   (`install()`, SQL, database rights, `enable()`); it can be repeated at any time.

On the server itself the same is:

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php install
```

Remove: `tools/remove.sh root@server.example.com`, see [operation (German) → Entfernen](betrieb.md#entfernen).

Alternatively unpack the package from `tools/build-package.sh` (`dist/autodiscover-<version>.pkg`, a ZIP)
into `/usr/local/ispconfig/extensions/` and run `cli.php install`; `cli.php` sets the ownership to root
itself before it runs anything from there.

## Compatibility check

The extension relies on things ISPConfig does not promise as a stable interface: tables and columns
(`mail_domain`, `mail_user`, `remote_user`, `server`, …), the remote API loading remote functions from
`web/<module>/lib/classes/remote.d`, the extension framework and the PHP-FPM values of the server
configuration. `cli.php check` verifies them, plus the PHP version and extensions of the responder, the web
server, the backup tools, free space, SELinux, a competing vhost for `public_host`, the rate limiting, the
**expiry dates of the certificates** (warning 14 days ahead; acme.sh renews silently, a failure would show
up at the clients otherwise), whether a certificate is **revoked according to the CA's CRL** (Let's Encrypt
no longer answers OCSP; a revoked certificate keeps a normal expiry date), whether the shared certificate
covers all `autoconfig` and `autodiscover` names that already point to this server (`shared cert`), whether
the extension's names
are on ISPConfig's list "Domains that should never be purged" (otherwise ISPConfig revokes them weekly, see
[operation (German)](betrieb.md#ispconfig-bereinigt-fremde-zertifikate)) and, in a multiserver setup, the
MySQL root credentials of the master. It also keeps a **self-signed panel certificate** pinned: when the
panel gets a new one, it is re-pinned (on the master at once, on other servers at their next check); once
the panel has a trusted certificate, the responder falls back to the system CAs:

```
$ php /usr/local/ispconfig/extensions/autodiscover/install/cli.php check
Compatibility check:
  OK    ISPConfig 3.3.3p3
  OK    database: all 7 tables and their columns present
  OK    remote API loads the functions of panel modules (remote.d)
  OK    PHP-FPM 8.4: own pool in /etc/php/8.4/fpm/pool.d (service php8.4-fpm)
  WARN  /etc/httpd/conf.d/ssl.conf answers for server.example.com on port 443 first: …
  …
```

- **FAIL** stops `install` (apart from the ownership of the extension directory nothing is changed;
  `--skip-check` at your own risk), **WARN** does not. An ISPConfig version newer than the last tested one
  is only a warning.
- Runs automatically before and after `install`, after `enable` and daily by cron (`check --quiet`); the
  result is shown on the *Info* page under **Compatibility**, so after an ISPConfig update you can see there
  whether everything still fits. Warnings and failures also go to the log.

## Backup and log

`cli.php install`, `uninstall` and `purge` (and so `tools/deploy.sh` and `tools/remove.sh`) back up
**first**:

- `/usr/local/ispconfig`, `/etc/ispconfig-autodiscover`, the web server configuration (`/etc/apache2`,
  `/etc/httpd` or `/etc/nginx`), the PHP configuration (`/etc/php`, `/etc/php-fpm.d`), cron job, cron
  wrapper and logrotate file as `files.tar.gz`,
- the local ISPConfig database as `dbispconfig.sql.gz` (`mysqldump`, as MySQL root from
  `mysql_clientdb.conf`, otherwise as the ISPConfig user),

to `/var/backups/ispconfig-autodiscover/<date-time>/` (root only, contains passwords), with a `README.txt`
for restoring. The last 5 backups are kept, also after `purge`. Typical size: 6 MB, duration: a few seconds.
If there is not enough space or the backup fails, the command stops without changing anything;
`--no-backup` skips it.

Every step of the extension is written with a timestamp (local time of the server) to
**`/var/log/ispconfig-autodiscover.log`** (root only, rotated monthly, kept for a year,
`/etc/logrotate.d/ispconfig-autodiscover`): backup, copied files, configuration, remote user, PHP pool,
vhost, certificates, multiserver, purge steps, warnings and failures. Example:

```
2026-09-24 10:20:29 [install] backup in /var/backups/ispconfig-autodiscover/20260924-102027 (5,9M)
2026-09-24 10:20:29 [install] start, version 0.8.0
2026-09-24 10:20:29 [install] panel module and remote API function copied into ISPConfig (file.list)
2026-09-24 10:20:29 [install] PHP: own PHP-FPM pool ispconfig-autodiscover as ispautodiscover (…)
2026-09-24 10:20:29 [install] vhost /etc/apache2/sites-available/000-ispconfig-autodiscover.vhost written, config test passed, apache reloaded
2026-09-24 10:20:29 [install] done
```

## What happens on enable

1. The panel module is copied to `/usr/local/ispconfig/interface/web/autodiscover`.
2. **First run only** (when `/etc/ispconfig-autodiscover/config.php` is missing):
   - create the remote user `autodiscover` with a random password, function `autodiscover_lookup` only,
     from `127.0.0.1`/`::1` only (only where the master database is local, see Multiserver)
   - write `config.php` with the server's host name, API URL and password
   - detect the mail host name from the Postfix certificate (`mail_hosts`) if it differs from the server's
     host name
3. Copy a self-signed panel certificate (autoinstaller without Let's Encrypt) to
   `/etc/ispconfig-autodiscover/api-ca.crt`: the responder trusts exactly that certificate for the API
   connection, verification stays on.
4. Set the extension directory and its parent to root:root, 0750/0640 (like ISPConfig's own installer):
   `cli.php` runs from there as root by cron, the panel user `ispconfig` must never be able to change that
   code.
5. Multiserver: on the master, create the remote users and credentials for the other web servers; on
   another server, take the own credentials over from the master (see [Multiserver](#multiserver)).
6. Put `public_host` (with an own name or signing), `autoconfig.*` (with `autoconfig_tls`) and `autodiscover.*` (with `autodiscover_tls`) on ISPConfig's
   list "Domains that should never be purged" (System → Server Config → Web, `le_auto_cleanup_denylist`,
   through the datalog like the panel). ISPConfig otherwise revokes and deletes **every week** every acme.sh
   certificate that belongs to no active website. This is only possible on the server with the master
   database; another web server may not write the server configuration, there `enable` names what to enter
   in the panel and the check keeps reminding.
7. Write `public.json` for the panel pages (public host, mail host names, ports, certificate status).
8. Create the system user `ispautodiscover` and the PHP-FPM pool (if the socket directory is missing because
   no website uses PHP-FPM yet, it is created; `php-fpm -t`, then reload). If the socket does not appear,
   a freshly written pool is removed again, PHP-FPM restarted and `enable` stops with the reason (the `apps`
   pool only with `shared_pool`); a pool that worked before is never removed. Set the permissions of
   configuration, signing key and cache for that user.
9. Copy the responder to `/var/www/ispconfig-autodiscover`, create the cache directory
   `/var/lib/ispconfig-autodiscover`, the daily cron job `/etc/cron.d/ispconfig-autodiscover`
   (compatibility check, with `autoconfig_tls` also `certs`) and the logrotate file. The cron does not call
   `cli.php` directly but the wrapper `/usr/local/sbin/ispconfig-autodiscover` (root, 0755): it runs
   `cli.php` as root only when the extension directory and its parent belong to root, nothing in there is
   writable by group or others and no symlink is inside.
10. Write the vhost (nginx: `999-ispconfig-autodiscover.vhost`, Apache: `000-ispconfig-autodiscover.vhost`),
    with an HTTPS block for `autoconfig.<domain>` and `autodiscover.<domain>` when the shared certificate
    exists; test the configuration
    (`nginx -t` / `apache2ctl -t`), enable and reload the web server only on success. If the test fails,
    the previous vhost is restored.

If a step fails, the reason is in `/var/log/ispconfig-autodiscover.log` and in
`/var/log/ispconfig/ispconfig.log` (lines with `autodiscover:`). The web server always keeps a valid
configuration.

## Enable the panel module

*System → CP users → admin → Modules*: tick **autodiscover**, save, log out and in again. The menu shows
*Autodiscover* with the pages *DNS records*, *Preview* and *Info*.

**For clients and resellers** (optional): they see only their own mail domains or those of their clients
(the same permission check as ISPConfig's mail pages): on the DNS page the records to copy for their DNS
provider, in the preview the QR code and link for their mailboxes, on the info page only endpoints and
values for manual setup, no server internals. Enable it for all existing clients at once:

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php client-access on    # off takes it away again
```

or individually under *System → CP users → <client> → Modules*. New clients get their modules from
`$conf['interface_modules_enabled']` in `/usr/local/ispconfig/interface/lib/config.inc.php`; the same
command puts `autodiscover` there (with a backup `config.inc.php.bak-autodiscover-<time>` and a syntax
check). An ISPConfig update rewrites that file and the entry is gone; the daily compatibility check warns
in that case, then simply run the command again. The extension never changes that file on its own, only
on this command – unless `'client_access_auto' => true` is set in `config.php`: then the daily check puts
the entry back by itself after an update. Logins with a mailbox (mailuser login) never
reach the module.

- *Preview*: what a client gets for an address (Thunderbird, Android, Outlook, Apple), with a QR code and
  a link to hand out for the Apple profile and the Android setup page, see
  [operation (German)](betrieb.md#apple-profil-an-benutzer-weitergeben).
- *Info*: version, author, licence, status of this installation (public host, mail host names,
  reachability over HTTP/HTTPS, certificate for `autoconfig.<domain>`, ISPConfig version), the values for
  manual setup in current Outlook versions and the endpoints. The author details are in
  `autodiscover/interface/web/autodiscover/lib/about.conf.php`.

## Create the DNS records

![Panel page DNS records: live status per mail domain, missing records as zone lines](images/panel-dns.png)

See [DNS (German)](dns.md). The panel page *Autodiscover → DNS records*

- checks all five records of every mail domain live for whether they **point to this server**: SRV records
  with exactly the expected target (the name in the certificate) and port, `autoconfig` to the IPs of
  `public_host`. ✔ green = right, ⚠ orange = present but pointing elsewhere (current value shown), ✘ red =
  required and missing, – grey = optional and missing. Domain status: *OK*, *points elsewhere* or *missing*,
- shows per domain a collapsed block *Show records to copy* with **only the missing or wrong records** in
  zone-file format, names relative to the zone, and a *Copy* button; for wrong ones the current value is
  shown as a comment (`; change, currently …`) in front: change or delete the old record. Fits the Hetzner
  DNS Robot (robot.hetzner.com → DNS → edit zone: append at the end, increase the SOA serial) and other
  zone editors,
- shows by default only mail domains with an own mailbox, with the number of mailboxes; the filter *All*
  shows all active mail domains,
- can be searched by domain, filtered by status (all / OK / not OK / points elsewhere) and sorted by
  domain, mail server, mailboxes or status (click a column header, click again to reverse),
- shows at the top how many mail domains with mailboxes are complete and when DNS was checked; results are
  valid for 10 minutes, **Re-check DNS** asks again right away.

If another record already exists for `autoconfig` (for example an A record to another IP), change that
one instead of adding the CNAME: a CNAME and other records with the same name are mutually exclusive.

## HTTPS for autoconfig.&lt;domain&gt; (needed for Thunderbird)

Thunderbird and Thunderbird for Android ask `autoconfig.<domain>`; over plain HTTP the extension only
answers in legacy mode (`autoconfig_http`, see [configuration (German)](konfiguration.md)). For normal
operation set `'autoconfig_tls' => true` in `config.php`, then

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php certs
```

gets a Let's Encrypt certificate for all `autoconfig.<domain>` names that already point to the server and
sets up the daily reconciliation. Details: [configuration](konfiguration.md), [operation](betrieb.md)
(German).

**Outlook without the prompt:** when the SRV record points to a foreign name, classic Outlook asks once
"Allow this website to configure … server settings?". With `'autodiscover_tls' => true` the name
`autodiscover.<domain>` joins the same certificate; the customer sets a CNAME `autodiscover` to `public_host`
instead of the SRV, and Outlook stays on its own domain. The DNS page then recommends the CNAME, shows a
name in blue as "certificate pending" until the next `certs` run, and the preview asks the customer's own
name like Outlook does. Limit: 100 names per certificate, i.e. 50 domains with both prefixes; further
domains stay on the SRV way.

## Optional: sign Apple profiles

So that iOS/macOS show "Signed by <public_host>" and "Verified" instead of "Not signed" when installing:
set `'profile_signing' => true` in `config.php`, then

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php signing
```

gets an own Let's Encrypt certificate (RSA) for `public_host` just for signing; acme.sh renews it.
Details: [configuration](konfiguration.md), [security](sicherheit.md) (German).

## Verify

See [operation (German) → Testen mit curl](betrieb.md#testen-mit-curl) or, in the panel,
*Autodiscover → Preview*.

## Multiserver

- The extension is enabled on **every server with a web server** that should answer requests (usually one
  is enough, for example the panel server).
- The extension sets up the remote API credentials itself, in this order:
  1. `cli.php install` (or `enable`) on the **master**: creates for every other web server an own remote
     user `autodiscover_s<server_id>`, function `autodiscover_lookup` only, from that server's IP addresses
     only (*System → Server IP addresses* and the DNS of the server name).
  2. `cli.php install` on the **other server**: takes URL, user and password over into its `config.php`
     (with a self-signed panel certificate also that one as `api-ca.crt`) and blanks the password on the
     master.

  If the extension was installed on the other server first, it reports *no API credentials yet* there and
  leaves a request; then `enable` on the master and once more on the other server. A server gets a new
  password the same way (delete `config.php` there, `enable` there, on the master, there again).
- Prerequisite on the master: MySQL root credentials in
  `/usr/local/ispconfig/server/lib/mysql_clientdb.conf` (the default when the master manages client
  databases). ISPConfig 3.3.2 gives its own database user no right to create tables or grant rights; with
  the root credentials the extension creates the table `autodiscover_provision` and grants the server users
  (`ispcsrv<id>`) `SELECT, INSERT, UPDATE` only on the view `autodiscover_provision_own`, which shows each
  server exactly its own row (table rights from 0.13.x are revoked). Without those credentials, as before by
  hand: on the other server enter `api_url` (the master's panel), `api_user` and `api_password` of a remote
  user with *Autodiscover functions* in `config.php` and comment `api_resolve` out.
- The mail server host name is determined per mail domain from its server; domains on different mail
  servers each get the right host.
