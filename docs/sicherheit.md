# Sicherheit

## Was öffentlich ist

Der Responder ist absichtlich ohne Anmeldung erreichbar (so funktioniert Autodiscover). Jeder kann
erfahren:

- ob eine Domain auf diesem Server als Maildomain **mit mindestens einem Postfach** gehostet wird
  (Maildomains ohne Postfach, z. B. reine Weiterleitungsdomains, werden nicht beantwortet),
- welcher Mailserver-Hostname und welche Ports dafür gelten.

Nicht preisgegeben wird, ob ein **Postfach** existiert (die Antwort ist für jede Adresse einer Domain gleich)
und – in der Standardeinstellung – kein eigener Login-Name.

## Schutzmaßnahmen

| Risiko | Maßnahme |
|---|---|
| Gefälschte Einstellungen leiten Passwörter auf fremde Server um | Cache nur in APCu oder in einem Verzeichnis, das dem PHP-User gehört (0700); Eigentümer und Rechte werden bei jedem Zugriff geprüft, gespeichert wird JSON (kein `unserialize`). Gemeinsame Verzeichnisse wie `/tmp`, auf die z. B. Kunden-Websites schreiben können, werden abgelehnt. |
| Manipulation über unverschlüsseltes HTTP | Port 80 liefert nur Thunderbird-Autoconfig. Outlook wird auf die feste HTTPS-Adresse umgeleitet (Ziel kommt aus der Konfiguration, nie aus der Anfrage), Apple-Profile und Autodiscover v2 nur über HTTPS. Umgesetzt im vhost und zusätzlich im Responder. |
| Missbrauch des API-Zugangs | Remote-User darf nur `autodiscover_lookup` aufrufen, nur von `127.0.0.1`/`::1`. Die Funktion liest nur. Kunden-Logins der Remote-API werden abgewiesen, weil die Funktion mandantenübergreifend liest. |
| Last auf Panel und Datenbank | Eine API-Session wird wiederverwendet; bekannte Domains kommen aus dem Cache. Unbekannte Domains werden nicht gecacht, der Cache bleibt so auf die Zahl der Maildomains begrenzt. |
| Injection | Adressen und Hostnamen werden streng validiert (inkl. IDN), alle Ausgaben XML-escaped, eingehendes XML wird nicht geparst (kein XXE), SQL nur mit Platzhaltern. |
| Unerwartete Eingaben | Nur Strings werden als Parameter akzeptiert, Request-Body auf 64 KB begrenzt, nur die Autodiscover-Pfade erreichen PHP. |
| Panel-Seiten | Nur für Administratoren (`is_admin()` zusätzlich zur Modul-Freigabe). Alle Ausgaben escaped, Such- und Sortierparameter über Whitelists, keine schreibenden Aktionen (daher kein CSRF-Risiko). *Vorschau* und *Info* stellen Anfragen vom Server aus, aber nur an `127.0.0.1` (per `CURLOPT_RESOLVE`) mit einem Hostnamen aus einer validierten Adresse bzw. `public_host`, ohne Weiterleitungen – kein SSRF auf beliebige Ziele. Werte aus fremdem DNS (z. B. ein falscher SRV-Eintrag eines Kunden) werden nur escaped angezeigt. |
| Kaputte Webserver-Konfiguration | vhost wird erst nach erfolgreichem `nginx -t` / `apache2ctl -t` aktiviert. |

## Eigene Login-Namen

Mit *Abweichenden Login Namen erlauben* kann ein Postfach einen Login-Namen haben, der nicht die Adresse ist.
Diesen Namen öffentlich auszugeben würde Angreifern das Raten des Benutzernamens ersparen. Deshalb ist
`expose_custom_login` standardmäßig aus; Clients bekommen die Adresse als Benutzernamen und der Benutzer
korrigiert ihn bei Bedarf. Wer die Ausgabe einschaltet, bekommt den Login-Namen pro Postfach (ohne Cache).

## Bekannte Grenzen

- **Kein Rate-Limiting** im Responder. Bei Bedarf im Webserver ergänzen (nginx `limit_req`, Apache
  mod_evasive o. ä.).
- `config.php` ist für die Gruppe `ispapps` lesbar, in der auch der Webserver-User ist. Der enthaltene
  Remote-User kann aber nur `autodiscover_lookup` von localhost aufrufen.
- Das Apple-Profil ist **nicht signiert**; iOS/macOS zeigt „Nicht überprüft“.
- Zu viele fehlgeschlagene API-Logins sperren `127.0.0.1` für 5 Minuten für alle lokalen API-Nutzer
  (Verhalten von ISPConfig).
