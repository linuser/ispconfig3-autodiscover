# Konfiguration

Datei: `/etc/ispconfig-autodiscover/config.php` (root:ispapps, 0640). Sie wird beim ersten Aktivieren aus
`autodiscover/conf/config.sample.php` erzeugt und danach **nie überschrieben**.
Nach Änderungen an `public_host` oder `mail_hosts` die Extension neu aktivieren, damit der vhost neu geschrieben wird:

```sh
php /usr/local/ispconfig/extensions/autodiscover/install/cli.php enable
```

Alle anderen Werte wirken sofort.

## Optionen

| Option | Standard | Bedeutung |
|---|---|---|
| `public_host` | Hostname des Servers | Host, den Clients per HTTPS erreichen: Ziel von `_autodiscover._tcp` und `autoconfig`, Name im Zertifikat. |
| `api_url` | `https://<hostname>:8080/remote/json.php` | ISPConfig Remote JSON API. |
| `api_user` | `autodiscover` | Remote-User, braucht nur *Autodiscover functions*. |
| `api_password` | zufällig | Passwort des Remote-Users. |
| `api_verify_tls` | `true` | Zertifikat des Panels prüfen. Nicht abschalten. |
| `api_ca` | `/etc/ispconfig-autodiscover/api-ca.crt` | Vertrauensanker für die API-Verbindung, wenn die Datei existiert. Der Installer legt dort ein selbstsigniertes Panel-Zertifikat ab (und entfernt die Datei wieder, sobald das Panel ein richtiges Zertifikat hat). |
| `api_resolve` | `<hostname>:8080:127.0.0.1` | Verbindet lokal, prüft das Zertifikat aber gegen den Hostnamen (curl `--resolve`). |
| `mail_hosts` | automatisch | Mail-Hostname für die Clients, wenn er vom Server-Hostnamen abweicht: `['server.hoster.tld' => 'mail.hoster.tld']`. Muss der Name im IMAP/SMTP-Zertifikat sein. Beim ersten Aktivieren liest der Installer das Postfix-Zertifikat (`smtpd_tls_cert_file`) und trägt die Zuordnung ein, wenn der Server-Hostname nicht darin steht. Änderungen wirken im Responder sofort (nach Ablauf von `cache_ttl`), für die Panel-Seite nach erneutem `enable`. |
| `ports` | 993 / 465 / 587 | IMAPS, SMTP mit TLS (submissions), SMTP mit STARTTLS (submission). |
| `display_name` | `E-Mail {domain}` | Anzeigename des Kontos bzw. Profils. |
| `expose_custom_login` | `false` | Eigene Login-Namen (*System → Systemkonfiguration → Einstellungen*, Reiter *Mail*: „Abweichenden Login Namen erlauben“) an Clients ausgeben. Aus: Clients bekommen die Adresse als Benutzernamen. Siehe [Sicherheit](sicherheit.md#eigene-login-namen). |
| `cache_dir` | `/var/lib/ispconfig-autodiscover` | Cache, API-Session und Rate-Limit-Zähler. Muss dem PHP-User gehören, Rechte 0700, sonst wird nicht gecacht und nicht begrenzt. Bewusst kein APCu: dessen Speicher gehört dem PHP-FPM-Master und ist für alle Pools sichtbar, also auch für jede Kunden-Website. |
| `cache_ttl` | `300` | Sekunden, die eine Domain im Cache bleibt. |
| `rate_limit` | `[60 => 30, 3600 => 300]` | Anfragen je Client-Adresse (IPv6: je /64, zusätzlich je /48 mit dem 16-fachen Limit, damit das Durchwechseln von /64-Netzen die Quote nicht endlos vervielfacht) und Zeitfenster in Sekunden; darüber `429`. `[]` schaltet ab. Braucht `cache_dir`. Fehlt der Eintrag (ältere `config.php`), gelten die Standardwerte. |
| `rate_limit_exempt` | `['127.0.0.1', '::1']` | Adressen ohne Limit; Vorschau und Info-Seite fragen vom Server selbst. |
| `client_access_auto` | `false` | `true`: Der tägliche Check trägt `autodiscover` nach einem ISPConfig-Update wieder in `$conf['interface_modules_enabled']` von `interface/lib/config.inc.php` ein (nur auf dem Master, nur solange Kunden das Modul haben, mit Sicherung und `php -l`). `false`: Der Check warnt nur, `cli.php client-access on` erledigt es. |
| `shared_pool` | `false` | Ohne eigenen PHP-FPM-Pool (Apache nur mit mod_fcgid, oder ein Pool, der nicht startet) bricht `enable` ab. `true` erlaubt den gemeinsamen Pool `apps`: `config.php` wird für die Gruppe `ispapps` lesbar (phpMyAdmin, Roundcube), der Signierschlüssel bleibt root-only, Apple-Profile kommen unsigniert. |
| `profile_signing` | `false` | Apple-Profile signieren: iOS/macOS zeigen „Signiert von <public_host>“ und „Überprüft“ statt „Nicht signiert“. `cli.php signing` holt dafür per acme.sh ein **eigenes** Let's-Encrypt-Zertifikat für `public_host` mit RSA-Schlüssel (getrennt vom TLS-Schlüssel des vhosts); acme.sh verlängert es und setzt dabei die Rechte neu. Nach dem Einschalten einmal `cli.php signing` aufrufen. |
| `signing_dir` | `/etc/ispconfig-autodiscover/signing` | Zertifikat, Schlüssel und Zwischenzertifikat für das Signieren (root und die Gruppe des Pools, normalerweise `ispautodiscover`, 0750/0640; mit `shared_pool` bleibt der Schlüssel root-only). |
| `autoconfig_tls` | `false` | HTTPS für `autoconfig.<domain>`: `cli.php certs` (täglich per Cron) holt per acme.sh **ein** Let's-Encrypt-Zertifikat für `autoconfig.<domain>` aller Maildomains mit Postfach, deren Eintrag auf diesen Server zeigt, und stellt es nur neu aus, wenn sich die Liste ändert. Thunderbird für Android übernimmt Einstellungen nur dann als „verifiziert“, wenn sie per HTTPS kommen (oder über einen DNSSEC-signierten MX). Braucht `/root/.acme.sh/acme.sh`. Nach dem Einschalten `cli.php certs` einmal von Hand aufrufen. |
| `autodiscover_tls` | `false` | Outlook auf dem **eigenen** Namen des Kunden: `autodiscover.<domain>` kommt mit in das Sammelzertifikat (gleicher Mechanismus wie `autoconfig_tls`, gleiche Datei `ssl/autoconfig.crt`), der vhost beantwortet dort die Outlook-Pfade, und die DNS-Seite empfiehlt statt des SRV-Eintrags einen CNAME `autodiscover.kunde.de → public_host`. Hintergrund: Über den SRV-Eintrag landet Outlook auf einer fremden Domain und fragt einmal pro Profil „Allow this website to configure … server settings?“. Auf dem eigenen Namen fragt es nicht. Der SRV-Eintrag bleibt als Rückfall optional. Nach dem Einschalten `cli.php certs` einmal von Hand aufrufen; die Namen werden erst aufgenommen, wenn der CNAME auf diesen Server zeigt. |
| `autoconfig_http` | `false` | Thunderbird-Autoconfig über unverschlüsseltes HTTP (Port 80). Aus: `autoconfig.<domain>` antwortet nur per HTTPS, also mit `autoconfig_tls`. An: Legacy-Betrieb, auf dem Netzweg können die Servernamen ausgetauscht werden. `cli.php check` warnt, wenn keiner der beiden Wege an ist. |

## Eigener Hostname und Zertifikat

Standard ist der Hostname des Servers mit dem Zertifikat des Panels
(`/usr/local/ispconfig/interface/ssl/ispserver.crt`), das ISPConfig ohnehin aktuell hält.

Ein **eigener Name** wie `autodiscover.hoster.tld` ist empfehlenswert, sobald der Server-Hostname auf
Port 443 für etwas anderes gebraucht wird (z. B. eine Landingpage). So wurde es auf server.hoster.tld gemacht:

1. DNS: `autodiscover.hoster.tld` A (und AAAA) auf den Server.
2. Zertifikat mit acme.sh über den ACME-Pfad, den der Port-80-vhost der Extension bereitstellt
   (`/usr/local/ispconfig/interface/acme`), mit automatischer Erneuerung über den acme.sh-Cron:
   ```sh
   /root/.acme.sh/acme.sh --issue -d autodiscover.hoster.tld -w /usr/local/ispconfig/interface/acme --server letsencrypt
   mkdir -m 700 -p /etc/ispconfig-autodiscover/ssl
   /root/.acme.sh/acme.sh --install-cert -d autodiscover.hoster.tld --ecc \
     --fullchain-file /etc/ispconfig-autodiscover/ssl/autodiscover.hoster.tld.crt \
     --key-file /etc/ispconfig-autodiscover/ssl/autodiscover.hoster.tld.key \
     --reloadcmd "systemctl reload nginx"
   ```
3. `public_host` in `config.php` ändern und neu aktivieren (`cli.php enable`). Das trägt den Namen auch in
   die ISPConfig-Liste „Domains, die nie bereinigt werden“ ein – ohne das widerruft ISPConfig das
   Zertifikat am nächsten Sonntag (siehe [Betrieb](betrieb.md#ispconfig-bereinigt-fremde-zertifikate)).
4. Die `_autodiscover._tcp`-Einträge der Maildomains auf den neuen Namen zeigen lassen – die Panel-Seite
   markiert alte Ziele als „zeigt woandershin“.

Fehlt das Zertifikat, wird kein vhost angelegt (Hinweis im ISPConfig-Log).

Achtung: Der vhost beansprucht `public_host` auf Port 80 und 443. Beansprucht ein anderer vhost denselben
Namen – eine Website in ISPConfig **oder eine Datei in `/etc/nginx/conf.d`**, die vor `sites-enabled` geladen
wird –, gewinnt der andere, und Outlook/Apple bekommen dessen Seiten. Die Info-Seite zeigt das unter
*Erreichbarkeit*, die Vorschau mit einem Hinweis.
