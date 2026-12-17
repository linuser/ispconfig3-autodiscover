# Aufnahme ins ISPConfig-Extension-Repository

## Was bekannt ist

- Das Repository `repo.ispconfig.com` betreibt ISPConfig UG. Gelistet sind (September 2026) nur `hello`
  (Test-Extension), `isppscan` (ISPProtect) und `sourceguardian` – ein öffentliches Einreichverfahren gibt
  es nicht. Kontakt laut ispconfig.org: **dev@ispconfig.org**.
- Der Installer kennt eine Datei `/usr/local/ispconfig/extensions/devkey`; damit liefert das Repository
  auch unveröffentlichte Extensions. Solche Schlüssel vergibt ISPConfig UG.
- Ein Paket ist ein ZIP `<name>-<version>.pkg`; der Installer prüft die SHA-256 aus dem Repository.
  Metadaten pro Eintrag: `name`, `title`, `version`, `date`, `ispconfig_version`, `os`, `dependencies`,
  `license` (Lizenzschlüssel nötig j/n), `trial`, `description`, `postinstall_info`, `free_limits`, `link`.

## Checkliste

| Punkt | Stand |
|---|---|
| Paketaufbau nach `docs/extensions` (ISPConfig-Quellcode): `install/installer.php` mit `autodiscover_installer`, `install/file.list`, `version` | ✔ |
| Installation über den Framework-Weg (`install_extension()`) | ✔ getestet auf server.hoster.tld mit dem gebauten `.pkg` |
| Keine Änderungen an Core-Dateien, keine eigenen Tabellen | ✔ |
| Codestil wie ISPConfig (`CONTRIBUTING.md`) | ✔ seit 0.2.0 |
| Lizenz kompatibel (BSD 3-Clause), Herkunft übernommener ISPConfig-Teile vermerkt | ✔ `LICENSE` |
| Fremdcode | `qrcode-generator` 2.0.4 (MIT, unverändert, `interface/web/autodiscover/js/`) |
| PHP-Anforderung klar, Installer prüft sie | ✔ PHP 8.1+ (Debian 11/Ubuntu 20.04 mit PHP 7.4 werden abgewiesen) |
| nginx | ✔ E2E und produktiv (server.hoster.tld) |
| Apache mit PHP-FPM | ✔ E2E (macOS-Apache) und echte ISPConfig-Installation (3.3.2p1, Debian 13, Autoinstaller) |
| Apache mit mod_fcgid (ohne eigenen Pool) | ✔ echte ISPConfig-Installation; seit 0.15.0 nur mit `shared_pool => true`, sonst bricht `enable` ab |
| Zusammenspiel mit der ISPConfig-Zertifikatsbereinigung (`800-letsencrypt_cleanup`, widerruft und löscht wöchentlich alle acme.sh-Zertifikate ohne Website) | ✔ seit 0.13.0: `enable` trägt `public_host` und `autoconfig.*` in `le_auto_cleanup_denylist` ein, `check` prüft Liste und CRL; Hinweis für ISPConfig: Extensions mit eigenen Zertifikaten brauchen das, eine Schnittstelle dafür fehlt |
| Kompatibilität zu künftigen ISPConfig-Versionen | ✔ `cli.php check` prüft Version, Tabellen, Remote-API und Framework vor jeder Installation und täglich; neuere ISPConfig-Versionen warnen statt zu stoppen |
| Distributionen | ✔ Debian 13, Ubuntu 24.04, AlmaLinux 10 (jeweils ISPConfig 3.3.2p1) |
| Abgrenzung zum Core | ISPConfig bringt unter `interface/web/mail/autoconfig/` nur eine statische Outlook-Antwort auf dem Panel-Port mit (ohne Postfach-Prüfung, ohne Thunderbird/Apple); die Extension ersetzt oder ändert sie nicht |
| **Multiserver** (Responder auf Server ohne Master-DB) | ✔ Zugangsdaten automatisch über den Master (eigener Remote-User je Server, nur dessen IPs); getestet mit Master (Apache) und Slave (nginx) |
| Sprachen | de, en (Fallback en); Einrichtungsseite nach Browsersprache |
| Zertifikate für Kundendomains nur auf Wunsch | ✔ `autoconfig_tls` standardmäßig aus |
| Signieren der Apple-Profile nur auf Wunsch | ✔ `profile_signing` standardmäßig aus |
| Öffentlicher Quellcode-Link für den Repository-Eintrag (`link`) | ✔ `https://github.com/linuser/ispconfig3-autodiscover` (öffentlich seit 2026-12-02, Historie ohne Kundendaten, Releases mit `.pkg`); Entwicklung weiter auf dem eigenen GitLab, GitHub wird mitgepusht |

## Fehler im Extension-Framework (ISPConfig 3.3.2p1)

Beim Multiserver-Test gefunden. **Stand 2026-11-24, geprüft gegen das installierte 3.3.3p2:** alle drei
sind in 3.3.3 behoben. `exec_sql_file()` läuft jetzt mit den Root-Zugangsdaten aus `mysql_clientdb.conf`
(Rückfall auf den ISPConfig-Benutzer, dessen Rechte unverändert sind), `LOGLEVEL_INFO` kommt im
`extension_installer` nicht mehr vor, und `apply_master_grants()` bindet `mysql_clientdb.conf` als
Anweisung ein. Ein Issue ist damit nicht mehr nötig; der Entwurf unten bleibt als Beleg stehen.
Die Extension umgeht die Fehler weiterhin (keine `install_master.sql`, keine `master_grants.list`;
Tabelle, View und Rechte legt `enable()` auf dem Master selbst mit den Root-Zugangsdaten an, siehe
`install/provision.inc.php`), damit sie auch auf 3.3.2 läuft. Sobald 3.3.3 die Mindestversion ist, kann
sie auf den Framework-Weg (`install_master.sql` + `master_grants.list`) umgestellt werden.

| # | Stelle | Fehler | Folge |
|---|---|---|---|
| 1 | `install/lib/installer_base.lib.php:468` gegen `docs/extensions/sql_files.md` | Der Installer gibt dem Datenbankbenutzer `ispconfig` nur `SELECT, INSERT, UPDATE, DELETE`; die Doku sagt „all privileges“ und die Install-SQL läuft mit diesem Benutzer. | `CREATE TABLE` in `install_node.sql`/`install_master.sql` scheitert („CREATE command denied“), auch mit `IF NOT EXISTS`; `install_extension()` bricht ab. |
| 2 | `server/lib/classes/extension_installer.inc.php:728, 770, 988, 1045, 1087` | `$app->log(…, LOGLEVEL_INFO)`; im Server-Kontext sind nur `LOGLEVEL_DEBUG/WARN/ERROR` definiert (`server/lib/config.inc.php:176-178`). | Fatal Error nach jeder erfolgreichen Install-SQL, nach Migrationen, beim Registrieren und Entfernen von Master-Grants – auch beim Deinstallieren, sobald ein Eintrag in `sys_extension_grant` steht. |
| 3 | `extension_installer.inc.php:1044` | `!include(ISPC_LIB_PATH.'/mysql_clientdb.conf') \|\| $clientdb_user == ''`: `include` ist keine Funktion, eingebunden wird der ganze Ausdruck (`include "1"`). | Die Root-Zugangsdaten werden nie gelesen, Grants nie direkt gesetzt (nur über Update/`setrights.php`). |

## Paket bauen

```sh
tools/build-package.sh
```

Erzeugt `dist/autodiscover-<version>.pkg`, `.sha256` und `.json` (Metadaten im Format der Repository-Liste).

## Anfrage an ISPConfig UG (Entwurf)

> **An:** dev@ispconfig.org
> **Betreff:** Extension „autodiscover“ für das ISPConfig-3.3-Extension-Repository
>
> Hallo,
>
> ich habe für ISPConfig 3.3 eine Extension entwickelt: automatische E-Mail-Client-Einrichtung für jedes
> Postfach, das ISPConfig verwaltet.
>
> **Kurzbeschreibung.** Die Extension beantwortet die Discovery-Protokolle der gängigen Mailprogramme:
> Mozilla-Autoconfig für Thunderbird und Thunderbird für Android, Autodiscover (POX und v2) für Outlook,
> signierbare Konfigurationsprofile für Apple Mail, iOS und macOS, und eine Einrichtungsseite mit QR-Code
> für andere Android-Apps. Ein kleiner PHP-Responder in einem eigenen PHP-FPM-Pool fragt über die
> ISPConfig-Remote-API, ob das Postfach existiert, und antwortet nur dann. Im Panel zeigt ein Modul je
> Maildomain die nötigen DNS-Einträge mit Live-Prüfung und Zonenzeilen zum Kopieren, eine Vorschau dessen,
> was jeder Client bekommt, und den Status der Installation samt täglichem Kompatibilitätscheck. Kunden und
> Reseller sehen nur ihre eigenen Domains. Der Installer legt Pool, Benutzer, vhost, Cron und Zertifikate
> an, sichert ISPConfig vorher und protokolliert jeden Schritt; Multiserver wird unterstützt. Nichts im
> ISPConfig-Core wird verändert.
>
> Quellcode, Dokumentation (deutsch und englisch) und Releases mit fertigem Paket:
> https://github.com/linuser/ispconfig3-autodiscover
>
> Umsetzung:
> - Paket nach `docs/extensions` (Installer-Klasse, `file.list`), keine Änderungen am Core; läuft über
>   `install_extension()`.
> - Eigene, rein lesende Remote-API-Funktion `autodiscover_lookup` für einen Remote-User, der nur diese
>   Funktion und nur von localhost aufrufen darf; Kunden-Logins werden abgewiesen.
> - Öffentlicher Responder als eigener vhost (nginx und Apache) in einem eigenen PHP-FPM-Pool mit eigenem
>   Benutzer und `open_basedir`, PHP 8.1+, Rate-Limiting pro Client-Adresse.
> - Multiserver: der Master richtet für jeden weiteren Webserver einen eigenen Remote-User ein (nur von
>   dessen IP-Adressen), der andere Server übernimmt die Zugangsdaten selbst.
> - Vor Installation, Deinstallation und Entfernen eine Sicherung von ISPConfig und Datenbank, ein Protokoll
>   jedes Schritts und ein Kompatibilitätscheck (ISPConfig-Version, Tabellen, Remote-API, Framework,
>   Zertifikate), der auch täglich läuft und auf der Info-Seite steht.
> - Getestet mit ISPConfig 3.3.3p3 (produktiv, Debian 13 mit nginx) und 3.3.2p1 auf Debian 13 (Apache und
>   nginx, auch als Master/Slave), Ubuntu 24.04 und AlmaLinux 10. Unit-, Rendering-, End-to-End- (nginx,
>   Apache) und MariaDB-Tests laufen bei jedem Push in der CI; der Code wurde mehrfach sicherheitsgeprüft.
> - Codestil nach `CONTRIBUTING.md`, Lizenz BSD 3-Clause, Doku deutsch und englisch.
>
> Beim Multiserver-Teil war ich mit 3.3.2p1 auf drei Fehler im Extension-Framework gestoßen (Install-SQL
> ohne `CREATE`-Recht, `LOGLEVEL_INFO` im Server-Kontext, `include`-Vorrang in `apply_master_grants()`);
> mit 3.3.3 sind alle drei behoben, danke dafür. Die Extension kommt weiterhin mit 3.3.2 zurecht.
>
> Ich würde die Extension gern über das offizielle Repository anbieten, kostenlos und ohne
> Einschränkungen. Welche Voraussetzungen gibt es dafür, wie läuft die Prüfung ab, und kann ich einen
> Entwicklerschlüssel (`devkey`) für Tests bekommen? Paket, Metadaten und Quellcode stelle ich gern bereit.
>
> Viele Grüße
> Alexander Fox
> https://www.planetfox.biz

### Kurzbeschreibung auf Englisch (z. B. für HowtoForge oder das Repository-Feld `description`)

> Automatic mail client setup for every mailbox in ISPConfig 3.3: Thunderbird, Outlook, Apple Mail/iOS and
> Android, as an extension with its own panel module.
>
> The extension answers the discovery protocols of the common mail clients for every mailbox ISPConfig
> manages: Mozilla autoconfig for Thunderbird and Thunderbird for Android, Autodiscover (POX and v2) for
> Outlook, optionally signed configuration profiles for Apple Mail, iOS and macOS, and a setup page with QR
> code for other Android apps. A small PHP responder in its own PHP-FPM pool asks ISPConfig's remote API
> whether the mailbox exists and answers only then. In the panel, a module shows per mail domain the
> required DNS records with a live check and copy-ready zone lines, a preview of what each client receives,
> and the status of the installation including a daily compatibility check. Clients and resellers see only
> their own domains. The installer sets up pool, user, vhost, cron and certificates, backs up ISPConfig first
> and logs every step; multiserver is supported. Nothing in the ISPConfig core is changed.

## Forenbeitrag HowtoForge (Entwurf, englisch)

> **Title:** Extension for ISPConfig 3.3: automatic mail client setup (Thunderbird, Outlook, Apple, Android)
>
> Hi all,
>
> you know the drill: a new mailbox is set up in ISPConfig, and then the phone rings because Outlook
> wants to know the server name, Thunderbird guesses wrong, and the iPhone needs five screens of typing.
> I got tired of that, so I wrote an extension for ISPConfig 3.3 that makes the clients find their
> settings on their own. It has been running in production on my own server since September, and I
> think it is ready for other people to try.
>
> **What it does**
>
> - Thunderbird and Thunderbird for Android (K-9): Mozilla autoconfig over HTTPS, with one Let's Encrypt
>   certificate for all `autoconfig.<domain>` names, kept in sync daily.
> - Outlook: Autodiscover (POX and the v2 JSON form current Outlook sends).
> - Apple Mail, iOS, macOS: a configuration profile, optionally signed, also as QR code – the user only
>   types the password.
> - Gmail, Samsung Email and friends: a setup page with all values and a QR code.
> - Settings are only handed out for mailboxes that really exist in ISPConfig; alias domains, forwards and
>   unknown addresses get nothing.
>
> **In the panel** you get a new module with three pages: the DNS records every mail domain needs, checked
> live, with copy-ready zone-file lines for exactly the records that are missing or wrong; a preview of
> what each client receives for an address; and an info page with the status of the installation and a
> daily compatibility check. Clients and resellers can get the module too and then see only their own
> domains.
>
> **Under the hood** it is a small PHP responder in its own PHP-FPM pool and vhost (nginx or Apache) that
> talks to ISPConfig only through the remote API with a remote user that may call exactly one function.
> The installer makes a backup of ISPConfig and its database first, logs every step, and refuses to leave
> the web server with a broken config. Multiserver works, the core of ISPConfig is not touched. There is
> a test suite (unit, end-to-end with real nginx/Apache, MariaDB for the multiserver part) that runs on
> every push, and the code went through a couple of security reviews.
>
> **Tested** with ISPConfig 3.3.3p3 and 3.3.2p1 on Debian 13 (nginx and Apache), Ubuntu 24.04 and
> AlmaLinux 10. PHP 8.1 or newer.
>
> **Where**: https://github.com/linuser/ispconfig3-autodiscover – README in English and German, installation
> guide in both languages, releases with a ready-made package. Install is `tools/deploy.sh root@server` or
> unpack the package and run `cli.php install`; it is not in the official extension repository (yet), so
> the panel's Extension Installer does not list it.
>
> License is BSD 3-Clause. Feedback, bug reports and "it does not work on my setup" are very welcome –
> especially from people running Apache or a multiserver setup, since my own production box is a single
> nginx server. And if you like it: thank the ISPConfig project, not me – a HowtoForge subscription or
> the manual keeps the whole thing going.
>
> Cheers,
> Alexander

## Reddit-Beitrag (Entwurf, englisch, z. B. r/selfhosted)

> **Title:** I wrote an ISPConfig 3.3 extension that makes mail clients configure themselves (Thunderbird, Outlook, Apple Mail, Android)
>
> I run ISPConfig for a handful of customers and was looking for a simpler way to get end users and new
> mailboxes connected: no PDF with server names, no "which port, SSL or STARTTLS?" phone call after every new
> mailbox. I wanted the clients to just find their settings, like they do with the big providers. Nothing
> like that existed for ISPConfig, so I built an extension for it. It has been in production on my own server
> since September, and it is on GitHub now.
>
> **What it covers**
>
> * Thunderbird (desktop and Android/K-9): Mozilla autoconfig over HTTPS, one Let's Encrypt certificate for
>   all `autoconfig.<domain>` names, renewed automatically.
> * Outlook: Autodiscover, both the classic POX and the v2 JSON form.
> * Apple Mail / iOS / macOS: a configuration profile, optionally signed, also as QR code. The user only
>   types the password.
> * Gmail, Samsung Email and other Android apps: a setup page with all values and a QR code.
> * Only mailboxes that actually exist in ISPConfig get an answer. Alias domains, forwards and random
>   addresses get a 404, with rate limiting on top.
>
> **In the ISPConfig panel** you get three pages: the DNS records every mail domain needs, checked live,
> with copy-paste zone-file lines for exactly what is missing or wrong; a preview of what each client
> receives; and an info page with the status of the installation plus a daily compatibility check that
> tells you when an ISPConfig update changed something the extension relies on. Clients and resellers can
> get the module too and only see their own domains.
>
> **How it is built**: a small PHP responder in its own PHP-FPM pool and vhost (nginx or Apache) that talks
> to ISPConfig only through the remote API, with a remote user that may call exactly one read-only function.
> No core files are touched. The installer backs up ISPConfig and the database first, logs every step and
> refuses to leave the web server with a broken config. Multiserver works. Unit, end-to-end (real
> nginx/Apache) and MariaDB tests run on every push, and the code has been through several security
> reviews, which found and fixed real things, so I am not claiming it is perfect, only that it has been
> looked at.
>
> **Tested on** ISPConfig 3.3.3p3 and 3.3.2p1, Debian 13 (nginx and Apache), Ubuntu 24.04, AlmaLinux 10.
> PHP 8.1+.
>
> **Repo**: https://github.com/linuser/ispconfig3-autodiscover (docs in English and German, releases with a
> ready-made package, BSD 3-Clause). It is not in the official ISPConfig extension repository yet, so you
> install it with the included deploy script or by unpacking the package and running `cli.php install`.
>
> Would love feedback from people with Apache or multiserver setups, since my own box is a single nginx
> server. And if it saves you a support call: the thanks belong to the ISPConfig project, a HowtoForge
> subscription or the manual keeps it alive.

## Fehlerbericht an ISPConfig (Entwurf, als Issue auf git.ispconfig.org)

> **Title:** Extension framework (3.3.2p1): install SQL cannot create tables, LOGLEVEL_INFO undefined in server context, include precedence in apply_master_grants()
>
> Found while adding a table with master grants to an extension on a fresh ISPConfig 3.3.2p1 installation
> (autoinstaller, Debian 13). Each of them breaks the documented way (`docs/extensions/sql_files.md`,
> `master_grants.md`). All three are in the 3.3.2p1 release. Update 2026-11-24: all three are fixed in
> 3.3.3 (verified on 3.3.3p2: the install SQL runs with the root credentials from `mysql_clientdb.conf`,
> `LOGLEVEL_INFO` is gone, the include is a statement). Kept here for reference only.
>
> **1. The install SQL runs as a user without CREATE.**
> `extension_installer::exec_sql_file()` runs `install_node.sql` / `install_master.sql` as `$conf['db_user']`.
> `docs/extensions/sql_files.md` says this user "has all privileges on the local ISPConfig database", but
> `install/lib/installer_base.lib.php:468` grants only `SELECT, INSERT, UPDATE, DELETE`. Any `CREATE TABLE`
> (also `CREATE TABLE IF NOT EXISTS` on an existing table) fails with "CREATE command denied", and
> `install_extension()` stops.
>
> **2. `LOGLEVEL_INFO` is not defined in the server context.**
> `server/lib/classes/extension_installer.inc.php` logs with `LOGLEVEL_INFO` in lines 728, 770, 988, 1045
> and 1087; `server/lib/config.inc.php:176-178` defines only `LOGLEVEL_DEBUG`, `LOGLEVEL_WARN` and
> `LOGLEVEL_ERROR`. Result: "Uncaught Error: Undefined constant LOGLEVEL_INFO" after every successful
> install SQL, after migrations and when registering master grants – and also when uninstalling as soon as
> `sys_extension_grant` has a row for the extension.
>
> **3. `include` precedence in `apply_master_grants()`** (line 1044):
> `!include(ISPC_LIB_PATH.'/mysql_clientdb.conf') || $clientdb_user == ''` – `include` is a language
> construct, so PHP includes the value of the whole expression (`include "1"`); the root credentials are
> never read and the grants are never applied directly.
>
> Suggested fixes: grant the ISPConfig database user `CREATE, ALTER, DROP, INDEX` on its own database (or run
> the extension SQL with the root credentials from `mysql_clientdb.conf`), define `LOGLEVEL_INFO` (or use
> `LOGLEVEL_DEBUG`), and include the file on a line of its own before testing `$clientdb_user`.
