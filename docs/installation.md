# Installation

*English: [installation.en.md](installation.en.md)*

## Voraussetzungen

- ISPConfig **3.3.x** (nutzt das Extension-Framework unter `/usr/local/ispconfig/extensions`); getestet mit
  3.3.3p3 auf **Debian 13** (nginx, Produktion) und mit 3.3.2p1 auf **Debian 13** (Apache und nginx),
  **Ubuntu 24.04** (Apache) und **AlmaLinux 10** (Apache)
- Webserver **nginx** oder **Apache** (so wie von ISPConfig eingerichtet)
- **PHP 8.1 oder neuer** mit `curl` (Debian 12/13, Ubuntu 22.04/24.04 bringen das mit; der Installer prüft
  die Version und legt sonst keinen vhost an)
- **PHP-FPM** in der Version der ISPConfig-Pools: der Installer legt einen eigenen Pool
  `ispconfig-autodiscover` mit Benutzer `ispautodiscover` an. Ohne PHP-FPM (Apache nur mit mod_fcgid)
  oder wenn der Pool nicht startet, **bricht `enable` ab**: im Pool `apps` könnten phpMyAdmin und Roundcube
  `config.php` lesen. Wer das in Kauf nimmt, setzt `'shared_pool' => true` in `config.php` (vor der ersten Installation:
  `conf/config.sample.php` nach `/etc/ispconfig-autodiscover/config.php` kopieren und dort setzen); der Responder
  läuft dann im Pool `apps` bzw. über den fcgid-Starter, der Signierschlüssel bleibt root-only und die
  Apple-Profile kommen unsigniert, siehe [Sicherheit](sicherheit.md).
- `public_host` (Standard: Hostname des Servers) darf auf Port 80/443 von keinem anderen vhost beansprucht
  werden – weder von einer Website noch von einer Datei in `/etc/nginx/conf.d`; prüfen mit
  `nginx -T | grep server_name` (siehe [Konfiguration](konfiguration.md#eigener-hostname-und-zertifikat))
- Zugriff als `root` per SSH
- Für `autoconfig_tls` und `profile_signing`: **acme.sh** in `/root/.acme.sh` (bei ISPConfig mit Let's Encrypt
  vorhanden)
- **AlmaLinux/RHEL:** `conf.d/ssl.conf` bringt einen Standard-vhost für Port 443 mit, der den Hostnamen des
  Servers übernimmt und vor den ISPConfig-vhosts geladen wird. Mit dem Hostnamen als `public_host` kommen
  Outlook und Apple dann nicht an; der Installer erkennt das und warnt. Lösung: eigener `public_host`
  (z. B. `autodiscover.<domain>`, siehe [Konfiguration](konfiguration.md#eigener-hostname-und-zertifikat)).
  SELinux muss wie für ISPConfig selbst auf *permissive* oder *disabled* stehen.

## Warum nicht über den Extension Installer?

Der *Extension Installer* im Panel und `ispc extension …` arbeiten nur mit Extensions aus dem offiziellen
ISPConfig-Repository (`repo.ispconfig.com`). Diese Extension wird deshalb direkt in das Extension-Verzeichnis
kopiert und über ihre eigene Kommandozeile `install/cli.php` aktiviert. Diese ruft dieselben Methoden des
ISPConfig-Extension-Installers auf, nur ohne die Repository-Prüfung.

Folge: Die Extension erscheint **nicht** in *System → Extension Installer*.

## Deploy

Vom Rechner mit diesem Repository:

```sh
tools/deploy.sh root@server.example.com
```

Das Skript

1. kopiert `autodiscover/` nach `/usr/local/ispconfig/extensions/autodiscover/` (Eigentümer `root`, 0750/0640,
   wie ISPConfigs eigener Installer – von dort läuft `cli.php` per Cron als root),
2. ruft `php …/install/cli.php install` auf – dieselben Schritte wie bei einer Installation aus dem
   ISPConfig-Repository (`install()`, SQL, Datenbankrechte, `enable()`); kann beliebig wiederholt werden.

Manuell auf dem Server geht dasselbe mit:

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php install
```

Entfernen: `tools/remove.sh root@server.example.com`, siehe [Betrieb → Entfernen](betrieb.md#entfernen).

Alternativ das Paket aus `tools/build-package.sh` (`dist/autodiscover-<version>.pkg`, ein ZIP) nach
`/usr/local/ispconfig/extensions/` entpacken und dann `cli.php install` aufrufen; die Eigentümer setzt
`cli.php` selbst auf root, bevor es irgendetwas von dort ausführt.

## Kompatibilitätscheck

Die Extension verlässt sich auf Dinge, die ISPConfig nicht als feste Schnittstelle zusagt: Tabellen und
Spalten (`mail_domain`, `mail_user`, `remote_user`, `server`, …), die Remote-API, die
Remote-Funktionen aus `web/<modul>/lib/classes/remote.d` lädt, das Extension-Framework und die
PHP-FPM-Werte der Server-Konfiguration. `cli.php check` prüft das, dazu PHP-Version und -Erweiterungen des
Responders, Webserver, Werkzeuge für die Sicherung, freien Platz, SELinux, einen konkurrierenden vhost für
`public_host`, das Rate-Limiting, die **Ablaufdaten der Zertifikate** (Warnung ab 14 Tagen vorher – acme.sh
verlängert still, ein Fehler fiele sonst erst bei den Clients auf), ob ein Zertifikat laut **CRL der CA
widerrufen** ist (Let's Encrypt beantwortet kein OCSP mehr; ein widerrufenes Zertifikat hat ein normales
Ablaufdatum und fiele sonst nur bei den Clients auf), ob das gemeinsame Zertifikat alle `autoconfig`-
und `autodiscover`-Namen abdeckt, die schon auf den Server zeigen (`shared cert`, siehe
[Betrieb](betrieb.md)), ob die eigenen Namen in der ISPConfig-Liste „Domains,
die nie bereinigt werden“ stehen (sonst widerruft ISPConfig sie wöchentlich, siehe
[Betrieb](betrieb.md#ispconfig-bereinigt-fremde-zertifikate)) und im Multiserver-Setup die
MySQL-Root-Zugangsdaten des Masters. Außerdem gleicht er ein **selbstsigniertes Panel-Zertifikat** ab: bekommt
das Panel ein neues, wird es neu gepinnt (auf dem Master sofort, auf den anderen Servern bei deren nächstem
Check); hat das Panel inzwischen ein vertrauenswürdiges Zertifikat, fällt der Responder sofort auf die
System-CAs zurück:

```
$ php /usr/local/ispconfig/extensions/autodiscover/install/cli.php check
Compatibility check:
  OK    ISPConfig 3.3.3p3
  OK    database: all 7 tables and their columns present
  OK    remote API loads the functions of panel modules (remote.d)
  OK    PHP-FPM 8.4: own pool in /etc/php/8.4/fpm/pool.d (service php8.4-fpm)
  WARN  /etc/httpd/conf.d/ssl.conf answers for server.example.com on port 443 first: …
  …
```

- **FAIL** stoppt `install` (außer den Eigentümerrechten des Extension-Verzeichnisses wird nichts geändert;
  `--skip-check` auf eigene Gefahr), **WARN** nicht.
  Eine ISPConfig-Version, die neuer ist als die zuletzt getestete, ist nur eine Warnung.
- Läuft automatisch vor und nach `install`, nach `enable` und täglich per Cron (`check --quiet`); das Ergebnis
  steht auf der Info-Seite unter **Kompatibilität** – nach einem ISPConfig-Update sieht man dort, ob noch
  alles passt. Warnungen und Fehler stehen auch im Protokoll.

## Sicherung und Protokoll

`cli.php install`, `uninstall` und `purge` (also auch `tools/deploy.sh` und `tools/remove.sh`) sichern
**vorher**:

- `/usr/local/ispconfig`, `/etc/ispconfig-autodiscover`, die Webserver-Konfiguration (`/etc/apache2`,
  `/etc/httpd` bzw. `/etc/nginx`), die PHP-Konfiguration (`/etc/php`, `/etc/php-fpm.d`), Cron-Job,
  Cron-Wrapper und Logrotation als `files.tar.gz`,
- die lokale ISPConfig-Datenbank als `dbispconfig.sql.gz` (`mysqldump`, als MySQL-root aus
  `mysql_clientdb.conf`, sonst als ISPConfig-Benutzer),

nach `/var/backups/ispconfig-autodiscover/<Datum-Uhrzeit>/` (nur root, enthält Passwörter), mit einer
`README.txt` zum Zurückspielen. Die letzten 5 Sicherungen bleiben, auch nach `purge`. Typische Größe: 6 MB,
Dauer: wenige Sekunden. Reicht der Platz nicht oder schlägt die Sicherung fehl, bricht der Befehl ab, ohne
etwas zu ändern; `--no-backup` überspringt sie.

Jeder Schritt der Extension steht mit Zeitstempel (Ortszeit des Servers) in
**`/var/log/ispconfig-autodiscover.log`** (nur root, monatlich rotiert, ein Jahr aufbewahrt,
`/etc/logrotate.d/ispconfig-autodiscover`):
Sicherung, kopierte Dateien, Konfiguration, Remote-User, PHP-Pool, vhost, Zertifikate, Multiserver,
Purge-Schritte, Warnungen und Fehler. Beispiel:

```
2026-09-24 10:20:29 [install] backup in /var/backups/ispconfig-autodiscover/20260924-102027 (5,9M)
2026-09-24 10:20:29 [install] start, version 0.8.0
2026-09-24 10:20:29 [install] panel module and remote API function copied into ISPConfig (file.list)
2026-09-24 10:20:29 [install] PHP: own PHP-FPM pool ispconfig-autodiscover as ispautodiscover (…)
2026-09-24 10:20:29 [install] vhost /etc/apache2/sites-available/000-ispconfig-autodiscover.vhost written, config test passed, apache reloaded
2026-09-24 10:20:29 [install] done
```

## Was beim Aktivieren passiert

1. Das Panel-Modul wird nach `/usr/local/ispconfig/interface/web/autodiscover` kopiert.
2. **Nur beim ersten Mal** (wenn `/etc/ispconfig-autodiscover/config.php` fehlt):
   - Remote-User `autodiscover` mit Zufallspasswort anlegen, nur Funktion `autodiscover_lookup`,
     nur von `127.0.0.1`/`::1` (nur wenn die Master-Datenbank lokal ist, siehe Multiserver)
   - `config.php` mit Server-Hostname, API-URL und Passwort schreiben
   - Mail-Hostname aus dem Postfix-Zertifikat erkennen (`mail_hosts`), falls es nicht auf den
     Server-Hostnamen lautet
3. Ein selbstsigniertes Panel-Zertifikat (Autoinstaller ohne Let's Encrypt) nach
   `/etc/ispconfig-autodiscover/api-ca.crt` kopieren: der Responder vertraut für die API-Verbindung genau
   diesem Zertifikat, die Prüfung bleibt an.
4. Extension-Verzeichnis samt Elternverzeichnis auf root:root, 0750/0640 setzen (wie ISPConfigs eigener
   Installer): von dort läuft `cli.php` per Cron als root, der Panel-Benutzer `ispconfig` darf diesen Code
   nie ändern können.
5. Multiserver: auf dem Master die Remote-User und Zugangsdaten für die anderen Webserver anlegen, auf einem
   anderen Server die eigenen Zugangsdaten vom Master übernehmen (siehe [Multiserver](#multiserver)).
6. `public_host` (bei eigenem Namen oder Signieren), `autoconfig.*` (bei `autoconfig_tls`) und `autodiscover.*` (bei `autodiscover_tls`) in die
   ISPConfig-Liste „Domains, die nie bereinigt werden“ eintragen (System → Server-Konfiguration → Web,
   `le_auto_cleanup_denylist`, über das Datalog wie das Panel). Das geht nur auf dem Server mit der
   Master-Datenbank; ein anderer Webserver darf die Server-Konfiguration nicht schreiben, dort nennt
   `enable` die Namen zum Eintragen im Panel und der Check erinnert daran. ISPConfig widerruft und
   löscht sonst **wöchentlich** jedes acme.sh-Zertifikat, das zu keiner aktiven Website gehört – siehe
   [Betrieb](betrieb.md#ispconfig-bereinigt-fremde-zertifikate).
7. `public.json` für die Panel-Seiten schreiben (öffentlicher Host, Mail-Hostnamen, Ports, Zertifikatsstatus).
8. Systembenutzer `ispautodiscover` und PHP-FPM-Pool anlegen (fehlt das Socket-Verzeichnis, weil noch keine
   Website PHP-FPM nutzt, wird es angelegt; `php-fpm -t`, dann Reload). Entsteht der Socket nicht, wird der
   Pool wieder entfernt, PHP-FPM neu gestartet und `enable` bricht mit dem Grund ab (Pool `apps` nur mit
   `shared_pool`). Rechte von Konfiguration, Signierschlüssel und Cache auf diesen Benutzer setzen.
9. Responder nach `/var/www/ispconfig-autodiscover` kopieren, Cache-Verzeichnis
   `/var/lib/ispconfig-autodiscover` anlegen; den täglichen Cron-Job `/etc/cron.d/ispconfig-autodiscover`
   (Kompatibilitätscheck, mit `autoconfig_tls` auch `certs`) und die Logrotation anlegen.
   Der Cron ruft nicht `cli.php` direkt, sondern den Wrapper `/usr/local/sbin/ispconfig-autodiscover`
   (root, 0755): er führt `cli.php` als root nur aus, wenn das Extension-Verzeichnis samt Elternverzeichnis
   root gehört, nichts davon für Gruppe oder andere schreibbar ist und kein Symlink darin liegt.
10. vhost schreiben (nginx: `999-ispconfig-autodiscover.vhost`, Apache: `000-ispconfig-autodiscover.vhost`),
    bei vorhandenem gemeinsamem Zertifikat mit HTTPS-Block für `autoconfig.<domain>` und
    `autodiscover.<domain>`; Konfiguration testen
    (`nginx -t` / `apache2ctl -t`), nur bei Erfolg aktivieren und Webserver neu laden. Schlägt der Test
    fehl, wird der bisherige vhost wiederhergestellt.

Schlägt ein Schritt fehl, steht der Grund in `/var/log/ispconfig-autodiscover.log` und in
`/var/log/ispconfig/ispconfig.log` (Zeilen mit `autodiscover:`). Der Webserver bleibt dabei immer mit
gültiger Konfiguration.

## Panel-Modul freischalten

*System → ISPConfig Benutzer → admin → Module*: **autodiscover** anhaken, speichern, ab- und wieder anmelden.
Im Menü erscheint *Autodiscover* mit den Seiten *DNS-Einträge*, *Vorschau* und *Info*.

**Für Kunden und Wiederverkäufer** (optional): Sie sehen nur ihre eigenen Maildomains bzw. die ihrer Kunden
(dieselbe Rechteprüfung wie die Mail-Seiten von ISPConfig) – auf der DNS-Seite die Einträge zum Kopieren für
ihren DNS-Anbieter, in der Vorschau QR-Code und Link für ihre Postfächer, auf der Info-Seite nur Endpunkte und
Werte für die manuelle Einrichtung, keine Serverinterna. Freischalten für alle vorhandenen Kunden auf einmal:

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php client-access on    # off nimmt es wieder weg
```

oder einzeln unter *System → CP-Benutzer → <Kunde> → Module*. Neue Kunden bekommen die Module aus
`$conf['interface_modules_enabled']` in `/usr/local/ispconfig/interface/lib/config.inc.php`; derselbe
Befehl trägt `autodiscover` dort ein (mit Sicherung `config.inc.php.bak-autodiscover-<Zeit>` und
Syntaxprüfung). Ein ISPConfig-Update schreibt diese Datei neu und der Eintrag fehlt dann; der tägliche
Kompatibilitätscheck warnt in diesem Fall – dann den Befehl einfach noch einmal ausführen. Die Extension
ändert die Datei nie von selbst, nur auf diesen Befehl hin – es sei denn, `'client_access_auto' => true`
steht in `config.php`: dann holt der tägliche Check den Eintrag nach einem Update selbst nach. Anmeldungen mit einem Postfach
(Mailuser-Login) kommen nie an das Modul.

- *Vorschau*: was ein Client für eine Adresse bekommt (Thunderbird, Android, Outlook, Apple), mit
  QR-Code und Link zum Weitergeben für das Apple-Profil und die Android-Einrichtungsseite, siehe
  [Betrieb](betrieb.md#apple-profil-an-benutzer-weitergeben).
- *Info*: Version, Autor, Lizenz, Status dieser Installation (öffentlicher Host, Mail-Hostnamen,
  Erreichbarkeit per HTTP/HTTPS, Zertifikat für `autoconfig.<domain>`, ISPConfig-Version), die Werte für
  die manuelle Einrichtung in aktuellen Outlook-Versionen und die Endpunkte. Die Autorenangaben stehen in
`autodiscover/interface/web/autodiscover/lib/about.conf.php`.

## DNS-Einträge anlegen

![Panel-Seite DNS-Einträge: Live-Status je Maildomain, fehlende Einträge als Zonenzeilen](images/panel-dns.png)

Siehe [DNS](dns.md). Die Panel-Seite *Autodiscover → DNS-Einträge*

- prüft für jede Maildomain live alle fünf Einträge darauf, ob sie **auf diesen Server zeigen**:
  SRV-Einträge mit exakt dem erwarteten Ziel (Name im Zertifikat) und Port, `autoconfig` auf die IPs von
  `public_host`. ✔ grün = richtig, ⚠ orange = vorhanden, zeigt aber woandershin (aktueller Wert wird
  angezeigt), ✘ rot = nötig und fehlt, – grau = optional und fehlt. Status der Domain: *OK*,
  *zeigt woandershin* oder *fehlt*,
- zeigt pro Domain einen zugeklappten Block *Einträge zum Kopieren anzeigen* mit **nur den fehlenden oder
  falschen Einträgen** im Zonendatei-Format mit Namen relativ zur Zone und einem Button *Kopieren*; bei falschen steht der aktuelle Wert als Kommentar
  (`; ändern, aktuell …`) davor – den alten Eintrag ändern oder löschen. Passend für den Hetzner DNS Robot
  (robot.hetzner.com → DNS → Zone bearbeiten: ans Ende einfügen, Seriennummer im SOA erhöhen) und andere
  Zonen-Editoren,
- zeigt standardmäßig nur Maildomains mit eigenem Postfach mit der
  Anzahl der Postfächer; Filter *Alle* zeigt alle aktiven Maildomains,
- lässt sich nach Domain durchsuchen, nach Status (alle / OK / nicht OK / zeigt woandershin) filtern und nach Domain, Mailserver,
  Postfächern oder Status sortieren (Spaltenkopf anklicken, erneuter Klick kehrt die Reihenfolge um),
- zeigt oben, wie viele Maildomains mit Postfach vollständig sind und wann das DNS geprüft wurde;
  Ergebnisse gelten 10 Minuten, **DNS neu prüfen** fragt sofort neu ab.

Existiert für `autoconfig` bereits ein anderer Eintrag (z. B. ein A-Record auf eine andere IP), diesen
anpassen statt den CNAME zusätzlich anzulegen – CNAME und andere Einträge mit demselben Namen schließen
sich aus.

## HTTPS für autoconfig.&lt;domain&gt; (für Thunderbird nötig)

Thunderbird und Thunderbird für Android fragen `autoconfig.<domain>` ab; über unverschlüsseltes HTTP antwortet
die Extension nur im Legacy-Modus (`autoconfig_http`, siehe [Konfiguration](konfiguration.md)). Für den
normalen Betrieb in `config.php` `'autoconfig_tls' => true` setzen, dann

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php certs
```

Holt ein Let's-Encrypt-Zertifikat für alle `autoconfig.<domain>`, die schon auf den Server zeigen, und
richtet den täglichen Abgleich ein. Details: [Konfiguration](konfiguration.md), [Betrieb](betrieb.md).

**Outlook ohne Rückfrage:** Zeigt der SRV-Record auf einen fremden Namen, fragt klassisches Outlook einmal
„Darf diese Website … konfigurieren?“. Mit `'autodiscover_tls' => true` kommt `autodiscover.<domain>` in
dasselbe Zertifikat; der Kunde setzt statt des SRV einen CNAME `autodiscover` auf `public_host`, und Outlook
bleibt auf seiner Domain. Die DNS-Seite empfiehlt dann den CNAME, zeigt einen Namen bis zum nächsten
`certs`-Lauf blau als „Zertifikat ausstehend“, und die Vorschau fragt wie Outlook den Kundennamen selbst.
Grenze: 100 Namen im Zertifikat, also 50 Domains mit beiden Präfixen; weitere bleiben beim SRV.

## Optional: Apple-Profile signieren

Damit iOS/macOS beim Installieren „Signiert von <public_host>“ und „Überprüft“ zeigen statt
„Nicht signiert“: in `config.php` `'profile_signing' => true` setzen, dann

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php signing
```

Holt ein eigenes Let's-Encrypt-Zertifikat (RSA) für `public_host` nur zum Signieren; acme.sh verlängert es.
Details: [Konfiguration](konfiguration.md), [Sicherheit](sicherheit.md).

## Prüfen

Siehe [Betrieb → Testen mit curl](betrieb.md#testen-mit-curl) oder im Panel *Autodiscover → Vorschau*.

## Multiserver

- Die Extension wird auf **jedem Server mit Webserver** aktiviert, der Anfragen beantworten soll
  (normalerweise reicht einer, z. B. der Panel-Server).
- Die Zugangsdaten zur Remote-API richtet die Extension selbst ein, in dieser Reihenfolge:
  1. `cli.php install` (bzw. `enable`) auf dem **Master**: legt für jeden weiteren Webserver einen
     eigenen Remote-User `autodiscover_s<server_id>` an – nur Funktion `autodiscover_lookup`, nur von
     den IP-Adressen dieses Servers (*System → Server-IP-Adressen* und DNS des Server-Namens).
  2. `cli.php install` auf dem **anderen Server**: übernimmt URL, Benutzer und Passwort in seine
     `config.php` (bei selbstsigniertem Panel-Zertifikat auch dieses als `api-ca.crt`) und leert das
     Passwort auf dem Master.

  Wurde die Extension zuerst auf dem anderen Server installiert, meldet sie dort *no API credentials
  yet* und hinterlegt eine Anfrage; dann `enable` auf dem Master und danach noch einmal auf dem anderen
  Server. Ein neues Passwort bekommt ein Server genauso (dort `config.php` löschen, `enable` dort, auf
  dem Master, dort).
- Voraussetzung auf dem Master: MySQL-Root-Zugangsdaten in
  `/usr/local/ispconfig/server/lib/mysql_clientdb.conf` (Standard, wenn der Master Kundendatenbanken
  verwaltet). ISPConfig 3.3.2 gibt seinem eigenen Datenbankbenutzer keine Rechte zum Anlegen von Tabellen
  und Vergeben von Rechten; damit legt die Extension die Tabelle `autodiscover_provision` an und erlaubt
  den Server-Benutzern (`ispcsrv<id>`) `SELECT, INSERT, UPDATE` nur auf der View `autodiscover_provision_own`,
  die jedem Server genau seine eigene Zeile zeigt (Tabellenrechte aus 0.13.x werden dabei entzogen). Ohne diese Zugangsdaten wie
  früher von Hand: auf dem anderen Server in `config.php` `api_url` (Panel des Masters), `api_user`,
  `api_password` eines Remote-Users mit *Autodiscover functions* eintragen, `api_resolve` auskommentieren.
- Der Mailserver-Hostname wird pro Maildomain aus deren Server ermittelt; Domains auf verschiedenen
  Mailservern bekommen jeweils den richtigen Host.
