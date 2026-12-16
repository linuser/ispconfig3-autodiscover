# ispconfig3-autodiscover

*English: [README.md](README.md), [docs/installation.en.md](docs/installation.en.md)*

Extension für **ISPConfig 3.3**, mit der sich Mailprogramme für alle in ISPConfig angelegten Maildomains
automatisch einrichten: der Benutzer gibt nur Adresse und Passwort ein.

| Client | Verfahren |
|---|---|
| Thunderbird (und alle Clients mit Mozilla-Autoconfig) | `autoconfig.<domain>/mail/config-v1.1.xml` |
| Outlook (Desktop, klassisch) | Autodiscover POX über SRV-Record `_autodiscover._tcp.<domain>` oder, mit `autodiscover_tls`, auf `autodiscover.<domain>` per CNAME (ohne die „Allow this website“-Rückfrage) |
| Outlook (neu, Microsoft 365) | Autodiscover v2 (`autodiscover.json`), verweist auf POX – **wird von aktuellen Versionen für IMAP-Konten meist ignoriert**, dort manuell einrichten (Werte im Panel unter *Info*) |
| Apple Mail / iOS / macOS | Konfigurationsprofil `email.mobileconfig`, optional signiert; andere Browser auf iPhone/iPad bekommen einen Hinweis „In Safari öffnen“ |
| Thunderbird für Android (K-9) | Autoconfig über `autoconfig.<domain>` |
| Gmail, Samsung E-Mail u. a. (Android) | Einrichtungsseite `https://<public_host>/setup?email=…` zum Weitergeben (Android hat kein Konfigurationsprofil) |

- funktioniert mit **nginx und Apache**, Single- und Multiserver (Zugangsdaten für weitere Server richtet der Master ein); braucht **PHP 8.1+**
- sichert vor Installation, Deinstallation und Entfernen ISPConfig und seine Datenbank und protokolliert jeden
  Schritt in `/var/log/ispconfig-autodiscover.log`
- **Kompatibilitätscheck** (`cli.php check`, vor jeder Installation und täglich): passt ISPConfig nach einem
  Update noch zu dem, worauf die Extension angewiesen ist? Ergebnis auf der Info-Seite
- Lizenz: BSD 3-Clause (wie ISPConfig), siehe [LICENSE](LICENSE); mitgeliefert: qrcode-generator (MIT)
- liest Maildomains, Postfächer und Mailserver direkt aus ISPConfig, keine doppelte Pflege
- **ein** Zertifikat genügt (der Server-Hostname mit dem Panel-Zertifikat), kein Zertifikat pro Kundendomain;
  optional ein automatisch gepflegtes Let's-Encrypt-Zertifikat für alle `autoconfig.<domain>` (HTTPS)
- Apple-Profil und Android-Einrichtungsseite auch als **QR-Code**: scannen, nur noch Passwort eingeben;
  Apple-Profile optional **signiert** („Überprüft“ statt „Nicht signiert“)
- nur für Postfächer, die es gibt – für nicht angelegte Adressen wird nichts erzeugt; **Rate-Limiting** je
  Client-Adresse bremst das Durchprobieren von Adressen
- Panel: *DNS-Einträge* prüft pro Maildomain live, ob die Einträge auf den Server zeigen, und liefert die
  fehlenden zum Kopieren (Zonendatei-Format, z. B. für den Hetzner DNS Robot), mit Suche, Filter und
  Sortierung; *Vorschau* zeigt, was ein Client bekommt, mit QR-Code und Link zum Weitergeben; *Info* zeigt
  Status, Zertifikat, Werte für die manuelle Einrichtung und im Multiserver-Setup den Stand der anderen Server
- optional auch für **Kunden und Wiederverkäufer** – nur mit ihren eigenen Maildomains (`cli.php client-access on`)

## Danke

Danke nicht mir – danke dem **ISPConfig-Projekt**. ISPConfig ist kostenlos; unterstütze seine Entwicklung
mit einem [HowtoForge-Abo](https://www.howtoforge.com/subscription) oder dem Kauf des [ISPConfig-Handbuchs](https://www.ispconfig.org/documentation/user-manual/).

## Schnellstart

```sh
tools/deploy.sh root@server.example.com
```

Entfernen: `tools/remove.sh root@server.example.com` (zeigt vorher, was entfernt wird).

Danach im Panel *System → ISPConfig Benutzer → admin* das Modul **autodiscover** aktivieren, neu anmelden,
unter *Autodiscover* die angezeigten DNS-Einträge beim DNS-Anbieter anlegen. Details: [Installation](docs/installation.md).

## Panel

![DNS-Einträge je Maildomain mit Live-Status und Zonenzeilen zum Kopieren](docs/images/panel-dns.png)

Die Seite *DNS-Einträge* prüft alle Einträge jeder Maildomain live, markiert richtige, fehlende und
woandershin zeigende Einträge und liefert die fehlenden als Zonenzeilen zum Kopieren.

## Dokumentation

| | |
|---|---|
| [Installation](docs/installation.md) | Voraussetzungen, Deploy, Aktivieren, Multiserver |
| [DNS](docs/dns.md) | Welche Einträge pro Maildomain nötig sind und warum |
| [Konfiguration](docs/konfiguration.md) | Alle Optionen in `/etc/ispconfig-autodiscover/config.php`, eigener Hostname/Zertifikat |
| [Betrieb](docs/betrieb.md) | Testen mit curl, Logs, Fehlersuche, Update, Deaktivieren, Deinstallation |
| [Architektur](docs/architektur.md) | Aufbau, Datenfluss, angelegte Dateien, genutzte ISPConfig-Tabellen |
| [Sicherheit](docs/sicherheit.md) | Bedrohungsmodell und Schutzmaßnahmen |
| [Entwicklung](docs/entwicklung.md) | Projektstruktur, Codestil, Tests, Paket bauen |
| [Changelog](CHANGELOG.md) | Änderungen je Version seit dem Produktivbetrieb |
| [Einreichung](docs/einreichung.md) | Aufnahme ins ISPConfig-Extension-Repository: Stand, Checkliste, Anfrage |

## Status

Version 0.18.0 – seit 2026-09-23 im Einsatz auf einem ISPConfig-3.3.3p2-Server (nginx, Debian 13),
eigener öffentlicher Host mit Let's-Encrypt-Zertifikat, HTTPS für `autoconfig.<domain>` eingeschaltet.

| Bereich | getestet |
|---|---|
| Responder (alle Clients, Einrichtungsseite, Sicherheitsverhalten) | Unit-Tests |
| Remote-API-Funktion, DNS-Auswertung, Zertifikatslogik, Installer-Hilfsfunktionen | Unit-Tests (gegen nachgebaute ISPConfig-Klassen) |
| nginx-Vorlage inkl. HTTPS für `autoconfig.<domain>` | E2E mit echtem nginx 1.26 (Debian 13) und produktiv |
| Apache-Vorlage mit PHP-FPM inkl. HTTPS für `autoconfig.<domain>` | E2E mit echtem Apache (macOS) |
| Installer, `cli.php` (inkl. `certs`), Remote-API im echten ISPConfig | produktiv (nginx) |
| Panel-Seiten DNS-Einträge, Vorschau (QR-Codes), Info | Rendering-Tests gegen einen ISPConfig-Nachbau (Template-Variablen, Sprachschlüssel, Warnungen); im Panel benutzt; QR-Codes mit unabhängigem Decoder geprüft |
| Multiserver-View (jeder Server sieht nur seine Zeile) | E2E gegen echte MariaDB in der CI |
| Widerruf von Zertifikaten (CRL-Signatur, Next Update, Kette) | Unit-Tests mit eigener Test-CA (`openssl ca`) |
| Installer, Clients, Panel-Seiten, Signieren, `autoconfig`-HTTPS und `purge` mit Apache in echtem ISPConfig | ✔ Test-Installation ISPConfig 3.3.2p1 / Debian 13 / Apache (Autoinstaller, selbstsigniertes Panel-Zertifikat), eigener Pool und Rückfall auf mod_fcgid |
| Ubuntu 24.04 (Apache, PHP 8.3) und AlmaLinux 10 (Apache, PHP 8.3, eigener Pool in `/etc/php-fpm.d`) | ✔ Test-Installationen ISPConfig 3.3.2p1: alle Clients, Panel-Seiten, Sicherung, Log, `purge`; AlmaLinux mit eigenem `public_host` (siehe [Installation](docs/installation.md)) |
| Multiserver: Master (Apache) + Slave (nginx), Zugangsdaten automatisch, Responder auf dem Slave mit Daten vom Master | ✔ zwei Test-Installationen ISPConfig 3.3.2p1 / Debian 13 |
| Unit-, Rendering-, E2E- (nginx, Apache) und MariaDB-Tests bei jedem Push | ✔ GitLab-CI in `debian:trixie-slim` |
| Apple-Profil per QR-Code auf einem echten iPhone | ✔ Import funktioniert |
| Signierte Apple-Profile | ✔ macOS `security cms`: GoodSignature, Kette bis zur System-CA gültig |
| Hinweisseite für Firefox/Chrome auf iOS | nur mit nachgeahmter Browser-Kennung getestet |
| Thunderbird für Android / K-9 Mail auf einem echten Gerät | ✔ von einem Nutzer bestätigt: Adresse eingeben, Einstellungen kommen automatisch |

Let's Encrypt (`certs`, `signing`) auf Apache nur mit lokalen Zertifikaten getestet (Test-Installation ohne öffentliches DNS).
