<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

declare(strict_types=1);

final class AutodiscoverResponse
{
	public function __construct(
		public readonly int $status,
		public readonly string $content_type,
		public readonly string $body,
		public readonly array $headers = [],
	) {
	}
}

/**
 * Maps client requests to configuration documents:
 *  - Thunderbird:  GET  /mail/config-v1.1.xml?emailaddress=...
 *                  GET  /.well-known/autoconfig/mail/config-v1.1.xml
 *  - Outlook:      POST /autodiscover/autodiscover.xml  (POX schema)
 *                  GET  /autodiscover/autodiscover.json (v2, points to v1)
 *  - Apple:        GET  /email.mobileconfig?email=...
 *
 * Over plain HTTP nothing is answered unless the operator turned autoconfig_http
 * on (Thunderbird legacy mode); Outlook is redirected to HTTPS, Apple refused, so a
 * network attacker cannot hand out a forged profile or forged settings on port 80.
 */
final class AutodiscoverResponder
{
	private const THUNDERBIRD_PATHS = ['/mail/config-v1.1.xml', '/.well-known/autoconfig/mail/config-v1.1.xml'];

	public function __construct(
		private readonly AutodiscoverLookup $lookup,
		private readonly array $cfg,
		private readonly ?AutodiscoverSigner $signer = null,
	) {
	}

	public function handle(string $method, string $path, array $query, string $body, string $host, bool $https, string $accept_language = '', string $user_agent = ''): AutodiscoverResponse
	{
		$path = strtolower(rtrim((string) parse_url($path, PHP_URL_PATH), '/'));

		if (!$https && $path === '/setup') {
			// Only over HTTPS, so nobody on the network can swap the server names; fixed target
			$email = self::email(self::param($query, 'email'));
			return new AutodiscoverResponse(302, 'text/plain', "Moved\n", [
				'Location' => $this->publicUrl('/setup' . ($email ? '?email=' . rawurlencode($email) : '')),
			]);
		}

		if (!$https && $path === '/autodiscover/autodiscover.xml') {
			// Outlook follows this after asking the user; the target is fixed, not taken from the request
			return new AutodiscoverResponse(302, 'text/plain', "Moved\n", [
				'Location' => $this->publicUrl('/autodiscover/autodiscover.xml'),
			]);
		}
		if (!$https && ($path === '/email.mobileconfig' || str_starts_with($path, '/autodiscover/autodiscover.json'))) {
			return new AutodiscoverResponse(403, 'text/plain', "HTTPS required\n");
		}
		// Thunderbird asks autoconfig.<domain> over HTTPS first, then HTTP. Over HTTP anyone on the
		// path can swap the server names; the password then goes, TLS-protected, to the wrong host.
		// So plain HTTP only when the operator turned it on (autoconfig_tls gives the HTTPS way).
		if (!$https && empty($this->cfg['autoconfig_http'])
			&& in_array($path, self::THUNDERBIRD_PATHS, true)) {
			return new AutodiscoverResponse(403, 'text/plain', "HTTPS required (autoconfig_http is off)\n");
		}

		try {
			return match (true) {
				in_array($path, self::THUNDERBIRD_PATHS, true)
					=> $this->thunderbird($query, $host),
				$path === '/autodiscover/autodiscover.xml'
					=> $this->outlook($method, $body),
				// also the path form current Outlook sends: /autodiscover/autodiscover.json/v1.0/<address>
				$path === '/autodiscover/autodiscover.json' || str_starts_with($path, '/autodiscover/autodiscover.json/')
					=> $this->outlookV2($query, $path),
				$path === '/email.mobileconfig'
					=> $this->apple($query, $user_agent, $accept_language),
				$path === '/setup'
					=> $this->setupPage($query, $accept_language),
				default => new AutodiscoverResponse(404, 'text/plain', "Not found\n"),
			};
		} catch (RuntimeException $e) {
			error_log('autodiscover: ' . $e->getMessage());
			return new AutodiscoverResponse(503, 'text/plain', "Temporarily unavailable\n");
		}
	}

	private function thunderbird(array $query, string $host): AutodiscoverResponse
	{
		$email = self::email(self::param($query, 'emailaddress'));
		// Without an address Thunderbird still sends the domain via the host name.
		if ($email === null && preg_match('/^autoconfig\.(.+)$/i', $host, $m)) {
			$email = self::email('%EMAILADDRESS%@' . $m[1], true);
		}
		$acc = $email ? $this->lookup->find($email) : null;
		if ($acc === null) {
			return new AutodiscoverResponse(404, 'text/plain', "Unknown mail domain\n");
		}
		$login = str_starts_with($email, '%EMAILADDRESS%@') ? '%EMAILADDRESS%' : $acc->login;

		$x = self::xml(...);
		$p = $this->cfg['ports'];
		$xml = <<<XML
			<?xml version="1.0" encoding="UTF-8"?>
			<clientConfig version="1.1">
			  <emailProvider id="{$x($acc->domain)}">
				<domain>{$x($acc->domain)}</domain>
				<displayName>{$x($this->displayName($acc))}</displayName>
				<displayShortName>{$x($acc->domain)}</displayShortName>
				<incomingServer type="imap">
				  <hostname>{$x($acc->imap_host)}</hostname>
				  <port>{$p['imaps']}</port>
				  <socketType>SSL</socketType>
				  <authentication>password-cleartext</authentication>
				  <username>{$x($login)}</username>
				</incomingServer>
				<outgoingServer type="smtp">
				  <hostname>{$x($acc->smtp_host)}</hostname>
				  <port>{$p['submissions']}</port>
				  <socketType>SSL</socketType>
				  <authentication>password-cleartext</authentication>
				  <username>{$x($login)}</username>
				</outgoingServer>
				<outgoingServer type="smtp">
				  <hostname>{$x($acc->smtp_host)}</hostname>
				  <port>{$p['submission']}</port>
				  <socketType>STARTTLS</socketType>
				  <authentication>password-cleartext</authentication>
				  <username>{$x($login)}</username>
				</outgoingServer>
			  </emailProvider>
			</clientConfig>

			XML;
		return new AutodiscoverResponse(200, 'application/xml; charset=utf-8', $xml);
	}

	private function outlook(string $method, string $body): AutodiscoverResponse
	{
		if ($method !== 'POST') {
			return new AutodiscoverResponse(405, 'text/plain', "POST required\n", ['Allow' => 'POST']);
		}
		$email = null;
		// the element may carry a namespace prefix (<a:EMailAddress>) or attributes; both are valid XML
		if (preg_match('#<(?:[A-Za-z_][\w.-]*:)?EMailAddress(?:\s[^>]*)?>\s*([^<]+?)\s*</(?:[A-Za-z_][\w.-]*:)?EMailAddress\s*>#i', $body, $m)) {
			$email = self::email(html_entity_decode($m[1], ENT_XML1 | ENT_QUOTES, 'UTF-8'));
		}
		$acc = $email ? $this->lookup->find($email) : null;
		if ($acc === null) {
			return $this->outlookError();
		}

		$x = self::xml(...);
		$p = $this->cfg['ports'];
		$xml = <<<XML
			<?xml version="1.0" encoding="utf-8"?>
			<Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/responseschema/2006">
			  <Response xmlns="http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a">
				<User>
				  <DisplayName>{$x($acc->email)}</DisplayName>
				</User>
				<Account>
				  <AccountType>email</AccountType>
				  <Action>settings</Action>
				  <Protocol>
					<Type>IMAP</Type>
					<Server>{$x($acc->imap_host)}</Server>
					<Port>{$p['imaps']}</Port>
					<DomainRequired>off</DomainRequired>
					<LoginName>{$x($acc->login)}</LoginName>
					<SPA>off</SPA>
					<SSL>on</SSL>
					<AuthRequired>on</AuthRequired>
				  </Protocol>
				  <Protocol>
					<Type>SMTP</Type>
					<Server>{$x($acc->smtp_host)}</Server>
					<Port>{$p['submissions']}</Port>
					<DomainRequired>off</DomainRequired>
					<LoginName>{$x($acc->login)}</LoginName>
					<SPA>off</SPA>
					<SSL>on</SSL>
					<AuthRequired>on</AuthRequired>
					<UsePOPAuth>off</UsePOPAuth>
					<SMTPLast>off</SMTPLast>
				  </Protocol>
				</Account>
			  </Response>
			</Autodiscover>

			XML;
		return new AutodiscoverResponse(200, 'application/xml; charset=utf-8', $xml);
	}

	private function outlookError(): AutodiscoverResponse
	{
		$xml = <<<XML
			<?xml version="1.0" encoding="utf-8"?>
			<Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/responseschema/2006">
			  <Response>
				<Error Time="{$this->now()}" Id="0">
				  <ErrorCode>600</ErrorCode>
				  <Message>Invalid Request</Message>
				  <DebugData />
				</Error>
			  </Response>
			</Autodiscover>

			XML;
		return new AutodiscoverResponse(200, 'application/xml; charset=utf-8', $xml);
	}

	/** Newer Outlook asks for a JSON pointer to the classic POX endpoint. */
	private function outlookV2(array $query, string $path = ''): AutodiscoverResponse
	{
		$raw = self::param($query, 'Email', 'email');
		if ($raw === '' && preg_match('#^/autodiscover/autodiscover\.json/v1\.0/([^/]+)$#', $path, $m)) {
			$raw = rawurldecode($m[1]);
		}
		$email = self::email($raw);
		if ($email === null || strcasecmp(self::param($query, 'Protocol', 'protocol'), 'AutodiscoverV1') !== 0) {
			return new AutodiscoverResponse(400, 'application/json', json_encode(['ErrorCode' => 'InvalidProtocol', 'ErrorMessage' => 'Only AutodiscoverV1 is supported']) . "\n");
		}
		$url = $this->publicUrl('/autodiscover/autodiscover.xml');
		return new AutodiscoverResponse(200, 'application/json', json_encode(['Protocol' => 'AutodiscoverV1', 'Url' => $url], JSON_UNESCAPED_SLASHES) . "\n");
	}

	private function apple(array $query, string $user_agent = '', string $accept_language = ''): AutodiscoverResponse
	{
		$email = self::email(self::param($query, 'email'));
		$acc = $email ? $this->lookup->find($email) : null;
		if ($acc === null) {
			return new AutodiscoverResponse(404, 'text/plain', "Unknown mail domain\n");
		}
		// iOS only installs profiles from Safari; other browsers there get a page that
		// sends the user to Safari (or downloads anyway with ?download=1)
		if (self::isIosOtherBrowser($user_agent) && self::param($query, 'download') !== '1') {
			return $this->openInSafariPage($acc, $accept_language);
		}
		// Android cannot use the profile: the download would leave a useless file, the
		// setup page has the same values (K-9 / Thunderbird fetch them on their own anyway)
		if (self::isAndroid($user_agent) && self::param($query, 'download') !== '1') {
			return new AutodiscoverResponse(302, 'text/plain', '', [
				'Location' => $this->publicUrl('/setup?email=' . rawurlencode($acc->email)),
			]);
		}

		$x = self::xml(...);
		$p = $this->cfg['ports'];
		$reverse = implode('.', array_reverse(explode('.', $acc->domain)));
		$uuid1 = self::uuid('payload:' . $acc->email);
		$uuid2 = self::uuid('profile:' . $acc->email);
		$xml = <<<XML
			<?xml version="1.0" encoding="UTF-8"?>
			<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
			<plist version="1.0">
			<dict>
			  <key>PayloadContent</key>
			  <array>
				<dict>
				  <key>EmailAccountDescription</key><string>{$x($acc->email)}</string>
				  <key>EmailAccountName</key><string>{$x($acc->email)}</string>
				  <key>EmailAccountType</key><string>EmailTypeIMAP</string>
				  <key>EmailAddress</key><string>{$x($acc->email)}</string>
				  <key>IncomingMailServerAuthentication</key><string>EmailAuthPassword</string>
				  <key>IncomingMailServerHostName</key><string>{$x($acc->imap_host)}</string>
				  <key>IncomingMailServerPortNumber</key><integer>{$p['imaps']}</integer>
				  <key>IncomingMailServerUseSSL</key><true/>
				  <key>IncomingMailServerUsername</key><string>{$x($acc->login)}</string>
				  <key>OutgoingMailServerAuthentication</key><string>EmailAuthPassword</string>
				  <key>OutgoingMailServerHostName</key><string>{$x($acc->smtp_host)}</string>
				  <key>OutgoingMailServerPortNumber</key><integer>{$p['submissions']}</integer>
				  <key>OutgoingMailServerUseSSL</key><true/>
				  <key>OutgoingMailServerUsername</key><string>{$x($acc->login)}</string>
				  <key>OutgoingPasswordSameAsIncomingPassword</key><true/>
				  <key>PayloadDescription</key><string>E-Mail {$x($acc->email)}</string>
				  <key>PayloadDisplayName</key><string>{$x($acc->email)}</string>
				  <key>PayloadIdentifier</key><string>{$x($reverse)}.autodiscover.mail.{$uuid1}</string>
				  <key>PayloadType</key><string>com.apple.mail.managed</string>
				  <key>PayloadUUID</key><string>{$uuid1}</string>
				  <key>PayloadVersion</key><integer>1</integer>
				</dict>
			  </array>
			  <key>PayloadDisplayName</key><string>{$x($this->displayName($acc))}</string>
			  <key>PayloadIdentifier</key><string>{$x($reverse)}.autodiscover.{$uuid2}</string>
			  <key>PayloadRemovalDisallowed</key><false/>
			  <key>PayloadType</key><string>Configuration</string>
			  <key>PayloadUUID</key><string>{$uuid2}</string>
			  <key>PayloadVersion</key><integer>1</integer>
			</dict>
			</plist>

			XML;
		$headers = ['Content-Disposition' => 'attachment; filename="' . $acc->domain . '.mobileconfig"'];
		// Signed profiles show "Verified" on iOS/macOS; unsigned as fallback
		$signed = $this->signer?->sign($xml);
		if ($signed !== null) {
			return new AutodiscoverResponse(200, 'application/x-apple-aspen-config', $signed, $headers);
		}
		return new AutodiscoverResponse(200, 'application/x-apple-aspen-config; charset=utf-8', $xml, $headers);
	}

	/**
	 * Page for setting up an account by hand, for mail apps without autoconfig
	 * (Gmail and Samsung Email on Android, and others). Linked from the panel preview.
	 */
	private function setupPage(array $query, string $accept_language): AutodiscoverResponse
	{
		$de = stripos($accept_language, 'de') === 0;
		$t = fn(string $de_text, string $en_text) => $de ? $de_text : $en_text;
		$email = self::email(self::param($query, 'email'));
		$acc = $email ? $this->lookup->find($email) : null;
		if ($acc === null) {
			return new AutodiscoverResponse(404, 'text/plain', $t("Unbekannte Maildomain\n", "Unknown mail domain\n"));
		}

		$h = self::html(...);
		$p = $this->cfg['ports'];
		$apple = $this->publicUrl('/email.mobileconfig?email=' . rawurlencode($acc->email));
		// Values to type in monospace, descriptions as normal text
		$row = fn(string $k, string $v, bool $value = true) => '<tr><th>' . $h($k) . '</th><td>' . ($value ? '<code>' . $h($v) . '</code>' : $h($v)) . '</td></tr>';

		$html = '<!doctype html><html lang="' . ($de ? 'de' : 'en') . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . $h($t('E-Mail einrichten', 'Set up email') . ': ' . $acc->email) . '</title>'
			. '<style>body{font-family:system-ui,sans-serif;max-width:640px;margin:0 auto;padding:16px;line-height:1.5;color:#222}'
			. 'h1{font-size:1.4em}h2{font-size:1.1em;margin-top:1.6em}table{border-collapse:collapse;width:100%}'
			. 'th,td{text-align:left;padding:6px 8px;border-bottom:1px solid #ddd;vertical-align:top}th{width:40%;font-weight:600}'
			. 'code{font-size:1em;word-break:break-all}.note{background:#f4f6f8;padding:10px 12px;border-radius:6px}'
			. '@media (prefers-color-scheme:dark){body{background:#121212;color:#ddd}th,td{border-color:#333}.note{background:#1e1e1e}a{color:#8ab4f8}}</style>'
			. '</head><body>'
			. '<h1>' . $h($t('E-Mail einrichten', 'Set up email')) . '</h1>'
			. '<p><strong>' . $h($acc->email) . '</strong></p>'
			. '<p class="note">' . $h($t(
				'Thunderbird (auch für Android, ebenso K-9 Mail) und Apple Mail richten das Konto automatisch ein – dort nur Adresse und Passwort eingeben. In anderen Apps (z. B. Gmail, Samsung E-Mail) das Konto als IMAP-Konto mit diesen Werten anlegen:',
				'Thunderbird (also on Android, likewise K-9 Mail) and Apple Mail set the account up automatically – just enter address and password there. In other apps (e.g. Gmail, Samsung Email) add it as an IMAP account with these values:'
			)) . '</p>'
			. '<h2>' . $h($t('Posteingang (IMAP)', 'Incoming (IMAP)')) . '</h2><table>'
			. $row($t('Server', 'Server'), $acc->imap_host)
			. $row($t('Port', 'Port'), (string) $p['imaps'])
			. $row($t('Sicherheit', 'Security'), 'SSL/TLS')
			. $row($t('Benutzername', 'User name'), $acc->login)
			. $row($t('Passwort', 'Password'), $t('Ihr E-Mail-Passwort', 'your email password'), false)
			. '</table>'
			. '<h2>' . $h($t('Postausgang (SMTP)', 'Outgoing (SMTP)')) . '</h2><table>'
			. $row($t('Server', 'Server'), $acc->smtp_host)
			. $row($t('Port', 'Port'), $p['submissions'] . ' (SSL/TLS) ' . $t('oder', 'or') . ' ' . $p['submission'] . ' (STARTTLS)')
			. $row($t('Anmeldung', 'Authentication'), $t('erforderlich, gleiche Daten wie Posteingang', 'required, same as incoming'), false)
			. $row($t('Benutzername', 'User name'), $acc->login)
			. '</table>'
			. '<h2>' . $h($t('Android: Gmail-App', 'Android: Gmail app')) . '</h2><p>' . $h($t(
				'Profilbild → Weiteres Konto hinzufügen → Andere → Adresse eingeben → Manuelle Einrichtung → Privat (IMAP) → obige Werte eintragen.',
				'Profile picture → Add another account → Other → enter the address → Manual setup → Personal (IMAP) → enter the values above.'
			)) . '</p>'
			. '<h2>' . $h($t('Android: Samsung E-Mail', 'Android: Samsung Email')) . '</h2><p>' . $h($t(
				'Einstellungen → Konto hinzufügen → Andere → Adresse und Passwort → Manuelles Setup → IMAP-Konto → obige Werte eintragen.',
				'Settings → Add account → Other → address and password → Manual setup → IMAP account → enter the values above.'
			)) . '</p>'
			. '<h2>iPhone / iPad / Mac</h2><p><a href="' . $h($apple) . '">' . $h($t('Konfigurationsprofil installieren', 'Install configuration profile')) . '</a></p>'
			. '</body></html>';

		return new AutodiscoverResponse(200, 'text/html; charset=utf-8', $html, [
			'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
			'Referrer-Policy' => 'no-referrer',
		]);
	}

	public static function isAndroid(string $user_agent): bool
	{
		return (bool) preg_match('/\bAndroid\b/', $user_agent);
	}

	/** Firefox, Chrome, Edge, Opera, DuckDuckGo or the Google app on iPhone/iPad. */
	public static function isIosOtherBrowser(string $user_agent): bool
	{
		return (bool) preg_match('/\b(iPhone|iPad|iPod)\b/', $user_agent)
			&& (bool) preg_match('#\b(FxiOS|CriOS|EdgiOS|OPiOS|OPT|DuckDuckGo|GSA)/#', $user_agent);
	}

	private function openInSafariPage(AutodiscoverMailAccount $acc, string $accept_language): AutodiscoverResponse
	{
		$de = stripos($accept_language, 'de') === 0;
		$t = fn(string $de_text, string $en_text) => $de ? $de_text : $en_text;
		$h = self::html(...);
		$url = $this->publicUrl('/email.mobileconfig?email=' . rawurlencode($acc->email));
		// x-safari-https:// opens the link in Safari from other apps (iOS 17 and newer)
		$safari = 'x-safari-' . $url;
		$nonce = base64_encode(random_bytes(16));
		$btn = 'display:block;text-align:center;padding:12px;border-radius:8px;margin:10px 0;text-decoration:none;font-weight:600;';

		$html = '<!doctype html><html lang="' . ($de ? 'de' : 'en') . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . $h($t('Profil in Safari öffnen', 'Open the profile in Safari')) . '</title>'
			. '<style>body{font-family:system-ui,sans-serif;max-width:560px;margin:0 auto;padding:16px;line-height:1.5;color:#222}'
			. 'h1{font-size:1.3em}.p{background:#0a7cff;color:#fff}.s{background:#eef1f4;color:#222;border:0;width:100%;font-size:1em}'
			. 'input{width:100%;box-sizing:border-box;font-size:.85em;padding:8px;border:1px solid #ccc;border-radius:6px}small{color:#666}'
			. '@media (prefers-color-scheme:dark){body{background:#121212;color:#ddd}.s{background:#2a2a2a;color:#ddd}input{background:#1e1e1e;color:#ddd;border-color:#444}a{color:#8ab4f8}}</style>'
			. '</head><body>'
			. '<h1>' . $h($t('Profil in Safari öffnen', 'Open the profile in Safari')) . '</h1>'
			. '<p>' . $h($t(
				'Das E-Mail-Profil für ' . $acc->email . ' lässt sich auf iPhone und iPad nur aus Safari installieren. Danach unter Einstellungen → Profil geladen → Installieren; nur noch das Passwort eingeben.',
				'The mail profile for ' . $acc->email . ' can only be installed from Safari on iPhone and iPad. Then go to Settings → Profile Downloaded → Install; only the password has to be entered.'
			)) . '</p>'
			. '<a class="p" style="' . $btn . '" href="' . $h($safari) . '">' . $h($t('In Safari öffnen', 'Open in Safari')) . '</a>'
			. '<p><small>' . $h($t('Klappt das nicht (vor iOS 17): Link kopieren, Safari öffnen und in die Adresszeile einfügen.', 'If that does not work (before iOS 17): copy the link, open Safari and paste it into the address bar.')) . '</small></p>'
			. '<input id="u" type="text" readonly value="' . $h($url) . '">'
			. '<button id="c" class="s" style="' . $btn . '" type="button">' . $h($t('Link kopieren', 'Copy link')) . '</button>'
			. '<p><small><a href="' . $h($url . '&download=1') . '">' . $h($t('Trotzdem herunterladen', 'Download anyway')) . '</a> – '
			. $h($t('die Datei dann in der Dateien-App unter Downloads antippen.', 'then tap the file in the Files app under Downloads.')) . '</small></p>'
			. '<script nonce="' . $h($nonce) . '">document.getElementById("c").addEventListener("click",function(){var i=document.getElementById("u");'
			. 'i.select();(navigator.clipboard?navigator.clipboard.writeText(i.value):Promise.reject()).then(function(){},function(){document.execCommand("copy")});'
			. 'this.textContent=' . json_encode($t('Kopiert', 'Copied'), JSON_UNESCAPED_UNICODE) . ';});</script>'
			. '</body></html>';

		return new AutodiscoverResponse(200, 'text/html; charset=utf-8', $html, [
			'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-" . $nonce . "'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
			'Referrer-Policy' => 'no-referrer',
		]);
	}

	/** https URL on public_host: redirects and links never take their host from the request. */
	private function publicUrl(string $path): string
	{
		return 'https://' . $this->cfg['public_host'] . $path;
	}

	private static function xml(string $s): string
	{
		return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}

	private static function html(string $s): string
	{
		return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private function displayName(AutodiscoverMailAccount $acc): string
	{
		return str_replace('{domain}', $acc->domain, $this->cfg['display_name'] ?? 'E-Mail {domain}');
	}

	private function now(): string
	{
		return gmdate('H:i:s');
	}

	/** First of the given query parameters that is a string; arrays (?x[]=) are ignored. */
	private static function param(array $query, string ...$names): string
	{
		foreach ($names as $name) {
			if (isset($query[$name]) && is_string($query[$name])) {
				return $query[$name];
			}
		}
		return '';
	}

	/**
	 * Normalises and validates an address. With $placeholder the local part
	 * may be Thunderbird's %EMAILADDRESS% token (domain-only lookup).
	 */
	public static function email(string $raw, bool $placeholder = false): ?string
	{
		$raw = strtolower(trim($raw));
		if ($raw === '' || strlen($raw) > 254 || substr_count($raw, '@') !== 1) {
			return null;
		}
		[$local, $domain] = explode('@', $raw);
		if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $domain)) {
			// non-transitional like ISPConfig's idn_encode(): "faß.de" stays xn--fa-hia.de, not fass.de
			$domain = (string) idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
		}
		// the TLD may be an IDN label (xn--p1ai)
		if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/', $domain)) {
			return null;
		}
		if ($local === '%emailaddress%') {
			// Thunderbird's token only where a domain-only answer is meant; everywhere else it
			// would skip the mailbox check and hand out settings with a junk login
			return $placeholder ? '%EMAILADDRESS%@' . $domain : null;
		}
		if (!preg_match('/^[a-z0-9.!#$%&\'*+\/=?^_`{|}~-]{1,64}$/', $local)) {
			return null;
		}
		return $local . '@' . $domain;
	}

	/** Stable UUID so re-downloading a profile replaces instead of duplicating it. */
	private static function uuid(string $seed): string
	{
		$h = sha1($seed);
		return strtoupper(sprintf('%s-%s-5%s-%x%s-%s',
			substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3),
			(hexdec($h[16]) & 0x3) | 0x8, substr($h, 17, 3), substr($h, 20, 12)));
	}
}
