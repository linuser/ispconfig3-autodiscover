# Architektur

## Datenfluss

```
Mailprogramm / Browser
  │  HTTPS public_host         (Outlook über SRV, Apple-Profil, Autodiscover v2, Einrichtungsseite /setup)
  │  HTTPS autoconfig.<domain> (Thunderbird, Thunderbird für Android – mit autoconfig_tls)
  │  HTTPS autodiscover.<domain> (Outlook ohne Rückfrage – mit autodiscover_tls)
  │  HTTP  autoconfig.<domain> (nur mit autoconfig_http, Legacy) und ACME-Challenge
  ▼
nginx / Apache  ── vhost 999-/000-ispconfig-autodiscover.vhost
  │  nur die Autodiscover-Pfade, alles andere 404
  ▼
Responder  /var/www/ispconfig-autodiscover/index.php   (eigener PHP-FPM-Pool, Benutzer ispautodiscover)
  │  Cache: /var/lib/ispconfig-autodiscover (0700)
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
| Panel-Seiten | `records.php` (DNS-Einträge), `preview.php` (Vorschau mit QR-Codes), `info.php` (Info), `lib/dns_check.inc.php` | im Panel unter *Autodiscover* |
| QR-Code-Bibliothek | `…/autodiscover/js/qrcode.js` (qrcode-generator 2.0.4, MIT) | vom Panel ausgeliefert, im Browser ausgeführt |
| Zertifikat für `autoconfig.<domain>` | `autodiscover/install/autoconfig_tls.inc.php` | `cli.php certs`, täglich per Cron |
| Signieren der Apple-Profile | `autodiscover/responder/lib/signer.inc.php`, `autodiscover/install/profile_signing.inc.php` | `cli.php signing`, Verlängerung durch acme.sh |
| Responder | `autodiscover/responder/` | Kopie in `/var/www/ispconfig-autodiscover/` |
| vhost-Vorlagen | `autodiscover/nginx/`, `autodiscover/apache/` | `sites-available` + Link in `sites-enabled` |
| Konfigurationsvorlage | `autodiscover/conf/config.sample.php` | `/etc/ispconfig-autodiscover/config.php` |

Der Responder wird nach `/var/www` kopiert statt aus dem Extension-Verzeichnis ausgeführt: das
Extension-Verzeichnis gehört root (von dort läuft `cli.php` per Cron), der Responder läuft als
`ispautodiscover` im eigenen Pool.

## Angelegte Dateien und Einträge

| Was | Eigentümer / Rechte | beim Deinstallieren |
|---|---|---|
| `/usr/local/ispconfig/extensions/autodiscover/` | ispconfig, 0750 | entfernt |
| `/usr/local/ispconfig/interface/web/autodiscover` (Kopie) | ispconfig | entfernt |
| `/var/www/ispconfig-autodiscover/` | root:ispautodiscover, 0750/0640 | entfernt |
| `/var/lib/ispconfig-autodiscover/` (Cache) | ispautodiscover, 0700 | entfernt |
| PHP-FPM-Pool `/etc/php/<version>/fpm/pool.d/ispconfig-autodiscover.conf` | root, 0644 | entfernt (auch beim Deaktivieren) |
| Systembenutzer `ispautodiscover` (ohne Shell/Home) | | entfernt |
| vhost in `sites-available`/`sites-enabled` | root | entfernt |
| `/etc/ispconfig-autodiscover/config.php` | root:ispautodiscover, 0640 | **bleibt** |
| `/etc/ispconfig-autodiscover/public.json` (öffentlicher Host, Mail-Hostnamen, Ports, Zertifikatsstatus – für die Panel-Seiten, die `config.php` nicht lesen dürfen) | root, 0644 | **bleibt** |
| `/etc/ispconfig-autodiscover/ssl/` (Zertifikate für eigenen `public_host` und `autoconfig.<domain>`) | root, 0700 | **bleibt** |
| `/etc/ispconfig-autodiscover/signing/` (Zertifikat und Schlüssel zum Signieren der Apple-Profile) | root:ispautodiscover, 0750/0640 | **bleibt** |
| `/etc/cron.d/ispconfig-autodiscover` (täglich `check`, mit `autoconfig_tls` auch `certs`, über den Wrapper) | root, 0644 | entfernt (auch beim Deaktivieren) |
| `/usr/local/sbin/ispconfig-autodiscover` (Wrapper: führt `cli.php` als root nur aus, solange alle Extension-Dateien root gehören und für niemanden sonst schreibbar sind) | root, 0755 | entfernt (auch beim Deaktivieren) |
| `/usr/local/ispconfig/extensions/autodiscover/` (Extension-Code, von dort läuft `cli.php` als root) | root:root, 0750/0640 wie bei ISPConfigs eigenem Installer; `enable` setzt es zurück | vom Framework entfernt |
| `/etc/ispconfig-autodiscover/check.json` (Ergebnis des Kompatibilitätschecks für die Info-Seite) | root, 0644 | mit dem Verzeichnis entfernt |
| `/etc/ispconfig-autodiscover/.denylist.lock` (Sperre, damit zwei `enable`-Läufe die Deny-Liste nicht gleichzeitig schreiben) | root, 0600 | mit dem Verzeichnis entfernt |
| `/var/backups/ispconfig-autodiscover/`, `/var/log/ispconfig-autodiscover.log` | root, 0700/0600 | bleiben (auch nach `purge`) |
| `/etc/logrotate.d/ispconfig-autodiscover` | root, 0644 | entfernt beim Deinstallieren |
| Einträge in acme.sh (`/root/.acme.sh`) für die Zertifikate | root | **bleiben** (`acme.sh --remove -d …`) |
| Remote-User `autodiscover` (Tabelle `remote_user`) | | **bleibt** |

## Genutzte ISPConfig-Tabellen

Eigene Tabellen gibt es nicht, am Schema wird nichts geändert.

| Tabelle | Spalten | Zugriff | wo |
|---|---|---|---|
| `mail_domain` | `domain`, `server_id`, `active` | lesen | API-Funktion, Panel-Seite |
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
| SRV für Outlook, `autoconfig` über HTTPS für Thunderbird | `autoconfig_tls` holt ein Sammelzertifikat für alle `autoconfig.<domain>`; HTTP nur als Legacy-Schalter, weil auf dem Netzweg manipulierbar. Mit `autodiscover_tls` kommt `autodiscover.<domain>` in dasselbe Zertifikat und Outlook bleibt per CNAME auf dem Kundennamen, ohne die Rückfrage, die der SRV-Umweg auslöst. |
| Optional ein Sammelzertifikat für alle `autoconfig.<domain>` | Thunderbird für Android übernimmt Einstellungen laut Quellcode nur per HTTPS (oder DNSSEC-signiertem MX) als verifiziert. Nur Namen, die auf den Server zeigen; neu ausgestellt nur bei Änderungen. |
| Nur Postfächer, die es gibt | Nichts wird für Adressen erzeugt, die noch nicht angelegt sind. Anfragen ohne Adresse bekommen die Domain-Einstellungen. |
| Cache nur für Anfragen ohne Adresse | Adressen brauchen die Postfach-Prüfung; der Cache bleibt auf die Zahl der Maildomains begrenzt. |
| Einrichtungsseite statt „Android-Profil“ | Android kennt kein Gegenstück zum Apple-Konfigurationsprofil; Gmail/Samsung haben keine offene Autoconfig. |
| Apple-Profile mit eigenem Signier-Zertifikat | iOS zeigt „Überprüft“; der Responder braucht den Schlüssel, deshalb nicht der TLS-Schlüssel des vhosts, sondern ein zweites Let's-Encrypt-Zertifikat (RSA) für denselben Namen. |
| Hinweisseite statt Profil für andere Browser auf iOS | iOS installiert Profile nur aus Safari; `x-safari-https://` öffnet ab iOS 17 direkt Safari. |
| Kein Passwort im Profil oder QR-Code | ISPConfig kennt nur Hashes; ein Profil mit Passwort wäre ein Zugangsschlüssel zum Postfach. |
| QR-Codes im Browser mit mitgelieferter Bibliothek | Keine externen Dienste, die Panel-CSP erlaubt nur Skripte vom eigenen Server. |
| nginx: Datei `999-…`, Apache: `000-…` | nginx wählt unabhängig von der Reihenfolge, die Extension soll dort nicht Standard-vhost werden; Apache nimmt den ersten Treffer, die Extension muss vor Websites mit `*.domain` stehen. |
| Eigene `cli.php` statt `ispc extension` | `ispc` akzeptiert nur Extensions aus dem offiziellen Repository. |
