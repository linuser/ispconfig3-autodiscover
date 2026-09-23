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
| `api_resolve` | `<hostname>:8080:127.0.0.1` | Verbindet lokal, prüft das Zertifikat aber gegen den Hostnamen (curl `--resolve`). |
| `mail_hosts` | automatisch | Mail-Hostname für die Clients, wenn er vom Server-Hostnamen abweicht: `['server.hoster.tld' => 'mail.hoster.tld']`. Muss der Name im IMAP/SMTP-Zertifikat sein. Beim ersten Aktivieren liest der Installer das Postfix-Zertifikat (`smtpd_tls_cert_file`) und trägt die Zuordnung ein, wenn der Server-Hostname nicht darin steht. Änderungen wirken im Responder sofort (nach Ablauf von `cache_ttl`), für die Panel-Seite nach erneutem `enable`. |
| `ports` | 993 / 465 / 587 | IMAPS, SMTP mit TLS (submissions), SMTP mit STARTTLS (submission). |
| `display_name` | `E-Mail {domain}` | Anzeigename des Kontos bzw. Profils. |
| `expose_custom_login` | `false` | Eigene Login-Namen (*System → Systemkonfiguration → Einstellungen*, Reiter *Mail*: „Abweichenden Login Namen erlauben“) an Clients ausgeben. Aus: Clients bekommen die Adresse als Benutzernamen. Siehe [Sicherheit](sicherheit.md#eigene-login-namen). |
| `cache_dir` | `/var/lib/ispconfig-autodiscover` | Cache und API-Session, falls kein APCu geladen ist. Muss dem PHP-User gehören, Rechte 0700, sonst wird nicht gecacht. |
| `cache_ttl` | `300` | Sekunden, die eine Domain im Cache bleibt. |

## Eigener Hostname und Zertifikat

Standard ist der Hostname des Servers mit dem Zertifikat des Panels
(`/usr/local/ispconfig/interface/ssl/ispserver.crt`), das ISPConfig ohnehin aktuell hält.

Für einen anderen Namen, z. B. `autodiscover.hoster.tld`:

1. DNS für den Namen auf den Server zeigen lassen.
2. Zertifikat besorgen und ablegen als
   `/etc/ispconfig-autodiscover/ssl/autodiscover.hoster.tld.crt` und `….key`
   (Erneuerung muss selbst eingerichtet werden, z. B. acme.sh mit `--reloadcmd`).
3. `public_host` in `config.php` ändern, Extension neu aktivieren.

Fehlt das Zertifikat, wird kein vhost angelegt (Hinweis im ISPConfig-Log).

Achtung: Der vhost beansprucht `public_host` auf Port 80 und 443. Gibt es dafür schon eine Website in
ISPConfig, einen anderen Namen wählen.
