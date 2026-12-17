# Betrieb

## Testen mit curl

`HOST` = `public_host`, `IP` = IP des Servers, `ADR` = eine Adresse einer Maildomain.

Thunderbird (HTTPS über `autoconfig.<domain>`, mit `autoconfig_tls`; auch ohne DNS-Eintrag testbar):

```sh
curl -s --resolve "autoconfig.kunde.de:443:IP" "https://autoconfig.kunde.de/mail/config-v1.1.xml?emailaddress=ADR"
```

Über HTTP antwortet der Responder nur mit `autoconfig_http => true` (sonst 403).

Outlook:

```sh
curl -s -X POST -H "Content-Type: text/xml" \
  --data '<Autodiscover><Request><EMailAddress>ADR</EMailAddress></Request></Autodiscover>' \
  "https://HOST/autodiscover/autodiscover.xml"
```

Apple-Profil (zum Installieren auf dem iPhone/Mac diese URL im Browser öffnen):

```sh
curl -s "https://HOST/email.mobileconfig?email=ADR"
```

Erwartet: XML mit dem Mailserver-Hostnamen. Siehe Tabelle unten, falls nicht.

## Apple-Profil an Benutzer weitergeben

*Autodiscover → Vorschau*, Adresse eingeben, *Apple Mail / iOS* wählen, *Anzeigen*. Unter der Antwort:

- **QR-Code**: mit der Kamera des iPhone/iPad scannen, das Profil öffnet sich; unter
  *Einstellungen → Profil geladen* installieren. Server, Ports und Benutzername stehen im Profil, der
  Benutzer gibt **nur noch sein Passwort** ein. (Für Android zeigt die Vorschau einen QR-Code zur
  Einrichtungsseite.) Die QR-Codes erzeugt die mitgelieferte Bibliothek `qrcode-generator`
  (MIT, `interface/web/autodiscover/js/`) im Browser, ohne externe Aufrufe.

- **Profil herunterladen** lädt die `.mobileconfig`-Datei, z. B. um sie per Mail zu verschicken.
- **Andere Browser auf iPhone/iPad** (Firefox, Chrome, Edge, Opera, DuckDuckGo, Google-App) können Profile
  nicht installieren. Sie bekommen statt der Datei eine kurze Seite mit **In Safari öffnen**
  (`x-safari-https://…`, ab iOS 17), **Link kopieren** und **Trotzdem herunterladen** (Datei dann in der
  Dateien-App antippen). Safari und alle anderen Geräte bekommen direkt das Profil.
- Der **Link zum Weitergeben** (`https://<public_host>/email.mobileconfig?email=…`) kann direkt an den
  Benutzer gehen: auf dem iPhone/iPad in Safari oder auf dem Mac öffnen, dann unter
  *Einstellungen → Profil geladen* installieren. Das Passwort wird bei der Installation abgefragt und ist
  nicht Teil des Profils. Ohne `profile_signing` ist das Profil nicht signiert (Anzeige „Nicht überprüft“), siehe unten.

## Android

Der QR-Code bzw. Link fürs **Apple-Profil** taugt auf Android nichts – dort würde nur eine `.mobileconfig`-Datei
heruntergeladen. Android-Geräte bekommen unter diesem Link deshalb automatisch die Einrichtungsseite. Für
Thunderbird für Android und K-9 Mail braucht es gar keinen Link: im Einrichtungsdialog nur die Adresse
eingeben, die Einstellungen holt die App über `autoconfig.<domain>` selbst (auf einem echten Gerät bestätigt).

- **Thunderbird für Android** (früher K-9 Mail) nutzt dieselbe Autoconfig wie Thunderbird: nur Adresse und
  Passwort eingeben. Die App fragt `autoconfig.<domain>` zuerst per HTTPS, dann per HTTP und **ohne** die
  Adresse an (so im Quellcode der App, `includeEmailAddress = false`); der Responder antwortet dann anhand
  des Hostnamens mit `%EMAILADDRESS%` als Benutzername. Über HTTPS (`autoconfig_tls`) gelten die Werte in der
  App als verifiziert; ohne HTTPS und ohne `autoconfig_http` bekommt sie keine Antwort.
- **Gmail, Samsung E-Mail** und andere Android-Apps haben keine automatische Einrichtung für eigene Domains
  (Android kennt kein Gegenstück zum Apple-Konfigurationsprofil). Dafür gibt es die **Einrichtungsseite**
  `https://<public_host>/setup?email=<adresse>` mit allen Werten und kurzen Anleitungen, auf Deutsch oder
  Englisch je nach Browsersprache, nur über HTTPS. Im Panel: *Vorschau* → Client *Android* → Link
  weitergeben.

## Apple-Profile signieren

Mit `profile_signing => true`:

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php signing
```

Danach zeigt iOS beim Installieren „Signiert von <public_host>“ und „Überprüft“. Status und Ablaufdatum
stehen auf der Info-Seite. Schlägt das Signieren einmal fehl, wird das Profil unsigniert ausgeliefert
(Hinweis im Error-Log des PHP-Pools).

## Zertifikat für autoconfig.&lt;domain&gt; und autodiscover.&lt;domain&gt;

Mit `autoconfig_tls => true` (und für Outlook `autodiscover_tls`, siehe [Konfiguration](konfiguration.md)):

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php certs
```

Nimmt nur Domains auf, deren `autoconfig`-Eintrag schon auf den Server zeigt; neue Domains kommen beim
nächsten täglichen Lauf (`/etc/cron.d/ispconfig-autodiscover`) dazu. Jede Änderung der Namensliste ist eine
Neuausstellung (`acme.sh --issue --force`); damit ein Kunde durch An- und Abmelden von Maildomains nicht das
Let's-Encrypt-Limit für alle verbraucht, sind höchstens 5 Ausstellungen in 7 Tagen erlaubt (Zeitpunkte in
`/etc/ispconfig-autodiscover/ssl/autoconfig.issued`), danach meldet `certs` „postponed“ und versucht es am
nächsten Tag wieder. Nach einer Neuausstellung schreibt `certs` den vhost über `enable` neu (die Namen im
HTTPS-Block); schlägt das fehl, bleibt die Marke `ssl/autoconfig.pending` liegen, der Check warnt, und der
nächste tägliche Lauf holt das Neuschreiben nach. Der alte acme.sh-Eintrag wird erst entfernt, wenn das
neue Zertifikat installiert ist, damit das bisherige bei einem Fehlschlag weiter verlängert wird. Status und abgedeckte Namen stehen auf
der Info-Seite. Höchstens 100 Namen (Grenze von Let's Encrypt), domainweise gezählt: alle Namen einer Domain
oder keiner; die Domains darüber meldet `certs`, sie bleiben beim SRV- bzw. HTTP-Weg.

Der tägliche Check vergleicht Zertifikat und DNS (`shared cert`): zeigt ein `autoconfig`- oder
`autodiscover`-Name schon auf den Server, steht aber noch nicht im Zertifikat, warnt er und nennt die
Namen; die DNS-Seite zeigt dieselben Domains blau als „Zertifikat ausstehend“, und die Vorschau sagt es,
wenn sie deshalb den öffentlichen Host statt des Kundennamens fragen musste. Sobald das Zertifikat den
Namen hat, fragt die Vorschau wie der Client den Kundennamen selbst (`https://autodiscover.kunde.de/…`),
mit echter Zertifikatsprüfung.

## ISPConfig bereinigt fremde Zertifikate

ISPConfig 3.3 hat in der Server-Konfiguration (System → Server-Konfiguration → Web) die Option
**„Unbenutzte Let's-Encrypt-Zertifikate automatisch bereinigen“**, standardmäßig an, zusammen mit
**„Zertifikat vor dem Löschen widerrufen“**, ebenfalls standardmäßig an. Der wöchentliche Cron
`800-letsencrypt_cleanup` (Sonntagnacht) hält nur die Zertifikate aktiver Websites für benutzt und
**widerruft und löscht jedes andere acme.sh-Zertifikat** – also genau die der Extension: das
TLS-Zertifikat eines eigenen `public_host`, das Signierzertifikat und das für `autoconfig.<domain>`. Die
Kopien unter `/etc/ispconfig-autodiscover/ssl/` bleiben liegen, der Webserver liefert dann ein
widerrufenes Zertifikat aus, und `acme.sh` kennt die Einträge nicht mehr.

Geschützt sind nur Namen in **„Domains, die nie bereinigt werden“** (`le_auto_cleanup_denylist`,
kommagetrennte Globs, `[server_name]` steht für den Servernamen). `cli.php enable` (auch nach `certs`
und `signing`) trägt `public_host` und `autoconfig.*` dort ein; `cli.php check` warnt, wenn sie fehlen,
und meldet ein widerrufenes Zertifikat als Fehler. Die CRL wird nur geglaubt, wenn ihre Signatur gegen das
Aussteller-Zertifikat aus der Kette stimmt und ihr „Next Update“ noch nicht erreicht ist (die URL ist
unverschlüsseltes HTTP, eine alte echte CRL von vor dem Widerruf zählt nicht); höchstens 4 MB, 10 Sekunden
je CRL, keine Weiterleitungen, nur die http(s)-URL aus dem Zertifikat. Ohne ausgehendes HTTP steht am Zertifikat nur „revocation not checked“. Beim `purge` werden die Einträge wieder entfernt.

### Zertifikate neu ausstellen

Ist ein Zertifikat widerrufen (Check: `REVOKED`), zuerst die Liste prüfen (sonst passiert es am nächsten
Sonntag wieder), dann neu ausstellen. Die acme.sh-Einträge sind nach einer Bereinigung weg, ein normales
`--issue` genügt:

```sh
# TLS für einen eigenen public_host (die Extension stellt dieses Zertifikat nicht selbst aus)
/root/.acme.sh/acme.sh --issue -d autodiscover.hoster.tld -w /usr/local/ispconfig/interface/acme --server letsencrypt
/root/.acme.sh/acme.sh --install-cert -d autodiscover.hoster.tld --ecc \
  --fullchain-file /etc/ispconfig-autodiscover/ssl/autodiscover.hoster.tld.crt \
  --key-file /etc/ispconfig-autodiscover/ssl/autodiscover.hoster.tld.key \
  --reloadcmd "systemctl reload nginx"
# Signierzertifikat: stellt neu aus, sobald der acme.sh-Eintrag fehlt
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php signing
# autoconfig.<domain>: certs erneuert nur bei geänderter Namensliste – die Kopie beiseitelegen erzwingt es
mv /etc/ispconfig-autodiscover/ssl/autoconfig.crt /root/autoconfig.crt.alt
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php certs
```

## Antworten und ihre Bedeutung

| Antwort | Bedeutung |
|---|---|
| 200 mit XML | alles in Ordnung |
| 404 `Unknown mail domain` | Domain ist keine aktive Maildomain in ISPConfig, hat kein eigenes Postfach (z. B. eine Alias-Domain), oder das **Postfach zur Adresse gibt es nicht** (auch eine Weiterleitung ist keins) |
| Outlook: `<ErrorCode>600</ErrorCode>` | dasselbe für Outlook |
| 404 ohne Text | Pfad oder Hostname wird nicht bedient (z. B. Apple-Profil über HTTP) |
| 302 auf `https://HOST/…` | Outlook über HTTP, wird bewusst auf HTTPS umgeleitet |
| 403 `HTTPS required` | Apple-Profil bzw. Autodiscover v2 über HTTP; mit Zusatz `autoconfig_http is off`: Thunderbird-Autoconfig über HTTP, siehe [Konfiguration](konfiguration.md) |
| 503 `Temporarily unavailable` | Remote-API nicht erreichbar oder Login falsch, siehe Logs |
| 429 `Too many requests` | zu viele Anfragen von dieser Adresse (`rate_limit`); `Retry-After` sagt, wie viele Sekunden bis zur nächsten erlaubten Anfrage. Im Log einmal pro Zeitfenster: `autodiscover: rate limit reached for <IP>` |

## DNS-Seite: Zwischenspeicher

Die Seite *DNS-Einträge* fragt pro Domain fünf Einträge mit sieben DNS-Abfragen live ab; ohne gefüllten Resolver-Cache dauert
das einige Sekunden. Die Ergebnisse werden deshalb 10 Minuten pro Admin-Sitzung wiederverwendet (Suchen,
Filtern und Sortieren ohne neue Abfragen). Oben steht, wann geprüft wurde; **DNS neu prüfen** fragt sofort
neu ab, z. B. nach dem Eintragen beim DNS-Anbieter. Domains ohne Postfach werden nur bei Filter *Alle*
geprüft.

## Logs

| Was | Wo |
|---|---|
| Was der Installer getan hat (jeder Schritt, auch Sicherung und Purge) | `/var/log/ispconfig-autodiscover.log` |
| Fehler beim Aktivieren (Zertifikat, PHP, Konfigurationstest, Reload) | Ausgabe von `cli.php`, `/var/log/ispconfig-autodiscover.log` und `/var/log/ispconfig/ispconfig.log` (Zeilen mit `autodiscover:`) |
| Fehler des Responders (API, Login) | Error-Log des Webservers (Apache) bzw. von PHP-FPM (nginx), Zeilen mit `autodiscover:` |

ISPConfig schreibt standardmäßig nur Fehler ins Log (`log_priority = 2`). Hinweise der Stufe *Warning*,
z. B. abgewiesene API-Aufrufe (`REMOTE-LIB DENY`), erscheinen erst mit `log_priority = 1` in
`/usr/local/ispconfig/server/lib/config.inc.php` bzw. `…/interface/lib/config.inc.php`.

## Fehlersuche

**503 bei jeder Anfrage**
- `api_url`, `api_user`, `api_password` in `config.php` prüfen.
- `SSL certificate problem` im Log: Panel-Zertifikat ungültig oder nach einem Wechsel noch nicht gepinnt – Extension neu aktivieren (`cli.php enable`).
- *System → Entfernte Benutzer → autodiscover*: Zugriff aktiv, Funktion *Autodiscover functions*,
  IP `127.0.0.1,::1`.
- Zu viele Fehlversuche sperren die IP `127.0.0.1` für 5 Minuten für **alle** lokalen API-Nutzer
  (auch z. B. das Roundcube-Plugin). Erst die Zugangsdaten korrigieren, dann warten.
- Passwort neu setzen: `config.php` löschen und Extension neu aktivieren – der Remote-User bekommt ein neues
  Passwort, eigene Änderungen an `config.php` gehen dabei verloren.

**Thunderbird bekommt die Website statt der Konfiguration (nginx)**
Website mit Auto-Subdomain `*`, siehe [DNS](dns.md#stolperfalle-nginx-website-mit-kundede).

**Outlook fragt nach Zertifikat oder findet nichts**
- `dig SRV _autodiscover._tcp.kunde.de` muss auf `public_host` zeigen.
- Das Zertifikat von `https://public_host` muss für diesen Namen gültig sein.
- **Aktuelle Outlook-Versionen** – das neue Outlook für Windows und Outlook aus Microsoft 365 – fragen bei
  IMAP-Konten zuerst Microsoft-Dienste ab und werten die Autodiscover-Antwort des Servers meist nicht aus.
  Das ist kein Fehler der Extension; die Vorschau zeigt, dass der Server korrekt antwortet. Dort das Konto
  manuell als IMAP-Konto einrichten – die Werte stehen im Panel unter *Autodiscover → Info*. Zuverlässig
  automatisch funktioniert es mit dem klassischen Outlook (Desktop).

**vhost fehlt nach dem Aktivieren**
`cli.php enable` gibt den Grund aus und endet mit Exit-Code 1; er steht auch im `ispconfig.log`: fehlendes Zertifikat, fehlender PHP-Socket/Starter oder fehlgeschlagener
Konfigurationstest. Der Webserver läuft in diesem Fall unverändert weiter.

## Sicherung zurückspielen

Vor `install`, `uninstall` und `purge` legt `cli.php` eine Sicherung an (siehe
[Installation](installation.md#sicherung-und-protokoll)). Zurückspielen, z. B. nach einem missglückten Update:

```sh
cd /var/backups/ispconfig-autodiscover/<Datum-Uhrzeit>
tar -xzf files.tar.gz -C /                       # alles, oder einzelne Pfade angeben
gunzip < dbispconfig.sql.gz | mysql dbispconfig
systemctl restart apache2   # bzw. httpd / nginx, und den PHP-FPM-Dienst
```

## Update

Neue Version aus dem Repository erneut deployen:

```sh
tools/deploy.sh root@server.example.com
```

`config.php`, Cache und Remote-User bleiben erhalten; Responder und vhost werden neu geschrieben.

Nach einem **ISPConfig-Update** zeigt `cli.php check` (bzw. die Info-Seite am nächsten Tag), ob die
Extension noch zu ISPConfig passt. Routine danach: `cli.php check`, und wenn Kunden das Modul haben,
`cli.php client-access on` – der Updater schreibt `interface/lib/config.inc.php` neu, und der Eintrag für
neue Kunden ist dann weg (3.3.3p2 am 2026-11-24 so erlebt). Wer das nicht von Hand machen will, setzt
`'client_access_auto' => true` in `config.php`, dann erledigt es der tägliche Check.

**ISPConfig-Updates** (`ispconfig_update.sh`) sollten die Extension nicht berühren: Laut Code des Updaters
kopiert er nur die mitgelieferten Dateien über die Installation und löscht keine fremden Verzeichnisse;
das Extension-Verzeichnis, der Responder und der vhost liegen außerhalb, und das Panel-Modul ist kein Teil
der ISPConfig-Dateien, wird also nicht überschrieben.
Praktisch getestet ist das noch nicht – nach einem ISPConfig-Update kurz mit curl prüfen.

## Deaktivieren

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php disable
```

Entfernt das Panel-Modul und schaltet den vhost ab (Webserver-Reload). Konfiguration,
Responder und Remote-User bleiben; `enable` stellt alles wieder her.

## Entfernen

Vom eigenen Rechner aus:

```sh
tools/remove.sh root@server.example.com               # alles, mit zwei Sicherheitsfragen
tools/remove.sh root@server.example.com --keep-config # nur deinstallieren
```

**Alles entfernen** (`cli.php purge`) zeigt zuerst die Liste und stellt dann **zwei Fragen**, damit das nicht
aus Versehen oder auf dem falschen Server passiert: erst `yes` ausschreiben (`y` oder Enter reichen nicht),
dann den **Hostnamen des Servers** eintippen. Erst danach wird entfernt:

- die eigenen Zertifikate aus acme.sh (TLS für einen eigenen `public_host`, Signier-Zertifikat,
  Zertifikat für `autoconfig.<domain>`) – sie werden dann nicht mehr verlängert. Gelöscht wird nur, was
  acme.sh in die Verzeichnisse der Extension installiert; das Panel-Zertifikat und Website-Zertifikate von
  ISPConfig bleiben immer, auch wenn sie denselben Namen tragen.
- den Remote-User `autodiscover` samt Sitzungen, auf dem Master auch die Remote-User der anderen Server
  (`autodiscover_s<id>`) und die Tabelle `autodiscover_provision`; auf einem anderen Server wird nur
  gemeldet, welcher Remote-User auf dem Master übrig bleibt
- das Modul `autodiscover` aus den Einstellungen der Panel-Benutzer
- die Extension selbst: vhost, PHP-FPM-Pool, Benutzer `ispautodiscover`, Responder, Cache, Cron-Job,
  Panel-Modul, Extension-Verzeichnis
- `/etc/ispconfig-autodiscover` (Konfiguration mit API-Passwort, Zertifikate)

Direkt auf dem Server: `php /usr/local/ispconfig/extensions/autodiscover/install/cli.php purge` (braucht ein
Terminal für die Fragen). Ohne Terminal, z. B. in Skripten, nur mit
`--confirm-host=<hostname des servers>` – der Name muss exakt stimmen.

**Nur deinstallieren** (`cli.php uninstall` bzw. `--keep-config`) lässt Konfiguration, Remote-User und
Zertifikate stehen, damit eine spätere Installation sie wiederverwendet.

**In beiden Fällen bleiben** die DNS-Einträge beim DNS-Anbieter (`_autodiscover._tcp`, `autoconfig`,
SRV-Einträge) – dort von Hand löschen.

## Status

Die Seite *Autodiscover → Info* zeigt Version, Erreichbarkeit, Zertifikate und – auf dem Master eines
Multiserver-Setups – unter **Weitere Server**, ob die anderen Webserver ihre API-Zugangsdaten schon
abgeholt haben (mit Remote-User, erlaubten IP-Adressen und dem nächsten Schritt).


```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php status
```
