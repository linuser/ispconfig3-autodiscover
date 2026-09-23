# Architektur

## Datenfluss

```
Mailprogramm
  │  HTTPS public_host        (Outlook über SRV, Apple, Autodiscover v2)
  │  HTTP  autoconfig.<domain> (Thunderbird)
  ▼
nginx / Apache  ── vhost 999-/000-ispconfig-autodiscover.vhost
  │  nur die Autodiscover-Pfade, alles andere 404
  ▼
Responder  /var/www/ispconfig-autodiscover/index.php   (PHP als ispapps)
  │  Cache: APCu oder /var/lib/ispconfig-autodiscover
  │  HTTPS 127.0.0.1:8080, Zertifikat gegen Hostnamen geprüft
  ▼
ISPConfig Remote JSON API  /remote/json.php
  │  login (Session wird wiederverwendet)
  │  autodiscover_lookup(email)   ← Funktion dieser Extension
  ▼
ISPConfig-Datenbank (nur lesend)
```

Der Responder kennt keine Datenbank, nur die API. Die API-Funktion ist die einzige Stelle, die
ISPConfig-Tabellen liest.

## Komponenten

| Teil | Pfad im Repo | auf dem Server |
|---|---|---|
| Extension-Paket | `autodiscover/` | `/usr/local/ispconfig/extensions/autodiscover/` |
| Installer (enable/disable/uninstall) | `autodiscover/install/installer.php` | aufgerufen von `cli.php` oder dem Extension-Framework |
| Kommandozeile | `autodiscover/install/cli.php` | |
| Panel-Modul | `autodiscover/interface/web/autodiscover/` | Kopie in `/usr/local/ispconfig/interface/web/autodiscover` |
| Remote-API-Funktion | `…/lib/classes/remote.d/autodiscover.inc.php` | wird von ISPConfig automatisch geladen |
| Panel-Seiten | `records.php` (DNS-Einträge), `preview.php` (Vorschau), `info.php` (Info), `lib/dns_check.inc.php` | im Panel unter *Autodiscover* |
| Responder | `autodiscover/responder/` | Kopie in `/var/www/ispconfig-autodiscover/` |
| vhost-Vorlagen | `autodiscover/nginx/`, `autodiscover/apache/` | `sites-available` + Link in `sites-enabled` |
| Konfigurationsvorlage | `autodiscover/conf/config.sample.php` | `/etc/ispconfig-autodiscover/config.php` |

Der Responder wird nach `/var/www` kopiert statt aus dem Extension-Verzeichnis ausgeführt, weil dieses nur
für den Benutzer `ispconfig` lesbar ist, der Responder aber als `ispapps` läuft.

## Angelegte Dateien und Einträge

| Was | Eigentümer / Rechte | beim Deinstallieren |
|---|---|---|
| `/usr/local/ispconfig/extensions/autodiscover/` | ispconfig, 0750 | entfernt |
| `/usr/local/ispconfig/interface/web/autodiscover` (Kopie) | ispconfig | entfernt |
| `/var/www/ispconfig-autodiscover/` | root:ispapps, 0750/0640 | entfernt |
| `/var/lib/ispconfig-autodiscover/` (Cache) | ispapps, 0700 | entfernt |
| vhost in `sites-available`/`sites-enabled` | root | entfernt |
| `/etc/ispconfig-autodiscover/config.php` | root:ispapps, 0640 | **bleibt** |
| `/etc/ispconfig-autodiscover/public_host` (für die Panel-Seite) | root, 0644 | **bleibt** |
| Remote-User `autodiscover` (Tabelle `remote_user`) | | **bleibt** |

## Genutzte ISPConfig-Tabellen

Eigene Tabellen gibt es nicht, am Schema wird nichts geändert.

| Tabelle | Spalten | Zugriff | wo |
|---|---|---|---|
| `mail_domain` | `domain`, `server_id`, `active` | lesen | API-Funktion, Panel-Seite |
| `mail_forwarding` | `source`, `destination`, `type = 'aliasdomain'`, `active` | lesen | API-Funktion, Panel-Seite |
| `mail_user` | `email`, `login`, Anzahl pro Domain | lesen | API-Funktion, Panel-Seite |
| `server` | `server_name`, `config` (über `getconf`) | lesen | API-Funktion, Panel-Seite, Installer |
| `remote_user` | alle | schreiben (einmalig) | Installer |

Indirekt über ISPConfig-Frameworks: `remote_session`, `attempts_login` (API-Login),
`monitor_data` (Extension-Liste).

## Entscheidungen

| Entscheidung | Grund |
|---|---|
| Eigene API-Funktion statt `mail_domain_get`/`mail_user_get` | Die Core-Funktionsgruppen erlauben auch Anlegen und Löschen. Der öffentliche Responder soll nur lesen können. |
| Responder über die API statt direkt auf die Datenbank | Keine DB-Zugangsdaten im öffentlichen Teil; funktioniert auch auf Servern ohne Master-Datenbank. |
| SRV für Outlook, `autoconfig` über HTTP für Thunderbird | Ein Zertifikat für alle Kundendomains. |
| Nur bekannte Domains im Cache | Cache kann nicht von außen aufgebläht werden. |
| nginx: Datei `999-…`, Apache: `000-…` | nginx wählt unabhängig von der Reihenfolge, die Extension soll dort nicht Standard-vhost werden; Apache nimmt den ersten Treffer, die Extension muss vor Websites mit `*.domain` stehen. |
| Eigene `cli.php` statt `ispc extension` | `ispc` akzeptiert nur Extensions aus dem offiziellen Repository. |
