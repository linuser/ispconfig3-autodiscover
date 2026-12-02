# Entwicklung

## Struktur

```
autodiscover/                      Extension-Paket
  version                          Versionsnummer
  install/installer.php            Klasse autodiscover_installer (enable/disable/uninstall)
  install/cli.php                  Kommandozeile install|enable|disable|uninstall|status|check|certs|signing|purge|client-access
  install/check.inc.php            Kompatibilitätscheck (Version, Tabellen, Framework, Pool, Zertifikate, CRL, Deny-Liste)
  install/lecleanup.inc.php        ISPConfig-Zertifikatsbereinigung: Deny-Liste schreiben, CRL prüfen
  install/backup.inc.php           Sicherung von ISPConfig und Datenbank vor install/uninstall
  install/journal.inc.php          Protokoll /var/log/ispconfig-autodiscover.log
  install/autoconfig_tls.inc.php   Zertifikat für autoconfig.<domain> (Namen, DNS-Prüfung, acme.sh, vhost-Block)
  install/profile_signing.inc.php  Zertifikat zum Signieren der Apple-Profile (acme.sh, RSA)
  install/remove.inc.php           vollständiges Entfernen (cli.php purge): Plan und Ausführung
  install/acme.inc.php             Eigentum von acme.sh-Einträgen (nur eigene anfassen)
  install/provision.inc.php        Multiserver: API-Zugangsdaten vom Master für die anderen Server
  install/provision.sql            Tabelle autodiscover_provision und View autodiscover_provision_own (legt der Installer auf dem Master an)
  install/file.list                Dateien, die das Framework ins ISPConfig-Verzeichnis kopiert
  interface/web/autodiscover/      Panel-Modul: records.php (DNS-Einträge), preview.php (Vorschau), info.php (Info), Sprachdateien
    js/qrcode.js                   qrcode-generator 2.0.4 (MIT), QR-Codes in der Vorschau
    lib/about.conf.php             Autor, Website, Lizenz für die Info-Seite
    lib/page.inc.php               gemeinsame Teile der Panel-Seiten (Zugriff, Scoping, curl, Profil entpacken)
    lib/servers.inc.php            Multiserver-Status für die Info-Seite
    lib/module.conf.php            Modul-Definition für das Panel-Menü
    lib/dns_check.inc.php          Auswertung der DNS-Einträge (ok / zeigt woandershin / fehlt), ohne DNS testbar
    lib/classes/remote.d/          Remote-API-Funktion autodiscover_lookup
    lib/remote.conf.php            Funktionsgruppe "Autodiscover functions" für die Remote-User-Maske
  responder/                       öffentlicher Endpunkt
    index.php                      Front-Controller
    lib/responder.inc.php          Routing, XML/Plist für die Clients, Einrichtungsseite /setup (AutodiscoverResponder)
    lib/lookup.inc.php             API-Client, Cache (AutodiscoverStore, AutodiscoverCachedLookup)
    lib/ratelimit.inc.php          Rate-Limiting je Client-Adresse (AutodiscoverRateLimit)
    lib/signer.inc.php             Signieren der Apple-Profile (AutodiscoverSigner, CMS/DER)
  nginx/, apache/                  vhost-Vorlagen
  conf/config.sample.php           Vorlage für /etc/ispconfig-autodiscover/config.php
tests/
  run.php                          Unit-Tests, inkl. gerenderter Panel-Seiten gegen einen ISPConfig-Nachbau
  render.php                       lädt eine Panel-Seite gegen den Nachbau, meldet gesetzte Template-Variablen und Warnungen
  stubs/ispconfig.php              Nachbau von remoting, $app->db und getconf
  e2e/common.sh                    gemeinsame E2E-Teile und Checks
  e2e/apache.sh, e2e/nginx.sh      E2E mit echtem Webserver
  e2e/mock-api.php                 Attrappe der ISPConfig JSON-API
  e2e/provision-view.sh            Multiserver-View gegen eine echte MariaDB (CI-Service)
.gitlab-ci.yml                     Unit- und E2E-Tests auf Debian 13 bei jedem Push
tools/deploy.sh                    Extension auf einen Server kopieren und installieren
tools/remove.sh                    Extension von einem Server entfernen (alles oder nur deinstallieren)
tools/build-package.sh             Paket für das ISPConfig-Repository bauen (dist/: .pkg, .sha256, .json)
```

## Tests

Unit-Tests (nur PHP ≥ 8.1 und das `openssl`-Kommando nötig; rund 260 Prüfungen):

```sh
php tests/run.php
```

Darin enthalten: die drei Panel-Seiten werden über `tests/render.php` gegen einen Nachbau von ISPConfig
gerendert (jede Seite in einem eigenen Prozess, Admin und Kunde, GET und POST, alle vier Client-Vorschauen).
Geprüft wird, dass keine Warnung oder Fatal auftritt, jede Template-Variable gesetzt wird oder ein
Sprachschlüssel ist, Loop-Zeilen alle Namen des Templates tragen und `de_*.lng` und `en_*.lng` dieselben
Schlüssel haben. Die Seiten lesen ihr Konfigurationsverzeichnis dafür aus `AUTODISCOVER_CONF_DIR`, der
Responder seine `config.php` aus `AUTODISCOVER_CONFIG`; ISPConfig selbst wird dabei nicht gebraucht und nicht
angefasst. Außerdem baut die Suite mit `openssl ca` eine kleine CA samt CRL, um die Widerrufsprüfung
(Signatur, Next Update, Kette Root → Intermediate) mit echten Daten zu testen.

End-to-End: Webserver → php-fpm → Responder → API-Attrappe. Die Tests starten eigene Instanzen nur auf
`127.0.0.1` (Ports 18080, 18443, 18099) in einem Temp-Verzeichnis und räumen danach auf; ein laufender
System-Webserver wird nicht angefasst.

```sh
tests/e2e/apache.sh                                  # macOS: httpd aus dem System, php-fpm aus Homebrew
PHP=php8.4 PHP_FPM=php-fpm8.4 sh tests/e2e/nginx.sh  # Debian mit nginx
```

Läuft der Test als root, laufen php-fpm als `nobody` und die nginx- bzw. Apache-Worker als `www-data`.
Die E2E-Konfiguration schaltet `autoconfig_http` ein, damit die Port-80-Prüfungen greifen; ein eigener
Durchlauf (`default_http_check`) prüft danach den Produktionsstandard (403 vom Responder) und wartet dabei
auf die Opcache-Revalidierung.

Die Multiserver-View braucht eine echte MariaDB (`tests/e2e/provision-view.sh`, in der CI als Service;
lokal nur gegen einen Wegwerf-Server: `DB_HOST=127.0.0.1 E2E_DESTRUCTIVE=1`). Sie legt die Konten
`ispcsrv2`/`ispcsrv3` an und wieder ab und beweist, dass ein Server nur seine eigene Zeile sieht und ändert.

**CI:** `.gitlab-ci.yml` führt bei jedem Push in `debian:trixie-slim` (wie ISPConfig 3.3 auf Debian 13)
vier Jobs aus: `unit` (Syntax aller PHP-Dateien, Unit-Tests inkl. Rendering), `e2e-nginx`, `e2e-apache` und
`provision-view` (MariaDB-Service). Nötig ist nur ein GitLab-Runner mit Docker-Executor. Lokal lässt sich ein Job genauso im Container nachstellen:

```sh
docker run --rm -v "$PWD":/src:ro debian:trixie-slim sh -c 'cp -r /src /b && cd /b && apt-get update -qq &&
  apt-get install -y -qq --no-install-recommends nginx php-fpm php-cli php-curl curl openssl ca-certificates &&
  PHP_FPM=$(ls /usr/sbin/php-fpm*) sh tests/e2e/nginx.sh'
```

Variablen: `HTTP_PORT`, `HTTPS_PORT`, `API_PORT`, `PHP`, `PHP_FPM`, `NGINX`, `HTTPD`, `APACHE_MODULES`,
`FASTCGI_PARAMS`, `FPM_USER`, `WEB_USER`.

## Codestil

Wie im ISPConfig-Core (`CONTRIBUTING.md`): Einrückung mit Tabs, keine Namespaces (Klassen mit Präfix
`Autodiscover`), Methoden camelCase, Variablen und Properties lowercase mit Unterstrich, Dateien `*.inc.php`.
Mindestversion PHP 8.1 (`autodiscover_installer::MIN_PHP`) für den Responder; `install/` und das Panel
laufen unter dem PHP von ISPConfig und bleiben bewusst bei PHP-7-tauglicher Syntax (kein `match`,
`readonly`, `?->`).

Konventionen, die beim Aufräumen 0.17.4 festgezogen wurden:
- Pfade auf dem Server stehen einmal als Konstante: `autodiscover_installer::CONF_DIR`, `CACHE_DIR`,
  `WEB_ROOT`, `PANEL_CERT`, `PANEL_KEY`, `CRON_FILE`, `CRON_WRAPPER`, `VHOST_NGINX`, `VHOST_APACHE`,
  `LOGROTATE`, `POOL`, `RUN_USER`; `autodiscover_acme::BIN` und `WEBROOT` für acme.sh.
- Reine Helfer (ohne `$app`, ohne Dateisystem) sind `public static` und in `tests/run.php` abgedeckt;
  alles mit Seiteneffekten liegt in Methoden, die `cli.php` oder `enable()` aufrufen.
- Die drei Panel-Seiten teilen sich `lib/page.inc.php` (Zugriff, Scoping, curl, Mail-Host-Zuordnung,
  Profil entpacken); der Responder kapselt URL-Bau und Escaping in `publicUrl()`, `xml()`, `html()`.
- Benutzer-sichtbare Texte (Check-Meldungen, Journal, CLI-Ausgabe) ändern nur mit Grund: Doku und Tests
  zitieren sie.

## Neue Version

1. `autodiscover/version` erhöhen (ohne Zeilenumbruch), Versionszeile im `README.de.md` nachziehen.
2. Tests laufen lassen (`php tests/run.php`, mindestens ein E2E-Lauf).
3. Commit, Push, Tag `v<version>` – die CI läuft alle vier Jobs. `origin` (GitLab) hat GitHub als zweite
   Push-URL (`git remote set-url --add --push origin git@github.com:linuser/ispconfig3-autodiscover.git`),
   ein `git push origin main --tags` landet also auf beiden; GitHub-Release mit `gh release create v<version>
   dist/autodiscover-<version>.{pkg,sha256,json} --title <version> --notes-file …`.
4. `tools/deploy.sh root@server` – schreibt Responder und vhost neu, `config.php` bleibt.
5. Für das Repository: `tools/build-package.sh` (`dist/`), dazu ein GitLab-Release mit `.pkg`, `.sha256`
   und `.json`; die Prüfsumme nach dem Hochladen gegen den Download vergleichen.

Neue Optionen in `config.sample.php` brauchen einen Standardwert im Code, weil bestehende `config.php`
nicht überschrieben werden.

## Ideen für später

**Hybrid-Betrieb** (vorgemerkt, noch nicht geplant): Auf dem ISPConfig-Server bleibt nur eine kleine
Extension mit der rein lesenden API-Funktion `autodiscover_lookup`. Responder, Panel-Seiten (DNS, Vorschau,
Info) und die Zertifikate laufen als eigenständige App, z. B. in einem Container, mit einem Remote-User, der
nur `autodiscover_lookup` darf. Vorteile: fast nichts auf dem ISPConfig-Server, eine App für mehrere
ISPConfig-Installationen, öffentlicher Teil getrennt vom Panel. Ohne die kleine Extension müsste die App
die Core-Funktionen (`mail_domain_get`, `mail_user_get`) nutzen, deren Rechtegruppen auch Schreiben erlauben.
Der Responder spricht schon heute nur über die API mit ISPConfig; umzuziehen wären vor allem Oberfläche und
Zertifikatsverwaltung.
