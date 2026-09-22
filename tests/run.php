<?php

declare(strict_types=1);

// Minimal test runner: php tests/run.php

require __DIR__ . '/../autodiscover/responder/lib/Lookup.php';
require __DIR__ . '/../autodiscover/responder/lib/Responder.php';

use Autodiscover\{Lookup, MailAccount, Responder};

final class FakeLookup implements Lookup
{
    public array $calls = [];

    public function find(string $email): ?MailAccount
    {
        $this->calls[] = $email;
        [$local, $domain] = explode('@', $email);
        if ($domain !== 'kunde.de') {
            return null;
        }
        return new MailAccount($email, $domain, $local === 'custom' ? 'c-login' : $email, 'mx.hoster.tld', 'mx.hoster.tld');
    }
}

$cfg = require __DIR__ . '/../autodiscover/conf/config.sample.php';
$cfg['public_host'] = 'autodiscover.hoster.tld';
$lookup = new FakeLookup();
$r = new Responder($lookup, $cfg);

$fail = 0;
$check = function (string $name, bool $ok) use (&$fail) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $fail += $ok ? 0 : 1;
};
$xml = function (string $body): ?SimpleXMLElement {
    libxml_use_internal_errors(true);
    return simplexml_load_string($body) ?: null;
};

// Thunderbird
$res = $r->handle('GET', '/mail/config-v1.1.xml?emailaddress=Max@Kunde.de', ['emailaddress' => 'Max@Kunde.de'], '', 'autoconfig.kunde.de');
$doc = $xml($res->body);
$check('tb: 200', $res->status === 200);
$check('tb: valid xml', $doc !== null);
$check('tb: imap host', (string) $doc?->emailProvider->incomingServer->hostname === 'mx.hoster.tld');
$check('tb: normalised login', (string) $doc?->emailProvider->incomingServer->username === 'max@kunde.de');
$check('tb: two smtp variants', count($doc?->emailProvider->outgoingServer ?? []) === 2);

$res = $r->handle('GET', '/.well-known/autoconfig/mail/config-v1.1.xml', [], '', 'autoconfig.kunde.de');
$doc = $xml($res->body);
$check('tb: domain-only via host uses placeholder', (string) $doc?->emailProvider->incomingServer->username === '%EMAILADDRESS%');

$res = $r->handle('GET', '/mail/config-v1.1.xml', ['emailaddress' => 'x@fremd.de'], '', 'autoconfig.fremd.de');
$check('tb: unknown domain 404', $res->status === 404);

$res = $r->handle('GET', '/mail/config-v1.1.xml', ['emailaddress' => '<script>@kunde.de'], '', 'x');
$check('tb: invalid address rejected', $res->status === 404);

// Outlook
$req = '<?xml version="1.0"?><Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/outlook/requestschema/2006"><Request><EMailAddress>custom@kunde.de</EMailAddress><AcceptableResponseSchema>http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a</AcceptableResponseSchema></Request></Autodiscover>';
$res = $r->handle('POST', '/Autodiscover/Autodiscover.xml', [], $req, 'autodiscover.hoster.tld');
$doc = $xml($res->body);
$check('ol: 200', $res->status === 200);
$check('ol: valid xml', $doc !== null);
$check('ol: custom login name', str_contains($res->body, '<LoginName>c-login</LoginName>'));
$check('ol: imap 993 ssl', str_contains($res->body, '<Port>993</Port>') && str_contains($res->body, '<SSL>on</SSL>'));

$res = $r->handle('GET', '/autodiscover/autodiscover.xml', [], '', 'x');
$check('ol: GET rejected', $res->status === 405);

$res = $r->handle('POST', '/autodiscover/autodiscover.xml', [], str_replace('custom@kunde.de', 'a@fremd.de', $req), 'x');
$check('ol: unknown domain gives error 600', str_contains($res->body, '<ErrorCode>600</ErrorCode>'));

$res = $r->handle('GET', '/autodiscover/autodiscover.json', ['Email' => 'max@kunde.de', 'Protocol' => 'AutodiscoverV1'], '', 'x');
$check('ol v2: points to v1', json_decode($res->body, true)['Url'] === 'https://autodiscover.hoster.tld/autodiscover/autodiscover.xml');

// Apple
$res = $r->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x');
$check('apple: 200 + valid plist', $res->status === 200 && $xml($res->body) !== null);
$check('apple: stable uuid', $res->body === $r->handle('GET', '/email.mobileconfig', ['email' => 'max@kunde.de'], '', 'x')->body);

// Misc
$check('unknown path 404', $r->handle('GET', '/index.php', [], '', 'x')->status === 404);
$check('email(): idn', Responder::email('a@bücher.de') === 'a@xn--bcher-kva.de');
$check('email(): two @ rejected', Responder::email('a@b@c.de') === null);

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);
