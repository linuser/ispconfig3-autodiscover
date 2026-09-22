# ispconfig3-autodiscover

ISPConfig-3.3-Extension für die automatische Einrichtung von Mailprogrammen:

| Client | Endpunkt |
|---|---|
| Thunderbird | `GET /mail/config-v1.1.xml`, `GET /.well-known/autoconfig/mail/config-v1.1.xml` |
| Outlook (klassisch) | `POST /autodiscover/autodiscover.xml` |
| Outlook (neu, v2) | `GET /autodiscover/autodiscover.json?Protocol=AutodiscoverV1` → verweist auf v1 |
| Apple Mail / iOS | `GET /email.mobileconfig?email=…` |

## Aufbau

```
autodiscover/                      Extension-Paket (→ /usr/local/ispconfig/extensions/autodiscover)
  install/installer.php            enable/disable/uninstall-Hooks des Extension-Frameworks
  install/file.list                verlinkt das Panel-Modul nach interface/web/autodiscover
  interface/web/autodiscover/      Panel-Modul
    lib/classes/remote.d/          Remote-API-Funktion autodiscover_lookup (nur lesend)
    records.php                    Übersicht der benötigten DNS-Einträge mit Live-Prüfung
  responder/                       öffentlicher Endpunkt (→ /var/www/ispconfig-autodiscover)
  nginx/autodiscover.vhost.master  vhost-Vorlage
  conf/config.sample.php           → /etc/ispconfig-autodiscover/config.php
tests/run.php                      Tests für den Responder (php tests/run.php)
tools/deploy.sh                    Paket auf einen Server kopieren und aktivieren
```

**Datenfluss:** Client → nginx (`autoconfig.*`, `autodiscover.*`, `public_host`) → Responder (FPM-Pool `apps`)
→ ISPConfig Remote JSON API `autodiscover_lookup` → `mail_domain` / `mail_forwarding` (Alias-Domains) / `mail_user` (eigene Login-Namen)
→ Hostname des zuständigen Mailservers aus der Serverkonfiguration.

Der Remote-User `autodiscover` darf nur `autodiscover_lookup` und nur von `127.0.0.1`/`::1` aus aufrufen.
Der Installer legt ihn beim ersten Aktivieren mit einem zufälligen Passwort an.

## Installation

Die Extension ist nicht im offiziellen Repository, deshalb wird sie direkt ins Extension-Verzeichnis kopiert
und mit `ispc extension enable` aktiviert:

```sh
tools/deploy.sh root@server.example.com
```

Danach im Panel unter *System → CP-Benutzer → admin* das Modul **autodiscover** aktivieren
und neu anmelden. Unter *Autodiscover* stehen dann die DNS-Einträge für jede Maildomain.

## DNS pro Maildomain

```
_autodiscover._tcp.kunde.de.  SRV   0 0 443 <public_host>.
autoconfig.kunde.de.          CNAME <public_host>.
_imaps._tcp.kunde.de.         SRV   0 1 993 <mailserver>.
_submissions._tcp.kunde.de.   SRV   0 1 465 <mailserver>.
_submission._tcp.kunde.de.    SRV   0 1 587 <mailserver>.
```

Für `public_host` reicht damit **ein** Zertifikat. Standard ist der Hostname des Servers mit dem Zertifikat des Panels.

## Einschränkungen / offen

- Nur nginx (Apache-Vorlage fehlt noch).
- Ein Website-vhost mit `*.kunde.de` als Auto-Subdomain fängt `autoconfig.kunde.de` vor der Regex der Extension ab.
- Wird die Extension nicht über das offizielle Repository installiert, erscheint sie nicht unter *System → Extension Installer*.
  Deshalb wird sie direkt per CLI aktiviert.
- DNS-Automatik (z. B. Hetzner-DNS-API) ist noch nicht umgesetzt.
