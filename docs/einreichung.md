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
| Apache mit mod_fcgid (Rückfall ohne eigenen Pool) | ✔ echte ISPConfig-Installation |
| Kompatibilität zu künftigen ISPConfig-Versionen | ✔ `cli.php check` prüft Version, Tabellen, Remote-API und Framework vor jeder Installation und täglich; neuere ISPConfig-Versionen warnen statt zu stoppen |
| Distributionen | ✔ Debian 13, Ubuntu 24.04, AlmaLinux 10 (jeweils ISPConfig 3.3.2p1) |
| Abgrenzung zum Core | ISPConfig bringt unter `interface/web/mail/autoconfig/` nur eine statische Outlook-Antwort auf dem Panel-Port mit (ohne Postfach-Prüfung, ohne Thunderbird/Apple); die Extension ersetzt oder ändert sie nicht |
| **Multiserver** (Responder auf Server ohne Master-DB) | ✔ Zugangsdaten automatisch über den Master (eigener Remote-User je Server, nur dessen IPs); getestet mit Master (Apache) und Slave (nginx) |
| Sprachen | de, en (Fallback en); Einrichtungsseite nach Browsersprache |
| Zertifikate für Kundendomains nur auf Wunsch | ✔ `autoconfig_tls` standardmäßig aus |
| Signieren der Apple-Profile nur auf Wunsch | ✔ `profile_signing` standardmäßig aus |
| Öffentlicher Quellcode-Link für den Repository-Eintrag (`link`) | ✘ offen – Repo liegt privat auf dem eigenen GitLab, Historie ist bereinigt; vor der Anfrage öffentlich machen |

## Fehler im Extension-Framework (ISPConfig 3.3.2p1)

Beim Multiserver-Test gefunden, an ISPConfig zu melden. Die Extension umgeht sie (keine
`install_master.sql`, keine `master_grants.list`; Tabelle und Rechte legt `enable()` auf dem Master
selbst mit den Root-Zugangsdaten aus `mysql_clientdb.conf` an, siehe `install/provision.inc.php`).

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
> ich habe für ISPConfig 3.3 eine Extension entwickelt, die Mailprogramme für alle Postfächer automatisch
> einrichtet: Thunderbird und Thunderbird für Android (Mozilla Autoconfig), Outlook (Autodiscover inkl. v2)
> und Apple Mail (Konfigurationsprofil, auch als QR-Code – der Benutzer gibt nur noch sein Passwort ein).
> Für Gmail, Samsung E-Mail und andere Apps gibt es eine Einrichtungsseite mit allen Werten.
> Im Panel gibt es eine Seite, die pro Maildomain die nötigen DNS-Einträge live prüft (zeigen sie auf
> diesen Server?) und die fehlenden im Zonendatei-Format zum Kopieren anbietet, eine Vorschau der
> Client-Antworten und eine Info-Seite. Optional holt die Extension ein Let's-Encrypt-Zertifikat für alle
> `autoconfig.<domain>` und hält es aktuell, und sie signiert die Apple-Profile („Überprüft“ auf iOS).
>
> Umsetzung:
> - Paket nach `docs/extensions` (Installer-Klasse, `file.list`), keine Änderungen am Core, keine eigenen
>   Tabellen; läuft über `install_extension()`.
> - Eigene, rein lesende Remote-API-Funktion `autodiscover_lookup` für einen Remote-User, der nur diese
>   Funktion und nur von localhost aufrufen darf.
> - Öffentlicher Responder als eigener vhost (nginx und Apache), PHP in einem eigenen PHP-FPM-Pool, PHP 8.1+.
> - Codestil nach `CONTRIBUTING.md`, Lizenz BSD 3-Clause.
> - Unit- und End-to-End-Tests (nginx, Apache); produktiv im Einsatz auf ISPConfig 3.3.2p1 / Debian 13 / nginx, getestet auf einer ISPConfig-Installation mit Apache.
>
> Ich würde die Extension gern über das offizielle Repository anbieten, kostenlos und ohne
> Einschränkungen. Welche Voraussetzungen gibt es dafür, wie läuft die Prüfung ab, und kann ich einen
> Entwicklerschlüssel (`devkey`) für Tests bekommen? Paket, Metadaten und Quellcode stelle ich gern bereit.
>
> Viele Grüße
> Alexander Fox
> https://www.planetfox.biz
