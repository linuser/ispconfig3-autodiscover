# ispconfig3-autodiscover

Extension für **ISPConfig 3.3**, mit der sich Mailprogramme für alle in ISPConfig angelegten Maildomains
automatisch einrichten: der Benutzer gibt nur Adresse und Passwort ein.

| Client | Verfahren |
|---|---|
| Thunderbird (und alle Clients mit Mozilla-Autoconfig) | `autoconfig.<domain>/mail/config-v1.1.xml` |
| Outlook (Desktop, klassisch) | Autodiscover POX über SRV-Record `_autodiscover._tcp.<domain>` |
| Outlook (neu, Microsoft 365) | Autodiscover v2 (`autodiscover.json`), verweist auf POX – **wird von aktuellen Versionen für IMAP-Konten meist ignoriert**, dort manuell einrichten (Werte im Panel unter *Info*) |
| Apple Mail / iOS / macOS | Konfigurationsprofil `email.mobileconfig` |
| Thunderbird für Android (K-9) | Autoconfig über `autoconfig.<domain>` |
| Gmail, Samsung E-Mail u. a. (Android) | Einrichtungsseite `https://<public_host>/setup?email=…` zum Weitergeben (Android hat kein Konfigurationsprofil) |

- funktioniert mit **nginx und Apache**, Single- und Multiserver; braucht **PHP 8.1+**
- Lizenz: BSD 3-Clause (wie ISPConfig), siehe [LICENSE](LICENSE); mitgeliefert: qrcode-generator (MIT)
- liest Maildomains, Alias-Domains und Mailserver direkt aus ISPConfig, keine doppelte Pflege
- **ein** Zertifikat genügt (der Server-Hostname mit dem Panel-Zertifikat), kein Zertifikat pro Kundendomain;
  optional ein automatisch gepflegtes Let's-Encrypt-Zertifikat für alle `autoconfig.<domain>` (HTTPS)
- Apple-Profil und Android-Einrichtungsseite auch als **QR-Code**: scannen, nur noch Passwort eingeben
- Panel-Seite *Autodiscover* prüft pro Maildomain die DNS-Einträge live und liefert die fehlenden zum
  Kopieren (Zonendatei-Format, z. B. für den Hetzner DNS Robot), mit Suche, Statusfilter und Sortierung

## Schnellstart

```sh
tools/deploy.sh root@server.example.com
```

Danach im Panel *System → ISPConfig Benutzer → admin* das Modul **autodiscover** aktivieren, neu anmelden,
unter *Autodiscover* die angezeigten DNS-Einträge beim DNS-Anbieter anlegen. Details: [Installation](docs/installation.md).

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
| [Einreichung](docs/einreichung.md) | Aufnahme ins ISPConfig-Extension-Repository: Stand, Checkliste, Anfrage |

## Status

Version 0.4.0 – seit 2026-09-23 im Einsatz auf `server.hoster.tld` (ISPConfig 3.3.2p1, nginx, Debian 13),
öffentlicher Host `autodiscover.hoster.tld` mit eigenem Let's-Encrypt-Zertifikat.

| Bereich | getestet |
|---|---|
| Responder (alle Clients, Sicherheitsverhalten) | Unit-Tests |
| Apache-Vorlage mit PHP-FPM | E2E mit echtem Apache (macOS) |
| nginx-Vorlage | E2E mit echtem nginx 1.26 (Debian 13), isoliert auf einem ISPConfig-Server |
| Remote-API-Funktion | Unit-Tests gegen nachgebaute ISPConfig-Klassen |
| Installer, `cli.php`, Remote-API-Funktion im echten ISPConfig | live auf server.hoster.tld (nginx) |
| Panel-Seiten DNS-Einträge, Vorschau, Info | im Panel auf server.hoster.tld benutzt |
| Installer mit Apache | **nur Code-Review** |
| Apache mit mod_fcgid | **nur Code-Review** |

Auf Apache-Servern vor dem produktiven Einsatz auf einer Test-Installation ausprobieren.
