# ISPConfig 3.3 extension: autodiscover

Automatic mail client setup for every mailbox ISPConfig manages. One small PHP responder answers the
discovery protocols of the common clients, the panel shows what to put into DNS and what each client
will get. Nothing is written into ISPConfig's core; the extension lives in
`/usr/local/ispconfig/extensions/autodiscover` and in a panel module of its own.

*Deutsche Fassung: [README.de.md](README.de.md). This README and [docs/installation.en.md](docs/installation.en.md) are
English; the rest of the documentation is German, see the table at the end.*

## What clients get

| Client | Mechanism | Answered from |
|---|---|---|
| Thunderbird, Thunderbird for Android / K-9 and every Mozilla-autoconfig client | `https://autoconfig.<domain>/mail/config-v1.1.xml` | the responder, over a Let's Encrypt certificate for all `autoconfig.<domain>` names (`autoconfig_tls`) |
| Outlook (classic) | POX autodiscover `/autodiscover/autodiscover.xml`, found via `_autodiscover._tcp` SRV or, with `autodiscover_tls`, on `autodiscover.<domain>` (CNAME, no "allow this website" prompt) | the responder on `public_host` or on the shared certificate |
| Outlook (new) | Autodiscover v2 JSON, query and path form | points to the POX endpoint |
| Apple Mail, iOS, macOS | `.mobileconfig` configuration profile, optionally CMS-signed, also as QR code | the responder |
| Other Android apps (Gmail, Samsung Email) | a setup page with all values and short instructions, also as QR code | the responder |

Only real mailboxes get an answer: the responder asks ISPConfig's remote API whether the mailbox exists
(a remote user restricted to one function and to localhost). Alias domains, forwards and unknown
addresses get a 404.

## What the panel offers

- **DNS records**: for every mail domain a live check of the five records (two required, three optional)
  against what they should be, with copy-ready zone-file lines for exactly the records that are missing or
  wrong, and a status per domain.
- **Preview**: what Thunderbird, Android, Outlook and Apple receive for an address, with a QR code and a
  link to hand to users for the Apple profile and the Android setup page.
- **Info**: version, status of this installation (public host, mail hosts, reachability, certificates,
  multiserver), the result of the daily compatibility check, the values for manual setup and the endpoints.
- Clients and resellers can get the module too and then see only their own domains and mailboxes.

## What the installer does

- Own PHP-FPM pool and system user for the responder, `open_basedir`, no shell; the API password and the
  signing key are readable by that user only. Without an own pool the installer stops (a shared pool is
  possible, but has to be chosen explicitly).
- Backup of ISPConfig and its database before every install or uninstall, a log of every step
  (`/var/log/ispconfig-autodiscover.log`), and a compatibility check before and after the install and
  daily by cron: ISPConfig version, tables and columns, remote API, framework, web server, PHP, certificates
  (expiry and revocation via the CA's CRL), ISPConfig's certificate purge list, multiserver credentials.
- Certificates via acme.sh: one for all `autoconfig.<domain>` names that already point to the server
  (renewed when the set of names changes, at most 5 issues in 7 days), and one RSA certificate for signing
  Apple profiles. The names are put on ISPConfig's list of certificates never purged, because ISPConfig
  3.3 revokes and deletes every acme.sh certificate it does not know once a week.
- Multiserver: the master creates a restricted remote user per other web server and hands the credentials
  over through a database view that shows each server only its own row.
- Rate limiting per client address (IPv6 per /64, plus a coarser /48 bucket), a private file cache
  (never APCu, whose memory is shared by all PHP-FPM pools), HSTS, strict path allow-lists in the vhost.
- Uninstall with a preview of what goes, keeping configuration and certificates; `purge` removes
  everything after two confirmations.

## Panel

![DNS records per mail domain with live status and copy-ready zone lines](docs/images/panel-dns.png)

The *DNS records* page checks every record of every mail domain live, marks the right, missing and
elsewhere-pointing ones and offers the missing ones as zone-file lines to copy.

## Quick start

```sh
tools/deploy.sh root@server.example.com
```

Then, in the panel, give the admin the module **autodiscover** (*System → CP users → admin → Modules*),
log in again, open *Autodiscover* and create the DNS records it shows at your DNS provider. For
Thunderbird set `'autoconfig_tls' => true` in `/etc/ispconfig-autodiscover/config.php` and run
`cli.php certs` once. Details: [installation](docs/installation.en.md).

Remove: `tools/remove.sh root@server.example.com` (shows what it is going to remove first).

## Requirements

ISPConfig 3.3.x (tested with 3.3.3p3 on Debian 13 with nginx in production, and with 3.3.2p1 on Debian 13 with Apache and nginx, Ubuntu 24.04, AlmaLinux 10),
PHP 8.1 or newer with curl, PHP-FPM, acme.sh for the optional certificates, root access via SSH.

## Tests

`php tests/run.php` runs 250+ unit tests including rendered panel pages against a stand-in for ISPConfig;
`tests/e2e/nginx.sh` and `tests/e2e/apache.sh` run the responder behind a real web server with a mock of
the ISPConfig API; `tests/e2e/provision-view.sh` proves the multiserver view isolation against a real
MariaDB. All of them run in GitLab CI on every push.

## Documentation (German)

| | |
|---|---|
| [Installation](docs/installation.md) ([English](docs/installation.en.md)) | requirements, deploy, what enable does, multiserver |
| [DNS](docs/dns.md) | which records each mail domain needs and why |
| [Konfiguration](docs/konfiguration.md) | every option in `/etc/ispconfig-autodiscover/config.php`, own host name and certificate |
| [Betrieb](docs/betrieb.md) | testing with curl, logs, troubleshooting, update, disable, uninstall |
| [Architektur](docs/architektur.md) | components, data flow, files on the server, ISPConfig tables used |
| [Sicherheit](docs/sicherheit.md) | threat model and mitigations |
| [Entwicklung](docs/entwicklung.md) | project layout, code style, tests, building the package |
| [Changelog](CHANGELOG.md) | changes per version since production use |
| [Einreichung](docs/einreichung.md) | getting into the ISPConfig extension repository: status, checklist, request |

## Thanks

Not to the author, to the ISPConfig project: support it with a [HowtoForge subscription](https://www.howtoforge.com/subscription/)
or the [ISPConfig manual](https://www.ispconfig.org/documentation/).

License: BSD 3-Clause, see [LICENSE](LICENSE). Website: https://www.planetfox.biz
