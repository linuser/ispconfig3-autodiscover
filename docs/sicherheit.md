# Sicherheit

## Was öffentlich ist

Der Responder ist absichtlich ohne Anmeldung erreichbar (so funktioniert Autodiscover). Jeder kann
erfahren:

- ob eine Domain auf diesem Server als Maildomain mit Postfächern gehostet wird,
- **ob ein bestimmtes Postfach existiert**: Einstellungen, Apple-Profil und Einrichtungsseite gibt es nur
  für Postfächer, die angelegt sind (gewollt, damit nichts für nicht vorhandene Adressen erzeugt wird).
  Das verrät ohnehin schon der Mailserver, der unbekannte Empfänger beim Einliefern ablehnt,
- welcher Mailserver-Hostname und welche Ports dafür gelten.

Anfragen ohne Adresse (Thunderbird für Android) bekommen nur die Servereinstellungen der Domain mit
`%EMAILADDRESS%` als Benutzername. Ein eigener Login-Name wird in der Standardeinstellung nie ausgegeben.

## Schutzmaßnahmen

| Risiko | Maßnahme |
|---|---|
| Gefälschte Einstellungen leiten Passwörter auf fremde Server um | Cache nur in einem Verzeichnis, das dem PHP-User gehört (0700), nie in APCu: dessen Speicher teilen sich alle PHP-FPM-Pools eines Servers, eine Kunden-Website könnte dort Einträge setzen und lesen (Einstellungen, API-Session, Zähler); Eigentümer und Rechte werden bei jedem Zugriff geprüft, gespeichert wird JSON (kein `unserialize`). Gemeinsame Verzeichnisse wie `/tmp`, auf die z. B. Kunden-Websites schreiben können, werden abgelehnt. |
| Manipulation über unverschlüsseltes HTTP | Port 80 liefert Thunderbird-Autoconfig nur mit `autoconfig_http => true` (Legacy; wer auf dem Netzweg sitzt, tauscht die Servernamen, und das Passwort geht TLS-geschützt an den falschen Host); Standard ist HTTPS über `autoconfig_tls`, sonst 403. Outlook wird auf die feste HTTPS-Adresse umgeleitet (Ziel kommt aus der Konfiguration, nie aus der Anfrage), Apple-Profile und Autodiscover v2 nur über HTTPS. Umgesetzt im vhost und zusätzlich im Responder. |
| Zugriff anderer Anwendungen auf API-Passwort und Signierschlüssel | Der Responder läuft in einem **eigenen PHP-FPM-Pool** als Benutzer `ispautodiscover` (ohne Shell); nur der Webserver darf den Socket ansprechen, `open_basedir` auf Responder, Konfiguration und Cache begrenzt, keine Fehlerausgabe, keine Uploads, kein `allow_url_fopen`. `config.php` und der Signierschlüssel gehören root und dieser Gruppe – weder der gemeinsame Pool `apps` (phpMyAdmin, Roundcube) noch `www-data` können sie lesen. Ohne PHP-FPM (Apache nur mit mod_fcgid) oder bei einem Pool, der nicht startet, bricht `enable` ab; der Pool `apps` nur mit `shared_pool` in `config.php`, und dann ohne Signierschlüssel. |
| Rechteausweitung vom Panel-Benutzer auf root | `cli.php` läuft täglich als root aus `/usr/local/ispconfig/extensions/autodiscover/`. Das Verzeichnis gehört root:root (0750/0640, wie ISPConfigs eigener Installer es anlegt), `enable` setzt das zurück, und der Cron ruft den root-eigenen Wrapper `/usr/local/sbin/ispconfig-autodiscover`, der vor jedem Lauf prüft, dass Verzeichnis und Elternverzeichnis root gehören, nichts für Gruppe oder andere schreibbar ist und kein Symlink darin liegt – sonst Abbruch mit Syslog-Eintrag. `cli.php check` meldet abweichende Rechte als Fehler. `tools/deploy.sh` setzt seit 0.15.0 root:root statt `ispconfig:ispconfig`. |
| Verwaister Gruppenzugriff nach dem Deinstallieren | `uninstall` behält `config.php` und den Signierschlüssel, löscht aber den Benutzer `ispautodiscover`; vorher werden Konfigurationsverzeichnis, `config.php` und Signierdateien auf root:root 0700/0600 gesetzt, damit die freigewordene GID beim nächsten Systembenutzer nichts lesen kann. |
| Let's-Encrypt-Limit durch Kunden | Das gemeinsame `autoconfig`-Zertifikat wird bei jeder Änderung der Domainmenge neu ausgestellt; höchstens 5 Ausstellungen in 7 Tagen, sonst wird verschoben (siehe Betrieb). |
| Schreiben in ISPConfig-Dateien | Die Extension ändert von ISPConfigs eigenen Dateien nur `interface/lib/config.inc.php` (Eintrag `autodiscover` in `interface_modules_enabled`), und das nur auf den Befehl `cli.php client-access on|off` hin oder, wenn `client_access_auto` in `config.php` gesetzt ist, im täglichen Check; immer mit Sicherung daneben und `php -l`, bei Fehler wird die Sicherung zurückgespielt. Alles andere (Server-Konfiguration für die Deny-Liste, Remote-User, Module der Benutzer) geht über ISPConfigs Datenbank-Schnittstellen. |
| Missbrauch des API-Zugangs | Remote-User darf nur `autodiscover_lookup` aufrufen, nur von `127.0.0.1`/`::1`. Die Funktion liest nur. Kunden-Logins der Remote-API werden abgewiesen, weil die Funktion mandantenübergreifend liest. |
| Durchprobieren von Adressen | Rate-Limiting im Responder, vor jeder Abfrage: standardmäßig 30 Anfragen pro Minute und 300 pro Stunde je Client-Adresse (IPv6 je /64-Netz, dazu je /48-Netz mit dem 16-fachen Limit), danach `429` mit `Retry-After`. Zähler im privaten Cache-Verzeichnis, abgelaufene werden aufgeräumt. Im Responder und nicht im Webserver, weil Apache ohne Zusatzmodule kein Gegenstück zu nginx `limit_req` hat. Anfragen vom Server selbst (Vorschau, Info-Seite) sind ausgenommen. |
| Last auf Panel und Datenbank | Eine API-Session wird wiederverwendet. Anfragen ohne Adresse kommen pro Domain aus dem Cache; Anfragen mit Adresse gehen immer an die API (Postfach-Prüfung, eine schnelle lokale Abfrage). Unbekannte Domains werden nicht gecacht, der Cache bleibt auf die Zahl der Maildomains begrenzt. |
| Injection | Adressen und Hostnamen werden streng validiert (inkl. IDN), alle Ausgaben XML-escaped, eingehendes XML wird nicht geparst (kein XXE), SQL nur mit Platzhaltern. |
| Unerwartete Eingaben | Nur Strings werden als Parameter akzeptiert, Request-Body auf 64 KB begrenzt, nur die Autodiscover-Pfade erreichen PHP. |
| Panel-Seiten | Modul-Freigabe nötig. Kunden und Wiederverkäufer sehen nur Maildomains, die sie über ISPConfigs `getAuthSQL()` lesen dürfen (wie die Mail-Seiten des Kerns); die Vorschau weist Adressen fremder Domains ab, auch per Link; Serverinterna (vhost, Erreichbarkeit, Kompatibilitätscheck, andere Server, Zertifikate) sehen nur Administratoren. Postfach-Logins ins Panel (Mailuser) werden abgewiesen, weil `getAuthSQL()` ihnen alles erlauben würde. Die Remote-API-Funktion bleibt für Kunden gesperrt. Alle Ausgaben escaped, Such- und Sortierparameter über Whitelists, keine schreibenden Aktionen (daher kein CSRF-Risiko). *Vorschau* und *Info* stellen Anfragen vom Server aus, aber nur an `127.0.0.1` (per `CURLOPT_RESOLVE`) mit einem Hostnamen aus einer validierten Adresse bzw. `public_host`, ohne Weiterleitungen – kein SSRF auf beliebige Ziele. Werte aus fremdem DNS (z. B. ein falscher SRV-Eintrag eines Kunden) werden nur escaped angezeigt. |
| Einrichtungsseite `/setup` | Nur über HTTPS (HTTP leitet auf den festen `public_host` um), kein JavaScript, strikte Content-Security-Policy (`default-src 'none'`), `Referrer-Policy: no-referrer`, alle Werte escaped, nur für vorhandene Postfächer. |
| Zertifikat für `autoconfig.<domain>` | Standardmäßig aus. Namen nur aus ISPConfig (Maildomains mit Postfach), nur wenn der DNS-Eintrag auf den Server zeigt; acme.sh-Argumente escaped; eigener HTTPS-Block mit genau diesen Namen (kein Muster), der nur den Autoconfig-Pfad ausliefert; Schlüssel in `/etc/ispconfig-autodiscover/ssl` (0700), das Panel sieht nur Namen und Ablaufdatum. |
| Signieren der Apple-Profile | Eigener Schlüssel nur fürs Signieren (RSA, eigenes Let's-Encrypt-Zertifikat), lesbar für den Responder; der TLS-Schlüssel des vhosts bleibt nur für root lesbar. Temporäre Dateien beim Signieren nur im privaten Cache-Verzeichnis (0700), danach gelöscht. |
| Apple-Profil aus anderen Browsern auf iOS | Firefox, Chrome u. a. auf iPhone/iPad bekommen statt der Datei eine Hinweisseite (In Safari öffnen, Link kopieren, Trotzdem herunterladen). Strikte CSP; das kleine Kopier-Skript ist nur per Nonce erlaubt, alle Werte escaped. |
| QR-Codes | Werden im Browser aus dem Link erzeugt, der auch als Text daneben steht; Bibliothek unverändert mitgeliefert, keine externen Aufrufe. |
| Kaputte Webserver-Konfiguration | vhost wird erst nach erfolgreichem `nginx -t` / `apache2ctl -t` aktiviert; schlägt der Test fehl, wird der bisherige vhost wiederhergestellt statt abgeschaltet. Der eigene PHP-FPM-Pool wird wieder entfernt und PHP-FPM neu gestartet, wenn sein Socket nicht entsteht – `php-fpm -t` erkennt z. B. ein fehlendes Verzeichnis nicht, und ein Pool, der nicht startet, legt sonst alle PHP-FPM-Websites lahm. |
| Multiserver: Zugangsdaten für andere Server | Jeder Server bekommt einen eigenen Remote-User (`autodiscover_s<id>`), nur `autodiscover_lookup`, nur von seinen IP-Adressen (dazu wie bei jedem Remote-User von ISPConfig `127.0.0.1`/`::1` des Masters; von fremden Adressen getestet abgewiesen). Das Passwort liegt nur so lange in `autodiscover_provision`, bis der Server es übernommen hat, dann wird es geleert. Die Server-Benutzer der Master-Datenbank (`ispcsrv<id>`) bekommen keine Rechte auf die Tabelle, sondern nur auf die View `autodiscover_provision_own`, die über `USER()` genau die eigene Zeile zeigt und mit `WITH CHECK OPTION` nur diese ändern lässt (kein Löschen). Ein kompromittierter Slave kann damit weder ein wartendes Passwort eines anderen Servers lesen noch dessen `api_url`/`api_ca` auf einen eigenen Dienst umbiegen; geprüft in `tests/e2e/provision-view.sh` gegen eine echte MariaDB. |
| Sicherungen und Protokoll | `/var/backups/ispconfig-autodiscover` (0700) und die Dateien darin (0600) nur für root: der Datenbank-Dump und `config.php` enthalten Passwörter. Das Protokoll `/var/log/ispconfig-autodiscover.log` (0600) enthält keine Passwörter. |
| Selbstsigniertes Panel-Zertifikat | TLS-Prüfung bleibt an: der Installer pinnt genau dieses Zertifikat (`api-ca.crt`) statt `api_verify_tls` abzuschalten; der tägliche Check hält die Kopie aktuell. Scheitert TLS mit dem gepinnten Zertifikat, versucht der Responder es einmal mit den System-CAs – auch das prüft Zertifikat und Namen. |
| Zertifikate von ISPConfig in acme.sh | ISPConfig nutzt dasselbe acme.sh für Panel und Websites (mit älteren acme.sh-Versionen als RSA unter demselben Namen). `signing`, `certs` und `purge` stellen nur Einträge aus bzw. löschen nur Einträge, deren Schlüssel in ein Verzeichnis der Extension installiert wird; fremde Einträge werden nie übernommen oder gelöscht. |
| Web-Root unter Apache | `0751`: Apache darf `index.php` finden (vor der Übergabe an PHP-FPM), aber weder das Verzeichnis auflisten noch Dateien lesen. |

## Eigene Login-Namen

Mit *Abweichenden Login Namen erlauben* kann ein Postfach einen Login-Namen haben, der nicht die Adresse ist.
Diesen Namen öffentlich auszugeben würde Angreifern das Raten des Benutzernamens ersparen. Deshalb ist
`expose_custom_login` standardmäßig aus; Clients bekommen die Adresse als Benutzernamen und der Benutzer
korrigiert ihn bei Bedarf. Wer die Ausgabe einschaltet, bekommt den Login-Namen pro Postfach (ohne Cache).

## Bekannte Grenzen

- Das Rate-Limiting bremst, verhindert das Durchprobieren aber nicht ganz: mit den Standardwerten sind es
  höchstens 300 Anfragen pro Stunde und Adresse (IPv6: pro /64). Wer viele Adressen hat, kommt weiter.
  Hinter einem Reverse-Proxy teilen sich alle Clients dessen Adresse – dann `rate_limit` anpassen.
- Ohne eigenen Pool (Apache mit mod_fcgid, oder ein Pool, der nicht startet) bricht `enable` ab. Nur mit
  `'shared_pool' => true` in `config.php` läuft der Responder im Pool `apps`; dann ist `config.php` für die
  Gruppe `ispapps` lesbar (phpMyAdmin, Roundcube, Webserver-User), der Signierschlüssel bleibt root-only und
  die Apple-Profile sind unsigniert.
- Ohne `profile_signing` ist das Apple-Profil **nicht signiert**; iOS/macOS zeigt dann „Nicht überprüft“.
  Das Profil enthält nie ein Passwort – auch nicht auf Wunsch per QR-Code (bewusste Entscheidung: wer den
  Code oder ein Foto davon hätte, bekäme Zugriff aufs Postfach).
- Wer eine vorhandene Adresse kennt, kann sich Profil, Einrichtungsseite und QR-Code dazu erzeugen; enthalten
  sind nur Servername, Ports und Benutzername.
- Zu viele fehlgeschlagene API-Logins sperren `127.0.0.1` für 5 Minuten für alle lokalen API-Nutzer
  (Verhalten von ISPConfig).
