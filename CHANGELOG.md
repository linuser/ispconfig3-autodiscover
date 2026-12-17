# Changelog

Versions since the extension went into production. Older versions (0.1–0.12) built the responder, the
panel pages, the installer with backup and log, the compatibility check, multiserver and the signing of
Apple profiles; see the git history.

## 0.19.0 – 2026-12-17

- Preview: with `autodiscover_tls`, Outlook is asked on `autodiscover.<domain>` like the client does,
  with the certificate verified against that name, once the shared certificate covers it; before that
  (and for Thunderbird on `autoconfig.<domain>`) the page says the name is still waiting for the
  certificate and asked the public host instead.
- Check: new line `shared cert` compares the shared certificate with DNS: names that already point to
  this server but are not in the certificate yet are listed (warn), as are domains over the 100-name
  limit. `coverage()` is shared by `certs` and the check.

## 0.18.2 – 2026-12-17

- Shared certificate: issued with a P-384 key (`--keylength ec-384`) instead of P-256. acme.sh 3.1.8+
  calls ec-256 "no longer recommended" and refuses it without `--force`; ISPConfig 3.3.3p3 made the same
  change for websites. Existing P-256 certificates keep working, acme.sh moves them to P-384 at renewal.

## 0.18.1 – 2026-12-17

- Shared certificate: `public_host` is never one of its names (it has its own vhost and certificate;
  a copy made nginx/apache report a conflicting server name once the hoster's own domain had mailboxes).
- Shared certificate: the 100-name limit is applied per domain, both names of a domain or none; before,
  the alphabetical cut dropped every `autodiscover.*` name from the 51st domain on. Domains over the
  limit are reported by `certs` instead of silently left out.
- DNS page: a correct `autoconfig`/`autodiscover` record whose name is not in the shared certificate yet
  shows "certificate pending" (blue) instead of OK; the domain does not count as complete until the next
  `certs` run has picked the name up.

## 0.18.0 – 2026-12-16
- Tested with ISPConfig 3.3.3p3 (production); the compatibility check knows it.
- New option `autodiscover_tls`: `autodiscover.<domain>` joins the shared Let's Encrypt certificate, the
  vhost answers the Outlook paths on those names, and the DNS page recommends a CNAME on the customer's own
  name instead of the SRV redirect. Classic Outlook then no longer asks "Allow this website to configure …
  server settings?" once per profile. The SRV record stays as optional fallback. `autodiscover.*` is
  protected from ISPConfig's certificate purge like `autoconfig.*`.

## 0.17.5 – 2026-12-02
- The info page reads the version from `public.json`: the extension directory is root-only since 0.15.0,
  so the panel user could not read the version file any more.
- Screenshot of the DNS page in README, installation and DNS docs.

## 0.17.4 – 2026-12-02
- Maintenance pass without behaviour change: constants for server paths, shared helpers in the panel and
  the responder, extracted methods in the installer, stale docblocks removed.

## 0.17.3 – 2026-11-24
- The backup of ISPConfig's `config.inc.php` that `client-access` keeps is root-only (0600).

## 0.17.2 – 2026-11-24
- `cli.php client-access on|off` also maintains `autodiscover` in `$conf['interface_modules_enabled']`
  of ISPConfig's `interface/lib/config.inc.php` (backup, `php -l`); ISPConfig's updater rewrites that file.
- `'client_access_auto' => true` lets the daily check put the entry back after an ISPConfig update.
- The three extension-framework bugs of 3.3.2p1 are fixed in ISPConfig 3.3.3 (verified on 3.3.3p2).

## 0.17.1 – 2026-11-24
- English documentation: `README.en.md`, `docs/installation.en.md`.
- Rendered panel-page tests against a stand-in for ISPConfig (template variables, loops, language keys).
- Extension files set to 0750/0640 on every enable; store and signer refuse tempnam's fall-back to `/tmp`;
  IPv6 gets a /48 bucket in the rate limiter; the deny-list write runs under a lock.
- Tested with ISPConfig 3.3.3p2.

## 0.17.0 – 2026-11-19
- A healthy PHP-FPM pool is no longer removed when FPM is merely down at enable time; check fails when the
  pool is in place but its socket is missing.
- Deny list: a server without the master database does not try to write the server configuration; enable
  and check name what to enter in the panel.
- SRV evaluation honours priority; the info page derives the manual IMAP/SMTP host from the user's mail
  domains; 2 s connect timeout and resolver timeout for the panel.
- IDN top-level domains (`xn--`) accepted, IDNA non-transitional like ISPConfig; Autodiscover v2 in the path
  form current Outlook sends; HSTS on all 443 blocks; `acme.sh --keylength ec-256`.
- disable/uninstall take the vhost away before pool and files; first install without PHP-FPM explains
  `shared_pool`; clear message when a "slave" finds no provision view; `purgeOn()` like the cron.
- e2e tests with the production default on port 80, real needles, `Location` and HSTS asserted.

## 0.16.4 – 2026-11-19
- Certificate rotation keeps the old acme.sh entry until the new certificate is installed.
- A failed vhost rewrite after a new certificate is retried by the next `certs` run (`autoconfig.pending`),
  the check warns while it is pending; a failed web server reload restores the previous vhost.
- Backup includes the cron wrapper and the logrotate file; installation docs aligned with the code.

## 0.16.3 – 2026-11-06
- The panel preview asks `autoconfig.<domain>` over HTTPS when the certificate covers the name.
- Stale comments and docs cleaned up.

## 0.16.2 – 2026-11-06
- Multiserver: the four statements a server runs on its provision row were broken since 0.14.0 (view
  name inside a double-quoted string); now `autodiscover_provision::sql()`, tested as sent.
- `uninstall` locks config and signing files to root before deleting the pool user.
- autoconfig certificate: at most 5 issues in 7 days; `%EMAILADDRESS%` is no address outside the
  domain-only path; CRL fetch via curl with a deadline; `write_vhost` restores the previous vhost on a
  failed config test; the MariaDB e2e test refuses foreign `DB_HOST` values.

## 0.16.1 – 2026-11-06
- The preview reads signed Apple profiles; the CRL fetch follows no redirect.

## 0.16.0 – 2026-11-06
- Thunderbird autoconfig over HTTPS by default; plain HTTP only with `'autoconfig_http' => true`.
- Outlook requests with a namespace prefix are understood.

## 0.15.0 – 2026-11-06
- The extension directory is root-only (root:root 0750/0640); the daily cron runs through the wrapper
  `/usr/local/sbin/ispconfig-autodiscover`, which refuses to run `cli.php` while anything in the tree is
  not root's; `deploy.sh` sets root:root.
- No silent fall-back to the shared apps pool: `enable` stops; `'shared_pool' => true` accepts it with the
  signing key kept root-only.

## 0.14.0 – 2026-11-06
- Outlook POX answer uses `<Response>` (was `<AutodiscoverResponse>`).
- No APCu any more: its memory is shared by every PHP-FPM pool; the private cache dir is the only store.
- Multiserver: the other servers get rights only on the view `autodiscover_provision_own` (own row,
  `WITH CHECK OPTION`); e2e test against a real MariaDB in CI.

## 0.13.1 – 2026-10-23
- The CRL is only believed when its signature verifies against the issuer and its Next Update lies ahead;
  at most 4 MB, 5 s timeout.
- The purge counts as on only like the ISPConfig cron; the deny-list write is read back; an invalid
  `public_host` is reported.

## 0.13.0 – 2026-10-21
- ISPConfig's weekly certificate purge (`800-letsencrypt_cleanup`) revoked the extension's certificates:
  `enable` puts `public_host` and `autoconfig.*` on the list of certificates never purged, `check`
  verifies the list and asks the CA's CRL whether a certificate is revoked.
