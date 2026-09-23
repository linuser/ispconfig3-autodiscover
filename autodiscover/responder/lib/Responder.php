<?php

declare(strict_types=1);

namespace Autodiscover;

final class Response
{
    public function __construct(
        public readonly int $status,
        public readonly string $contentType,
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
 * Over plain HTTP only Thunderbird is answered (it falls back to HTTP for
 * autoconfig.<domain>); Outlook is redirected to HTTPS, Apple refused, so a
 * network attacker cannot hand out a forged profile on port 80.
 */
final class Responder
{
    public function __construct(
        private readonly Lookup $lookup,
        private readonly array $cfg,
    ) {
    }

    public function handle(string $method, string $path, array $query, string $body, string $host, bool $https): Response
    {
        $path = strtolower(rtrim((string) parse_url($path, PHP_URL_PATH), '/'));

        if (!$https && $path === '/autodiscover/autodiscover.xml') {
            // Outlook follows this after asking the user; the target is fixed, not taken from the request
            return new Response(302, 'text/plain', "Moved\n", [
                'Location' => 'https://' . $this->cfg['public_host'] . '/autodiscover/autodiscover.xml',
            ]);
        }
        if (!$https && in_array($path, ['/autodiscover/autodiscover.json', '/email.mobileconfig'], true)) {
            return new Response(403, 'text/plain', "HTTPS required\n");
        }

        try {
            return match (true) {
                in_array($path, ['/mail/config-v1.1.xml', '/.well-known/autoconfig/mail/config-v1.1.xml'], true)
                    => $this->thunderbird($query, $host),
                $path === '/autodiscover/autodiscover.xml'
                    => $this->outlook($method, $body),
                $path === '/autodiscover/autodiscover.json'
                    => $this->outlookV2($query),
                $path === '/email.mobileconfig'
                    => $this->apple($query),
                default => new Response(404, 'text/plain', "Not found\n"),
            };
        } catch (\RuntimeException $e) {
            error_log('autodiscover: ' . $e->getMessage());
            return new Response(503, 'text/plain', "Temporarily unavailable\n");
        }
    }

    private function thunderbird(array $query, string $host): Response
    {
        $email = self::email(self::param($query, 'emailaddress'));
        // Without an address Thunderbird still sends the domain via the host name.
        if ($email === null && preg_match('/^autoconfig\.(.+)$/i', $host, $m)) {
            $email = self::email('%EMAILADDRESS%@' . $m[1], true);
        }
        $acc = $email ? $this->lookup->find($email) : null;
        if ($acc === null) {
            return new Response(404, 'text/plain', "Unknown mail domain\n");
        }
        $login = str_starts_with($email, '%EMAILADDRESS%@') ? '%EMAILADDRESS%' : $acc->login;

        $x = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $p = $this->cfg['ports'];
        $xml = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <clientConfig version="1.1">
              <emailProvider id="{$x($acc->domain)}">
                <domain>{$x($acc->domain)}</domain>
                <displayName>{$x($this->displayName($acc))}</displayName>
                <displayShortName>{$x($acc->domain)}</displayShortName>
                <incomingServer type="imap">
                  <hostname>{$x($acc->imapHost)}</hostname>
                  <port>{$p['imaps']}</port>
                  <socketType>SSL</socketType>
                  <authentication>password-cleartext</authentication>
                  <username>{$x($login)}</username>
                </incomingServer>
                <outgoingServer type="smtp">
                  <hostname>{$x($acc->smtpHost)}</hostname>
                  <port>{$p['submissions']}</port>
                  <socketType>SSL</socketType>
                  <authentication>password-cleartext</authentication>
                  <username>{$x($login)}</username>
                </outgoingServer>
                <outgoingServer type="smtp">
                  <hostname>{$x($acc->smtpHost)}</hostname>
                  <port>{$p['submission']}</port>
                  <socketType>STARTTLS</socketType>
                  <authentication>password-cleartext</authentication>
                  <username>{$x($login)}</username>
                </outgoingServer>
              </emailProvider>
            </clientConfig>

            XML;
        return new Response(200, 'application/xml; charset=utf-8', $xml);
    }

    private function outlook(string $method, string $body): Response
    {
        if ($method !== 'POST') {
            return new Response(405, 'text/plain', "POST required\n", ['Allow' => 'POST']);
        }
        $email = null;
        if (preg_match('#<EMailAddress>\s*([^<]+?)\s*</EMailAddress>#i', $body, $m)) {
            $email = self::email(html_entity_decode($m[1], ENT_XML1 | ENT_QUOTES, 'UTF-8'));
        }
        $acc = $email ? $this->lookup->find($email) : null;
        if ($acc === null) {
            return $this->outlookError();
        }

        $x = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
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
                    <Server>{$x($acc->imapHost)}</Server>
                    <Port>{$p['imaps']}</Port>
                    <DomainRequired>off</DomainRequired>
                    <LoginName>{$x($acc->login)}</LoginName>
                    <SPA>off</SPA>
                    <SSL>on</SSL>
                    <AuthRequired>on</AuthRequired>
                  </Protocol>
                  <Protocol>
                    <Type>SMTP</Type>
                    <Server>{$x($acc->smtpHost)}</Server>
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
        return new Response(200, 'application/xml; charset=utf-8', $xml);
    }

    private function outlookError(): Response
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
        return new Response(200, 'application/xml; charset=utf-8', $xml);
    }

    /** Newer Outlook asks for a JSON pointer to the classic POX endpoint. */
    private function outlookV2(array $query): Response
    {
        $email = self::email(self::param($query, 'Email', 'email'));
        if ($email === null || strcasecmp(self::param($query, 'Protocol', 'protocol'), 'AutodiscoverV1') !== 0) {
            return new Response(400, 'application/json', json_encode(['ErrorCode' => 'InvalidProtocol', 'ErrorMessage' => 'Only AutodiscoverV1 is supported']) . "\n");
        }
        $url = 'https://' . $this->cfg['public_host'] . '/autodiscover/autodiscover.xml';
        return new Response(200, 'application/json', json_encode(['Protocol' => 'AutodiscoverV1', 'Url' => $url], JSON_UNESCAPED_SLASHES) . "\n");
    }

    private function apple(array $query): Response
    {
        $email = self::email(self::param($query, 'email'));
        $acc = $email ? $this->lookup->find($email) : null;
        if ($acc === null) {
            return new Response(404, 'text/plain', "Unknown mail domain\n");
        }

        $x = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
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
                  <key>IncomingMailServerHostName</key><string>{$x($acc->imapHost)}</string>
                  <key>IncomingMailServerPortNumber</key><integer>{$p['imaps']}</integer>
                  <key>IncomingMailServerUseSSL</key><true/>
                  <key>IncomingMailServerUsername</key><string>{$x($acc->login)}</string>
                  <key>OutgoingMailServerAuthentication</key><string>EmailAuthPassword</string>
                  <key>OutgoingMailServerHostName</key><string>{$x($acc->smtpHost)}</string>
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
        return new Response(200, 'application/x-apple-aspen-config; charset=utf-8', $xml, [
            'Content-Disposition' => 'attachment; filename="' . $acc->domain . '.mobileconfig"',
        ]);
    }

    private function displayName(MailAccount $acc): string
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
            $domain = (string) idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }
        if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) {
            return null;
        }
        if ($placeholder && $local === '%emailaddress%') {
            return '%EMAILADDRESS%@' . $domain;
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
