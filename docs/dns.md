# DNS

![Panel-Seite DNS-Einträge](images/panel-dns.png)

Pro Maildomain (Beispiel `kunde.de`, Server `mail.hoster.tld`, `public_host` = `mail.hoster.tld`):

```
_autodiscover._tcp.kunde.de.  SRV   0 0 443 mail.hoster.tld.   ; Outlook
autoconfig.kunde.de.          CNAME mail.hoster.tld.           ; Thunderbird
_imaps._tcp.kunde.de.         SRV   0 1 993 mail.hoster.tld.   ; RFC 6186, IMAP
_submissions._tcp.kunde.de.   SRV   0 1 465 mail.hoster.tld.   ; RFC 8314, SMTP mit TLS
_submission._tcp.kunde.de.    SRV   0 1 587 mail.hoster.tld.   ; RFC 6186, SMTP mit STARTTLS
```

Die Panel-Seite *Autodiscover → DNS records* erzeugt genau diese Liste mit den echten Hostnamen.
Alle Einträge prüft sie live; die für den Client nötigen sind mit ✔/✘ markiert, die übrigen optional (grau, wenn sie fehlen).

## Outlook ohne Rückfrage (`autodiscover_tls`)

Der SRV-Eintrag leitet Outlook von `kunde.de` auf `mail.hoster.tld`, also auf eine fremde Domain. Klassisches
Outlook fragt deshalb einmal pro Profil „Allow this website to configure … server settings?“ (abhakbar mit
„Don't ask me again“). Wer das seinen Kunden ersparen will, setzt `'autodiscover_tls' => true`
(siehe [Konfiguration](konfiguration.md)): `autodiscover.<domain>` kommt dann in das Sammelzertifikat, und die
DNS-Seite empfiehlt stattdessen

```
autodiscover.kunde.de.        CNAME mail.hoster.tld.           ; Outlook, ohne Rückfrage
_autodiscover._tcp.kunde.de.  SRV   0 0 443 mail.hoster.tld.   ; optional, Rückfall
```

Outlook bleibt dann auf dem Namen des Kunden, das Zertifikat passt, keine Rückfrage. Der Preis ist ein
Zertifikatsname je Kundendomain, derselbe wie für Thunderbird; `cli.php certs` holt beide zusammen.

Zwei Dinge beim Umstellen: Sobald die Option an ist, gelten alle Domains, die bisher nur den SRV-Eintrag
haben, auf der DNS-Seite als unvollständig, obwohl Outlook über den SRV weiter funktioniert; der CNAME ist
jetzt der empfohlene Weg. Und ein frisch gesetzter CNAME zeigt zunächst „Zertifikat ausstehend“ (blau): der
Name kommt erst mit dem nächsten täglichen Lauf ins Sammelzertifikat, bis dahin bekäme Outlook darauf einen
Zertifikatsfehler. Wer nicht warten will, ruft `cli.php certs` auf. Das Sammelzertifikat fasst 100 Namen,
also 50 Domains mit beiden Präfixen; darüber hinausgehende Domains meldet `certs` und `check`, sie bleiben
beim SRV-Weg.

## Warum so?

| Eintrag | Grund |
|---|---|
| `_autodiscover._tcp` SRV | Outlook fragt zuerst `https://kunde.de/autodiscover/…` und `https://autodiscover.kunde.de/…`. Beides hätte ein Zertifikat für die Kundendomain gebraucht. Der SRV-Eintrag leitet Outlook auf **einen** Host mit **einem** Zertifikat um. Outlook fragt dabei einmalig, ob es dem Server vertrauen soll – das ist normal. |
| `autoconfig` CNAME | Thunderbird (auch für Android) fragt `autoconfig.kunde.de`, zuerst per HTTPS, dann per HTTP. Über HTTP antwortet die Extension nur mit `autoconfig_http => true` (Legacy, auf dem Netzweg manipulierbar). Der vorgesehene Weg ist `autoconfig_tls`: die Extension holt ein Zertifikat für alle `autoconfig.<domain>`, die auf den Server zeigen, und antwortet per HTTPS – Voraussetzung ist genau dieser Eintrag. Ein A-/AAAA-Eintrag auf dieselbe IP funktioniert genauso. |
| SRV für IMAP/Submission | Standardisierter Weg (RFC 6186/8314), den manche Clients zusätzlich nutzen. Schadet nicht. |

Das Ziel der IMAP/Submission-Einträge muss der Name sein, auf den das **Mailserver-Zertifikat** ausgestellt
ist, sonst warnen die Clients. Die Extension nimmt den Hostnamen aus der ISPConfig-Serverkonfiguration oder,
wenn das Zertifikat auf einen anderen Namen lautet, die Zuordnung aus `mail_hosts`
(siehe [Konfiguration](konfiguration.md)). Die Panel-Seite zeigt bereits den richtigen Namen.

## Welche Domains?

Nur Maildomains **mit mindestens einem Postfach** brauchen die Einträge – ohne Postfach kann sich niemand
anmelden. Der Responder antwortet auch nur für diese Domains, und bei Anfragen mit Adresse nur, wenn es
das **Postfach gibt**. Die Panel-Seite zeigt standardmäßig nur sie
an (Filter *Postfächer: mit Postfach / Alle*).

## Alias-Domains

Einstellungen gibt es nur für **echte Postfächer**. Eine Alias-Domain (`@alias.de` → `@kunde.de`) hat keine
eigenen Postfächer und bekommt deshalb nichts – wie eine Weiterleitung. Für sie sind keine
Autodiscover-Einträge nötig; eingerichtet wird das Konto mit der Adresse der echten Domain (`max@kunde.de`).
Die DNS-Seite führt Alias-Domains nur unter dem Filter *Alle* (mit 0 Postfächern), das Zertifikat für
`autoconfig.<domain>` enthält sie nicht.

## Stolperfalle nginx: Website mit `*.kunde.de`

Hat eine Website in ISPConfig die Auto-Subdomain `*`, beantwortet nginx `autoconfig.kunde.de` mit dieser
Website, weil ein Wildcard-Name Vorrang vor dem regulären Ausdruck der Extension hat. Abhilfe:
Auto-Subdomain auf `www` stellen oder statt `autoconfig` nur die SRV-Einträge nutzen.
Unter Apache tritt das nicht auf (die Extension wird vor den Websites geladen).
